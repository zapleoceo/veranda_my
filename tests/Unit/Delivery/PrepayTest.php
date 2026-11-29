<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Infrastructure\StaffNotifySettings;
use PHPUnit\Framework\TestCase;

final class PrepayTest extends TestCase
{
    public function test_topic_link_gives_group_and_topic(): void
    {
        $this->assertSame(['chat' => '-1003889942420', 'thread' => 5279], StaffNotifySettings::parseTarget('https://t.me/c/3889942420/5279/5283'));
    }

    public function test_message_link_without_topic(): void
    {
        $this->assertSame(['chat' => '-1003889942420', 'thread' => null], StaffNotifySettings::parseTarget('https://t.me/c/3889942420/5283'));
    }

    public function test_raw_ids(): void
    {
        $this->assertSame(['chat' => '-1003889942420', 'thread' => 5279], StaffNotifySettings::parseTarget('-1003889942420/5279'));
        $this->assertSame(['chat' => '-1003889942420', 'thread' => null], StaffNotifySettings::parseTarget(' -1003889942420 '));
        $this->assertNull(StaffNotifySettings::parseTarget('https://t.me/veranda'));
        $this->assertNull(StaffNotifySettings::parseTarget('hello'));
    }
}
