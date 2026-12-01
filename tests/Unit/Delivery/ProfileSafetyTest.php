<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Contracts\HiddenAddressRepositoryInterface;
use App\Delivery\Contracts\LinkExpanderInterface;
use App\Delivery\Domain\GuestProfile;
use App\Delivery\Domain\OrderAppError;
use App\Delivery\Domain\TelegramUser;
use App\Delivery\Infrastructure\InitDataValidator;
use App\Delivery\Services\GuestAccountService;
use App\Delivery\Services\LocationService;
use App\Delivery\Services\PosterGuestDirectory;
use App\OnlineOrder\Contracts\GeocoderInterface;
use App\OnlineOrder\Domain\DeliveryAddress;
use App\OnlineOrder\Domain\GeoPoint;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Delivery\Support\FakeDirectory;
use Tests\Unit\Delivery\Support\FakeLinks;
use Tests\Unit\Delivery\Support\Fakes;

final class ProfileSafetyTest extends TestCase
{
    // Card #6 as Poster returned it before the incident.
    private const CARD = ['client_id' => '6', 'phone' => '+380 99 481 1889', 'phone_number' => '380994811889',
        'email' => 'old@example.com', 'birthday' => '1986-08-06'];

    public function test_changing_email_resends_the_phone(): void
    {
        $p = PosterGuestDirectory::updateParams(6, self::CARD, ['email' => 'new@example.com']);
        $this->assertSame('+380994811889', $p['phone'], 'phone must be sent or Poster wipes it');
        $this->assertSame('new@example.com', $p['email']);
        $this->assertSame('1986-08-06', $p['birthday']);
        $this->assertArrayNotHasKey('client_name', $p);
    }

    public function test_changing_birthday_keeps_email_and_phone(): void
    {
        $p = PosterGuestDirectory::updateParams(6, self::CARD, ['birthday' => '1990-01-02']);
        $this->assertSame(['client_id' => 6, 'phone' => '+380994811889', 'email' => 'old@example.com', 'birthday' => '1990-01-02'], $p);
    }

    public function test_already_wiped_phone_is_not_sent_as_zero(): void
    {
        $p = PosterGuestDirectory::updateParams(6, ['client_id' => '6', 'phone' => '', 'phone_number' => '0', 'birthday' => '0000-00-00'], ['email' => 'a@b.c']);
        $this->assertArrayNotHasKey('phone', $p);
        $this->assertArrayNotHasKey('birthday', $p);
    }

    public function test_wiped_phone_shows_empty_not_plus_zero(): void
    {
        $this->assertSame('', GuestProfile::fromPoster(['client_id' => 6, 'phone' => '', 'phone_number' => '0'])->phone);
    }

    public function test_explicit_missing_card_is_returned_as_null(): void
    {
        $dir = $this->directoryFailingWith(
            'Poster API Error: 12: Client not found (http=200, method=clients.getClient, params={"client_id":6})',
        );
        $this->assertNull($dir->get(6));
    }

    public function test_poster_outage_does_not_remove_the_guest_link(): void
    {
        $failure = 'Poster API Error: http=503 method=clients.getClient';
        $links = new FakeLinks();
        $links->link(5, 6);
        $accounts = new GuestAccountService($this->directoryFailingWith($failure), $links, new InitDataValidator('1:t'));
        try {
            $accounts->profile(new TelegramUser(5, 'Guest'));
            $this->fail('The outage must not be mistaken for a missing card');
        } catch (\Exception $e) {
            $this->assertSame($failure, $e->getMessage());
        }
        $this->assertSame(6, $links->clientIdFor(5));
    }

    private function directoryFailingWith(string $message): PosterGuestDirectory
    {
        $api = $this->createMock(\App\Classes\PosterAPI::class);
        $api->expects($this->once())->method('request')
            ->with('clients.getClient', ['client_id' => 6], 'GET')
            ->willThrowException(new \Exception($message));
        $provider = $this->createStub(\App\Payday3\Contracts\PosterApiProviderInterface::class);
        $provider->method('client')->willReturn($api);
        return new PosterGuestDirectory($provider, 1);
    }

    // ─── hidden addresses ─────────────────────────────────────────

    private function accounts(FakeDirectory $dir, FakeLinks $links, HiddenAddressRepositoryInterface $hidden): GuestAccountService
    {
        return new GuestAccountService($dir, $links, new InitDataValidator('1:t'), $hidden);
    }

    private function hiddenRepo(): HiddenAddressRepositoryInterface
    {
        return new class implements HiddenAddressRepositoryInterface {
            public array $rows = [];
            public function hiddenFor(int $clientId): array { return $this->rows[$clientId] ?? []; }
            public function hide(int $clientId, int $addressId): void { $this->rows[$clientId][] = $addressId; }
        };
    }

    public function test_removed_address_disappears_from_profile_and_stays_hidden(): void
    {
        $dir = new FakeDirectory();
        $dir->clients[6] = Fakes::posterClient(6, '380994811889', ['addresses' => [
            ['id' => 6, 'address1' => 'Tran Phu 86'], ['id' => 62, 'address1' => 'https://maps.app.goo.gl/jjB7'],
        ]]);
        $links = new FakeLinks(); $links->link(5, 6);
        $hidden = $this->hiddenRepo();
        $acc = $this->accounts($dir, $links, $hidden);
        $user = new TelegramUser(5, 'Dima');

        $this->assertCount(2, $acc->profile($user)->addresses);
        $after = $acc->removeAddress($user, 62);
        $this->assertSame([6], array_map(fn($a) => $a->id, $after->addresses));
        $this->assertSame([6], array_map(fn($a) => $a->id, $acc->profile($user)->addresses), 'still hidden on next load');
    }

    public function test_cannot_remove_someone_elses_address(): void
    {
        $dir = new FakeDirectory();
        $dir->clients[6] = Fakes::posterClient(6, '380994811889', ['addresses' => [['id' => 6, 'address1' => 'Tran Phu 86']]]);
        $links = new FakeLinks(); $links->link(5, 6);
        $this->expectException(OrderAppError::class);
        $this->accounts($dir, $links, $this->hiddenRepo())->removeAddress(new TelegramUser(5, 'Dima'), 999);
    }

    // ─── address given as a Google Maps link ──────────────────────

    public function test_link_address_becomes_pin_and_street_link_kept_for_courier(): void
    {
        $geo = new class implements GeocoderInterface {
            public function geocode(string $address): ?GeoPoint { return null; }
            public function reverse(GeoPoint $point): ?string { return 'Tran Phu 86, Nha Trang'; }
        };
        $links = new class implements LinkExpanderInterface {
            public function expand(string $url): ?string { return 'https://www.google.com/maps/place/X/data=!3d12.2388!4d109.1967'; }
        };
        $a = (new LocationService($geo, $links))->enrich(new DeliveryAddress('https://maps.app.goo.gl/jjB7Sq8Pvp1UjV3S8', null, 'Room 5', ''));
        $this->assertSame('Tran Phu 86, Nha Trang', $a->text);
        $this->assertSame(12.2388, $a->point->lat);
        $this->assertSame('Room 5', $a->apartment);
        $this->assertSame('https://maps.app.goo.gl/jjB7Sq8Pvp1UjV3S8', $a->note);
    }

    public function test_plain_address_is_untouched(): void
    {
        $geo = $this->createStub(GeocoderInterface::class);
        $links = $this->createStub(LinkExpanderInterface::class);
        $in = new DeliveryAddress('Tran Phu 86');
        $this->assertSame($in, (new LocationService($geo, $links))->enrich($in));
    }
}
