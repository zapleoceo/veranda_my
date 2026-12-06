<?php

// Только из консоли. Файл лежит в корне docroot и отдавался по HTTP
// (HEAD /daily_summary.php → 200), а обычный GET запускал весь дневной
// отчёт: exec('pm2 jlist'), чтение cron.log/telegram.log/menu_sync.log и
// отправку выдержек из них в Telegram. То есть любой мог и спамить группу,
// и вытягивать содержимое серверных логов.
// Вызывается из crontab (0 3 * * *) и через шим scripts/kitchen/daily_summary.php,
// оба запускают PHP из консоли — им guard не мешает.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Forbidden: скрипт запускается только из консоли.\n");
}

require_once __DIR__ . '/src/classes/Database.php';
require_once __DIR__ . '/src/Infrastructure/TelegramDns.php';
require_once __DIR__ . '/src/Infrastructure/TelegramRoutes.php';

$logPath = __DIR__ . '/daily_summary.log';
$logLine = function (string $msg) use ($logPath): void {
    @file_put_contents($logPath, '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND);
};

$loadEnv = function (string $path): void {
    if (!is_file($path)) return;
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) return;
    foreach ($lines as $line) {
        $t = trim($line);
        if ($t === '' || $t[0] === '#' || strpos($t, '=') === false) continue;
        [$name, $value] = explode('=', $line, 2);
        $_ENV[trim($name)] = trim($value);
    }
};

$loadEnv(__DIR__ . '/.env');

$spotTzName = trim((string)($_ENV['POSTER_SPOT_TIMEZONE'] ?? ''));
if ($spotTzName === '' || !in_array($spotTzName, timezone_identifiers_list(), true)) {
    $spotTzName = 'Asia/Ho_Chi_Minh';
}
$apiTzName = trim((string)($_ENV['POSTER_API_TIMEZONE'] ?? ''));
if ($apiTzName === '' || !in_array($apiTzName, timezone_identifiers_list(), true)) {
    $apiTzName = $spotTzName;
}
date_default_timezone_set($apiTzName);
$spotTz = new DateTimeZone($spotTzName);

$tgToken = trim((string)($_ENV['TELEGRAM_BOT_TOKEN'] ?? $_ENV['TG_BOT_TOKEN'] ?? ''));
// Куда слать — /admin/telegram («Сводка синков»); пока не задано — личка владельца.
$tgTo = \App\Infrastructure\TelegramRoutes::decode('sync_report', null, static fn(string $k) => (string)($_ENV[$k] ?? ''));

$logLine('START');

$readLastTimestampFromLog = function (string $filePath): string {
    if (!is_file($filePath)) return '—';
    $fh = @fopen($filePath, 'rb');
    if (!$fh) return '—';
    $chunk = '';
    $pos = -1;
    $lines = [];
    while (count($lines) < 50) {
        if (@fseek($fh, $pos, SEEK_END) !== 0) {
            @rewind($fh);
            $chunk = fread($fh, 65536) . $chunk;
            break;
        }
        $c = fgetc($fh);
        if ($c === false) break;
        $chunk = $c . $chunk;
        if ($c === "\n") {
            $tmp = explode("\n", $chunk);
            $chunk = array_shift($tmp);
            foreach (array_reverse($tmp) as $l) {
                $l = trim($l);
                if ($l === '') continue;
                $lines[] = $l;
                if (count($lines) >= 50) break;
            }
        }
        $pos--;
        if ($pos < -1048576) break;
    }
    fclose($fh);
    foreach ($lines as $l) {
        if (preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]/', $l, $m)) {
            return $m[1];
        }
    }
    return '—';
};

$countLogMatchesForDate = function (string $filePath, string $dateYmd, string $needle): int {
    if (!is_file($filePath)) return 0;
    $count = 0;
    $fh = @fopen($filePath, 'rb');
    if (!$fh) return 0;
    while (!feof($fh)) {
        $line = fgets($fh);
        if ($line === false) break;
        if (strpos($line, '[' . $dateYmd . ' ') !== 0) continue;
        if (strpos($line, $needle) !== false) $count++;
    }
    fclose($fh);
    return $count;
};

