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
import { mountPicker, openOnMap } from '../core/map.js';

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
    // Deposit on the Poster card: the server checks it again (minus open deposit checks).
    const deposit = Number(store.profile?.deposit_vnd) || 0;
    // A deposit choice remembered from an earlier order that this cart has
    // outgrown: quietly back to QR (or cash) instead of a standing error.
    if (c.pay === 'wallet' && tot.total > deposit) {
        c.pay = s.qr || !s.cash ? 'qr' : 'cash';
        store.save();
    }
    const addr =(store.profile?.addresses || []).find((a) => a.id === c.addressId);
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
            ? `<b>${esc(addr.label || (isMapsLink(addr.line) ? t('mapPinAddress') : addr.line))}</b><span>${esc([addr.label ? (isMapsLink(addr.line) ? t('mapPinAddress') : addr.line) : '', addr.details, addr.comment].filter(Boolean).join(' · ') || t('savedAddress'))}</span>`
            : newAddr
                ? `<b>${esc(newAddr.label || newAddr.address)}</b><span>${esc([newAddr.label ? newAddr.address : '', newAddr.apartment, newAddr.note].filter(Boolean).join(' · ') || t('newAddress'))}</span>`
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
            : c.pay === 'wallet'
                ? `<b>${esc(t('payDeposit'))}</b><span>${esc(t('payDepositHint', { sum: vnd(deposit) }))}</span>`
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
                <span class="grow">${esc(a.label || (isMapsLink(a.line) ? t('mapPinAddress') : a.line))}<small>${esc([a.label ? (isMapsLink(a.line) ? t('mapPinAddress') : a.line) : '', a.details, a.comment].filter(Boolean).join(' · '))}</small></span></label>`).join('')}` : ''}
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

