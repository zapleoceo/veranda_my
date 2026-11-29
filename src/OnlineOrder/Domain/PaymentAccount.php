<?php

declare(strict_types=1);

namespace App\OnlineOrder\Domain;

/**
 * Where guests send money for QR payments (/order, /onlineorder): bank,
 * account and the holder name printed on the VietQR.
 *
 * For automatic reconciliation the account must be one SePay watches
 * (Veranda: the BIDV virtual account 96247VQ9UU).
 */
final class PaymentAccount
{
    /**
     * NAPAS bank BIN => [VietQR deeplink code, name]. The banks guests and
     * the restaurant actually use; BIN is what the QR encodes.
     */
    public const BANKS = [
        '970418' => ['bidv', 'BIDV'],
        '970436' => ['vcb',  'Vietcombank'],
        '970407' => ['tcb',  'Techcombank'],
        '970422' => ['mb',   'MB Bank'],
        '970415' => ['icb',  'VietinBank'],
        '970416' => ['acb',  'ACB'],
        '970432' => ['vpb',  'VPBank'],
        '970423' => ['tpb',  'TPBank'],
        '970403' => ['stb',  'Sacombank'],
        '970441' => ['vib',  'VIB'],
        '970426' => ['msb',  'MSB'],
        '970443' => ['shb',  'SHB'],
    ];

    public function __construct(
        public readonly string $bankBin,
        public readonly string $accountNo,
        public readonly string $accountName,
    ) {}

    public static function empty(): self
    {
        return new self('', '', '');
    }

    public function isComplete(): bool
    {
        return $this->bankBin !== '' && $this->accountNo !== '';
    }

    public function bankCode(): string
    {
        return self::BANKS[$this->bankBin][0] ?? '';
    }

    public function bankName(): string
    {
        return self::BANKS[$this->bankBin][1] ?? $this->bankBin;
    }

    /**
     * Normalised and checked input from the admin form.
     *
     * @throws \InvalidArgumentException with a human message (Russian, admin UI)
     */
    public static function fromInput(string $bin, string $account, string $name): self
    {
        $bin = trim($bin);
        $account = strtoupper(preg_replace('/\s+/', '', $account) ?? '');
        // VietQR prints the holder in capitals without diacritics.
        $name = strtoupper(trim(preg_replace('/\s+/', ' ', self::stripDiacritics($name)) ?? ''));

        if (!isset(self::BANKS[$bin])) {
            throw new \InvalidArgumentException('Выберите банк из списка');
        }
        if (!preg_match('/^[A-Z0-9]{4,30}$/', $account)) {
            throw new \InvalidArgumentException('Номер счёта: только латинские буквы и цифры, от 4 до 30 знаков');
        }
        if ($name !== '' && !preg_match('/^[A-Z0-9 .\-]{2,50}$/', $name)) {
            throw new \InvalidArgumentException('Имя владельца: латиницей, до 50 знаков, как в банке');
        }
        return new self($bin, $account, $name);
    }

    /** Vietnamese letters => ASCII; works without the intl extension. */
    private const VI = [
        'a' => 'àáảãạăằắẳẵặâầấẩẫậ', 'e' => 'èéẻẽẹêềếểễệ', 'i' => 'ìíỉĩị',
        'o' => 'òóỏõọôồốổỗộơờớởỡợ', 'u' => 'ùúủũụưừứửữự', 'y' => 'ỳýỷỹỵ', 'd' => 'đ',
    ];

    private static function stripDiacritics(string $s): string
    {
        $map = [];
        foreach (self::VI as $ascii => $letters) {
            foreach (mb_str_split($letters) as $ch) {
                $map[$ch] = $ascii;
                $map[mb_strtoupper($ch)] = strtoupper($ascii);
            }
        }
        $s = strtr($s, $map);
        if (class_exists(\Normalizer::class)) {
            $s = preg_replace('/\p{Mn}+/u', '', (string)\Normalizer::normalize($s, \Normalizer::FORM_D)) ?? $s;
        }
        return $s;
    }
}
