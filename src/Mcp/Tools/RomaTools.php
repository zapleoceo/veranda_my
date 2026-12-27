<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Roma\Model;

final class RomaTools extends AbstractToolset
{
    /** @return list<Tool> */
    public function tools(): array
    {
        return [
            new Tool('roma_product_sales', 'Рома: продажи кальянов',
                'Продажи кальянов категории 47 за период до 31 дня. Отчёт содержит позиции, итоги и долю Ромы как на странице /roma. Денежные поля без _minor отформатированы в донгах.',
                ['roma'], Args::RANGE,
                function (Args $args): array {
                    $range = $args->range();
                    return $this->get(Model::class)->getSales($range->from, $range->to);
                }),
        ];
    }
}
