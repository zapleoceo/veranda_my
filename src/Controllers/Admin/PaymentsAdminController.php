<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Delivery\Infrastructure\OrderAppConfig;
use App\Delivery\Infrastructure\SepayAccountsUnavailable;
use App\Delivery\Infrastructure\StaffNotifySettings;
use App\Infrastructure\HttpClient;
use App\Infrastructure\TelegramBotClient;
use App\OnlineOrder\Contracts\PaymentAccountSourceInterface;
use App\OnlineOrder\Domain\PaymentAccount;
use App\Order\Infrastructure\Csrf;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /admin/payments — «Онлайн-заказы»: the account guests prepay into by QR
 * (Telegram Mini App /order and /onlineorder) and where staff hear about
 * paid orders. Both saved in system_meta.
 */
final class PaymentsAdminController
{
    public function __construct(
        private readonly PaymentAccountSourceInterface $accounts,
        private readonly StaffNotifySettings           $staff,
        private readonly OrderAppConfig                $config,
        // Required on purpose: PHP-DI silently skips optional constructor
        // parameters, and the page then never asked SePay nor signed the QR.
        private readonly \App\Delivery\Infrastructure\DeliveryRules $rules,
        private readonly \App\Delivery\Infrastructure\SepayAccounts $sepay,
        private readonly \App\Delivery\Services\GuestPaymentService $qrUrls,
    ) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $userEmail = (string)$request->getAttribute('user_email', '');
        $flash = ['ok' => '', 'err' => ''];
        $form = null;
        $staffForm = null;

        if ($request->getMethod() === 'POST') {
            $body = (array)($request->getParsedBody() ?? []);
            if (!Csrf::verify((string)($body['csrf_token'] ?? ''))) {
                $flash['err'] = 'Сессия устарела — обновите страницу и сохраните ещё раз.';
            } elseif (($body['form'] ?? '') === 'delivery') {
                $this->saveDelivery($body, $flash);
            } elseif (($body['form'] ?? '') === 'staff') {
                $staffForm = $this->saveStaff($body, $flash);
            } else {
                $form = $this->saveAccount($body, $userEmail, $flash);
            }
        }

        $account = $this->accounts->current();
        $origin  = $this->accounts->origin();
        $change  = $this->accounts->lastChange();
        $banks   = PaymentAccount::BANKS;
        // Only accounts connected to SePay: SePay is what confirms the transfer.
        $sepayAccounts = [];
        $sepayProblem  = '';
        try { $sepayAccounts = $this->sepay->list(); }
        catch (SepayAccountsUnavailable $e) { $sepayProblem = $e->getMessage(); }
        $csrf    = Csrf::token();
        $form  ??= ['bin' => $account->bankBin, 'acc' => $account->accountNo, 'name' => $account->accountName];
        $staff = [
            'enabled' => $this->staff->enabled(),
            'chat'    => $this->staff->chatId(),
            'thread'  => $this->staff->threadId(),
            'title'   => $this->staff->chatTitle(),
            'input'   => $staffForm['input'] ?? self::targetText($this->staff->chatId(), $this->staff->threadId()),
        ];

        $delivery = $this->rules->frontend();
        $deliveryCash = $this->rules->cashEnabled();
        $qrPreview = $this->qrUrls->qrPath(10000, 'VR0');

        ob_start();
        require __DIR__ . '/../../Views/admin/payments.php';
        $content = (string)ob_get_clean();

        $pageTitle   = 'Онлайн-заказы';
        $currentPath = '/admin/payments';
        $flashOk     = $flash['ok'];
        $flashErr    = $flash['err'];
        ob_start();
        require __DIR__ . '/../../Views/layout.php';
        $response->getBody()->write((string)ob_get_clean());
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    private function saveAccount(array $body, string $userEmail, array &$flash): ?array
    {
        // The form now picks a SePay account (+ optional VA); bank, number and
        // holder come from SePay, never typed by hand.
        if (isset($body['sepay'])) {
            try { $list = $this->sepay->list(); }
            catch (SepayAccountsUnavailable $e) { $flash['err'] = $e->getMessage(); return null; }
            $pick = null;
            foreach ($list as $a) if ($a['id'] === (string)$body['sepay']) $pick = $a;
            if ($pick === null) { $flash['err'] = 'Выберите счёт из SePay.'; return null; }
            $va = strtoupper(preg_replace('/\s+/', '', (string)($body['va'] ?? '')) ?? '');
            if ($va !== '' && !preg_match('/^[A-Z0-9]{4,24}$/', $va)) { $flash['err'] = 'VA — только латинские буквы и цифры.'; return null; }
            $body = ['bank_bin' => $pick['bin'], 'account_no' => $va !== '' ? $va : $pick['number'], 'account_name' => $pick['holder']];
        }
        $form = [
            'bin'  => (string)($body['bank_bin'] ?? ''),
            'acc'  => (string)($body['account_no'] ?? ''),
            'name' => (string)($body['account_name'] ?? ''),
        ];
        try {
            $this->accounts->save(PaymentAccount::fromInput($form['bin'], $form['acc'], $form['name']), $userEmail);
            $flash['ok'] = 'Счёт сохранён. Новые QR-коды уже ведут на него.';
            return null;
        } catch (\InvalidArgumentException $e) {
            $flash['err'] = $e->getMessage();
        } catch (\Throwable $e) {
            error_log('[admin/payments] save failed: ' . $e->getMessage());
            $flash['err'] = 'Не удалось сохранить в базу. Попробуйте ещё раз.';
        }
        return $form;
    }

