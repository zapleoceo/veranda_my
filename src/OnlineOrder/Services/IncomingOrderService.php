<?php

declare(strict_types=1);

namespace App\OnlineOrder\Services;

use App\OnlineOrder\Contracts\IncomingOrderServiceInterface;
use App\OnlineOrder\Contracts\IncomingOrderWriterInterface;
use App\OnlineOrder\Domain\CustomerInfo;
use App\OnlineOrder\Domain\DeliveryAddress;
use App\OnlineOrder\Domain\DeliveryQuote;
use App\OnlineOrder\Domain\IncomingOrderDraft;
use App\Order\Domain\CartLine;

/**
 * /onlineorder → Poster incoming order (service_mode=3, delivery).
 *
 * Owns the /onlineorder-specific parts: input validation messages and the
 * kitchen comment. The wire format and Poster quirks live in the shared
 * {@see PosterIncomingOrderWriter}, which /order uses too.
 */
final class IncomingOrderService implements IncomingOrderServiceInterface
{
    public function __construct(private readonly IncomingOrderWriterInterface $writer) {}

    public function create(
        CustomerInfo    $customer,
        DeliveryAddress $address,
        array           $lines,
        array           $lineLabels,
        string          $comment,
        ?DeliveryQuote  $quote,
    ): array {
        $lines = array_values(array_filter($lines, fn(CartLine $l) => $l->isValid()));
        if (!$lines) {
            throw new \InvalidArgumentException('Корзина пуста');
        }
        if (!$customer->isValid()) {
            throw new \InvalidArgumentException('Имя и телефон обязательны');
        }
        if (!$address->isValid()) {
            throw new \InvalidArgumentException('Адрес доставки обязателен');
        }

        $orderId = $this->writer->write(new IncomingOrderDraft(
            phone:            $customer->phone,
            firstName:        $customer->firstName(),
            lastName:         $customer->lastName(),
            serviceMode:      IncomingOrderDraft::MODE_DELIVERY,
            lines:            $lines,
            comment:          $this->buildComment($comment, $lines, $lineLabels, $quote),
            address:          $address,
            deliveryPriceVnd: ($quote !== null && $quote->available && $quote->feeVnd > 0) ? $quote->feeVnd : 0,
            email:            $customer->email,
        ));

        return ['incoming_order_id' => $orderId];
    }

    /**
     * Order-level comment the kitchen actually reads: payment status,
     * courier info, then per-line notes (labels are for humans only —
     * product ids are authoritative).
     */
    private function buildComment(string $comment, array $lines, array $lineLabels, ?DeliveryQuote $quote): string
    {
        $parts = ['ОНЛАЙН-ДОСТАВКА (veranda.my/onlineorder)'];
        $parts[] = 'Оплата еды: QR-перевод — проверить поступление!';

        if ($quote !== null && $quote->available) {
            $parts[] = sprintf(
                'Доставка: %s ₫ (%s%s) — оплачивается курьеру',
                number_format($quote->feeVnd, 0, '.', ' '),
                $quote->provider,
                $quote->distanceKm !== null ? ', ~' . $quote->distanceKm . ' км' : '',
            );
        } else {
            $parts[] = 'Доставка: стоимость уточнить и согласовать с клиентом';
        }

        $comment = trim($comment);
        if ($comment !== '') {
            $parts[] = 'Клиент: ' . $comment;
        }

        foreach ($lines as $i => $l) {
            if ($l->comment === '') continue;
            $label = $lineLabels[$i] ?? ('Товар #' . $l->productId);
            $parts[] = $label . ': ' . $l->comment;
        }

        return implode("\n", $parts);
    }
}
