<?php

declare(strict_types=1);

namespace App\Payday3\Http\Actions;

use App\Payday3\Http\JsonResponder;
use App\Payday3\Services\BalanceShotStore;
use App\Payday3\Repositories\BalanceShotAuthors;
use Psr\Log\LoggerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /payday3/api/balances/shots
 *   → every saved balance screenshot, newest first, plus the latest one
 *     (the candidate for the 08:00 send), confirmed daily-send and discrepancy flags.
 *     A null discrepancy means the saved image has no complete comparison.
 */
final class BalanceShotsAction
{
    public function __construct(
        private readonly BalanceShotStore $store,
        private readonly ?BalanceShotAuthors $authors = null,
        private readonly ?LoggerInterface $log = null,
    ) {}

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $items = $this->store->list();
        try {
            $byFile = $this->authors?->forFiles(array_column($items, 'name')) ?? [];
        } catch (\Throwable) {
            $this->log?->warning('payday3 snapshot authors unavailable');
            $byFile = [];
        }
        foreach ($items as $i => $item) $items[$i]['author'] = $byFile[$item['name']] ?? null;
        return JsonResponder::ok($response, [
            'items'  => $items,
            'latest' => $items[0]['name'] ?? null,
        ]);
    }
}
