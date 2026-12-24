<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Delivery\Http\DishStopController;
use App\Delivery\Services\DishStopService;
use App\Services\TelegramAlertService;
use PHPUnit\Framework\TestCase;

final class KitchenBoardTextTest extends TestCase
{
    public function test_board_in_the_owners_layout(): void
    {
        $m = (object)["openChecksDisplay" => "17", "waitLimitMinutes" => 25, "queueBar" => 6, "queueKitchen" => 11,
            "overdueBar" => 0, "overdueKitchen" => 3, "onTimeBar" => 135, "onTimeKitchen" => 98];
        $this->assertSame(
            "Открыто чеков: 17\n"
            . "Лимит времени: 25 мин\n"
            . "В очереди: 🍸6 / 🍔11\n"
            . "Долгих блюд: 🍸0 / 🍔3\n"
            . "Игноры: 🍸2|🍔0 🤖17\n"
            . "В тайминге: 🍸135 / 🍔98\n"
            . "🖥 <a href=\"https://sa133cb80.myhosting.works\">sa133cb80</a> 06.12 18:40",
            TelegramAlertService::statusText($m, "2026-12-06 18:40:02", [2, 0], 17, "sa133cb80.myhosting.works")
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
