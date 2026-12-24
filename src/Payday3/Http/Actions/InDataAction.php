<?php

declare(strict_types=1);

namespace App\Payday3\Http\Actions;

use App\Payday3\Domain\DateRange;
use App\Payday3\Domain\PosterIds;
use App\Payday3\Domain\PosterTransaction;
use App\Payday3\Domain\SepayTransaction;
use App\Payday3\Http\JsonResponder;
use App\Payday3\Http\PageDataAssembler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /payday3/api/data?dateFrom=&dateTo=
 *
 * Full IN-mode snapshot for the client. Lets the page re-render the
 * sepay+poster tables, totals, and link layer after sepay-sync /
 * poster-sync / day-clear without a hard `window.location.reload()`.
 *
 * The assembler is reused as-is (it owns the row-state computation),
 * and DTOs are flattened into JSON-friendly shapes here so the JS
 * never has to handle Money or Domain VOs.
 */
final class InDataAction
{
    public function __construct(private readonly PageDataAssembler $assembler) {}

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        try {
            $range = DateRange::forRead($request->getQueryParams());
            $data  = $this->assembler->assemble($range);
        } catch (\Throwable $e) {
            return JsonResponder::fromException($response, $e);
        }

        return JsonResponder::ok($response, self::shape($data));
    }

    /**
     * Wire shape of PageDataAssembler::assemble() — shared by this endpoint
     * and the MCP tool payday_day.
     *
     * @param  array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function shape(array $data): array
    {
        return [
            'range'       => $data['range']->asArray(),
            'sepay'       => array_map(static fn(SepayTransaction $s) => self::sepayShape($s, false), $data['sepayOpen']),
            'sepayHidden' => array_map(static fn(SepayTransaction $s) => self::sepayShape($s, true), $data['sepayHidden']),
            'poster'      => array_map(static fn(PosterTransaction $p) => self::posterShape($p), $data['poster']),
            'links'       => $data['linksJson'],
            'rowState'    => [
                'sepay'  => $data['rowStateBySepay']  ?? [],
                'poster' => $data['rowStateByPoster'] ?? [],
            ],
        ];
    }

    private static function sepayShape(SepayTransaction $s, bool $hidden): array
    {
        return [
            'id'              => $s->id,
            'transaction_date'=> $s->transactionDate,
            'time'            => $s->transactionDate !== '' ? substr($s->transactionDate, 11, 8) : '',
            'amount'          => $s->amount->amount,
            'amount_fmt'      => $s->amount->format(),
            'payment_method'  => $s->paymentMethod,
            'content'         => $s->content,
            'reference_code'  => $s->referenceCode,
            'is_hidden'       => $hidden,
        ];
    }

    private static function posterShape(PosterTransaction $p): array
    {
        // payday2 column convention:
        //   "Card"      = payed_card + payed_third_party  (PosterTransaction::totalPayed)
        //   "Card+Tips" = card + third + tip_sum
        $cardCombined = $p->totalPayed();
        $cardPlusTip  = $cardCombined->plus($p->tipSum);
        $time  = $p->dateClose !== '' ? substr($p->dateClose, 11, 8) : '';
        $pmFull = (string)($p->paymentMethodDisplay ?? '—');
        // VC / BB by payment-method ID (PosterIds), not by a substring of
        // the name — a rename in Poster no longer changes the bucket and
        // the JSON agrees with the server-rendered table.
        $pmId   = $p->posterPaymentMethodId;
        $pmLite = PosterIds::methodLite($pmId) ?? $pmFull;
        return [
            'transaction_id'    => $p->transactionId,
            'receipt_number'    => $p->receiptNumber,
            'date_close'        => $p->dateClose,
            'time'              => $time,
            'payed_card'        => $cardCombined->amount,
            'payed_card_fmt'    => $cardCombined->format(),
            'tip_sum'           => $p->tipSum->amount,
            'tip_sum_fmt'       => $p->tipSum->format(),
            'total'             => $cardPlusTip->amount,
            'total_fmt'         => $cardPlusTip->format(),
            'payment_method'    => $pmFull,
            'payment_method_lite' => $pmLite,
            'payment_method_id' => $pmId,
            'waiter_name'       => $p->waiterName,
            'table_id'          => $p->tableId,
            'spot_id'           => $p->spotId,
        ];
    }
}
