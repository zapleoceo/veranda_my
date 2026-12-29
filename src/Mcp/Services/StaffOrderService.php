<?php
declare(strict_types=1);

namespace App\Mcp\Services;

use App\Delivery\Contracts\GuestDirectoryInterface;
use App\Delivery\Contracts\PosterOrderFeedInterface;
use App\Delivery\Domain\GuestProfile;
use App\Delivery\Domain\OrderStage;
use App\Delivery\Services\PosterOrderFeed;
use App\Mcp\Contracts\StaffOrderContextInterface;
use App\Mcp\Domain\Caller;
use App\Mcp\Domain\ToolError;
use App\Order\Contracts\OpenChecksProviderInterface;
use App\Order\Contracts\OrdersServiceInterface;
use App\Order\Contracts\PosterLocationProviderInterface;
use App\Order\Contracts\PosterMenuProviderInterface;
use App\Order\Domain\CartLine;
use App\Order\Services\CartPricer;
use App\OnlineOrder\Services\PosterIncomingOrderWriter;
use App\Payday3\Contracts\NamedLockInterface;
use App\Payday3\Contracts\PosterApiProviderInterface;

/** Manager's neworder surface. No deposit or payment mutations. */
final class StaffOrderService
{
    public function __construct(
        private readonly StaffOrderContextInterface $context,
        private readonly OrdersServiceInterface $orders,
        private readonly OpenChecksProviderInterface $checks,
        private readonly PosterLocationProviderInterface $locations,
        private readonly PosterMenuProviderInterface $menu,
        private readonly GuestDirectoryInterface $guests,
        private readonly PosterOrderFeedInterface $feed,
        private readonly PosterApiProviderInterface $poster,
        private readonly NamedLockInterface $lock,
    ) {}

    /** Only name and ID, never guest contact/profile or balance data. */
    public function lookup(Caller $caller, string $name): array
    {
        $userId = $this->context->userId($caller, false);
        $name = self::normalName($name);
        if (mb_strlen($name) < 3 || mb_strlen($name) > 120) throw new ToolError('Enter a guest name (3–120 characters).');
        $this->context->reserveGuestLookup($userId);
        // The list API may ignore a search parameter. Filter locally and disclose
        // that this is bounded; never treat an incomplete result as unique.
        $rows = $this->poster->client()->request('clients.getClients', ['num' => 1000], 'GET');
        if (!is_array($rows) || !array_is_list($rows)) throw new ToolError('Guest directory unavailable.');
        $matches = [];
        foreach ($rows as $row) {
            if (!is_array($row) || (string)($row['delete'] ?? '0') === '1') continue;
            $guest = GuestProfile::fromPoster($row);
            if ($guest->clientId > 0 && $guest->displayName() !== ''
                && preg_match('/(?:^|[^\\p{L}\\p{N}])' . preg_quote($name, '/') . '/u', self::normalName($guest->displayName()))) {
                $matches[$guest->clientId] = ['client_id' => $guest->clientId, 'name' => $guest->displayName()];
                if (count($matches) > 5) {
                    return ['guests' => [], 'truncated' => true, 'refine_name' => true];
                }
            }
        }
        return ['guests' => array_values($matches), 'truncated' => count($rows) >= 1000];
    }

    public function openChecks(Caller $caller, int $spotId, int $tableId): array
    {
        $this->context->userId($caller, false);
        $this->table($spotId, $tableId);
        $result = [];
        foreach ($this->checks->fetchForTable($spotId, $tableId) as $check) {
            $clientId = $check->clientId;
            $name = null;
            if ($clientId === null) {
                try {
                    $row = $this->transaction($check->transactionId);
                    $liveId = PosterOrderFeed::clientId($row);
                    if ($liveId !== null && $this->matches($row, $spotId, $tableId, $check->transactionId, $liveId, true)) {
                        $clientId = $liveId;
                    }
                } catch (\Throwable) { /* No guess from the last check or another table. */ }
            }
            if (($clientId ?? 0) > 0) {
                try { $name = $this->guests->get($clientId)?->displayName(); }
                catch (\Throwable) { /* ID is known; name is unknown. */ }
            }
            $result[] = $check->toJson() + ['spot_id' => $spotId, 'table_id' => $tableId,
                'client_id' => $clientId, 'guest_name' => $name];
        }
        return ['checks' => $result];
    }

