// «Your order»: cart and checkout on one screen. Every choice is a row
// that opens a sheet (how / when / payment / note), totals at the bottom,
// the Telegram MainButton is the next step:
//   not logged in → «Log in and continue»;
//   delivery without address → «Add a delivery address»;
//   under the minimum → disabled with the reason;
//   otherwise → «Pay · 351 000 ₫» / «Place order · …».

'use strict';

import { store } from '../core/store.js';
import { api } from '../core/api.js';
import { esc, vnd, pct, qty as fmtQty, isMapsLink } from '../core/format.js';
import { icon, openSheet, closeSheet, thumb } from '../core/ui.js';
import { t, errorText } from '../core/i18n.js';
import { tg } from '../core/tg.js';
import { lineSum, lineLabel } from '../core/cart.js';
import { openLogin } from './login.js';

let submitting = false;

export function renderCheckout(root, ctx) {
    const c = store.checkout;
    const s = store.settings;

    if (!store.cart.length) {
        root.innerHTML = `<div class="empty pad-top"><b>${esc(t('emptyOrder'))}</b><button class="btn primary sm" type="button" data-go="menu">${esc(t('openMenu'))}</button></div>`;
        tg.mainButton(null);
        return;
    }

    const tot = store.totals();
    const addr = (store.profile?.addresses || []).find((a) => a.id === c.addressId);
    const newAddr = !addr && c.newAddress ? c.newAddress : null;
    ensureQuote(ctx);
    const q = store.quote && store.quote.key === store.addressKey() ? store.quote : null;

    const lines = store.cart.map((l, i) => {
        const p = store.product(l.product_id);
        const sum = lineSum(p, l) ?? 0;
        // Same price the menu showed: with the guest discount, the full price struck through.
        const off = store.discountPct() > 0 && !p?.no_discount ? store.discountPct() : 0;
        const price = off ? `${vnd(Math.round(sum * (100 - off) / 100))} <s>${vnd(sum)}</s>` : vnd(sum);
        return `<div class="line">${thumb(p)}<div class="grow0"><b>${esc(lineLabel(p, l))}</b>
            ${l.comment ? `<div class="mods">${esc(l.comment)}</div>` : ''}<div class="lp num">${price}</div></div>
            <div class="stepper"><button type="button" data-cq="${i}" data-d="-1" aria-label="${esc(t('less'))}">−</button><span class="num">${fmtQty(l.count)}</span><button type="button" data-cq="${i}" data-d="1" aria-label="${esc(t('more'))}">+</button></div></div>`;
    }).join('');

    const whereHtml = c.mode === 'pickup'
        ? `<b>${esc(s.restaurant || 'Veranda')}</b><span>${esc(t('pickupHint'))}</span>`
        : addr
            ? `<b>${esc(isMapsLink(addr.line) ? t('mapPinAddress') : addr.line)}</b><span>${esc([addr.details, addr.comment].filter(Boolean).join(' · ') || t('savedAddress'))}</span>`
            : newAddr
                ? `<b>${esc(newAddr.address)}</b><span>${esc([newAddr.apartment, newAddr.note].filter(Boolean).join(' · ') || t('newAddress'))}</span>`
                : `<b class="accent">${esc(t('addAddress'))}</b>`;

    const quoteLine = c.mode !== 'delivery' || (!addr && !newAddr) ? ''
        : !q || q.loading ? `<div class="between muted"><span>${esc(t('deliveryFee'))}</span><span>${esc(t('calculating'))}</span></div>`
        : q.available ? `<div class="between"><span>${esc(t('deliveryFee'))}</span><span class="num">${vnd(q.fee_vnd)} · ${esc(t('toCourier'))}</span></div>`
        : q.reason === 'out_of_zone' ? `<div class="between bad"><span>${esc(t('deliveryFee'))}</span><span>${esc(t('outOfZone'))}</span></div>`
        : q.reason === 'geocode_failed' ? `<div class="between bad"><span>${esc(t('deliveryFee'))}</span><span>${esc(t('addressNotFound'))}</span></div>`
        : `<div class="between muted"><span>${esc(t('deliveryFee'))}</span><span>${esc(t('feeByManager'))}</span></div>`;

    const rows = [
        ['mode', c.mode === 'pickup' ? t('pickup') : t('delivery'), whereHtml],
        ['time', t('when'), c.time === 'asap'
            ? `<b>${esc(t('asap'))}</b><span>${esc(t('asapHint'))}</span>`
            : `<b>${esc(t('atTime', { time: c.time }))}</b><span>${esc(t('today'))}</span>`],
        ['pay', t('payment'), c.pay === 'qr'
            ? `<b>${esc(t('payQr'))}</b><span>${esc(t('payQrHint'))}</span>`
            : `<b>${esc(c.mode === 'delivery' ? t('payCashCourier') : t('payCashTill'))}</b><span>${esc(t('payCashHint'))}</span>`],
        ['comment', t('wishes'), c.comment ? `<b class="normal">${esc(c.comment)}</b>` : `<span>${esc(t('wishesHint'))}</span>`],
    ];

    const min = Number(s.min_order_vnd) || 0;
    const belowMin = min > 0 && tot.subtotal < min;

    root.innerHTML = `<h1 class="pad-top">${esc(t('yourOrder'))}</h1>
        <div class="group">${lines}</div>
        <div class="group">${rows.map(([k, label, v]) => `<button class="rowbtn" type="button" data-act="${k}"><span class="k">${esc(label)}</span><span class="v">${v}</span>${icon.chevR}</button>`).join('')}</div>
        <div class="group totals">
            <div class="between"><span>${esc(t('dishes'))}</span><span class="num">${vnd(tot.subtotal)}</span></div>
            ${tot.discount > 0 ? `<div class="between ok"><span>${esc(t('guestDiscount', { pct: pct(store.discountPct()) }))}</span><span class="num">−${vnd(tot.discount)}</span></div>`
                : store.profile ? '' : `<div class="between"><span class="muted">${esc(t('guestDiscountShort'))}</span><button class="link small" type="button" data-act="login">${esc(t('loginCheck'))}</button></div>`}
            ${quoteLine}
            <div class="between grand"><span>${esc(c.mode === 'delivery' ? t('totalFood') : t('total'))}</span><span class="num">${vnd(tot.total)}</span></div>
        </div>
        ${belowMin ? `<p class="note bad">${esc(t('minOrder', { sum: vnd(min) }))}</p>` : ''}
        ${c.mode === 'delivery' ? `<p class="note">${esc(t('deliveryNote'))}</p>` : ''}`;

    if (submitting) tg.mainButton(t('sending'), () => {}, { active: false, progress: true });
    else if (!store.profile) tg.mainButton(t('loginContinue'), () => openLogin(ctx, { then: () => ctx.rerender() }));
    else if (c.mode === 'delivery' && !addr && !newAddr) tg.mainButton(t('addAddress'), () => openMode(ctx, () => ctx.rerender()));
    else if (belowMin) tg.mainButton(t('minOrderShort', { sum: vnd(min) }), () => {}, { active: false });
    else if (q && !q.loading && !q.available && q.reason === 'out_of_zone') tg.mainButton(t('outOfZone'), () => openMode(ctx, () => ctx.rerender()), { active: true });
    // No pay button until the new address is checked, and none for an address nobody can find.
    else if (c.mode === 'delivery' && (!q || q.loading)) tg.mainButton(t('calculating'), () => {}, { active: false, progress: true });
    else if (c.mode === 'delivery' && q && !q.available && q.reason === 'geocode_failed') tg.mainButton(t('fixAddress'), () => openMode(ctx, () => ctx.rerender()), { active: true });
    else tg.mainButton(`${c.pay === 'qr' ? t('pay') : t('placeOrder')} · ${vnd(tot.total)}`, () => submit(ctx));
}

