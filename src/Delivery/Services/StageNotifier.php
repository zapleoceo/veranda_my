<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Contracts\GuestNotifierInterface;
use App\Delivery\Contracts\GuestOrderRepositoryInterface;
use App\Delivery\Domain\GuestOrder;
use App\Delivery\Domain\KitchenProgress;
use App\Delivery\Domain\OrderStage;

/**
 * Bot messages on the way: one per stage, never twice (the last stage
 * announced is stored on the order). The guest can close the Mini App and
 * still know when the food is coming.
 */
final class StageNotifier
{
    public function __construct(
        private readonly GuestOrderRepositoryInterface $orders,
        private readonly GuestNotifierInterface        $bot,
        /** @var (\Closure(GuestOrder): ?string)|null VietQR image URL for an order */
        private readonly ?\Closure                     $qrFor = null,
        /** Mini App page that opens one order: …/order/?order=<id> */
        private readonly string                        $appUrl = '',
        /**
         * @var (\Closure(string): void)|null «🔔 Новый заказ» to the group set
         * on /admin/telegram (route new_order); null — not wired.
         */
        private readonly ?\Closure                     $announce = null,
    ) {}

    /**
     * The group notice: what happened and the number first, then only what
     * staff act on — dishes one per line, sum and payment, time, address or
     * pickup. One emoji, no ids or technical words. The guest's name only
     * when the order is paid from their deposit (staff charge that card).
     *
     * @param string[] $labels «Борщ/Borscht × 2 (без лука)»
     */
    public static function announcement(GuestOrder $o, array $labels = [], string $guestName = ''): string
    {
        $delivery = $o->mode === GuestOrder::MODE_DELIVERY;
        $name = trim($guestName);
        $pay = match (true) {
            $o->payMethod === GuestOrder::PAY_QR      => 'оплачен переводом',
            $o->payMethod === GuestOrder::PAY_DEPOSIT => $name !== '' ? 'списать с депозита: ' . self::esc($name) : 'списать с депозита гостя',
            $delivery                                 => 'наличными курьеру',
            default                                   => 'оплата на кассе',
        };
        $lines = ["🔔 <b>Новый заказ №{$o->id}</b> · " . ($delivery ? 'доставка' : 'самовывоз')];
        foreach ($labels as $label) $lines[] = '• ' . self::esc(self::russianName((string)$label));
        $lines[] = self::money($o->payableVnd()) . ', ' . $pay;
        $lines[] = $o->scheduledAt !== null ? 'Ко времени: ' . $o->scheduledAt->format('d.m H:i') : 'Как можно скорее';
        if ($delivery && trim($o->addressText) !== '') $lines[] = 'Адрес: ' . self::esc($o->addressText);
        return implode("\n", $lines);
    }

    /** «Креветка темпура/Tempura shrimp × 1» → «Креветка темпура × 1»: the Russian part when there is one. */
    public static function russianName(string $label): string
    {
        $tail = '';
        $name = $label;
        if (preg_match('/^(.*?)(\s×\s.*)$/u', $label, $m)) { $name = $m[1]; $tail = $m[2]; }
        if (str_contains($name, '/')) {
            foreach (explode('/', $name) as $part) {
                if (preg_match('/\p{Cyrillic}/u', $part)) { $name = trim($part); break; }
            }
        }
        return trim($name) . $tail;
    }

    /** Inline button that opens this order in the Mini App. */
    private function orderButton(GuestOrder $o, string $text): array
    {
        if ($this->appUrl === '') return [];
        return [[['text' => $text, 'web_app' => $this->appUrl . '?order=' . $o->id]]];
    }

