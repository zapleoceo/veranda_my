import { test } from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';
import { setTimeout as sleep } from 'node:timers/promises';

// Staff «Стоп-лист» in the Mini App: explicit mode, time and reason.

const page = new JSDOM('', { url: 'https://veranda.example/order/' });
const { window } = page;
let startParam = 'stoplist';
window.Telegram = { WebApp: {
    initData: 'signed', get initDataUnsafe() { return { user: { id: 7, language_code: 'ru' }, start_param: startParam }; },
    platform: 'unknown', onEvent() {}, offEvent() {}, requestContact() {},
} };
window.__ORDER__ = { settings: { bot: 'VerandamyBot' } };
Object.assign(globalThis, {
    window, document: window.document, location: window.location,
    getComputedStyle: window.getComputedStyle.bind(window),
    matchMedia: () => ({ matches: false }),
});

const now = Math.floor(Date.now() / 1000);
const products = [{ id: 301, name: 'Борщ', photo: 'soup.jpg', category_id: 1 }, { id: 302, name: 'Стейк лосося', category_id: 1 }];
const res = (status, body) => ({ status, ok: status < 400, json: async () => body });

async function until(check, timeout = 1500) {
    const end = Date.now() + timeout;
    while (!check() && Date.now() < end) await sleep(10);
    assert.ok(check(), 'expected UI state did not appear');
}

let launch = 0;
async function boot({ staff = true, extra = null }) {
    document.body.innerHTML = '<div id="screen"></div><nav id="tabs"></nav><div id="scrim" hidden></div><div id="toast" hidden></div>';
    const calls = [];
    let active = [{ id: 5, dish_id: 302, dish: 'Стейк лосося', mode: 'not_cooking', reason: 'Закончилось', actor: '@anna', ended_by: '', from: now - 60, until: now + 3600, restored: false, error: '' }];
    globalThis.fetch = async (url, options = {}) => {
        const method = options.method || 'GET';
        calls.push([method, url, options.body ? JSON.parse(options.body) : null]);
        const own = extra && extra(url, method);
        if (own) return own;
        if (url.endsWith('/session')) return res(200, { ok: true, user: { id: 7 }, profile: { client_id: 1, addresses: [] }, settings: {}, can_manage_delivery: staff });
        if (url.endsWith('/menu')) return res(200, { ok: true, categories: [{ id: 1, name: 'Кухня' }], products, popular: [] });
        if (url.endsWith('/stops') && method === 'GET') return staff ? res(200, { ok: true, pos: true, active, log: [] }) : res(403, { ok: false, error: 'forbidden' });
        if (url.endsWith('/stops')) { active = [...active, { id: 6, dish_id: 301, dish: 'Борщ', mode: 'not_cooking', reason: 'Закончилось', actor: '@me', from: now, until: now + 14400 }]; return res(200, { ok: true }); }
        if (url.endsWith('/stops/5/date')) {
            active[0].until = Date.parse(JSON.parse(options.body).until_date + 'T00:00:00+07:00') / 1000;
            active[0].revision = 1;
            return res(200, { ok: true });
        }
        if (url.endsWith('/stops/5/end')) { active = active.filter((a) => a.id !== 5); return res(200, { ok: true }); }
        return res(404, { ok: false, error: 'not_found' });
    };
    await import('../../../order/assets/js/app.js?stops-test=' + (++launch));
    return calls;
}

test('a link without the staff right explains itself and shows no data', async () => {
    startParam = 'stoplist';
    const calls = await boot({ staff: false });
    await until(() => /Только для сотрудников/.test(document.getElementById('screen').textContent));
    assert.ok(!calls.some(([, url]) => url.endsWith('/stops')), 'no stop data requested');
});

