<?php

// Только из консоли. Каталоги scripts/ и cron/ лежат внутри docroot и
// отдаются nginx'ом напрямую (проверено: GET /scripts/kitchen/cron.php
// возвращает 500, то есть файл ИСПОЛНЯЕТСЯ, а не отдаётся как текст).
// Без этой проверки любой мог по обычной ссылке запустить ресинк Poster,
// перезапись kitchen_stats, удаление сообщений или рассылку персоналу.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Forbidden: скрипт запускается только из консоли.\n");
}

// Утренняя сводка персоналу (App\Reservations\MorningDigest): брони с сайта
// на сегодня, кино в афише, стоп-лист. Cron зовёт каждые 10 минут (cron/crontab.txt);
// отправляем один раз в день, в 10:00–10:59 по времени заведения (сбой — повтор
// через 10 минут); расписание не зависит от пояса сервера и летнего времени.
//   --dry-run  напечатать сообщение на сегодня и ничего не отправлять;
//   --dry-run --date=YYYY-MM-DD  то же для другого дня (проверка формата);
//   --force    отправить сейчас, не дожидаясь 10:00 и игнорируя отметку «уже
//              отправлено» (ручная переотправка после правки текста).

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../reservations/tg_config.php';

use App\Afisha\AfishaStore;
use App\Delivery\Services\DishStopService;
use App\Infrastructure\Config;
use App\Infrastructure\Database;
use App\Reservations\MorningDigest;

const SEND_HOUR = 10;

Config::load(__DIR__ . '/../../.env');
$dryRun = in_array('--dry-run', $argv ?? [], true);
$force = in_array('--force', $argv ?? [], true);

$spotTzName = trim((string)($_ENV['POSTER_SPOT_TIMEZONE'] ?? ''));
if ($spotTzName === '' || !in_array($spotTzName, timezone_identifiers_list(), true)) {
    $spotTzName = 'Asia/Ho_Chi_Minh';
}
date_default_timezone_set($spotTzName);
$now = new DateTimeImmutable('now', new DateTimeZone($spotTzName));
$today = $now->setTime(0, 0);
foreach ($argv ?? [] as $a) {
    if ($dryRun && preg_match('/^--date=(\d{4}-\d{2}-\d{2})$/', $a, $d)) $today = new DateTimeImmutable($d[1], new DateTimeZone($spotTzName));
}

$mark = Config::privateDir('cache') . '/morning_digest_' . $today->format('Y-m-d') . '.sent';
if (!$dryRun && !$force && ((int)$now->format('G') !== SEND_HOUR || is_file($mark))) {
    exit(0);
}

$tgToken = reservations_tg_token();
$tgChatId = reservations_tg_chat_id();
$tgThreadId = reservations_tg_thread_id();
if (!$dryRun && ($tgToken === '' || $tgChatId === '')) {
    exit(0);
}

$db = null;
try { $db = Database::getInstance(); } catch (Throwable) {}

// Bookings from the site for today. deleted_at: prod keeps old rows with a
// zero date that means «not deleted».
$bookings = [];
$bookingsKnown = true;
try {
    if ($db === null) throw new RuntimeException('no db');
    $t = $db->t('reservations');
    $rows = $db->query(
        "SELECT id, qr_code, tg_message_id, start_time, guests, table_label, table_num, hall_id, spot_id, comment
         FROM {$t}
         WHERE (deleted_at IS NULL OR deleted_at = '0000-00-00 00:00:00')
           AND start_time BETWEEN ? AND ?
         ORDER BY start_time ASC, id ASC",
        [$today->format('Y-m-d 00:00:00'), $today->format('Y-m-d 23:59:59')]
    )->fetchAll();
    $halls = [];
    try {
        $spot = (int)($_ENV['POSTER_SPOT_ID'] ?? 1) ?: 1;
        $halls = \App\Classes\PosterSpotHallsService::getHallsMap($db, (string)($_ENV['POSTER_API_TOKEN'] ?? ''), $spot);
    } catch (Throwable) {}
    foreach ($rows as $r) {
        $bookings[] = [
            'id' => (int)$r['id'],
            'qr_code' => (string)($r['qr_code'] ?? ''),
            'tg_message_id' => (int)($r['tg_message_id'] ?? 0),
            'time'    => (new DateTimeImmutable((string)$r['start_time'], new DateTimeZone($spotTzName)))->format('H:i'),
            'guests'  => (int)$r['guests'],
            'hall'    => (string)($halls[(int)($r['hall_id'] ?? 0)] ?? ''),
            'table'   => trim((string)($r['table_label'] ?? '')) !== '' ? (string)$r['table_label'] : (string)($r['table_num'] ?? ''),
            'comment' => (string)($r['comment'] ?? ''),
        ];
    }
} catch (Throwable) {
    $bookingsKnown = false;
}

// Tonight's film from the site's afisha (a saved card of type «film» for today).
$films = [];
try {
    $card = (new AfishaStore())->week($today->modify('monday this week')->format('Y-m-d'))['days'][(int)$today->format('w')] ?? null;
    if (is_array($card) && ($card['type'] ?? '') === 'film') {
        foreach ((array)($card['ru']['sessions'] ?? []) as $s) {
            $films[] = ['time' => (string)($s['time'] ?? ''), 'text' => (string)($s['text'] ?? '')];
        }
        if ($films === [] && ($card['ru']['title'] ?? '') !== '') $films[] = ['time' => '', 'text' => (string)$card['ru']['title']];
    }
} catch (Throwable) {}

// What is on the stop list right now.
$stops = [];
try {
    if ($db !== null) $stops = (new DishStopService($db))->activeList();
} catch (Throwable) {}

$text = MorningDigest::build($today, $bookings, $films, $stops, $bookingsKnown, $tgChatId);

if ($dryRun) {
    echo $text, "\n";
    exit(0);
}

$bot = new \App\Infrastructure\TelegramBotClient($tgToken, new \App\Infrastructure\HttpClient(timeoutSeconds: 10), $tgChatId);
if ($bot->sendMessage($text, $tgThreadId > 0 ? $tgThreadId : null)) {
    @file_put_contents($mark, $now->format('c'));
    echo '[' . $now->format('c') . "] morning digest sent\n";
} else {
    echo '[' . $now->format('c') . "] morning digest NOT sent, will retry in 10 minutes (until 10:59)\n";
}
