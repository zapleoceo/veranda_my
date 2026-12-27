<?php

declare(strict_types=1);

namespace App\Infrastructure;

/**
 * Where the bot's reports go: one place for the chats set on /admin/telegram.
 *
 * Each route is one JSON value in system_meta («tg_route.<key>»):
 *   {"chat":"-1003889942420","thread":5279,"enabled":true,"mention":"@zapleosoft"}
 * Until a route is saved there it falls back to what the code used before
 * (an .env key or the owner's DM), so nothing changes silently on deploy.
 *
 * decode() is static so old CLI scripts that only have a PDO-ish connection
 * (daily_summary.php) read the very same setting.
 */
final class TelegramRoutes
{
    public const META_PREFIX = 'tg_route.';
    public const OWNER_DM = '169510539';

    /**
     * title / what / when are shown on /admin/telegram; env is the old source,
     * fallback the old hard-coded chat; mention — whether a «кого отметить»
     * field makes sense for this route.
     */
    public const ROUTES = [
        'sync_report' => [
            'title'    => 'Сводка синков',
            'what'     => 'Меню, кухня, Telegram-алерты, WA за прошлый день + файл с ошибками',
            'when'     => 'Каждый день в 03:00',
            'env'      => null,
            'fallback' => self::OWNER_DM,
            'mention'  => false,
        ],
        'afisha' => [
            'title'    => 'Обновление афиши',
            'what'     => 'Что поменялось на сайте после анонса в группе, кнопка «Откатить»',
            'when'     => 'Сразу после анонса',
            'env'      => 'AFISHA_NOTIFY_CHAT_ID',
            'fallback' => '',
            'mention'  => true,
        ],
        'afisha_film_search' => [
            'title'    => 'Киноафиша: подборка фильмов',
            'what'     => 'Одна ссылка на фильм: русская аудиодорожка, до 3 ГБ, максимум раздающих. Без скачивания.',
            'when'     => 'После успешного обновления киноафиши',
            'env'      => null,
            'fallback' => '',
            'mention'  => false,
        ],
        'receipt_supply' => [
            'title'    => 'Поставки по фото чека',
            'what'     => 'Принимает фото чеков из этой темы и предлагает внести поставку в Poster.',
            'when'     => 'После обработки нового фото',
            'env'      => null,
            'fallback' => '',
            'mention'  => false,
        ],
        'new_order' => [
            'title'    => 'Новый заказ (Mini App)',
            'what'     => 'Номер, состав, сумма и оплата, время, адрес или самовывоз — когда заказ ушёл в Poster. Без имени и телефона гостя',
            'when'     => 'Сразу при каждом заказе',
            'env'      => null,
            'fallback' => '',   // off until a chat is chosen here
            'mention'  => false,
        ],
    ];

    /** @var array<string,array{chat:string,thread:?int,enabled:bool,mention:string,title:string}> */
    private array $cache = [];
    private ?Database $conn = null;

    /** @param Database|\Closure():Database $db */
    public function __construct(private readonly Database|\Closure $db) {}

    /** @return array{chat:string,thread:?int,enabled:bool,mention:string,title:string} */
    public function get(string $key): array
    {
        if (!isset(self::ROUTES[$key])) throw new \InvalidArgumentException('unknown route ' . $key);
        if (isset($this->cache[$key])) return $this->cache[$key];
        $raw = null;
        try {
            $row = $this->db()->query(
                "SELECT meta_value FROM {$this->db()->t('system_meta')} WHERE meta_key = ? LIMIT 1",
                [self::META_PREFIX . $key]
            )->fetch();
            $raw = is_array($row) ? (string)$row['meta_value'] : null;
        } catch (\Throwable) {
            // DB down: the old source still works.
        }
        return $this->cache[$key] = self::decode($key, $raw, static fn(string $k) => Config::get($k));
    }

    /** Where to send right now; null when the route is off or has no chat. */
    public function target(string $key): ?array
    {
        $r = $this->get($key);
        return $r['enabled'] && $r['chat'] !== '' ? $r : null;
    }

    public function save(string $key, string $chat, ?int $thread, bool $enabled, string $mention = '', string $title = ''): void
    {
        if (!isset(self::ROUTES[$key])) throw new \InvalidArgumentException('unknown route ' . $key);
        $value = self::encode($chat, $thread, $enabled, $mention, $title);
        $this->db()->query(
            "INSERT INTO {$this->db()->t('system_meta')} (meta_key, meta_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
            [self::META_PREFIX . $key, $value]
        );
        unset($this->cache[$key]);
    }

    public static function encode(string $chat, ?int $thread, bool $enabled, string $mention = '', string $title = ''): string
    {
        return (string)json_encode([
            'chat'    => trim($chat),
            'thread'  => $thread !== null && $thread > 0 ? $thread : null,
            'enabled' => $enabled,
            'mention' => self::cleanMention($mention),
            'title'   => mb_substr(trim($title), 0, 120),
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param ?string $raw the saved JSON, null when never saved
     * @param \Closure(string):string $env reads an .env key
     * @return array{chat:string,thread:?int,enabled:bool,mention:string,title:string}
     */
    public static function decode(string $key, ?string $raw, \Closure $env): array
    {
        $def = self::ROUTES[$key] ?? ['env' => null, 'fallback' => ''];
        $j = $raw !== null ? json_decode($raw, true) : null;
        if (is_array($j)) {
            $thread = (int)($j['thread'] ?? 0);
            return [
                'chat'    => trim((string)($j['chat'] ?? '')),
                'thread'  => $thread > 0 ? $thread : null,
                'enabled' => (bool)($j['enabled'] ?? true),
                'mention' => self::cleanMention((string)($j['mention'] ?? '')),
                'title'   => (string)($j['title'] ?? ''),
            ];
        }
        $chat = $def['env'] !== null ? trim($env($def['env'])) : '';
        $chat = $chat !== '' ? $chat : (string)$def['fallback'];
        return ['chat' => $chat, 'thread' => null, 'enabled' => true, 'mention' => '', 'title' => $chat === self::OWNER_DM ? 'личка владельца' : ''];
    }

    /** «zapleosoft, @ce_akh1» → «@zapleosoft @ce_akh1»; anything else dropped. */
    public static function cleanMention(string $s): string
    {
        preg_match_all('/@?([A-Za-z][A-Za-z0-9_]{4,31})/', $s, $m);
        return implode(' ', array_map(static fn($u) => '@' . $u, array_unique($m[1])));
    }

    private function db(): Database
    {
        return $this->conn ??= ($this->db instanceof \Closure ? ($this->db)() : $this->db);
    }
}
