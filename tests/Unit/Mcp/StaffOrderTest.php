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
use App\Order\Contracts\OrdersServiceInterface;
use App\Order\Contracts\PosterLocationProviderInterface;
use App\Order\Contracts\PosterMenuProviderInterface;
use App\Order\Domain\Hall;
use App\Order\Domain\MenuItem;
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
            public function userId(Caller $caller, bool $write): int {
                if (!$caller->canAny('neworder') || ($write && !$caller->writeEnabled)) throw new ToolError('denied');
                return $caller->tokenId;
            }
            public function linkedGuestId(Caller $caller): int { $this->userId($caller, false); return 9; }
            public function reserveGuestLookup(int $userId): void {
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
        $this->service = new StaffOrderService($context,$this->orders,$locations,$menu,$this->guests,$this->feed,$provider,$lock);
    }

    private function callOrder(string $name, array $arguments, ?object $service = null): array
    {
        $tools = (new \App\Mcp\Tools\OrderTools(fn () => $service ?? $this->service))->tools();
        $tool = array_column($tools, null, 'name')[$name];
        self::assertTrue($tool->allowedFor($this->caller));
        return ($tool->handler)(new \App\Mcp\Domain\Args($arguments), $this->caller);
    }

    private function appendOrder(string $requestId, int $guest, string $comment, int $limit): array
    {
        return $this->callOrder('order_staff_append', [
            'request_id' => $requestId, 'spot_id' => 1, 'table_id' => 17, 'transaction_id' => 40,
            'client_id' => $guest, 'items' => self::ITEMS, 'comment' => $comment, 'max_total_vnd' => $limit,
        ]);
    }

    public function test_personal_order_tool_uses_pickup_then_status_for_same_caller_and_key(): void
    {
        $service = new class {
            public array $calls = [];
            public function place(Caller $caller, string $key, \App\Delivery\Domain\PlaceOrderRequest $order, int $limit): array
            {
                $this->calls[] = [$caller, $key, $order->mode, $order->comment, $limit];
                return ['state' => 'check_required'];
            }
            public function status(Caller $caller, string $key): array
            {
                $this->calls[] = [$caller, $key];
                return ['state' => 'placed'];
            }
        };
        $key = 'personal-test';
        $result = $this->callOrder('order_pickup_create', [
            'request_id' => $key, 'items' => self::ITEMS, 'comment' => 'Стол 17', 'pay' => 'cash', 'max_total_vnd' => 30000,
        ], $service);
        self::assertSame('check_required', $result['state']);
        self::assertSame('placed', $this->callOrder('order_pickup_status', ['request_id' => $key], $service)['state']);
        self::assertSame([[$this->caller, $key, 'pickup', 'Стол 17', 30000], [$this->caller, $key]], $service->calls);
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
            if ($method==='dash.getTransactions') return [self::TX];
            if ($method==='dash.getTransaction') return self::TX;
            if ($method==='dash.getTransactionProducts') return [['product_id'=>10,'num'=>++$reads===1 ? 1 : 3]];
            throw new \LogicException($method);
        });
        $this->orders->expects(self::never())->method('createOrder');
        $this->orders->expects(self::once())->method('appendToTransaction')->with(1,3,40,"old note\nnew note",self::callback(static fn($l)=>$l[0]->productId===10))->willReturn(['added'=>1]);
        $result=$this->appendOrder('request-0002',9,'new note',30000);
        self::assertSame('verified',$result['state']);
        self::assertSame('verified',$this->appendOrder('request-0002',9,'new note',30000)['state']);
    }

    public function test_wrong_guest_or_closed_check_is_rejected_without_write(): void
    {
        $this->orders->expects(self::never())->method('appendToTransaction');
        $this->api->method('request')->willReturnOnConsecutiveCalls([self::TX], [self::TX], array_replace(self::TX,['status'=>2]));
        self::assertSame('rejected',$this->appendOrder('request-0003',8,'',30000)['state']);
        self::assertSame('rejected',$this->appendOrder('request-0007',9,'',30000)['state']);
    }

    public function test_uncertain_external_append_is_never_retried(): void
    {
        $this->api->method('request')->willReturnCallback(static fn($m)=>match ($m) { 'dash.getTransactions' => [self::TX], 'dash.getTransaction' => self::TX, default => [['product_id'=>10,'num'=>1]] });
        $this->orders->expects(self::once())->method('appendToTransaction')->willThrowException(new \RuntimeException('timeout'));
        self::assertSame('check_required',$this->appendOrder('request-0004',9,'',30000)['state']);
        self::assertSame('check_required',$this->appendOrder('request-0004',9,'',30000)['state']);
    }

    public function test_append_rejects_missing_menu_item_and_excess_cost(): void
    {
        $this->api->method('request')->willReturn([self::TX]);
        $this->orders->expects(self::never())->method('appendToTransaction');
        $this->orders->expects(self::never())->method('createOrder');
        foreach ([[10, 29999], [999, 30000]] as [$product, $limit]) {
            $result = $this->callOrder('order_staff_append', [
                'request_id' => 'menu-limit-' . $product, 'spot_id' => 1, 'table_id' => 17,
                'transaction_id' => 40, 'client_id' => 9, 'max_total_vnd' => $limit,
                'items' => [['product_id' => $product, 'count' => 2]],
            ]);
            self::assertSame('rejected', $result['state']);
        }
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

    public function test_scoped_check_tool_returns_only_proven_ids(): void
    {
        $this->api->expects(self::exactly(5))->method('request')
            ->with('dash.getTransactions', self::callback(static fn ($params) =>
                $params['type'] === 'clients' && $params['id'] === 9 && $params['status'] === 1), 'GET')
            ->willReturnOnConsecutiveCalls([self::TX], [], [self::TX, self::TX],
                [array_replace(self::TX, ['client_id' => 8])], [array_replace(self::TX, ['client_id' => 0])]);
        $call = fn () => $this->callOrder('order_open_checks', []);
        self::assertSame([['spot_id'=>1,'table_id'=>17,'transaction_id'=>40,'client_id'=>9]], $call()['checks']);
        for ($i = 0; $i < 4; ++$i) {
            $result = $call();
            self::assertSame([], $result['checks']);
            self::assertArrayHasKey('question', $result);
        }
    }

    public function test_append_with_unconfirmed_quantity_is_not_reported_verified(): void
    {
        $this->api->method('request')->willReturnCallback(static fn($m)=>match ($m) { 'dash.getTransactions' => [self::TX], 'dash.getTransaction' => self::TX, default => [['product_id'=>10,'num'=>1]] });
        $this->orders->expects(self::once())->method('appendToTransaction')->willReturn(['added'=>1]);
        $receipt=$this->appendOrder('request-0008',9,'',30000);
        self::assertSame('check_required',$receipt['state']);
        self::assertTrue($receipt['poster_accepted']);
        self::assertFalse($receipt['quantities_verified']);
        self::assertSame('check_required',$this->service->status($this->caller,'request-0008')['state']);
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
        $this->api->method('request')->willReturnCallback(static fn($m)=>match ($m) { 'dash.getTransactions' => [self::TX], 'dash.getTransaction' => self::TX, default => [['product_id'=>10,'num'=>1]] });
        $this->orders->expects(self::once())->method('appendToTransaction')->willReturn(['added'=>1]);
        self::assertSame('not_sent',$this->appendOrder('request-0009',9,'',30000)['state']);
        $this->lockBusy = false;
        self::assertSame('check_required',$this->appendOrder('request-0009',9,'',30000)['state']);
        self::assertSame('check_required',$this->appendOrder('request-0009',9,'',30000)['state']);
    }

    public function test_finish_failure_requires_same_key_status_not_another_write(): void
    {
        $this->context->finishFails = true;
        $this->api->method('request')->willReturnCallback(static fn($m)=>match ($m) { 'dash.getTransactions' => [self::TX], 'dash.getTransaction' => self::TX, default => [['product_id'=>10,'num'=>1]] });
        $this->orders->expects(self::once())->method('appendToTransaction')->willReturn(['added'=>1]);
        $result = $this->appendOrder('request-0010',9,'',30000);
        self::assertSame('check_required',$result['state']);
        self::assertStringContainsString('same request_id',$result['message']);
        self::assertSame('check_required',$this->appendOrder('request-0010',9,'',30000)['state']);
    }

    public function test_check_moved_between_read_and_write_is_rejected(): void
    {
        $seen = 0;
        $this->api->method('request')->willReturnCallback(static function($m) use (&$seen) {
            if ($m === 'dash.getTransactions') return [self::TX];
            if ($m === 'dash.getTransaction') return ++$seen===1?self::TX:array_replace(self::TX,['table_id'=>18]);
            return [['product_id'=>10,'num'=>1]];
        });
        $this->orders->expects(self::never())->method('appendToTransaction');
        self::assertSame('rejected',$this->appendOrder('request-0011',9,'note',30000)['state']);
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
}
