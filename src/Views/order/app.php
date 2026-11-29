<?php
/**
 * Telegram Mini App shell for /order.
 *
 * @var array    $settings  OrderAppConfig::frontend()
 * @var callable $version   asset path → mtime string (cache busting)
 */
$esc = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$boot = json_encode(['settings' => $settings], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?><!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, viewport-fit=cover">
    <meta name="format-detection" content="telephone=no">
    <meta name="robots" content="noindex">
    <meta name="color-scheme" content="dark light">
    <title>Veranda — заказ</title>
    <link rel="icon" type="image/svg+xml" href="/links/favicon.svg">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=swap">
    <link rel="stylesheet" href="/order/assets/css/order.css?v=<?= $esc($version('css/order.css')) ?>">
    <script src="https://telegram.org/js/telegram-web-app.js"></script>
    <script>window.__ORDER__ = <?= $boot ?>;</script>
</head>
<body>
    <div class="shell">
        <div class="app" id="app">
            <button class="dev-back" id="backBtn" type="button" hidden>‹</button>
            <main class="view" id="screen" aria-live="polite"></main>
            <div class="scrim" id="scrim" hidden></div>
            <div class="toast" id="toast" role="status" hidden></div>
        </div>
        <button class="main-btn" id="mainBtn" type="button" hidden></button>
        <nav class="tabs" id="tabs" role="tablist" hidden></nav>
    </div>
    <script type="module" src="/order/assets/js/app.js?v=<?= $esc($version('js/app.js')) ?>"></script>
</body>
</html>
