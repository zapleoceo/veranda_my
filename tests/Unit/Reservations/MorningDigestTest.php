<?php

declare(strict_types=1);

namespace Tests\Unit\Reservations;

use App\Reservations\MorningDigest;
use PHPUnit\Framework\TestCase;

final class MorningDigestTest extends TestCase
{
    private static function day(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-05 00:00:00', new \DateTimeZone('Asia/Ho_Chi_Minh')); // суббота
    }

    public function test_the_approved_format(): void
    {
        $tz = new \DateTimeZone('Asia/Ho_Chi_Minh');
        $text = MorningDigest::build(self::day(), [
            ['time' => '13:00', 'guests' => 2, 'hall' => 'Терраса', 'table' => '4', 'comment' => ''],
            ['time' => '19:00', 'guests' => 6, 'hall' => '', 'table' => '21', 'comment' => "День рождения\nТг: @ivan_petrov, +84 905 123 456"],
            ['time' => '20:30', 'guests' => 4, 'hall' => '', 'table' => '', 'comment' => ''],
        ], [['time' => '19:30', 'text' => 'Дюна']], [
            ['dish_name' => 'Свиной шашлык', 'mode' => 'not_cooking', 'until_ts' => (new \DateTimeImmutable('2026-12-05 14:00', $tz))->getTimestamp()],
        ]);
        $this->assertSame(
            "☀️ <b>Доброе утро, команда!</b>\n"
            . "5 декабря, суббота\n"
            . "\n"
            . "📅 Брони с сайта: 3 (12 гостей)\n"
            . "• 13:00 — 2 гостя, Терраса, стол 4\n"
            . "• 19:00 — 6 гостей, стол 21 — День рождения\n"
            . "• 20:30 — 4 гостя\n"
            . "\n"
            . "🎬 Вечером кино: «Дюна», 19:30\n"
            . "🚫 На стопе: свиной шашлык (до 14:00)",
            $text
        );
        $this->assertStringNotContainsString('905', $text, 'no phones');
        $this->assertStringNotContainsString('ivan', $text, 'no handles');
        $this->assertStringNotContainsString('напоминать', $text);
    }

    public function test_quiet_day_is_one_line_and_hides_empty_blocks(): void
    {
        $this->assertSame(
            "☀️ <b>Доброе утро, команда!</b>\n5 декабря, суббота\n\n📅 Брони с сайта: на сегодня нет",
            MorningDigest::build(self::day(), [], [], [])
        );
        $this->assertStringContainsString('не удалось проверить', MorningDigest::build(self::day(), [], [], [], false));
    }

    public function test_courier_stop_and_plurals(): void
    {
        $text = MorningDigest::build(self::day(), [['time' => '18:00', 'guests' => 1]], [], [
            ['dish_name' => 'Том ям', 'mode' => 'courier', 'until_ts' => self::day()->modify('+1 day 11:00')->getTimestamp()],
        ]);
        $this->assertStringContainsString('📅 Брони с сайта: 1 (1 гость)', $text);
        $this->assertStringContainsString('🚫 На стопе: том ям (не доставляем до 06.12 11:00)', $text);
        $this->assertSame(['21 гость', '22 гостя', '11 гостей', '5 гостей'], array_map([MorningDigest::class, 'guests'], [21, 22, 11, 5]));
    }
}