test('stop only after explicit mode, time and reason; take back in one tap', async () => {
    startParam = 'stoplist';
    const calls = await boot({ staff: true });
    const screen = document.getElementById('screen');
    await until(() => screen.querySelector('[data-end="5"]'));
    assert.match(screen.textContent, /Стейк лосося/);

    const q = screen.querySelector('#stopQ');
    q.value = 'борщ';
    q.dispatchEvent(new window.Event('input', { bubbles: true }));
    const hit = screen.querySelector('[data-dish="301"]');
    assert.ok(hit, 'search finds the dish');
    assert.ok(screen.querySelector('[data-dish="302"]') === null, 'only matches');
    hit.click();
    const sheet = () => document.querySelector('#scrim .sheet');
    const save = () => sheet().querySelector('[data-act="save"]');
    const posts = () => calls.filter(([m, url]) => m === 'POST' && url.endsWith('/stops'));
    const modes = [...sheet().querySelectorAll('[data-mode]')].map((b) => b.textContent);
    assert.deepEqual(modes, ['Не готовим', 'Не доставляем'], 'the two stops say what they stop');
    assert.equal(sheet().querySelectorAll('[aria-pressed="true"]').length, 0, 'nothing is chosen for the manager');
    assert.ok(save().disabled, 'save waits for explicit choices');
    assert.match(save().textContent, /Выберите режим, срок, причину/);

    // A stray tap on the button changes nothing in Poster.
    save().click();
    await sleep(50);
    assert.equal(posts().length, 0, 'a random click does not stop the dish');

    sheet().querySelector('[data-mode="not_cooking"]').click();
    sheet().querySelector('[data-min="60"]').click();
    assert.ok(save().disabled, 'still no reason');
    sheet().querySelector('[data-reason="Закончилось"]').click();       // a preset, picked by hand
    const own = sheet().querySelector('#stopReason');
    own.value = 'нет свёклы';                                              // own words replace it
    own.dispatchEvent(new window.Event('input', { bubbles: true }));
    assert.equal(sheet().querySelector('[data-reason="Закончилось"]').getAttribute('aria-pressed'), 'false');
    assert.ok(!save().disabled);
    assert.match(save().textContent, /Поставить на стоп до/);
    save().click();
    await until(() => posts().length === 1);
    const [, , body] = posts()[0];
    assert.equal(body.dish_id, 301);
    assert.equal(body.mode, 'not_cooking');
    assert.equal(body.minutes, 60);
    assert.equal(body.reason, 'нет свёклы', 'the reason the manager chose, not a default');
    assert.match(body.key, /^[a-f0-9]{32}$/);
    await until(() => screen.querySelector('[data-end="6"]'));

    screen.querySelector('[data-end="5"]').click();                     // one tap
    await until(() => calls.some(([m, url]) => m === 'POST' && url.endsWith('/stops/5/end')));
    await until(() => !screen.querySelector('[data-end="5"]'));
});

test('the log shows today only and pages the history 20 at a time', async () => {
    startParam = 'stoplist';
    const old = Array.from({ length: 25 }, (_, i) => ({ id: 100 - i, dish_id: 301, dish: 'Борщ', mode: 'courier', reason: 'r', actor: '@a', ended_by: '', from: now - 90000, until: now - 86400, restored: true, error: '' }));
    const { _reset } = await import('../../../order/assets/js/views/stops.js');
    _reset();
    const calls = await boot({ staff: true, extra: (url, method) => {
        if (url.endsWith('/stops') && method === 'GET') return res(200, { ok: true, pos: true, active: [], log: [], more: true });
        const m = url.match(/\/stops\/history(?:\?before=(\d+))?$/);
        if (!m) return null;
        const rows = old.filter((r) => r.id < Number(m[1] || 1e9)).slice(0, 20);
        return res(200, { ok: true, rows, more: old.some((r) => r.id < rows.at(-1).id) });
    } });
    const screen = document.getElementById('screen');
    await until(() => /Журнал за сегодня пуст/.test(screen.textContent));
    assert.equal(screen.querySelectorAll('.stop-row.log').length, 0, 'an empty day is one line');
    screen.querySelector('[data-act="history"]').click();
    await until(() => screen.querySelectorAll('.stop-row.log').length === 20);
    screen.querySelector('[data-act="more"]').click();
    await until(() => screen.querySelectorAll('.stop-row.log').length === 25);
    assert.ok(!screen.querySelector('[data-act="more"]'), 'no more pages');
    assert.ok(calls.some(([, url]) => url.endsWith('/stops/history?before=81')), 'second page continues after the last row');
});

test('tomorrow selects the VN date, both modes can be saved, and editing keeps the original stop', async () => {
    startParam = 'stoplist';
    const { _reset } = await import('../../../order/assets/js/views/stops.js');
    _reset();
    const calls = await boot({ staff: true });
    const screen = document.getElementById('screen');
    await until(() => screen.querySelector('[data-edit="5"]'));
    const sheet = () => document.querySelector('.stop-sheet');
    const isoInVietnam = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Ho_Chi_Minh' });
    const tomorrow = isoInVietnam.format(new Date(Date.now() + 864e5));
    const later = isoInVietnam.format(new Date(Date.now() + 7 * 864e5));
    const date = () => sheet().querySelector('#stopDate');
    const save = () => sheet().querySelector('[data-act="save"]');

    screen.querySelector('[data-edit="5"]').click();
    assert.equal(date().type, 'date');
    assert.equal(date().min, tomorrow);
    date().value = isoInVietnam.format(new Date());
    date().dispatchEvent(new window.Event('input', { bubbles: true }));
    assert.ok(save().disabled, 'today at midnight is already past in Vietnam');
    date().value = later;
    date().dispatchEvent(new window.Event('input', { bubbles: true }));
    assert.match(save().textContent, /00:00/);
    save().click();
    await until(() => calls.some(([, url]) => url.endsWith('/stops/5/date')));
    assert.deepEqual(calls.find(([, url]) => url.endsWith('/stops/5/date'))[2], { until_date: later, revision: 0 });
    await until(() => !sheet() && screen.querySelector('[data-edit="5"]'));
    assert.ok(!calls.some(([, url]) => url.endsWith('/end')));

    const q = screen.querySelector('#stopQ');
    q.value = 'борщ';
    q.dispatchEvent(new window.Event('input', { bubbles: true }));
    screen.querySelector('[data-dish="301"]').click();
    for (const sel of ['[data-mode="not_cooking"]', '[data-mode="courier"]', '[data-tomorrow]', '[data-reason="Нет продукта"]']) {
        sheet().querySelector(sel).click();
    }
    assert.equal(date().value, tomorrow);
    save().click();
    await until(() => calls.some(([m, url]) => m === 'POST' && url.endsWith('/stops')));
    const [, , body] = calls.find(([m, url]) => m === 'POST' && url.endsWith('/stops'));
    assert.equal(body.mode, 'not_cooking');
    assert.equal(body.also_courier, true);
    assert.equal(body.until_date, tomorrow);
    assert.equal(body.minutes, undefined);
    await until(() => !sheet());
});

