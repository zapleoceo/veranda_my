<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\GuestDirectoryInterface;
use App\Delivery\Domain\GuestProfile;
use App\OnlineOrder\Services\PosterIncomingOrderWriter;
use App\Payday3\Contracts\PosterApiProviderInterface;

/**
 * Guest cards straight from Poster (verified live, Nov 2026):
 *   - clients.getClients&phone=<digits> is an exact phone match
 *     (phone_number= is silently ignored);
 *   - the name is set only through client_name, stored "Last First";
 *   - dash.getTransactions filters by client with type=clients&id=<id>
 *     (client_id= is ignored).
 */
final class PosterGuestDirectory implements GuestDirectoryInterface
{
    public function __construct(
        private readonly PosterApiProviderInterface $poster,
        private readonly int                        $newClientGroupId,
    ) {}

    public function findByPhone(string $phone): ?GuestProfile
    {
        $digits = self::digits($phone);
        if (strlen($digits) < 8) return null;
        $rows = $this->poster->client()->request('clients.getClients', ['phone' => $digits, 'num' => 5], 'GET');
        foreach ((array)$rows as $r) {
            if (!is_array($r) || (string)($r['delete'] ?? '0') === '1') continue;
            // Belt and braces: accept only an exact digits match.
            if (self::digits((string)($r['phone_number'] ?? $r['phone'] ?? '')) !== $digits) continue;
            return GuestProfile::fromPoster($r);
        }
        return null;
    }

    public function get(int $clientId): ?GuestProfile
    {
        if ($clientId <= 0) return null;
        try {
            $resp = $this->poster->client()->request('clients.getClient', ['client_id' => $clientId], 'GET');
        } catch (\Exception $e) {
            // The legacy client wraps a 2xx Poster API error with this envelope.
            // Only an explicit missing/deleted client is equivalent to no card.
            // An auth, HTTP or transport failure must keep the existing link.
            if (preg_match(
                '~^Poster API Error: (?:\d+: )?(?:client (?:not found|does not exist|(?:was )?deleted)|клиент не найден|клієнта не знайдено)\.? \(http=2\d{2}, method=clients\.getClient, params=~iu',
                $e->getMessage(),
            ) === 1) return null;
            throw $e;
        }
        $row = is_array($resp) && isset($resp[0]) && is_array($resp[0]) ? $resp[0] : $resp;
        if (!is_array($row) || (int)($row['client_id'] ?? 0) !== $clientId) return null;
        if ((string)($row['delete'] ?? '0') === '1') return null;
        return GuestProfile::fromPoster($row);
    }

    public function create(string $firstName, string $lastName, string $phone): int
    {
        // Written the way people say it ("Дмитрий Z"); Poster stores the first
        // word as lastname, and GuestProfile::displayName() reads it back intact.
        $name = PosterIncomingOrderWriter::posterSafe(trim($firstName . ' ' . $lastName));
        $resp = $this->poster->client()->request('clients.createClient', [
            'client_name'             => $name !== '' ? $name : 'Гость Telegram',
            'client_groups_id_client' => $this->newClientGroupId,
            'phone'                   => self::international($phone),
        ], 'POST');
        $id = is_array($resp) ? (int)($resp[0] ?? $resp['client_id'] ?? 0) : (int)$resp;
        if ($id <= 0) {
            throw new \RuntimeException('Poster: client not created');
        }
        return $id;
    }

