// Order tracking: a countdown ring (minutes to the door / to «ready»),
// each dish with its kitchen state from Kitchen Kit, the steps, and the
// details. Polls while the order is moving; the bot messages the guest at
// every step too, so the Mini App can be closed.

'use strict';

import { api } from '../core/api.js';
import { esc, vnd, hhmm, pct, qty as fmtQty, dishName } from '../core/format.js';
import { thumb, icon } from '../core/ui.js';
import { t, errorText, lang } from '../core/i18n.js';
import { tg } from '../core/tg.js';
import { openOnMap } from '../core/map.js';
import { cancelOrder } from './pay.js';

const POLL_MS = 8000;
const FINAL = new Set(['done', 'canceled', 'failed']);

/** «Open on map»: the order's own point, the same pair the courier gets. */
export function onTrackClick(e, root, ctx, params) {
    // Unpaid QR order: back to the cart to change it or pay another way.
    const cancel = e.target.closest('[data-act="cancel"]');
    if (cancel) { cancelOrder(cancel, ctx, { id: Number(cancel.dataset.id) }); return true; }
    if (!e.target.closest('[data-act="map"]')) return false;
    if (params.order?.point) openOnMap(params.order.point, { title: t('deliveryPoint') });
    return true;
}

export function renderTrack(root, ctx, params) {
    let order = params.order || null;
    let stopped = false;

    const draw = () => {
        if (!order) { root.innerHTML = `<div class="empty pad-top">${esc(t('loading'))}</div>`; return; }
        root.innerHTML = html(order, ctx);
        tg.mainButton(order.stage === 'await_payment' ? t('goToPayment') : null,
            () => ctx.go('pay', { id: order.id, order }));
    };

    const poll = async () => {
        if (stopped) return;
        if (!document.hidden) {
            try {
                const r = await api.order(params.id);
                if (stopped) return;
                const changed = !order || r.order.stage !== order.stage;
                order = r.order;
                params.order = order;
                if (changed && order.stage === 'ready') tg.haptic('success');
                draw();
            } catch (e) {
                if (!order) root.innerHTML = `<div class="empty pad-top">${esc(errorText(e.code))}</div>`;
            }
        }
        if (!stopped && !(order && FINAL.has(order.stage))) setTimeout(poll, POLL_MS);
    };

    draw();
    poll();
    return () => { stopped = true; };
}

function ring(order) {
    const r = 48, c = 2 * Math.PI * r;
    let fill, big, small;
    if (order.stage === 'done') { fill = 1; big = icon.check.replace('width="16" height="16"', 'width="34" height="34"'); small = ''; }
    else if (order.stage === 'canceled' || order.stage === 'failed') { fill = 0; big = '—'; small = ''; }
    else if (order.stage === 'cooking') { fill = Math.max(0.04, order.progress || 0); big = String(order.eta_min ?? '—'); small = t('min'); }
    else if (order.stage === 'ready') { fill = 1; big = order.mode === 'pickup' ? icon.check.replace('width="16" height="16"', 'width="34" height="34"') : String(order.eta_min ?? '—'); small = order.mode === 'pickup' ? '' : t('min'); }
    else { fill = 0.02; big = order.eta_min != null ? String(order.eta_min) : '—'; small = order.eta_min != null ? t('min') : ''; }
    const done = order.stage === 'done' || (order.stage === 'ready' && order.mode === 'pickup');
    return `<div class="ring${done ? ' done' : ''}"><svg viewBox="0 0 112 112" aria-hidden="true">
        <circle class="bgc" cx="56" cy="56" r="${r}" fill="none" stroke-width="9"/>
        <circle class="fgc" cx="56" cy="56" r="${r}" fill="none" stroke-width="9" stroke-linecap="round"
            stroke-dasharray="${c.toFixed(1)}" stroke-dashoffset="${(c * (1 - fill)).toFixed(1)}"/></svg>
        <div class="in"><b class="num">${big}</b>${small ? `<span>${esc(small)}</span>` : ''}</div></div>`;
}

function titles(o) {
    const delivery = o.mode === 'delivery';
    const at = o.eta && hhmm(o.eta) ? t('etaWindow', { time: hhmm(o.eta) }) : '';
    switch (o.stage) {
        case 'await_payment': return [t('stAwaitPay'), t('stAwaitPaySub')];
        case 'confirming':    return [t('stConfirming'), at ? t(delivery ? 'deliverBy' : 'readyBy', { time: at }) : t('stConfirmingSub')];
        // The ring shows minutes to the door (delivery) / to ready (pickup);
        // the kitchen's own remaining time goes in the subtitle, so the two
        // numbers never compete.
        case 'cooking':       return [t('stCooking'), [at ? t(delivery ? 'deliverBy' : 'readyBy', { time: at }) : '', delivery && o.kitchen_min ? t('kitchenLeft', { min: o.kitchen_min }) : ''].filter(Boolean).join(' · ')];
        case 'ready':         return delivery ? [t('stReadyDelivery'), at ? t('deliverBy', { time: at }) : ''] : [t('stReadyPickup'), t('stReadyPickupSub')];
        case 'done':          return [t('stDone'), t('stDoneSub', { id: o.id })];
        case 'canceled':      return [t('stCanceled'), t('stCanceledSub')];
        default:              return [t('stFailed'), t('stFailedSub')];
    }
}