test('a guest has neither stop entry point and requests no staff data', async () => {
    startParam = '';
    const calls = await boot({ staff: false });
    const screen = document.getElementById('screen');
    await until(() => screen.querySelector('[data-add="301"]'));
    assert.equal(screen.querySelector('[data-go="stops"], [data-quick-stop]'), null);
    assert.ok(!calls.some(([, url]) => url.endsWith('/stops')));
});

test('staff menu opens the selected dish from search and refreshes after explicit save', async () => {
    startParam = '';
    let saved = false;
    const calls = await boot({ staff: true, extra: (url, method) => {
        if (url.endsWith('/stops') && method === 'POST') saved = true;
        if (url.endsWith('/menu') && saved) return res(200, { ok: true, categories: [{ id: 1, name: 'Кухня' }],
            products, stop_ids: [301], delivery_stop_ids: [301] });
    } });
    const screen = document.getElementById('screen');
    await until(() => screen.querySelector('[data-go="stops"]'));
    const q = screen.querySelector('#q');
    q.value = 'борщ';
    q.dispatchEvent(new window.Event('input', { bubbles: true }));
    const stop = screen.querySelector('.pic [data-quick-stop="301"]');
    assert.equal(stop.closest('[data-open]'), null, 'stop has no product opener ancestor');
    assert.ok(stop.closest('.pic').querySelector('[data-open="301"] img'), 'photo opens separately');
    stop.querySelector('span').click();
    const sheet = () => document.querySelector('.stop-sheet');
    await until(sheet);
    assert.equal(sheet().querySelector('h2').textContent, 'Борщ');
    assert.equal(screen.dataset.screen, 'menu');
    assert.equal(document.querySelector('#shAdd'), null, 'order sheet never opened');
    assert.ok(screen.querySelector('[data-add="301"]'), 'cart untouched');
    assert.ok(sheet().querySelector('[data-act="save"]').disabled);
    assert.equal(saved, false);
    for (const sel of ['[data-mode="not_cooking"]', '[data-min="30"]', '[data-reason="Нет продукта"]', '[data-act="save"]']) {
        sheet().querySelector(sel).click();
    }
    await until(() => !screen.querySelector('[data-open="301"]'));
    assert.equal(screen.querySelector('#q').value, 'борщ');
    assert.equal(screen.querySelector('.staff-link .num').textContent, '1');
    assert.deepEqual(calls.filter(([m]) => m === 'POST').map(([, , body]) => body.dish_id), [301]);
    screen.querySelector('[data-act="search-close"]').click();
    screen.querySelector('[data-quick-stop="302"]').click();
    await until(sheet);
    assert.deepEqual([...sheet().querySelectorAll('[data-mode]')].map((b) => b.dataset.mode), ['courier']);
    document.getElementById('scrim').click();
    assert.equal(sheet(), null);
});

test('quick stop honours live access and Poster availability, and closing never saves', async () => {
    startParam = '';
    let denied = false;
    const calls = await boot({ staff: true, extra: (url) => {
        if (url.endsWith('/stops')) return denied ? res(403, { ok: false, error: 'forbidden' })
            : res(200, { ok: true, pos: false, active: [], log: [] });
    } });
    const stop = () => document.querySelector('[data-quick-stop="302"]');
    await until(stop);
    assert.equal(stop().closest('[data-open]'), null, 'no-photo stop is also independent');
    stop().click();
    await until(() => document.querySelector('.stop-sheet [data-mode="courier"]'));
    assert.equal(document.querySelector('.stop-sheet h2').textContent, 'Стейк лосося');
    assert.equal(document.querySelector('[data-mode="not_cooking"]'), null);
    document.getElementById('scrim').click();
    denied = true;
    stop().click();
    await until(() => document.getElementById('toast').textContent === 'Нет доступа к стоп-листу');
    assert.equal(document.querySelector('.stop-sheet'), null);
    assert.ok(!calls.some(([method]) => method === 'POST'));
});
