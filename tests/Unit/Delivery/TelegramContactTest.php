<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Domain\TelegramContact;
use App\Delivery\Domain\TelegramUser;
use PHPUnit\Framework\TestCase;

final class TelegramContactTest extends TestCase
{
    public function test_line_has_the_nick_or_the_name_and_the_id(): void
    {
        $this->assertSame('Telegram: @dima · id 169510539', TelegramContact::line(new TelegramUser(169510539, 'Dima', '', 'dima')));
        $this->assertSame('Telegram: Anna B · id 7', TelegramContact::line(new TelegramUser(7, 'Anna', 'B')));
    }

    public function test_card_comment_is_written_only_when_empty_or_ours(): void
    {
        $u = new TelegramUser(7, 'Anna', '', 'anna');
        $this->assertSame('Telegram: @anna · id 7', TelegramContact::forCard('', $u));
        $this->assertSame('Telegram: @anna · id 7', TelegramContact::forCard('Telegram: @old · id 7', $u), 'our own line is refreshed');
        $this->assertNull(TelegramContact::forCard('Telegram: @anna · id 7', $u), 'nothing to change');
        $this->assertNull(TelegramContact::forCard('Анна | cb=7 | s=ig:@anna', $u), 'an influencer block is never touched');
        $this->assertNull(TelegramContact::forCard('VIP, любит столик у окна', $u), 'staff notes are never touched');
    }
}
