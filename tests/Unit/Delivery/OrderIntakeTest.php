<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Infrastructure\StaffNotifySettings;
use App\Delivery\Services\OrderIntake;
use App\Delivery\Services\PosterCashShift;
use PHPUnit\Framework\TestCase;

final class OrderIntakeTest extends TestCase
{
    private ?bool $shiftOpen = true;
    private \DateTimeImmutable $now;

    private function intake(): OrderIntake
    {
        $t = $this;
        $shift = new class($t) extends PosterCashShift {
            public function __construct(private OrderIntakeTest $t) {}
            public function current(bool $fresh = false): ?array { return $this->t->shift(); }
        };
        // Staff chat not configured: no Telegram calls, state only.
        $staff = new StaffNotifySettings(static fn() => throw new \RuntimeException('no db'));
        return new class(static fn() => throw new \RuntimeException('no db'), $shift, $staff, '', fn() => $t->clock()) extends OrderIntake {
            private array $mem = [];
            protected function load(): array { return $this->mem; }
            protected function save(array $values): void { $this->mem = $values + $this->mem; }
        };
    }

    public function shift(): ?array { return $this->shiftOpen === null ? null : ['open' => $this->shiftOpen, 'since' => '2026-12-01 09:50:00']; }
    public function clock(): \DateTimeImmutable { return $this->now; }

    private function at(string $hm): void
    {
        $this->now = new \DateTimeImmutable('2026-12-01 ' . $hm . ':00', new \DateTimeZone('Asia/Ho_Chi_Minh'));
    }

    public function test_open_only_with_a_shift_and_from_ten(): void
    {
        $i = $this->intake();
        $this->at('09:30');
        $this->assertSame(['open' => false, 'reason' => 'morning'], array_intersect_key($i->status(), ['open' => 1, 'reason' => 1]), 'shift open but before 10:00');
        $this->at('10:00');
        $this->assertTrue($i->status()['open']);
        $this->shiftOpen = false;
        $this->assertSame('shift_closed', $i->status()['reason']);
        $this->shiftOpen = null;
        $this->assertSame('unknown', $i->status()['reason'], 'Poster down: closed, not open');
    }

    public function test_pause_shows_a_countdown_and_ends_by_itself(): void
    {
        $i = $this->intake();
        $this->at('14:30');
        $i->pause($i->untilFor('intake_for', 60), '@bokarev_s');
        $s = $i->status();
        $this->assertSame('paused', $s['reason']);
        $this->assertSame('15:30', $s['until']->format('H:i'));
        $text = $i->text($this->now);
        $this->assertStringContainsString('НЕ ПРИНИМАЕМ', $text);
        $this->assertStringContainsString('Включится в 15:30 — через 1 ч 0 мин', $text);
        $this->assertStringContainsString('@bokarev_s', $text);
        $this->at('15:30');
        $this->assertTrue($i->status()['open'], 'the pause is over');
    }

    public function test_resume_and_tomorrow_ten(): void
    {
        $i = $this->intake();
        $this->at('22:00');
        $until = $i->untilFor('intake_at', 1000);
        $this->assertSame('2026-12-02 10:00', $until->format('Y-m-d H:i'), '«until tomorrow 10:00»');
        $i->pause($until, '@x');
        $this->assertFalse($i->status()['open']);
        $this->assertSame('', $i->resume('@x'));
        $this->assertTrue($i->status()['open']);
        $this->shiftOpen = false;
        $this->assertStringContainsString('смена закрыта', $i->resume('@x'), 'resume with the shift closed says why it stays closed');
    }

    public function test_missed_guests_are_counted_once_each_while_closed(): void
    {
        $i = $this->intake();
        $this->at('12:00');
        $this->shiftOpen = false;
        $i->announce('автоматически', $this->now);
        foreach ([5, 6, 5, 7] as $u) $i->noteMissed($u);
        $this->assertStringContainsString('Упустили гостей: <b>3</b>', $i->text($this->now));
        $this->shiftOpen = true;
        $i->noteMissed(8);
        $i->tick();
        $this->assertStringContainsString('За прошлую паузу упустили гостей: 3', $i->text($this->now), 'reopening keeps the last count');
    }

    public function test_poster_rows_tell_an_open_shift(): void
    {
        $this->assertTrue(PosterCashShift::fromRows([['date_end' => '', 'timeend' => '0', 'date_start' => '2026-12-01 09:50:00']])['open']);
        $this->assertFalse(PosterCashShift::fromRows([['date_end' => '2026-11-30 18:20:12', 'timeend' => '1796052012990']])['open']);
        $this->assertFalse(PosterCashShift::fromRows([])['open']);
    }
}