$collectErrorsForDate = function (string $filePath, string $dateYmd): array {
    if (!is_file($filePath)) return [];
    $out = [];
    $fh = @fopen($filePath, 'rb');
    if (!$fh) return [];
    while (!feof($fh)) {
        $line = fgets($fh);
        if ($line === false) break;
        if (strpos($line, '[' . $dateYmd . ' ') !== 0) continue;
        if (stripos($line, 'ERROR') !== false) $out[] = rtrim($line, "\r\n");
    }
    fclose($fh);
    return $out;
};

$sendTelegram = function (string $token, string $chatId, string $text, ?int $threadId = null): bool {
    if ($token === '' || $chatId === '' || $text === '') return false;
    $url = "https://api.telegram.org/bot{$token}/sendMessage";
    $params = [
        'chat_id' => $chatId,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => '1',
    ];
    if ($threadId !== null) $params['message_thread_id'] = $threadId;
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    \App\Infrastructure\TelegramDns::apply($ch);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    $resp = curl_exec($ch);
    curl_close($ch);
    if ($resp === false) return false;
    $j = json_decode($resp, true);
    return is_array($j) && !empty($j['ok']);
};

$sendTelegramFile = function (string $token, string $chatId, string $filePath, string $caption, ?int $threadId = null): bool {
    if ($token === '' || $chatId === '' || !is_file($filePath)) return false;
    $url = "https://api.telegram.org/bot{$token}/sendDocument";
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    \App\Infrastructure\TelegramDns::apply($ch);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    $post = [
        'chat_id' => $chatId,
        'caption' => $caption,
        'document' => curl_file_create($filePath),
    ];
    if ($threadId !== null) $post['message_thread_id'] = $threadId;
    curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    $resp = curl_exec($ch);
    curl_close($ch);
    if ($resp === false) return false;
    $j = json_decode($resp, true);
    return is_array($j) && !empty($j['ok']);
};

$root = __DIR__;
// Журналы крона живут в закрытой папке (см. Config::privateDir), если она задана.
$privateDir = rtrim((string)($_ENV['PRIVATE_DIR'] ?? ''), '/');
$logDir = $privateDir !== '' ? $privateDir . '/logs' : $root;
$cronLog = $logDir . '/cron.log';
$menuLog = $logDir . '/menu_sync.log';
$tgLog = $logDir . '/telegram.log';

$yesterday = (new DateTimeImmutable('now', $spotTz))->modify('-1 day')->format('Y-m-d');
$today = (new DateTimeImmutable('now', $spotTz))->format('Y-m-d');

$dbHost = $_ENV['DB_HOST'] ?? 'localhost';
$dbName = $_ENV['DB_NAME'] ?? 'veranda_my';
$dbUser = $_ENV['DB_USER'] ?? 'veranda_my';
$dbPass = $_ENV['DB_PASS'] ?? '';
$tableSuffix = (string)($_ENV['DB_TABLE_SUFFIX'] ?? '');

$meta = [];
$metaErr = [];
try {
    $db = new \App\Classes\Database($dbHost, $dbName, $dbUser, $dbPass, $tableSuffix);
    $metaTable = $db->t('system_meta');
    $keys = [
        'menu_last_sync_at',
        'menu_last_sync_error',
        'telegram_last_run_at',
        'telegram_last_run_error',
        'kitchen_last_sync_at',
        'kitchen_last_sync_error',
        'menu_runs_json',
        'telegram_runs_json',
        'kitchen_runs_json',
        \App\Infrastructure\TelegramRoutes::META_PREFIX . 'sync_report',
    ];
    $in = implode(',', array_fill(0, count($keys), '?'));
    $rows = $db->query("SELECT meta_key, meta_value FROM {$metaTable} WHERE meta_key IN ({$in})", $keys)->fetchAll();
    foreach ($rows as $r) {
        $k = (string)($r['meta_key'] ?? '');
        $v = (string)($r['meta_value'] ?? '');
        if ($k !== '') $meta[$k] = $v;
    }
} catch (Throwable $e) {
    $metaErr[] = $e->getMessage();
}
if (isset($meta[\App\Infrastructure\TelegramRoutes::META_PREFIX . 'sync_report'])) {
    $tgTo = \App\Infrastructure\TelegramRoutes::decode('sync_report', $meta[\App\Infrastructure\TelegramRoutes::META_PREFIX . 'sync_report'], static fn(string $k) => (string)($_ENV[$k] ?? ''));
}
$tgChat = $tgTo['enabled'] ? $tgTo['chat'] : '';
$tgThread = $tgTo['thread'];

