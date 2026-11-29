<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * Per-dish kitchen progress of a Mini App order, computed from the
 * Kitchen Kit events of its Poster check ({@see \App\Kitchen\KitchenHistory}).
 *
 *   queued  — not sent to the kitchen yet;
 *   cooking — sent, «Готово» not pressed; remaining = average prep − elapsed;
 *   ready   — the cook pressed «Готово».
 *
 * Items with no kitchen station (bottled drinks) are never sent to Kitchen
 * Kit; they count as ready as soon as the order is accepted.
 */
final class KitchenProgress
{
    /** @param DishProgress[] $dishes */
    private function __construct(public readonly array $dishes) {}

    /**
     * @param OrderLine[] $lines
     * @param array<int, list<array{sent:?string,ready:?string,was_deleted?:bool}>> $instances by product id
     * @param bool  $accepted   the order is in a Poster check (manager accepted it)
     * @param float $loadFactor ≥ 1, stretches prep times when the kitchen is busy
     */
    public static function compute(array $lines, array $instances, bool $accepted, \DateTimeImmutable $now, float $loadFactor = 1.0): self
    {
        $loadFactor = max(1.0, $loadFactor);
        $tz = $now->getTimezone();

        // Portions of the same product across several lines share one
        // instance list (Poster tracks per product), consumed in line order.
        $pool = [];
        foreach ($instances as $pid => $list) {
            $pool[(int)$pid] = array_values(array_filter(
                (array)$list,
                static fn($i) => is_array($i) && empty($i['was_deleted']),
            ));
        }

        // Once the check is known, every product in it has instances (sent or
        // not). A line whose product is missing was swapped or removed by the
        // manager in Poster: it must not hold the whole order in «cooking».
        $checkKnown = $accepted && $instances !== [];

        $dishes = [];
        foreach ($lines as $line) {
            $portions = $line->portions();
            $prep = max(1.0, $line->prepMin * $loadFactor);

            if (!$line->cooked || ($checkKnown && !isset($instances[$line->productId]))) {
                $dishes[] = new DishProgress(
                    $line,
                    $accepted ? DishProgress::READY : DishProgress::QUEUED,
                    $accepted ? $portions : 0,
                    $portions,
                    0,
                    $accepted ? 1.0 : 0.0,
                );
                continue;
            }

            $ready = 0; $cooking = 0; $remaining = 0; $progressSum = 0.0;
            $pool[$line->productId] ??= [];
            for ($i = 0; $i < $portions; $i++) {
                $inst = array_shift($pool[$line->productId]);
                $sent = self::time($inst['sent'] ?? null, $tz);
                $done = self::time($inst['ready'] ?? null, $tz);
                if ($done !== null) {
                    $ready++;
                    $progressSum += 1.0;
                    continue;
                }
                if ($sent !== null) {
                    $cooking++;
                    $elapsed = max(0.0, ($now->getTimestamp() - $sent->getTimestamp()) / 60);
                    $remaining = max($remaining, max(1, (int)ceil($prep - $elapsed)));
                    $progressSum += min(0.95, $elapsed / $prep);
                    continue;
                }
                $remaining = max($remaining, (int)ceil($prep));
            }

            $state = $ready === $portions
                ? DishProgress::READY
                : ($cooking > 0 || $ready > 0 ? DishProgress::COOKING : DishProgress::QUEUED);

            $dishes[] = new DishProgress(
                $line,
                $state,
                $ready,
                $portions,
                $state === DishProgress::READY ? 0 : $remaining,
                $progressSum / $portions,
            );
        }
        return new self($dishes);
    }

    public function allReady(): bool
    {
        if (!$this->dishes) return false;
        foreach ($this->dishes as $d) {
            if ($d->state !== DishProgress::READY) return false;
        }
        return true;
    }

    public function anyStarted(): bool
    {
        foreach ($this->dishes as $d) {
            if ($d->line->cooked && $d->state !== DishProgress::QUEUED) return true;
        }
        return false;
    }

    /** Minutes until the slowest dish is ready (0 when everything is). */
    public function remainingMin(): int
    {
        $max = 0;
        foreach ($this->dishes as $d) $max = max($max, $d->remainingMin);
        return $max;
    }

    /** Share of the order already cooked, 0..1 (cooked items only). */
    public function progress(): float
    {
        $cooked = array_filter($this->dishes, static fn(DishProgress $d) => $d->line->cooked);
        if (!$cooked) return $this->allReady() ? 1.0 : 0.0;
        return array_sum(array_map(static fn(DishProgress $d) => $d->progress, $cooked)) / count($cooked);
    }

    private static function time(?string $s, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        if ($s === null || $s === '') return null;
        $t = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $s, new \DateTimeZone(\App\Kitchen\KitchenHistory::TIMEZONE));
        return $t === false ? null : $t->setTimezone($tz);
    }
}