/** Fetch a delivery quote when the address changed (debounced by key). */
function ensureQuote(ctx) {
    const key = store.addressKey();
    if (!key || (store.quote && store.quote.key === key)) return;
    store.quote = { key, loading: true };
    const payload = store.checkout.addressId ? { address_id: store.checkout.addressId } : { address: store.checkout.newAddress };
    api.quote(payload).then((r) => {
        if (store.quote?.key !== key) return;
        store.quote = { key, loading: false, ...r.quote };
        if (ctx.current() === 'checkout') ctx.rerender();
    }).catch(() => {
        if (store.quote?.key !== key) return;
        store.quote = { key, loading: false, available: false, reason: 'unavailable' };
        if (ctx.current() === 'checkout') ctx.rerender();
    });
}

async function submit(ctx) {
    if (submitting) return;
    submitting = true;
    ctx.rerender();
    try {
        const r = await api.place(store.orderPayload());
        store.clearCart();
        tg.haptic('success');
        ctx.go(r.order.stage === 'await_payment' ? 'pay' : 'track', { id: r.order.id, order: r.order }, { replace: true });
    } catch (e) {
        if (e.code === 'login_required') openLogin(ctx, { then: () => ctx.rerender() });
        else if (e.code === 'menu_changed') { await ctx.reloadMenu(); ctx.toast(t('menuChanged'), 'error'); }
        else ctx.toast(errorText(e.code), 'error');
    } finally {
        submitting = false;
        if (ctx.current() === 'checkout') ctx.rerender();
    }
}

