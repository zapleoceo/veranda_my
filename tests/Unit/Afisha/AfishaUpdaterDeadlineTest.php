<?php

declare(strict_types=1);

namespace Tests\Unit\Afisha;

use App\Afisha\AfishaUpdater;
use PHPUnit\Framework\TestCase;

final class AfishaUpdaterDeadlineTest extends TestCase
{
    /** 07.12 готовая афиша пришла через 65 с и была выброшена 60-секундным сроком. */
    public function testDeadlineOutlastsBrokerKeyFailover(): void
    {
        self::assertGreaterThanOrEqual(150, AfishaUpdater::AI_DEADLINE_SEC);
    }
}
