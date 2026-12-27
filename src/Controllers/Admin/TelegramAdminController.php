<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Afisha\AfishaFilmSearch;
use App\Afisha\AfishaStore;
use App\Delivery\Infrastructure\StaffNotifySettings;
use App\Infrastructure\Config;
use App\Infrastructure\Database;
use App\Infrastructure\HttpClient;
use App\Infrastructure\TelegramBotClient;
use App\Infrastructure\TelegramRoutes;
use App\Order\Infrastructure\Csrf;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /admin/telegram — everything the bots post: kitchen alert timings, where
 * each report goes («Куда что отправлять», TelegramRoutes) and the overview
 * of every message with the place it is configured.
 */
class TelegramAdminController
{
    private const SETTING_KEYS = [
        'alert_timing_low_load'      => 20,
        'alert_load_threshold'       => 25,
        'alert_timing_high_load'     => 30,
        'exclude_partners_from_load' => 0,
    ];

    private readonly TelegramRoutes $routes;

    public function __construct(
        private readonly Database $db,
        private readonly TelegramBotClient $bot,
        // Required on purpose: PHP-DI skips optional constructor parameters,
        // and the page then showed «—» instead of the staff group.
        private readonly StaffNotifySettings $staff,
        ?TelegramRoutes $routes = null,
    ) {
        $this->routes = $routes ?? new TelegramRoutes($db);
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $userEmail = $request->getAttribute('user_email', '');
        $flash     = ['ok' => '', 'err' => ''];
        $body      = (array) ($request->getParsedBody() ?? []);
        $query     = $request->getQueryParams();

        if ($request->getMethod() === 'POST') {
            if (!Csrf::verify((string) ($body['csrf_token'] ?? ''))) {
                if (($query['ajax'] ?? '') !== '') {
                    return $this->_json($response, ['ok' => false, 'error' => 'Сессия устарела — обновите страницу.']);
                }
                $flash['err'] = 'Сессия устарела — обновите страницу и сохраните ещё раз.';
            } elseif (($query['ajax'] ?? '') === 'telegram_test') {
                return $this->_ajaxTest($request, $response);
            } elseif (isset($body['save_settings'])) {
                $this->_saveSettings($body, $flash);
            } elseif (isset($body['run_film_search'])) {
                $this->_runFilmSearch($body, $flash);
            } elseif (isset($body['save_route'])) {
                $this->_saveRoute($body, $flash);
            }
        }

        $settings     = $this->_loadSettings();
        $telegramMeta = $this->_loadRunMeta();
        $routeDefs    = TelegramRoutes::ROUTES;
        $routes       = [];
        foreach (array_keys($routeDefs) as $key) {
            $routes[$key] = $this->routes->get($key);
        }
        $overview = $this->_overview();
        $csrf     = Csrf::token();

        ob_start();
        require __DIR__ . '/../../Views/admin/telegram.php';
        $content = ob_get_clean();

        return $this->_layout($response, (string) $content, $userEmail, $flash);
    }

