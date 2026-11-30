<?php

declare(strict_types=1);

namespace App\Delivery\Repositories;

use App\Delivery\Contracts\GuestOrderRepositoryInterface;
use App\Delivery\Domain\GuestOrder;
use App\Delivery\Domain\OrderLine;
use App\Infrastructure\Database;

/**
 * Table tma_orders: the Mini App side of an order (who, how it is paid,
 * the last Poster/kitchen snapshot). The order itself lives in Poster.
 */
final class MysqlGuestOrderRepository implements GuestOrderRepositoryInterface
{
    private const COLUMNS = 'id, tg_user_id, client_id, state, mode, pay_method, amount_vnd, discount_pct,
        delivery_fee_vnd, address_text, travel_min, lines_json, created_at, scheduled_at, incoming_order_id,
        paid_at, incoming_status, transaction_id, transaction_status, kitchen_json, synced_at, notified_stage, dest_lat, dest_lng';

    private static bool $schemaReady = false;

    public function __construct(private readonly Database $db)
    {
        $this->ensureSchema();
    }

    public function reserve(
        int $tgUserId, int $clientId, string $mode, string $payMethod, int $amountVnd, float $discountPct,
        int $deliveryFeeVnd, string $addressText, int $travelMin, array $lines, ?\DateTimeImmutable $scheduledAt,
        \DateTimeImmutable $now, string $state = GuestOrder::STATE_CREATING, ?array $draft = null,
        ?float $destLat = null, ?float $destLng = null,
    ): int {
        $this->db->query(
            "INSERT INTO {$this->t()} (tg_user_id, client_id, state, mode, pay_method, amount_vnd, discount_pct,
                delivery_fee_vnd, address_text, travel_min, lines_json, created_at, scheduled_at, draft_json, dest_lat, dest_lng)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $tgUserId, $clientId, $state, $mode, $payMethod, $amountVnd, $discountPct, $deliveryFeeVnd,
                mb_substr($addressText, 0, 500), $travelMin,
                json_encode(array_map(static fn(OrderLine $l) => $l->toArray(), $lines), JSON_UNESCAPED_UNICODE),
                $now->format('Y-m-d H:i:s'),
                $scheduledAt?->format('Y-m-d H:i:s'),
                $draft !== null ? json_encode($draft, JSON_UNESCAPED_UNICODE) : null,
                $destLat !== null ? round($destLat, 6) : null,
                $destLng !== null ? round($destLng, 6) : null,
            ]
        );
        return (int)$this->db->lastInsertId();
    }

    public function draft(int $id): ?array
    {
        $row = $this->db->query("SELECT draft_json FROM {$this->t()} WHERE id = ?", [$id])->fetch();
        $d = is_array($row) ? json_decode((string)($row['draft_json'] ?? ''), true) : null;
        return is_array($d) ? $d : null;
    }

    public function markExpired(int $id): bool
    {
        return $this->db->query(
            "UPDATE {$this->t()} SET state = 'expired' WHERE id = ? AND state = 'awaiting' AND paid_at IS NULL",
            [$id]
        )->rowCount() === 1;
    }

    public function unpaidAwaiting(\DateTimeImmutable $before): array
    {
        $rows = $this->db->query(
            'SELECT ' . self::COLUMNS . " FROM {$this->t()}
             WHERE state = 'awaiting' AND paid_at IS NULL AND created_at < ? ORDER BY id",
            [$before->format('Y-m-d H:i:s')]
        )->fetchAll();
        return array_map([self::class, 'hydrate'], $rows);
    }

    public function readyToSubmit(\DateTimeImmutable $since): array
    {
        $rows = $this->db->query(
            'SELECT ' . self::COLUMNS . " FROM {$this->t()}
             WHERE state IN ('awaiting', 'expired') AND paid_at IS NOT NULL AND created_at >= ? ORDER BY id",
            [$since->format('Y-m-d H:i:s')]
        )->fetchAll();
        return array_map([self::class, 'hydrate'], $rows);
    }

    public function markPlaced(int $id, int $incomingOrderId): void
    {
        $this->db->query(
            "UPDATE {$this->t()} SET state = 'placed', incoming_order_id = ?, incoming_status = 0 WHERE id = ? AND state IN ('creating', 'awaiting', 'expired')",
            [$incomingOrderId, $id]
        );
    }

    public function lockSubmit(int $id): bool
    {
        // Connection-scoped: a crashed PHP process releases it by itself.
        $row = $this->db->query('SELECT GET_LOCK(?, 0) AS l', [$this->lockName($id)])->fetch();
        return (int)($row['l'] ?? 0) === 1;
    }

    public function unlockSubmit(int $id): void
    {
        $this->db->query('SELECT RELEASE_LOCK(?)', [$this->lockName($id)]);
    }

    private function lockName(int $id): string
    {
        return $this->t() . '_submit_' . $id;
    }

    public function markFailed(int $id): void
    {
        $this->db->query("UPDATE {$this->t()} SET state = 'failed' WHERE id = ? AND state = 'creating'", [$id]);
    }

    public function find(int $id): ?GuestOrder
    {
        $row = $this->db->query('SELECT ' . self::COLUMNS . " FROM {$this->t()} WHERE id = ?", [$id])->fetch();
        return is_array($row) ? self::hydrate($row) : null;
    }

    public function forUser(int $tgUserId, int $limit): array
    {
        $limit = max(1, min(100, $limit));
        $rows = $this->db->query(
            'SELECT ' . self::COLUMNS . " FROM {$this->t()}
             WHERE tg_user_id = ? AND state IN ('placed', 'awaiting', 'expired') ORDER BY id DESC LIMIT {$limit}",
            [$tgUserId]
        )->fetchAll();
        return array_map([self::class, 'hydrate'], $rows);
    }

    public function countSince(int $tgUserId, \DateTimeImmutable $since): int
    {
        $row = $this->db->query(
            "SELECT COUNT(*) AS n FROM {$this->t()} WHERE tg_user_id = ? AND created_at >= ?",
            [$tgUserId, $since->format('Y-m-d H:i:s')]
        )->fetch();
        return (int)($row['n'] ?? 0);
    }

    public function depositInFlight(int $clientId, \DateTimeImmutable $since): int
    {
        // Closed (2) or deleted (3) checks and rejected incoming orders (7)
        // no longer hold anything; a closed one is already off the balance.
        $row = $this->db->query(
            "SELECT COALESCE(SUM(amount_vnd + delivery_fee_vnd), 0) AS s FROM {$this->t()}
             WHERE client_id = ? AND pay_method = 'wallet' AND state IN ('creating', 'placed') AND created_at >= ?
               AND COALESCE(incoming_status, 0) <> 7 AND COALESCE(transaction_status, 1) NOT IN (2, 3)",
            [$clientId, $since->format('Y-m-d H:i:s')]
        )->fetch();
        return (int)($row['s'] ?? 0);
    }

    public function awaitingPayment(\DateTimeImmutable $since): array
    {
        $rows = $this->db->query(
            'SELECT ' . self::COLUMNS . " FROM {$this->t()}
             WHERE pay_method = 'qr' AND paid_at IS NULL AND created_at >= ?
               AND (state IN ('awaiting', 'expired') OR (state = 'placed' AND COALESCE(incoming_status, 0) <> 7 AND COALESCE(transaction_status, 1) NOT IN (2, 3)))
             ORDER BY id",
            [$since->format('Y-m-d H:i:s')]
        )->fetchAll();
        return array_map([self::class, 'hydrate'], $rows);
    }

    public function active(\DateTimeImmutable $since): array
    {
        $rows = $this->db->query(
            'SELECT ' . self::COLUMNS . " FROM {$this->t()}
             WHERE state = 'placed' AND created_at >= ?
               AND COALESCE(incoming_status, 0) <> 7
               AND COALESCE(transaction_status, 1) NOT IN (2, 3)
             ORDER BY id",
            [$since->format('Y-m-d H:i:s')]
        )->fetchAll();
        return array_map([self::class, 'hydrate'], $rows);
    }

    public function markPaid(int $id, int $sepayId, \DateTimeImmutable $paidAt): bool
    {
        try {
            $st = $this->db->query(
                "UPDATE {$this->t()} SET paid_at = ?, sepay_id = NULLIF(?, 0) WHERE id = ? AND paid_at IS NULL",
                [$paidAt->format('Y-m-d H:i:s'), $sepayId, $id]
            );
        } catch (\PDOException $e) {
            // uq_tma_orders_sepay: this transfer already paid another order.
            if ((int)($e->errorInfo[1] ?? 0) === 1062) return false;
            throw $e;
        }
        return $st->rowCount() === 1;
    }

    public function saveTracking(GuestOrder $o): void
    {
        $this->db->query(
            "UPDATE {$this->t()} SET incoming_status = ?, transaction_id = ?, transaction_status = ?,
                kitchen_json = ?, synced_at = ? WHERE id = ?",
            [
                $o->incomingStatus, $o->transactionId, $o->transactionStatus,
                json_encode($o->kitchen, JSON_UNESCAPED_UNICODE),
                $o->syncedAt?->format('Y-m-d H:i:s'),
                $o->id,
            ]
        );
    }

    public function setNotifiedStage(int $id, string $stage): bool
    {
        return $this->db->query(
            "UPDATE {$this->t()} SET notified_stage = ? WHERE id = ? AND notified_stage <> ?",
            [$stage, $id, $stage]
        )->rowCount() === 1;
    }

    private function t(): string
    {
        return $this->db->t('tma_orders');
    }

    private static function hydrate(array $r): GuestOrder
    {
        $dt = static fn($v) => ($v === null || $v === '') ? null : new \DateTimeImmutable((string)$v);
        $lines = json_decode((string)($r['lines_json'] ?? '[]'), true);
        $kitchen = json_decode((string)($r['kitchen_json'] ?? '[]'), true);
        $int = static fn($v) => $v === null ? null : (int)$v;
        return new GuestOrder(
            id:                (int)$r['id'],
            tgUserId:          (int)$r['tg_user_id'],
            clientId:          (int)$r['client_id'],
            state:             (string)$r['state'],
            mode:              (string)$r['mode'],
            payMethod:         (string)$r['pay_method'],
            amountVnd:         (int)$r['amount_vnd'],
            discountPct:       (float)$r['discount_pct'],
            deliveryFeeVnd:    (int)$r['delivery_fee_vnd'],
            addressText:       (string)$r['address_text'],
            travelMin:         (int)$r['travel_min'],
            lines:             array_map([OrderLine::class, 'fromArray'], is_array($lines) ? $lines : []),
            createdAt:         new \DateTimeImmutable((string)$r['created_at']),
            scheduledAt:       $dt($r['scheduled_at'] ?? null),
            incomingOrderId:   $int($r['incoming_order_id'] ?? null),
            paidAt:            $dt($r['paid_at'] ?? null),
            incomingStatus:    $int($r['incoming_status'] ?? null),
            transactionId:     $int($r['transaction_id'] ?? null),
            transactionStatus: $int($r['transaction_status'] ?? null),
            kitchen:           is_array($kitchen) ? $kitchen : [],
            syncedAt:          $dt($r['synced_at'] ?? null),
            notifiedStage:     (string)($r['notified_stage'] ?? ''),
            destLat:           isset($r['dest_lat']) ? (float)$r['dest_lat'] : null,
            destLng:           isset($r['dest_lng']) ? (float)$r['dest_lng'] : null,
        );
    }

    private function ensureSchema(): void
    {
        if (self::$schemaReady) return;
        SchemaOnce::ensure($this->t(), __FILE__, fn() => $this->createSchema());
        self::$schemaReady = true;
    }

    private function createSchema(): void
    {
        $this->db->getPdo()->exec(
            "CREATE TABLE IF NOT EXISTS {$this->t()} (
                id                 INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                tg_user_id         BIGINT NOT NULL,
                client_id          INT NOT NULL DEFAULT 0,
                state              VARCHAR(12) NOT NULL,
                mode               VARCHAR(10) NOT NULL,
                pay_method         VARCHAR(6) NOT NULL,
                amount_vnd         INT NOT NULL,
                discount_pct       DECIMAL(5,2) NOT NULL DEFAULT 0,
                delivery_fee_vnd   INT NOT NULL DEFAULT 0,
                address_text       VARCHAR(500) NOT NULL DEFAULT '',
                travel_min         SMALLINT NOT NULL DEFAULT 0,
                lines_json         TEXT NOT NULL,
                created_at         DATETIME NOT NULL,
                scheduled_at       DATETIME NULL,
                incoming_order_id  INT NULL,
                paid_at            DATETIME NULL,
                sepay_id           BIGINT NULL,
                incoming_status    SMALLINT NULL,
                transaction_id     INT NULL,
                transaction_status SMALLINT NULL,
                kitchen_json       TEXT NULL,
                synced_at          DATETIME NULL,
                notified_stage     VARCHAR(16) NOT NULL DEFAULT '',
                draft_json         TEXT NULL,
                dest_lat           DECIMAL(9,6) NULL,
                dest_lng           DECIMAL(9,6) NULL,
                UNIQUE KEY uq_tma_orders_incoming (incoming_order_id),
                UNIQUE KEY uq_tma_orders_sepay (sepay_id),
                KEY idx_tma_orders_user (tg_user_id, id),
                KEY idx_tma_orders_pending (state, pay_method, paid_at, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1001"
        );
        // Columns added after the table first went live.
        foreach (['draft_json' => 'TEXT NULL', 'dest_lat' => 'DECIMAL(9,6) NULL', 'dest_lng' => 'DECIMAL(9,6) NULL'] as $col => $type) {
            if (!$this->db->query("SHOW COLUMNS FROM {$this->t()} LIKE '{$col}'")->fetchAll()) {
                $this->db->getPdo()->exec("ALTER TABLE {$this->t()} ADD COLUMN {$col} {$type}");
            }
        }
    }
}
