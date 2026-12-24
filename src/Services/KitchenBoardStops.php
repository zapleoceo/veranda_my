<?php

declare(strict_types=1);

namespace App\Services;

use App\Delivery\Services\DishStopService;
use App\Infrastructure\Database;
use App\Infrastructure\TelegramBotClient;
use App\Repositories\MetaRepository;

/**
 * Redraws the kitchen board in the staff group right after a stop is placed
 * or taken off, without waiting for the next minute of telegram_alerts:
 * the last board text (saved by TelegramAlertService) + the current stop list.
 * Expired stops drop off on the next regular tick (every minute).
 */
final class KitchenBoardStops
{
    public function __construct(
        private readonly Database          $db,
        private readonly MetaRepository    $meta,
        private readonly TelegramBotClient $bot,   // bound to the staff group
        private readonly array             $keyboard = [],
    ) {}

    public function refresh(): void
    {
        $id   = (int) $this->meta->get('telegram_status_msg_id', '0');
        $base = $this->meta->get('telegram_status_base', '');
        if ($id <= 0 || $base === '') return;

        // Same lock as the minute cron: if it is drawing right now, it will draw the stops too.
        if ((int) $this->db->query('SELECT GET_LOCK(?, 0) AS l', [TelegramAlertService::STATUS_LOCK_NAME])->fetchColumn() !== 1) return;
        try {
            $text = TelegramAlertService::withStops($base, (new DishStopService($this->db))->activeList());
            $hash = sha1($text . json_encode($this->keyboard));
            if ($hash === $this->meta->get('telegram_status_msg_hash', '')) return;
            if ($this->bot->tryEditStatus($id, $text, $this->keyboard) === true) {
                $this->meta->set('telegram_status_msg_hash', $hash);
            }
        } finally {
            try { $this->db->query('SELECT RELEASE_LOCK(?)', [TelegramAlertService::STATUS_LOCK_NAME]); } catch (\Throwable) {}
        }
    }
}