    /**
     * Open dine-in checks of one verified guest at one venue, to pick the append
     * target without walking tables. Asks Poster for this guest only and never
     * returns a row that does not carry the guest's ID.
     */
    public function guestOpenChecks(Caller $caller, int $spotId, ?int $clientId): array
    {
        $userId = $this->context->userId($caller, false);
        if (!in_array($spotId, array_map(static fn($s) => $s->id, $this->locations->fetchAll()['spots']), true)) {
            throw new ToolError('Unknown venue.');
        }
        $own = $this->context->ownGuestId($userId);
        $guest = $clientId ?? $own;
        if ($guest === null) {
            throw new ToolError('Your own guest card is not linked in the Mini App. Ask which guest is meant.');
        }
        if ($guest <= 0) throw new ToolError('Select an existing guest ID.');
        if ($guest !== $own) {
            $this->context->reserveGuestLookup($userId);
            if ($this->guests->get($guest)?->clientId !== $guest) throw new ToolError('Guest ID not found.');
        }
        $today = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Ho_Chi_Minh'));
        $rows = $this->poster->client()->request('dash.getTransactions', [
            'dateFrom' => $today->modify('-30 days')->format('Ymd'), 'dateTo' => $today->format('Ymd'),
            'type' => 'clients', 'id' => $guest, 'status' => 1, 'service_mode' => 1,
            'include_products' => 'false', 'include_history' => 'false', 'timezone' => 'client',
        ], 'GET');
        if (!is_array($rows) || !array_is_list($rows)) throw new ToolError('Open checks unavailable.');

        $checks = [];
        $unconfirmed = false;
        foreach ($rows as $row) {
            if (!is_array($row)) { $unconfirmed = true; continue; }
            $owner = PosterOrderFeed::clientId($row);
            if ($owner !== null && $owner !== $guest) continue; // never disclose another guest's check
            // Validate the raw values before any comparison: a cast would read '1x' as 1 and 17.5 as 17.
            $status = self::wholeNumber($row['status'] ?? null);
            $mode = self::wholeNumber($row['service_mode'] ?? null);
            $venue = self::wholeNumber($row['spot_id'] ?? null);
            if (($status !== null && $status !== 1) || ($mode !== null && $mode !== 1)
                || ($venue !== null && $venue !== $spotId)) continue;
            $tx = self::wholeNumber($row['transaction_id'] ?? null) ?? 0;
            $table = self::wholeNumber($row['table_id'] ?? null) ?? 0;
            // A missing or malformed field proves nothing: only a row stating all of them is a target.
            if ($owner === null || $status === null || $mode === null || $venue === null
                || $tx <= 0 || $table <= 0) { $unconfirmed = true; continue; }
            $checks[] = ['transaction_id' => $tx, 'spot_id' => $spotId, 'table_id' => $table,
                'opened_at' => (string)($row['date_start'] ?? ''),
                'sum' => is_numeric($row['sum'] ?? null) ? (int)round(((float)$row['sum']) / 100) : null];
        }
        $match = count($checks) > 1 ? 'several' : ($unconfirmed ? 'unconfirmed' : ($checks === [] ? 'none' : 'one'));
        return ['client_id' => $guest, 'own_card' => $guest === $own, 'match' => $match, 'checks' => $checks];
    }

    public function create(Caller $caller, string $id, int $spot, int $table, int $guest, array $items, string $comment, int $max): array
    {
        $lines = self::lines($items, $comment);
        if ($guest <= 0) throw new ToolError('Select an existing guest ID.');
        return $this->write($caller, $id, ['create', $spot, $table, $guest, $items, $comment, $max],
            function (int $userId, callable $markSent) use ($caller, $id, $spot, $table, $guest, $lines, $comment, $max): array {
                $this->table($spot, $table);
                $card = $this->guests->get($guest);
                if ($card === null || $card->clientId !== $guest) throw new ToolError('Guest ID not found.');
                $total = $this->price($lines, $max);
                $marker = self::marker($userId, $id);
                $base = ['request_id' => $id, 'operation' => 'create', 'spot_id' => $spot,
                    'table_id' => $table, 'client_id' => $guest, 'menu_total_vnd' => $total];
                // Recheck rights immediately before external mutation. Claim
                // precedes this call and survives a transport/process failure.
                $this->context->userId($caller, true);
                try {
                    $markSent();
                    $created = $this->orders->createOrder($spot, $table, $marker . "\n" . $comment, $lines, $guest);
                    $incomingId = (int)($created['order_id'] ?? 0);
                    if ($incomingId <= 0) return $base + ['state' => 'check_required'];
                } catch (\Throwable) {
                    return $base + ['state' => 'check_required'];
                }
                return $this->proveCreate($base + ['poster_incoming_id' => $incomingId]);
            });
    }

