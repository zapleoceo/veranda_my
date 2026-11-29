<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Contracts\LinkExpanderInterface;
use App\Delivery\Domain\MapsLink;
use App\Delivery\Domain\OrderAppError;
use App\Delivery\Services\LocationService;
use App\OnlineOrder\Contracts\GeocoderInterface;
use App\OnlineOrder\Domain\GeoPoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocationTest extends TestCase
{
    /** @return array<string, array{string, float, float}> */
    public static function linksWithCoordinates(): array
    {
        return [
            'place marker beats viewport' => [
                'https://www.google.com/maps/place/Veranda/@12.2400000,109.1900000,17z/data=!3m1!4b1!4m6!3m5!1s0x3170677:0x1!8m2!3d12.2387911!4d109.1967491!16s',
                12.238791, 109.196749,
            ],
            'viewport only' => ['https://www.google.com/maps/@12.2451,109.1943,18z', 12.2451, 109.1943],
            'q= pair' => ['https://maps.google.com/?q=12.238791,109.196749', 12.238791, 109.196749],
            'q= with space after comma' => ['https://www.google.com/maps?q=12.2388,+109.1967&z=17', 12.2388, 109.1967],
            'api query=' => ['https://www.google.com/maps/search/?api=1&query=12.2388%2C109.1967', 12.2388, 109.1967],
            'search path' => ['https://www.google.com/maps/search/12.238791,+109.196749?entry=tts', 12.238791, 109.196749],
            'dropped pin in DMS' => ["https://www.google.com/maps/place/12%C2%B014'19.7%22N+109%C2%B011'48.3%22E/@12.2387,109.1967,17z", 12.238806, 109.196750],
            'directions destination' => ['https://www.google.com/maps/dir/?api=1&destination=12.2388,109.1967', 12.2388, 109.1967],
            'vietnam domain' => ['https://www.google.com.vn/maps/@12.2451,109.1943,15z', 12.2451, 109.1943],
            'EU consent wall' => ['https://consent.google.com/m?continue=https://www.google.com/maps/%4012.2451,109.1943,15z&gl=DE', 12.2451, 109.1943],
        ];
    }

    #[DataProvider('linksWithCoordinates')]
    public function test_coordinates_are_read_from_google_links(string $url, float $lat, float $lng): void
    {
        $c = MapsLink::coordinates($url);
        $this->assertNotNull($c);
        $this->assertEqualsWithDelta($lat, $c[0], 0.00001);
        $this->assertEqualsWithDelta($lng, $c[1], 0.00001);
    }

    public function test_map_centre_is_not_a_pin_but_a_marker_is(): void
    {
        $this->assertFalse(MapsLink::pinned('https://www.google.com/maps/@12.2451,109.1943,18z'));
        $this->assertFalse(MapsLink::pinned('https://www.google.com/maps?center=12.24,109.19&zoom=15'));
        $this->assertTrue(MapsLink::pinned('https://www.google.com/maps/place/X/@12.24,109.19,17z/data=!3d12.2388!4d109.1967'));
        $this->assertTrue(MapsLink::pinned('https://maps.google.com/?q=12.238791,109.196749'));
        $this->assertTrue(MapsLink::pinned("https://www.google.com/maps/place/12%C2%B014'19.7%22N+109%C2%B011'48.3%22E/@12.2387,109.1967,17z"));
    }

    public function test_link_with_only_the_map_centre_is_approximate(): void
    {
        $p = $this->service()->fromLink('https://www.google.com/maps/@12.2451,109.1943,18z');
        $this->assertFalse($p->exact);
        $this->assertTrue($this->service()->fromLink('https://maps.google.com/?q=12.238791,109.196749')->exact);
    }

    public function test_named_place_without_numbers_gives_a_name_to_geocode(): void
    {
        $url = 'https://www.google.com/maps/place/Muong+Thanh+Luxury+Nha+Trang/data=!4m2!3m1!1s0x31706';
        $this->assertNull(MapsLink::coordinates($url));
        $this->assertSame('Muong Thanh Luxury Nha Trang', MapsLink::placeName($url));
    }

    public function test_link_is_found_inside_shared_text(): void
    {
        $this->assertSame('https://maps.app.goo.gl/AbCd123?g_st=ic', MapsLink::extract("Мой адрес:\nhttps://maps.app.goo.gl/AbCd123?g_st=ic."));
    }

    public function test_only_google_hosts_are_maps_links(): void
    {
        $this->assertTrue(MapsLink::isShort('https://maps.app.goo.gl/AbCd'));
        $this->assertTrue(MapsLink::isShort('https://goo.gl/maps/AbCd'));
        $this->assertFalse(MapsLink::isShort('https://goo.gl/AbCd'), 'generic goo.gl is not a map');
        $this->assertTrue(MapsLink::isGoogle('https://www.google.com.vn/maps/@1,2'));
        $this->assertFalse(MapsLink::isMapsLink('https://evil.example/maps/@12.2,109.1'));
        $this->assertFalse(MapsLink::isMapsLink('https://google.com.evil.io/maps'));
        $this->assertFalse(MapsLink::isMapsLink('http://169.254.169.254/latest'));
    }

    // ─── LocationService ──────────────────────────────────────────

    private function service(?string $expandsTo = null, ?GeoPoint $geocoded = null, ?string $reverse = 'Tran Phu 86, Nha Trang', array &$expanded = []): LocationService
    {
        $geo = new class($geocoded, $reverse) implements GeocoderInterface {
            public function __construct(private ?GeoPoint $g, private ?string $r) {}
            public function geocode(string $address): ?GeoPoint { return $this->g; }
            public function reverse(GeoPoint $point): ?string { return $this->r; }
        };
        $links = new class($expandsTo, $expanded) implements LinkExpanderInterface {
            public function __construct(private ?string $to, private array &$log) {}
            public function expand(string $url): ?string { $this->log[] = $url; return $this->to; }
        };
        return new LocationService($geo, $links);
    }

    public function test_current_location_gets_a_readable_address(): void
    {
        $p = $this->service()->fromCoordinates(12.2387911, 109.1967491);
        $this->assertSame(12.238791, $p->point->lat);
        $this->assertSame('Tran Phu 86, Nha Trang', $p->point->address);
    }

    public function test_without_reverse_geocoding_coordinates_are_the_address(): void
    {
        $p = $this->service(reverse: null)->fromCoordinates(12.2388, 109.1967);
        $this->assertSame('12.238800, 109.196700', $p->point->address);
    }

    public function test_short_link_is_expanded_then_read(): void
    {
        $log = [];
        $p = $this->service('https://www.google.com/maps/place/X/@1,1,17z/data=!3d12.2388!4d109.1967', expanded: $log)
            ->fromLink('https://maps.app.goo.gl/AbCd123?g_st=ic');
        $this->assertSame(['https://maps.app.goo.gl/AbCd123?g_st=ic'], $log);
        $this->assertSame(12.2388, $p->point->lat);
        $this->assertTrue($p->exact);
    }

    public function test_full_link_is_not_fetched(): void
    {
        $log = [];
        $this->service(expanded: $log)->fromLink('https://www.google.com/maps/@12.2451,109.1943,18z');
        $this->assertSame([], $log);
    }

    public function test_place_name_is_geocoded(): void
    {
        $p = $this->service(geocoded: new GeoPoint(12.25, 109.19, 'Muong Thanh'))
            ->fromLink('https://www.google.com/maps/place/Muong+Thanh+Luxury/data=!4m2');
        $this->assertSame(12.25, $p->point->lat);
        $this->assertSame('Muong Thanh Luxury', $p->point->address, 'the guest sees the name from their link');
        $this->assertFalse($p->exact, 'a geocoded name is only approximate');
    }

    public function test_business_name_unknown_to_geocoder_falls_back_to_street(): void
    {
        $asked = [];
        $geo = new class($asked) implements GeocoderInterface {
            public function __construct(private array &$asked) {}
            public function geocode(string $address): ?GeoPoint {
                $this->asked[] = $address;
                return str_starts_with($address, 'Veranda') ? null : new GeoPoint(12.27, 109.2);
            }
            public function reverse(GeoPoint $point): ?string { return null; }
        };
        $links = new class implements LinkExpanderInterface { public function expand(string $url): ?string { return null; } };
        $p = (new LocationService($geo, $links))
            ->fromLink('https://www.google.com/maps/place/Veranda+-+restaurant+%26+bar,+Tr%E1%BA%A7n+Kh%C3%A1t+Ch%C3%A2n,+Nha+Trang/data=!4m2');
        $this->assertSame(['Veranda - restaurant & bar, Trần Khát Chân, Nha Trang', 'Trần Khát Chân, Nha Trang'], $asked);
        $this->assertSame(12.27, $p->point->lat);
    }

    public function test_query_variants_for_a_long_vietnamese_place(): void
    {
        $this->assertSame([
            'Veranda, Trần Khát Chân, Đường Đệ, Vĩnh Hòa, Nha Trang, Khánh Hòa',
            'Trần Khát Chân, Đường Đệ, Vĩnh Hòa, Nha Trang, Khánh Hòa',
            'Trần Khát Chân, Nha Trang',
            'Veranda, Nha Trang',
        ], LocationService::queries('Veranda, Trần Khát Chân, Đường Đệ, Vĩnh Hòa, Nha Trang, Khánh Hòa'));
        $this->assertSame(['Muong Thanh'], LocationService::queries('Muong Thanh'));
    }

    /** @return array<string, array{string}> */
    public static function badLinks(): array
    {
        return [
            'not a link'      => ['Tran Phu 86'],
            'other site'      => ['https://evil.example/maps/@12.2,109.1,17z'],
            'internal host'   => ['http://127.0.0.1/maps/@12.2,109.1'],
            'dead short link' => ['https://maps.app.goo.gl/nothing'],
        ];
    }

    #[DataProvider('badLinks')]
    public function test_unusable_links_are_rejected(string $text): void
    {
        try {
            $this->service()->fromLink($text);
            $this->fail('expected link_unrecognized');
        } catch (OrderAppError $e) {
            $this->assertSame('link_unrecognized', $e->errorCode);
        }
    }

    public function test_impossible_coordinates_are_rejected(): void
    {
        $this->expectException(OrderAppError::class);
        $this->service()->fromCoordinates(0.0, 0.0);
    }
}
