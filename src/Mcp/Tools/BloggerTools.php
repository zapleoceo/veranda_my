<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Bloggers\Services\BloggerService;
use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;

/** Блогеры: промокоды и кешбэк. */
final class BloggerTools extends AbstractToolset
{
    /** Поля отчёта в сотых долях донга. */
    private const MINOR = ['revenue', 'cashback', 'paid', 'topay', 'total_payed'];

    public function tools(): array
    {
        return [
            new Tool('bloggers_report', 'Блогеры: отчёт за период',
                'Блогеры, их промокоды и условия; за период — чеки, выручка, кешбэк, сколько выплачено (paid) и сколько к выплате (topay).',
                ['bloggers'], Args::RANGE,
                function (Args $a): array {
                    $range  = $a->range();
                    $report = $this->get(BloggerService::class)->report($range->from, $range->to);
                    return [
                        'range'  => $range->asArray(),
                        'rows'   => array_map([self::class, 'inVnd'], $report['rows']),
                        'totals' => self::inVnd($report['totals']),
                    ];
                }),
        ];
    }

    /** @param array<string,mixed> $row */
    private static function inVnd(array $row): array
    {
        unset($row['email']);
        foreach (self::MINOR as $key) {
            if (isset($row[$key])) $row[$key] = intdiv((int) $row[$key], 100);
        }
        return $row;
    }
}
