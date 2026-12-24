// Veranda guest Mini App — entry point: boot, screen stack, tabs and the
// Telegram Back/Main buttons. Screens live in ./views, shared logic in ./core.

'use strict';

import { tg } from './core/tg.js';
import { store } from './core/store.js';
import { api } from './core/api.js';
import { esc } from './core/format.js';
import { toast, bindScrim, closeSheet, sheetIsOpen, icon } from './core/ui.js';
import { initLang, setLang, lang, t, errorText } from './core/i18n.js';
import { renderMenu, onMenuClick, onMenuKey } from './views/menu.js';
import { renderCheckout, onCheckoutClick } from './views/checkout.js';
import { renderPay, onPayClick } from './views/pay.js';
import { renderTrack, onTrackClick } from './views/track.js';
import { renderOrders, onOrdersClick, resetOrdersCache } from './views/orders.js';
import { renderProfile, onProfileClick } from './views/profile.js';
import { openLogin } from './views/login.js';
import { renderStops, onStopsClick, onStopsInput } from './views/stops.js';

const SCREENS = {
    menu:     { render: renderMenu,     click: onMenuClick,     tab: 'menu' },
    orders:   { render: renderOrders,   click: onOrdersClick,   tab: 'orders' },
    profile:  { render: renderProfile,  click: onProfileClick,  tab: 'profile' },
    checkout: { render: renderCheckout, click: onCheckoutClick },
    pay:      { render: renderPay,      click: onPayClick },
    track:    { render: renderTrack, click: onTrackClick },
    stops:    { render: renderStops, click: onStopsClick, input: onStopsInput },
};

const root = document.getElementById('screen');
let stack = [{ name: 'menu', params: {} }];
let cleanup = null;

const top = () => stack[stack.length - 1];

const ctx = {
    current: () => top().name,
    toast,
    go(name, params = {}, { replace = false } = {}) {
        closeSheet();
        if (SCREENS[name].tab) stack = [{ name, params }];
        else if (replace) stack[stack.length - 1] = { name, params };
        else stack.push({ name, params });
        show(true);
    },
    back() {
        if (closeSheet()) return;
        if (stack.length > 1) { stack.pop(); show(true); }
    },
    rerender() { show(false); },
    relabel() {
        tg.set('lang', lang());
        store.relabelMenu();
        renderTabs();
        show(false);
    },
    async reloadMenu() {
        const m = await api.menu();
        store.setMenu(m);
    },
    /** Fresh session: orders on/off can change while the app stays open. */
    async reloadSession() {
        try { store.setSession(await api.session()); show(false); } catch (_) { /* keep what we have */ }
    },
};

function show(fresh) {
    if (cleanup) { cleanup(); cleanup = null; }
    const { name, params } = top();
    const screen = SCREENS[name];
    const y = root.scrollTop;
    root.dataset.screen = name;
    renderTabs();
    tg.backButton(stack.length > 1 ? () => ctx.back() : null);
    cleanup = screen.render(root, ctx, params) || null;
    root.scrollTop = fresh ? 0 : y;
}

function renderTabs() {
    const nav = document.getElementById('tabs');
    const tab = SCREENS[top().name].tab;
    nav.hidden = !tab;
    if (!tab) return;
    const items = [['menu', t('tabMenu'), icon.menu], ['orders', t('tabOrders'), icon.receipt], ['profile', t('tabProfile'), icon.user]];
    nav.innerHTML = items.map(([id, label, ic]) =>
        `<button class="tab" type="button" role="tab" data-tab="${id}" aria-selected="${id === tab}">${ic}<span>${esc(label)}</span></button>`).join('');
}

function bindEvents() {
    document.getElementById('tabs').addEventListener('click', (e) => {
        const b = e.target.closest('[data-tab]');
        if (!b) return;
        tg.haptic('select');
        if (b.dataset.tab === 'orders') resetOrdersCache();
        ctx.go(b.dataset.tab);
    });
    root.addEventListener('click', (e) => {
        // Links out (the site) open outside the Mini App, never inside its web view.
        const ext = e.target.closest('a[data-ext]');
        if (ext) { e.preventDefault(); tg.openLink(ext.href); return; }
        const go = e.target.closest('[data-go]');
        if (go) { ctx.go(go.dataset.go); return; }
        const { name, params } = top();
        SCREENS[name].click?.(e, root, ctx, params);
    });
    root.addEventListener('keydown', onMenuKey);
    root.addEventListener('input', (e) => SCREENS[top().name].input?.(e, root, ctx));
    document.getElementById('scrim').addEventListener('click', (e) => {
        // Sheet content clicks are handled by the sheets themselves.
        if (e.target.closest('[data-go]')) { closeSheet(); ctx.go(e.target.closest('[data-go]').dataset.go); }
    });
    bindScrim();
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && root.dataset.screen !== 'fatal' && ['menu', 'checkout', 'profile'].includes(top().name) && !sheetIsOpen()) ctx.reloadSession();
    });
    tg.onTheme((scheme) => { document.documentElement.dataset.theme = scheme; });
}

