<?php

declare(strict_types=1);

namespace App\OnlineOrder\Infrastructure;

use App\Infrastructure\Config;
use App\Infrastructure\Database;
use App\OnlineOrder\Contracts\PaymentAccountSourceInterface;
use App\OnlineOrder\Domain\PaymentAccount;

/**
 * QR payment account in system_meta (set in /admin/payments). Until the
 * owner saves one there, the old .env keys VIETQR_* keep working; if the
 * database can't be read, the .env copy is used too — a settings hiccup
 * must never stop guests from paying.
 */
final class SystemMetaPaymentAccountSource implements PaymentAccountSourceInterface
{
    private const K_BIN  = 'pay_qr_bank_bin';
    private const K_ACC  = 'pay_qr_account_no';
    private const K_NAME = 'pay_qr_account_name';
    private const K_BY   = 'pay_qr_updated_by';
    private const K_AT   = 'pay_qr_updated_at';

    private ?array $row = null;
    private ?Database $conn = null;

    /**
     * @param Database|\Closure():Database $db a closure defers the connection:
     *        Database connects eagerly, and a dead DB must still leave the
     *        checkout on the .env account instead of failing to build.
     */
    public function __construct(private readonly Database|\Closure $db) {}

    private function db(): Database
    {
        return $this->conn ??= ($this->db instanceof \Closure ? ($this->db)() : $this->db);
    }

    public function current(): PaymentAccount
    {
        $r = $this->load();
        if (($r[self::K_BIN] ?? '') !== '' && ($r[self::K_ACC] ?? '') !== '') {
            return new PaymentAccount($r[self::K_BIN], $r[self::K_ACC], $r[self::K_NAME] ?? '');
        }
        return self::fromEnv();
    }

    public function origin(): string
    {
        $r = $this->load();
        if (($r[self::K_BIN] ?? '') !== '' && ($r[self::K_ACC] ?? '') !== '') return 'db';
        return self::fromEnv()->isComplete() ? 'env' : 'none';
    }

    public function lastChange(): ?array
    {
        $r = $this->load();
        return ($r[self::K_AT] ?? '') !== '' ? ['by' => $r[self::K_BY] ?? '', 'at' => $r[self::K_AT]] : null;
    }

    public function save(PaymentAccount $account, string $by): void
    {
        $values = [
            self::K_BIN  => $account->bankBin,
            self::K_ACC  => $account->accountNo,
            self::K_NAME => $account->accountName,
            self::K_BY   => mb_substr($by, 0, 120),
            self::K_AT   => date('Y-m-d H:i:s'),
        ];
        $this->db()->transaction(function () use ($values): void {
            foreach ($values as $k => $v) {
                $this->db()->query(
                    "INSERT INTO {$this->db()->t('system_meta')} (meta_key, meta_value) VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
                    [$k, $v]
                );
            }
        });
        $this->row = $values;
    }

    private function load(): array
    {
        if ($this->row !== null) return $this->row;
        try {
            $keys = [self::K_BIN, self::K_ACC, self::K_NAME, self::K_BY, self::K_AT];
            $rows = $this->db()->query(
                "SELECT meta_key, meta_value FROM {$this->db()->t('system_meta')} WHERE meta_key IN (?, ?, ?, ?, ?)",
                $keys
            )->fetchAll();
            $out = [];
            foreach ($rows as $r) $out[(string)$r['meta_key']] = trim((string)$r['meta_value']);
            return $this->row = $out;
        } catch (\Throwable) {
            return $this->row = [];
        }
    }

    private static function fromEnv(): PaymentAccount
    {
        return new PaymentAccount(
            trim(Config::get('VIETQR_BANK_BIN', '')),
            trim(Config::get('VIETQR_ACCOUNT_NO', '')),
            trim(Config::get('VIETQR_ACCOUNT_NAME', '')),
        );
    }
}
