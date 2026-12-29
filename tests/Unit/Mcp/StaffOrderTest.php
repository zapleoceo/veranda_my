<?php
declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Classes\PosterAPI;
use App\Delivery\Contracts\GuestDirectoryInterface;
use App\Delivery\Contracts\PosterOrderFeedInterface;
use App\Delivery\Domain\GuestProfile;
use App\Mcp\Contracts\StaffOrderContextInterface;
use App\Mcp\Domain\Caller;
use App\Mcp\Domain\ToolError;
use App\Mcp\Services\StaffOrderService;
use App\Order\Contracts\OpenChecksProviderInterface;
use App\Order\Contracts\OrdersServiceInterface;
use App\Order\Contracts\PosterLocationProviderInterface;
use App\Order\Contracts\PosterMenuProviderInterface;
use App\Order\Domain\Hall;
use App\Order\Domain\MenuItem;
use App\Order\Domain\OpenCheck;
use App\Order\Domain\Spot;
use App\Order\Domain\TableDef;
use App\Payday3\Contracts\NamedLockInterface;
use App\Payday3\Contracts\PosterApiProviderInterface;
use PHPUnit\Framework\TestCase;

final class StaffOrderTest extends TestCase
{
    private const ITEMS = [['product_id'=>10,'count'=>2]];
    private const TX = ['transaction_id'=>40,'spot_id'=>1,'table_id'=>17,'client_id'=>9,'status'=>1,'transaction_comment'=>'old note'];
    private Caller $caller;
    private OrdersServiceInterface $orders;
    private PosterAPI $api;
    private PosterOrderFeedInterface $feed;
    private OpenChecksProviderInterface $checks;
    private GuestDirectoryInterface $guests;
    private StaffOrderService $service;
    private StaffOrderContextInterface $context;
    private bool $lockBusy = false;

    protected function setUp(): void
    {
        $this->caller = new Caller('staff@example.test', 3, ['neworder'=>true], true);
        $context = new class implements StaffOrderContextInterface {
            private array $rows = [];
            public bool $finishFails = false;
            public bool $lookupDenied = false;
            public ?int $ownGuest = 9;
            public int $lookups = 0;
            public function ownGuestId(int $userId): ?int { return $this->ownGuest; }
            public function userId(Caller $caller, bool $write): int {
                if (!$caller->canAny('neworder') || ($write && !$caller->writeEnabled)) throw new ToolError('denied');
                return $caller->tokenId;
            }
            public function reserveGuestLookup(int $userId): void {
                $this->lookups++;
                if ($this->lookupDenied) throw new ToolError('limit reached');
            }
            public function claim(int $u, string $key, string $fingerprint): ?array {
                if (isset($this->rows[$u][$key])) {
                    if ($this->rows[$u][$key]['hash'] !== $fingerprint) throw new ToolError('key conflict');
                    if ($this->status($u,$key)['state'] === 'not_sent') {
                        $this->rows[$u][$key]['result'] = ['state'=>'check_required'];
                        return null;
                    }
                    return $this->status($u,$key);
                }
                $this->rows[$u][$key] = ['hash'=>$fingerprint,'result'=>['state'=>'check_required']];
                return null;
            }
            public function finish(int $u, string $key, array $result): void {
                if ($this->finishFails) throw new \RuntimeException('receipt unavailable');
                $this->rows[$u][$key]['result']=$result;
            }
            public function status(int $u, string $key): array { return $this->rows[$u][$key]['result'] ?? ['state'=>'not_found']; }
        };
        $this->context = $context;
        $this->orders = $this->createMock(OrdersServiceInterface::class);
        $this->feed = $this->createMock(PosterOrderFeedInterface::class);
        $this->checks = $this->createMock(OpenChecksProviderInterface::class);
        $this->guests = $this->createMock(GuestDirectoryInterface::class);
        $locations = $this->createStub(PosterLocationProviderInterface::class);
        $locations->method('fetchAll')->willReturn(['spots'=>[new Spot(1,'Main',3)],
            'halls'=>[new Hall(2,1,'Hall',1)],'tables'=>[new TableDef(17,2,'17',1)]]);
        $menu = $this->createStub(PosterMenuProviderInterface::class);
        $menu->method('fetchActiveProducts')->willReturn([new MenuItem(10,1,'Water',15000,false,'',[],[],0)]);
        $this->api = $this->createMock(PosterAPI::class);
        $provider = $this->createStub(PosterApiProviderInterface::class);
        $provider->method('client')->willReturn($this->api);
        $lock = $this->createStub(NamedLockInterface::class);
        $lock->method('synchronized')->willReturnCallback(function (string $name,int $seconds,callable $fn) {
            if ($this->lockBusy) throw new \DomainException('busy');
            return $fn();
        });
        $this->service = new StaffOrderService($context,$this->orders,$this->checks,$locations,$menu,$this->guests,$this->feed,$provider,$lock);
    }