    private function _runFilmSearch(array $body, array &$flash): void
    {
        $post = AfishaStore::postUrl($body['afisha_post'] ?? null);
        $target = $this->routes->target('afisha_film_search');
        if ($post === '' || $target === null || $target['thread'] === null) {
            $flash['err'] = 'Укажите ссылку на анонс и сохраните активную тему для подборки.';
            return;
        }
        $store = new AfishaStore();
        $monday = new \DateTimeImmutable('monday this week', new \DateTimeZone('Asia/Ho_Chi_Minh'));
        $days = [];
        for ($i = 0; $i <= 2; $i++) {
            $week = $store->week($monday->modify("+{$i} weeks")->format('Y-m-d'));
            $matched = array_filter($week['days'] ?? [], static fn (array $day): bool => ($day['post'] ?? '') === $post);
            if ($matched !== []) {
                $days = $matched;
                break;
            }
        }
        if (AfishaFilmSearch::films($days) === []) {
            $flash['err'] = 'В сохранённом анонсе не найдено фильмов с указанным годом.';
            return;
        }
        $details = [];
        $report = AfishaFilmSearch::report($days, diagnostic: static function (string $line) use (&$details): void {
            $details[] = $line;
        });
        if (!str_contains($report, '<a href=')) {
            $flash['err'] = 'Поиск не вернул подходящих раздач. Сообщение не отправлено. '
                . implode('; ', array_slice($details, 0, 12));
            return;
        }
        // Only one explicit replay per announcement. Uncertain delivery is never retried automatically.
        if (Config::get('PRIVATE_DIR') === '') {
            $flash['err'] = 'Нет закрытой папки для журнала отправки.';
            return;
        }
        $receipt = Config::privateDir('afisha') . '/film-replay-' . hash('sha256', $post) . '.txt';
        $handle = @fopen($receipt, 'x');
        if ($handle === false) {
            $prior = is_file($receipt) ? trim((string) @file_get_contents($receipt)) : '';
            $flash['err'] = ctype_digit($prior)
                ? 'Подборка уже отправлена. Telegram ID: ' . $prior . '.'
                : 'Повтор остановлен: сначала проверьте тему Telegram и журнал отправки.';
            return;
        }
        $id = null;
        try {
            $id = $this->bot->withChatId($target['chat'])->sendMessageGetId($report, $target['thread']);
        } catch (\Throwable) {
            // A transport failure may have occurred after Telegram accepted it.
        } finally {
            fwrite($handle, $id !== null && $id > 0 ? (string) $id : 'uncertain');
            fclose($handle);
        }
        if ($id === null || $id < 1) {
            $flash['err'] = 'Telegram не вернул ID. Перед повтором проверьте, появилось ли сообщение.';
            return;
        }
        $flash['ok'] = 'Подборка отправлена. Telegram ID: ' . $id . '.';
    }

    /** One route: where it goes, on/off, who is tagged; optionally a test message. */
    private function _saveRoute(array $body, array &$flash): void
    {
        $key = (string) ($body['route'] ?? '');
        if (!isset(TelegramRoutes::ROUTES[$key])) {
            $flash['err'] = 'Неизвестное уведомление.';
            return;
        }
        $title = TelegramRoutes::ROUTES[$key]['title'];
        $input = trim((string) ($body['target'] ?? ''));
        $target = self::parseTarget($input);
        if ($target === null) {
            $flash['err'] = "«{$title}»: не понял, куда слать. Вставьте ссылку на сообщение в нужной ветке (t.me/c/…) или ID чата.";
            return;
        }
        $chat = $this->_chatTitle($target['chat']);
        if ($chat === null) {
            $flash['err'] = "«{$title}»: бот не видит этот чат — добавьте @VerandamyBot в группу и повторите.";
            return;
        }
        $enabled = !empty($body['enabled']);
        $this->routes->save($key, $target['chat'], $target['thread'], $enabled, (string) ($body['mention'] ?? ''), $chat);
        $flash['ok'] = "«{$title}» → {$chat}" . ($target['thread'] ? ", ветка {$target['thread']}" : '') . ($enabled ? '' : ' (выключено)') . '.';

        if (!empty($body['test']) && $enabled) {
            $r = $this->routes->get($key);
            $text = "🧪 Тест: сюда будет приходить «{$title}»." . ($r['mention'] !== '' ? "\n" . $r['mention'] : '');
            $ok = $this->bot->withChatId($r['chat'])->sendMessage($text, $r['thread']);
            $flash['ok'] .= $ok ? ' Тестовое сообщение отправлено.' : ' Тест не ушёл — проверьте права бота в чате.';
        }
    }

    /**
     * A t.me/c/… link, «-100…[/thread]» (see StaffNotifySettings) or a
     * person's numeric id (the owner's DM).
     *
     * @return ?array{chat:string, thread:?int}
     */
    public static function parseTarget(string $input): ?array
    {
        $t = StaffNotifySettings::parseTarget($input);
        if ($t !== null) {
            return $t;
        }
        return preg_match('/^\d{5,15}$/', trim($input)) ? ['chat' => trim($input), 'thread' => null] : null;
    }

