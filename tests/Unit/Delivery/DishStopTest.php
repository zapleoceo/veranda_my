<?php
declare(strict_types=1);
namespace Tests\Unit\Delivery;
use App\Delivery\Services\DishStopService;
use App\Delivery\Services\GuestMenuService;
use App\Infrastructure\Database;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Delivery\Support\{FakeHoldsDb,FakeMenu,FakeRegister,FakeStats,Fakes};
require_once __DIR__.'/Support/Fakes.php';
require_once __DIR__.'/Support/FakeHoldsDb.php';

final class DishStopTest extends TestCase
{
    private const KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private static function key(int $n): string { return str_pad(dechex($n), 32, '0', STR_PAD_LEFT); }

    public function testNoDefaultManagerPermissionAndSameExplicitBitsAsPause(): void
    {
        self::assertFalse(DishStopService::allowed([]));
        self::assertFalse(DishStopService::allowed(['telegram_username'=>'','permissions_json'=>'{"admin":true}']));
        self::assertFalse(DishStopService::allowed(['telegram_username'=>'ab','permissions_json'=>'{"vposter_button":true}']));
        foreach (['telegram_ack','exclude_toggle','admin'] as $grant) {
            self::assertTrue(DishStopService::allowed(['telegram_username'=>'ab','permissions_json'=>json_encode([$grant=>true])]));
        }
    }

    public function testPeriodReasonAndModeAreValidated(): void
    {
        foreach ([['everywhere',15,'test'], ['courier',0,'test'], ['courier',15," \t "],['courier',15,str_repeat('я',501)]] as $v) {
            try { DishStopService::validate(...$v); self::fail('Invalid stop'); }
            catch (\InvalidArgumentException) { $this->addToAssertionCount(1); }
        }
        self::assertSame('нет контейнера',DishStopService::validate('courier',15,' нет контейнера '));
        self::assertSame('нет лосося',DishStopService::validate('not_cooking',60,'нет лосося'));
    }

    public function testCalendarDateUsesVietnamMidnightAndRejectsInvalidDates(): void
    {
        $now = strtotime('2027-01-01T23:59:59+07:00');
        self::assertSame($now + 1, DishStopService::dateDeadline('2027-01-02', $now));
        self::assertSame(strtotime('2027-01-08T17:00:00Z'), DishStopService::dateDeadline('2027-01-09', $now));
        foreach (['2027-01-02', '2027-01-01', '2027-02-30', '2027-1-9', '2027-1-09'] as $date) {
            try { DishStopService::dateDeadline($date, $now + 1); self::fail('Accepted ' . $date); }
            catch (\InvalidArgumentException) { $this->addToAssertionCount(1); }
        }
    }

    public function testBothModesCanStartTogetherAndExpireIndependentlyAfterAnEdit(): void
    {
        $db = new FakeHoldsDb();
        $pos = new FakeRegister();
        $now = strtotime('2027-01-01T23:59:59+07:00');
        $clock = static function () use (&$now): int { return $now; };
        $stops = new DishStopService($db, $pos, clock: $clock);
        $stops->add(301, 'Борщ', '@a', 'not_cooking', 0, 'нет продукта', self::KEY, '2027-01-02', true);
        $stops->add(301, 'Борщ', '@a', 'not_cooking', 0, 'нет продукта', self::KEY, '2027-01-02', true);
        self::assertCount(2, $db->rows);
        self::assertSame(1, $pos->writes);
        self::assertSame([$now + 1, $now + 1], array_column($db->rows, 'until_ts'));

        $stops->changeDate(2, '2027-01-09', 0);
        $stops->changeDate(2, '2027-01-09', 0);
        self::assertSame(1, $db->rows[2]['revision']);
        try { $stops->changeDate(2, '2027-01-08', 0); self::fail('Stale form overwrote a newer date'); }
        catch (\InvalidArgumentException) { $this->addToAssertionCount(1); }
        self::assertSame(1, $pos->writes);

        $now++;
        self::assertSame(['delivery' => [301], 'all' => []], $stops->active());
        self::assertSame(['restored' => 1, 'failed' => 0], $stops->restoreDue());
        self::assertTrue($pos->visible[301]);
        self::assertSame([2], array_column($stops->activeRows(), 'id'));
        $now = strtotime('2027-01-09T00:00:00+07:00');
        self::assertSame(['delivery' => [], 'all' => []], $stops->active());
    }

