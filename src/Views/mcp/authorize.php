<?php /** @var array $view */ $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES); ?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Подключение к Veranda</title>
<style>
*{box-sizing:border-box;margin:0}
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;background:#0f1117;color:#e2e8f0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1rem}
main{background:#1a1d27;border:1px solid #2a2d3a;border-radius:10px;padding:1.75rem;max-width:440px;width:100%;line-height:1.5}
h1{font-size:1.15rem;margin-bottom:.9rem;overflow-wrap:anywhere}
p{font-size:.92rem;margin-bottom:.8rem;overflow-wrap:anywhere}
.muted{color:#9ca3af}
.row{display:flex;gap:.6rem;margin-top:1.25rem}
button{flex:1;padding:.7rem;border-radius:6px;border:1px solid #2a2d3a;background:#2d3148;color:#e2e8f0;font-size:.92rem;font-weight:600;cursor:pointer}
button.main{background:#B88746;border-color:#B88746;color:#fff}
</style>
</head>
<body>
<main>
<?php if (isset($view['error'])): ?>
    <h1>Не получилось подключить</h1>
    <p><?= $h($view['error']) ?></p>
<?php else: ?>
    <h1>Подключить «<?= $h($view['client']) ?>» к Veranda?</h1>
    <p>Программа будет работать от вашего имени (<b><?= $h($view['email']) ?></b>) и увидит те разделы, которые открыты вам на сайте.</p>
    <p>Доступ получит сайт <b><?= $h($view['host']) ?></b>. Если вы сами не начинали подключение, нажмите «Отклонить».</p>
    <p class="muted">Отключить можно в любой момент: Veranda → Подключение Claude.</p>
    <form method="POST" action="/mcp/oauth/authorize" class="row">
        <?php foreach ($view['fields'] as $name => $value): ?>
            <input type="hidden" name="<?= $h($name) ?>" value="<?= $h($value) ?>">
        <?php endforeach; ?>
        <button type="submit" name="decision" value="deny">Отклонить</button>
        <button type="submit" name="decision" value="allow" class="main">Подключить</button>
    </form>
<?php endif; ?>
</main>
</body>
</html>
