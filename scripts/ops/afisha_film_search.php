<?php

declare(strict_types=1);

use App\Afisha\AfishaFilmSearch;
use App\Afisha\AfishaStore;
use App\Infrastructure\Config;
use App\Infrastructure\Database;
use App\Infrastructure\HttpClient;
use App\Infrastructure\TelegramBotClient;
use App\Infrastructure\TelegramRoutes;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../../vendor/autoload.php';
Config::load(__DIR__ . '/../../.env');

$options = getopt('', ['post:', 'week:', 'send']);
$tz = new DateTimeZone('Asia/Ho_Chi_Minh');
$week = $options['week'] ?? (new DateTimeImmutable('monday this week', $tz))->format('Y-m-d');
$date = is_string($week) ? DateTimeImmutable::createFromFormat('!Y-m-d', $week, $tz) : false;
$post = AfishaStore::postUrl($options['post'] ?? null);
if (!$date || $week !== $date->format('Y-m-d') || $date->format('N') !== '1' || $post === '') {
    fwrite(STDERR, "Use --post=https://t.me/.../... [--week=YYYY-MM-DD] [--send]\n");
    exit(2);
}

$days = (new AfishaStore())->week($week)['days'] ?? [];
$days = array_filter($days, static fn (array $day): bool => ($day['post'] ?? '') === $post);
if ($days === [] || AfishaFilmSearch::films($days) === []) {
    fwrite(STDERR, "No named films from the specified announcement.\n");
    exit(3);
}
if (!array_key_exists('send', $options)) {
    echo AfishaFilmSearch::report($days), "\n";
    exit(0);
}

$target = (new TelegramRoutes(Database::getInstance()))->target('afisha_film_search');
if ($target === null) {
    fwrite(STDERR, "Film search Telegram route not enabled.\n");
    exit(4);
}
$bot = new TelegramBotClient(Config::require('TELEGRAM_BOT_TOKEN'), new HttpClient(timeoutSeconds: 10), $target['chat']);
$id = $bot->sendMessageGetId(AfishaFilmSearch::report($days), $target['thread']);
if ($id === null || $id < 1) {
    fwrite(STDERR, "No Telegram receipt. Check the topic before retrying.\n");
    exit(5);
}
echo "Telegram message ID ", $id, "\n";
