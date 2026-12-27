<?php
/**
 * @var \App\OnlineOrder\Domain\PaymentAccount $account
 * @var string $origin  db|env|none
 * @var ?array $change
 * @var array  $banks
 * @var array  $form
 * @var string $sepayProblem why $sepayAccounts is empty
 * @var string $qrPreview    signed QR image path
 * @var string $csrf
 */
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$originLabel = [
    'db'   => ['Сохранён здесь', '#059669'],
    'env'  => ['Из .env (ещё не сохранён здесь)', '#d97706'],
    'none' => ['Не задан — оплата QR выключена', '#dc2626'],
][$origin] ?? ['—', '#6b7280'];
// The same QR guests get (built by us, NAPAS VietQR), 10 000 ₫ «VR0».
$preview = $account->isComplete() ? $qrPreview : '';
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
            <?php
            /** @var list<array{id:string,bank:string,bin:string,number:string,holder:string,label:string,vas:list<string>}> $sepayAccounts */
            $current = null;
            foreach ($sepayAccounts as $a) {
                if ($a["number"] === $form["acc"] || in_array($form["acc"], $a["vas"], true)) $current = $a;
            }
            // A VA is known only from recent transfers: with none, keep it in the field
            // and make the owner pick, instead of silently offering the first account.
            $currentVa = $current === null || $form["acc"] !== $current["number"] ? $form["acc"] : "";
            ?>
            <?php if ($sepayAccounts === []): ?>
                <div style="padding:.75rem;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;font-size:.8rem;color:#991b1b;margin-bottom:.75rem">
                    <?= $h($sepayProblem !== "" ? $sepayProblem : "В SePay нет активных счетов.") ?> Счёт сейчас нельзя выбрать. Оплата работает только через счета, подключённые к SePay.
                </div>
            <?php else: ?>
            <div style="margin-bottom:.75rem">
                <label for="sepay">Счёт в SePay</label>
                <select id="sepay" name="sepay" required>
                    <?php if ($current === null): ?><option value="" selected>— выберите счёт —</option><?php endif; ?>
                    <?php foreach ($sepayAccounts as $a): ?>
                        <option value="<?= $h($a["id"]) ?>" data-vas="<?= $h(implode(",", $a["vas"])) ?>" <?= $current !== null && $current["id"] === $a["id"] ? "selected" : "" ?>>
                            <?= $h($a["bank"]) ?> · <?= $h($a["number"]) ?> · <?= $h($a["holder"]) ?><?= $a["label"] !== "" ? " (" . $h($a["label"]) . ")" : "" ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div style="font-size:.75rem;color:#6b7280;margin-top:.3rem">Список берётся из SePay: только туда переводы подтверждаются автоматически. Банк и имя владельца — из SePay.</div>
            </div>
            <div style="margin-bottom:1rem">
                <label for="va">Виртуальный счёт (VA) SePay — необязательно</label>
                <input id="va" name="va" list="vaList" value="<?= $h($currentVa) ?>" autocomplete="off" spellcheck="false"
                       style="font-family:ui-monospace,monospace;text-transform:uppercase" placeholder="96247VQ9UU">
                <datalist id="vaList"></datalist>
                <div style="font-size:.75rem;color:#6b7280;margin-top:.3rem">Если пусто — QR ведёт на сам счёт. VA из подсказки уже встречались в переводах этого счёта.</div>
            </div>
            <script>
            (function () {
                var sel = document.getElementById("sepay"), dl = document.getElementById("vaList");
                function fill() { var o = sel.options[sel.selectedIndex]; dl.replaceChildren.apply(dl, (o.dataset.vas || "").split(",").filter(Boolean).map(function (v) { var x = document.createElement("option"); x.value = v; return x; })); }
                sel.addEventListener("change", fill); fill();
            })();
            </script>
            <?php endif; ?>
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

<?php
/** @var ?array $delivery DeliveryRules::frontend() */
/** @var bool $deliveryCash */
if ($delivery !== null):
    $fmt = static fn(int $v) => number_format($v, 0, '.', ' ');
