<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure;

use App\Afisha\AfishaUpdater;
use App\Controllers\Admin\TelegramAdminController;
use App\Infrastructure\TelegramRoutes;
use PHPUnit\Framework\TestCase;

final class TelegramRoutesTest extends TestCase
{
    private static function env(array $vars): \Closure
    {
        return static fn(string $k): string => (string) ($vars[$k] ?? '');
    }

    public function test_unsaved_route_keeps_the_old_destination(): void
    {
        $sync = TelegramRoutes::decode('sync_report', null, self::env([]));
        $this->assertSame(TelegramRoutes::OWNER_DM, $sync['chat'], 'the sync report went to the owner DM before');
        $this->assertTrue($sync['enabled']);

        $afisha = TelegramRoutes::decode('afisha', null, self::env(['AFISHA_NOTIFY_CHAT_ID' => '-100777']));
        $this->assertSame('-100777', $afisha['chat'], 'afisha read AFISHA_NOTIFY_CHAT_ID before');
        $this->assertNull($afisha['thread']);
    }

    public function test_new_order_notice_is_off_until_a_chat_is_chosen(): void
    {
        $r = TelegramRoutes::decode('new_order', null, self::env(['TELEGRAM_CHAT_ID' => '-100555']));
        $this->assertSame('', $r['chat'], 'no .env fallback: nothing posted to a chat nobody chose');
        $saved = TelegramRoutes::decode('new_order', TelegramRoutes::encode('-1003889942420', 18305, true), self::env([]));
        $this->assertSame(['-1003889942420', 18305], [$saved['chat'], $saved['thread']]);
        $this->assertSame(['chat' => '-1003889942420', 'thread' => 18305], TelegramAdminController::parseTarget('https://t.me/c/3889942420/18305/19222'));
    }

    public function test_saved_route_wins_over_env(): void
    {
        $raw = TelegramRoutes::encode('-1003889942420', 5279, true, 'zapleosoft', 'Старшие и отчеты');
        $r = TelegramRoutes::decode('afisha', $raw, self::env(['AFISHA_NOTIFY_CHAT_ID' => '169510539']));
        $this->assertSame(['-1003889942420', 5279, true, '@zapleosoft', 'Старшие и отчеты'],
            [$r['chat'], $r['thread'], $r['enabled'], $r['mention'], $r['title']]);

        $off = TelegramRoutes::decode('sync_report', TelegramRoutes::encode('-1001', null, false), self::env([]));
        $this->assertFalse($off['enabled']);
    }

    public function test_mentions_are_cleaned(): void
    {
        $this->assertSame('@zapleosoft @ce_akh1', TelegramRoutes::cleanMention('zapleosoft, @ce_akh1 @zapleosoft'));
        $this->assertSame('', TelegramRoutes::cleanMention('<b>@x</b>'), 'too short / markup is dropped');
    }

    public function test_targets_from_links_and_ids(): void
    {
        $this->assertSame(['chat' => '-1003889942420', 'thread' => 5279], TelegramAdminController::parseTarget('https://t.me/c/3889942420/5279/5283'));
        $this->assertSame(['chat' => '169510539', 'thread' => null], TelegramAdminController::parseTarget('169510539'));
        $this->assertNull(TelegramAdminController::parseTarget('hello'));
    }

    public function test_films_in_an_afisha_update_are_listed_for_the_tag(): void
    {
        $plan = ['days' => [
            3 => ['type' => 'film', 'ru' => ['title' => 'Кино', 'sessions' => [['time' => '19:00', 'text' => 'Дюна (2021)'], ['time' => '21:30', 'text' => 'Шрек']]]],
            6 => ['type' => 'music', 'ru' => ['title' => 'Живая музыка', 'sessions' => [['time' => '20:00', 'text' => 'Рядновы']]]],
            0 => ['type' => 'film', 'ru' => ['title' => 'Семейное кино', 'sessions' => []]],
        ]];
        $this->assertSame(['Ср Дюна (2021)', 'Ср Шрек', 'Вс Семейное кино'], AfishaUpdater::films($plan));
        $this->assertSame([], AfishaUpdater::films(['days' => [6 => $plan['days'][6]]]));
    }
}
