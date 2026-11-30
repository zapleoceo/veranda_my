// Payment by bank transfer. The guest pays from the same phone the Mini App
// is open on, so the main action opens their banking app with the amount
// and reference filled in (VietQR deeplink). The QR is for paying from
// another phone; «Save QR» lets a banking app import it from the gallery.
// The screen polls the order and moves on by itself when SePay sees the
// transfer.

'use strict';

import { api } from '../core/api.js';
import { esc, vnd } from '../core/format.js';
import { icon, openSheet, closeSheet } from '../core/ui.js';
import { t, errorText } from '../core/i18n.js';
import { tg } from '../core/tg.js';
import { copyText, selectText } from '../core/clipboard.js';

const POLL_MS = 4000;

export function renderPay(root, ctx, params) {
    const order = params.order;
    if (!order) { root.innerHTML = `<div class="empty pad-top">${esc(t('loading'))}</div>`; load(root, ctx, params); return null; }
    if (order.stage !== 'await_payment') { ctx.go('track', { id: order.id, order }, { replace: true }); return null; }
    const p = order.payment;

    root.innerHTML = `
        <div class="pay-sum pad-top"><span class="muted small">${esc(t('orderNo', { id: order.id }))} · ${esc(t('transfer'))}</span>
            <span class="big num">${vnd(order.amount_vnd)}</span></div>
        ${p ? `
        ${bankButtons(p)}
        <div class="group wait"><span class="dot" aria-hidden="true"></span><div><b>${esc(t('waitingTransfer'))}</b><div class="small muted">${esc(t('prepayHint'))}</div></div></div>
        <button class="btn ghost block" type="button" data-act="check">${esc(t('checkPayment'))}</button>
        <div class="qr-wrap"><img src="${esc(p.qr_url)}" alt="${esc(t('qrAlt'))}" width="220" height="220"><small>${esc(t('qrHint'))}</small></div>
        <button class="btn ghost block" type="button" data-act="saveqr">${esc(t('saveQr'))}</button>
        <div class="group">
            <div class="copyrow"><div class="v"><small>${esc(t('reference'))}</small><b class="num">${esc(p.reference)}</b></div><button class="copy" type="button" data-copy="${esc(p.reference)}">${icon.copy} ${esc(t('copy'))}</button></div>
            <div class="copyrow"><div class="v"><small>${esc(t('account'))} · ${esc(p.account_name || '')}</small><b class="num">${esc(p.account)}</b></div><button class="copy" type="button" data-copy="${esc(p.account)}">${icon.copy} ${esc(t('copy'))}</button></div>
            <div class="copyrow"><div class="v"><small>${esc(t('amount'))}</small><b class="num">${vnd(order.amount_vnd)}</b></div><button class="copy" type="button" data-copy="${order.amount_vnd}">${icon.copy} ${esc(t('copy'))}</button></div>
        </div>` : `<p class="note">${esc(t('qrNotConfigured'))}</p>
        <div class="group wait"><span class="dot" aria-hidden="true"></span><div><b>${esc(t('waitingTransfer'))}</b></div></div>`}`;

    tg.mainButton(null);
    let stopped = false;
    const timer = setInterval(async () => {
        if (stopped || document.hidden) return;
        try {
            const r = await api.order(order.id);
            if (r.order.stage !== 'await_payment') {
                stopped = true;
                tg.haptic('success');
                ctx.toast(t('paymentReceived'));
                ctx.go('track', { id: order.id, order: r.order }, { replace: true });
            }
        } catch (_) { /* keep polling */ }
    }, POLL_MS);
    return () => { stopped = true; clearInterval(timer); };
}

/** «I paid»: the server asks SePay right now instead of waiting for the minute cron. */
async function checkNow(btn, ctx, order) {
    btn.disabled = true; btn.classList.add('loading');
    try {
        const r = await api.checkPayment(order.id);
        if (r.order.stage !== 'await_payment') {
            tg.haptic('success');
            ctx.toast(t('paymentReceived'));
            ctx.go('track', { id: order.id, order: r.order }, { replace: true });
            return;
        }
        ctx.toast(t('paymentNotYet'));
    } catch (e) {
        ctx.toast(errorText(e.code || 'internal'), 'error');
    } finally {
        btn.disabled = false; btn.classList.remove('loading');
    }
}

async function load(root, ctx, params) {
    try {
        const r = await api.order(params.id);
        if (ctx.current() === 'pay') ctx.go('pay', { id: params.id, order: r.order }, { replace: true });
    } catch (e) {
        root.innerHTML = `<div class="empty pad-top">${esc(errorText(e.code))}</div>`;
    }
}