// ── Sheets ───────────────────────────────────────────────────────────

/** How to get the order: delivery (saved / new address) or pickup. */
export function openMode(ctx, after) {
    const c = store.checkout;
    const s = store.settings;
    const saved = store.profile?.addresses || [];
    const sheet = openSheet(`<div class="grab"></div><h2>${esc(t('howToGet'))}</h2>
        ${s.pickup ? `<div class="seg" id="shMode" role="group">
            <button type="button" data-m="delivery" aria-pressed="${c.mode === 'delivery'}">${esc(t('delivery'))}</button>
            <button type="button" data-m="pickup" aria-pressed="${c.mode === 'pickup'}">${esc(t('pickup'))}</button></div>` : ''}
        <div id="shDel" ${c.mode === 'delivery' ? '' : 'hidden'}>
            ${saved.length ? `<div class="eyebrow">${esc(t('savedAddresses'))}</div>${saved.map((a) => `
                <label class="opt"><input type="radio" name="addr" value="${a.id}" ${a.id === c.addressId ? 'checked' : ''}>
                <span class="grow">${esc(isMapsLink(a.line) ? t('mapPinAddress') : a.line)}<small>${esc([a.details, a.comment].filter(Boolean).join(' · '))}</small></span></label>`).join('')}` : ''}
            ${c.newAddress && !c.addressId ? `<label class="opt"><input type="radio" name="addr" value="new" checked>
                <span class="grow">${esc(c.newAddress.address)}<small>${esc(t('newAddress'))}</small></span></label>` : ''}
            <button class="btn ghost block" type="button" id="shNew">${icon.pin} ${esc(t('newAddressBtn'))}</button>
        </div>
        <p id="shPick" class="muted" ${c.mode === 'pickup' ? '' : 'hidden'}>${esc(s.restaurant || 'Veranda')}. ${esc(t('pickupInfo'))}</p>
        <button class="btn primary block" type="button" id="shDone">${esc(t('done'))}</button>`, { onClose: after });

    sheet.querySelector('#shMode')?.addEventListener('click', (e) => {
        const b = e.target.closest('[data-m]');
        if (!b) return;
        c.mode = b.dataset.m;
        sheet.querySelectorAll('#shMode button').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
        sheet.querySelector('#shDel').hidden = c.mode !== 'delivery';
        sheet.querySelector('#shPick').hidden = c.mode !== 'pickup';
        tg.haptic('select');
        store.save();
    });
    sheet.addEventListener('change', (e) => {
        if (e.target.name !== 'addr') return;
        if (e.target.value === 'new') { c.addressId = null; } else { c.addressId = Number(e.target.value); }
        store.save();
    });
    sheet.querySelector('#shNew').addEventListener('click', () => openNewAddress(ctx, after));
    sheet.querySelector('#shDone').addEventListener('click', () => closeSheet());
}

