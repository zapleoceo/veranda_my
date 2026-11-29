<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

use App\OnlineOrder\Domain\DeliveryAddress;
use App\OnlineOrder\Domain\GeoPoint;

/**
 * A delivery address stored on the Poster client card (clients.getClient →
 * addresses[]). Poster saves these by itself from the client_address of an
 * incoming order; address1 already holds the full line we sent.
 */
final class GuestAddress
{
    public function __construct(
        public readonly int    $id,
        public readonly string $line1,
        public readonly string $line2 = '',
        public readonly string $comment = '',
        public readonly ?float $lat = null,
        public readonly ?float $lng = null,
        /** The guest's own name for it («Дом»…); empty for old addresses, shown by the street then. */
        public readonly string $label = '',
    ) {}

    public function withLabel(string $label): self
    {
        return new self($this->id, $this->line1, $this->line2, $this->comment, $this->lat, $this->lng, $label);
    }

    public function hasPin(): bool
    {
        return $this->lat !== null && $this->lng !== null;
    }

    public static function fromPoster(array $r): ?self
    {
        $line1 = trim((string)($r['address1'] ?? ''));
        $id    = (int)($r['id'] ?? 0);
        if ($id <= 0 || $line1 === '') return null;
        $lat = is_numeric($r['lat'] ?? null) ? (float)$r['lat'] : null;
        $lng = is_numeric($r['lng'] ?? null) ? (float)$r['lng'] : null;
        // Poster stores "0" for an unknown pin.
        if ($lat === 0.0 && $lng === 0.0) { $lat = null; $lng = null; }
        return new self(
            id:      $id,
            line1:   $line1,
            line2:   trim((string)($r['address2'] ?? '')),
            comment: trim((string)($r['comment'] ?? '')),
            lat:     $lat,
            lng:     $lng,
        );
    }

    /**
     * For a repeat delivery. Addresses we created carry the full line in
     * address1 (apartment and note included), so those parts are added only
     * when address1 doesn't already contain them — staff at the till may
     * keep the apartment in address2.
     */
    public function toDeliveryAddress(): DeliveryAddress
    {
        $point = ($this->lat !== null && $this->lng !== null)
            ? GeoPoint::fromArray(['lat' => $this->lat, 'lng' => $this->lng])
            : null;
        $has = fn(string $part) => $part === '' || mb_stripos($this->line1, $part) !== false;
        return new DeliveryAddress(
            text:      $this->line1,
            point:     $point,
            apartment: $has($this->line2) ? '' : $this->line2,
            note:      $has($this->comment) ? '' : $this->comment,
        );
    }

    public function toJson(): array
    {
        return [
            'id'      => $this->id,
            'line'    => $this->line1,
            'details' => $this->line2,
            'comment' => $this->comment,
            'has_pin' => $this->hasPin(),
            'label'   => $this->label,
            // The guest's own address: the app opens it on a map from these numbers.
            'point'   => $this->hasPin() ? MapLinks::for((float)$this->lat, (float)$this->lng) : null,
        ];
    }
}