function fatal(title, text, retry, recoverPhone = false) {
    tg.mainButton(null);
    document.getElementById('tabs').hidden = true;
    root.dataset.screen = "fatal";
    root.innerHTML = `<div class="empty fatal"><div class="logo">V</div><h2>${esc(title)}</h2><p class="muted">${esc(text)}</p>
        ${retry ? `<button class="btn primary sm" type="button" id="retryBtn">${esc(t('retry'))}</button>` : ''}
        ${recoverPhone ? `<button class="btn ghost sm" type="button" id="recoverPhoneBtn">${esc(t('sharePhone'))}</button>` : ''}
        ${store.settings.bot ? `<a class="btn ghost sm" href="https://t.me/${esc(store.settings.bot)}">${esc(t('openBot'))}</a>` : ''}</div>`;
    root.querySelector('#retryBtn')?.addEventListener('click', () => { boot(); });
    root.querySelector('#recoverPhoneBtn')?.addEventListener('click', () => {
        recoverLogin();
    });
}

function recoverLogin() {
    openLogin(ctx, { auto: true, reverify: true, then: () => boot({ autoPhone: false }) });
}

async function boot({ autoPhone = true } = {}) {
    try {
        // A menu error must not hide the session outcome: the guest may
        // still be able to submit a fresh, Telegram-signed contact.
        const [guest, catalog] = await Promise.allSettled([api.session(), api.menu()]);
        const session = guest.value;
        const guestError = guest.reason;
        const menuError = catalog.reason;
        if (guestError?.code === 'auth_required' || menuError?.code === 'auth_required') {
            fatal(t('openInTelegram'), t('openInTelegramText'), false);
            return;
        }
        if (session) store.setSession(session);
        if (guestError || menuError) {
            const needsPhone = Boolean(session && !session.profile);
            const profileFailed = guestError?.code === 'poster_unavailable';
            const recover = needsPhone || profileFailed || (Boolean(guestError) && !menuError);
            fatal(t('err_internal'), errorText((menuError || guestError).code), true, recover);
            // Auto-prompt for a confirmed missing card or when the session
            // failed independently of a healthy menu. On a wider outage,
            // keep manual recovery available without interrupting the guest.
            if (autoPhone && (needsPhone || (profileFailed && !menuError))) recoverLogin();
            return;
        }
        const menu = catalog.value;
        const dropped = store.setMenu(menu);
        if (!tg.user && session.user?.language && !(await tg.get('lang'))) setLang(initLang(null, session.user.language));
        const start = String(window.Telegram?.WebApp?.initDataUnsafe?.start_param || '');
        // A bot button opens …/order/?order=<id>; a t.me link passes startapp=order_<id>.
        const fromUrl = new URLSearchParams(location.search).get('order') || '';
        const m = start.match(/^order_?(\d+)$/) || fromUrl.match(/^(\d+)$/);
        // Staff: the «Стоплист» button in the kitchen group opens startapp=stoplist.
        const staff = start === 'stoplist';
        if (staff && !session.can_manage_delivery) {
            fatal('Только для сотрудников', 'Стоп-лист открывается тем, кому админ выдал право «Стоп-лист» в /admin/access и указал ваш Telegram-ник.', false);
            return;
        }
        if (staff) ctx.go('stops');
        else if (m) ctx.go('pay', { id: Number(m[1]) }); // pay moves on to tracking by itself once paid
        else show(true);
        // We're inside Telegram: ask for the number right away (one native
        // popup) on every launch until the guest shares it — the owner wants
        // every guest known; «Not now» still lets them look at the menu.
        if (autoPhone && !session.profile && !m && !staff) openLogin(ctx, { auto: true });
        if (dropped > 0) toast(t('menuChanged'));
    } catch (e) {
        if (e.code === 'auth_required') fatal(t('openInTelegram'), t('openInTelegramText'), false);
        else fatal(t('err_internal'), errorText(e.code), true);
    }
}

(async function start() {
    // A bare /order is answered by the web server with a redirect to plain
    // http. Telegram ignores Mini App calls (phone, buttons) from such a
    // page, so hop back to https keeping the launch data in the hash.
    if (location.protocol === 'http:' && !/^(localhost|127\.0\.0\.1|\[::1\])$/.test(location.hostname)) {
        location.replace('https://' + location.host + location.pathname + location.search + location.hash);
        return;
    }
    document.documentElement.dataset.theme = tg.colorScheme;
    setLang(initLang(await tg.get('lang'), tg.user?.language_code));
    tg.ready(getComputedStyle(document.documentElement).getPropertyValue('--bg').trim() || '#0e1016');
    bindEvents();
    await store.restore();

    if (!tg.inTelegram) {
        fatal(t('openInTelegram'), t('openInTelegramText'), false);
        return;
    }
    show(true); // skeleton while loading
    boot();
})();
