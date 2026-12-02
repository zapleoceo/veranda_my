// Login: the guest shares their phone through Telegram (no SMS, no
// passwords). The signed contact goes to the server, which finds the
// Poster guest card (discount, addresses, history) or creates one.
//
// Telegram clients differ: most answer requestContact() with a signed
// contact, some only drop the contact into the bot chat (the webhook then
// links the account), and a few never answer at all. So while the native
// popup is up we also watch the session, and after a while offer to send
// the number straight from the bot chat instead of spinning forever.

'use strict';

import { store } from '../core/store.js';
import { api } from '../core/api.js';
import { esc, pct } from '../core/format.js';
import { openSheet, closeSheet } from '../core/ui.js';
import { t, errorText } from '../core/i18n.js';
import { tg } from '../core/tg.js';

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

/** How long to wait for the number before offering the bot-chat route. */
export const CONTACT_WAIT_MS = 25000;
const POLL_EVERY_MS = 2500;

/**
 * @param {{then?: Function|null, auto?: boolean, reverify?: boolean}} opts auto: ask at once,
 *        without waiting for a tap (first launch).
 */
export function openLogin(ctx, { then = null, auto = false, reverify = false } = {}) {
    const sheet = openSheet(`<div class="grab"></div>
        <h2>${esc(t('loginTitle'))}</h2>
        <p class="muted">${esc(t('loginText'))}</p>
        <ul class="perks">
            <li>${esc(t('perkDiscount'))}</li>
            <li>${esc(t('perkHistory'))}</li>
            <li>${esc(t('perkAddresses'))}</li>
        </ul>
        <button class="btn primary block" type="button" id="lgShare">${esc(t('sharePhone'))}</button>
        <div id="lgHelp" hidden>
            <p class="muted small center">${esc(t('loginViaBotText'))}</p>
            <button class="btn ghost block" type="button" id="lgBot">${esc(t('loginViaBot'))}</button>
        </div>
        <button class="btn ghost block" type="button" id="lgLater">${esc(t(auto ? 'loginLaterBrowse' : 'loginLater'))}</button>
        <p class="muted small center">${esc(t('loginPrivacy'))}</p>`, { label: t('loginTitle') });

    const btn = sheet.querySelector('#lgShare');
    const help = sheet.querySelector('#lgHelp');
    let busy = false;
    const idle = () => { busy = false; btn.disabled = false; btn.classList.remove('loading'); };

    const run = async () => {
        if (busy) return;
        busy = true;
        btn.disabled = true;
        btn.classList.add('loading');
        try {
            const profile = await shareAndLink({ reverify });
            if (!profile) {
                idle();
                // Declined the first-launch popup: let them look at the menu;
                // login comes back at checkout and in the profile tab.
                if (auto) { closeSheet(); ctx.toast(t('loginLaterHint')); }
                return;
            }
            store.session = { ...store.session, profile };
            store.setSession(store.session);
            tg.haptic('success');
            closeSheet();
            ctx.toast(profile.discount_pct > 0 ? t('foundCardDiscount', { pct: pct(profile.discount_pct) }) : t('loggedIn'));
            tg.requestWriteAccess();
            if (then) then(); else ctx.rerender();
        } catch (e) {
            idle();
            if (['contact_timeout', 'telegram_required'].includes(e.code) && store.settings.bot) { help.hidden = false; return; }
            ctx.toast(errorText(e.code || 'internal'), 'error');
        }
    };

    btn.addEventListener('click', run);
    sheet.querySelector('#lgLater').addEventListener('click', () => { closeSheet(); if (auto) ctx.toast(t('loginLaterHint')); });
    sheet.querySelector('#lgBot').addEventListener('click', () => {
        // The bot answers with a «Send my number» keyboard; once the contact
        // arrives it links the account and sends a button back into the app.
        tg.openTelegramLink(`https://t.me/${store.settings.bot}?start=phone`);
        tg.close();
    });
    if (auto) run();
}

/**
 * @returns profile, or null when the guest declined
 * @param {object} deps injectable for tests
 */
export async function shareAndLink(deps = {}) {
    const { request = () => tg.requestContact(), contact = (s) => api.contact(s), session = () => api.session(),
        wait = sleep, now = () => Date.now(), timeoutMs = CONTACT_WAIT_MS, reverify = false } = deps;

    let answer = null;
    request().then((r) => { answer = r; }, () => { answer = { shared: false, signed: null }; });

    const deadline = now() + timeoutMs;
    while (now() < deadline) {
        if (answer) {
            if (answer.unsupported) { const e = new Error('unsupported'); e.code = 'telegram_required'; throw e; }
            if (!answer.shared) return null;
            if (answer.signed) return (await contact(answer.signed)).profile;
            // Shared, but the contact went to the bot chat only: keep polling.
        }
        await wait(POLL_EVERY_MS);
        if (answer && (!answer.shared || answer.signed)) continue;
        // While the popup is open nothing to look up yet; once shared (or if
        // the client never answers) the webhook may already have linked us.
        if (answer?.shared || (!answer && !reverify)) {
            let s = null;
            try { s = await session(); } catch (_) { /* transient: next tick */ }
            if (s && s.profile && ((!answer && !reverify) || (answer?.shared && !answer.signed))) return s.profile;
        }
    }
    const e = new Error('timeout'); e.code = 'contact_timeout'; throw e;
}
