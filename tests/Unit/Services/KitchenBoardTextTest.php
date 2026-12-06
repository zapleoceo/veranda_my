<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Delivery\Http\DishStopController;
use App\Delivery\Services\DishStopService;
use App\Services\TelegramAlertService;
use PHPUnit\Framework\TestCase;

final class KitchenBoardTextTest extends TestCase
{
    public function test_board_keeps_the_layout_the_kitchen_is_used_to(): void
    {
        $m = (object)['openChecksDisplay' => '10', 'waitLimitMinutes' => 20, 'queueBar' => 0, 'queueKitchen' => 3,
            'overdueBar' => 0, 'overdueKitchen' => 1, 'onTimeBar' => 123, 'onTimeKitchen' => 88];
        $this->assertSame(
            "Открыто чеков: 10\n"
            . "Лимит времени: 20 мин\n"
            . "В очереди: 🍸0 / 🍔3\n"
            . "Долгих блюд: 🍸0 / 🍔1\n"
            . "Время обновления: 2026-12-06 17:45:02\n"
            . "Игноры: 2|0 ⚙️ 16\n"
            . "В тайминге: 🍸123 / 🍔88\n"
            . "Srv: sa133cb80.myhosting.works",
            TelegramAlertService::statusText($m, '2026-12-06 17:45:02', ['items' => 2, 'tx' => 0], 16, 'sa133cb80.myhosting.works')
        );
    }

    public function test_stop_list_is_listed_under_the_board(): void
    {
        $now = strtotime('2026-12-06 18:00:00 +07:00');
        $text = TelegramAlertService::withStops("Открыто чеков: 1", [
            ['dish_name' => 'Стейк <лосося>', 'mode' => 'not_cooking', 'until_ts' => strtotime('2026-12-06 20:25:00 +07:00')],
            ['dish_name' => 'Том ям', 'mode' => 'courier', 'until_ts' => strtotime('2026-12-07 11:00:00 +07:00')],
        ], $now);
        $this->assertSame("Открыто чеков: 1\n\nСтоп-лист:\n⛔ Стейк &lt;лосося&gt; — не готовим до 20:25\n⛔ Том ям — не доставляем до 07.12 11:00", $text);
        $this->assertSame('Открыто чеков: 1', TelegramAlertService::withStops('Открыто чеков: 1', [], $now), 'no stops — no block');
    }

    public function test_stoplist_button_opens_the_mini_app_screen(): void
    {
        $this->assertSame('https://t.me/VerandamyBot?startapp=stoplist', DishStopController::link('VerandamyBot'));
    }

    public function test_stoplist_right_alone_opens_the_screen(): void
    {
        $this->assertTrue(DishStopService::allowed(['telegram_username' => 'cook', 'permissions_json' => '{"stoplist":1}']));
        $this->assertFalse(DishStopService::allowed(['telegram_username' => '', 'permissions_json' => '{"stoplist":1}']), 'needs the Telegram nick');
    }
}
