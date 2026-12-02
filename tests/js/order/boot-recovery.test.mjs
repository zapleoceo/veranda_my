import { test } from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';
import { setTimeout as sleep } from 'node:timers/promises';

const page = new JSDOM('', { url: 'https://veranda.example/order/' });
const { window } = page;
let sharePhone;
let launch = 0;
window.Telegram = { WebApp: {
    initData: 'signed-test-session',
    initDataUnsafe: { user: { id: 101, language_code: 'ru' } },
    platform: 'unknown',
    onEvent() {}, offEvent() {},
    requestContact(callback) { sharePhone(callback); },
} };
window.__ORDER__ = { settings: { bot: 'VerandamyBot' } };
Object.assign(globalThis, {
    window, document: window.document, location: window.location,
    getComputedStyle: window.getComputedStyle.bind(window),
    matchMedia: () => ({ matches: false }),
});
const ok = (payload) => [200, { ok: true, ...payload }];
const fail = (status, error) => [status, { ok: false, error }];
const menu = ok({ categories: [], products: [], popular: [] });
const known = { client_id: 21, name: 'Test Guest', discount_pct: 17, addresses: [] };

async function until(check, timeout = 1200) {
    const end = Date.now() + timeout;
    while (!check() && Date.now() < end) await sleep(10);
    assert.ok(check(), 'expected UI state did not appear');
}

async function boot({ session, catalog, share = callback => callback(false), contact }) {
    document.body.innerHTML = '<div id="screen"></div><nav id="tabs"></nav><div id="scrim" hidden></div>';
    const calls = { prompts: 0, session: 0, contact: 0 };
    sharePhone = callback => { calls.prompts++; share(callback); };
    globalThis.fetch = async (url, options) => {
        assert.equal(options.headers['X-Telegram-Init-Data'], 'signed-test-session');
        let result;
        if (url.endsWith('/session')) result = typeof session === 'function' ? session(++calls.session) : session;
        if (url.endsWith('/menu')) result = catalog;
        if (url.endsWith('/contact')) { calls.contact++; result = contact(JSON.parse(options.body)); }
        assert.ok(result, 'unexpected endpoint ' + url);
        return { status: result[0], ok: result[0] < 400, json: async () => result[1] };
    };
    await import('../../../order/assets/js/app.js?recovery-test=' + (++launch));
    return calls;
}

test('deleted profile still triggers phone request when loading the menu failed', async () => {
    const calls = await boot({
        session: ok({ profile: null }), catalog: fail(502, 'poster_unavailable'),
    });
    await until(() => calls.prompts === 1);
    assert.ok(document.querySelector('#recoverPhoneBtn'));
    assert.equal(calls.contact, 0, 'declining never submits a contact');
    await until(() => document.getElementById('scrim').hidden, 3500);
});

test('profile failure asks for a fresh signed phone and reloads the validated profile', async () => {
    const calls = await boot({
        session: n => n === 1 ? fail(502, 'poster_unavailable') : ok({ profile: known }),
        catalog: menu,
        share: callback => callback(true, { response: 'fresh-signed-contact' }),
        contact: body => { assert.deepEqual(body, { contact: 'fresh-signed-contact' }); return ok({ profile: known }); },
    });
    await until(() => calls.prompts === 1);
    assert.ok(document.querySelector('#recoverPhoneBtn'));
    await until(() => calls.contact === 1 && document.getElementById('screen').dataset.screen === 'menu', 3500);
    assert.equal(calls.session, 2);
    assert.equal(calls.prompts, 1);
});

test('both Poster calls failing keeps manual recovery without an unsolicited popup', async () => {
    const calls = await boot({
        session: fail(502, 'poster_unavailable'), catalog: fail(502, 'poster_unavailable'),
    });
    await until(() => document.querySelector('#recoverPhoneBtn'));
    assert.equal(calls.prompts, 0);
    document.querySelector('#recoverPhoneBtn').click();
    assert.equal(calls.prompts, 1);
    await sleep(2550);
});

test('menu-only failure with a healthy card is not a registration error', async () => {
    const calls = await boot({ session: ok({ profile: known }), catalog: fail(502, 'poster_unavailable') });
    await until(() => document.querySelector('#retryBtn'));
    assert.equal(document.querySelector('#recoverPhoneBtn'), null);
    assert.equal(calls.prompts, 0);
});

test('invalid Telegram authorization asks to reopen, not to share a phone', async () => {
    const calls = await boot({ session: fail(401, 'auth_required'), catalog: fail(502, 'poster_unavailable') });
    await until(() => document.querySelector('.fatal'));
    assert.equal(document.querySelector('#recoverPhoneBtn'), null);
    assert.equal(document.querySelector('#retryBtn'), null);
    assert.equal(calls.prompts, 0);
});