?>
<div class="card" style="max-width:760px;margin-top:1.25rem">
    <h2 style="margin-bottom:.25rem">Доставка из Mini App</h2>
    <p style="color:#6b7280;font-size:.8rem;margin:0 0 1rem">Стоимость входит в сумму заказа. Гость видит зону на карте; адрес вне зоны не принимается.</p>
    <form method="POST" id="dlvForm">
        <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
        <input type="hidden" name="form" value="delivery">
        <input type="hidden" name="zone" id="dlvZone" value="<?= $h(json_encode($delivery['zone'])) ?>">
        <input type="hidden" name="restaurant" id="dlvRest" value="<?= $h(json_encode($delivery['restaurant'])) ?>">
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:.75rem;margin-bottom:.75rem">
            <div><label for="dlvFee">Доставка, ₫</label>
                <input id="dlvFee" name="fee" inputmode="numeric" value="<?= $h($fmt($delivery['fee_vnd'])) ?>"></div>
            <div><label for="dlvFree">Бесплатно от, ₫ (еда со скидкой)</label>
                <input id="dlvFree" name="free_from" inputmode="numeric" value="<?= $h($fmt($delivery['free_from_vnd'])) ?>"></div>
            <div><label for="dlvCash">Наличные — для заказов до, ₫</label>
                <input id="dlvCash" name="cash_max" inputmode="numeric" value="<?= $h($fmt($delivery['cash_max_vnd'])) ?>">
                <div style="font-size:.72rem;color:#6b7280;margin-top:.25rem">От этой суммы — только полная предоплата (QR или депозит). 0 — без лимита.</div></div>
        </div>
        <label style="display:flex;align-items:center;gap:.4rem;font-weight:400;font-size:.875rem;cursor:pointer;margin-bottom:.75rem">
            <input type="checkbox" name="cash_enabled" value="1" <?= $deliveryCash ? 'checked' : '' ?>> Разрешить оплату наличными при получении
        </label>
        <div style="font-size:.8rem;color:#374151;margin:.25rem 0 .4rem"><b>Зона доставки.</b> Тяните углы; полупрозрачные точки на сторонах — добавить угол; двойной клик по углу — удалить. 🍴 — ресторан (для расчёта времени в пути).</div>
        <div id="dlvMap" style="height:420px;border-radius:10px;border:1px solid #e5e7eb;margin-bottom:.75rem"></div>
        <div style="display:flex;gap:.5rem;flex-wrap:wrap">
            <button type="submit" class="btn btn-primary">Сохранить</button>
            <span id="dlvCount" style="align-self:center;font-size:.8rem;color:#6b7280"></span>
        </div>
    </form>
</div>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script>
(function () {
    // Polygon editor: vertex markers you drag, ghost markers on the sides
    // that become vertices, double-click removes. Writes JSON into the form.
    var zoneIn = document.getElementById('dlvZone'), restIn = document.getElementById('dlvRest');
    var pts = JSON.parse(zoneIn.value || '[]'), rest = JSON.parse(restIn.value || 'null');
    var map = L.map('dlvMap').setView(pts[0] || [12.28, 109.2], 14);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '© OpenStreetMap' }).addTo(map);
    var poly = L.polygon(pts, { color: '#c2410c', weight: 2, fillOpacity: .1 }).addTo(map);
    if (pts.length > 2) map.fitBounds(poly.getBounds(), { padding: [20, 20] });
    var dot = function (ghost) { return L.divIcon({ className: '', iconSize: [14, 14], html: '<div style="width:14px;height:14px;border-radius:50%;background:' + (ghost ? 'rgba(194,65,12,.35)' : '#c2410c') + ';border:2px solid #fff;box-shadow:0 0 2px #000"></div>' }); };
    var layer = L.layerGroup().addTo(map);
    function save() {
        zoneIn.value = JSON.stringify(pts.map(function (p) { return [+p[0].toFixed(6), +p[1].toFixed(6)]; }));
        document.getElementById('dlvCount').textContent = 'Углов: ' + pts.length;
    }
    function draw() {
        layer.clearLayers();
        poly.setLatLngs(pts);
        pts.forEach(function (p, i) {
            var m = L.marker(p, { draggable: true, icon: dot(false) }).addTo(layer);
            m.on('drag', function (e) { pts[i] = [e.latlng.lat, e.latlng.lng]; poly.setLatLngs(pts); });
            m.on('dragend', function () { draw(); save(); });
            m.on('dblclick', function () { if (pts.length > 3) { pts.splice(i, 1); draw(); save(); } });
            var q = pts[(i + 1) % pts.length];
            var g = L.marker([(p[0] + q[0]) / 2, (p[1] + q[1]) / 2], { draggable: true, icon: dot(true) }).addTo(layer);
            g.on('dragend', function (e) { pts.splice(i + 1, 0, [e.target.getLatLng().lat, e.target.getLatLng().lng]); draw(); save(); });
        });
    }
    if (rest) {
        var r = L.marker(rest, { draggable: true, icon: L.divIcon({ className: '', iconSize: [26, 26], html: '<div style="font-size:22px;line-height:26px">🍴</div>' }) }).addTo(map);
        r.on('dragend', function (e) { var ll = e.target.getLatLng(); restIn.value = JSON.stringify([+ll.lat.toFixed(6), +ll.lng.toFixed(6)]); });
    }
    map.doubleClickZoom.disable();
    draw(); save();
})();
</script>
<?php endif; ?>
