<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * The guest card as Poster holds it. Read-only snapshot; we keep no copy.
 *
 * Discount: Poster has a personal `discount_per` and a group discount
 * (`client_groups_discount`, e.g. Friends 15%, Founders 50%). The guest
 * gets the larger of the two — the same rule the POS shows at the till.
 */
final class GuestProfile
{
    /** @param GuestAddress[] $addresses */
    public function __construct(
        public readonly int     $clientId,
        public readonly string  $firstName,
        public readonly string  $lastName,
        public readonly string  $phone,
        public readonly string  $email,
        public readonly ?string $birthday,
        public readonly float   $personalDiscount,
        public readonly int     $groupId,
        public readonly string  $groupName,
        public readonly float   $groupDiscount,
        public readonly int     $spentVnd,
        public readonly array   $addresses,
        // Poster loyalty_type: 1 = bonus points, 2 = discount.
        public readonly int     $loyaltyType = 2,
        /** Poster deposit (ewallet) balance, VND; staff top it up at the till. */
        public readonly int     $depositVnd = 0,
    ) {}

    public static function fromPoster(array $r): self
    {
        $addresses = [];
        foreach ((array)($r['addresses'] ?? []) as $a) {
            if (!is_array($a)) continue;
            $addr = GuestAddress::fromPoster($a);
            if ($addr !== null) $addresses[] = $addr;
        }
        usort($addresses, static fn(GuestAddress $a, GuestAddress $b) => $b->id <=> $a->id); // newest first

        $birthday = trim((string)($r['birthday'] ?? ''));
        if ($birthday === '' || str_starts_with($birthday, '0000') || !preg_match('/^\d{4}-\d{2}-\d{2}/', $birthday)) {
            $birthday = null;
        } else {
            $birthday = substr($birthday, 0, 10);
        }

        $phone = (string)($r['phone_number'] ?? $r['phone'] ?? '');
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return new self(
            clientId:         (int)($r['client_id'] ?? 0),
            // Names of 3+ words spill into patronymic («Українці / на / Шрі-Ланці admin»).
            firstName:        trim(trim((string)($r['firstname'] ?? '')) . ' ' . trim((string)($r['patronymic'] ?? ''))),
            lastName:         trim((string)($r['lastname'] ?? '')),
            // Poster shows a wiped phone as «0»: no number, not «+0».
            phone:            strlen($digits) >= 6 ? '+' . $digits : '',
            email:            trim((string)($r['email'] ?? '')),
            birthday:         $birthday,
            personalDiscount: max(0.0, (float)($r['discount_per'] ?? 0)),
            groupId:          (int)($r['client_groups_id'] ?? $r['client_groups_id_client'] ?? 0),
            groupName:        trim((string)($r['client_groups_name'] ?? '')),
            groupDiscount:    max(0.0, (float)($r['client_groups_discount'] ?? 0)),
            // total_payed_sum is in Poster minor units (VND × 100).
            spentVnd:         (int)round(((float)($r['total_payed_sum'] ?? 0)) / 100),
            addresses:        $addresses,
            loyaltyType:      (int)($r['loyalty_type'] ?? 2),
            // ewallet is in Poster minor units (VND × 100) like every Poster sum.
            depositVnd:       (int)floor(((float)($r['ewallet'] ?? 0)) / 100),
        );
    }

    public function discountPct(): float
    {
        // A bonus-points group accrues points at the till instead of taking
        // money off; counting it as a discount would make the QR amount
        // differ from the Poster check.
        $group = $this->loyaltyType === 1 ? 0.0 : $this->groupDiscount;
        return min(100.0, max($this->personalDiscount, $group));
    }

    /**
     * Poster splits client_name into lastname (first word), firstname
     * (second) and patronymic (the rest); firstName above already carries
     * the patronymic, so lastname + firstname gives back the name exactly as
     * it was written — by the guest in the Mini App or by staff at the till.
     */
    public function displayName(): string
    {
        return trim($this->lastName . ' ' . $this->firstName);
    }

    /** @param array<string,string> $labels AddressLabelRepositoryInterface::key() => label */
    public function withAddressLabels(array $labels, callable $key): self
    {
        if ($labels === []) return $this;
        $addrs = array_map(static fn(GuestAddress $a) => $a->hasPin() && isset($labels[$key((float)$a->lat, (float)$a->lng)])
            ? $a->withLabel($labels[$key((float)$a->lat, (float)$a->lng)]) : $a, $this->addresses);
        return new self(
            $this->clientId, $this->firstName, $this->lastName, $this->phone, $this->email, $this->birthday,
            $this->personalDiscount, $this->groupId, $this->groupName, $this->groupDiscount, $this->spentVnd,
            $addrs, $this->loyaltyType, $this->depositVnd,
        );
    }

    /** The same card without the addresses the guest removed in the app. */
    public function withoutAddresses(array $hiddenIds): self
    {
        if ($hiddenIds === []) return $this;
        $keep = array_values(array_filter($this->addresses, static fn(GuestAddress $a) => !in_array($a->id, $hiddenIds, true)));
        return new self(
            $this->clientId, $this->firstName, $this->lastName, $this->phone, $this->email, $this->birthday,
            $this->personalDiscount, $this->groupId, $this->groupName, $this->groupDiscount, $this->spentVnd,
            $keep, $this->loyaltyType, $this->depositVnd,
        );
    }

    public function address(int $id): ?GuestAddress
    {
        foreach ($this->addresses as $a) {
            if ($a->id === $id) return $a;
        }
        return null;
    }

    public function toJson(): array
    {
        return [
            'client_id'    => $this->clientId,
            'name'         => $this->displayName(),
            'phone'        => $this->phone,
            'email'        => $this->email,
            'birthday'     => $this->birthday,
            'discount_pct' => $this->discountPct(),
            'group'        => $this->groupName,
            'spent_vnd'    => $this->spentVnd,
            'deposit_vnd'  => max(0, $this->depositVnd),
            'addresses'    => array_map(static fn(GuestAddress $a) => $a->toJson(), $this->addresses),
        ];
    }
}
