// Staff «Стоп-лист»: what is off right now (one tap «Снять»), search a dish
// and stop it with explicit choices — mode, time, reason (nothing preselected),
// and a short log. Opened from the kitchen group (startapp=stoplist) or
// the menu; the server only answers staff with the right in /admin/access.

'use strict';

import { store } from '../core/store.js';
import { api } from '../core/api.js';
import { esc } from '../core/format.js';
import { openSheet, closeSheet, icon } from '../core/ui.js';
import { errorText } from '../core/i18n.js';
import { tg } from '../core/tg.js';

const DURATIONS = [[30, '30 мин'], [60, '1 ч'], [120, '2 ч'], [240, '4 ч'], [480, '8 ч'], [1440, 'Сутки']];
const REASONS = ['Закончилось', 'Нет продукта', 'Не успеваем', 'Не для доставки'];
const MODE = {
    not_cooking: { label: 'Не готовим', hint: 'Скрыть в кассе Poster и в приложении', pill: 'bad' },
    courier:     { label: 'Не доставляем', hint: 'Не показывать в доставке, в зале и на вынос готовим', pill: 'warn' },
};

let data = null;      // {pos, active, log (today, a few), more}
let query = '';
let hist = null;      // «Вся история»: {rows, more, loading}; null — today's log

const tz = { timeZone: 'Asia/Ho_Chi_Minh' };
const dayKey = (d) => d.toLocaleDateString('ru-RU', tz);
function when(ts) {
    const d = new Date(ts * 1000);
    const time = d.toLocaleTimeString('ru-RU', { ...tz, hour: '2-digit', minute: '2-digit' });
    const now = new Date();
    if (dayKey(d) === dayKey(now)) return time;
    if (dayKey(d) === dayKey(new Date(now.getTime() + 864e5))) return 'завтра ' + time;
    return d.toLocaleDateString('ru-RU', { ...tz, day: '2-digit', month: '2-digit' }) + ' ' + time;
}
const key = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');

async function load(ctx) {
    try {
        data = await api.stops();
    } catch (e) {
        data = { error: e.code === 'forbidden' ? 'forbidden' : (e.text || errorText(e.code)) };
    }
    if (ctx.current() === 'stops') ctx.rerender();
}

export function renderStops(root, ctx) {
    tg.mainButton(null);
    if (!data) {
        root.innerHTML = `<h1 class="pad-top">Стоп-лист</h1>${'<div class="sk sk-line"></div>'.repeat(3)}`;
        load(ctx);
        return null;
    }
    if (data.error) {
        root.innerHTML = `<h1 class="pad-top">Стоп-лист</h1><div class="empty">${data.error === 'forbidden'
            ? '<b>Только для сотрудников</b><span>Попросите админа выдать право «Стоп-лист» в /admin/access и указать ваш Telegram-ник.</span>'
            : `<span>${esc(data.error)}</span><button class="btn sm" type="button" data-act="reload">Повторить</button>`}</div>`;
        return null;
    }
    const stopped = new Set(data.active.map((s) => Number(s.dish_id)));
    root.innerHTML = `
        <h1 class="pad-top">Стоп-лист</h1>
        <label class="search stops-search">${icon.search}<input id="stopQ" type="search" enterkeyhint="search" autocomplete="off"
            placeholder="Найти блюдо" value="${esc(query)}"></label>
        <div id="stopResults">${results(stopped)}</div>
        <div class="eyebrow pad-x stops-h">Сейчас на стопе${data.active.length ? ` · ${data.active.length}` : ''}</div>
        ${data.active.length ? `<div class="group">${data.active.map(activeRow).join('')}</div>`
            : '<div class="group"><div class="stop-empty muted">Всё в продаже</div></div>'}
        ${journal()}
        <p class="muted small stops-foot">«Не готовим» сам вернёт блюдо в кассу, когда выйдет срок.</p>`;
    return null;
}

function results(stopped) {
    const q = query.trim().toLowerCase();
    if (!q) return '';
    const hits = (store.menu?.products || [])
        .filter((p) => (p.display || p.name).toLowerCase().includes(q))
        .slice(0, 25);
    if (!hits.length) return '<div class="group"><div class="stop-empty muted">Ничего не нашлось</div></div>';
    return `<div class="group">${hits.map((p) => {
        const name = p.display || p.name;
        const off = stopped.has(Number(p.id));
        return `<button class="rowbtn" type="button" data-dish="${Number(p.id)}"${off ? ' disabled' : ''}>
            <span class="v"><b>${esc(name)}</b>${off ? '<span>Уже на стопе</span>' : ''}</span>${off ? '' : '<span class="stop-add">На стоп</span>'}</button>`;
    }).join('')}</div>`;
}