    /**
     * clients.updateClient resets contact fields that are not sent: saving
     * only email + birthday wiped a Founders card's phone to «0». So every
     * update re-sends the card's current phone, email and birthday, and
     * only then applies what the guest changed.
     */
    public function update(int $clientId, array $fields): void
    {
        $fields = array_intersect_key($fields, array_flip(['name', 'email', 'birthday', 'comment']));
        if ($fields === []) return;

        $rows = $this->poster->client()->request('clients.getClient', ['client_id' => $clientId], 'GET');
        $cur = is_array($rows) ? ($rows[0] ?? $rows) : null;
        if (!is_array($cur) || (int)($cur['client_id'] ?? 0) !== $clientId) {
            throw new \RuntimeException('Poster: client ' . $clientId . ' not readable, update skipped');
        }
        $params = self::updateParams($clientId, $cur, $fields);
        try {
            $this->poster->client()->request('clients.updateClient', $params, 'POST');
        } catch (\Throwable $e) { // the Poster client throws its own exception class
            // Poster bug (checked live 2026-12-01): a card with a foreign
            // number (+380…) can't be saved with its own phone — error 167
            // «phone already exists» — while +84 numbers can. Without the
            // phone Poster wipes it. So: save the fields without the phone,
            // then put the same phone back (now nobody «has» it).
            if (!isset($params['phone']) || !str_contains($e->getMessage(), '167')) throw $e;
            $phoneless = $params;
            unset($phoneless['phone']);
            $this->poster->client()->request('clients.updateClient', $phoneless, 'POST');
            try {
                $this->poster->client()->request('clients.updateClient', $params, 'POST');
            } catch (\Throwable) {
                $this->poster->client()->request('clients.updateClient', $params, 'POST'); // the phone must come back
            }
        }
    }

    /** @internal public for tests */
    public static function updateParams(int $clientId, array $current, array $fields): array
    {
        $params = ['client_id' => $clientId];
        $phone = self::digits((string)($current['phone_number'] ?? $current['phone'] ?? ''));
        if (strlen($phone) >= 6) $params['phone'] = '+' . $phone;

        $birthday = substr(trim((string)($current['birthday'] ?? '')), 0, 10);
        $params['email'] = trim((string)($current['email'] ?? ''));
        if ($birthday !== '' && !str_starts_with($birthday, '0000')) $params['birthday'] = $birthday;

        if (array_key_exists('name', $fields)) {
            $params['client_name'] = PosterIncomingOrderWriter::posterSafe((string)$fields['name']);
        }
        if (array_key_exists('email', $fields)) {
            $params['email'] = (string)$fields['email'];
        }
        if (array_key_exists('birthday', $fields)) {
            $params['birthday'] = (string)($fields['birthday'] ?? '');
        }
        if (array_key_exists('comment', $fields)) {
            $params['comment'] = PosterIncomingOrderWriter::posterSafe((string)$fields['comment']);
        }
        return $params;
    }

    public function checks(int $clientId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->poster->client()->request('dash.getTransactions', [
            'dateFrom'         => $from->format('Ymd'),
            'dateTo'           => $to->format('Ymd'),
            'type'             => 'clients',
            'id'               => $clientId,
            'status'           => 2,
            'include_products' => 'true',
        ], 'GET');

        $out = [];
        foreach ((array)$rows as $r) {
            if (!is_array($r)) continue;
            // type=clients already filters; the extra check guards against a
            // Poster regression silently returning everyone's checks.
            if ((int)($r['client_id'] ?? 0) !== $clientId) continue;
            $products = [];
            foreach ((array)($r['products'] ?? []) as $p) {
                if (!is_array($p)) continue;
                $pid = (int)($p['product_id'] ?? 0);
                if ($pid <= 0) continue;
                $products[] = [
                    'product_id' => $pid,
                    'name'       => trim((string)($p['product_name'] ?? '')),
                    'count'      => (float)($p['num'] ?? $p['count'] ?? 1),
                ];
            }
            $out[] = [
                'transaction_id' => (int)($r['transaction_id'] ?? 0),
                'closed_at'      => (string)($r['date_close_date'] ?? ''),
                'sum_vnd'        => (int)round(((float)($r['payed_sum'] ?? $r['sum'] ?? 0)) / 100),
                'service_mode'   => (int)($r['service_mode'] ?? 1),
                'products'       => $products,
            ];
        }
        usort($out, static fn(array $a, array $b) => strcmp($b['closed_at'], $a['closed_at']));
        return $out;
    }

    /**
     * createClient wants the international form. Bare digits are read as a
     * Vietnamese number, so «94766056242» (Sri Lanka) fails with error 37
     * while «+94766056242» is stored as «+94 76 605 6242». Telegram always
     * gives the full number with the country code.
     */
    public static function international(string $phone): string
    {
        $d = self::digits($phone);
        return $d === '' ? '' : '+' . $d;
    }

    private static function digits(string $s): string
    {
        return preg_replace('/\D+/', '', $s) ?? '';
    }
}