    public function append(Caller $caller, string $id, int $spot, int $table, int $tx, int $guest, array $items, string $comment, int $max): array
    {
        $lines = self::lines($items, $comment);
        if ($guest <= 0 || $tx <= 0) throw new ToolError('Select explicit check and guest IDs.');
        return $this->write($caller, $id, ['append', $spot, $table, $tx, $guest, $items, $comment, $max],
            function (int $userId, callable $markSent) use ($caller, $id, $spot, $table, $tx, $guest, $lines, $comment, $max): array {
                return $this->lock->synchronized('mcp_neworder_check_' . $tx, 4, function () use ($caller, $id, $spot, $table, $tx, $guest, $lines, $comment, $max, $markSent): array {
                    $tablet = $this->table($spot, $table);
                    $total = $this->price($lines, $max);
                    $current = $this->transaction($tx);
                    if (!$this->matches($current, $spot, $table, $tx, $guest, true)) {
                        throw new ToolError('Check no longer open or table/guest does not match.');
                    }
                    $before = $this->quantities($tx);
                    $hasNotes = trim($comment) !== '' || (bool)array_filter($lines, static fn(CartLine $l): bool => $l->comment !== '');
                    // The old neworder service replaces the transaction comment.
                    // Preserve an existing note instead of overwriting it.
                    $note = '';
                    $oldComment = null;
                    if ($hasNotes) {
                        $oldComment = self::checkComment($current);
                        if ($oldComment === null) {
                            throw new ToolError('Current check comment unavailable; cannot preserve it safely.');
                        }
                        $note = trim($oldComment . "\n" . $comment);
                        self::assertPosterNote($note);
                    }
                    $expected = [];
                    $simple = true;
                    foreach ($lines as $line) {
                        $expected[$line->productId] = ($expected[$line->productId] ?? 0) + $line->count;
                        if ($line->modificatorId > 0 || $line->modifications !== []) $simple = false;
                    }
                    $base = ['request_id' => $id, 'operation' => 'append', 'spot_id' => $spot, 'table_id' => $table,
                        'transaction_id' => $tx, 'client_id' => $guest, 'menu_total_vnd' => $total];
                    $this->context->userId($caller, true);
                    // Recheck even after read of products and cost: the POS could
                    // have closed or moved the check during these reads.
                    $latest = $this->transaction($tx);
                    if (!$this->matches($latest, $spot, $table, $tx, $guest, true)
                        || ($hasNotes && self::checkComment($latest) !== $oldComment)) {
                        throw new ToolError('Check changed before append; nothing sent.');
                    }
                    $this->context->userId($caller, true);
                    try {
                        $markSent();
                        $written = $this->orders->appendToTransaction($spot, $tablet, $tx, $note, $lines);
                        if ((int)($written['added'] ?? 0) !== count($lines)) return $base + ['state' => 'check_required'];
                        $after = $this->quantities($tx);
                        $checkVerified = $this->matches($this->transaction($tx), $spot, $table, $tx, $guest, false);
                        $quantitiesVerified = true;
                        foreach ($expected as $pid => $quantity) {
                            if (abs(($after[$pid] ?? 0) - ($before[$pid] ?? 0) - $quantity) > 0.0001) $quantitiesVerified = false;
                        }
                        // The product summary has no reliable add-on receipt.
                        // Never claim modifier read-back from quantity alone.
                        $verified = $simple && $checkVerified && $quantitiesVerified;
                    } catch (\Throwable) {
                        return $base + ['state' => 'check_required'];
                    }
                    return $base + ['state' => $verified ? 'verified' : 'check_required',
                        'poster_accepted' => true, 'check_verified' => $checkVerified,
                        'quantities_verified' => $quantitiesVerified, 'items_verified' => $verified];
                });
            });
    }