function activeRow(s) {
    const m = MODE[s.mode] || MODE.courier;
    return `<div class="stop-row">
        <div class="v"><b>${esc(s.dish)}</b>
            <span><span class="pill ${m.pill}">${esc(m.label)}</span> до ${esc(when(s.until))}</span>
            <span class="muted">${esc(s.reason)} · ${esc(s.actor)}</span></div>
        <button class="btn sm" type="button" data-end="${Number(s.id)}">Снять</button></div>`;
}

/** Today's last few by default; «Вся история» pages through the rest, 20 at a time. */
function journal() {
    if (hist) {
        return `<div class="eyebrow pad-x stops-h log-h"><span>Вся история</span><button class="linkbtn" type="button" data-act="today">За сегодня</button></div>
            <div class="group">${hist.rows.map(logRow).join('') || '<div class="stop-empty muted">Пока пусто</div>'}${
            hist.more ? `<button class="rowbtn more-log" type="button" data-act="more"${hist.loading ? ' disabled' : ''}>${hist.loading ? 'Загружаю…' : 'Показать ещё'}</button>` : ''}</div>`;
    }
    if (!data.log.length) {
        return `<div class="group log-gap"><div class="stop-empty muted log-empty">Журнал за сегодня пуст${
            data.more ? '<button class="linkbtn" type="button" data-act="history">История</button>' : ''}</div></div>`;
    }
    return `<div class="eyebrow pad-x stops-h">Журнал за сегодня</div><div class="group">${data.log.map(logRow).join('')}${
        data.more ? '<button class="rowbtn more-log" type="button" data-act="history">Вся история</button>' : ''}</div>`;
}

/** One finished stop in two lines: dish and mode, then when, who, why. */
function logRow(s) {
    const m = MODE[s.mode] || MODE.courier;
    const who = esc(s.actor) + (s.ended_by ? ' · снял ' + esc(s.ended_by) : '');
    const back = s.mode === 'not_cooking' && !s.restored ? ' · возвращаем в кассу' : '';
    return `<div class="stop-row log">
        <div class="v"><span class="l1"><b>${esc(s.dish)}</b> <span class="muted">· ${esc(m.label)}</span></span>
            <span class="muted small">${esc(when(s.from))}–${esc(when(s.until))} · ${who} · ${esc(s.reason)}${back}</span>
            ${s.error ? `<span class="stop-err small">Poster: ${esc(s.error)}</span>` : ''}</div></div>`;
}

async function loadHistory(ctx) {
    if (hist.loading) return;
    hist.loading = true; ctx.rerender();
    try {
        const last = hist.rows[hist.rows.length - 1];
        const page = await api.stopsHistory(last ? last.id : 0);
        hist.rows = hist.rows.concat(page.rows || []);
        hist.more = Boolean(page.more);
    } catch (e) {
        ctx.toast(e.text || errorText(e.code), 'bad');
    }
    hist.loading = false;
    if (ctx.current() === 'stops') ctx.rerender();
}

export function onStopsInput(e, root) {
    if (e.target.id !== 'stopQ') return;
    query = e.target.value;
    root.querySelector('#stopResults').innerHTML = results(new Set(data.active.map((s) => Number(s.dish_id))));
}

export function onStopsClick(e, root, ctx) {
    if (e.target.closest('[data-act="reload"]')) { data = null; ctx.rerender(); return; }
    if (e.target.closest('[data-act="history"]')) { hist = { rows: [], more: true, loading: false }; loadHistory(ctx); return; }
    if (e.target.closest('[data-act="more"]')) { loadHistory(ctx); return; }
    if (e.target.closest('[data-act="today"]')) { hist = null; ctx.rerender(); return; }
    const end = e.target.closest('[data-end]');
    if (end) { endStop(end, ctx); return; }
    const dish = e.target.closest('[data-dish]');
    if (dish && !dish.disabled) openStopSheet(Number(dish.dataset.dish), ctx, data.pos);
}

/** Menu shortcuts also need the live Poster capability and active stops. */
export async function openMenuStop(id, ctx) {
    const p = store.product(id);
    if (!p || !store.session?.can_manage_delivery) return;
    tg.mainButton(null);
    const sheet = openSheet(`<h2>${esc(p.display || p.name)}</h2><div class="sk sk-line"></div>`, {
        label: 'Поставить на стоп',
        onClose: () => ctx.rerender(),
    });
    try {
        const current = await api.stops();
        if (!sheet.isConnected) return; // Dismissed or replaced while loading.
        if (current.active.some((s) => Number(s.dish_id) === id)) {
            closeSheet();
            ctx.toast('Блюдо уже на стопе');
            return;
        }
        openStopSheet(id, ctx, current.pos, sheet);
    } catch (e) {
        if (!sheet.isConnected) return;
        closeSheet();
        ctx.toast(e.code === 'forbidden' ? 'Нет доступа к стоп-листу' : (e.text || errorText(e.code)), 'error');
        if (e.code === 'forbidden') ctx.reloadSession();
    }
}

