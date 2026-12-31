// Payment by bank transfer, all inside the Mini App. No Vietnamese bank
// app takes a transfer from a link (dl.vietqr.io only opens the app, and a
// Mini App can open https only), so the QR is the payment: the guest saves
// it with Telegram's own download and scans it from the gallery in their
// bank. The screen polls the order and moves on by itself when SePay sees
// the transfer.

'use strict';

import { api } from '../core/api.js';
import { esc, vnd, hhmm } from '../core/format.js';
import { icon, openSheet, closeSheet } from '../core/ui.js';
import { t, errorText } from '../core/i18n.js';
import { tg } from '../core/tg.js';
import { copyText, selectText } from '../core/clipboard.js';
import { store } from '../core/store.js';

const POLL_MS = 4000;

export function renderPay(root, ctx, params) {
    const order = params.order;
    if (!order) { root.innerHTML = `<div class="empty pad-top">${esc(t('loading'))}</div>`; load(root, ctx, params); return null; }
    if (order.stage !== 'await_payment') { ctx.go('track', { id: order.id, order }, { replace: true }); return null; }
    const p = order.payment;

    // Everything inside the Mini App: no bank app takes a transfer from a
    // link (checked), so the QR itself is the payment. The guest saves it
    // with Telegram's own download and scans it from the gallery in their
    // bank — amount, account and reference fill in by themselves.
    root.innerHTML = `
        <div class="pay-head pad-top">
            <span class="muted small">${esc(t('orderNo', { id: order.id }))} · ${esc(t('transfer'))}</span>
            ${order.scheduled_at || order.eta ? `<span class="muted small">${esc(t(order.mode === 'delivery' ? 'deliverBy' : 'readyBy', { time: t('etaWindow', { time: hhmm(order.scheduled_at || order.eta) }) }))}</span>` : ''}
            <span class="big num">${vnd(order.amount_vnd)}</span>
            ${order.pay_until ? `<span class="pill warn num" id="payLeft">${icon.clock} ${esc(t('payLeft', { t: '…' }))}</span>` : ''}
        </div>
        ${p ? `
        <div class="qr-card">
            <div class="qr-frame"><img src="${esc(p.qr_plain_url || p.qr_url)}" alt="${esc(t('qrAlt'))}" width="200" height="200"><span class="qr-logo" aria-hidden="true"><svg viewBox="0 0 64 64" width="34" height="34"><rect width="64" height="64" rx="16" fill="#000"/><path d="M18 18h6l8 20 8-20h6L36 46h-8Z" fill="#B88746"/></svg></span></div>
            <div class="qr-meta"><span class="num">${esc(p.reference)} · ${esc(p.account_name || '')}</span><span class="vietqr">VietQR · NAPAS 247</span></div>
        </div>
        <button class="btn primary block" type="button" data-act="saveqr">${esc(t('saveQr'))}</button>
        <p class="pay-how">${esc(t('payHowTo'))}</p>
        <div class="pay-wait"><span class="dot" aria-hidden="true"></span><span class="grow">${esc(t('waitingTransfer'))}…</span><button class="link small" type="button" data-act="check">${esc(t('checkPaymentShort'))}</button></div>
        <details class="pay-qr"><summary>${esc(t('payDetails'))}</summary>
        <div class="group">
            <div class="copyrow"><div class="v"><small>${esc(t('reference'))}</small><b class="num">${esc(p.reference)}</b></div><button class="copy" type="button" data-copy="${esc(p.reference)}">${icon.copy} ${esc(t('copy'))}</button></div>
            <div class="copyrow"><div class="v"><small>${esc(t('account'))} · ${esc(p.account_name || '')}</small><b class="num">${esc(p.account)}</b></div><button class="copy" type="button" data-copy="${esc(p.account)}">${icon.copy} ${esc(t('copy'))}</button></div>
            <div class="copyrow"><div class="v"><small>${esc(t('amount'))}</small><b class="num">${vnd(order.amount_vnd)}</b></div><button class="copy" type="button" data-copy="${order.amount_vnd}">${icon.copy} ${esc(t('copy'))}</button></div>
        </div></details>`
        : `<p class="note">${esc(t('qrNotConfigured'))}</p>
        <div class="group wait"><span class="dot" aria-hidden="true"></span><div><b>${esc(t('waitingTransfer'))}</b></div></div>`}
        ${order.can_cancel ? `<button class="link small center-link muted-link" type="button" data-act="cancel">${esc(t('changeOrder'))}</button>` : ''}`;

    tg.mainButton(null);
    let stopped = false;
    // Time left to pay, ticking once a second.
    const left = root.querySelector('#payLeft');
    const until = order.pay_until ? Date.parse(order.pay_until) : 0;
    const tick = () => {
        if (!left) return;
        const s = Math.max(0, Math.round((until - Date.now()) / 1000));
        left.innerHTML = `${icon.clock} ${esc(s > 0 ? t('payLeft', { t: `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}` }) : t('payExpired'))}`;
        left.classList.toggle('bad', s <= 0);
    };
    tick();
    const clock = setInterval(tick, 1000);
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
    return () => { stopped = true; clearInterval(timer); clearInterval(clock); };
}

/**
 * «Change the order or payment»: an unpaid QR order is dropped (nothing is
 * in Poster yet) and its cart comes back, so checkout opens as it was.
 */
export async function cancelOrder(btn, ctx, order) {
    if (!(await tg.confirm(t('changeOrderAsk')))) return;
    btn.disabled = true;
    try {
        const r = await api.cancelOrder(order.id);
        if (Array.isArray(r.cart) && r.cart.length) { store.cart = r.cart; store.save(); }
        tg.haptic('success');
        ctx.go('menu');
        ctx.go('checkout');
    } catch (e) {
        btn.disabled = false;
        ctx.toast(errorText(e.code || 'internal'), 'error');
    }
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
    if (act === 'saveqr' && p) { saveQr(p, ctx); return true; }
    if (act === 'cancel' && params.order) { cancelOrder(e.target.closest('[data-act]'), ctx, params.order); return true; }
    if (act === 'check' && params.order) { checkNow(e.target.closest('[data-act]'), ctx, params.order); return true; }
    return false;
}


/**
 * Save the QR to the phone (Telegram's own download, Bot API 8.0+), so any
 * banking app can scan it «from gallery» on this same phone. Older clients
 * open the image instead.
 */
function saveQr(p, ctx) {
    const url = new URL(p.qr_url + '&dl=1', location.origin).href;
    const W = window.Telegram?.WebApp;
    if (W?.downloadFile && W.isVersionAtLeast?.('8.0')) {
        try {
            W.downloadFile({ url, file_name: `veranda-${p.reference}.png` }, (ok) => { if (ok) ctx.toast(t('qrSavedHint')); });
            return;
        } catch (_) { /* fall back to opening it */ }
    }
    tg.openLink(url);
    ctx.toast(t('saveQrHint'));
}
