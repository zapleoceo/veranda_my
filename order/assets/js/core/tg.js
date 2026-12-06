// Thin wrapper over Telegram.WebApp with graceful fallbacks, so the same
// code runs inside Telegram (native MainButton/BackButton, haptics,
// CloudStorage, signed contact) and in a plain browser while developing.

'use strict';

const W = (typeof window !== 'undefined' && window.Telegram && window.Telegram.WebApp) || null;
const inTelegram = !!(W && W.initData);
// Native Main/Back buttons exist only inside a real Telegram client; a
// browser with injected launch data (development) reports platform "unknown".
const native = inTelegram && W.platform && W.platform !== 'unknown';

export const tg = {
    inTelegram,
    initData: inTelegram ? W.initData : '',
    user: inTelegram ? (W.initDataUnsafe && W.initDataUnsafe.user) || null : null,
    colorScheme: (W && W.colorScheme) || (matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark'),
    get platform() { return (W && W.platform) || 'web'; },

    ready(bg) {
        if (!W) return;
        try {
            W.ready();
            W.expand();
            if (bg && W.setHeaderColor) { W.setHeaderColor(bg); W.setBackgroundColor(bg); }
            if (W.disableVerticalSwipes) W.disableVerticalSwipes();
        } catch (_) { /* older clients */ }
    },

    onTheme(fn) {
        if (W) W.onEvent('themeChanged', () => { this.colorScheme = W.colorScheme; fn(W.colorScheme); });
    },

    haptic(kind = 'light') {
        try {
            if (!W || !W.HapticFeedback) return;
            if (kind === 'success' || kind === 'error' || kind === 'warning') W.HapticFeedback.notificationOccurred(kind);
            else if (kind === 'select') W.HapticFeedback.selectionChanged();
            else W.HapticFeedback.impactOccurred(kind);
        } catch (_) { /* ignore */ }
    },

    /** Opens an external link (bank deeplink) outside the Mini App. */
    openLink(url) {
        if (W && W.openLink) W.openLink(url);
        else window.open(url, '_blank', 'noopener');
    },

    /**
     * Current position: Telegram's LocationManager (Bot API 8.0+), else the
     * webview's geolocation. Resolves {lat, lng} or {error:'denied'|'unavailable'}.
     */
    location() {
        const viaBrowser = () => new Promise((resolve) => {
            if (!navigator.geolocation) { resolve({ error: 'unavailable' }); return; }
            navigator.geolocation.getCurrentPosition(
                (p) => resolve({ lat: p.coords.latitude, lng: p.coords.longitude }),
                (e) => resolve({ error: e && e.code === 1 ? 'denied' : 'unavailable' }),
                { enableHighAccuracy: true, timeout: 12000, maximumAge: 60000 },
            );
        });
        const LM = W && W.LocationManager;
        if (!native || !LM || !W.isVersionAtLeast || !W.isVersionAtLeast('8.0')) return viaBrowser();
        return new Promise((resolve) => {
            const ask = () => {
                if (!LM.isLocationAvailable) { viaBrowser().then(resolve); return; }
                LM.getLocation((d) => {
                    if (d && typeof d.latitude === 'number') resolve({ lat: d.latitude, lng: d.longitude });
                    else resolve({ error: 'denied', settings: !!LM.isAccessRequested && !LM.isAccessGranted });
                });
            };
            try { if (LM.isInited) ask(); else LM.init(ask); } catch (_) { viaBrowser().then(resolve); }
        });
    },

    /** Telegram's own location settings for this bot (after a refusal). */
    openLocationSettings() {
        try { W.LocationManager.openSettings(); } catch (_) { /* ignore */ }
    },

    /** Native confirm in Telegram (no browser dialogs there), window.confirm elsewhere. */
    confirm(text) {
        return new Promise((resolve) => {
            if (native && W.showConfirm) { try { W.showConfirm(text, (ok) => resolve(!!ok)); return; } catch (_) { /* fall through */ } }
            resolve(window.confirm(text));
        });
    },

    close() {
        try { if (W && W.close) W.close(); } catch (_) { /* ignore */ }
    },

    openTelegramLink(url) {
        if (W && W.openTelegramLink) W.openTelegramLink(url);
        else window.open(url, '_blank', 'noopener');
    },

    /**
     * Asks Telegram for the user's phone. Resolves {shared:boolean, signed:string|null}.
     * `signed` is the Telegram-signed contact string the server verifies;
     * some clients only deliver the contact to the bot chat (webhook path).
     */
    requestContact() {
        return new Promise((resolve) => {
            if (!W || !W.requestContact) { resolve({ shared: false, signed: null, unsupported: true }); return; }
            let done = false;
            const finish = (shared, signed) => {
                if (done) return;
                done = true;
                try { W.offEvent('contactRequested', onEvent); } catch (_) { /* older SDK */ }
                resolve({ shared: !!shared, signed: typeof signed === 'string' && signed !== '' ? signed : null });
            };
            // Some clients answer only with the raw event, not the callback.
            const onEvent = (e) => finish(e && e.status === 'sent', e && e.response);
            try { W.onEvent('contactRequested', onEvent); } catch (_) { /* older SDK */ }
            try {
                W.requestContact((shared, res) => finish(shared, res && res.response));
            } catch (_) {
                finish(false, null);
            }
        });
    },

    /** Lets the bot message the guest about the order (asked once at login). */
    requestWriteAccess() {
        return new Promise((resolve) => {
            if (!W || !W.requestWriteAccess) { resolve(false); return; }
            try { W.requestWriteAccess((ok) => resolve(!!ok)); } catch (_) { resolve(false); }
        });
    },

    // ── Buttons: native in Telegram, DOM elsewhere ───────────────────
    _mainHandler: null,
    _backHandler: null,

    mainButton(text, onClick, { active = true, progress = false, color = null } = {}) {
        const dom = document.getElementById('mainBtn');
        if (!text) {
            if (native) { W.MainButton.hide(); if (this._mainHandler) W.MainButton.offClick(this._mainHandler); }
            if (dom) dom.hidden = true;
            this._mainHandler = null;
            document.body.classList.remove('has-main');
            return;
        }
        if (native) {
            if (this._mainHandler) W.MainButton.offClick(this._mainHandler);
            this._mainHandler = () => { if (active) onClick(); };
            // Progress first, text last: the last event Telegram gets carries the
            // final text and state (hideProgress() also re-enables the button on
            // its own, setParams after it puts is_active back where we want it).
            if (progress) W.MainButton.showProgress(false); else W.MainButton.hideProgress();
            W.MainButton.setParams({
                text, is_visible: true, is_active: active,
                ...(color ? { color } : {}),
            });
            W.MainButton.onClick(this._mainHandler);
            if (dom) dom.hidden = true;
            this._resyncMain(text);
            return;
        }
        if (!dom) return;
        dom.hidden = false;
        dom.textContent = text;
        dom.disabled = !active || progress;
        dom.classList.toggle('loading', progress);
        dom.onclick = () => { if (active && !progress) onClick(); };
        document.body.classList.add('has-main');
    },

    /**
     * Telegram's SDK sends a button update only when it differs from the last
     * one it sent, and some Android clients drop an update now and then — the
     * button then keeps an old sum («Заказать · 120 000» under «Итого 90 000»).
     * Shortly after the last change, send the very same final state once more
     * straight to the client; it is a no-op when nothing was lost.
     */
    _resyncMain(text) {
        clearTimeout(this._mainResync);
        const post = window.Telegram?.WebView?.postEvent;
        if (typeof post !== 'function') return;
        this._mainResync = setTimeout(() => {
            const b = W.MainButton;
            if (!b.isVisible || b.text !== text) return; // superseded or hidden: nothing to repeat
            post('web_app_setup_main_button', false, {
                is_visible: true, is_active: b.isActive, is_progress_visible: b.isProgressVisible,
                text: b.text, color: b.color, text_color: b.textColor, has_shine_effect: false,
            });
        }, 350);
    },

    backButton(onClick) {
        const dom = document.getElementById('backBtn');
        if (native) {
            if (this._backHandler) W.BackButton.offClick(this._backHandler);
            this._backHandler = onClick || null;
            if (onClick) { W.BackButton.onClick(onClick); W.BackButton.show(); } else W.BackButton.hide();
            if (dom) dom.hidden = true;
            return;
        }
        if (!dom) return;
        dom.hidden = !onClick;
        dom.onclick = onClick || null;
    },

    // ── Storage: Telegram CloudStorage (per user, synced), else localStorage ──
    // CloudStorage answers through the Telegram client; a slow or missing
    // answer must never block the app, so it races a short timeout and
    // falls back to localStorage.
    async get(key) {
        if (native && W.CloudStorage && W.isVersionAtLeast && W.isVersionAtLeast('6.9')) {
            const v = await new Promise((resolve) => {
                const timer = setTimeout(() => resolve(null), 700);
                try {
                    W.CloudStorage.getItem(key, (err, val) => { clearTimeout(timer); resolve(err ? null : val); });
                } catch (_) { clearTimeout(timer); resolve(null); }
            });
            if (v) return v;
        }
        try { return localStorage.getItem('vr_' + key); } catch (_) { return null; }
    },

    set(key, value) {
        try { localStorage.setItem('vr_' + key, value); } catch (_) { /* private mode */ }
        if (native && W.CloudStorage && W.isVersionAtLeast && W.isVersionAtLeast('6.9')) {
            try { W.CloudStorage.setItem(key, value, () => {}); } catch (_) { /* ignore */ }
        }
    },
};
