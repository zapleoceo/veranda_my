<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Cashflow\Domain\FinanceMap;
use App\Cashflow\Services\DrilldownService;
use App\Cashflow\Services\ReportService;
use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;

/** Финотчёт (P&L). */
final class CashflowTools extends AbstractToolset
{
    public function tools(): array
    {
        $p    = ['cashflow'];
        $date = ['date' => ['type' => 'string', 'description' => 'День, ГГГГ-ММ-ДД.']];
        $keys = FinanceMap::financeColumnKeys();
        return [
            new Tool('cashflow_month', 'Финотчёт за месяц',
                'Выручка, расходы и прибыль по дням месяца и итоги. columns объясняет ключи колонок. Считается прямо из Poster, ответ может занять до минуты.',
                $p, ['month' => ['type' => 'string', 'description' => 'Месяц, ГГГГ-ММ. По умолчанию текущий.']],
                fn (Args $a) => $this->get(ReportService::class)->month(...$a->month('month'))),

            new Tool('cashflow_day_revenue', 'Финотчёт: выручка дня',
                'Из чего сложилась выручка дня: категории меню, кальяны, Grab.',
                $p, $date, fn (Args $a) => $this->get(DrilldownService::class)->dayRevenue($a->date('date')), ['date']),

            new Tool('cashflow_day_checks', 'Финотчёт: чеки дня',
                'Все чеки дня с позициями, официантом, столом и способом оплаты.',
                $p, $date, fn (Args $a) => ['checks' => $this->get(DrilldownService::class)->dayChecks($a->date('date'))], ['date']),

            new Tool('cashflow_day_column', 'Финотчёт: операции колонки',
                'Финансовые операции Poster, из которых сложилась одна колонка отчёта за день.',
                $p, $date + ['column' => ['type' => 'string', 'enum' => $keys, 'description' => 'Ключ колонки из cashflow_month.']],
                fn (Args $a) => $this->get(DrilldownService::class)->dayExpenses($a->date('date'), $a->oneOf('column', $keys, '')),
                ['date', 'column']),
        ];
    }
}