export function openNewAddress(ctx, after) {
    const prev = store.checkout.newAddress || {};
    const s = store.settings;
    const start = prev.lat != null && prev.lng != null
        ? { lat: prev.lat, lng: prev.lng }
        : { lat: s.map_center?.lat ?? 12.2388, lng: s.map_center?.lng ?? 109.1967 };
    // The confirmed map centre is THE delivery point: zone, fee, courier and
    // navigation all use it. GPS and links only move the map.
    let pin = prev.lat != null && prev.lng != null ? { lat: prev.lat, lng: prev.lng } : null;
    const labels = [t('labelHome'), t('labelWork'), t('labelHotel')];
    const sheet = openSheet(`<div class="grab"></div><h2>${esc(t('newAddress'))}</h2>
        <div class="map-wrap"><div id="naMap" class="map"></div>
            <div class="map-pin" aria-hidden="true">${icon.pin || ''}</div>
            <div class="map-hint" id="naHint">${esc(t('mapHint'))}</div>
            <button class="map-btn" type="button" id="naHere" aria-label="${esc(t('locHere'))}" title="${esc(t('locHere'))}">${icon.locate}</button></div>
        <button class="link-row" type="button" id="naLink">${icon.link}<span>${esc(t('locLinkPaste'))}</span></button>
        <div class="link-box" id="naLinkBox" hidden>
            <input id="naLinkIn" inputmode="url" autocomplete="off" placeholder="${esc(t('locLinkLabel'))}" aria-label="${esc(t('locLinkLabel'))}">
            <button type="button" id="naLinkX" aria-label="${esc(t('close'))}">${icon.close}</button></div>
        <button class="btn primary block" type="button" id="naConfirm">${esc(t('confirmPoint'))}</button>
        <p class="muted small" id="naPin" ${pin ? '' : 'hidden'}>${esc(t('pointConfirmed'))} <span class="num" id="naPinNum">${pin ? `${pin.lat.toFixed(6)}, ${pin.lng.toFixed(6)}` : ''}</span></p>
        <div class="field"><label for="naLine">${esc(t('streetOrLandmark'))}</label>
            <input id="naLine" value="${esc(prev.address || '')}" autocomplete="street-address" maxlength="160" placeholder="Tran Phu 86, Nha Trang"></div>
        <div class="field"><label for="naApt">${esc(t('apartment'))}</label>
            <input id="naApt" value="${esc(prev.apartment || '')}" maxlength="80" placeholder="${esc(t('apartmentHint'))}"></div>
        <div class="field"><label for="naNote">${esc(t('howToFind'))}</label>
            <input id="naNote" value="${esc(prev.note || '')}" maxlength="120" placeholder="${esc(t('howToFindHint'))}"></div>
        <div class="field"><label for="naLabel">${esc(t('addressLabel'))}</label>
            <div class="label-chips" id="naChips">${labels.map((l) => `<button type="button" class="lchip${prev.label === l ? ' on' : ''}" data-label="${esc(l)}">${esc(l)}</button>`).join('')}</div>
            <input id="naLabel" value="${esc(prev.label || '')}" maxlength="30" placeholder="${esc(t('addressLabelHint'))}"></div>
        <p class="muted small">${esc(t('addressSavedNote'))}</p>
        <button class="btn primary block" type="button" id="naSave">${esc(t('saveAddress'))}</button>`, { onClose: () => { picker?.destroy(); after?.(); } });

    // The checkout's «Pay» button must not stay live under this form.
    tg.mainButton(null);
    const line = sheet.querySelector('#naLine');
    const pinNote = sheet.querySelector('#naPin');
    const pinNum = sheet.querySelector('#naPinNum');
    const confirmBtn = sheet.querySelector('#naConfirm');
    const hint = sheet.querySelector('#naHint');
    let picker = null;
    // Street text filled from the geocoder may be replaced by the next
    // lookup; text the guest typed never is.
    let autoText = false;

    const showConfirmed = () => {
        pinNote.hidden = !pin;
        if (pin) pinNum.textContent = `${pin.lat.toFixed(6)}, ${pin.lng.toFixed(6)}`;
        confirmBtn.classList.toggle('ghost', !!pin);
        confirmBtn.classList.toggle('primary', !pin);
        confirmBtn.textContent = t(pin ? 'pointConfirmedMove' : 'confirmPoint');
    };
    const suggestText = (address) => {
        if (!address) return;
        if (line.value.trim() === '' || autoText) { line.value = address; autoText = true; }
    };

    mountPicker(sheet.querySelector('#naMap'), { lat: start.lat, lng: start.lng, zoom: pin ? 17 : 15 })
        .then((p) => {
            picker = p;
            if (!sheet.isConnected) { p.destroy(); return; }
            // Moving the map away from the confirmed spot asks for a new confirmation.
            p.onMove((phase) => {
                if (phase !== 'end' || !pin) return;
                const c = p.center();
                if (Math.abs(c.lat - pin.lat) > 0.000005 || Math.abs(c.lng - pin.lng) > 0.000005) {
                    pin = null;
                    showConfirmed();
                    hint.textContent = t('mapMoved');
                }
            });
        })
        .catch(() => { hint.textContent = t('mapUnavailable'); sheet.querySelector('.map-wrap').classList.add('broken'); });

    // Only the latest lookup may land; the same request twice runs once.
    let seq = 0;
    let inflight = '';
    const lookup = async (btn, payload) => {
        const key = JSON.stringify(payload);
        if (key === inflight) return null;
        const mine = ++seq;
        inflight = key;
        btn.disabled = true; btn.classList.add('loading');
        try {
            const r = await api.locate(payload);
            return mine === seq ? r.location : null;
        } catch (e) {
            if (mine === seq) ctx.toast(errorText(e.code || 'internal'), 'error');
            return null;
        } finally {
            if (mine === seq) inflight = '';
            btn.disabled = false; btn.classList.remove('loading');
        }
    };
    const centreOn = (loc, why) => {
        picker?.setView(loc.lat, loc.lng, 17);
        pin = null;
        showConfirmed();
        hint.textContent = t(why === 'approx' ? 'mapCheckApprox' : 'mapCheck');
    };

    sheet.querySelector('#naHere').addEventListener('click', async (e) => {
        const btn = e.currentTarget;
        btn.disabled = true; btn.classList.add('loading');
        const here = await tg.location();
        btn.disabled = false; btn.classList.remove('loading');
        if (here.error) {
            // No GPS: the guest still finds the spot by moving the map.
            ctx.toast(t(here.error === 'denied' ? 'locDenied' : 'locUnavailable'), 'error');
            if (here.settings) tg.openLocationSettings();
            return;
        }
        centreOn({ lat: here.lat, lng: here.lng }, 'gps');
    });

    const linkBox = sheet.querySelector('#naLinkBox');
    const linkIn = sheet.querySelector('#naLinkIn');
    const tryLink = async (text) => {
        if (!/https?:\/\//i.test(text)) return false;
        const loc = await lookup(linkIn, { link: text });
        if (!loc) return false;
        linkBox.hidden = true; linkIn.value = '';
        sheet.querySelector('#naLink').hidden = false;
        centreOn(loc, loc.exact === false ? 'approx' : 'link');
        suggestText(loc.address);
        return true;
    };
    const linkRow = sheet.querySelector('#naLink');
    const showLinkBox = (on) => { linkBox.hidden = !on; linkRow.hidden = on; if (!on) linkIn.value = ''; };
    // A link already copied is used at once; otherwise a field with × appears
    // and goes away again after the link lands (no empty field left hanging).
    linkRow.addEventListener('click', async () => {
        let clip = '';
        try { clip = (navigator.clipboard && await navigator.clipboard.readText()) || ''; } catch (_) { /* not allowed */ }
        if (clip && isMapsLink(clip.trim())) {
            linkRow.classList.add('loading');
            const ok = await tryLink(clip.trim());
            linkRow.classList.remove('loading');
            if (ok) return;
        }
        showLinkBox(true);
        linkIn.focus();
    });
    sheet.querySelector('#naLinkX').addEventListener('click', () => showLinkBox(false));
    linkIn.addEventListener('blur', () => { if (!linkIn.value.trim()) setTimeout(() => { if (!linkIn.value.trim() && document.activeElement !== linkIn) showLinkBox(false); }, 150); });
    linkIn.addEventListener('change', () => tryLink(linkIn.value.trim()));
    linkIn.addEventListener('paste', () => setTimeout(() => tryLink(linkIn.value.trim()), 0));
    // A Maps link pasted into the street field (Android keyboards insert
    // without a «paste» event) is treated the same way.
    const linkInLine = () => {
        const m = line.value.match(/https?:\/\/\S+/i);
        if (!m || !isMapsLink(m[0])) return false;
        line.value = line.value.replace(m[0], '').trim();
        return tryLink(m[0]);
    };
    line.addEventListener('paste', () => setTimeout(linkInLine, 0));
    line.addEventListener('input', (e) => {
        const bulk = e.inputType === 'insertFromPaste' || e.inputType === 'insertReplacementText' || (e.data && e.data.length > 8);
        if (bulk && isMapsLink(line.value)) { linkInLine(); return; }
        autoText = false; // the guest's own words from now on
    });

    confirmBtn.addEventListener('click', async () => {
        if (!picker) { ctx.toast(t('mapUnavailable'), 'error'); return; }
        pin = picker.center();
        showConfirmed();
        hint.textContent = t('mapHint');
        tg.haptic('success');
        // Street for people: only a suggestion, and only if the geocoder knows one.
        const at = { ...pin };
        const loc = await lookup(confirmBtn, { lat: at.lat, lng: at.lng });
        if (loc && pin && pin.lat === at.lat && pin.lng === at.lng) suggestText(loc.address);
        if (!line.value.trim()) line.focus();
    });

    const labelIn = sheet.querySelector('#naLabel');
    sheet.querySelector('#naChips').addEventListener('click', (e) => {
        const c = e.target.closest('[data-label]');
        if (!c) return;
        labelIn.value = c.dataset.label;
        sheet.querySelectorAll('#naChips .lchip').forEach((x) => x.classList.toggle('on', x === c));
    });
    labelIn.addEventListener('input', () => sheet.querySelectorAll('#naChips .lchip').forEach((x) => x.classList.toggle('on', x.dataset.label === labelIn.value)));

    sheet.querySelector('#naSave').addEventListener('click', async () => {
        if (isMapsLink(line.value)) { await linkInLine(); return; }
        if (!pin) {
            confirmBtn.scrollIntoView({ block: 'center', behavior: 'smooth' });
            ctx.toast(t('confirmPointFirst'), 'error');
            return;
        }
        const address = line.value.trim();
        if (address.length < 3) {
            line.focus();
            ctx.toast(t('addressTooShort'), 'error');
            return;
        }
        store.checkout.newAddress = {
            address,
            apartment: sheet.querySelector('#naApt').value.trim(),
            note: sheet.querySelector('#naNote').value.trim(),
            label: labelIn.value.trim(),
            lat: pin.lat,
            lng: pin.lng,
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
    const deposit = Number(store.profile?.deposit_vnd) || 0;
    if (s.deposit && deposit > 0) {
        const short = Math.max(0, store.totals().total - deposit);
        opts.push(['wallet', t('payDeposit'), short > 0
            ? `${t('payDepositHint', { sum: vnd(deposit) })} · ${t('payDepositLess')}`
            : `${t('payDepositHint', { sum: vnd(deposit) })} · ${t('depositNote')}`, short > 0]);
    }
    const sheet = openSheet(`<div class="grab"></div><h2>${esc(t('payment'))}</h2>
        ${opts.map(([v, name, hint, off]) => `<label class="opt${off ? ' off' : ''}"><input type="radio" name="p" value="${v}" ${c.pay === v ? 'checked' : ''} ${off ? 'disabled' : ''}>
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
