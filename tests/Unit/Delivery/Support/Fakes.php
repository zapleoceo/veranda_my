<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery\Support;

use App\Delivery\Contracts\GuestDirectoryInterface;
use App\Delivery\Contracts\GuestLinkRepositoryInterface;
use App\Delivery\Contracts\GuestNotifierInterface;
use App\Delivery\Contracts\GuestOrderRepositoryInterface;
use App\Delivery\Contracts\IncomingPaymentsInterface;
use App\Delivery\Contracts\KitchenStatsInterface;
use App\Delivery\Contracts\PosterOrderFeedInterface;
use App\Delivery\Domain\GuestOrder;
use App\Delivery\Domain\GuestProfile;
use App\OnlineOrder\Contracts\IncomingOrderWriterInterface;
use App\OnlineOrder\Domain\IncomingOrderDraft;
use App\Order\Contracts\PosterMenuProviderInterface;
use App\Order\Domain\MenuItem;
use App\Order\Domain\ModifierGroup;
use App\Order\Domain\ModifierOption;
use App\Order\Domain\ModificationAddOn;

/** In-memory test doubles for the Mini App services. */
final class Fakes
{
    /** Signed Telegram data exactly as Telegram builds it. */
    public static function signed(array $fields, string $token): string
    {
        ksort($fields, SORT_STRING);
        $dcs = implode("\n", array_map(static fn($k, $v) => $k . '=' . $v, array_keys($fields), $fields));
        $secret = hash_hmac('sha256', $token, 'WebAppData', true);
        $fields['hash'] = hash_hmac('sha256', $dcs, $secret);
        return http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
    }

    public static function posterClient(int $id, string $phone = '84901234567', array $extra = []): array
    {
        return $extra + [
            'client_id' => (string)$id, 'firstname' => 'Дмитрий', 'lastname' => 'Иванов', 'phone' => '+' . $phone,
            'phone_number' => $phone, 'email' => '', 'birthday' => '0000-00-00', 'discount_per' => '0',
            'client_groups_id' => '3', 'client_groups_name' => 'Известные гости', 'client_groups_discount' => '10',
            'total_payed_sum' => '486000000', 'addresses' => [
                ['id' => '7', 'address1' => 'Tran Phu 86, кв. 1204', 'address2' => '', 'comment' => '', 'lat' => '12.24', 'lng' => '109.19'],
            ], 'delete' => '0',
        ];
    }

    public static function menu(): array
    {
        return [
            new MenuItem(301, 1, 'Борщ', 95000, false, 'https://x/b.jpg', [], [], 1, false, 2),
            new MenuItem(101, 2, 'Шашлык', 120000, false, '', [], [
                new ModificationAddOn(55, 9, 'Соусы', 'Сацебели', 10000),
            ], 2, false, 3),
            new MenuItem(204, 2, 'Бургер', 0, false, '', [
                new ModifierGroup(1, 'Прожарка', true, [new ModifierOption(81, 'Medium', 140000), new ModifierOption(82, 'Well', 150000)]),
            ], [], 3, false, 3),
            new MenuItem(601, 3, 'Draft Beer', 35000, false, '', [], [], 4, false, 0),
            new MenuItem(700, 4, 'Кальян', 400000, false, '', [], [], 5, true, 0),
        ];
    }
}

final class FakeMenu implements PosterMenuProviderInterface
{
    public int $calls = 0;
    public ?\Throwable $fail = null;
    public function __construct(public array $items) {}
    public function fetchCategories(): array { return []; }
    public function fetchActiveProducts(): array
    {
        $this->calls++;
        if ($this->fail) throw $this->fail;
        return $this->items;
    }
}

final class FakeDirectory implements GuestDirectoryInterface
{
    /** @var array<int,array> */
    public array $clients = [];
    public array $updates = [];
    public array $created = [];
    public int $nextId = 900;

    public function findByPhone(string $phone): ?GuestProfile
    {
        $d = preg_replace('/\D+/', '', $phone);
        foreach ($this->clients as $c) {
            if ($c['phone_number'] === $d) return GuestProfile::fromPoster($c);
        }
        return null;
    }
    public function get(int $clientId): ?GuestProfile
    {
        return isset($this->clients[$clientId]) ? GuestProfile::fromPoster($this->clients[$clientId]) : null;
    }
    public ?\Throwable $failCreate = null;

