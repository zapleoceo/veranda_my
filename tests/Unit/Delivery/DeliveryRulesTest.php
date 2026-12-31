<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Domain\DeliveryZone;
use App\Delivery\Infrastructure\DeliveryRules;
use App\OnlineOrder\Domain\GeoPoint;
use PHPUnit\Framework\TestCase;

final class DeliveryRulesTest extends TestCase
{
    public function test_owner_zone_contains_the_north_and_the_coast_but_not_cho_dam(): void
    {
        $r = new DeliveryRules();
        $this->assertTrue($r->contains(new GeoPoint(12.297279, 109.213613)), 'Đường Đệ (the owner\'s home)');
        $this->assertTrue($r->contains(new GeoPoint(12.282777, 109.201754)), 'Ba Làng');
        $this->assertTrue($r->contains(new GeoPoint(12.2655, 109.1985)), 'by Ponagar');
        $this->assertFalse($r->contains(new GeoPoint(12.255329, 109.191664)), 'Chợ Đầm, south of the river');
        $this->assertFalse($r->contains(new GeoPoint(12.2380, 109.1960)), 'city centre');
        $this->assertFalse($r->contains(new GeoPoint(12.29, 109.24)), 'the sea');
    }

    public function test_fee_free_threshold_and_cash_limit(): void
    {
        $r = new DeliveryRules();
        $this->assertSame(25000, $r->feeFor(199999));
        $this->assertSame(25000, $r->frontend()['fee_vnd']);
        $this->assertSame(25000, $r->quote(new GeoPoint(12.297279, 109.213613))->feeVnd);
        $this->assertSame(0, $r->feeFor(200000), 'free from 200 000');
        $this->assertTrue($r->cashAllowedFor(499999));
        $this->assertFalse($r->cashAllowedFor(500000), 'from 500 000: prepaid in full');
    }

    public function test_saved_values_win_and_a_bad_polygon_is_refused(): void
    {
        $r = new DeliveryRules();
        $r->save(15000, 300000, 0, false, DeliveryZone::fromArray([[0, 0], [0, 1], [1, 1], [1, 0]]), new GeoPoint(0.5, 0.5));
        $this->assertSame(15000, $r->feeFor(299999));
        $this->assertSame(0, $r->feeFor(300000));
        $this->assertFalse($r->cashAllowedFor(1), 'cash switched off');
        $this->assertTrue($r->contains(new GeoPoint(0.5, 0.5)));
        $this->assertNull(DeliveryZone::fromArray([[0, 0], [1, 1]]), 'two points are not an area');
        $this->assertNull(DeliveryZone::fromArray([[0, 0], [1, 'x'], [2, 2]]));
    }
}
