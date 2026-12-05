<?php

declare(strict_types=1);

namespace Tests\Unit\Payday3;

use App\Payday3\Contracts\ActualBalanceRepositoryInterface;
use App\Payday3\Contracts\PosterBalanceServiceInterface;
use App\Payday3\Contracts\TelegramNotifierInterface;
use App\Payday3\Domain\ActualBalances;
use App\Payday3\Domain\Money;
use App\Payday3\Http\Actions\BalanceScreenshotAction;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class BalanceShotServerTest extends TestCase
{
    private function request(string $date): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/payday3/api/balances/telegram')
            ->withParsedBody(['target_date' => $date]);
    }

    public function testSendsAnActualPngFromServerData(): void
    {
        if (!function_exists('imagepng')) $this->markTestSkipped('GD unavailable.');
        $actual = $this->createMock(ActualBalanceRepositoryInterface::class);
        $actual->expects(self::once())->method('latestFor')->with('2026-12-03')
            ->willReturn(new ActualBalances('2026-12-02', andrey: Money::vnd(812), cash: Money::vnd(0)));
        $poster = $this->createMock(PosterBalanceServiceInterface::class);
        $poster->expects(self::once())->method('snapshot')->willReturn([
            'andrey' => 800, 'cash' => 0, 'total' => 800,
            'accounts' => [['account_id' => 1, 'name' => 'Тестовый счёт', 'balance' => 800]],
            'unmapped' => [],
        ]);
        $notifier = $this->createMock(TelegramNotifierInterface::class);
        $notifier->expects(self::once())->method('sendPhoto')->with(
            self::callback(static function (string $png): bool {
                $meta = getimagesizefromstring($png);
                if ($meta === false || $meta['mime'] !== 'image/png' || $meta[0] !== 660 || $meta[1] !== 301) {
                    return false;
                }
                $im = imagecreatefromstring($png);
                if ($im === false) return false;
                // New server card borrows the same two theme colours as the original site.
                $valid = (imagecolorat($im, 0, 0) & 0xFFFFFF) === 0x0F1117
                    && (imagecolorat($im, 320, 35) & 0xFFFFFF) === 0x1A1D27;
                imagedestroy($im);
                return $valid;
            }),
            'image/png',
            'Итоговый баланс',
        )->willReturn(['ok' => true]);
        $action = new BalanceScreenshotAction($notifier, actual: $actual, poster: $poster);
        self::assertSame(200, $action($this->request('2026-12-03'), new Response())->getStatusCode());
    }

    public function testDiscrepancyOnlyDecidesFromComparableValues(): void
    {
        $full = new ActualBalances('2026-12-05', andrey: Money::vnd(10),
            vietnam: Money::vnd(0), cash: Money::vnd(5), stash: Money::vnd(1));
        $partial = new ActualBalances('2026-12-05', andrey: Money::vnd(10));
        $poster = ['andrey' => 10, 'vietnam' => 0, 'cash' => 5, 'stash' => 1, 'total' => 16];
        self::assertFalse(BalanceScreenshotAction::discrepancy($full, $poster));
        self::assertTrue(BalanceScreenshotAction::discrepancy($full, array_replace($poster, ['total' => 17])));
        self::assertNull(BalanceScreenshotAction::discrepancy($partial, $poster));
        self::assertTrue(BalanceScreenshotAction::discrepancy($partial, array_replace($poster, ['andrey' => 9])));
    }

    public function testInvalidDateDoesNotReadOrSend(): void
    {
        $actual = $this->createMock(ActualBalanceRepositoryInterface::class);
        $actual->expects(self::never())->method('latestFor');
        $poster = $this->createMock(PosterBalanceServiceInterface::class);
        $poster->expects(self::never())->method('snapshot');
        $notifier = $this->createMock(TelegramNotifierInterface::class);
        $notifier->expects(self::never())->method('sendPhoto');
        $action = new BalanceScreenshotAction($notifier, actual: $actual, poster: $poster);
        self::assertSame(400, $action($this->request('2026-02-30'), new Response())->getStatusCode());
    }

    public function testMissingActualSnapshotNeverSends(): void
    {
        $actual = $this->createMock(ActualBalanceRepositoryInterface::class);
        $actual->expects(self::once())->method('latestFor')->willReturn(null);
        $poster = $this->createMock(PosterBalanceServiceInterface::class);
        $poster->expects(self::never())->method('snapshot');
        $notifier = $this->createMock(TelegramNotifierInterface::class);
        $notifier->expects(self::never())->method('sendPhoto');
        $action = new BalanceScreenshotAction($notifier, actual: $actual, poster: $poster);
        self::assertSame(409, $action($this->request('2026-12-03'), new Response())->getStatusCode());
    }
}