    public function test_create_targets_explicit_guest_and_replay_never_creates_twice(): void
    {
        $this->guests->expects(self::once())->method('get')->with(9)->willReturn(GuestProfile::fromPoster(['client_id'=>9,'lastname'=>'Guest']));
        $this->orders->expects(self::once())->method('createOrder')->with(1,17,self::callback(static fn($s)=>str_starts_with($s,'MCP neworder ') && str_ends_with($s,"\nhello")),self::callback(static fn($l)=>count($l)===1 && $l[0]->count===2.0),9)->willReturn(['order_id'=>80]);
        $this->feed->method('incomingOrder')->with(80)->willReturn(['status'=>1,'transaction_id'=>40,'client_id'=>9]);
        $this->api->method('request')->willReturn(self::TX);
        $a=$this->service->create($this->caller,'request-0001',1,17,9,self::ITEMS,'hello',30000);
        self::assertSame('verified',$a['state']);
        self::assertSame(80,$a['poster_incoming_id']);
        self::assertSame('verified',$this->service->create($this->caller,'request-0001',1,17,9,self::ITEMS,'hello',30000)['state']);
        self::assertSame('not_found',$this->service->status(new Caller('other@example.test',4,['neworder'=>true]),'request-0001')['state']);
        $this->expectException(ToolError::class);
        $this->service->create($this->caller,'request-0001',1,17,9,self::ITEMS,'different',30000);
    }

    public function test_append_checks_guest_table_open_state_and_delta(): void
    {
        $reads=0;
        $this->api->method('request')->willReturnCallback(static function($method) use (&$reads) {
            if ($method==='dash.getTransaction') return self::TX;
            if ($method==='dash.getTransactionProducts') return [['product_id'=>10,'num'=>++$reads===1 ? 1 : 3]];
            throw new \LogicException($method);
        });
        $this->orders->expects(self::never())->method('createOrder');
        $this->orders->expects(self::once())->method('appendToTransaction')->with(1,3,40,"old note\nnew note",self::callback(static fn($l)=>$l[0]->productId===10))->willReturn(['added'=>1]);
        $result=$this->service->append($this->caller,'request-0002',1,17,40,9,self::ITEMS,'new note',30000);
        self::assertSame('verified',$result['state']);
        self::assertSame('verified',$this->service->append($this->caller,'request-0002',1,17,40,9,self::ITEMS,'new note',30000)['state']);
    }

    public function test_wrong_guest_or_closed_check_is_rejected_without_write(): void
    {
        $this->orders->expects(self::never())->method('appendToTransaction');
        $this->api->method('request')->willReturnOnConsecutiveCalls(self::TX,array_replace(self::TX,['status'=>2]));
        self::assertSame('rejected',$this->service->append($this->caller,'request-0003',1,17,40,8,self::ITEMS,'',30000)['state']);
        self::assertSame('rejected',$this->service->append($this->caller,'request-0007',1,17,40,9,self::ITEMS,'',30000)['state']);
    }

