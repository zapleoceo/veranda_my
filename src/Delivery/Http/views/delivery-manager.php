<?php if (!isset($items, $history, $token, $key, $tg, $pos)) { http_response_code(404); return; } $h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$tz=new DateTimeZone('Asia/Ho_Chi_Minh');
$fmt=static fn($v)=>(new DateTimeImmutable('@'.(int)$v))->setTimezone($tz)->format('d.m H:i');
$modes=\App\Delivery\Services\DishStopService::MODES; $now=time(); ?>
<!DOCTYPE html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Стоп-лист · Veranda</title>
<link rel="stylesheet" href="/order/assets/css/dish-stop.css"><main><nav><strong>VERANDA / Команда</strong><a href="#set">Управление доставкой</a><a href="#log">Журнал</a><a href="<?= $h($tg) ?>">Доставка в Telegram ↗</a></nav>
<article><header><small>БОТ ДОСТАВКИ</small><h1>Стоп-лист</h1><p>«Не доставляем» убирает блюдо только из доставки курьером. «Не готовим» скрывает его в кассе Poster, в самовывозе и в доставке, а когда срок выйдет, вернёт обратно.</p></header>
<section id="set"><h2>Поставить на стоп</h2><form id="hold" method="post" action="/delivery-manager/stops" data-token="<?= $h($token) ?>">
<input type="hidden" name="key" value="<?= $h($key) ?>"><label>Блюдо<select name="dish_id" required><option value="">Выбрать из меню</option><?php foreach ($items as $i): ?><option value="<?= (int)$i->id ?>"><?= $h($i->name) ?></option><?php endforeach ?></select></label>
<label>Где остановить<select name="scope"><option value="courier">Не доставляем курьером</option><?php if ($pos): ?><option value="not_cooking">Не готовим (скрыть в кассе Poster)</option><?php else: ?><option disabled>Не готовим (касса Poster не подключена)</option><?php endif ?></select></label>
<label>Когда возобновить<select required name="duration"><option value="">Выбрать период</option><?php foreach (\App\Delivery\Services\DishStopService::DURATIONS as $d): ?><option value="<?= $d ?>">Через <?= $d<60?"$d мин":(($d/60).' ч') ?></option><?php endforeach ?></select></label>
<label>Почему<textarea name="reason" maxlength="500" required rows="3" placeholder="Например, закончился лосось"></textarea></label><button>Поставить на стоп</button><p role="status" id="status"></p></form></section>
<section id="log"><h2>Журнал</h2><p>Местное время Вьетнама · последние 70 записей</p><?php if (!$history): ?><p>Стопов пока нет.</p><?php endif; foreach ($history as $r):
    $mode = (string)($r['mode'] ?? 'courier'); $on = (int)$r['until_ts'] > $now;
    $state = $on ? 'Действует' : 'Завершён';
    if (!$on && $mode === 'not_cooking') $state .= $r['restored_ts'] ? ' · вернули в кассу' : ' · возвращаем в кассу…';
?><div class="record"><strong><?= $h($r['dish_name']) ?></strong><small><?= $h($state) ?> · <?= $h($modes[$mode] ?? $mode) ?></small><p><?= $h($r['reason']) ?></p><small><?= $h($r['actor']) ?> · <?= $fmt($r['started_ts']) ?> → <?= $fmt($r['until_ts']) ?><?= !empty($r['ended_by']) ? ' · снял ' . $h($r['ended_by']) : '' ?></small><?php if (!empty($r['restore_error'])): ?><small class="err">Poster: <?= $h($r['restore_error']) ?></small><?php endif ?><?php if ($on): ?><button type="button" class="end" data-end="/delivery-manager/stops/<?= (int)$r['id'] ?>/end">Снять стоп</button><?php endif ?></div><?php endforeach ?></section></article></main><script src="/order/assets/js/dish-stop.js" defer></script></html>
