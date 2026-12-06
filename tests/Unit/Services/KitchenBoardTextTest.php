<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Delivery\Http\DishStopController;
use App\Delivery\Services\DishStopService;
use App\Services\TelegramAlertService;
use PHPUnit\Framework\TestCase;

final class KitchenBoardTextTest extends TestCase
{
    public function test_board_is_plain_words_with_one_emoji(): void
    {
        $m = (object)['openChecksDisplay' => '10', 'waitLimitMinutes' => 20, 'queueBar' => 0, 'queueKitchen' => 3,
            'overdueBar' => 0, 'overdueKitchen' => 1, 'onTimeBar' => 123, 'onTimeKitchen' => 88];
        $text = TelegramAlertService::statusText($m, '2026-12-06 17:45:02', ['items' => 2, 'tx' => 0], 16);
        $this->assertSame(
            "🍳 <b>Кухня сейчас</b> · обновлено 17:45\n"
            . "Открытых чеков: 10\n"
            . "Готовится: бар 0, кухня 3\n"
            . "Дольше 20 мин: бар 0, кухня 1\n"
            . "Вовремя сегодня: бар 123, кухня 88\n"
            . "Игноры сегодня: блюд 2, чеков 0, закрыто автоматически 16",
            $text
        );
        $this->assertStringNotContainsString('Srv', $text);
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
