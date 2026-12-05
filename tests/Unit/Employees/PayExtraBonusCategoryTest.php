<?php

declare(strict_types=1);

namespace Tests\Unit\Employees;

use App\Models\EmployeesModel;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../employees/Model.php';

final class PayExtraBonusCategoryTest extends TestCase
{
    private const PAYROLL = ['category_id' => '12', 'name' => 'Payroll', 'parent_id' => '0'];
    private const BONUS = ['category_id' => '27', 'name' => 'Bonus', 'parent_id' => '12', 'operations' => '2'];

    public function testItResolvesOnlyThePayrollBonusExpense(): void
    {
        self::assertSame(['id' => 27, 'name' => 'Bonus'], EmployeesModel::findPayExtraBonusCategory([
            self::PAYROLL,
            ['category_id' => 6, 'name' => 'Salary', 'parent_id' => 12, 'operations' => 2],
            ['category_id' => 40, 'name' => 'Bonus', 'parent_id' => 9, 'operations' => 2],
            self::BONUS,
        ]));
    }

    public function testItDoesNotGuessWhenPosterHasNoUnambiguousExpense(): void
    {
        foreach ([
            [self::BONUS],
            [self::PAYROLL, array_replace(self::BONUS, ['operations' => 1])],
            [self::PAYROLL, array_replace(self::BONUS, ['deleted' => 1])],
            [self::PAYROLL, array_replace(self::BONUS, ['category_id' => 6])],
            [self::PAYROLL, self::BONUS, array_replace(self::BONUS, ['category_id' => 28])],
        ] as $categories) {
            self::assertNull(EmployeesModel::findPayExtraBonusCategory($categories));
        }
    }
}
