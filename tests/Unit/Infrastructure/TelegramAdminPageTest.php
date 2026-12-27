<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure;

use App\Controllers\Admin\TelegramAdminController;
use App\Delivery\Infrastructure\StaffNotifySettings;
use App\Infrastructure\Database;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;

/** /admin/telegram, «Все уведомления»: the staff group comes from the saved settings. */
final class TelegramAdminPageTest extends TestCase
{
    private array $env = [];

    protected function setUp(): void { $this->env = $_ENV; $_ENV['TELEGRAM_BOT_TOKEN'] = 'test-token'; }
    protected function tearDown(): void { $_ENV = $this->env; }

    public function test_paid_orders_row_shows_the_saved_staff_group(): void
    {
        $settings = new StaffNotifySettings($this->createStub(Database::class));
        (new \ReflectionProperty($settings, 'row'))->setValue($settings, [
            'tma_staff_notify_enabled' => '0',
            'tma_staff_chat_id'        => '-1001',
            'tma_staff_thread_id'      => '7',
            'tma_staff_chat_title'     => 'Test group',
        ]);

        $this->assertSame('Test group, ветка 7 — выключено', $this->staffTarget($settings));
    }

    private function staffTarget(StaffNotifySettings $settings): string
    {
        $db = $this->createStub(Database::class);
        $page = (new ContainerBuilder())
            ->addDefinitions(require dirname(__DIR__, 3) . '/src/Bootstrap/container.php')
            ->addDefinitions([Database::class => fn() => $db, StaffNotifySettings::class => fn() => $settings])
            ->build()->get(TelegramAdminController::class);

        foreach ((new \ReflectionMethod($page, '_overview'))->invoke($page) as $group) {
            foreach ($group['rows'] as $row) {
                if ($row['where'] === '/admin/payments') return $row['to'];
            }
        }
        $this->fail('Row «оплаченные заказы» not found');
    }
}
