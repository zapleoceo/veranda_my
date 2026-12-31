<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Services\BusinessLunchCalendar;
use App\Delivery\Services\DishStopService;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Delivery\Support\{FakeHoldsDb, FakeRegister};

require_once __DIR__ . '/Support/FakeHoldsDb.php';

final class BusinessLunchCalendarTest extends TestCase
{
    public function testWeekendBreakfastAndScheduledOrder(): void
    {
        $start = strtotime('2027-01-02T10:00:00+07:00');
        $menu = [145 => (object)['categoryId' => 14], 686 => (object)['categoryId' => 8]];
        $filter = static fn(int $now, ?int $later = null) =>
            array_keys(\App\Delivery\Services\BusinessLunchMenu::filterBreakfast($menu, $now, $later));
        self::assertSame([686], $filter($start - 1));
        self::assertSame([145, 686], $filter($start));
        self::assertSame([145, 686], $filter($start + 17999));
        self::assertSame([686], $filter($start + 18000));
        self::assertSame([686], $filter($start, $start + 18000));
        self::assertNull(BusinessLunchCalendar::dishAt($start));
    }

    public function testEachLocalDayAndMidnight(): void
    {
        $week = [671, 672, 676, 664, 667, null, null];
        $monday = strtotime('2026-12-28T10:00:00+07:00');
        foreach ($week as $day => $expected) {
            $at = $monday + $day * 86400;
            self::assertSame($expected, BusinessLunchCalendar::dishAt($at));
            self::assertNull(BusinessLunchCalendar::dishAt($at - 1));
            self::assertNull(BusinessLunchCalendar::dishAt($at - 36000));
            self::assertNull(BusinessLunchCalendar::dishAt($at - 36001));
            self::assertSame($expected, BusinessLunchCalendar::dishAt($at + 17999));
            self::assertNull(BusinessLunchCalendar::dishAt($at + 18000));
            self::assertCount($expected === null ? 5 : 4, BusinessLunchCalendar::unavailableAt($at));
        }
        self::assertSame($monday, BusinessLunchCalendar::nextStart(671, $monday - 1));
        self::assertSame(strtotime('2027-01-04T10:00:00+07:00'),
            BusinessLunchCalendar::nextStart(671, $monday + 5 * 86400));
    }

    public function testSingleCronRecoversAfterDowntimeAndProtectsCheckoutAtClosingTime(): void
    {
        $db = new FakeHoldsDb();
        $pos = new FakeRegister();
        $now = strtotime('2026-12-28T14:59:59+07:00');
        $clock = static function () use (&$now): int { return $now; };
        $stops = new DishStopService($db, $pos, clock: $clock, businessLunch: true);

        self::assertCount(4, $stops->active()['all']);
        self::assertCount(5, $stops->active($now, $now + 1)['all']);
        $stops->restoreDue();
        $stops->restoreDue();
        self::assertSame(4, $pos->writes);
        self::assertCount(4, $db->rows);
        self::assertFalse($pos->visible[672]);

        // Wednesday: cron missed the whole Tuesday. Do not briefly show its lunch while catching up.
        $now = strtotime('2026-12-30T10:00:00+07:00');
        $restarted = new DishStopService($db, $pos, clock: $clock, businessLunch: true);
        self::assertCount(5, $restarted->active()['all']);
        $restarted->restoreDue();
        self::assertEqualsCanonicalizing([671, 672, 664, 667], $restarted->active()['all']);
        self::assertTrue($pos->visible[676]);
        self::assertFalse($pos->visible[672]);
        self::assertSame(6, $pos->writes);
        $restarted->restoreDue();
        self::assertSame(6, $pos->writes);
    }

