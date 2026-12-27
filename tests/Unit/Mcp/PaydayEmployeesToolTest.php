<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Caller;
use App\Mcp\Services\ToolRegistry;
use App\Mcp\Tools\PaydayTools;
use App\Payday3\Services\PosterLookupService;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Payday3\Fakes\ScriptedPoster;

final class PaydayEmployeesToolTest extends TestCase
{
    public function testPaydayReadsOnlyIdsAndNames(): void
    {
        $poster = new ScriptedPoster(['access.getEmployees' => [
            ['user_id' => '3', 'name' => ' Анна ', 'login' => 'anna@example.com', 'phone' => '+84', 'role_name' => 'Официант'],
            ['user_id' => 0, 'name' => 'Без ID'],
            ['user_id' => 4, 'name' => ''],
            'мусор',
        ]]);
        $registry = new ToolRegistry([new PaydayTools(static fn () => new PosterLookupService($poster))]);
        $payday = new Caller('payday@example.com', 1, ['payday' => true]);
        $other = new Caller('other@example.com', 2, ['employees' => true, 'admin' => true]);

        self::assertNull($registry->find('payday_employees', $other));
        $tool = $registry->find('payday_employees', $payday);
        self::assertNotNull($tool);
        self::assertTrue($tool->readOnly);
        self::assertSame(['employees' => [['user_id' => 3, 'name' => 'Анна']]], ($tool->handler)(new Args([]), $payday));
        self::assertSame([['method' => 'access.getEmployees', 'params' => [], 'http' => 'GET']], $poster->calls);
    }
}