    public function test_append_never_targets_a_check_without_a_linked_guest(): void
    {
        $this->api->expects(self::never())->method('request');
        $this->orders->expects(self::never())->method(self::anything());
        $this->expectException(ToolError::class);
        $this->service->append($this->caller, 'guest-zero', 1, 17, 40, 0, self::ITEMS, '', 30000);
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function looseValues(): iterable
    {
        yield 'bool status' => [['status' => true]];
        yield 'suffixed status' => [['status' => '1x']];
        yield 'float table' => [['table_id' => 17.5]];
        yield 'suffixed transaction' => [['transaction_id' => '40x']];
        yield 'bool venue' => [['spot_id' => true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('looseValues')]
    public function test_append_rejects_loosely_typed_check_fields(array $patch): void
    {
        $this->api->method('request')->willReturn(array_replace(self::TX, $patch));
        $this->orders->expects(self::never())->method('appendToTransaction');
        self::assertSame('rejected', $this->service->append($this->caller, 'loose-type', 1, 17, 40, 9, self::ITEMS, '', 30000)['state']);
    }

    public function test_uncertain_external_append_is_never_retried(): void
    {
        $this->api->method('request')->willReturnCallback(static fn($m)=>$m==='dash.getTransaction'?self::TX:[['product_id'=>10,'num'=>1]]);
        $this->orders->expects(self::once())->method('appendToTransaction')->willThrowException(new \RuntimeException('timeout'));
        self::assertSame('check_required',$this->service->append($this->caller,'request-0004',1,17,40,9,self::ITEMS,'',30000)['state']);
        self::assertSame('check_required',$this->service->append($this->caller,'request-0004',1,17,40,9,self::ITEMS,'',30000)['state']);
    }

    public function test_invalid_budget_does_not_write(): void
    {
        $this->guests->method('get')->willReturn(GuestProfile::fromPoster(['client_id'=>9,'lastname'=>'Guest']));
        $this->orders->expects(self::never())->method('createOrder');
        self::assertSame('rejected',$this->service->create($this->caller,'request-0005',1,17,9,self::ITEMS,'',29999)['state']);
    }

    public function test_read_only_or_wrong_role_cannot_mutate(): void
    {
        $this->orders->expects(self::never())->method('createOrder');
        $this->expectException(ToolError::class);
        $this->service->create(new Caller('staff@example.test',3,['neworder'=>true]),'request-0006',1,17,9,self::ITEMS,'',30000);
    }

    public function test_open_check_reports_only_id_and_name_not_contact_fields(): void
    {
        $this->checks->method('fetchForTable')->willReturn([new OpenCheck(40,15000,'today',['Water x 1'],9)]);
        $this->guests->method('get')->willReturn(GuestProfile::fromPoster(['client_id'=>9,'lastname'=>'Guest','email'=>'private@example.test']));
        $row=$this->service->openChecks($this->caller,1,17)['checks'][0];
        self::assertSame(9,$row['client_id']);
        self::assertSame('Guest',$row['guest_name']);
        self::assertArrayNotHasKey('email',$row);
    }

    public function test_append_with_unconfirmed_quantity_is_not_reported_verified(): void
    {
        $this->api->method('request')->willReturnCallback(static fn($m)=>$m==='dash.getTransaction'?self::TX:[['product_id'=>10,'num'=>1]]);
        $this->orders->expects(self::once())->method('appendToTransaction')->willReturn(['added'=>1]);
        $receipt=$this->service->append($this->caller,'request-0008',1,17,40,9,self::ITEMS,'',30000);
        self::assertSame('check_required',$receipt['state']);
        self::assertTrue($receipt['poster_accepted']);
        self::assertFalse($receipt['quantities_verified']);
        self::assertSame('check_required',$this->service->status($this->caller,'request-0008')['state']);
    }

    public function test_missing_guest_in_list_is_resolved_from_exact_open_transaction(): void
    {
        $this->checks->method('fetchForTable')->willReturn([new OpenCheck(40,15000,'today',['Water x 1'])]);
        $this->api->method('request')->willReturn(self::TX);
        $this->guests->method('get')->with(9)->willReturn(GuestProfile::fromPoster(['client_id'=>9,'lastname'=>'Guest']));
        $row=$this->service->openChecks($this->caller,1,17)['checks'][0];
        self::assertSame(9,$row['client_id']);
        self::assertSame('Guest',$row['guest_name']);
    }

    public function test_lookup_returns_ambiguous_guests_not_contacts_or_auto_selection(): void
    {
        $this->api->method('request')->willReturn([['client_id'=>9,'lastname'=>'Guest','email'=>'private@example.test'],
            ['client_id'=>10,'lastname'=>'Guest','phone'=>'123456789'],['client_id'=>11,'lastname'=>'Guest','delete'=>1]]);
        self::assertSame([['client_id'=>9,'name'=>'Guest'],['client_id'=>10,'name'=>'Guest']],
            $this->service->lookup($this->caller,'guest')['guests']);
    }

    public function test_lookup_requires_refinement_when_many_matches(): void
    {
        $this->api->method('request')->willReturn(array_map(static fn(int $i)=>['client_id'=>$i,'lastname'=>'Guest '.$i], range(1,6)));
        $result = $this->service->lookup($this->caller,'guest');
        self::assertSame([], $result['guests']);
        self::assertTrue($result['refine_name']);
    }

    public function test_lookup_matches_word_prefix_not_middle_of_word(): void
    {
        $this->api->method('request')->willReturn([['client_id'=>1,'lastname'=>'NotGuest'],['client_id'=>2,'lastname'=>'Anna Guest']]);
        self::assertSame([['client_id'=>2,'name'=>'Anna Guest']],$this->service->lookup($this->caller,'guest')['guests']);
    }

    public function test_lookup_denied_before_directory_call(): void
    {
        $this->context->lookupDenied = true;
        $this->api->expects(self::never())->method('request');
        $this->expectException(ToolError::class);
        $this->service->lookup($this->caller,'guest');
    }

    public function test_busy_before_write_is_retryable_with_same_key(): void
    {
        $this->lockBusy = true;
        $this->api->method('request')->willReturnCallback(static fn($m)=>$m==='dash.getTransaction'?self::TX:[['product_id'=>10,'num'=>1]]);
        $this->orders->expects(self::once())->method('appendToTransaction')->willReturn(['added'=>1]);
        self::assertSame('not_sent',$this->service->append($this->caller,'request-0009',1,17,40,9,self::ITEMS,'',30000)['state']);
        $this->lockBusy = false;
        self::assertSame('check_required',$this->service->append($this->caller,'request-0009',1,17,40,9,self::ITEMS,'',30000)['state']);
        self::assertSame('check_required',$this->service->append($this->caller,'request-0009',1,17,40,9,self::ITEMS,'',30000)['state']);
    }

    public function test_finish_failure_requires_same_key_status_not_another_write(): void
    {
        $this->context->finishFails = true;
        $this->api->method('request')->willReturnCallback(static fn($m)=>$m==='dash.getTransaction'?self::TX:[['product_id'=>10,'num'=>1]]);
        $this->orders->expects(self::once())->method('appendToTransaction')->willReturn(['added'=>1]);
        $result = $this->service->append($this->caller,'request-0010',1,17,40,9,self::ITEMS,'',30000);
        self::assertSame('check_required',$result['state']);
        self::assertStringContainsString('same request_id',$result['message']);
        self::assertSame('check_required',$this->service->append($this->caller,'request-0010',1,17,40,9,self::ITEMS,'',30000)['state']);
    }

    public function test_check_moved_between_read_and_write_is_rejected(): void
    {
        $seen = 0;
        $this->api->method('request')->willReturnCallback(static function($m) use (&$seen) {
            if ($m === 'dash.getTransaction') return ++$seen===1?self::TX:array_replace(self::TX,['table_id'=>18]);
            return [['product_id'=>10,'num'=>1]];
        });
        $this->orders->expects(self::never())->method('appendToTransaction');
        self::assertSame('rejected',$this->service->append($this->caller,'request-0011',1,17,40,9,self::ITEMS,'note',30000)['state']);
    }

    public function test_invalid_cart_count_is_rejected_before_write(): void
    {
        $this->orders->expects(self::never())->method('createOrder');
        $this->expectException(ToolError::class);
        $this->service->create($this->caller,'request-0012',1,17,9,[['product_id'=>10,'count'=>51]],'',999999);
    }

    public function test_cancelled_incoming_order_is_not_reported_accepted(): void
    {
        $this->guests->method('get')->willReturn(GuestProfile::fromPoster(['client_id'=>9,'lastname'=>'Guest']));
        $this->orders->expects(self::once())->method('createOrder')->willReturn(['order_id'=>80]);
        $this->feed->method('incomingOrder')->willReturn(['status'=>7,'transaction_id'=>null,'client_id'=>9]);
        self::assertSame('check_required',$this->service->create($this->caller,'request-0013',1,17,9,self::ITEMS,'',30000)['state']);
    }

    public function test_unsupported_comment_is_rejected_before_write(): void
    {
        $this->orders->expects(self::never())->method('createOrder');
        $this->expectException(ToolError::class);
        $this->service->create($this->caller,'request-0014',1,17,9,self::ITEMS,'note 🙂',30000);
    }

    private const OPEN = ['transaction_id'=>40,'spot_id'=>1,'table_id'=>17,'client_id'=>9,'status'=>1,'service_mode'=>1,'sum'=>1500000,'date_start'=>'today'];

    public function test_own_guest_selector_asks_poster_for_that_guest_only_and_finds_one_check(): void
    {
        $this->api->expects(self::once())->method('request')->with('dash.getTransactions', self::callback(
            static fn(array $p) => $p['type']==='clients' && $p['id']===9 && $p['status']===1), 'GET')->willReturn([self::OPEN]);
        $this->guests->expects(self::never())->method('get');
        $this->checks->expects(self::never())->method('fetchForTable');
        $this->orders->expects(self::never())->method(self::anything());
        $result = $this->service->guestOpenChecks($this->caller,1,null);
        self::assertSame('one',$result['match']);
        self::assertTrue($result['own_card']);
        self::assertSame([['transaction_id'=>40,'spot_id'=>1,'table_id'=>17,'opened_at'=>'today','sum'=>15000]],$result['checks']);
        self::assertSame(0,$this->context->lookups);
    }

    /** @return iterable<string,array{array<int,array<string,mixed>>,string,int}> */
    public static function guestChecks(): iterable
    {
        yield 'no check' => [[], 'none', 0];
        yield "another guest's check" => [[array_replace(self::OPEN,['client_id'=>8])], 'none', 0];
        yield 'closed' => [[array_replace(self::OPEN,['status'=>2])], 'none', 0];
        yield 'another venue' => [[array_replace(self::OPEN,['spot_id'=>2])], 'none', 0];
        yield 'not dine-in' => [[array_replace(self::OPEN,['service_mode'=>2])], 'none', 0];
        yield 'two checks' => [[self::OPEN, array_replace(self::OPEN,['transaction_id'=>41])], 'several', 2];
        yield 'guest not stated' => [[array_diff_key(self::OPEN,['client_id'=>0])], 'unconfirmed', 0];
        yield 'status not stated' => [[array_diff_key(self::OPEN,['status'=>0])], 'unconfirmed', 0];
        yield 'service mode not stated' => [[array_diff_key(self::OPEN,['service_mode'=>0])], 'unconfirmed', 0];
        yield 'venue not stated' => [[array_diff_key(self::OPEN,['spot_id'=>0])], 'unconfirmed', 0];
        yield 'no table' => [[self::OPEN, array_replace(self::OPEN,['transaction_id'=>41,'table_id'=>0])], 'unconfirmed', 1];
        yield 'numeric strings' => [[array_map('strval', self::OPEN)], 'one', 1];
        foreach ([
            'suffixed service mode' => ['service_mode', '1x'], 'float service mode' => ['service_mode', 1.0],
            'fractional table' => ['table_id', 17.5], 'padded table' => ['table_id', ' 17'],
            'bool status' => ['status', true], 'suffixed status' => ['status', '1x'],
            'suffixed transaction' => ['transaction_id', '40x'], 'bool venue' => ['spot_id', true],
            'fractional venue' => ['spot_id', 1.5], 'suffixed guest' => ['client_id', '9x'],
        ] as $name => [$field, $value]) {
            yield $name => [[array_replace(self::OPEN, [$field => $value])], 'unconfirmed', 0];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('guestChecks')]
    public function test_guest_selector_never_offers_an_unproven_target(array $rows, string $match, int $count): void
    {
        $this->api->method('request')->willReturn($rows);
        $this->orders->expects(self::never())->method(self::anything());
        $result = $this->service->guestOpenChecks($this->caller,1,null);
        self::assertSame($match,$result['match']);
        self::assertCount($count,$result['checks']);
    }

    public function test_selector_for_a_named_guest_is_verified_and_rate_limited(): void
    {
        $this->guests->expects(self::once())->method('get')->with(12)->willReturn(GuestProfile::fromPoster(['client_id'=>12,'lastname'=>'Guest']));
        $this->api->method('request')->willReturn([array_replace(self::OPEN,['client_id'=>12])]);
        $result = $this->service->guestOpenChecks($this->caller,1,12);
        self::assertSame(['one',false,12],[$result['match'],$result['own_card'],$result['client_id']]);
        self::assertSame(1,$this->context->lookups);
    }

    public function test_selector_refuses_without_a_guest_or_over_the_limit_before_reading_checks(): void
    {
        $this->api->expects(self::never())->method('request');
        $this->context->lookupDenied = true;
        foreach ([[1,12],[1,null],[5,9]] as [$spot,$guest]) {
            $this->context->ownGuest = $guest === null ? null : 9;
            try {
                $this->service->guestOpenChecks($this->caller,$spot,$guest);
                self::fail('Expected refusal');
            } catch (ToolError $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }
}