    public function placed(GuestOrder $o, string $guestName, array $labels): void
    {
        $money = self::money($o->payableVnd());
        $what  = implode("\n", array_map(static fn(string $l) => '• ' . self::esc($l), $labels));
        $how = $o->mode === GuestOrder::MODE_DELIVERY
            ? '🛵 Доставка: ' . self::esc($o->addressText) . self::pointLine($o)
            : '🏃 Самовывоз';
        $when = $o->scheduledAt !== null ? "\n⏰ Ко времени: " . $o->scheduledAt->format('d.m H:i') : '';
        $prepaid = $o->payMethod === GuestOrder::PAY_QR;
        $pay = $prepaid
            ? '✅ <b>ОПЛАЧЕН</b> QR-переводом <code>' . $o->reference() . '</code> (SePay)'
            : ($o->payMethod === GuestOrder::PAY_DEPOSIT
                ? '💳 <b>С ДЕПОЗИТА</b> гостя — закрыть чек депозитом'
                : '💵 ' . ($o->mode === GuestOrder::MODE_DELIVERY ? 'Наличными курьеру' : 'Оплата на кассе'));

        if ($this->announce !== null) {
            // A notice must never cost an order that is already in Poster.
            try { ($this->announce)(self::announcement($o, $labels, $guestName)); } catch (\Throwable) {}
        }

        $this->bot->toStaff(
            "📱 <b>Mini App: заказ №{$o->id}</b> (Poster #{$o->incomingOrderId})\n"
            . '👤 ' . self::esc($guestName) . ($o->discountPct > 0 ? ' · скидка ' . self::pct($o->discountPct) : '') . "\n"
            . $how . $when . "\n\n" . $what . "\n\n"
            . "💰 <b>{$money}</b>" . ($o->mode !== GuestOrder::MODE_DELIVERY ? ''
                : ($o->deliveryFeeVnd > 0 ? ' (в т.ч. доставка ' . self::money($o->deliveryFeeVnd) . ')' : ' (доставка бесплатно)')) . "\n"
            . $pay
        );

        $this->bot->toGuestCard(
            $o->tgUserId,
            $prepaid
                ? "✅ Оплата заказа <b>№{$o->id}</b> получена ({$money}). Заказ передан в ресторан."
                : "Заказ <b>№{$o->id}</b> принят — {$money}.\nМенеджер подтвердит его в течение пары минут.",
            null,
            $this->orderButton($o, '📍 Следить за заказом'),
        );
    }

    /** Prepaid order created: only the guest hears about it, nobody cooks yet. */
    public function awaitingPayment(GuestOrder $o): void
    {
        $qr = null;
        try { $qr = $this->qrFor !== null ? ($this->qrFor)($o) : null; } catch (\Throwable) {}
        $this->bot->toGuestCard(
            $o->tgUserId,
            "🧾 <b>Заказ №{$o->id}</b>\n"
            . '💰 К оплате: <b>' . self::money($o->payableVnd()) . "</b>\n"
            . '📝 Назначение: <code>' . $o->reference() . "</code>\n\n"
            . ($qr !== null
                ? "Как оплатить с этого телефона: сохраните QR (нажмите на фото → «Сохранить»), в приложении банка «Сканировать QR» → фото из галереи. Сумма и назначение заполнятся сами.\n\n"
                : '')
            . '⏱ На оплату ' . self::PAY_WINDOW_MIN . ' мин — как только деньги придут, заказ уйдёт на кухню.',
            $qr,
            $this->orderButton($o, '💳 Открыть заказ и оплатить'),
        );
    }

    /** Minutes a prepaid order waits for the transfer before it is dropped. */
    public const PAY_WINDOW_MIN = 30;

    public function expired(GuestOrder $o): void
    {
        $this->orders->setNotifiedStage($o->id, OrderStage::CANCELED);
        $this->bot->toGuest(
            $o->tgUserId,
            "Время оплаты заказа <b>№{$o->id}</b> вышло, он отменён. Если вы уже перевели деньги — напишите нам, разберёмся."
        );
    }

    /** Marker stored instead of await_payment once staff were warned. */
    public const UNPAID_ALERTED = 'unpaid_alerted';
    public const UNPAID_AFTER_MIN = 20;

