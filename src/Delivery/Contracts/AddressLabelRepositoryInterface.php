<?php

declare(strict_types=1);

namespace App\Delivery\Contracts;

/**
 * The guest's own names for saved addresses («Дом», «Работа», «Отель»…).
 * Poster has no such field, so a label is kept by (client, point): the same
 * point comes back on the Poster address after the order is placed.
 */
interface AddressLabelRepositoryInterface
{
    /** @return array<string,string> key(lat,lng) => label */
    public function labelsFor(int $clientId): array;

    public function save(int $clientId, float $lat, float $lng, string $label): void;

    /** ~1 m grid, so a point that went through Poster's decimals still matches. */
    public static function key(float $lat, float $lng): string;
}
