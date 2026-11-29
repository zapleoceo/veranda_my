<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Infrastructure\OrderAppConfig;
use App\Infrastructure\Database;
use App\OnlineOrder\Contracts\PaymentAccountSourceInterface;
use App\OnlineOrder\Domain\PaymentAccount;
use App\OnlineOrder\Infrastructure\OnlineOrderConfig;
use App\OnlineOrder\Infrastructure\SystemMetaPaymentAccountSource;
use PHPUnit\Framework\TestCase;

final class PaymentAccountTest extends TestCase
{
    private const ENV = ['VIETQR_BANK_BIN', 'VIETQR_ACCOUNT_NO', 'VIETQR_ACCOUNT_NAME', 'TMA_BANK_CODE'];
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (self::ENV as $k) {
            $this->saved[$k] = $_ENV[$k] ?? null;
            unset($_ENV[$k]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $k => $v) {
            if ($v === null) unset($_ENV[$k]); else $_ENV[$k] = $v;
        }
    }

    private function env(string $bin, string $acc, string $name = ''): void
    {
        $_ENV['VIETQR_BANK_BIN'] = $bin;
        $_ENV['VIETQR_ACCOUNT_NO'] = $acc;
        $_ENV['VIETQR_ACCOUNT_NAME'] = $name;
    }

    /** A Database double answering the SELECT with $rows (or throwing) and recording writes. */
    private function db(array|\Throwable $rows, array &$writes = []): Database
    {
        $db = $this->createMock(Database::class);
        $db->method('t')->willReturnArgument(0);
        $db->method('transaction')->willReturnCallback(fn(callable $fn) => $fn());
        $db->method('query')->willReturnCallback(function (string $sql, array $p = []) use ($rows, &$writes) {
            if (str_starts_with(ltrim($sql), 'INSERT')) {
                $writes[$p[0]] = $p[1];
                return $this->createMock(\PDOStatement::class);
            }
            if ($rows instanceof \Throwable) throw $rows;
            $st = $this->createMock(\PDOStatement::class);
            $st->method('fetchAll')->willReturn(array_map(
                fn($k, $v) => ['meta_key' => $k, 'meta_value' => $v], array_keys($rows), $rows
            ));
            return $st;
        });
        return $db;
    }

    // ─── PaymentAccount ───────────────────────────────────────────

    public function test_input_is_normalised_for_the_qr(): void
    {
        $a = PaymentAccount::fromInput(' 970418 ', '9624 7vq9uu', '  Bokarev   Stanislav ');
        $this->assertSame('970418', $a->bankBin);
        $this->assertSame('96247VQ9UU', $a->accountNo);
        $this->assertSame('BOKAREV STANISLAV', $a->accountName);
        $this->assertSame('bidv', $a->bankCode());
        $this->assertSame('BIDV', $a->bankName());
    }

    public function test_vietnamese_holder_name_loses_diacritics(): void
    {
        $this->assertSame('NGUYEN VAN DUC', PaymentAccount::fromInput('970436', '0123456789', 'Nguyễn Văn Đức')->accountName);
    }

    public function test_name_is_optional(): void
    {
        $this->assertSame('', PaymentAccount::fromInput('970436', '0123456789', '')->accountName);
    }