    public function create(string $firstName, string $lastName, string $phone): int
    {
        if ($this->failCreate !== null) throw $this->failCreate;
        $id = $this->nextId++;
        $this->created[] = [$firstName, $lastName, $phone];
        $this->clients[$id] = Fakes::posterClient($id, preg_replace('/\D+/', '', $phone), [
            'firstname' => $firstName, 'lastname' => $lastName, 'client_groups_discount' => '0',
            'client_groups_name' => 'Анонимы', 'addresses' => [], 'total_payed_sum' => '0',
        ]);
        return $id;
    }
    public function update(int $clientId, array $fields): void
    {
        $this->updates[] = [$clientId, $fields];
        if (isset($fields['email'])) $this->clients[$clientId]['email'] = $fields['email'];
        if (isset($fields['comment'])) $this->clients[$clientId]['comment'] = $fields['comment'];
    }
    public function checks(int $clientId, \DateTimeImmutable $from, \DateTimeImmutable $to): array { return []; }
}

final class FakeLinks implements GuestLinkRepositoryInterface
{
    public array $links = [];
    public function clientIdFor(int $tgUserId): ?int { return $this->links[$tgUserId] ?? null; }
    public function link(int $tgUserId, int $clientId): void { $this->links[$tgUserId] = $clientId; }
    public function unlink(int $tgUserId): void { unset($this->links[$tgUserId]); }
}

final class FakeOrders implements GuestOrderRepositoryInterface
{
    /** @var array<int,GuestOrder> */
    public array $rows = [];
    public int $next = 1001;
    public array $paidBy = [];

    public function reserve(int $tgUserId, int $clientId, string $mode, string $payMethod, int $amountVnd, float $discountPct,
        int $deliveryFeeVnd, string $addressText, int $travelMin, array $lines, ?\DateTimeImmutable $scheduledAt, \DateTimeImmutable $now,
        string $state = GuestOrder::STATE_CREATING, ?array $draft = null, ?float $destLat = null, ?float $destLng = null): int
    {
        $id = $this->next++;
        $this->rows[$id] = new GuestOrder($id, $tgUserId, $clientId, $state, $mode, $payMethod, $amountVnd,
            $discountPct, $deliveryFeeVnd, $addressText, $travelMin, $lines, $now, $scheduledAt, destLat: $destLat, destLng: $destLng);
        if ($draft !== null) $this->drafts[$id] = json_decode(json_encode($draft), true); // like the JSON column
        return $id;
    }
    public array $drafts = [];
    public function draft(int $id): ?array { return $this->drafts[$id] ?? null; }
    public function markExpired(int $id): bool
    {
        $o = $this->rows[$id];
        if ($o->state !== GuestOrder::STATE_AWAITING || $o->paidAt !== null) return false;
        $this->replace($id, state: GuestOrder::STATE_EXPIRED);
        return true;
    }
    public function unpaidAwaiting(\DateTimeImmutable $before): array
    {
        return array_values(array_filter($this->rows, fn(GuestOrder $o) => $o->state === GuestOrder::STATE_AWAITING && $o->paidAt === null && $o->createdAt < $before));
    }
    public function readyToSubmit(\DateTimeImmutable $since): array
    {
        return array_values(array_filter($this->rows, fn(GuestOrder $o) => $o->isReadyToSubmit()));
    }
    public bool $failMarkPlaced = false;
    public function markPlaced(int $id, int $incomingOrderId): void
    {
        if ($this->failMarkPlaced) throw new \RuntimeException('mock crash after Poster success');
        if (!in_array($this->rows[$id]->state, [GuestOrder::STATE_CREATING, GuestOrder::STATE_AWAITING, GuestOrder::STATE_EXPIRED], true)) return;
        $this->replace($id, state: GuestOrder::STATE_PLACED, incoming: $incomingOrderId);
    }
    public function markFailed(int $id): void { $this->replace($id, state: GuestOrder::STATE_FAILED); }
    /** @var array<int,bool> */
    public array $locks = [];
    public function lockSubmit(int $id): bool { if (isset($this->locks[$id])) return false; return $this->locks[$id] = true; }
    public function unlockSubmit(int $id): void { unset($this->locks[$id]); }
    public function find(int $id): ?GuestOrder
    {
        $o = $this->rows[$id] ?? null;
        if ($o === null || !isset($this->stages[$id])) return $o;
        // Like the real table: notified_stage is part of the row.
        return new GuestOrder(...array_merge(get_object_vars($o), ['notifiedStage' => $this->stages[$id]]));
    }
    public function forUser(int $tgUserId, int $limit): array
    {
        return array_values(array_filter($this->rows, fn(GuestOrder $o) => $o->tgUserId === $tgUserId && in_array($o->state, [GuestOrder::STATE_PLACED, GuestOrder::STATE_AWAITING, GuestOrder::STATE_EXPIRED], true)));
    }
    public function countSince(int $tgUserId, \DateTimeImmutable $since): int
    {
        return count(array_filter($this->rows, fn(GuestOrder $o) => $o->tgUserId === $tgUserId && $o->createdAt >= $since));
    }
    public function depositInFlight(int $clientId, \DateTimeImmutable $since): int
    {
        $sum = 0;
        foreach ($this->rows as $o) {
            if ($o->clientId !== $clientId || $o->payMethod !== GuestOrder::PAY_DEPOSIT || $o->createdAt < $since) continue;
            if (!in_array($o->state, [GuestOrder::STATE_CREATING, GuestOrder::STATE_PLACED], true)) continue;
            if ($o->incomingStatus === 7 || in_array($o->transactionStatus, [2, 3], true)) continue;
            $sum += $o->payableVnd();
        }
        return $sum;
    }
    public function awaitingPayment(\DateTimeImmutable $since): array
    {
        return array_values(array_filter($this->rows, fn(GuestOrder $o) => in_array($o->state, [GuestOrder::STATE_PLACED, GuestOrder::STATE_AWAITING, GuestOrder::STATE_EXPIRED], true) && $o->needsPayment()));
    }
    public function active(\DateTimeImmutable $since): array { return array_values(array_filter($this->rows, fn(GuestOrder $o) => $o->state === GuestOrder::STATE_PLACED)); }
    public function markPaid(int $id, int $sepayId, \DateTimeImmutable $paidAt): bool
    {
        if ($this->rows[$id]->paidAt !== null) return false;
        $this->rows[$id] = $this->rows[$id]->withPaidAt($paidAt);
        $this->paidBy[$id] = $sepayId;
        return true;
    }
    public function saveTracking(GuestOrder $o): void { $this->rows[$o->id] = $o; }
    public array $stages = [];
    public function setNotifiedStage(int $id, string $stage): bool
    {
        if (($this->stages[$id] ?? '') === $stage) return false;
        $this->stages[$id] = $stage;
        return true;
    }