export function onPayClick(e, root, ctx, params) {
    const copy = e.target.closest('[data-copy]');
    if (copy) {
        const v = copy.dataset.copy;
        copyText(v).then((ok) => {
            if (ok) { tg.haptic('light'); ctx.toast(t('copied', { v })); return; }
            // Not copied: select the value on screen for copying by hand.
            const target = copy.closest('.copyrow')?.querySelector('.v b');
            if (target) selectText(target);
            tg.haptic('warning');
            ctx.toast(t('copyByHand'), 'error');
        });
        return true;
    }
    const act = e.target.closest('[data-act]')?.dataset.act;
    const p = params.order?.payment;
    if (act === 'banks' && p) { openBanks(p, ctx); return true; }
    if (act === 'mybank' && p) {
        const b = myBank(p);
        if (b) openBank(b, ctx); else openBanks(p, ctx);
        return true;
    }
    if (act === 'saveqr' && p) { tg.openLink(p.qr_url); ctx.toast(t('saveQrHint')); return true; }
    if (act === 'check' && params.order) { checkNow(e.target.closest('[data-act]'), ctx, params.order); return true; }
    return false;
}

// There is no VietQR scheme every bank app registers, so the phone can't
// offer «apps that pay this»; each bank has its own link. The bank the guest
// picked once is remembered and opened in one tap next time.
const BANK_KEY = 'vr_bank';
const COLORS = { vcb: '#0b7a3e', tcb: '#d8262e', mb: '#1b3f94', bidv: '#1a6c7a', icb: '#0a4f9c', acb: '#1d4fa0', vpb: '#0e8a4f', tpb: '#6a2c8c', ocb: '#e3741d', vba: '#a51d36' };

function myBank(p) {
    let id = '';
    try { id = localStorage.getItem(BANK_KEY) || ''; } catch (_) { /* private mode */ }
    return (p.banks || []).find((b) => b.app === id) || null;
}

function bankButtons(p) {
    const b = myBank(p);
    if (!b) return `<button class="btn primary block" type="button" data-act="banks">${icon.bank} ${esc(t('payInBank'))}</button>`;
    return `<button class="btn primary block" type="button" data-act="mybank">${icon.bank} ${esc(t('payIn', { bank: b.name }))}</button>
        <button class="link small center-link" type="button" data-act="banks">${esc(t('otherBank'))}</button>`;
}

function openBank(b, ctx) {
    try { localStorage.setItem(BANK_KEY, b.app); } catch (_) { /* private mode */ }
    if (tg.platform === 'android') {
        // A Mini App can only open https; /order/bank hands the transfer to
        // the app by its package (dl.vietqr.io alone loses it on Android).
        const u = new URL(b.url);
        const q = new URLSearchParams({ app: b.app, am: u.searchParams.get('am') || '', tn: u.searchParams.get('tn') || '' });
        tg.openLink(`${location.origin}/order/bank?${q}`);
        return;
    }
    tg.openLink(b.url);
    if (!b.autofill) ctx.toast(t('enterByHand'));
}

function bankTile(b) {
    return `<button class="bank" type="button" data-app="${esc(b.app)}">
        <i style="background:${COLORS[b.app] || '#555'}">${esc(b.app.replace(/-\d+$/, '').toUpperCase())}</i>${esc(b.name)}</button>`;
}

function openBanks(p, ctx) {
    const banks = p.banks || [];
    const auto = banks.filter((b) => b.autofill);
    const manual = banks.filter((b) => !b.autofill);
    const sheet = openSheet(`<div class="grab"></div><h2>${esc(t('chooseBank'))}</h2>
        ${banks.length ? `
            ${auto.length ? `<p class="muted small">${esc(t('banksAutofill'))}</p><div class="banks">${auto.map(bankTile).join('')}</div>` : ''}
            ${manual.length ? `<p class="muted small banks-gap">${esc(t('banksManual'))}</p><div class="banks">${manual.map(bankTile).join('')}</div>` : ''}`
            : `<p class="note">${esc(t('noBankLinks'))}</p>`}`, { onClose: () => ctx.rerender?.() });
    sheet.addEventListener('click', (e) => {
        const el = e.target.closest('[data-app]');
        const b = el && banks.find((x) => x.app === el.dataset.app);
        if (!b) return;
        openBank(b, ctx); // remembers the bank before the screen redraws on close
        closeSheet();
    });
}

