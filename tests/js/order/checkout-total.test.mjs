import { test } from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';
import { setTimeout as sleep } from 'node:timers/promises';

// The Telegram MainButton and «Итого» always show the same sum: after a
// quantity change, a new guest discount and a switch delivery → pickup,
// and when a late delivery quote arrives for an address no longer chosen.

const page = new JSDOM('', { url: 'https://veranda.example/order/' });
const { window } = page;

// The SDK's MainButton, as far as the app uses it.
const button = { text: '', isVisible: false, isActive: true, isProgressVisible: false, color: '#000', textColor: '#fff', handler: null, posts: [] };
const MainButton = {
    get text() { return button.text; }, get isVisible() { return button.isVisible; },
    get isActive() { return button.isActive; }, get isProgressVisible() { return button.isProgressVisible; },
    get color() { return button.color; }, get textColor() { return button.textColor; },
    setParams(p) { if (p.text !== undefined) button.text = p.text; if (p.is_visible !== undefined) button.isVisible = p.is_visible; if (p.is_active !== undefined) button.isActive = p.is_active; return this; },
    show() { button.isVisible = true; }, hide() { button.isVisible = false; },
    showProgress(leave) { button.isProgressVisible = true; button.isActive = !!leave; },
    hideProgress() { button.isProgressVisible = false; button.isActive = true; },
    onClick(h) { button.handler = h; }, offClick() { button.handler = null; },
};
const saved = { cart: [{ product_id: 301, count: 1 }, { product_id: 302, count: 1 }], checkout: { mode: 'delivery', addressId: 7, time: 'asap', pay: 'wallet', comment: '' } };
window.Telegram = {
    WebView: { postEvent(name, _cb, params) { button.posts.push([name, params]); } },
    WebApp: {
        initData: 'signed', initDataUnsafe: { user: { id: 5, language_code: 'ru' } }, platform: 'android', version: '8.0',
        isVersionAtLeast: () => true, colorScheme: 'dark', themeParams: {},
        ready() {}, expand() {}, onEvent() {}, offEvent() {}, setHeaderColor() {}, setBackgroundColor() {}, requestContact() {},
        BackButton: { show() {}, hide() {}, onClick() {}, offClick() {} },
        HapticFeedback: { impactOccurred() {}, notificationOccurred() {}, selectionChanged() {} },
        CloudStorage: { getItem(k, cb) { cb(null, k === 'order_v1' ? JSON.stringify(saved) : ''); }, setItem(k, v, cb) { cb?.(null, true); } },
        MainButton,
    },
};
window.__ORDER__ = { settings: { bot: 'VerandamyBot' } };
Object.assign(globalThis, {
    window, document: window.document, location: window.location,
    getComputedStyle: window.getComputedStyle.bind(window), matchMedia: () => ({ matches: false }),
});

let discount = 0;
let quoteGate = null; // when set, /quote waits for it
const settings = { pickup: true, delivery: { fee_vnd: 30000, free_from_vnd: 0, cash_max_vnd: 0, min_order_vnd: 0 } };
const res = (status, body) => ({ status, ok: status < 400, json: async () => body });
globalThis.fetch = async (url) => {
    if (url.endsWith('/session')) return res(200, { ok: true, user: { id: 5 }, settings, intake: { open: true },
        profile: { client_id: 1, discount_pct: discount, deposit_vnd: 5000000, addresses: [{ id: 7, line: 'Tran Phu 1', lat: 12.2, lng: 109.2 }] } });
    if (url.endsWith('/menu')) return res(200, { ok: true, categories: [{ id: 1, name: 'Кухня' }], popular: [],
        products: [{ id: 301, name: 'Креветка темпура', category_id: 1, price: 90000 }, { id: 302, name: 'Сет брускетт', category_id: 1, price: 90000 }] });
    if (url.endsWith('/quote')) { if (quoteGate) await quoteGate; return res(200, { ok: true, quote: { available: true, fee_vnd: 30000 } }); }
    return res(404, { ok: false, error: 'not_found' });
};

const screen = () => document.getElementById('screen');
const norm = (s) => s?.replace(/\s+/gu, ' ').trim();
const grand = () => norm(screen().querySelector('.grand .num')?.textContent);
const onButton = () => norm((button.text.match(/·\s*(.+)$/u) || [])[1]);
async function until(check, timeout = 2000) {
    const end = Date.now() + timeout;
    while (!check() && Date.now() < end) await sleep(10);
    assert.ok(check(), 'expected UI state did not appear');
}
async function settled() { await until(() => grand() && onButton() === grand()); }

test('the button always shows «Итого»', async () => {
    document.body.innerHTML = '<div id="screen"></div><nav id="tabs"></nav><div id="scrim" hidden></div><div id="toast" hidden></div><button id="mainBtn" hidden></button>';
    await import('../../../order/assets/js/app.js?checkout-total');
    await until(() => button.handler);
    button.handler();                                      // menu → «Ваш заказ»
    await until(() => grand());
    await settled();
    assert.equal(grand(), '210 000 ₫', '2 × 90 000 + 30 000 delivery');

    screen().querySelector('[data-cq="0"][data-d="1"]').click();   // quantity
    await settled();
    assert.equal(grand(), '300 000 ₫');

    discount = 50;                                         // the guest's discount changes (fresh session)
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => false });
    document.dispatchEvent(new window.Event('visibilitychange'));
    await until(() => grand() === '165 000 ₫');            // 270 000 − 50% + 30 000
    await settled();

    // Delivery → pickup while a quote for the old address is still on its way.
    let release;
    quoteGate = new Promise((r) => { release = r; });
    const { store } = await import('../../../order/assets/js/core/store.js');
    store.quote = null;                                    // forces a new quote request
    screen().querySelector('[data-act="mode"]').click();
    document.querySelector('#scrim [data-m="pickup"]').click();
    document.querySelector('#scrim #shDone').click();
    await settled();
    assert.equal(grand(), '135 000 ₫', 'pickup: no delivery fee');
    release();                                             // the late answer must not bring the fee back
    await sleep(50);
    await settled();
    assert.equal(grand(), '135 000 ₫');

    // ETA is explanatory: a time before the existing minimum stays blocked.
    const RealDate = globalThis.Date;
    globalThis.Date = class extends RealDate {
        constructor(...args) { super(...(args.length ? args : ['2026-12-31T17:25:00+07:00'])); }
        static now() { return new RealDate('2026-12-31T17:25:00+07:00').getTime(); }
    };
    try {
        store.session.settings.min_lead_min = 60;
        screen().querySelector('[data-act="time"]').click();
        const at = document.querySelector('#tAt');
        const choose = document.querySelector('input[name=t][value=at]');
        choose.checked = true;
        at.value = '18:05';
        at.dispatchEvent(new window.Event('input', { bubbles: true }));
        document.querySelector('#tDone').click();
        assert.equal(store.checkout.time, 'asap');
        assert.ok(document.querySelector('#tNote').classList.contains('bad'));
        at.value = '18:25';
        at.dispatchEvent(new window.Event('input', { bubbles: true }));
        assert.equal(document.querySelector('#tEta').textContent, '18:25 ±10 мин.');
        document.querySelector('#tDone').click();
        assert.equal(store.checkout.time, '18:25');
        assert.ok(screen().textContent.includes('18:25 ±10 мин.'));
    } finally { globalThis.Date = RealDate; }

    // Telegram gets the final state once more shortly after the last change.
    await sleep(400);
    const last = button.posts.at(-1);
    assert.equal(last?.[0], 'web_app_setup_main_button');
    assert.equal(norm(last[1].text.split('·')[1]), '135 000 ₫');
});