    public function status(Caller $caller, string $id): array
    {
        $user = $this->context->userId($caller, false);
        self::validId($id);
        $result = $this->context->status($user, self::key($id));
        $result['request_id'] = $id;
        if (($result['operation'] ?? '') === 'create' && isset($result['poster_incoming_id'])) {
            return $this->proveCreate($result);
        }
        if (($result['state'] ?? '') === 'check_required' && !isset($result['operation'])) {
            // Crash after reserving key but before recording result: the marker
            // can prove an incoming ID, not its expected guest/table.
            try {
                $found = $this->feed->findIncomingByMarker(self::marker($user, $id));
                if ($found !== null) $result['poster_incoming_id'] = $found;
            } catch (\Throwable) {}
        } elseif (($result['operation'] ?? '') === 'create' && !isset($result['poster_incoming_id'])) {
            try {
                $found = $this->feed->findIncomingByMarker(self::marker($user, $id));
                if ($found !== null) return $this->proveCreate($result + ['poster_incoming_id' => $found]);
            } catch (\Throwable) {}
        }
        return $result;
    }

    private function write(Caller $caller, string $id, array $payload, callable $send): array
    {
        $userId = $this->context->userId($caller, true);
        self::validId($id);
        $key = self::key($id);
        $fingerprint = hash('sha256', json_encode(['staff_order_v1', $payload], JSON_THROW_ON_ERROR));
        $prior = $this->context->claim($userId, $key, $fingerprint);
        if ($prior !== null) return $this->status($caller, $id);
        $sent = false;
        try {
            $result = $send($userId, static function () use (&$sent): void { $sent = true; });
        } catch (ToolError $e) {
            $result = $sent ? ['request_id' => $id, 'state' => 'check_required']
                : ['request_id' => $id, 'state' => 'rejected', 'error' => $e->getMessage()];
        } catch (\Throwable) {
            $result = ['request_id' => $id, 'state' => $sent ? 'check_required' : 'not_sent'];
            if (!$sent) $result['message'] = 'Order was not sent. Retry with the same request_id.';
        }
        try {
            $this->context->finish($userId, $key, $result);
        } catch (\Throwable) {
            // The reserved receipt still prevents a second submission; never
            // report an ordinary error that could prompt a new request ID.
            return array_replace($result, ['state' => 'check_required',
                'message' => 'Receipt not finalized. Check status with the same request_id; do not use a new key.']);
        }
        return $result;
    }

    private function proveCreate(array $base): array
    {
        $base['state'] = 'check_required';
        try {
            $incoming = $this->feed->incomingOrder((int)$base['poster_incoming_id']);
            if ($incoming === null || ($incoming['status'] ?? null) === OrderStage::INCOMING_REJECTED) {
                return $base;
            }
            $base['incoming_guest_verified'] = $incoming !== null && ($incoming['client_id'] ?? null) === $base['client_id'];
            $tx = $incoming['transaction_id'] ?? null;
            if (is_int($tx) && $tx > 0) {
                $base['transaction_id'] = $tx;
                $base['check_verified'] = $this->matches($this->transaction($tx), $base['spot_id'], $base['table_id'], $tx, $base['client_id'], false);
                if ($base['incoming_guest_verified'] && $base['check_verified']) $base['state'] = 'verified';
            } elseif ($base['incoming_guest_verified']) {
                $base['state'] = 'accepted'; // incoming order exists; POS check may not yet exist.
            }
        } catch (\Throwable) { /* read failure cannot justify another write */ }
        return $base;
    }

    private function table(int $spot, int $table): int
    {
        $tree = $this->locations->fetchAll();
        $spotRow = null;
        foreach ($tree['spots'] as $s) if ($s->id === $spot) $spotRow = $s;
        foreach ($tree['tables'] as $t) {
            if ($t->id !== $table) continue;
            foreach ($tree['halls'] as $h) {
                if ($spotRow !== null && $h->id === $t->hallId && $h->spotId === $spot) return $spotRow->tabletId;
            }
        }
        throw new ToolError('Table does not belong to the selected venue.');
    }

    private function price(array $lines, int $max): int
    {
        if ($max <= 0) throw new ToolError('Positive maximum total required.');
        $catalog = CartPricer::catalog(array_values(array_filter($this->menu->fetchActiveProducts(), static fn($p) => !$p->hidden)));
        try { $total = (new CartPricer())->price($lines, $catalog)->totalVnd(); }
        catch (\InvalidArgumentException) { throw new ToolError('Product or modification is no longer available.'); }
        if ($total < 0 || $total > $max) throw new ToolError('Menu price exceeds authorized maximum.');
        return $total;
    }

    private function transaction(int $id): array
    {
        $r = $this->poster->client()->request('dash.getTransaction', ['transaction_id' => $id,
            'include_products' => 'false', 'include_history' => 'false'], 'GET');
        return is_array($r) ? (isset($r[0]) && is_array($r[0]) ? $r[0] : $r) : [];
    }

