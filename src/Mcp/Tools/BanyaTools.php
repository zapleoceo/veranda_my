<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Banya\MonthlyPayout;
use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Mcp\Domain\ToolError;
use App\Payday3\Domain\DateRange;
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
            new Tool('banya_checks', 'Баня: чеки за период',
                'Закрытые оплаченные чеки Бани за период до 31 дня: время, номер, стол, официант, сумма и сумма кальянов. Суммы в сотых долях донга. Данных гостей нет.',
                ['banya'], Args::RANGE,
                function (Args $args): array {
                    $period = $args->range();
                    return ['date_from' => $period->from, 'date_to' => $period->to,
                        'checks' => $this->get(Model::class)->periodChecks($period->from, $period->to)];
                }),
            new Tool('banya_tables_list', 'Баня: список столов',
                'ID, номер и название столов из списка раздела Бани, включая столы из истории.',
                ['banya'], [], fn (): array => ['tables' => $this->get(Model::class)->banyaTables()]),
            new Tool('banya_table_report', 'Баня: итоги по столу',
                'Закрытые оплаченные чеки, общая сумма, кальяны и сумма без кальянов по одному столу из списка Бани. Период до 31 дня включительно. Суммы в сотых долях донга.',
                ['banya'], [
                    'table_id' => ['type' => 'integer', 'description' => 'ID из banya_tables_list.'],
                    'date_from' => ['type' => 'string', 'description' => 'Первый день, ГГГГ-ММ-ДД.'],
                    'date_to' => ['type' => 'string', 'description' => 'Последний день включительно, ГГГГ-ММ-ДД.'],
                ],
                function (Args $args): array {
                    $tableId = $args->int('table_id');
                    $from = $args->date('date_from', '');
                    $to = $args->date('date_to', '');
                    if ($from === '' || $to === '' || $from > $to) {
                        throw new ToolError('Укажите date_from и date_to по порядку.');
                    }
                    $period = DateRange::of($from, $to)->limitedTo(DateRange::MAX_READ_DAYS);
                    $totals = $this->get(Model::class)->tablePeriodTotals($period->from, $period->to, $tableId);
                    return [
                        'table_id' => $tableId,
                        'date_from' => $period->from,
                        'date_to' => $period->to,
                        'totals' => self::projectTotals($totals),
                    ];
                }, ['table_id', 'date_from', 'date_to']),
        ];
    }

    /** @return array{checks:int, sum_minor:int, hookah_sum_minor:int, without_hookah_sum_minor:int} */
    private function totals(string $from, string $to): array
    {
        return self::projectTotals($this->get(Model::class)->periodTotals($from, $to, paginate: true));
    }

    /**
     * @param array{checks:int, sum_minor:int, hookah_minor:int, without_minor:int} $totals
     * @return array{checks:int, sum_minor:int, hookah_sum_minor:int, without_hookah_sum_minor:int}
     */
    private static function projectTotals(array $totals): array
    {
        return [
            'checks' => $totals['checks'],
            'sum_minor' => $totals['sum_minor'],
            'hookah_sum_minor' => $totals['hookah_minor'],
            'without_hookah_sum_minor' => $totals['without_minor'],
        ];
    }
}