    /** @return array<string, array{string,string,string}> */
    public static function badInput(): array
    {
        return [
            'unknown bank'      => ['123456', '0123456789', 'A B'],
            'empty account'     => ['970418', '', 'A B'],
            'short account'     => ['970418', '123', 'A B'],
            'symbols in account'=> ['970418', '0123-4567', 'A B'],
            'cyrillic name'     => ['970418', '0123456789', 'Бокарев'],
            'too long name'     => ['970418', '0123456789', str_repeat('A', 51)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badInput')]
    public function test_bad_input_is_rejected(string $bin, string $acc, string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PaymentAccount::fromInput($bin, $acc, $name);
    }

    // ─── SystemMetaPaymentAccountSource ───────────────────────────

    public function test_saved_account_wins_over_env(): void
    {
        $this->env('970436', 'OLDACC', 'OLD');
        $src = new SystemMetaPaymentAccountSource($this->db([
            'pay_qr_bank_bin' => '970418', 'pay_qr_account_no' => '96247VQ9UU', 'pay_qr_account_name' => 'BOKAREV STANISLAV',
            'pay_qr_updated_by' => 'owner@x', 'pay_qr_updated_at' => '2026-11-29 12:00:00',
        ]));
        $this->assertSame('96247VQ9UU', $src->current()->accountNo);
        $this->assertSame('db', $src->origin());
        $this->assertSame(['by' => 'owner@x', 'at' => '2026-11-29 12:00:00'], $src->lastChange());
    }

    public function test_env_is_used_until_something_is_saved(): void
    {
        $this->env('970436', 'OLDACC', 'OLD');
        $src = new SystemMetaPaymentAccountSource($this->db([]));
        $this->assertSame('OLDACC', $src->current()->accountNo);
        $this->assertSame('env', $src->origin());
        $this->assertNull($src->lastChange());
    }

    public function test_half_saved_account_is_ignored(): void
    {
        $this->env('970436', 'OLDACC');
        $src = new SystemMetaPaymentAccountSource($this->db(['pay_qr_bank_bin' => '970418', 'pay_qr_account_no' => '']));
        $this->assertSame('970436', $src->current()->bankBin);
    }

    public function test_database_failure_falls_back_to_env(): void
    {
        $this->env('970436', 'OLDACC');
        $src = new SystemMetaPaymentAccountSource($this->db(new \PDOException('gone away')));
        $this->assertSame('OLDACC', $src->current()->accountNo);
    }

    public function test_unreachable_database_at_connect_time_falls_back_to_env(): void
    {
        $this->env('970436', 'OLDACC');
        $src = new SystemMetaPaymentAccountSource(fn() => throw new \RuntimeException('Database connection failed'));
        $this->assertSame('OLDACC', (new OnlineOrderConfig($src))->vietQrAccountNo());
        $this->assertSame('env', $src->origin());
    }

    public function test_nothing_configured(): void
    {
        $src = new SystemMetaPaymentAccountSource($this->db([]));
        $this->assertSame('none', $src->origin());
        $this->assertFalse($src->current()->isComplete());
    }

    public function test_save_writes_every_key_and_is_read_back_at_once(): void
    {
        $writes = [];
        $src = new SystemMetaPaymentAccountSource($this->db([], $writes));
        $src->save(new PaymentAccount('970418', '96247VQ9UU', 'BOKAREV STANISLAV'), 'owner@x');

        $this->assertSame('970418', $writes['pay_qr_bank_bin']);
        $this->assertSame('96247VQ9UU', $writes['pay_qr_account_no']);
        $this->assertSame('BOKAREV STANISLAV', $writes['pay_qr_account_name']);
        $this->assertSame('owner@x', $writes['pay_qr_updated_by']);
        $this->assertArrayHasKey('pay_qr_updated_at', $writes);
        $this->assertSame('96247VQ9UU', $src->current()->accountNo);
        $this->assertSame('db', $src->origin());
    }

    // ─── Consumers ────────────────────────────────────────────────

    private function fixed(PaymentAccount $a): PaymentAccountSourceInterface
    {
        return new class($a) implements PaymentAccountSourceInterface {
            public function __construct(private PaymentAccount $a) {}
            public function current(): PaymentAccount { return $this->a; }
            public function origin(): string { return 'db'; }
            public function lastChange(): ?array { return null; }
            public function save(PaymentAccount $account, string $by): void { $this->a = $account; }
        };
    }

    public function test_checkout_config_reads_the_admin_account(): void
    {
        $this->env('970436', 'OLDACC');
        $cfg = new OnlineOrderConfig($this->fixed(new PaymentAccount('970418', '96247VQ9UU', 'BOKAREV STANISLAV')));
        $this->assertSame('970418', $cfg->vietQrBankBin());
        $this->assertSame('96247VQ9UU', $cfg->vietQrAccountNo());
        $this->assertSame('BOKAREV STANISLAV', $cfg->vietQrAccountName());
        $this->assertSame('bidv', (new OrderAppConfig($cfg))->bankCode());
    }

    public function test_config_without_a_source_keeps_reading_env(): void
    {
        $this->env('970422', 'MBACC');
        $cfg = new OnlineOrderConfig();
        $this->assertSame('MBACC', $cfg->vietQrAccountNo());
        $this->assertSame('mb', (new OrderAppConfig($cfg))->bankCode());
    }

    public function test_explicit_bank_code_still_overrides(): void
    {
        $_ENV['TMA_BANK_CODE'] = 'BIDV';
        $cfg = new OnlineOrderConfig($this->fixed(new PaymentAccount('970436', 'X1234', '')));
        $this->assertSame('bidv', (new OrderAppConfig($cfg))->bankCode());
    }
}
