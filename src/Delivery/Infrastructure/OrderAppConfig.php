<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure;

use App\Infrastructure\Config;
use App\OnlineOrder\Infrastructure\OnlineOrderConfig;

/**
 * Settings of the guest Mini App (/order). Restaurant, delivery zone,
 * minimum order and VietQR details are shared with /onlineorder and read
 * from {@see OnlineOrderConfig}; only Mini App specifics live here.
 *
 *   TMA_INITDATA_MAX_AGE     seconds a Telegram launch stays valid (86400)
 *   TMA_NEW_CLIENT_GROUP_ID  Poster client group for new guests (1 = «Анонимы»)
 *   TMA_PICKUP               allow pickup (true)
 *   TMA_CASH                 allow paying cash to the courier / at the till (false: prepay by QR only)
 *   TMA_DEPOSIT              allow paying from the guest's Poster deposit (true)
 *   TMA_BANK_CODE           VietQR deeplink bank code; derived from the bank set in /admin/payments when empty
 *   TMA_DEFAULT_PREP_MIN     prep minutes for dishes without kitchen history (15)
 */
final class OrderAppConfig
{
    public function __construct(
        public readonly OnlineOrderConfig $shop,
        public readonly ?DeliveryRules    $rules = null,
    ) {}

    public function botToken(): string       { return trim(Config::get('TELEGRAM_BOT_TOKEN', '') ?: Config::get('TG_BOT_TOKEN', '')); }
    public function initDataMaxAge(): int    { return max(300, Config::int('TMA_INITDATA_MAX_AGE', 86400)); }
    public function newClientGroupId(): int  { return max(1, Config::int('TMA_NEW_CLIENT_GROUP_ID', 1)); }
    public function pickupEnabled(): bool    { return Config::bool('TMA_PICKUP', true); }
    /** Cash at all (the amount limit is DeliveryRules::cashAllowedFor). */
    public function cashEnabled(): bool      { return $this->rules?->cashEnabled() ?? Config::bool('TMA_CASH', false); }
    public function depositEnabled(): bool   { return Config::bool('TMA_DEPOSIT', true); }
    public function defaultPrepMin(): int    { return max(1, Config::int('TMA_DEFAULT_PREP_MIN', 15)); }

    /** Scheduled orders must be at least this far ahead. */
    public function minLeadMin(): int        { return 60; }

    /** Orders one Telegram account may place per window. */
    public function throttleMax(): int       { return 5; }
    public function throttleWindowMin(): int { return 10; }

    public function bankCode(): string
    {
        $code = strtolower(trim(Config::get('TMA_BANK_CODE', '')));
        if ($code !== '') return $code;
        return $this->shop->paymentAccount()->bankCode();
    }

    public function staffChatId(): string
    {
        return trim(Config::get('ONLINEORDER_TG_CHAT_ID', '') ?: Config::get('TELEGRAM_CHAT_ID', ''));
    }

    public function staffThreadId(): ?int
    {
        $raw = trim(Config::get('ONLINEORDER_TG_THREAD_ID', ''));
        return is_numeric($raw) ? (int)$raw : null;
    }

    /** Public bot username (for the «open in Telegram» link), without @. */
    public function botUsername(): string
    {
        foreach (['TELEGRAM_BOT_USERNAME', 'TABLE_RESERVATION_TG_BOT_USERNAME', 'TG_BOT_USERNAME'] as $k) {
            $v = ltrim(trim(Config::get($k, '')), '@');
            if ($v !== '') return $v;
        }
        return 'VerandamyBot';
    }

    /** What the page needs to know before the first API call. */
    public function frontend(): array
    {
        return [
            'bot'             => $this->botUsername(),
            'pickup'          => $this->pickupEnabled(),
            'cash'            => $this->cashEnabled(),
            'deposit'         => $this->depositEnabled(),
            // Fee, free threshold, cash limit and the zone polygon.
            'delivery'        => $this->rules?->frontend(),
            'min_order_vnd'   => $this->shop->minOrderVnd(),
            'restaurant'      => $this->shop->restaurantAddress(),
            // Where the address map opens: the restaurant the owner set (/admin/payments).
            'map_center'      => $this->rules !== null
                ? ['lat' => $this->rules->restaurant()->lat, 'lng' => $this->rules->restaurant()->lng]
                : ['lat' => $this->shop->restaurant()->lat, 'lng' => $this->shop->restaurant()->lng],
            'phone'           => $this->shop->restaurantPhone(),
            'hours'           => $this->shop->hours(),
            'qr'              => $this->shop->isPaymentConfigured(),
            'places_key'      => $this->shop->isPlacesConfigured() ? $this->shop->googleBrowserKey() : '',
            'min_lead_min'    => $this->minLeadMin(),
        ];
    }
}