    public function testManualKitchenAndCourierStopsOutliveTheCalendarIndependently(): void
    {
        $db = new FakeHoldsDb();
        $pos = new FakeRegister();
        $now = strtotime('2027-01-03T12:00:00+07:00');
        $clock = static function () use (&$now): int { return $now; };
        $stops = new DishStopService($db, $pos, clock: $clock, businessLunch: true);
        $stops->restoreDue();
        $stops->add(671, 'Ланч', '@staff', 'not_cooking', 0, 'Ручной стоп', str_repeat('a', 32), '2027-01-05');
        $stops->add(671, 'Ланч', '@staff', 'courier', 0, 'Нет доставки', str_repeat('b', 32), '2027-01-06');
        self::assertSame(5, $pos->writes);
        $now = strtotime('2027-01-04T10:00:00+07:00');
        $stops->restoreDue();
        self::assertFalse($pos->visible[671]);
        self::assertContains(671, $stops->active()['all']);
        $stops->end(6, '@staff');
        self::assertTrue($pos->visible[671]);
        self::assertNotContains(671, $stops->active()['all']);
        self::assertContains(671, $stops->active()['delivery']);
    }

    public function testOnlyVerifiedOwnStopCanBeReopened(): void
    {
        $db = new FakeHoldsDb();
        $pos = new FakeRegister();
        $pos->visible[671] = false; // independent Poster stop already existed
        $now = strtotime('2027-01-03T12:00:00+07:00');
        $clock = static function () use (&$now): int { return $now; };
        $stops = new DishStopService($db, $pos, clock: $clock, businessLunch: true);
        $stops->restoreDue();
        self::assertSame(4, $pos->writes);
        $now = strtotime('2027-01-04T10:00:00+07:00');
        self::assertSame(['restored' => 0, 'failed' => 1], $stops->restoreDue());
        self::assertContains(671, $stops->active()['all']);
        self::assertSame(4, $pos->writes);

        $pos->visible[671] = true; // its actual owner releases it, our job only reads
        $stops->restoreDue();
        self::assertNotContains(671, $stops->active()['all']);
        self::assertSame(4, $pos->writes);
    }

    public function testPosterReadCrossingClosingTimeCannotRestoreYesterdaysLunch(): void
    {
        $db = new FakeHoldsDb();
        $pos = new class extends FakeRegister {
            public ?\Closure $afterRead = null;

            public function state(int $productId): array
            {
                $state = parent::state($productId);
                if ($productId === 671 && $this->afterRead !== null) ($this->afterRead)();
                return $state;
            }
        };
        $now = strtotime('2027-01-03T12:00:00+07:00');
        $clock = static function () use (&$now): int { return $now; };
        $stops = new DishStopService($db, $pos, clock: $clock, businessLunch: true);
        $stops->restoreDue();
        $now = strtotime('2027-01-04T14:59:59+07:00');
        $pos->afterRead = static function () use (&$now): void { $now++; };
        $stops->restoreDue();
        self::assertNull(BusinessLunchCalendar::dishAt($now));
        self::assertFalse($pos->visible[671]);
        self::assertSame(5, $pos->writes);
        $pos->afterRead = null;
        $now = strtotime('2027-01-05T10:00:00+07:00');
        $stops->restoreDue();
        self::assertFalse($pos->visible[671]);
        self::assertTrue($pos->visible[672]);
    }

    public function testAnEarlierManualStopHandsOffOnlyConfirmedVisibility(): void
    {
        $db = new FakeHoldsDb();
        $pos = new FakeRegister();
        $now = strtotime('2026-12-28T12:00:00+07:00');
        $clock = static function () use (&$now): int { return $now; };
        $stops = new DishStopService($db, $pos, clock: $clock, businessLunch: true);
        $stops->add(671, 'Ланч', '@staff', 'not_cooking', 0, 'Ручной стоп', str_repeat('a', 32), '2026-12-30');
        $stops->restoreDue();
        $now = strtotime('2026-12-29T10:00:00+07:00');
        $stops->restoreDue();
        $now = strtotime('2026-12-30T10:00:00+07:00');
        $stops->restoreDue();
        self::assertFalse($pos->visible[671]);
        $now = strtotime('2027-01-04T10:00:00+07:00');
        $stops->restoreDue();
        self::assertTrue($pos->visible[671]);
        self::assertNotContains(671, $stops->active()['all']);
    }
}
