<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Mcp\Domain\ToolError;
use App\Payday3\Domain\FinanceTransaction;
use App\Payday3\Services\FinancePosterService;

/**
 * @phpstan-type FinanceRow array{transaction_id:int,category_id:int,type:int,amount_vnd:int,date:string,is_vietnam:bool}
 */
final class PaydayFinanceTools extends AbstractToolset
{
    private const MAX_PAGE_SIZE = 200;

    /** @return list<Tool> */
    public function tools(): array
    {
        return [
            new Tool('payday_finance_transactions', 'Payday: финансовые транзакции Poster',
                'Транзакции тех же счетов и типов, что в Payday. До 31 дня, по возрастанию ID. '
                . 'Для следующей страницы передайте next_after_id как after_id, с теми же датами.',
                ['payday'], Args::RANGE + [
                    'after_id' => ['type' => 'integer', 'minimum' => 1],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PAGE_SIZE, 'default' => 50],
                ], $this->page(...)),
            new Tool('payday_finance_transaction', 'Payday: одна финансовая транзакция Poster',
                'Точный ID в указанном периоде на тех же счетах Payday. Если в периоде такой транзакции нет, возвращает null.',
                ['payday'], Args::RANGE + [
                    'transaction_id' => ['type' => 'integer', 'minimum' => 1],
                ], $this->detail(...), ['transaction_id']),
        ];
    }

    /** @return array{range:array<string,string>,transactions:list<FinanceRow>,next_after_id:?int} */
    private function page(Args $args): array
    {
        $range = $args->range();
        $after = $args->int('after_id', 0);
        $limit = $args->int('limit', 50);
        if ($limit > self::MAX_PAGE_SIZE) {
            throw new ToolError('limit: максимум ' . self::MAX_PAGE_SIZE . '.');
        }
        $rows = $this->get(FinancePosterService::class)->fetchScoped($range);
        $rows = array_filter($rows, static fn (FinanceTransaction $row): bool => $row->transactionId > $after);
        usort($rows, static fn (FinanceTransaction $a, FinanceTransaction $b): int => $a->transactionId <=> $b->transactionId);
        $page = array_slice($rows, 0, $limit);
        return [
            'range' => $range->asArray(),
            'transactions' => array_map(self::shape(...), $page),
            'next_after_id' => count($rows) > $limit ? $page[$limit - 1]->transactionId : null,
        ];
    }

    /** @return array{transaction:?FinanceRow} */
    private function detail(Args $args): array
    {
        $id = $args->int('transaction_id');
        $range = $args->range();
        $rows = $this->get(FinancePosterService::class)->fetchScoped($range);
        foreach ($rows as $row) {
            if ($row->transactionId === $id) return ['transaction' => self::shape($row)];
        }
        return ['transaction' => null];
    }

    /** @return FinanceRow */
    private static function shape(FinanceTransaction $row): array
    {
        return [
            'transaction_id' => $row->transactionId,
            'category_id' => $row->categoryId,
            'type' => $row->type,
            'amount_vnd' => $row->amount->amount,
            'date' => $row->date,
            'is_vietnam' => $row->isVietnam,
        ];
    }
}