    /** The chat's name as the bot sees it; null when the bot can't reach it. */
    private function _chatTitle(string $chatId): ?string
    {
        $token = trim(Config::get('TELEGRAM_BOT_TOKEN') ?: Config::get('TG_BOT_TOKEN'));
        if ($token === '') {
            return null;
        }
        try {
            $j = (new HttpClient(timeoutSeconds: 8))->getJson('https://api.telegram.org/bot' . $token . '/getChat', ['chat_id' => $chatId]);
        } catch (\Throwable) {
            return null;
        }
        $c = is_array($j) && !empty($j['ok']) ? ($j['result'] ?? null) : null;
        if (!is_array($c) || !isset($c['id'])) {
            return null;
        }
        $name = (string) ($c['title'] ?? trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? '')));
        return $name !== '' ? $name : $chatId;
    }

    private function _saveSettings(array $body, array &$flash): void
    {
        try {
            foreach (self::SETTING_KEYS as $key => $default) {
                $val = isset($body[$key]) ? (int) $body[$key] : 0;
                $this->db->query(
                    "INSERT INTO {$this->db->t('system_meta')} (meta_key, meta_value) VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value), updated_at = CURRENT_TIMESTAMP",
                    [$key, (string) $val]
                );
            }
            $flash['ok'] = 'Настройки сохранены.';
        } catch (\Throwable $e) {
            $flash['err'] = $e->getMessage();
        }
    }

    /** Test message to the kitchen alerts group (TELEGRAM_CHAT_ID / _THREAD_ID). */
    private function _ajaxTest(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $text = mb_substr(trim((string) ($body['text'] ?? '')) ?: 'Тест: статус проверки', 0, 500);

        try {
            $chatId   = Config::require('TELEGRAM_CHAT_ID');
            $threadId = Config::get('TELEGRAM_THREAD_ID') !== '' ? (int) Config::get('TELEGRAM_THREAD_ID') : null;
            $ok = $this->bot->withChatId($chatId)->sendMessage(htmlspecialchars($text, ENT_NOQUOTES), $threadId);
            $payload = $ok ? ['ok' => true] : ['ok' => false, 'error' => 'Telegram не принял сообщение'];
        } catch (\Throwable $e) {
            $payload = ['ok' => false, 'error' => $e->getMessage()];
        }

        return $this->_json($response, $payload);
    }

    /**
     * Every message the bots send, grouped by who reads it — what the page
     * shows under «Все уведомления». Live values where we have them.
     *
     * @return array<int,array{group:string,rows:array<int,array<string,string>>}>
     */
    private function _overview(): array
    {
        $env = static fn(string $k): string => Config::get($k);
        $staffTarget = ($this->staff->chatTitle() !== '' ? $this->staff->chatTitle() : ($this->staff->chatId() ?: 'не задано'))
              . ($this->staff->threadId() ? ', ветка ' . $this->staff->threadId() : '')
              . ($this->staff->enabled() ? '' : ' — выключено');
        $alerts = ($env('TELEGRAM_CHAT_ID') ?: 'не задано') . ($env('TELEGRAM_THREAD_ID') !== '' ? ', ветка ' . $env('TELEGRAM_THREAD_ID') : '');
        $bookings = ($env('TELEGRAM_CHAT_ID') ?: 'не задано') . ($env('TABLE_RESERVATION_THREAD_ID') !== '' ? ', ветка ' . $env('TABLE_RESERVATION_THREAD_ID') : '');

        return [
            ['group' => 'Отчёты (настраиваются выше)', 'rows' => [
                ['msg' => 'Сводка синков', 'bot' => '@VerandamyBot', 'to' => 'см. «Куда что отправлять»', 'where' => 'эта страница'],
                ['msg' => 'Обновление афиши (+ отметка, если в афише кино)', 'bot' => '@VerandamyBot', 'to' => 'см. «Куда что отправлять»', 'where' => 'эта страница'],
                ['msg' => 'Mini App: 🔔 новый заказ (номер, состав, сумма, время, адрес)', 'bot' => '@VerandamyBot', 'to' => 'см. «Куда что отправлять»', 'where' => 'эта страница'],
            ]],
            ['group' => 'Рабочие группы', 'rows' => [
                ['msg' => 'Алерты кухни: просроченные блюда + статус чеков', 'bot' => '@VerandamyBot', 'to' => $alerts, 'where' => '.env TELEGRAM_CHAT_ID / TELEGRAM_THREAD_ID; тайминги — эта страница'],
                ['msg' => 'Бронь с сайта, повтор брони, утреннее напоминание о бронях', 'bot' => '@VerandamyBot', 'to' => $bookings, 'where' => '.env TABLE_RESERVATION_THREAD_ID'],
                ['msg' => 'Mini App: оплаченные заказы, статус приёма заказов, «не удаётся передать в Poster»', 'bot' => '@VerandamyBot', 'to' => $staffTarget, 'where' => '/admin/payments'],
                ['msg' => 'Старая форма доставки /onlineorder: новый заказ', 'bot' => '@VerandamyBot', 'to' => ($env('ONLINEORDER_TG_CHAT_ID') ?: $env('TELEGRAM_CHAT_ID') ?: 'не задано'), 'where' => '.env ONLINEORDER_TG_CHAT_ID'],
                ['msg' => 'PayDay: итоговый баланс (кнопка), удалённый чек', 'bot' => '@VerandamyBot', 'to' => 'настройки PayDay', 'where' => '/payday3 → настройки'],
                ['msg' => 'PayDay: баланс каждый день в 08:00', 'bot' => '@Veranda_aibot', 'to' => 'настройки PayDay', 'where' => '/payday3 → настройки'],
                ['msg' => 'AI-бот: черновики финансов, задачи в офис', 'bot' => '@Veranda_aibot', 'to' => 'чат, где написали боту', 'where' => '/admin/access (права)'],
            ]],
            ['group' => 'Личка владельца', 'rows' => [
                ['msg' => 'WhatsApp-мост: QR для входа, подключён/ошибка', 'bot' => '@VerandamyBot', 'to' => ($env('WA_QR_TG_CHAT_ID') ?: 'не задано'), 'where' => '.env WA_QR_TG_CHAT_ID (Node-процесс wa_listener)'],
            ]],
            ['group' => 'Гостям (в личку гостя)', 'rows' => [
                ['msg' => 'Подтверждение брони, напоминание завершить бронь', 'bot' => '@VerandamyBot', 'to' => 'гость', 'where' => '—'],
                ['msg' => 'Mini App: заказ принят, QR к оплате, статусы кухни, «готово»', 'bot' => '@VerandamyBot', 'to' => 'гость', 'where' => '—'],
            ]],
        ];
    }

    private function _loadSettings(): array
    {
        $settings = [];
        foreach (self::SETTING_KEYS as $key => $default) {
            try {
                $row = $this->db->query(
                    "SELECT meta_value FROM {$this->db->t('system_meta')} WHERE meta_key = ? LIMIT 1",
                    [$key]
                )->fetch();
                $settings[$key] = $row ? (int) $row['meta_value'] : $default;
            } catch (\Throwable) {
                $settings[$key] = $default;
            }
        }
        return $settings;
    }

    private function _loadRunMeta(): array
    {
        $meta = [];
        foreach (['telegram_last_run_at', 'telegram_last_run_result', 'telegram_last_run_error'] as $k) {
            try {
                $row = $this->db->query(
                    "SELECT meta_value FROM {$this->db->t('system_meta')} WHERE meta_key = ? LIMIT 1",
                    [$k]
                )->fetch();
                $meta[$k] = $row ? (string) $row['meta_value'] : '';
            } catch (\Throwable) {
                $meta[$k] = '';
            }
        }
        return $meta;
    }

    private function _json(ResponseInterface $response, array $payload): ResponseInterface
    {
        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json');
    }

    private function _layout(ResponseInterface $response, string $content, string $userEmail, array $flash): ResponseInterface
    {
        $pageTitle = 'Telegram';
        ob_start();
        $currentPath = '/admin/telegram';
        $flashOk  = $flash['ok'];
        $flashErr = $flash['err'];
        require __DIR__ . '/../../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write((string) $html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
