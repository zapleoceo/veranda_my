<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Banya\MonthlyPayout;
use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Mcp\Domain\ToolError;
use Banya\Model;

final class BanyaTools extends AbstractToolset
{
    /** @return list<Tool> */
    public function tools(): array
    {
        return [
            new Tool('banya_month_report', 'Баня: итоги месяца',
                'Закрытые оплаченные чеки, общая сумма, кальяны и сумма без кальянов за календарный месяц. Суммы в сотых долях донга.',
                ['banya'], ['month' => ['type' => 'string', 'description' => 'Месяц, ГГГГ-ММ.']],
                function (Args $args): array {
                    $month = $args->string('month');
                    $period = MonthlyPayout::monthOf($month);
                    if ($period === null || str_starts_with($month, '0000-')) {
                        throw new ToolError('month: нужен месяц в виде ГГГГ-ММ.');
                    }
                    return ['date_from' => $period['from'], 'date_to' => $period['to'],
                        'totals' => $this->totals($period['from'], $period['to'])];
                }, ['month']),
            new Tool('banya_day_report', 'Баня: итоги дня',
                'Закрытые оплаченные чеки, общая сумма, кальяны и сумма без кальянов за один день. Суммы в сотых долях донга.',
                ['banya'], ['date' => ['type' => 'string', 'description' => 'День, ГГГГ-ММ-ДД.']],
                function (Args $args): array {
                    $date = $args->date('date', '');
                    if ($date === '') {
                        throw new ToolError('date: нужна дата в виде ГГГГ-ММ-ДД.');
                    }
                    return ['date' => $date, 'totals' => $this->totals($date, $date)];
                }, ['date']),
        ];
    }

    /** @return array{checks:int, sum_minor:int, hookah_sum_minor:int, without_hookah_sum_minor:int} */
    private function totals(string $from, string $to): array
    {
        $totals = $this->get(Model::class)->periodTotals($from, $to, paginate: true);
        return [
            'checks' => $totals['checks'],
            'sum_minor' => $totals['sum_minor'],
            'hookah_sum_minor' => $totals['hookah_minor'],
            'without_hookah_sum_minor' => $totals['without_minor'],
        ];
    }
}
