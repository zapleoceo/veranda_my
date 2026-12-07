<?php
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$targetText = static fn(?array $r) => $r === null || $r['chat'] === '' ? '' : $r['chat'] . ($r['thread'] ? '/' . $r['thread'] : '');
?>
<div class="card" style="max-width:900px">
    <h2 style="margin-bottom:.25rem">Куда что отправлять</h2>
    <p style="color:#6b7280;font-size:.8rem;margin:0 0 1rem">
        Вставьте ссылку на любое сообщение в нужной ветке группы (ПКМ → «Копировать ссылку», вида t.me/c/3889942420/5279/5283) или ID чата.
        Бот @VerandamyBot должен быть в этой группе.
    </p>
    <?php foreach ($routeDefs as $key => $def): $r = $routes[$key] ?? null; ?>
    <form method="POST" style="border-top:1px solid #e5e7eb;padding:.9rem 0">
        <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
        <input type="hidden" name="route" value="<?= $h($key) ?>">
        <div style="display:flex;justify-content:space-between;gap:1rem;flex-wrap:wrap;margin-bottom:.5rem">
            <div>
                <b><?= $h($def['title']) ?></b>
                <div style="font-size:.78rem;color:#6b7280"><?= $h($def['what']) ?> · <?= $h($def['when']) ?></div>
            </div>
            <div style="font-size:.8rem;text-align:right">
                <?php if ($r === null): ?>
                    <span style="color:#dc2626">недоступно</span>
                <?php elseif (!$r['enabled']): ?>
                    <span style="color:#d97706;font-weight:700">выключено</span>
                <?php else: ?>
                    Сейчас: <b><?= $h($r['title'] !== '' ? $r['title'] : ($r['chat'] ?: 'не задано')) ?></b><?= $r['thread'] ? ', ветка ' . (int) $r['thread'] : '' ?>
                <?php endif; ?>
            </div>
        </div>
        <div style="display:grid;grid-template-columns:2fr <?= $def['mention'] ? '1fr ' : '' ?>auto;gap:.5rem;align-items:end">
            <div>
                <label>Куда</label>
                <input name="target" value="<?= $h($targetText($r)) ?>" placeholder="https://t.me/c/…/…/…" spellcheck="false">
            </div>
            <?php if ($def['mention']): ?>
            <div>
                <label>Кого отметить, если в афише кино</label>
                <input name="mention" value="<?= $h($r['mention'] ?? '') ?>" placeholder="@username" spellcheck="false">
            </div>
            <?php endif; ?>
            <div style="display:flex;gap:.75rem;align-items:center;flex-wrap:wrap">
                <label style="display:flex;align-items:center;gap:.3rem;font-weight:400;font-size:.85rem;margin:0">
                    <input type="checkbox" name="enabled" value="1" <?= ($r['enabled'] ?? true) ? 'checked' : '' ?>> вкл
                </label>
                <label style="display:flex;align-items:center;gap:.3rem;font-weight:400;font-size:.85rem;margin:0">
                    <input type="checkbox" name="test" value="1"> тест
                </label>
                <button type="submit" name="save_route" value="1" class="btn btn-primary">Сохранить</button>
            </div>
        </div>
    </form>
    <?php endforeach; ?>
    <?php if (!empty($routes['afisha_film_search']['chat']) && !empty($routes['afisha_film_search']['thread']) && !empty($routes['afisha_film_search']['enabled'])): ?>
    <form method="POST" style="border-top:1px solid #e5e7eb;padding:.9rem 0">
        <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
        <label for="afisha_post">Исходный анонс для разового поиска</label>
        <input id="afisha_post" name="afisha_post" type="url" placeholder="https://t.me/…" maxlength="180" required>
        <button type="submit" name="run_film_search" value="1" class="btn">Найти и отправить подборку</button>
    </form>
    <?php endif; ?>
</div>