function openNewAddress(ctx, after) {
    const prev = store.checkout.newAddress || {};
    // A map point (from GPS or a Google Maps link) is what the courier and
    // the delivery fee use; the text line stays editable for people.
    let pin = prev.lat != null && prev.lng != null ? { lat: prev.lat, lng: prev.lng } : null;
    const sheet = openSheet(`<div class="grab"></div><h2>${esc(t('newAddress'))}</h2>
        <div class="loc-row">
            <button class="btn primary" type="button" id="naHere">${icon.pin || ''}<span>${esc(t('locHere'))}</span></button>
            <button class="btn ghost" type="button" id="naLink">${esc(t('locLink'))}</button>
        </div>
        <div class="field" id="naLinkBox" hidden><label for="naLinkIn">${esc(t('locLinkLabel'))}</label>
            <input id="naLinkIn" inputmode="url" autocomplete="off" placeholder="https://maps.app.goo.gl/…"></div>
        <p class="muted small" id="naPin" ${pin ? '' : 'hidden'}>${esc(t('locPinned'))}</p>
        <div class="field"><label for="naLine">${esc(t('street'))}</label>
            <input id="naLine" value="${esc(prev.address || '')}" autocomplete="street-address" maxlength="160" placeholder="Tran Phu 86, Nha Trang"></div>
        <div class="field"><label for="naApt">${esc(t('apartment'))}</label>
            <input id="naApt" value="${esc(prev.apartment || '')}" maxlength="80" placeholder="${esc(t('apartmentHint'))}"></div>
        <div class="field"><label for="naNote">${esc(t('howToFind'))}</label>
            <input id="naNote" value="${esc(prev.note || '')}" maxlength="120" placeholder="${esc(t('howToFindHint'))}"></div>
        <p class="muted small">${esc(t('addressSavedNote'))}</p>
        <button class="btn primary block" type="button" id="naSave">${esc(t('saveAddress'))}</button>`, { onClose: after });
    // The checkout's «Pay» button must not stay live under this form with
    // the old address and sum; the checkout puts it back when the sheet closes.
    tg.mainButton(null);
    const line = sheet.querySelector('#naLine');
    const pinNote = sheet.querySelector('#naPin');
    // The pin belongs to the street text it came with: if the guest rewrites
    // the street, the old coordinates would send the courier elsewhere.
    let pinnedText = pin ? line.value.trim() : null;
    const dropPin = () => {
        if (!pin) return;
        pin = null; pinnedText = null;
        pinNote.textContent = t('locPinDropped');
        pinNote.hidden = false;
    };
    const setPin = (loc) => {
        pin = { lat: loc.lat, lng: loc.lng };
        line.value = loc.address || line.value;
        pinnedText = line.value.trim();
        pinNote.textContent = t(loc.exact === false ? 'locApprox' : 'locPinned');
        pinNote.hidden = false;
        if (loc.exact === false) sheet.querySelector('#naApt').focus();
        tg.haptic('success');
    };
    // Only the latest lookup may land, and not over what the guest typed
    // meanwhile; the same request twice (paste + change) runs once.
    let seq = 0;
    let inflight = '';
    const locate = async (btn, payload) => {
        const key = JSON.stringify(payload);
        if (key === inflight) return false;
        const mine = ++seq;
        inflight = key;
        const typedBefore = line.value;
        btn.disabled = true; btn.classList.add('loading');
        try {
            const r = await api.locate(payload);
            if (mine !== seq || line.value !== typedBefore) return false; // stale, or the guest kept typing
            setPin(r.location);
            return true;
        } catch (e) {
            if (mine === seq) ctx.toast(errorText(e.code || 'internal'), 'error');
            return false;
        } finally {
            if (mine === seq) inflight = '';
            btn.disabled = false; btn.classList.remove('loading');
        }
    };
    sheet.querySelector('#naHere').addEventListener('click', async (e) => {
        const btn = e.currentTarget;
        btn.disabled = true; btn.classList.add('loading');
        const here = await tg.location();
        btn.disabled = false; btn.classList.remove('loading');
        if (here.error) {
            ctx.toast(t(here.error === 'denied' ? 'locDenied' : 'locUnavailable'), 'error');
            if (here.settings) tg.openLocationSettings();
            return;
        }
        locate(btn, { lat: here.lat, lng: here.lng });
    });
    const linkBox = sheet.querySelector('#naLinkBox');
    const linkIn = sheet.querySelector('#naLinkIn');
    sheet.querySelector('#naLink').addEventListener('click', async () => {
        linkBox.hidden = false;
        // One tap when the link is already copied (most guests come from the Maps share button).
        try {
            const clip = navigator.clipboard && await navigator.clipboard.readText();
            if (clip && /https?:\/\/\S*(goo\.gl|google\.)/i.test(clip)) { linkIn.value = clip.trim(); }
        } catch (_) { /* clipboard not allowed: the guest pastes by hand */ }
        if (linkIn.value) linkIn.dispatchEvent(new Event('change')); else linkIn.focus();
    });
    const tryLink = async (text) => {
        if (!/https?:\/\//i.test(text)) return;
        if (await locate(linkIn, { link: text })) { linkBox.hidden = true; linkIn.value = ''; }
    };
    linkIn.addEventListener('change', () => tryLink(linkIn.value.trim()));
    linkIn.addEventListener('paste', () => setTimeout(() => tryLink(linkIn.value.trim()), 0));
    // A link pasted straight into the street field works too.
    // A link pasted straight into the street field works too. Android
    // keyboards often insert from the clipboard strip without a «paste»
    // event, so watch input as well.
    const linkInLine = () => {
        const m = line.value.match(/https?:\/\/\S+/i);
        if (!m || !isMapsLink(m[0])) return false;
        line.value = line.value.replace(m[0], '').trim();
        return locate(line, { link: m[0] });
    };
    line.addEventListener('paste', () => setTimeout(linkInLine, 0));
    line.addEventListener('input', (e) => {
        // Only whole insertions (clipboard strip, autofill), not a URL being typed letter by letter.
        const bulk = e.inputType === 'insertFromPaste' || e.inputType === 'insertReplacementText' || (e.data && e.data.length > 8);
        if (bulk && isMapsLink(line.value)) { linkInLine(); return; }
        // A different street than the pin was found for: the pin no longer applies.
        if (pinnedText !== null && line.value.trim() !== pinnedText) dropPin();
    });

    sheet.querySelector('#naSave').addEventListener('click', async () => {
        if (isMapsLink(line.value) && !(await linkInLine())) return;
        const address = sheet.querySelector('#naLine').value.trim();
        if (address.length < 4) {
            sheet.querySelector('#naLine').focus();
            ctx.toast(t('addressTooShort'), 'error');
            return;
        }
        store.checkout.newAddress = {
            address,
            apartment: sheet.querySelector('#naApt').value.trim(),
            note: sheet.querySelector('#naNote').value.trim(),
            ...(pin ? { lat: pin.lat, lng: pin.lng } : {}),
        };
        store.checkout.addressId = null;
        store.checkout.mode = 'delivery';
        store.save();
        closeSheet();
    });
}

function openTime(ctx) {
    const c = store.checkout;
    const lead = Number(store.settings.min_lead_min) || 40;
    const now = new Date(new Date().toLocaleString('en-US', { timeZone: 'Asia/Ho_Chi_Minh' }));
    const first = Math.ceil((now.getHours() * 60 + now.getMinutes() + lead) / 30) * 30;
    const slots = [];
    for (let m = first; m < 23 * 60 && slots.length < 12; m += 30) {
        slots.push(String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0'));
    }
    const sheet = openSheet(`<div class="grab"></div><h2>${esc(t('when'))}</h2>
        <label class="opt"><input type="radio" name="t" value="asap" ${c.time === 'asap' ? 'checked' : ''}>
            <span class="grow">${esc(t('asap'))}<small>${esc(t('asapLong'))}</small></span></label>
        ${slots.length ? `<div class="eyebrow">${esc(t('toTimeToday'))}</div>
        <div class="slots">${slots.map((x) => `<button class="slot num" type="button" data-slot="${x}" aria-pressed="${c.time === x}">${x}</button>`).join('')}</div>` : ''}
        <button class="btn primary block" type="button" id="tDone">${esc(t('done'))}</button>`, { onClose: () => ctx.rerender() });
    sheet.addEventListener('change', (e) => {
        if (e.target.name !== 't') return;
        c.time = 'asap';
        sheet.querySelectorAll('.slot').forEach((x) => x.setAttribute('aria-pressed', 'false'));
    });
    sheet.querySelector('.slots')?.addEventListener('click', (e) => {
        const b = e.target.closest('.slot');
        if (!b) return;
        c.time = b.dataset.slot;
        sheet.querySelectorAll('.slot').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
        sheet.querySelector('input[name=t]').checked = false;
        tg.haptic('select');
    });
    sheet.querySelector('#tDone').addEventListener('click', () => { store.save(); closeSheet(); });
}

function openPay(ctx) {
    const c = store.checkout;
    const s = store.settings;
    const opts = [];
    if (s.qr) opts.push(['qr', t('payQr'), t('payQrLong')]);
    if (s.cash) opts.push(['cash', c.mode === 'delivery' ? t('payCashCourier') : t('payCashTill'), t('payCashHint')]);
    const sheet = openSheet(`<div class="grab"></div><h2>${esc(t('payment'))}</h2>
        ${opts.map(([v, name, hint]) => `<label class="opt"><input type="radio" name="p" value="${v}" ${c.pay === v ? 'checked' : ''}>
            <span class="grow">${esc(name)}<small>${esc(hint)}</small></span></label>`).join('')}
        <button class="btn primary block" type="button" id="pDone">${esc(t('done'))}</button>`, { onClose: () => ctx.rerender() });
    sheet.addEventListener('change', (e) => { if (e.target.name === 'p') { c.pay = e.target.value; store.save(); } });
    sheet.querySelector('#pDone').addEventListener('click', () => closeSheet());
}

function openComment(ctx) {
    const sheet = openSheet(`<div class="grab"></div><h2>${esc(t('wishesTitle'))}</h2>
        <textarea id="cmt" rows="3" maxlength="400" placeholder="${esc(t('wishesHint'))}">${esc(store.checkout.comment)}</textarea>
        <button class="btn primary block" type="button" id="cDone">${esc(t('done'))}</button>`, { onClose: () => ctx.rerender() });
    sheet.querySelector('#cDone').addEventListener('click', () => {
        store.checkout.comment = sheet.querySelector('#cmt').value.trim();
        store.save();
        closeSheet();
    });
}

export function onCheckoutClick(e, root, ctx) {
    const cq = e.target.closest('[data-cq]');
    if (cq) {
        store.change(Number(cq.dataset.cq), Number(cq.dataset.d));
        tg.haptic('select');
        ctx.rerender();
        return true;
    }
    const act = e.target.closest('[data-act]')?.dataset.act;
    if (!act) return false;
    if (act === 'mode') openMode(ctx, () => ctx.rerender());
    else if (act === 'time') openTime(ctx);
    else if (act === 'pay') openPay(ctx);
    else if (act === 'comment') openComment(ctx);
    else if (act === 'login') openLogin(ctx, { then: () => ctx.rerender() });
    else return false;
    return true;
}