async function endStop(btn, ctx) {
    const s = data.active.find((x) => x.id === Number(btn.dataset.end));
    btn.disabled = true; btn.classList.add('loading');
    try {
        await api.endStop(btn.dataset.end);
        tg.haptic('success');
        ctx.toast(`${s ? s.dish : 'Блюдо'} снова в продаже`);
        refresh(ctx);
    } catch (e) {
        btn.disabled = false; btn.classList.remove('loading');
        ctx.toast(e.text || errorText(e.code), 'bad');
    }
}

function refresh(ctx) {
    if (ctx.current() === 'stops') load(ctx);
    else data = null;
    // The guest menu hides stopped dishes from the fresh stop ids.
    ctx.reloadMenu().then(() => {
        if (ctx.current() === 'menu') ctx.rerender();
    }).catch(() => ctx.toast('Не удалось обновить меню', 'error'));
}

function openStopSheet(id, ctx, pos, sheet = null) {
    const p = store.product(id);
    if (!p) return;
    const name = p.display || p.name;
    // Nothing is chosen for the manager: mode, time and reason are explicit decisions.
    const st = { mode: '', minutes: 0, chip: '', custom: '', requestKey: key() };
    const reason = () => st.custom.trim() || st.chip;
    const ready = () => Boolean(st.mode && st.minutes && reason());
    const until = () => when(Math.floor(Date.now() / 1000) + st.minutes * 60);
    const missing = () => [!st.mode && 'режим', !st.minutes && 'срок', !reason() && 'причину'].filter(Boolean);
    const saveLabel = () => ready() ? `Поставить на стоп до ${until()}` : `Выберите ${missing().join(', ')}`;
    const seg = (items, cur, attr, cls = '') => `<div class="seg ${cls}">${items.map(([v, l]) =>
        `<button type="button" ${attr}="${esc(v)}" aria-pressed="${String(v) === String(cur)}">${esc(l)}</button>`).join('')}</div>`;
    const draw = () => `
        <h2>${esc(name)}</h2>
        <div class="field"><label>Что делаем</label>
            ${seg(Object.entries(MODE).filter(([k]) => pos || k === 'courier').map(([k, m]) => [k, m.label]), st.mode, 'data-mode', 'cols2')}
            ${st.mode ? `<span class="muted small">${esc(MODE[st.mode].hint)}</span>` : ''}</div>
        <div class="field"><label>На сколько</label>${seg(DURATIONS, st.minutes, 'data-min', 'cols3')}</div>
        <div class="field"><label>Причина</label>${seg(REASONS.map((r) => [r, r]), st.custom.trim() ? '' : st.chip, 'data-reason', 'cols2')}
            <input id="stopReason" maxlength="500" placeholder="Или напишите свою" value="${esc(st.custom)}"></div>
        <button class="btn primary block" type="button" data-act="save"${ready() ? '' : ' disabled'}>${esc(saveLabel())}</button>`;
    if (sheet) sheet.innerHTML = draw();
    else sheet = openSheet(draw(), { label: 'Поставить на стоп' });
    sheet.classList.add('stop-sheet');
    const syncSave = () => {
        const b = sheet.querySelector('[data-act="save"]');
        b.disabled = !ready();
        b.textContent = saveLabel();
    };
    sheet.addEventListener('input', (e) => {
        if (e.target.id !== 'stopReason') return;
        st.custom = e.target.value;
        // Own words replace a picked preset; the chips show what will be saved.
        sheet.querySelectorAll('[data-reason]').forEach((b) => b.setAttribute('aria-pressed', String(!st.custom.trim() && b.dataset.reason === st.chip)));
        syncSave();
    });
    sheet.addEventListener('click', async (e) => {
        const b = e.target.closest('button');
        if (!b) return;
        if (b.dataset.mode) { st.mode = b.dataset.mode; sheet.innerHTML = draw(); return; }
        if (b.dataset.min) { st.minutes = Number(b.dataset.min); sheet.innerHTML = draw(); return; }
        if (b.dataset.reason) { st.chip = b.dataset.reason; st.custom = ''; sheet.innerHTML = draw(); return; }
        if (b.dataset.act !== 'save' || !ready()) return;
        b.disabled = true; b.classList.add('loading');
        try {
            await api.addStop({ dish_id: id, mode: st.mode, minutes: st.minutes, reason: reason(), key: st.requestKey });
            tg.haptic('success');
            if (sheet.isConnected) closeSheet();
            query = '';
            ctx.toast(`${name}: ${MODE[st.mode].label.toLowerCase()} до ${until()}`);
            refresh(ctx);
        } catch (err) {
            b.disabled = false; b.classList.remove('loading');
            ctx.toast(err.text || errorText(err.code), 'bad');
        }
    });
}

/** Tests only. */
export function _reset() { data = null; query = ''; hist = null; }
