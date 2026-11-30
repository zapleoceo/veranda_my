<?php
/**
 * /order/bank — hands a VietQR transfer to one banking app on Android.
 * Opened by the Mini App in the phone's browser; fires the app intent at
 * once, with a big button for browsers that want a tap.
 *
 * @var ?array  $h    GuestPaymentService::handoff()
 * @var string  $bot  bot username, to go back to Telegram
 * @var string  $step 'pay' | 'open'
 */
$esc = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$money = static fn(int $v) => number_format($v, 0, '.', ' ') . ' ₫';
?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="color-scheme" content="dark">
<title><?= $h ? 'Оплата в ' . $esc($h['name']) : 'Veranda — оплата' ?></title>
<style>
:root { --bg: #0f1115; --surface: #181b22; --border: #262a33; --text: #f2f2f2; --muted: #9aa0aa; --accent: #d39a4f; --ok: #4fb286; }
* { box-sizing: border-box; }
body { margin: 0; background: var(--bg); color: var(--text); font: 15px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
main { max-width: 460px; margin: 0 auto; padding: 28px 16px 40px; display: grid; gap: 16px; }
h1 { font-size: 22px; margin: 0; }
.muted { color: var(--muted); font-size: 13px; }
.sum { font-size: 34px; font-weight: 800; letter-spacing: -.02em; }
.btn { display: block; text-align: center; text-decoration: none; border: 0; border-radius: 16px; padding: 16px; font-size: 17px; font-weight: 800; background: var(--accent); color: #1b1208; }
.btn.ghost { background: transparent; color: var(--text); border: 1px solid var(--border); font-weight: 700; font-size: 15px; padding: 13px; }
.card { background: var(--surface); border: 1px solid var(--border); border-radius: 16px; padding: 4px 14px; }
.row { display: flex; align-items: center; gap: 10px; padding: 11px 0; border-bottom: 1px solid var(--border); }
.row:last-child { border-bottom: 0; }
.row .v { flex: 1; min-width: 0; }
.row small { display: block; color: var(--muted); font-size: 12px; }
.row b { font-variant-numeric: tabular-nums; word-break: break-all; }
.row button { border: 1px solid var(--border); background: transparent; color: var(--accent); border-radius: 10px; padding: 7px 10px; font-weight: 700; font-size: 13px; }
.note { font-size: 13px; color: var(--muted); margin: 0; }
.ok { color: var(--ok); }
.qr { display: grid; justify-items: center; gap: 12px; background: var(--surface); border: 1px solid var(--border); border-radius: 18px; padding: 16px; }
.qr img { background: #fff; border-radius: 14px; padding: 6px; box-shadow: 0 0 0 3px var(--accent); }
.qr .btn { width: 100%; }
.steps { margin: 0; padding-left: 20px; color: var(--muted); font-size: 13.5px; display: grid; gap: 4px; }
</style>
</head>
<body>
<main>
<?php if ($h === null): ?>
    <h1>Ссылка устарела</h1>
    <p class="note">Вернитесь в Telegram и откройте оплату заказа ещё раз.</p>
    <a class="btn" href="https://t.me/<?= $esc($bot) ?>">Вернуться в Telegram</a>
<?php else: ?>
    <div>
        <div class="muted">Veranda · <?= $esc($h['reference']) ?></div>
        <div class="sum"><?= $esc($money((int)$h['amount_vnd'])) ?></div>
    </div>
    <?php if (!$h['manual']): ?>
        <a class="btn" id="go" href="<?= $esc($h['intent']) ?>">Открыть <?= $esc($h['name']) ?></a>
        <p class="note">Если приложение не откроется — ниже QR: сохраните его и отсканируйте в приложении банка.</p>
    <?php else: ?>
        <p class="note"><b style="color:var(--text)"><?= $esc($h['name']) ?> не открылся по ссылке.</b> Так бывает у некоторых банков — оплатите по QR:</p>
    <?php endif; ?>
    <div class="qr">
        <img src="<?= $esc($h['qr']) ?>" alt="QR для оплаты" width="220" height="220">
        <a class="btn" href="<?= $esc($h['qr']) ?>&amp;dl=1" download="veranda-<?= $esc($h['reference']) ?>.png">Сохранить QR в галерею</a>
        <ol class="steps">
            <li>Откройте приложение банка → «Сканировать QR».</li>
            <li>Выберите фото из галереи — сумма, счёт и назначение заполнятся сами.</li>
            <li>Подтвердите перевод.</li>
        </ol>
    </div>
    <?php if ($h['manual']): ?>
        <a class="btn ghost" href="<?= $esc($h['intent']) ?>">Попробовать открыть <?= $esc($h['name']) ?></a>
    <?php endif; ?>
    <div class="card">
        <div class="row"><div class="v"><small>Назначение — обязательно</small><b><?= $esc($h['reference']) ?></b></div><button type="button" data-copy="<?= $esc($h['reference']) ?>">Копировать</button></div>
        <div class="row"><div class="v"><small>Счёт · <?= $esc($h['account_name']) ?></small><b><?= $esc($h['account']) ?></b></div><button type="button" data-copy="<?= $esc($h['account']) ?>">Копировать</button></div>
        <div class="row"><div class="v"><small>Сумма</small><b><?= $esc((string)$h['amount_vnd']) ?></b></div><button type="button" data-copy="<?= $esc((string)$h['amount_vnd']) ?>">Копировать</button></div>
    </div>
    <a class="btn ghost" href="https://t.me/<?= $esc($bot) ?>">Вернуться в Telegram</a>
    <p class="note">После перевода заказ сам перейдёт в «Оплачен» в Telegram.</p>
    <script>
    (function () {
        var go = document.getElementById('go');
        // Try the app once on arrival (Android); if it can't open, the page
        // reloads as «manual» with the QR — never Google Play.
        if (go && /Android/i.test(navigator.userAgent)) { setTimeout(function () { location.href = go.href; }, 60); }
        document.addEventListener('click', function (e) {
            var b = e.target.closest('[data-copy]');
            if (!b) return;
            var done = function () { b.textContent = 'Скопировано'; b.classList.add('ok'); };
            var sel = function () { var r = document.createRange(); r.selectNodeContents(b.parentNode.querySelector('b')); var s = getSelection(); s.removeAllRanges(); s.addRange(r); };
            if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(b.dataset.copy).then(done, sel); else sel();
        });
    })();
    </script>
<?php endif; ?>
</main>
</body>
</html>