    public function testDeliveryDeadlineLeavesTheExtendedKitchenStopInForce(): void
    {
        $db = new FakeHoldsDb();
        $pos = new FakeRegister();
        $now = strtotime('2027-01-01T23:59:59+07:00');
        $clock = static function () use (&$now): int { return $now; };
        $stops = new DishStopService($db, $pos, clock: $clock);
        $stops->add(301, 'Борщ', '@a', 'not_cooking', 0, 'нет продукта', self::KEY, '2027-01-02', true);
        $stops->changeDate(1, '2027-01-09', 0);
        $now++;
        self::assertSame([1], array_column($stops->activeRows(), 'id'));
        self::assertSame(['restored' => 0, 'failed' => 0], $stops->restoreDue());
        self::assertFalse($pos->visible[301]);

        // Simulate a fresh server process after days of downtime.
        $now = strtotime('2027-01-14T00:00:00+07:00');
        $restarted = new DishStopService($db, $pos, clock: $clock);
        self::assertSame(['restored' => 1, 'failed' => 0], $restarted->restoreDue());
        self::assertTrue($pos->visible[301]);
        self::assertSame(['restored' => 0, 'failed' => 0], $restarted->restoreDue());
    }

    public function testRecoveryResumesInterruptedHideAndLeavesAnIndependentPosterHideInForce(): void
    {
        $db = new FakeHoldsDb();
        $pos = new FakeRegister();
        $stops = new DishStopService($db, $pos);
        $stops->add(301, 'Борщ', '@a', 'not_cooking', 30, 'нет продукта', self::KEY);
        // Simulate a server interruption after saving the stop and before the POS write.
        $db->rows[1]['pos_state'] = 1;
        $pos->visible[301] = true;
        $stops->restoreDue();
        self::assertFalse($pos->visible[301]);
        self::assertSame(0, $db->rows[1]['pos_state']);
        $pos->globallyHidden = [301];
        $db->rows[1]['until_ts'] = time() - 1;
        self::assertSame(['restored' => 1, 'failed' => 0], $stops->restoreDue());
        self::assertFalse($pos->state(301)['visible']);
        self::assertSame(2, $pos->writes, 'no show command with a global Poster hide');
    }

    public function testLostReplyDoesNotProveAnIndependentPosterHideBelongsToTheStop(): void
    {
        $db = new FakeHoldsDb();
        $pos = new FakeRegister();
        $stops = new DishStopService($db, $pos);
        $stops->add(301, 'Борщ', '@a', 'not_cooking', 30, 'нет продукта', self::KEY, alsoCourier: true);
        // Both rows survived, but the process did not record proof of its POS write.
        $db->rows[1]['pos_state'] = 1;
        $stops->add(301, 'Борщ', '@a', 'not_cooking', 30, 'нет продукта', self::KEY, alsoCourier: true);
        self::assertCount(2, $db->rows);
        self::assertSame(1, $pos->writes);
        $db->rows[1]['until_ts'] = $db->rows[2]['until_ts'] = time() - 1;
        self::assertSame(['restored' => 1, 'failed' => 0], $stops->restoreDue());
        self::assertSame(['delivery' => [], 'all' => []], $stops->active());
        self::assertStringContainsString('Источник скрытия', $db->rows[1]['restore_error']);
        self::assertFalse($pos->visible[301]);
        self::assertSame(1, $pos->writes);
    }