    /** Poster returns transaction_comment; accept the older alias only if consistent. */
    private static function checkComment(array $row): ?string
    {
        $current = $row['transaction_comment'] ?? null;
        $legacy = $row['comment'] ?? null;
        if (is_string($current) && is_string($legacy) && $current !== $legacy) return null;
        return is_string($current) ? $current : (is_string($legacy) ? $legacy : null);
    }

    /** A non-negative integer or its canonical string form; null for anything else. */
    private static function wholeNumber(mixed $value): ?int
    {
        if (is_int($value)) return $value >= 0 ? $value : null;
        return is_string($value) && preg_match('/\A(0|[1-9][0-9]{0,17})\z/', $value) === 1 ? (int)$value : null;
    }

    private function matches(array $row, int $spot, int $table, int $tx, int $guest, bool $open): bool
    {
        // No casts: true, 1.5 or "40x" from Poster must not pass as a matching ID.
        foreach (['transaction_id' => $tx, 'spot_id' => $spot, 'table_id' => $table] as $key => $expected) {
            $value = $row[$key] ?? null;
            if ((!is_int($value) && !is_string($value)) || (string)$value !== (string)$expected) return false;
        }
        return PosterOrderFeed::clientId($row) === $guest
            && in_array($row['status'] ?? null, $open ? [1, '1'] : [1, '1', 2, '2'], true);
    }

    private function quantities(int $tx): array
    {
        $rows = $this->poster->client()->request('dash.getTransactionProducts', ['transaction_id' => $tx], 'GET');
        if (!is_array($rows) || !array_is_list($rows)) throw new ToolError('Check products unavailable.');
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || (int)($row['product_id'] ?? 0) <= 0 || !is_numeric($row['num'] ?? null)) throw new ToolError('Invalid check product data.');
            $pid = (int)$row['product_id'];
            $out[$pid] = ($out[$pid] ?? 0) + (float)$row['num'];
        }
        return $out;
    }

    public static function lines(array $items, string $comment): array
    {
        if (!array_is_list($items) || count($items) < 1 || count($items) > 20 || mb_strlen($comment) > 300) throw new ToolError('Invalid cart or comment.');
        self::assertPosterNote($comment);
        $lines = [];
        foreach ($items as $row) {
            if (!is_array($row) || array_diff_key($row, array_flip(['product_id','count','modificator_id','modifications','comment']))
                || !is_int($row['product_id'] ?? null) || $row['product_id'] <= 0
                || !is_int($row['count'] ?? null) || $row['count'] < 1 || $row['count'] > 50
                || (array_key_exists('modificator_id',$row) && (!is_int($row['modificator_id']) || $row['modificator_id'] < 0))
                || (array_key_exists('comment',$row) && (!is_string($row['comment']) || mb_strlen($row['comment']) > 300))) throw new ToolError('Invalid cart line.');
            self::assertPosterNote($row['comment'] ?? '');
            $mods = $row['modifications'] ?? [];
            if (!is_array($mods) || !array_is_list($mods) || count($mods)>20) throw new ToolError('Invalid modifications.');
            $seen = [];
            foreach ($mods as $m) {
                if (!is_array($m) || array_diff_key($m,array_flip(['id','count'])) || !is_int($m['id'] ?? null) || $m['id'] < 1
                    || !is_int($m['count'] ?? null) || $m['count'] < 1 || $m['count'] > 50 || isset($seen[$m['id']])) throw new ToolError('Invalid modification.');
                $seen[$m['id']] = true;
            }
            $lines[] = CartLine::fromInput($row);
        }
        return $lines;
    }

    private static function validId(string $id): void
    {
        if (!preg_match('/\A[A-Za-z0-9_.:-]{8,64}\z/', $id)) throw new ToolError('request_id must contain 8–64 stable ASCII characters.');
    }
    private static function assertPosterNote(string $comment): void
    {
        if (PosterIncomingOrderWriter::posterSafe($comment) !== trim($comment)) {
            throw new ToolError('Comment contains characters unsupported by Poster. Rephrase before sending.');
        }
    }
    private static function key(string $id): string { return 'staff-' . substr(hash('sha256', $id), 0, 58); }
    private static function marker(int $user, string $id): string { return 'MCP neworder ' . substr(hash('sha256', $user . ':' . $id), 0, 24); }
    private static function normalName(string $name): string { return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? '')); }
}
