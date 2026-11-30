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
    <a class="btn" id="go" href="<?= $esc($h['intent']) ?>">Открыть <?= $esc($h['name']) ?></a>
    <p class="note" id="hint"><?= $h['autofill']
        ? 'Сумма, счёт и назначение подставятся в приложении — останется подтвердить перевод.'
        : 'Приложение откроется — переведите по реквизитам ниже, назначение обязательно.' ?></p>
    <div class="card">
        <div class="row"><div class="v"><small>Назначение</small><b><?= $esc($h['reference']) ?></b></div><button type="button" data-copy="<?= $esc($h['reference']) ?>">Копировать</button></div>
        <div class="row"><div class="v"><small>Счёт · <?= $esc($h['account_name']) ?></small><b><?= $esc($h['account']) ?></b></div><button type="button" data-copy="<?= $esc($h['account']) ?>">Копировать</button></div>
        <div class="row"><div class="v"><small>Сумма</small><b><?= $esc((string)$h['amount_vnd']) ?></b></div><button type="button" data-copy="<?= $esc((string)$h['amount_vnd']) ?>">Копировать</button></div>
    </div>
    <a class="btn ghost" href="https://t.me/<?= $esc($bot) ?>">Вернуться в Telegram</a>
    <p class="note">После перевода заказ сам перейдёт в «Оплачен» в Telegram.</p>
    <script>
    (function () {
        var go = document.getElementById('go');
        // Hand over at once; some browsers only allow it after a tap — then the button does it.
        if (/Android/i.test(navigator.userAgent)) { setTimeout(function () { location.href = go.href; }, 60); }
        else { go.href = <?= json_encode($h['https'], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>; }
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
