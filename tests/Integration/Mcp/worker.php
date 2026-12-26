<?php

declare(strict_types=1);

// Отдельный процесс для проверки гонок: php worker.php <команда> <аргумент> <время старта>

use App\Infrastructure\Database;
use App\Mcp\Repositories\OAuthRepository;
use App\Mcp\Repositories\TokenRepository;

require dirname(__DIR__, 2) . '/bootstrap.php';
[, $command, $argument, $startAt] = $argv;
$db = Database::getInstance();
time_sleep_until((float) $startAt);

if ($command === 'consume') {
    echo (new OAuthRepository($db))->consumeCode($argument) === null ? 'no' : 'yes';
} elseif ($command === 'find') {
    // Читает токен, пока основной процесс подменяет запись сотрудника.
    $tokens = new TokenRepository($db);
    for ($until = microtime(true) + 0.6; microtime(true) < $until;) {
        echo $tokens->find($argument)['permissions_json'] ?? 'none', "\n";
    }
} elseif ($command === 'issue') {
    // Выдаёт токены, пока основной процесс удаляет и заново добавляет сотрудника.
    $tokens = new TokenRepository($db);
    for ($i = 0; $i < 60; $i++) {
        $token = $tokens->issue($argument, 'гонка');
        if ($token !== null) echo $token, "\n";
    }
} elseif ($command === 'staff-retry') {
    echo (new \App\Mcp\Repositories\OrderRequestRepository($db))->claim(1, $argument, hash('sha256', 'retry-cart')) === null ? 'yes' : 'no';
} elseif ($command === 'staff-lookup') {
    try {
        (new \App\Mcp\Services\StaffOrderContext($db))->reserveGuestLookup((int)$argument);
        echo 'yes';
    } catch (\App\Mcp\Domain\ToolError) {
        echo 'no';
    }
}
