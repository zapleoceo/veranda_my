<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure;

use App\Delivery\Domain\TelegramUser;

/**
 * Verifies data signed by Telegram for a Mini App: the launch `initData`
 * and the result of `WebApp.requestContact()` use the same scheme.
 *
 *   data_check_string = every field except `hash`, as "key=value",
 *                       sorted by key, joined with "\n"
 *   secret_key        = HMAC_SHA256(key = "WebAppData", data = bot_token)
 *   valid             = hex(HMAC_SHA256(key = secret_key, data = dcs)) == hash
 *
 * https://core.telegram.org/bots/webapps#validating-data-received-via-the-mini-app
 *
 * Nothing from the browser is trusted unless it passed here.
 */
final class InitDataValidator
{
    /** Clock skew we tolerate for auth_date "in the future". */
    private const FUTURE_SKEW_SEC = 60;

    public function __construct(
        private readonly string $botToken,
        private readonly int    $maxAgeSec = 86400,
    ) {}

    /**
     * @return ?array<string,string> decoded fields (without hash) when the
     *         signature matches and auth_date is fresh; null otherwise
     */
    public function verify(string $raw, ?int $now = null, ?int $maxAgeSec = null): ?array
    {
        $token = trim($this->botToken);
        $raw   = trim($raw);
        if ($token === '' || $raw === '' || strlen($raw) > 8192) return null;

        // parse_str() would rename keys (dots/spaces → underscores) and turn
        // "a[b]" into arrays — the signature covers the exact keys, so split
        // by hand.
        $fields = [];
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') continue;
            $eq = strpos($pair, '=');
            if ($eq === false) return null;
            $fields[rawurldecode(str_replace('+', '%20', substr($pair, 0, $eq)))]
                = rawurldecode(str_replace('+', '%20', substr($pair, $eq + 1)));
        }

        $hash = strtolower((string)($fields['hash'] ?? ''));
        if (!preg_match('/^[0-9a-f]{64}$/', $hash)) return null;
        unset($fields['hash']);

        ksort($fields, SORT_STRING);
        $lines = [];
        foreach ($fields as $k => $v) {
            $lines[] = $k . '=' . $v;
        }
        $secret   = hash_hmac('sha256', $token, 'WebAppData', true);
        $expected = hash_hmac('sha256', implode("\n", $lines), $secret);
        if (!hash_equals($expected, $hash)) return null;

        $authDate = (int)($fields['auth_date'] ?? 0);
        $now ??= time();
        $maxAge = $maxAgeSec ?? $this->maxAgeSec;
        if ($authDate <= 0 || $authDate > $now + self::FUTURE_SKEW_SEC || $now - $authDate > $maxAge) {
            return null;
        }
        return $fields;
    }

    /** The Telegram user from a launch initData, or null when it doesn't verify. */
    public function user(string $initData, ?int $now = null): ?TelegramUser
    {
        $fields = $this->verify($initData, $now);
        if ($fields === null) return null;
        $u = json_decode((string)($fields['user'] ?? ''), true);
        if (!is_array($u)) return null;
        try {
            return TelegramUser::fromArray($u);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The contact from a signed requestContact() result. It must be fresh
     * (the guest just pressed «Share»), so the window is 10 minutes.
     *
     * @return ?array{user_id:int, phone:string, first_name:string, last_name:string}
     */
    public function contact(string $signed, ?int $now = null): ?array
    {
        $fields = $this->verify($signed, $now, 600);
        if ($fields === null) return null;
        $c = json_decode((string)($fields['contact'] ?? ''), true);
        if (!is_array($c)) return null;
        $userId = (int)($c['user_id'] ?? 0);
        $phone  = preg_replace('/\D+/', '', (string)($c['phone_number'] ?? '')) ?? '';
        if ($userId <= 0 || strlen($phone) < 8) return null;
        return [
            'user_id'    => $userId,
            'phone'      => $phone,
            'first_name' => trim((string)($c['first_name'] ?? '')),
            'last_name'  => trim((string)($c['last_name'] ?? '')),
        ];
    }
}
