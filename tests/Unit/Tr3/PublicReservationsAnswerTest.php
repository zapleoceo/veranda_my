<?php

declare(strict_types=1);

namespace Tests\Unit\Tr3;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Публичный ответ виджета бронирования — только занятость столов.
 * Отдельный процесс: Poster подменён заглушкой, данные вымышленные.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PublicReservationsAnswerTest extends TestCase
{
    private const DAY = '2030-01-15';

    protected function setUp(): void
    {
        eval('namespace App\Classes; class PosterAPI {
            public function __construct(string $token) {}
            public function request(string $method, array $params = [], string $http = "GET", bool $v3 = false): array {
                return [["incoming_order_id" => "1", "spot_id" => "1", "status" => "0", "table_id" => "5",
                    "date_reservation" => "2030-01-15 18:30:00", "duration" => "7200", "guests_count" => "4",
                    "first_name" => "Testname", "last_name" => "Testlast", "phone" => "000-test", "comment" => "test-comment"]];
            }
        }');
        $root = dirname(__DIR__, 3);
        require_once $root . '/tr3/api_helpers.php';
        require_once $root . '/tr3/api_poster.php';
        $GLOBALS['_TR3_SLIM_MODE'] = true;
    }

    /** @return array{data: array<string,mixed>, code: int} */
    private function call(array $query): array
    {
        $_GET = $query + ['date_reservation' => self::DAY . ' 18:00:00', 'spot_id' => '1', 'hall_id' => '2'];
        try {
            tr3_api_reservations([
                'posterToken' => 'test',
                'displayTzName' => 'Asia/Ho_Chi_Minh',
                'tableSettingsByHall' => ['2' => ['5' => ['show_on_canvas' => 1, 'display_name' => 'A5']]],
            ]);
        } catch (\RuntimeException $e) {
            $this->assertSame('_tr3_api_done', $e->getMessage());
        }
        return $GLOBALS['_TR3_SLIM_RESPONSE'];
    }

    private function signIn(array $permissions): void
    {
        ini_set('session.use_cookies', '0');
        ini_set('session.cache_limiter', '');
        session_save_path(sys_get_temp_dir());
        session_start();
        $_SESSION['user_permissions'] = $permissions;
    }

    public function test_public_answer_has_only_table_time_and_party_size(): void
    {
        $r = $this->call([]);

        $this->assertSame(200, $r['code']);
        $this->assertSame([[
            'table_id' => '5',
            'table_title' => 'A5',
            'status' => 0,
            'date_start' => self::DAY . ' 18:30:00',
            'date_end' => self::DAY . ' 20:30:00',
            'guests_count' => '4',
        ]], $r['data']['reservations_items']);
        $this->assertNull($r['data']['debug']);
        $this->assertNull($r['data']['raw_reservations']);

        $json = (string) json_encode($r['data']);
        foreach (['Testname', 'Testlast', '000-test', 'test-comment'] as $value) {
            $this->assertStringNotContainsString($value, $json);
        }
    }

    public function test_debug_modes_need_the_reservations_right(): void
    {
        $this->signIn(['schedule' => true]);
        foreach (['debug', 'raw', 'api_raw'] as $flag) {
            $this->assertSame(403, $this->call([$flag => '1'])['code'], $flag);
        }
    }

    public function test_debug_mode_still_works_for_staff_with_the_right(): void
    {
        $this->signIn(['reservations' => true]);
        $r = $this->call(['debug' => '1']);

        $this->assertSame(200, $r['code']);
        $this->assertSame('Testname Testlast', $r['data']['debug']['rows'][0]['guest_name']);
        $this->assertArrayNotHasKey('guest_name', $r['data']['reservations_items'][0]);
    }
}