    public function testFailureOfThePosterWriteCompensatesOnlyTheTwoRowsFromThatRequest(): void
    {
        $db = new FakeHoldsDb();
        $pos = new class extends FakeRegister {
            public function setVisible(int $productId, bool $visible): void
            {
                parent::setVisible($productId, $visible);
                if (!$visible) throw new \RuntimeException('lost reply');
            }
        };
        $stops = new DishStopService($db, $pos);
        $stops->add(301, 'Борщ', '@a', 'courier', 480, 'нет упаковки', self::key(1));
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $stops->add(301, 'Борщ', '@a', 'not_cooking', 30, 'нет продукта', self::KEY, alsoCourier: true);
                self::fail('An uncertain POS write must not report success');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('Poster не скрыл блюдо', $e->getMessage());
            }
        }
        self::assertCount(3, $db->rows);
        self::assertSame([1], array_column($stops->activeRows(), 'id'));
        self::assertSame(['restored' => 1, 'failed' => 0], $stops->restoreDue());
        self::assertFalse($pos->visible[301]);
        self::assertSame(1, $pos->writes);
    }

    public function testCourierFilterLeavesPickupAndGeneralMenuUnchanged(): void
    {
        $db=$this->createMock(Database::class);
        $db->method('t')->willReturn('delivery_courier_holds_test');
        $q=$this->createMock(\PDOStatement::class);
        $q->method('fetchAll')->willReturn([['dish_id'=>'301','mode'=>'courier']]);
        $db->method('query')->willReturn($q);
        $menu=new GuestMenuService(new FakeMenu(Fakes::menu()),new FakeStats(),15,null,null,new DishStopService($db));
        self::assertArrayHasKey(301,$menu->liveCatalog());
        self::assertArrayNotHasKey(301,$menu->liveCatalog(true));
        self::assertSame([301],$menu->view()['delivery_stop_ids']);
        self::assertSame([],$menu->view()['stop_ids']);
    }

    public function testCourierStopNeverTouchesPoster(): void
    {
        $db=new FakeHoldsDb(); $pos=new FakeRegister();
        (new DishStopService($db,$pos))->add(301,'Борщ','a@b.c','courier',30,'нет контейнера',self::KEY);
        self::assertSame(0,$pos->writes);
        self::assertSame(['delivery'=>[301],'all'=>[]],(new DishStopService($db,$pos))->active());
    }

    public function testNotCookingHidesOnRegisterAndCronShowsItBack(): void
    {
        $db=new FakeHoldsDb(); $pos=new FakeRegister(); $s=new DishStopService($db,$pos);
        $s->add(301,'Борщ','a@b.c','not_cooking',15,'нет свёклы',self::KEY);
        self::assertFalse($pos->visible[301], 'hidden on the register');
        self::assertSame(['delivery'=>[301],'all'=>[301]],$s->active(), 'off delivery and pickup');

        // A retry of the same form (same key) changes nothing.
        $s->add(301,'Борщ','x@y.z','not_cooking',1440,'другое',self::KEY);
        self::assertCount(1,$db->rows); self::assertSame(1,$pos->writes);

        self::assertSame(['restored'=>0,'failed'=>0],$s->restoreDue(), 'not due yet');
        $db->rows[1]['until_ts']=time()-1;
        self::assertSame(['restored'=>1,'failed'=>0],$s->restoreDue());
        self::assertTrue($pos->visible[301]);
        self::assertNotNull($db->rows[1]['restored_ts']);
        self::assertSame(['restored'=>0,'failed'=>0],$s->restoreDue(), 'once');
    }

    public function testEndingEarlyShowsTheDishAtOnceAndKeepsTheLog(): void
    {
        $db=new FakeHoldsDb(); $pos=new FakeRegister(); $s=new DishStopService($db,$pos);
        $s->add(301,'Борщ','a@b.c','not_cooking',480,'нет свёклы',self::KEY);
        $s->end(1,'boss@b.c');
        self::assertTrue($pos->visible[301]);
        self::assertSame('boss@b.c',$db->rows[1]['ended_by']);
        self::assertSame(['delivery'=>[],'all'=>[]],$s->active());
        $this->expectException(\InvalidArgumentException::class);
        $s->end(1,'boss@b.c');
    }

    public function testRestoreRetriesWhilePosterIsDown(): void
    {
        $db=new FakeHoldsDb(); $pos=new FakeRegister(); $s=new DishStopService($db,$pos);
        $s->add(301,'Борщ','a@b.c','not_cooking',15,'нет свёклы',self::KEY);
        $db->rows[1]['until_ts']=time()-1;
        $pos->down=true;
        self::assertSame(['restored'=>0,'failed'=>1],$s->restoreDue());
        self::assertSame('poster down',$db->rows[1]['restore_error']);
        $pos->down=false;
        self::assertSame(['restored'=>1,'failed'=>0],$s->restoreDue());
        self::assertTrue($pos->visible[301]);
        self::assertNull($db->rows[1]['restore_error']);
    }

    public function testRefusesWhatItCouldNotUndoSafely(): void
    {
        $db=new FakeHoldsDb(); $pos=new FakeRegister(); $s=new DishStopService($db,$pos);
        $pos->products=[413];                       // simple product: updateProduct would rewrite the card
        $pos->visible[302]=false;                   // already hidden by hand: we must not show it later
        foreach ([[413,1],[302,2]] as [$id,$n]) {
            try { $s->add($id,'X','a@b.c','not_cooking',15,'r',self::key($n)); self::fail('must refuse '.$id); }
            catch (\InvalidArgumentException) { $this->addToAssertionCount(1); }
        }
        $s->add(301,'Борщ','a@b.c','not_cooking',15,'r',self::key(3));
        try { $s->add(301,'Борщ','a@b.c','not_cooking',60,'r',self::key(4)); self::fail('second stop'); }
        catch (\InvalidArgumentException) { $this->addToAssertionCount(1); }
        self::assertSame([self::key(3)],array_values(array_column($db->rows,'request_id')), 'only the good stop is logged');
        self::assertFalse((new DishStopService($db,null))->posConnected());
    }

    public function testPosterFailureLeavesNoStopInForce(): void
    {
        $db=new FakeHoldsDb(); $pos=new class extends \Tests\Unit\Delivery\Support\FakeRegister {
            public function setVisible(int $productId, bool $visible): void { if (!$visible) throw new \RuntimeException('refused'); parent::setVisible($productId,$visible); }
        };
        $s=new DishStopService($db,$pos);
        try { $s->add(301,'Борщ','a@b.c','not_cooking',60,'r',self::KEY); self::fail('must report'); }
        catch (\RuntimeException $e) { self::assertStringContainsString('refused',$e->getMessage()); }
        self::assertSame([],$s->active()['all'], 'ended at once');
        self::assertSame(['restored'=>1,'failed'=>0],$s->restoreDue(), 'and shown again in case the hide half-applied');
    }

    public function testKitchenBoardIsRedrawnOnPlaceAndLiftButNotOnARetry(): void
    {
        $db=new FakeHoldsDb(); $pos=new FakeRegister(); $n=0;
        $s=new DishStopService($db,$pos,function () use (&$n): void { $n++; });
        $s->add(301,'Борщ','@a','courier',30,'r',self::KEY);
        $s->add(301,'Борщ','@a','courier',30,'r',self::KEY);            // retry of the same form
        $s->add(302,'Суп','@a','not_cooking',30,'r',self::key(2));
        self::assertSame(2,$n);
        $s->end(1,'@b');
        self::assertSame(3,$n);
        self::assertSame(['Суп'],array_column($s->activeList(),'dish_name'));
        $boom=new DishStopService($db,$pos,static function (): void { throw new \RuntimeException('telegram down'); });
        $boom->add(303,'Чай','@a','courier',30,'r',self::key(3));          // a dead board never fails the stop
        self::assertCount(2,$boom->activeList());
    }

    public function testFinishedStopsComeInPagesNewestFirst(): void
    {
        $db=new FakeHoldsDb(); $s=new DishStopService($db);
        for ($i=1; $i<=25; $i++) $s->add(300+$i,"D$i","@a","courier",15,"r",self::key($i));
        foreach ($db->rows as $id=>$r) $db->rows[$id]["until_ts"] = $id <= 23 ? time()-100*$id : time()+600; // 24, 25 still on
        $first=$s->endedPage(null,20);
        self::assertSame(range(23,4),array_column($first,"id"),"newest finished first, 20 per page");
        self::assertSame([3,2,1],array_column($s->endedPage(4,20),"id"));
        self::assertSame([3,2,1],array_column($s->endedPage(null,20,time()-350),"id"),"since: only those that ended after the moment");
        self::assertSame([25,24],array_column($s->activeRows(),"id"));
    }

    public function testMissingTableMeansNoStops(): void
    {
        $db=new FakeHoldsDb(); $db->missing=true;
        self::assertSame(['delivery'=>[],'all'=>[]],(new DishStopService($db))->active());
    }
}