    private function replace(int $id, string $state, ?int $incoming = null): void
    {
        $o = $this->rows[$id];
        $this->rows[$id] = new GuestOrder($o->id, $o->tgUserId, $o->clientId, $state, $o->mode, $o->payMethod, $o->amountVnd,
            $o->discountPct, $o->deliveryFeeVnd, $o->addressText, $o->travelMin, $o->lines, $o->createdAt, $o->scheduledAt,
            $incoming ?? $o->incomingOrderId, $o->paidAt, $o->incomingStatus, $o->transactionId, $o->transactionStatus, $o->kitchen, $o->syncedAt,
            $o->notifiedStage, $o->destLat, $o->destLng);
    }
}

final class FakeWriter implements IncomingOrderWriterInterface
{
    /** @var IncomingOrderDraft[] */
    public array $drafts = [];
    public ?\Throwable $fail = null;
    public function write(IncomingOrderDraft $draft): int
    {
        if ($this->fail) throw $this->fail;
        $this->drafts[] = $draft;
        return 530 + count($this->drafts);
    }
}

final class FakeStats implements KitchenStatsInterface
{
    public function __construct(public array $prep = [], public int $cooking = 0, public array $popular = []) {}
    public function prepMinutes(): array { return $this->prep; }
    public function dishesCooking(): int { return $this->cooking; }
    public function popularDishes(int $limit): array { return array_slice($this->popular, 0, $limit); }
}

final class FakePayments implements IncomingPaymentsInterface
{
    public function __construct(public array $rows = []) {}
    public function since(\DateTimeImmutable $since): array { return $this->rows; }
}

final class FakeFeed implements PosterOrderFeedInterface
{
    public int $calls = 0;
    public function __construct(public ?array $incoming = null, public ?array $check = null) {}
    public function incomingOrder(int $incomingOrderId): ?array { $this->calls++; return $this->incoming; }
    public function check(int $transactionId): ?array { return $this->check; }
    public ?int $foundByMarker = null;
    public array $markers = [];
    public function findIncomingByMarker(string $marker): ?int { $this->markers[] = $marker; return $this->foundByMarker; }
}

final class FakeNotifier implements GuestNotifierInterface
{
    public array $guest = [];
    public array $staff = [];
    public function toGuest(int $tgUserId, string $html): void { $this->guest[] = [$tgUserId, $html]; }
    public array $cards = [];
    public function toGuestCard(int $tgUserId, string $html, ?string $photoUrl = null, array $buttons = []): void { $this->guest[] = [$tgUserId, $html]; $this->cards[] = [$tgUserId, $html, $photoUrl, $buttons]; }
    public function toStaff(string $html): void { $this->staff[] = $html; }
}
