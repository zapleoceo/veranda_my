<?php

declare(strict_types=1);

// Mini App (/order) background loop, every minute (cron/crontab.txt):
//   1. pull fresh bank transfers from SePay while QR orders wait for money;
//   2. mark the ones whose transfer arrived as paid (bot tells guest + staff);
//   3. refresh active orders from Poster and tell guests about new stages
//      (accepted / cooking / ready / closed) even with the Mini App closed;
//   4. order intake on/off and the status message in the staff group;
//   5. dishes whose «Не готовим» stop ended go back on the Poster register.
// Console only.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Forbidden: console only.\n");
}

require_once __DIR__ . '/../vendor/autoload.php';

use App\Delivery\Contracts\GuestOrderRepositoryInterface;
use App\Delivery\Services\PaymentConfirmationService;
use App\Delivery\Services\OrderTrackingService;
use App\Delivery\Services\StageNotifier;
use App\Infrastructure\Config;
use App\Infrastructure\Logger;
use DI\ContainerBuilder;

Config::load(__DIR__ . '/../.env');
Logger::init(Config::get('LOG_LEVEL', 'info'));
date_default_timezone_set(Config::get('APP_TIMEZONE', 'Asia/Ho_Chi_Minh'));

$log = static fn(string $m) => fwrite(STDOUT, '[' . date('c') . '] ' . $m . PHP_EOL);

// One run at a time: a slow Poster must not stack overlapping runs.
$lock = fopen(Config::privateDir('cache') . '/tma_orders.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$builder = new ContainerBuilder();
$builder->addDefinitions(require __DIR__ . '/../src/Bootstrap/container.php');
$c = $builder->build();

$orders   = $c->get(GuestOrderRepositoryInterface::class);
$tracking = $c->get(OrderTrackingService::class);
$notifier = $c->get(StageNotifier::class);
$now      = new DateTimeImmutable('now');

// 1–2. Prepaid orders: pull SePay, mark paid, hand paid ones to Poster,
// drop the ones not paid in time.
$pay = $c->get(PaymentConfirmationService::class)->runCron($now);
$waiting = array_filter($pay);
if ($waiting) {
    $log(sprintf('paid=%d submitted=%d expired=%d', $pay['paid'], $pay['submitted'], $pay['expired']));
}

// 3. Stages
$n = 0;
foreach ($orders->active($now->modify('-2 days')) as $order) {
    $order = $tracking->refresh($order, $now);
    [$stage, $progress, $load] = $tracking->evaluate($order, $now);
    $notifier->stageReached($order, $stage, $progress, $now, $load);
    $n++;
}
if ($n > 0 || $waiting) {
    $log(sprintf('active=%d waiting_payment=%d', $n, $pay['paid']));
}

// 4. Order intake: open cash shift + from 10:00 + no staff pause. A change
// posts a new status message in the staff group; otherwise it is refreshed
// (countdown, missed guests). The Poster shift is asked at most every 5 min.
try {
    $c->get(\App\Delivery\Services\OrderIntake::class)->tick();
} catch (\Throwable $e) {
    $log('intake tick failed: ' . $e->getMessage());
}

// 5. «Не готовим» stops whose time ran out: show the dish on the Poster
// register again (retried every minute until Poster confirms).
try {
    $back = $c->get(\App\Delivery\Services\DishStopService::class)->restoreDue();
    if ($back['restored'] || $back['failed']) {
        $log(sprintf('dish stops: restored=%d failed=%d', $back['restored'], $back['failed']));
    }
} catch (\Throwable $e) {
    $log('dish stops restore failed: ' . $e->getMessage());
}