$menuLast = trim((string)($meta['menu_last_sync_at'] ?? '')) ?: $readLastTimestampFromLog($menuLog);
$tgLast = trim((string)($meta['telegram_last_run_at'] ?? '')) ?: $readLastTimestampFromLog($tgLog);
$kitchenLast = trim((string)($meta['kitchen_last_sync_at'] ?? '')) ?: $readLastTimestampFromLog($cronLog);

// Счётчики прогонов берём из БД, а не грепом по логам.
//
// Как было: считали строки-маркеры в лог-файлах («Starting menu sync»,
// «DONE duration_ms», «Updated sync marker»). После перехода сервисов кухни и
// телеграм-алертов на структурное логирование эти строки писаться перестали,
// и сводка month за месяцем показывала yesterday=0 при полностью рабочих
// кронах. Проверено на проде: telegram.log не менялся с 16 мая, а маркера
// «Updated sync marker» в cron.log нет вовсе — при этом оба крона отработали
// сегодня (kitchen_last_sync_at и telegram_last_run_at свежие).
//
// Грep оставлен запасным путём: он ещё корректен для меню и выручает, если
// счётчик в БД почему-то пуст (например, первые сутки после этой правки).
$runCountFor = function (string $metaKey, string $date) use ($meta): ?int {
    $decoded = json_decode((string)($meta[$metaKey] ?? ''), true);
    if (!is_array($decoded) || !array_key_exists($date, $decoded)) {
        return null;
    }
    return (int) $decoded[$date];
};

$menuCount    = $runCountFor('menu_runs_json', $yesterday)     ?? $countLogMatchesForDate($menuLog, $yesterday, 'Starting menu sync');
$tgCount      = $runCountFor('telegram_runs_json', $yesterday) ?? $countLogMatchesForDate($tgLog, $yesterday, 'DONE duration_ms');
$kitchenCount = $runCountFor('kitchen_runs_json', $yesterday)  ?? $countLogMatchesForDate($cronLog, $yesterday, 'Updated sync marker');

$menuErr = trim((string)($meta['menu_last_sync_error'] ?? ''));
$tgErr = trim((string)($meta['telegram_last_run_error'] ?? ''));
$kitchenErr = trim((string)($meta['kitchen_last_sync_error'] ?? ''));

$errLines = [];
foreach ($collectErrorsForDate($menuLog, $yesterday) as $l) $errLines[] = 'MENU: ' . $l;
foreach ($collectErrorsForDate($tgLog, $yesterday) as $l) $errLines[] = 'TG: ' . $l;
foreach ($collectErrorsForDate($cronLog, $yesterday) as $l) $errLines[] = 'KITCHEN: ' . $l;
foreach ([$menuErr ? ('MENU_LAST_ERROR: ' . $menuErr) : '', $tgErr ? ('TG_LAST_ERROR: ' . $tgErr) : '', $kitchenErr ? ('KITCHEN_LAST_ERROR: ' . $kitchenErr) : ''] as $l) {
    if ($l !== '') $errLines[] = $l;
}
foreach ($metaErr as $l) $errLines[] = 'META: ' . $l;

