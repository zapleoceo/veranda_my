<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery;

use App\Delivery\Infrastructure\InitDataValidator;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Delivery\Support\Fakes;

require_once __DIR__ . '/Support/Fakes.php';

final class InitDataValidatorTest extends TestCase
{
    private const TOKEN = '123456:TEST-token_for-unit-tests';
    private const NOW = 1_800_000_000;

    private function launch(array $over = []): string
    {
        return Fakes::signed($over + [
            'query_id'  => 'AAF0ZXN0',
            'user'      => json_encode(['id' => 169510539, 'first_name' => 'Дима', 'last_name' => 'Z', 'username' => 'dima', 'language_code' => 'ru'], JSON_UNESCAPED_UNICODE),
            'auth_date' => (string)(self::NOW - 60),
        ], self::TOKEN);
    }

    public function test_valid_launch_data_gives_the_user(): void
    {
        $u = (new InitDataValidator(self::TOKEN))->user($this->launch(), self::NOW);
        $this->assertNotNull($u);
        $this->assertSame(169510539, $u->id);
        $this->assertSame('Дима', $u->firstName);
        $this->assertSame('ru', $u->languageCode);
    }

    public function test_signature_with_signature_field_is_still_verified_over_all_fields(): void
    {
        // Bot API 8+: initData also carries `signature`; it is part of the HMAC data.
        $raw = $this->launch(['signature' => 'abc-def_123']);
        $this->assertNotNull((new InitDataValidator(self::TOKEN))->user($raw, self::NOW));
    }

    public function test_tampered_user_is_rejected(): void
    {
        $raw = $this->launch();
        $forged = str_replace('169510539', '169510540', $raw);
        $this->assertNull((new InitDataValidator(self::TOKEN))->user($forged, self::NOW));
    }

    public function test_other_bot_token_is_rejected(): void
    {
        $this->assertNull((new InitDataValidator('999:other'))->user($this->launch(), self::NOW));
    }

    public function test_expired_and_future_auth_dates_are_rejected(): void
    {
        $v = new InitDataValidator(self::TOKEN, 3600);
        $this->assertNull($v->user($this->launch(['auth_date' => (string)(self::NOW - 3601)]), self::NOW));
        $this->assertNull($v->user($this->launch(['auth_date' => (string)(self::NOW + 600)]), self::NOW));
        $this->assertNotNull($v->user($this->launch(['auth_date' => (string)(self::NOW - 3500)]), self::NOW));
    }

    public function test_garbage_and_missing_hash_and_empty_token_are_rejected(): void
    {
        $v = new InitDataValidator(self::TOKEN);
        $this->assertNull($v->verify('', self::NOW));
        $this->assertNull($v->verify('user=1&auth_date=2', self::NOW));
        $this->assertNull($v->verify('noequalsign', self::NOW));
        $this->assertNull((new InitDataValidator(''))->user($this->launch(), self::NOW));
    }

    public function test_plus_and_percent_encoding_decode_the_same_way(): void
    {
        // URLSearchParams in the browser may encode spaces as "+".
        $raw = str_replace('%20', '+', $this->launch(['query_id' => 'a b c']));
        $this->assertNotNull((new InitDataValidator(self::TOKEN))->verify($raw, self::NOW));
    }

    public function test_signed_contact_is_parsed_and_must_be_fresh(): void
    {
        $contact = json_encode(['user_id' => 169510539, 'phone_number' => '+84 90 123-45-67', 'first_name' => 'Дима', 'last_name' => 'Z'], JSON_UNESCAPED_UNICODE);
        $v = new InitDataValidator(self::TOKEN);

        $ok = $v->contact(Fakes::signed(['contact' => $contact, 'auth_date' => (string)(self::NOW - 30)], self::TOKEN), self::NOW);
        $this->assertSame(['user_id' => 169510539, 'phone' => '84901234567', 'first_name' => 'Дима', 'last_name' => 'Z'], $ok);

        $stale = Fakes::signed(['contact' => $contact, 'auth_date' => (string)(self::NOW - 3600)], self::TOKEN);
        $this->assertNull($v->contact($stale, self::NOW), 'a contact older than 10 minutes is not a fresh login');
    }
}
