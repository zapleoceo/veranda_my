<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure;

use App\Infrastructure\Config;
use App\Infrastructure\HttpClient;

/**
 * The bank accounts connected to SePay, and the virtual accounts (VA) seen
 * on them — the only places a guest's QR may send money, because SePay is
 * what confirms the transfer. Read from my.sepay.vn (SEPAY_API_TOKEN).
 */
final class SepayAccounts
{
    public function __construct(private readonly ?HttpClient $http = null) {}

    /**
     * @throws SepayAccountsUnavailable no token, or SePay gave no account list
     * @return list<array{id:string, bank:string, bin:string, number:string, holder:string, label:string, vas:list<string>}>
     */
    public function list(): array
    {
        $token = trim(Config::get('SEPAY_API_TOKEN', ''));
        if ($token === '') throw SepayAccountsUnavailable::noToken();
        $http = $this->http ?? new HttpClient(timeoutSeconds: 10);
        $headers = ['Authorization: Bearer ' . $token];
        $acc = $http->getJsonWithHeaders('https://my.sepay.vn/userapi/bankaccounts/list', [], $headers);
        // An error (bad token, limit) also comes as JSON, just without the list.
        if (!is_array($acc['bankaccounts'] ?? null)) throw SepayAccountsUnavailable::noAnswer();
        // VAs are only visible on transactions: collect those of the last ones.
        $tx = $http->getJsonWithHeaders('https://my.sepay.vn/userapi/transactions/list', ['limit' => 500], $headers) ?? [];
        $vas = [];
        foreach ((array)($tx['transactions'] ?? []) as $t) {
            $va = trim((string)($t['sub_account'] ?? ''));
            if ($va !== '') $vas[(string)($t['account_number'] ?? '')][$va] = true;
        }
        $out = [];
        foreach ($acc['bankaccounts'] as $a) {
            if ((string)($a['active'] ?? '1') !== '1') continue;
            $number = (string)($a['account_number'] ?? '');
            $out[] = [
                'id'     => (string)($a['id'] ?? ''),
                'bank'   => (string)($a['bank_short_name'] ?? ''),
                'bin'    => (string)($a['bank_bin'] ?? ''),
                'number' => $number,
                'holder' => strtoupper(trim((string)($a['account_holder_name'] ?? ''))),
                'label'  => trim((string)($a['label'] ?? '')),
                'vas'    => array_keys($vas[$number] ?? []),
            ];
        }
        return $out;
    }
}