    /**
     * A QR order still unpaid after {@see UNPAID_AFTER_MIN} minutes: one
     * heads-up to staff (don't cook it yet) and a gentle reminder to the
     * guest. Sent once per order.
     */
    public function unpaidReminder(GuestOrder $o, string $stage, \DateTimeImmutable $now): void
    {
        if ($stage !== OrderStage::AWAIT_PAYMENT || $o->notifiedStage !== OrderStage::AWAIT_PAYMENT) return;
        if ($now->getTimestamp() - $o->createdAt->getTimestamp() < self::UNPAID_AFTER_MIN * 60) return;
        if (!$this->orders->setNotifiedStage($o->id, self::UNPAID_ALERTED)) return;
        $this->bot->toStaff(
            "⚠️ Mini App: заказ №{$o->id} (Poster #{$o->incomingOrderId}) не оплачен уже " . self::UNPAID_AFTER_MIN
            . ' мин — ' . self::money($o->payableVnd()) . ', назначение <code>' . $o->reference() . '</code>. Не готовить до оплаты.'
        );
        $this->bot->toGuest(
            $o->tgUserId,
            "Заказ <b>№{$o->id}</b> ждёт оплату. Если передумали — просто не оплачивайте, мы его отменим."
        );
    }

    public function stageReached(GuestOrder $o, string $stage, KitchenProgress $k, \DateTimeImmutable $now, float $load): void
    {
        if ($stage === $o->notifiedStage) return;
        if ($stage === OrderStage::AWAIT_PAYMENT && $o->notifiedStage === self::UNPAID_ALERTED) return;
        $text = match ($stage) {
            OrderStage::COOKING => self::cookingText($o, $k, $now, $load),
            OrderStage::READY   => $o->mode === GuestOrder::MODE_DELIVERY
                ? "🍽 Заказ <b>№{$o->id}</b> готов, передаём курьеру."
                : "🍽 Заказ <b>№{$o->id}</b> готов — можно забирать.",
            OrderStage::DONE     => "Спасибо, что выбрали Veranda! Заказ <b>№{$o->id}</b> закрыт.",
            OrderStage::CANCELED => "Заказ <b>№{$o->id}</b> отменён. Если это ошибка — напишите нам.",
            default              => null,
        };
        // Remember every stage (also silent ones) so a later stage is
        // compared against the latest, not against an old one. Only the
        // caller that wins the conditional update sends the message.
        if ($this->orders->setNotifiedStage($o->id, $stage) && $text !== null) {
            $this->bot->toGuest($o->tgUserId, $text);
        }
    }

    private static function cookingText(GuestOrder $o, KitchenProgress $k, \DateTimeImmutable $now, float $load): string
    {
        $eta = OrderStage::eta($o, OrderStage::COOKING, $k, $now, $load);
        $when = $eta !== null
            ? ($o->mode === GuestOrder::MODE_DELIVERY ? ' Привезём примерно к ' : ' Будет готово примерно к ') . $eta->format('H:i') . '.'
            : '';
        return "👨‍🍳 Заказ <b>№{$o->id}</b> на кухне." . $when;
    }

    /** For the courier: open the exact pin (HTTPS works in any Telegram client) and the raw numbers. */
    private static function pointLine(GuestOrder $o): string
    {
        $m = $o->mapPoint();
        if ($m === null) return '';
        return "\n📍 <a href=\"" . self::esc($m['google']) . "\">Google Maps</a> · <a href=\""
            . self::esc($m['apple']) . "\">Apple Maps</a> · <code>" . $m['text'] . '</code>';
    }

    private static function money(int $vnd): string
    {
        return number_format($vnd, 0, '.', ' ') . ' ₫';
    }

    private static function pct(float $p): string
    {
        return rtrim(rtrim(number_format($p, 2, '.', ''), '0'), '.') . '%';
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
