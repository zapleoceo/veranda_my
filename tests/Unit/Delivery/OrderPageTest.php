<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Http\OrderPageController;
use PHPUnit\Framework\TestCase;

final class OrderPageTest extends TestCase
{
    public function test_every_module_gets_a_content_version(): void
    {
        $map = OrderPageController::importMap(__DIR__ . '/../../../order/assets');
        $this->assertArrayHasKey('/order/assets/js/app.js', $map);
        $this->assertArrayHasKey('/order/assets/js/core/tg.js', $map);
        $this->assertArrayHasKey('/order/assets/js/views/login.js', $map);
        foreach ($map as $url => $versioned) {
            $this->assertMatchesRegularExpression('~^' . preg_quote($url, '~') . '\?v=[0-9a-f]{8}$~', $versioned);
        }
    }

    public function test_version_changes_with_content(): void
    {
        $dir = sys_get_temp_dir() . '/ordermap_' . uniqid();
        mkdir($dir . '/js/core', 0777, true);
        file_put_contents($dir . '/js/core/a.js', 'export const a = 1;');
        $v1 = OrderPageController::importMap($dir)['/order/assets/js/core/a.js'];
        file_put_contents($dir . '/js/core/a.js', 'export const a = 2;');
        $v2 = OrderPageController::importMap($dir)['/order/assets/js/core/a.js'];
        unlink($dir . '/js/core/a.js'); rmdir($dir . '/js/core'); rmdir($dir . '/js'); rmdir($dir);
        $this->assertNotSame($v1, $v2);
    }
}
