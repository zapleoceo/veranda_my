import { test } from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';
import { setTimeout as sleep } from 'node:timers/promises';

// Staff «Стоп-лист» in the Mini App: opened by startapp=stoplist, two taps to
// stop a dish (defaults for mode, time, reason), one tap to take it back.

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
const products = [{ id: 301, name: 'Борщ', category_id: 1 }, { id: 302, name: 'Стейк лосося', category_id: 1 }];
const res = (status, body) => ({ status, ok: status < 400, json: async () => body });

async function until(check, timeout = 1500) {
    const end = Date.now() + timeout;
    while (!check() && Date.now() < end) await sleep(10);
    assert.ok(check(), 'expected UI state did not appear');
}

let launch = 0;
async function boot({ staff = true }) {
    document.body.innerHTML = '<div id="screen"></div><nav id="tabs"></nav><div id="scrim" hidden></div><div id="toast" hidden></div>';
    const calls = [];
    let active = [{ id: 5, dish_id: 302, dish: 'Стейк лосося', mode: 'not_cooking', reason: 'Закончилось', actor: '@anna', ended_by: '', from: now - 60, until: now + 3600, restored: false, error: '' }];
    globalThis.fetch = async (url, options = {}) => {
        const method = options.method || 'GET';
        calls.push([method, url, options.body ? JSON.parse(options.body) : null]);
        if (url.endsWith('/session')) return res(200, { ok: true, user: { id: 7 }, profile: { client_id: 1, addresses: [] }, settings: {}, can_manage_delivery: staff });
        if (url.endsWith('/menu')) return res(200, { ok: true, categories: [{ id: 1, name: 'Кухня' }], products, popular: [] });
        if (url.endsWith('/stops') && method === 'GET') return staff ? res(200, { ok: true, pos: true, active, log: [] }) : res(403, { ok: false, error: 'forbidden' });
        if (url.endsWith('/stops')) { active = [...active, { id: 6, dish_id: 301, dish: 'Борщ', mode: 'not_cooking', reason: 'Закончилось', actor: '@me', from: now, until: now + 14400 }]; return res(200, { ok: true }); }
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

test('stop in two taps with defaults, take back in one', async () => {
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
    hit.click();                                                        // tap 1
    const save = document.querySelector('#scrim [data-act="save"]');
    assert.match(save.textContent, /Поставить на стоп до/);
    const modes = [...document.querySelectorAll('#scrim [data-mode]')].map((b) => b.textContent);
    assert.deepEqual(modes, ['Не готовим', 'Не доставляем'], 'the two stops say what they stop');
    save.click();                                                       // tap 2
    await until(() => calls.some(([m, url]) => m === 'POST' && url.endsWith('/stops')));
    const [, , body] = calls.find(([m, url]) => m === 'POST' && url.endsWith('/stops'));
    assert.equal(body.dish_id, 301);
    assert.equal(body.mode, 'not_cooking');
    assert.equal(body.minutes, 240);
    assert.equal(body.reason, 'Закончилось');
    assert.match(body.key, /^[a-f0-9]{32}$/);
    await until(() => screen.querySelector('[data-end="6"]'));

    screen.querySelector('[data-end="5"]').click();                     // one tap
    await until(() => calls.some(([m, url]) => m === 'POST' && url.endsWith('/stops/5/end')));
    await until(() => !screen.querySelector('[data-end="5"]'));
});
