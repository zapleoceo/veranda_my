<?php
/**
 * @var ?string $newToken
 * @var string $csrfToken
 * @var string $endpoint
 * @var string $email
 * @var bool $isAdmin
 * @var list<array> $tokens
 * @var list<\App\Mcp\Domain\Tool> $tools
 */
$h = static fn (?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES);
$when = static fn (?string $s): string => $s ? date('d.m.Y H:i', (int) strtotime($s)) : '—';
?>
<style>
.mcp p,.mcp li{font-size:.85rem;line-height:1.55;color:var(--text)}
.mcp p{margin-bottom:.7rem}
.mcp ol{padding-left:1.2rem;margin-bottom:.7rem}
.mcp .muted{color:var(--muted)}
.mcp pre{background:#0d0f1a;border:1px solid var(--border);border-radius:5px;padding:.7rem;font-size:.78rem;white-space:pre-wrap;overflow-wrap:anywhere;margin-bottom:.7rem}
.mcp .scroll{overflow-x:auto}
.mcp form.line{display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap}
</style>
<div class="mcp">

<?php if ($newToken !== null): ?>
<div class="card" style="border-color:var(--accent)">
    <h2>Новый токен</h2>
    <p>Скопируйте его сейчас: больше он не покажется. Никому не пересылайте, он даёт ваш доступ.</p>
    <pre id="mcpToken"><?= $h($newToken) ?></pre>
    <p>Команда для Claude Code:</p>
    <pre>claude mcp add --transport http veranda <?= $h($endpoint) ?> --header "Authorization: Bearer <?= $h($newToken) ?>"</pre>
</div>
<?php endif; ?>

<div class="card">
    <h2>Claude в браузере и на телефоне</h2>
    <ol>
        <li>В Claude откройте настройки → Connectors → Add custom connector.</li>
        <li>Вставьте адрес <code><?= $h($endpoint) ?></code> и сохраните.</li>
        <li>Нажмите Connect, войдите своей почтой и подтвердите подключение.</li>
    </ol>
    <p class="muted">Токен для этого создавать не нужно.</p>
</div>

<div class="card">
    <h2>Claude Code и другие программы</h2>
    <form method="POST" class="line">
        <input type="hidden" name="csrf" value="<?= $h($csrfToken) ?>">
        <div style="flex:1;min-width:200px"><label>Где будет использоваться</label><input type="text" name="name" maxlength="100" placeholder="Например, рабочий ноутбук"></div>
        <button type="submit" name="create" value="1" class="btn btn-primary">Создать токен</button>
    </form>
</div>

<div class="card">
    <h2><?= $isAdmin ? 'Подключения всех сотрудников' : 'Мои подключения' ?></h2>
    <div class="scroll"><table>
        <thead><tr><?php if ($isAdmin): ?><th>Сотрудник</th><?php endif; ?><th>Название</th><th>Создан</th><th>Последний запрос</th><th>Режим</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($tokens as $t): ?>
            <tr>
                <?php if ($isAdmin): ?><td><?= $h((string) $t['user_email']) ?></td><?php endif; ?>
                <td><?= $h((string) $t['name']) ?></td>
                <td><?= $when($t['created_at']) ?></td>
                <td><?= $when($t['last_used_at']) ?></td>
                <td>
                    <?= !empty($t['write_enabled']) ? 'Чтение и запись' : 'Чтение' ?>
                    <?php if ((string) $t['user_email'] === $email): ?>
                        <form method="POST">
                            <input type="hidden" name="csrf" value="<?= $h($csrfToken) ?>">
                            <input type="hidden" name="write_enabled" value="<?= empty($t['write_enabled']) ? '1' : '0' ?>">
                            <button type="submit" name="write_token" value="<?= (int) $t['id'] ?>" class="btn btn-sm">
                                <?= empty($t['write_enabled']) ? 'Разрешить запись' : 'Отключить запись' ?>
                            </button>
                        </form>
                    <?php endif; ?>
                </td>
                <td><form method="POST" onsubmit="return confirm('Отключить? Программа сразу потеряет доступ.')">
                    <input type="hidden" name="csrf" value="<?= $h($csrfToken) ?>">
                    <button type="submit" name="revoke" value="<?= (int) $t['id'] ?>" class="btn btn-sm btn-danger">Отключить</button>
                </form></td>
            </tr>
        <?php endforeach; ?>
        <?php if ($tokens === []): ?><tr><td colspan="6" style="text-align:center;color:var(--muted)">Подключений пока нет</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</div>

<div class="card">
    <h2>Что доступно вам</h2>
    <p class="muted">Список зависит от ваших прав на сайте. Режим записи включается один раз на собственном подключении; разрешения разделов продолжают действовать. Если права изменились, переподключите Veranda в Claude, чтобы обновить список.</p>
    <?php if ($tools === []): ?><p>Пока ничего: нужных прав нет.</p><?php else: ?>
    <ul style="padding-left:1.2rem"><?php foreach ($tools as $tool): ?><li><?= $h($tool->title) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>
</div>

</div>
