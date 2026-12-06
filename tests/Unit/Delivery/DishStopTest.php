<?php
declare(strict_types=1);
namespace Tests\Unit\Delivery;
use App\Delivery\Services\DishStopService;
use App\Delivery\Services\GuestMenuService;
use App\Infrastructure\Database;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Delivery\Support\{FakeMenu,FakeStats,Fakes};
require_once __DIR__.'/Support/Fakes.php';

final class DishStopTest extends TestCase
{
    public function testNoDefaultManagerPermissionAndSameExplicitBitsAsPause(): void
    {
        self::assertFalse(DishStopService::allowed([]));
        self::assertFalse(DishStopService::allowed(['telegram_username'=>'','permissions_json'=>'{"admin":true}']));
        self::assertFalse(DishStopService::allowed(['telegram_username'=>'ab','permissions_json'=>'{"vposter_button":true}']));
        foreach (['telegram_ack','exclude_toggle','admin'] as $grant) {
            self::assertTrue(DishStopService::allowed(['telegram_username'=>'ab','permissions_json'=>json_encode([$grant=>true])]));
        }
    }
    public function testPeriodReasonAndUnsupportedPosFailClosed(): void
    {
        foreach ([['not_cooking',15,'test'], ['courier',0,'test'], ['courier',15," \t "],['courier',15,str_repeat('я',501)]] as $v) {
            try { DishStopService::validate(...$v); self::fail('Invalid stop'); }
            catch (\InvalidArgumentException) { $this->addToAssertionCount(1); }
        }
        self::assertSame('нет контейнера',DishStopService::validate('courier',15,' нет контейнера '));
    }
    public function testCourierFilterLeavesPickupAndGeneralMenuUnchanged(): void
    {
        $db=$this->createMock(Database::class);
        $db->method('t')->willReturn('delivery_courier_holds_test');
        $q=$this->createMock(\PDOStatement::class);
        $q->method('fetchAll')->willReturn([['dish_id'=>'301']]);
        $db->method('query')->willReturn($q);
        $menu=new GuestMenuService(new FakeMenu(Fakes::menu()),new FakeStats(),15,null,null,new DishStopService($db));
        self::assertArrayHasKey(301,$menu->liveCatalog());
        self::assertArrayNotHasKey(301,$menu->liveCatalog(true));
        self::assertSame([301],$menu->view()['delivery_stop_ids']);
    }
}
