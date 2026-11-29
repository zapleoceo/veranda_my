<?php
/**
 * @var \App\OnlineOrder\Domain\PaymentAccount $account
 * @var string $origin  db|env|none
 * @var ?array $change
 * @var array  $banks
 * @var array  $form
 * @var string $csrf
 */
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$originLabel = [
    'db'   => ['Сохранён здесь', '#059669'],
    'env'  => ['Из .env (ещё не сохранён здесь)', '#d97706'],
    'none' => ['Не задан — оплата QR выключена', '#dc2626'],
][$origin] ?? ['—', '#6b7280'];
$preview = $account->isComplete()
    ? 'https://img.vietqr.io/image/' . rawurlencode($account->bankBin) . '-' . rawurlencode($account->accountNo)
      . '-compact2.png?amount=10000&addInfo=TEST&accountName=' . rawurlencode($account->accountName)
    : '';
?>
<div class="card" style="max-width:760px">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:1rem;flex-wrap:wrap;margin-bottom:1rem">
        <div>
            <h2 style="margin-bottom:.25rem">Счёт для предоплаты по QR</h2>
            <p style="color:#6b7280;font-size:.8rem;margin:0">Куда гости переводят деньги: Telegram Mini App (/order) и сайт (/onlineorder).</p>
        </div>
        <div style="text-align:right;font-size:.8rem;color:#6b7280">
            <div style="color:<?= $originLabel[1] ?>;font-weight:700"><?= $h($originLabel[0]) ?></div>
            <?php if ($change): ?>
                <div>Изменён <?= $h($change['at']) ?><?= $change['by'] !== '' ? ' · ' . $h($change['by']) : '' ?></div>
            <?php endif; ?>
        </div>
    </div>

    <div style="display:flex;gap:1.5rem;flex-wrap:wrap;align-items:flex-start">
        <form method="POST" style="flex:1 1 320px">
            <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
            <div style="margin-bottom:.75rem">
                <label for="bank_bin">Банк</label>
                <select id="bank_bin" name="bank_bin" required>
                    <option value="">— выберите —</option>
                    <?php foreach ($banks as $bin => [$code, $name]): ?>
                        <option value="<?= $h($bin) ?>" <?= (string)$bin === $form['bin'] ? 'selected' : '' ?>><?= $h($name) ?> · <?= $h($bin) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="margin-bottom:.75rem">
                <label for="account_no">Номер счёта</label>
                <input id="account_no" name="account_no" value="<?= $h($form['acc']) ?>" required
                       autocomplete="off" spellcheck="false" style="font-family:ui-monospace,monospace" placeholder="96247VQ9UU">
            </div>
            <div style="margin-bottom:1rem">
                <label for="account_name">Имя владельца (как в банке, латиницей)</label>
                <input id="account_name" name="account_name" value="<?= $h($form['name']) ?>"
                       autocomplete="off" style="text-transform:uppercase" placeholder="NGUYEN VAN A">
            </div>
            <button type="submit" class="btn btn-primary"
                    onclick="return confirm('Новые QR-коды поведут на этот счёт. Сохранить?')">Сохранить</button>
        </form>

        <div style="flex:0 0 220px;text-align:center">
            <?php if ($preview !== ''): ?>
                <img src="<?= $h($preview) ?>" alt="Проверочный QR" width="220" style="border-radius:8px;border:1px solid #e5e7eb">
                <div style="font-size:.75rem;color:#6b7280;margin-top:.35rem">Проверочный QR на 10 000 ₫. Отсканируйте банком — имя получателя должно совпасть.</div>
            <?php else: ?>
                <div style="font-size:.8rem;color:#6b7280;padding:2rem 0">QR появится после сохранения счёта</div>
            <?php endif; ?>
        </div>
    </div>

    <div style="margin-top:1.25rem;padding:.75rem 1rem;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;font-size:.8rem;color:#92400e">
        Заказ из Mini App уходит в ресторан только после того, как SePay увидит перевод на этот счёт (сейчас BIDV VA 96247VQ9UU).
        Если поставить счёт, которого нет в SePay, оплаты не подтвердятся и заказы не дойдут до кассы.
        Уже выданные QR не меняются: гость, открывший оплату до сохранения, видит старый счёт.
    </div>
</div>

<?php /** @var array $staff enabled, chat, thread, title, input */ ?>
<div class="card" style="max-width:760px;margin-top:1.25rem">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:1rem;flex-wrap:wrap;margin-bottom:1rem">
        <div>
            <h2 style="margin-bottom:.25rem">Уведомления персоналу</h2>
            <p style="color:#6b7280;font-size:.8rem;margin:0">Сообщение об оплаченном заказе из Telegram Mini App. Заказ приходит в Poster только после оплаты.</p>
        </div>
        <div style="text-align:right;font-size:.8rem;font-weight:700;color:<?= $staff['enabled'] ? '#059669' : '#6b7280' ?>">
            <?= $staff['enabled'] ? 'Включены' : 'Выключены' ?>
            <?php if ($staff['title'] !== ''): ?>
                <div style="font-weight:400;color:#6b7280">«<?= $h($staff['title']) ?>»<?= $staff['thread'] ? ' · тема #' . (int)$staff['thread'] : '' ?></div>
            <?php endif; ?>
        </div>
    </div>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
        <input type="hidden" name="form" value="staff">
        <div style="margin-bottom:.75rem">
            <label for="target">Группа и тема</label>
            <input id="target" name="target" value="<?= $h($staff['input']) ?>" autocomplete="off" spellcheck="false"
                   style="font-family:ui-monospace,monospace" placeholder="https://t.me/c/3889942420/5279/5283">
            <div style="font-size:.75rem;color:#6b7280;margin-top:.3rem">В нужной теме группы: меню сообщения → «Копировать ссылку», вставьте сюда. Бот @VerandamyBot должен быть в группе.</div>
        </div>
        <label style="display:flex;align-items:center;gap:.4rem;font-weight:400;font-size:.875rem;cursor:pointer;margin-bottom:.5rem">
            <input type="checkbox" name="enabled" value="1" <?= $staff['enabled'] ? 'checked' : '' ?>> Присылать уведомления
        </label>
        <label style="display:flex;align-items:center;gap:.4rem;font-weight:400;font-size:.875rem;cursor:pointer;margin-bottom:1rem">
            <input type="checkbox" name="test" value="1"> Отправить тестовое сообщение после сохранения
        </label>
        <button type="submit" class="btn btn-primary">Сохранить</button>
    </form>
</div>
