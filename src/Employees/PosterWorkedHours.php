<?php

declare(strict_types=1);

namespace App\Employees;

use App\Payday3\Contracts\PosterApiProviderInterface;
use App\Payday3\Domain\DateRange;

final class PosterWorkedHours
{
    public function __construct(private readonly PosterApiProviderInterface $poster) {}

    /** @return list<array{user_id: int, worked_hours: float}> */
    public function report(DateRange $range): array
    {
        $api = $this->poster->client();
        $employees = $api->request('access.getEmployees');
        $sales = $api->request('dash.getWaitersSales', [
            'dateFrom' => str_replace('-', '', $range->from),
            'dateTo' => str_replace('-', '', $range->to),
        ]);
        if (!is_array($employees) || !array_is_list($employees) || !is_array($sales) || !array_is_list($sales)) {
            throw new \UnexpectedValueException('Invalid Poster worked-hours response');
        }

        $hoursByEmployee = [];
        foreach ($employees as $employee) {
            $id = self::employeeId($employee);
            if ($id !== null) {
                $hoursByEmployee[$id] = ['user_id' => $id, 'worked_hours' => 0.0];
            }
        }
        foreach ($sales as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = self::employeeId($row);
            if ($id !== null && isset($hoursByEmployee[$id])) {
                $hoursByEmployee[$id]['worked_hours'] = WorkedTime::hoursFromRow($row);
            }
        }
        return array_values($hoursByEmployee);
    }

    private static function employeeId(mixed $row): ?int
    {
        $value = is_array($row) ? ($row['user_id'] ?? null) : null;
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }
}