$waStatus = 'unknown';
try {
    $out = [];
    $code = 0;
    @exec('/usr/bin/pm2 jlist 2>/dev/null', $out, $code);
    if ($code === 0 && !empty($out)) {
        $j = json_decode(implode("\n", $out), true);
        if (is_array($j)) {
            $byName = [];
            foreach ($j as $p) {
                $name = (string)($p['name'] ?? '');
                if ($name === '') continue;
                $env = $p['pm2_env'] ?? [];
                $mon = $p['monit'] ?? [];
                $byName[$name] = [
                    'status' => (string)($env['status'] ?? ''),
                    'restarts' => (int)($env['restart_time'] ?? 0),
                    'uptime_ms' => (int)((int)($env['pm_uptime'] ?? 0) > 0 ? (round(microtime(true) * 1000) - (int)$env['pm_uptime']) : 0),
                    'mem_mb' => (int)round(((int)($mon['memory'] ?? 0)) / 1024 / 1024),
                ];
            }
            $l = $byName['veranda-wa-listener'] ?? null;
            if (is_array($l)) {
                $uptimeMin = $l['uptime_ms'] > 0 ? (int)floor($l['uptime_ms'] / 60000) : 0;
                $waStatus = ($l['status'] !== '' ? $l['status'] : 'unknown') . ', restarts=' . (int)$l['restarts'] . ', uptime_min=' . $uptimeMin . ', mem_mb=' . (int)$l['mem_mb'];
            }
        }
    }
} catch (Throwable $e) {
}

$fmt = function (string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

// Само число прогонов ни о чём не говорит, если не знать, сколько их должно
// быть. Показываем «факт/ожидание» и помечаем строку, когда факт ниже нормы:
//   OK — норма, ! — меньше 90% от ожидаемого, X — ни одного прогона за сутки.
// One emoji for the whole report: ✅ all ran as expected, ⚠️ something ran
// less than 90% of the norm or not at all. Then one plain line per job.
$runs = [
    ['Меню', (int)$menuCount, 24],
    ['Алерты кухни', (int)$tgCount, 1440],
    ['Кухня из Poster', (int)$kitchenCount, 288],
];
$bad = false;
$runLines = [];
foreach ($runs as [$title, $count, $expected]) {
    $short = $count < $expected * 0.9;
    $bad = $bad || $short;
    $runLines[] = $title . ': ' . $count . ' из ' . $expected . ($count <= 0 ? ' — не работал' : ($short ? ' — меньше нормы' : ''));
}
$waWord = str_starts_with($waStatus, 'online') ? 'работает' : ($waStatus === 'unknown' ? 'нет данных' : 'не работает');
if ($waWord === 'не работает') $bad = true;
$dayLabel = date('d.m', strtotime($yesterday) ?: time());

$text = ($bad ? '⚠️' : '✅') . ' <b>Синки за ' . $fmt($dayLabel) . '</b> — ' . ($bad ? 'есть сбои' : 'всё в порядке') . PHP_EOL
    . implode(PHP_EOL, array_map($fmt, $runLines)) . PHP_EOL
    . 'WhatsApp: ' . $waWord
    . (!empty($errLines) ? PHP_EOL . 'Ошибки — в файле следующим сообщением.' : '');

$ok = $sendTelegram($tgToken, $tgChat, $text, $tgThread);
if (!$ok) {
    fwrite(STDERR, "Failed to send Telegram message\n");
    $logLine('SEND_MESSAGE_FAIL');
} else {
    $logLine('SEND_MESSAGE_OK');
}

if (!empty($errLines)) {
    $tmp = '/tmp/veranda_sync_errors_' . preg_replace('/\D+/', '', $yesterday) . '.txt';
    file_put_contents($tmp, implode("\n", $errLines) . "\n");
    $okFile = $sendTelegramFile($tgToken, $tgChat, $tmp, 'Ошибки синков за ' . $yesterday, $tgThread);
    $logLine($okFile ? 'SEND_FILE_OK' : 'SEND_FILE_FAIL');
}

$logLine('DONE');