<div class="card" style="max-width:900px">
    <h2 style="margin-bottom:.25rem">Все уведомления</h2>
    <p style="color:#6b7280;font-size:.8rem;margin:0 0 .75rem">Что и куда шлют боты и где это меняется.</p>
    <div style="overflow-x:auto">
    <table style="width:100%;border-collapse:collapse;font-size:.8rem">
        <thead><tr style="text-align:left;color:#6b7280">
            <th style="padding:.35rem .4rem">Сообщение</th><th style="padding:.35rem .4rem">Бот</th><th style="padding:.35rem .4rem">Куда</th><th style="padding:.35rem .4rem">Где настраивается</th>
        </tr></thead>
        <tbody>
        <?php foreach ($overview as $g): ?>
            <tr><td colspan="4" style="padding:.6rem .4rem .2rem;font-weight:700;border-top:1px solid #e5e7eb"><?= $h($g['group']) ?></td></tr>
            <?php foreach ($g['rows'] as $row): ?>
            <tr>
                <td style="padding:.3rem .4rem"><?= $h($row['msg']) ?></td>
                <td style="padding:.3rem .4rem;white-space:nowrap"><?= $h($row['bot']) ?></td>
                <td style="padding:.3rem .4rem"><?= $h($row['to']) ?></td>
                <td style="padding:.3rem .4rem"><?php
                    $w = (string) $row['where'];
                    echo str_starts_with($w, '/') ? '<a href="' . $h(strtok($w, ' ')) . '">' . $h($w) . '</a>' : $h($w);
                ?></td>
            </tr>
            <?php endforeach; ?>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<div class="card" style="max-width:700px">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:1rem;flex-wrap:wrap;margin-bottom:1rem">
        <div>
            <h2 style="margin-bottom:.25rem">Telegram алерты</h2>
            <p style="color:#6b7280;font-size:.8rem;margin:0">Уведомления по просроченным блюдам из Kitchen Online.</p>
        </div>
        <div style="text-align:right;font-size:.8rem;color:#6b7280">
            <div>Последний запуск: <b><?= htmlspecialchars($telegramMeta['telegram_last_run_at'] ?: '—') ?></b></div>
            <?php if (!empty($telegramMeta['telegram_last_run_error'])): ?>
                <div style="color:#dc2626;font-weight:700">Ошибка: <?= htmlspecialchars($telegramMeta['telegram_last_run_error']) ?></div>
            <?php elseif (!empty($telegramMeta['telegram_last_run_result'])): ?>
                <div><?= htmlspecialchars($telegramMeta['telegram_last_run_result']) ?></div>
            <?php endif; ?>
        </div>
    </div>

    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:.75rem;margin-bottom:1rem">
            <div>
                <label>Тайминг (низкая нагрузка), мин</label>
                <input type="number" name="alert_timing_low_load" value="<?= $settings['alert_timing_low_load'] ?>" required>
            </div>
            <div>
                <label>Порог чеков</label>
                <input type="number" name="alert_load_threshold" value="<?= $settings['alert_load_threshold'] ?>" required>
            </div>
            <div>
                <label>Тайминг (высокая нагрузка), мин</label>
                <input type="number" name="alert_timing_high_load" value="<?= $settings['alert_timing_high_load'] ?>" required>
            </div>
        </div>
        <div style="display:flex;gap:1rem;align-items:center;flex-wrap:wrap">
            <label style="display:flex;align-items:center;gap:.4rem;font-weight:400;font-size:.875rem;cursor:pointer">
                <input type="hidden" name="exclude_partners_from_load" value="0">
                <input type="checkbox" name="exclude_partners_from_load" value="1" <?= !empty($settings['exclude_partners_from_load']) ? 'checked' : '' ?>>
                Не учитывать стол Partners в нагрузке
            </label>
            <button type="submit" name="save_settings" class="btn btn-primary">Сохранить</button>
        </div>
    </form>
</div>

<div class="card" style="max-width:700px">
    <h2>Тест отправки в группу алертов</h2>
    <div style="display:flex;gap:.5rem;align-items:flex-end">
        <div style="flex:1">
            <label>Текст сообщения</label>
            <input type="text" id="testText" value="Тест: статус проверки">
        </div>
        <button class="btn btn-primary" onclick="sendTest()">Отправить</button>
    </div>
    <div id="testResult" style="margin-top:.5rem;font-size:.8rem"></div>
</div>

<div class="card" style="max-width:700px">
    <details>
        <summary style="cursor:pointer;font-weight:600;font-size:.875rem">Логика работы алертов</summary>
        <div style="margin-top:.75rem;font-size:.8rem;color:#4b5563;line-height:1.6">
            <p><b>Кандидаты</b>: позиции, у которых ticket_sent_at старше лимита, чек открыт, позиция не удалена и не в "Игнор".</p>
            <p><b>Один алерт = один чек</b>: если несколько просроченных блюд — всё в одном сообщении.</p>
            <p><b>Обновление</b>: бот редактирует сообщение при изменениях; удаляет когда блюда готовы.</p>
            <p><b>Принято</b>: кнопка ставит игнор по конкретному блюду (право: "Игнор + ✅ Принято").</p>
        </div>
    </details>
</div>

<script>
async function sendTest() {
    const text = document.getElementById('testText').value;
    const res  = document.getElementById('testResult');
    res.textContent = 'Отправляем...';
    try {
        const r = await fetch('?ajax=telegram_test', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'text=' + encodeURIComponent(text) + '&csrf_token=' + encodeURIComponent(<?= json_encode($csrf) ?>),
        });
        const d = await r.json();
        res.textContent = d.ok ? '✅ Отправлено' : '❌ ' + d.error;
        res.style.color = d.ok ? '#065f46' : '#991b1b';
    } catch(e) {
        res.textContent = '❌ ' + e.message;
        res.style.color = '#991b1b';
    }
}
</script>