const STAGE_PILL = {
    await_payment: 'warn', confirming: 'info', cooking: 'gold', ready: 'ok', done: 'mute', canceled: 'bad', failed: 'bad',
};

function html(o) {
    const [title, sub] = titles(o);
    const steps = [
        t('stepPlaced'),
        o.pay_method === 'qr' ? t('stepPaid') : t('stepAccepted'),
        t('stepCooking'),
        t('stepReady'),
        o.mode === 'delivery' ? t('stepDelivered') : t('stepHanded'),
    ];
    // The step the order is on right now; everything before it is done.
    const current = {
        await_payment: 1,
        confirming: o.pay_method === 'qr' && o.paid ? 2 : 1,
        cooking: 2,
        ready: 4,
        done: steps.length,
    }[o.stage] ?? -1;
    const showDishes = o.accepted && (o.dishes || []).length && !['canceled', 'failed'].includes(o.stage);

    return `
        <div class="group track-hero pad-top">${ring(o)}
            <div class="t"><span class="pill ${STAGE_PILL[o.stage] || 'mute'}"><span class="d"></span>${esc(t('stage_' + o.stage))}</span>
            <h2>${esc(title)}</h2>${sub ? `<span class="muted small">${esc(sub)}</span>` : ''}</div></div>
        ${showDishes ? `<div><div class="eyebrow pad-x">${esc(t('kitchenByDish'))}</div><div class="group">${o.dishes.map((d) => {
            const chip = d.state === 'ready' ? `<span class="pill ok">${esc(t('dishReady'))}</span>`
                : d.state === 'cooking' ? `<span class="pill gold num">~${d.remaining_min} ${esc(t('min'))}</span>`
                : `<span class="pill mute">${esc(t('dishQueued'))}</span>`;
            const w = Math.round((d.state === 'ready' ? 1 : d.progress || 0) * 100);
            return `<div class="dish${d.state === 'ready' ? ' ready' : ''}">${thumb({ name: d.name, photo: d.photo })}
                <div class="grow0"><b>${esc(dishName(d.name, lang()))}${Number(d.qty) > 1 ? ' × ' + fmtQty(d.qty) : ''}</b><div class="bar"><i style="width:${w}%"></i></div></div>${chip}</div>`;
        }).join('')}</div></div>` : ''}
        <div class="group steps">${steps.map((name, i) => `<div class="step ${i < current ? 'done' : i === current ? 'now' : ''}">
            <div class="rail"><b></b><span></span></div><div class="txt"><b>${esc(name)}</b></div></div>`).join('')}</div>
        <div class="group">
            <div class="rowbtn static"><span class="k">${esc(o.mode === 'delivery' ? t('where') : t('pickup'))}</span><span class="v"><b>${esc(o.mode === 'delivery' ? o.address : t('atRestaurant'))}</b>${o.point ? `<span class="num">${esc(o.point.text)}</span>` : ''}</span></div>
            ${o.point ? `<button class="rowbtn" type="button" data-act="map"><span class="v"><b>${icon.pin} ${esc(t('openOnMap'))}</b></span></button>` : ''}
            ${o.scheduled_at || o.eta ? `<div class="rowbtn static"><span class="k">${esc(t('when'))}</span><span class="v"><b>${esc(t('atTime', { time: t('etaWindow', { time: hhmm(o.scheduled_at || o.eta) }) }))}</b></span></div>` : ''}
            <div class="rowbtn static"><span class="k">${esc(t('payment'))}</span><span class="v"><b class="num">${vnd(o.amount_vnd)}</b>
                <span class="wrap">${esc(o.pay_method === 'qr' ? (o.paid ? t('paidByTransfer') : t('waitingTransfer')) : o.pay_method === 'wallet' ? t('payDeposit') : (o.mode === 'delivery' ? t('payCashCourier') : t('payCashTill')))}${o.discount_pct > 0 ? ' · ' + esc(t('withDiscount', { pct: pct(o.discount_pct) })) : ''}${o.mode !== 'delivery' ? '' : o.delivery_fee_vnd > 0 ? ' · ' + esc(t('plusDelivery', { fee: vnd(o.delivery_fee_vnd) })) : o.delivery_fee_known === false ? ' · ' + esc(t('deliveryFee')) + ': ' + esc(t('feeByManager')) : ' · ' + esc(t('freeDelivery'))}</span></span></div>
        </div>
        ${o.can_cancel ? `<button class="link small center-link muted-link" type="button" data-act="cancel" data-id="${o.id}">${esc(t('changeOrder'))}</button>` : ''}
        <p class="note">${esc(t('trackNote'))}</p>`;
}