    /** Fee, free threshold, cash limit, the zone polygon and the restaurant point. */
    private function saveDelivery(array $body, array &$flash): void
    {
        $money = static fn($v) => max(0, (int)preg_replace('/\D+/', '', (string)$v));
        $zone = \App\Delivery\Domain\DeliveryZone::fromArray(json_decode((string)($body['zone'] ?? ''), true));
        if (($body['zone'] ?? '') !== '' && $zone === null) {
            $flash['err'] = 'Зона не сохранена: нужно от 3 до 500 точек.';
            return;
        }
        $rest = json_decode((string)($body['restaurant'] ?? ''), true);
        $point = is_array($rest) && is_numeric($rest[0] ?? null) && is_numeric($rest[1] ?? null)
            ? new \App\OnlineOrder\Domain\GeoPoint((float)$rest[0], (float)$rest[1]) : null;
        try {
            $this->rules->save($money($body['fee'] ?? 0), $money($body['free_from'] ?? 0), $money($body['cash_max'] ?? 0),
                !empty($body['cash_enabled']), $zone, $point);
            $flash['ok'] = 'Правила доставки сохранены.';
        } catch (\Throwable $e) {
            error_log('[admin/payments] delivery save failed: ' . $e->getMessage());
            $flash['err'] = 'Не удалось сохранить правила доставки.';
        }
    }

    /** Checks the bot can see the group, saves, optionally sends a test message. */
    private function saveStaff(array $body, array &$flash): ?array
    {
        $input = trim((string)($body['target'] ?? ''));
        $enabled = !empty($body['enabled']);
        $test = !empty($body['test']);

        if ($input === '') {
            $this->staff->save(false, '', null, '');
            $flash['ok'] = 'Уведомления персоналу выключены, группа не выбрана.';
            return null;
        }
        $t = StaffNotifySettings::parseTarget($input);
        if ($t === null) {
            $flash['err'] = 'Не понял ссылку. Вставьте ссылку на сообщение в нужной теме (https://t.me/c/…/…/…) или ID группы.';
            return ['input' => $input];
        }
        $bot = new TelegramBotClient($this->config->botToken(), new HttpClient(timeoutSeconds: 8), $t['chat']);
        $info = $this->chatInfo($t['chat']);
        if ($info === null) {
            $flash['err'] = 'Бот @' . $this->config->botUsername() . ' не видит эту группу. Добавьте его в группу и сохраните ещё раз.';
            return ['input' => $input];
        }
        try {
            $this->staff->save($enabled, $t['chat'], $t['thread'], $info);
        } catch (\Throwable $e) {
            error_log('[admin/payments] staff save failed: ' . $e->getMessage());
            $flash['err'] = 'Не удалось сохранить в базу. Попробуйте ещё раз.';
            return ['input' => $input];
        }
        $flash['ok'] = 'Сохранено: «' . $info . '»' . ($t['thread'] ? ', тема #' . $t['thread'] : '')
            . ($enabled ? '. Уведомления включены.' : '. Уведомления выключены.');
        if ($test) {
            $sent = $bot->sendMessage('🧪 Тест: сюда будут приходить оплаченные заказы из Telegram Mini App.', $t['thread']);
            $flash['ok'] .= $sent ? ' Тестовое сообщение отправлено.' : ' Тест не доставлен — проверьте права бота в группе.';
        }
        return null;
    }

    /** Group title if the bot is a member, else null. */
    private function chatInfo(string $chatId): ?string
    {
        $token = $this->config->botToken();
        if ($token === '') return null;
        try {
            $j = (new HttpClient(timeoutSeconds: 8))->getJson('https://api.telegram.org/bot' . $token . '/getChat', ['chat_id' => $chatId]);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($j) || empty($j['ok'])) return null;
        return (string)($j['result']['title'] ?? $chatId);
    }

    private static function targetText(string $chat, ?int $thread): string
    {
        if ($chat === '') return '';
        return $chat . ($thread !== null ? '/' . $thread : '');
    }
}
