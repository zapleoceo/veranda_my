<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Contracts\SiteMenuLayoutInterface;
use App\Delivery\Services\BusinessLunchCalendar;
use App\Delivery\Services\BusinessLunchMenu;
use App\Delivery\Services\DishStopService;
use App\Delivery\Services\GuestMenuService;
use App\Infrastructure\Database;
use App\Order\Domain\MenuItem;
use App\Services\MenuPublicService;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Delivery\Support\FakeMenu;
use Tests\Unit\Delivery\Support\FakeStats;

require_once __DIR__ . '/Support/Fakes.php';

final class BusinessLunchMenuTest extends TestCase
{
    protected function setUp(): void
    {
        $this->previousFlag = $_ENV['BUSINESS_LUNCH_SCHEDULE'] ?? null;
        $_ENV['BUSINESS_LUNCH_SCHEDULE'] = 'on';
    }

    private ?string $previousFlag = null;

    protected function tearDown(): void
    {
        if ($this->previousFlag === null) unset($_ENV['BUSINESS_LUNCH_SCHEDULE']);
        else $_ENV['BUSINESS_LUNCH_SCHEDULE'] = $this->previousFlag;
    }

    private function database(array $publicRows = []): Database
    {
        $stops = array_map(
            static fn(int $id): array => ['dish_id' => $id, 'mode' => 'not_cooking'],
            array_slice(BusinessLunchCalendar::DISHES, 1),
        );
        $stops[] = ['dish_id' => 222, 'mode' => 'courier'];
        $db = $this->createMock(Database::class);
        $db->method('t')->willReturnArgument(0);
        $db->method('query')->willReturnCallback(function (string $sql, array $params) use ($publicRows, $stops) {
            $stmt = $this->createMock(PDOStatement::class);
            if (str_contains($sql, 'delivery_courier_holds')) {
                $stmt->method('fetchAll')->willReturn($stops);
            } else {
                $rows = $publicRows;
                if (str_contains($sql, 'p.poster_id IN (')) {
                    $rows = array_filter($rows, static fn(array $row): bool => in_array(
                        $row['poster_id'], array_slice($params, 3), true,
                    ));
                }
                $stmt->method('fetchAll')->willReturn($rows);
            }
            return $stmt;
        });
        return $db;
    }

    public function testHomeAndPublicMenuUseOnePublishedLunchAndKeepOtherDishes(): void
    {
        $row = static fn(int $id, int $cat): array => [
            'poster_id' => $id, 'title' => "Dish {$id}", 'price_raw' => 75000,
            'workshop_id' => 1, 'main_label' => 'Kitchen', 'category_id' => $cat,
            'category_ru' => $cat === 2 ? BusinessLunchMenu::LABELS['ru'] : 'Супы',
            'sub_label' => $cat === 2 ? BusinessLunchMenu::LABELS['en'] : 'Soups',
        ];
        $db = $this->database([$row(222, 1), $row(671, 1), $row(671, 2), $row(672, 2)]);
        $menu = new MenuPublicService($db, new DishStopService($db));
        $cats = $menu->getMenuData('en')[1]['cats'];
        self::assertSame([222], array_column($cats[1]['items'], 'poster_id'));
        self::assertSame([671], array_column($cats[2]['items'], 'poster_id'));
        self::assertSame(671, $menu->getBusinessLunch('en')['poster_id']);
        self::assertSame(75000, $menu->getBusinessLunch('en')['price_raw']);
    }

    public function testGuestMenuNeedsPublishedLunchButKeepsExistingStops(): void
    {
        $site = $this->createMock(SiteMenuLayoutInterface::class);
        $lunchNames = ['ru' => BusinessLunchMenu::LABELS['ru'], 'en' => 'Business lunch', 'vi' => 'Cơm trưa'];
        $site->method('layout')->willReturn([
            ['section_id' => 1, 'section' => [], 'category_id' => 1,
                'category' => ['ru' => 'Супы'], 'poster_ids' => [222, 671]],
            ['section_id' => 1, 'section' => [], 'category_id' => 2,
                'category' => $lunchNames, 'poster_ids' => [671, 672]],
        ]);
        $poster = new FakeMenu(array_map(
            static fn(int $id): MenuItem => new MenuItem($id, 1, "Dish {$id}", 75000, false, '', [], [], 0),
            [222, 671, 672],
        ));
        $stops = new DishStopService($this->database());
        $view = (new GuestMenuService($poster, new FakeStats(), 15, null, $site, $stops))->view();
        self::assertSame([[222, 1], [671, 2]], array_map(
            static fn(array $p): array => [$p['id'], $p['category_id']],
            $view['products'],
        ));
        self::assertSame($lunchNames, $view['categories'][1]['names']);
        self::assertContains(222, $view['delivery_stop_ids']);
        self::assertNotContains(222, $view['stop_ids']);

        $fallback = (new GuestMenuService($poster, new FakeStats(), 15, null, null, $stops))->view();
        self::assertSame([222], array_column($fallback['products'], 'id'));
    }
}
