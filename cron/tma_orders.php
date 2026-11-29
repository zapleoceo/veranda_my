<?php

declare(strict_types=1);

// Mini App (/order) background loop, every minute (cron/crontab.txt):
//   1. pull fresh bank transfers from SePay while QR orders wait for money;
//   2. mark the ones whose transfer arrived as paid (bot tells guest + staff);
//   3. refresh active orders from Poster and tell guests about new stages
//      (accepted / cooking / ready / closed) even with the Mini App closed.
// Console only.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Forbidden: console only.\n");
}

require_once __DIR__ . '/../vendor/autoload.php';

use App\Delivery\Contracts\GuestOrderRepositoryInterface;
use App\Delivery\Services\GuestPaymentService;
use App\Delivery\Services\OrderTrackingService;
use App\Delivery\Services\StageNotifier;
use App\Infrastructure\Config;
use App\Infrastructure\Logger;
use App\Payday3\Contracts\SepaySyncServiceInterface;
use App\Payday3\Domain\DateRange;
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
$payments = $c->get(GuestPaymentService::class);
$tracking = $c->get(OrderTrackingService::class);
$notifier = $c->get(StageNotifier::class);
$now      = new DateTimeImmutable('now');

// 1–2. Payments
$waiting = $orders->awaitingPayment($now->modify('-2 days'));
if ($waiting) {
    if (trim(Config::get('SEPAY_API_TOKEN')) !== '') {
        try {
            $today = $now->format('Y-m-d');
            $c->get(SepaySyncServiceInterface::class)->sync(DateRange::of($now->modify('-1 day')->format('Y-m-d'), $today));
        } catch (Throwable $e) {
            $log('sepay sync failed: ' . $e->getMessage());
        }
    }
    foreach ($payments->reconcile($now, $waiting) as $paid) {
        $notifier->paid($paid);
        $log("order {$paid->id} paid");
    }
}

// 3. Stages
$n = 0;
foreach ($orders->active($now->modify('-2 days')) as $order) {
    $order = $tracking->refresh($order, $now);
    [$stage, $progress, $load] = $tracking->evaluate($order, $now);
    $notifier->stageReached($order, $stage, $progress, $now, $load);
    $notifier->unpaidReminder($orders->find($order->id) ?? $order, $stage, $now);
    $n++;
}
if ($n > 0 || $waiting) {
    $log(sprintf('active=%d waiting_payment=%d', $n, count($waiting)));
}
