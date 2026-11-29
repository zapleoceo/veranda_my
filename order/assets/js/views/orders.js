// «My orders»: what is on the way now, then every past check of the
// guest's card — delivery and dine-in — with «Repeat».

'use strict';

import { store } from '../core/store.js';
import { api } from '../core/api.js';
import { esc, vnd, hhmm, shortDate, qty as fmtQty, dishName } from '../core/format.js';
import { thumb } from '../core/ui.js';
import { t, errorText, lang } from '../core/i18n.js';
import { tg } from '../core/tg.js';
import { openLogin } from './login.js';

let cache = null;

const FINAL = new Set(['done', 'canceled', 'failed']);
const STAGE_PILL = { await_payment: 'warn', confirming: 'info', cooking: 'gold', ready: 'ok', done: 'mute', canceled: 'bad', failed: 'bad' };

export function renderOrders(root, ctx) {
    tg.mainButton(null);
    if (!store.profile) {
        root.innerHTML = `<h1 class="pad-top">${esc(t('myOrders'))}</h1>
            <div class="empty"><span>${esc(t('ordersLoginHint'))}</span><button class="btn primary sm" type="button" data-act="login">${esc(t('login'))}</button></div>`;
        return null;
    }
    const draw = () => {
        if (!cache) {
            root.innerHTML = `<h1 class="pad-top">${esc(t('myOrders'))}</h1>${'<div class="sk sk-card"></div>'.repeat(3)}`;
            return;
        }
        const { live, past } = cache;
        if (!live.length && !past.length) {
            root.innerHTML = `<h1 class="pad-top">${esc(t('myOrders'))}</h1><div class="empty">${esc(t('noOrders'))}</div>`;
            return;
        }
        const thumbs = (items) => `<div class="thumbs">${items.slice(0, 5).map((i) => thumb({ name: i.name, photo: i.photo })).join('')}${items.length > 5 ? `<span class="more num">+${items.length - 5}</span>` : ''}</div>`;
        const names = (items) => items.map((x) => dishName(x.name, lang()) + (Number(x.qty) > 1 ? ' × ' + fmtQty(x.qty) : '')).join(', ');
        const repeatBtn = (key, items) => items.some((x) => x.available !== false && store.product(x.product_id))
            ? `<div class="row-btns"><button class="btn sm" type="button" data-repeat="${key}">${esc(t('repeat'))}</button></div>` : '';
        const moving = live.filter((o) => !FINAL.has(o.stage));
        const finished = live.filter((o) => FINAL.has(o.stage));
        root.innerHTML = `<h1 class="pad-top">${esc(t('myOrders'))}</h1>
            ${moving.length ? `<div class="eyebrow pad-x">${esc(t('now'))}</div><div class="group">${moving.map((o) => `
                <button class="order" type="button" data-track="${o.id}">
                    <div class="top"><b>${esc(t('orderNo', { id: o.id }))}</b><span class="pill ${STAGE_PILL[o.stage] || 'mute'}"><span class="d"></span>${esc(t('stage_' + o.stage))}</span></div>
                    <div class="meta">${esc(hhmm(o.created_at))} · ${esc(o.mode === 'delivery' ? t('delivery') : t('pickup'))}${o.eta ? ' · ' + esc(t('byTime', { time: hhmm(o.eta) })) : ''}</div>
                    ${thumbs(o.items)}</button>`).join('')}</div>` : ''}
            ${finished.length || past.length ? `<div class="eyebrow pad-x">${esc(t('earlier'))}</div><div class="group">${finished.map((o) => `
                <div class="order">
                    <div class="top"><b>${esc(t('orderNo', { id: o.id }))}</b><b class="num">${vnd(o.amount_vnd)}</b></div>
                    <div class="meta">${esc(shortDate(o.created_at, lang()))} · ${esc(o.stage === 'done' ? (o.mode === 'delivery' ? t('delivery') : t('pickup')) : t('stage_' + o.stage))} · ${esc(names(o.items))}</div>
                    ${thumbs(o.items)}${repeatBtn('o' + o.id, o.items)}
                </div>`).join('')}${past.map((c, i) => `
                <div class="order">
                    <div class="top"><b>${esc(c.kind === 'hall' ? t('checkHall') : c.kind === 'pickup' ? t('pickup') : t('delivery'))}</b><b class="num">${vnd(c.sum_vnd)}</b></div>
                    <div class="meta">${esc(shortDate(c.closed_at, lang()))} · ${esc(names(c.items))}</div>
                    ${thumbs(c.items)}${repeatBtn('p' + i, c.items)}
                </div>`).join('')}</div>` : ''}`;
    };
    draw();
    api.orders().then((r) => {
        cache = { live: r.live || [], past: r.past || [] };
        if (ctx.current() === 'orders') draw();
    }).catch((e) => {
        if (!cache && ctx.current() === 'orders') root.innerHTML = `<h1 class="pad-top">${esc(t('myOrders'))}</h1><div class="empty">${esc(errorText(e.code))}</div>`;
    });
    return null;
}

export function onOrdersClick(e, root, ctx) {
    const tr = e.target.closest('[data-track]');
    if (tr) { ctx.go('track', { id: Number(tr.dataset.track) }); return true; }
    const rep = e.target.closest('[data-repeat]');
    if (rep && cache) {
        const key = rep.dataset.repeat;
        const c = key[0] === 'o'
            ? cache.live.find((o) => String(o.id) === key.slice(1))
            : cache.past[Number(key.slice(1))];
        if (!c) return true;
        let added = 0;
        for (const item of c.items) {
            const p = store.product(item.product_id);
            if (!p || (p.modifier_groups || []).length) continue; // variants must be chosen again
            store.add({ product_id: p.id, count: Math.max(1, Math.round(Number(item.qty) || 1)), modificator_id: 0, modifications: [], comment: '' });
            added++;
        }
        tg.haptic('medium');
        if (added) { ctx.toast(t('repeatAdded')); ctx.go('checkout'); }
        else ctx.toast(t('repeatNothing'), 'error');
        return true;
    }
    if (e.target.closest('[data-act="login"]')) { openLogin(ctx); return true; }
    return false;
}

export function resetOrdersCache() { cache = null; }
