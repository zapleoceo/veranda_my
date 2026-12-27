<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Caller;
use App\Mcp\Services\ToolRegistry;
use App\Mcp\Tools\PaydayFinanceTools;
use App\Payday3\Contracts\LocalSettingsRepositoryInterface;
use App\Payday3\Domain\LocalSettings;
use App\Payday3\Services\FinancePosterService;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Payday3\Fakes\ScriptedPoster;

final class PaydayFinanceToolsTest extends TestCase
{
    public function testSameDayPagesAndExactDetailUseOnlyTheScopedRead(): void
    {
        $row = [
            'date' => '2026-07-10 12:00:00', 'category_id' => '2', 'type' => '1',
            'amount' => '-125000', 'balance' => '595100', 'user_id' => '20', 'comment' => 'Synthetic private text',
        ];
        $poster = new ScriptedPoster(['finance.getTransactions' => static fn (array $args): array => match ($args['account_id']) {
            11 => [$row + ['account_id' => '11', 'transaction_id' => '150'], $row + ['account_id' => '11', 'transaction_id' => '100']],
            12 => [$row + ['account_id' => '12', 'transaction_id' => '120'],
                $row + ['account_id' => '12', 'transaction_id' => '121', 'delete' => '1']],
            default => [],
        }]);
        $registry = $this->registry($poster);
        $payday = new Caller('staff@example.com', 1, ['payday' => true]);
        $this->assertNull($registry->find('payday_finance_transactions', new Caller('staff@example.com', 1, ['schedule' => true])));
        $list = $registry->find('payday_finance_transactions', $payday);
        $detail = $registry->find('payday_finance_transaction', $payday);
        $this->assertNotNull($list);
        $this->assertNotNull($detail);
        $day = ['date_from' => '2026-07-10'];
        $first = ($list->handler)(new Args($day + ['limit' => 2]), $payday);
        $this->assertSame([100, 120], array_column($first['transactions'], 'transaction_id'));
        $this->assertSame(120, $first['next_after_id']);
        $next = ($list->handler)(new Args($day + ['after_id' => 120]), $payday);
        $this->assertSame([150], array_column($next['transactions'], 'transaction_id'));
        $this->assertNull($next['next_after_id']);
        $this->assertSame(['transaction' => [
            'transaction_id' => 120, 'category_id' => 2, 'type' => 1, 'amount_vnd' => -1250,
            'date' => '2026-07-10 12:00:00', 'is_vietnam' => false,
        ]], ($detail->handler)(new Args($day + ['transaction_id' => 120]), $payday));
        $this->assertSame(['transaction' => null], ($detail->handler)(new Args($day + ['transaction_id' => 121]), $payday));
        $this->assertSame([
            ['method' => 'finance.getTransactions', 'params' => ['dateFrom' => '20260710', 'dateTo' => '20260710', 'account_id' => 11, 'timezone' => 'client'], 'http' => 'GET'],
            ['method' => 'finance.getTransactions', 'params' => ['dateFrom' => '20260710', 'dateTo' => '20260710', 'account_id' => 12, 'timezone' => 'client'], 'http' => 'GET'],
        ], $poster->calls);
    }

    public function testWrongAccountCannotProduceAnApparentlyValidDetail(): void
    {
        $poster = new ScriptedPoster(['finance.getTransactions' => [[
            'account_id' => '99', 'transaction_id' => '120', 'date' => '2026-07-10 12:00:00', 'amount' => '100',
        ]]]);
        $caller = new Caller('staff@example.com', 1, ['payday' => true]);
        $detail = $this->registry($poster)->find('payday_finance_transaction', $caller);
        $this->assertNotNull($detail);
        $this->expectException(\UnexpectedValueException::class);
        ($detail->handler)(new Args(['date_from' => '2026-07-10', 'transaction_id' => 120]), $caller);
    }

    private function registry(ScriptedPoster $poster): ToolRegistry
    {
        $settings = $this->createStub(LocalSettingsRepositoryInterface::class);
        $settings->method('load')->willReturn(new LocalSettings(
            telegramChatId: '', telegramThreadId: '', serviceUserId: 1,
            accountAndreyId: 11, accountTipsId: 12, accountVietnamId: 0,
            balanceSyncAccountId: 11, allowedCategories: [], customCategoryNames: [],
        ));
        $service = new FinancePosterService($poster, $settings);
        return new ToolRegistry([new PaydayFinanceTools(static fn () => $service)]);
    }
}
