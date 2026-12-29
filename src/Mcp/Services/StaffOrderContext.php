<?php
declare(strict_types=1);

namespace App\Mcp\Services;

use App\Delivery\Repositories\MysqlGuestLinkRepository;
use App\Infrastructure\Database;
use App\Infrastructure\TelegramUserDirectory;
use App\Mcp\Contracts\StaffOrderContextInterface;
use App\Mcp\Domain\Caller;
use App\Mcp\Domain\ToolError;
use App\Mcp\Repositories\OrderRequestRepository;
use App\Mcp\Repositories\Schema;
use App\Services\UserPermissionsService;

final class StaffOrderContext implements StaffOrderContextInterface
{
    private readonly OrderRequestRepository $receipts;

    public function __construct(private readonly Database $db)
    {
        $this->receipts = new OrderRequestRepository($db);
    }

    public function userId(Caller $caller, bool $write): int
    {
        if (!$caller->canAny('neworder') || ($write && !$caller->writeEnabled)) {
            throw new ToolError('No active neworder permission or write grant.');
        }
        $row = $this->db->query(
            "SELECT u.id, u.permissions_json FROM {$this->db->t('mcp_tokens')} t
             JOIN {$this->db->t('users')} u ON u.id = t.user_id AND u.email = t.user_email
             LEFT JOIN {$this->db->t('mcp_write_grants')} g ON g.token_id = t.id
             WHERE t.id = ? AND t.user_email = ? AND t.revoked_at IS NULL AND u.is_active = 1"
             . ($write ? ' AND g.token_id IS NOT NULL' : ''),
            [$caller->tokenId, $caller->email],
        )->fetch();
        if (!is_array($row) || !UserPermissionsService::effective($row['permissions_json'])['neworder']) {
            throw new ToolError('No active neworder permission.');
        }
        return (int)$row['id'];
    }

    public function ownGuestId(int $userId): ?int
    {
        (new TelegramUserDirectory($this->db))->ensureSchema();
        $row = $this->db->query("SELECT telegram_user_id FROM {$this->db->t('users')} WHERE id = ?", [$userId])->fetch();
        $tgId = is_array($row) ? (int)($row['telegram_user_id'] ?? 0) : 0;
        return $tgId > 0 ? (new MysqlGuestLinkRepository($this->db))->clientIdFor($tgId) : null;
    }

    public function claim(int $userId, string $key, string $fingerprint): ?array
    {
        return $this->receipts->claim($userId, $key, $fingerprint);
    }

    /** Shared across all tokens for one staff member and all PHP workers. */
    public function reserveGuestLookup(int $userId): void
    {
        Schema::ensure($this->db);
        $table = $this->db->t('mcp_guest_lookup_windows');
        $now = time();
        $this->db->transaction(function () use ($userId, $now, $table): void {
            // Always lock the longer window first to keep lock order stable.
            foreach ([['day', 86400, 60], ['minute', 60, 8]] as [$kind, $seconds, $limit]) {
                $start = intdiv($now, $seconds) * $seconds;
                $this->db->query("INSERT INTO {$table} (user_id, window_kind, window_start, calls)
                    VALUES (?, ?, ?, 0) ON DUPLICATE KEY UPDATE calls = calls", [$userId, $kind, $start]);
                $row = $this->db->query("SELECT calls FROM {$table} WHERE user_id = ? AND window_kind = ?
                    AND window_start = ? FOR UPDATE", [$userId, $kind, $start])->fetch();
                if (!is_array($row) || (int)$row['calls'] >= $limit) {
                    throw new ToolError('Guest lookup limit reached. Try again later.');
                }
                $this->db->query("UPDATE {$table} SET calls = calls + 1 WHERE user_id = ? AND window_kind = ?
                    AND window_start = ?", [$userId, $kind, $start]);
            }
        });
    }

    public function finish(int $userId, string $key, array $result): void
    {
        $this->receipts->finish($userId, $key, $result);
        if ($this->receipts->status($userId, $key) !== $result) {
            throw new \RuntimeException('Order receipt not finalized.');
        }
    }

    public function status(int $userId, string $key): array
    {
        return $this->receipts->status($userId, $key);
    }
}
