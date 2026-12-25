<?php

declare(strict_types=1);

namespace App\Mcp\Services;

use App\Delivery\Domain\OrderAppError;
use App\Delivery\Domain\PlaceOrderRequest;
use App\Delivery\Domain\TelegramUser;
use App\Delivery\Services\OrderPlacementService;
use App\Infrastructure\Database;
use App\Infrastructure\TelegramUserDirectory;
use App\Mcp\Domain\Caller;
use App\Mcp\Domain\ToolError;
use App\Mcp\Repositories\OrderRequestRepository;
use App\Services\UserPermissionsService;

/** Личный заказ сотрудника через тот же сервис, что в Mini App. */
final class SelfOrderService
{
    public function __construct(
        private readonly Database $db,
        private readonly OrderPlacementService $placement,
    ) {}

    /** @return array{0:int,1:TelegramUser} */
    private function identity(Caller $caller, bool $write = false): array
    {
        (new TelegramUserDirectory($this->db))->ensureSchema();
        $row = $this->db->query(
            "SELECT u.id, u.name, u.telegram_user_id, u.telegram_username, u.permissions_json
             FROM {$this->db->t('mcp_tokens')} t JOIN {$this->db->t('users')} u
               ON u.id = t.user_id AND u.email = t.user_email
             LEFT JOIN {$this->db->t('mcp_write_grants')} g ON g.token_id = t.id
             WHERE t.id = ? AND t.user_email = ? AND t.revoked_at IS NULL AND u.is_active = 1" . ($write ? ' AND g.token_id IS NOT NULL' : ''),
            [$caller->tokenId, $caller->email]
        )->fetch();
        if (!is_array($row) || !UserPermissionsService::effective($row['permissions_json'])['neworder']) {
            throw new ToolError('Нет действующего права на заказ.');
        }
        $tgId = (int) ($row['telegram_user_id'] ?? 0);
        if ($tgId <= 0) throw new ToolError('Сначала привяжите свой Telegram в разделе Доступ и свою карту гостя в Mini App.');
        return [(int) $row['id'], new TelegramUser($tgId, (string) $row['name'], '', (string) ($row['telegram_username'] ?? ''))];
    }

    /** Не повторяем внешний вызов даже после потери ответа или падения процесса. */
    public function place(Caller $caller, string $requestId, PlaceOrderRequest $request, int $maxTotalVnd): array
    {
        [$userId, $user] = $this->identity($caller, true);
        self::validateId($requestId);
        $receipts = new OrderRequestRepository($this->db);
        $fingerprint = hash('sha256', json_encode([$user->id, $request, $maxTotalVnd], JSON_THROW_ON_ERROR));
        $prior = $receipts->claim($userId, $requestId, $fingerprint);
        if ($prior !== null) return $this->reconcile($receipts, $userId, $user, $requestId, $prior);

        try {
            $order = $this->placement->place(
                $user, $request, new \DateTimeImmutable('now', new \DateTimeZone('Asia/Ho_Chi_Minh')), $maxTotalVnd,
                static function (int $id) use ($receipts, $userId, $requestId): void {
                    $receipts->bindOrder($userId, $requestId, $id);
                },
            );
            $result = [
                'request_id' => $requestId,
                'state' => $order->state,
                'order_id' => $order->id,
                'poster_incoming_id' => $order->incomingOrderId,
                'total_vnd' => $order->payableVnd(),
                'mode' => $order->mode,
                'pay' => $order->payMethod,
            ];
        } catch (OrderAppError $e) {
            // Ошибка сервиса может последовать за внешней записью. Не выдаём
            // её за доказательство, что заказа нет; новый ключ не создавать.
            $result = ['request_id' => $requestId, 'state' => 'check_required', 'error' => $e->errorCode];
        }
        $receipts->finish($userId, $requestId, $result);
        return $result;
    }

    public function status(Caller $caller, string $requestId): array
    {
        [$userId, $user] = $this->identity($caller);
        self::validateId($requestId);
        $receipts = new OrderRequestRepository($this->db);
        $result = $this->reconcile($receipts, $userId, $user, $requestId, $receipts->status($userId, $requestId));
        if (($result['state'] ?? '') === 'placed' && (int) ($result['order_id'] ?? 0) > 0) {
            try {
                $proof = $this->placement->pickupGuestProof($user, (int) $result['order_id']);
                if ($proof !== null) $result['guest_proof'] = $proof;
            } catch (\Throwable) { /* Never turn a valid receipt into a failed read. */ }
        }
        return $result;
    }

    /** Recover only the order associated before the original external call.
     * No external write or new request key in this path. */
    private function reconcile(OrderRequestRepository $receipts, int $userId, TelegramUser $user, string $requestId, array $result): array
    {
        if (($result['state'] ?? '') !== 'check_required') return $result;
        $id = $receipts->orderId($userId, $requestId);
        if ($id === null) return $result; // old or never-reserved request; no guessing
        $existing = $this->placement->existingPickup($user, $id);
        return $existing === null ? $result : ['request_id' => $requestId, 'state' => 'placed'] + $existing;
    }

    private static function validateId(string $id): void
    {
        if (!preg_match('/\A[A-Za-z0-9_.:-]{8,64}\z/', $id)) throw new ToolError('request_id: 8–64 латинских символа, цифры, _.:-.');
    }

}
