<?php

declare(strict_types=1);

namespace App\Kitchen;

/**
 * All checks of a period from Poster's dash.getTransactions, each one once.
 *
 * Poster does not document limit/offset for this method and seems to ignore
 * them, sending the whole list each time. A day with exactly PAGE checks then
 * looked like endless full pages, and the sync loaded it until memory ran out.
 * So a page without a single new check is the end, whatever its size.
 */
final class TransactionPages
{
    private const PAGE = 100;

    /**
     * @param callable(array): mixed $fetch one dash.getTransactions call with the given params
     * @return list<array>
     */
    public static function all(callable $fetch, array $params): array
    {
        $byId   = [];
        $offset = 0;
        do {
            $batch = (array) $fetch($params + ['limit' => self::PAGE, 'offset' => $offset]);
            $known = count($byId);
            foreach ($batch as $tx) {
                $id = is_array($tx) ? (int) ($tx['transaction_id'] ?? 0) : 0;
                if ($id > 0) $byId[$id] ??= $tx;
            }
            $offset += self::PAGE;
        } while (count($batch) === self::PAGE && count($byId) > $known);

        return array_values($byId);
    }
}
