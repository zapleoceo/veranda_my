<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Domain\MapLinks;
use PHPUnit\Framework\TestCase;

final class MapLinksTest extends TestCase
{
    public function test_every_link_carries_the_same_six_decimal_pair(): void
    {
        $m = MapLinks::for(12.2512341, 109.1909869);
        $this->assertSame('12.251234, 109.190987', $m['text']);
        $this->assertSame('https://www.google.com/maps/search/?api=1&query=12.251234,109.190987', $m['google']);
        $this->assertSame('https://maps.apple.com/?ll=12.251234,109.190987&q=12.251234,109.190987', $m['apple']);
        $this->assertSame('geo:12.251234,109.190987?q=12.251234,109.190987', $m['geo']);
        $this->assertStringContainsString('mlat=12.251234&mlon=109.190987', $m['osm']);
    }
}
