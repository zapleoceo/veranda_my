// Login: the guest shares their phone through Telegram (no SMS, no
// passwords). The signed contact goes to the server, which finds the
// Poster guest card (discount, addresses, history) or creates one.
// Older Telegram clients only send the contact to the bot chat; then we
// wait for the bot webhook to link the account and poll the session.

'use strict';

import { store } from '../core/store.js';
import { api } from '../core/api.js';
import { esc, pct } from '../core/format.js';
import { openSheet, closeSheet } from '../core/ui.js';
import { t, errorText } from '../core/i18n.js';
import { tg } from '../core/tg.js';

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

export function openLogin(ctx, { then = null } = {}) {
    const sheet = openSheet(`<div class="grab"></div>
        <h2>${esc(t('loginTitle'))}</h2>
        <p class="muted">${esc(t('loginText'))}</p>
        <ul class="perks">
            <li>${esc(t('perkDiscount'))}</li>
            <li>${esc(t('perkHistory'))}</li>
            <li>${esc(t('perkAddresses'))}</li>
        </ul>
        <button class="btn primary block" type="button" id="lgShare">${esc(t('sharePhone'))}</button>
        <p class="muted small center">${esc(t('loginPrivacy'))}</p>`, { label: t('loginTitle') });

    const btn = sheet.querySelector('#lgShare');
    btn.addEventListener('click', async () => {
        btn.disabled = true;
        btn.classList.add('loading');
        try {
            const profile = await shareAndLink();
            if (!profile) { btn.disabled = false; btn.classList.remove('loading'); return; }
            store.session = { ...store.session, profile };
            store.setSession(store.session);
            tg.haptic('success');
            closeSheet();
            ctx.toast(profile.discount_pct > 0 ? t('foundCardDiscount', { pct: pct(profile.discount_pct) }) : t('loggedIn'));
            tg.requestWriteAccess();
            if (then) then(); else ctx.rerender();
        } catch (e) {
            btn.disabled = false;
            btn.classList.remove('loading');
            ctx.toast(errorText(e.code || 'internal'), 'error');
        }
    });
}

/** @returns profile, or null when the guest declined */
async function shareAndLink() {
    const res = await tg.requestContact();
    if (res.unsupported) {
        const e = new Error('unsupported'); e.code = 'telegram_required'; throw e;
    }
    if (!res.shared) return null;
    if (res.signed) {
        const r = await api.contact(res.signed);
        return r.profile;
    }
    // Contact went to the bot chat only: the webhook links it in a moment.
    for (let i = 0; i < 8; i++) {
        await sleep(1200);
        const s = await api.session();
        if (s.profile) return s.profile;
    }
    const e = new Error('timeout'); e.code = 'contact_timeout'; throw e;
}
