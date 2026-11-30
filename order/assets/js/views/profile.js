// Profile: the guest card as Poster holds it — discount, group, name,
// email, birthday, saved addresses — plus language and contacts. Edits
// are written straight to Poster; nothing is kept on our side.

'use strict';

import { store } from '../core/store.js';
import { api } from '../core/api.js';
import { esc, vnd, pct, phone, isMapsLink } from '../core/format.js';
import { icon, openSheet, closeSheet } from '../core/ui.js';
import { t, errorText, lang, setLang, LANGS } from '../core/i18n.js';
import { tg } from '../core/tg.js';
import { openOnMap } from '../core/map.js';
import { openLogin } from './login.js';
import { openNewAddress } from './checkout.js';

export function renderProfile(root, ctx) {
    tg.mainButton(null);
    const s = store.settings;
    const p = store.profile;
    // Language: RU · EN · VI in the top-right corner, one tap picks it.
    const head = `<div class="page-head pad-top"><h1>${esc(t('profile'))}</h1><div class="lang-switch" role="group" aria-label="${esc(t('language'))}">${Object.keys(LANGS).map((c) => `<button type="button" data-lang="${c}" aria-pressed="${c === lang()}" title="${esc(LANGS[c])}">${c.toUpperCase()}</button>`).join('')}</div></div>`;
    const contact = s.phone ? `<p class="note center">${esc(t('questions'))} <a href="tel:${esc(s.phone.replace(/[^\d+]/g, ''))}">${esc(phone(s.phone))}</a></p>` : '';

    if (!p) {
        root.innerHTML = `${head}
            <div class="empty"><span>${esc(t('profileLoginHint'))}</span><button class="btn primary sm" type="button" data-act="login">${esc(t('login'))}</button></div>${contact}`;
        return null;
    }
    const row = (k, label, v, empty) => `<button class="rowbtn" type="button" data-edit="${k}"><span class="k">${esc(label)}</span><span class="v"><b class="normal${v ? '' : ' muted'}">${esc(v || empty)}</b></span>${icon.chevR}</button>`;
    const bday = p.birthday ? new Date(p.birthday + 'T00:00:00').toLocaleDateString({ ru: 'ru-RU', en: 'en-GB', vi: 'vi-VN' }[lang()], { day: 'numeric', month: 'long' }) : '';
    const pending = store.checkout.newAddress;

    root.innerHTML = `${head}
        <div class="card-guest">
            <small>${esc(t('guestCard'))}${p.group ? ' · ' + esc(p.group) : ''}</small>
            <span class="big num">${pct(p.discount_pct || 0)}</span>
            <small>${esc(p.discount_pct > 0 ? t('discountEverywhere') : t('noDiscountYet'))}</small>
            ${p.spent_vnd > 0 ? `<small class="num spent">${esc(t('spent', { sum: vnd(p.spent_vnd) }))}</small>` : ''}
            ${p.deposit_vnd > 0 ? `<small class="num spent">${esc(t('depositBalance'))}: ${vnd(p.deposit_vnd)}</small>` : ''}
        </div>
        <div class="group">
            ${row('name', t('name'), p.name, t('howToCall'))}
            ${row('email', 'Email', p.email, t('notSet'))}
            ${row('birthday', t('birthday'), bday, t('notSet'))}
            <div class="rowbtn static"><span class="k">${esc(t('phone'))}</span><span class="v"><b class="normal num">${esc(phone(p.phone))}</b><span>${esc(t('fromTelegram'))}</span></span></div>
        </div>
        <div><div class="eyebrow pad-x">${esc(t('deliveryAddresses'))}</div>
            <div class="group">${(p.addresses || []).length ? p.addresses.map((a) => `<div class="rowbtn static addr-row"><span class="v"><b>${esc(a.label || (isMapsLink(a.line) ? t('mapPinAddress') : a.line))}</b><span>${esc([a.label ? (isMapsLink(a.line) ? t('mapPinAddress') : a.line) : '', a.details, a.comment].filter(Boolean).join(' · ') || ' ')}</span></span>${a.point ? `<button class="icon-btn" type="button" data-map-addr="${a.id}" aria-label="${esc(t('openOnMap'))}">${icon.pin}</button>` : ''}<button class="icon-btn" type="button" data-del-addr="${a.id}" aria-label="${esc(t('removeAddress'))}">${icon.close}</button></div>`).join('')
                : (pending ? '' : `<div class="rowbtn static"><span class="v"><span>${esc(t('noAddresses'))}</span></span></div>`)}
                ${pending ? `<div class="rowbtn static addr-row"><span class="v"><b>${esc(pending.label || pending.address)}</b><span>${esc([pending.label ? pending.address : '', pending.apartment].filter(Boolean).join(' · '))}</span><span class="small accent wrap">${esc(t('pendingAddress'))}</span></span><button class="icon-btn" type="button" data-act="addaddr" aria-label="${esc(t('newAddress'))}">${icon.pin}</button><button class="icon-btn" type="button" data-act="dropaddr" aria-label="${esc(t('removeAddress'))}">${icon.close}</button></div>` : ''}
                <button class="rowbtn" type="button" data-act="addaddr"><span class="v"><b class="accent">+ ${esc(t('addAddress2'))}</b></span>${icon.chevR}</button></div>
            <p class="note">${esc(t('addressesNote'))}</p></div>
        ${contact}`;
    return null;
}

function openEdit(ctx, key) {
    const p = store.profile;
    const labels = { name: t('name'), email: 'Email', birthday: t('birthday') };
    const type = key === 'email' ? 'email' : key === 'birthday' ? 'date' : 'text';
    const value = key === 'name' ? p.name : key === 'email' ? p.email : (p.birthday || '');
    const sheet = openSheet(`<div class="grab"></div><h2>${esc(labels[key])}</h2>
        <div class="field"><label for="edVal">${esc(labels[key])}</label>
            <input id="edVal" type="${type}" value="${esc(value)}" ${key === 'email' ? 'inputmode="email" autocomplete="email"' : ''} ${key === 'name' ? 'maxlength="60" autocomplete="name"' : ''} ${key === 'birthday' ? `max="${new Date().toISOString().slice(0, 10)}"` : ''}></div>
        <p class="muted small">${esc(t('savedToCard'))}</p>
        <button class="btn primary block" type="button" id="edSave">${esc(t('save'))}</button>`);
    const btn = sheet.querySelector('#edSave');
    btn.addEventListener('click', async () => {
        btn.disabled = true;
        btn.classList.add('loading');
        try {
            const r = await api.profile({ [key]: sheet.querySelector('#edVal').value.trim() });
            store.session = { ...store.session, profile: r.profile };
            tg.haptic('success');
            closeSheet();
            ctx.toast(t('saved'));
            ctx.rerender();
        } catch (e) {
            btn.disabled = false;
            btn.classList.remove('loading');
            ctx.toast(errorText(e.code), 'error');
        }
    });
}

export function onProfileClick(e, root, ctx) {
    const ed = e.target.closest('[data-edit]');
    if (ed) { openEdit(ctx, ed.dataset.edit); return true; }
    const act = e.target.closest('[data-act]')?.dataset.act;
    if (act === 'login') { openLogin(ctx); return true; }
    // A new address lives with the next order until Poster saves it to the
    // card (Poster's client API can only replace a card's address, not add one).
    if (act === 'addaddr') { openNewAddress(ctx, () => ctx.rerender()); return true; }
    if (act === 'dropaddr') { store.checkout.newAddress = null; store.save(); ctx.rerender(); return true; }
    const onMap = e.target.closest('[data-map-addr]');
    if (onMap) {
        const a = (store.profile?.addresses || []).find((x) => x.id === Number(onMap.dataset.mapAddr));
        if (a?.point) openOnMap(a.point, { title: a.label || a.line });
        return true;
    }
    const del = e.target.closest('[data-del-addr]');
    if (del) { removeAddress(ctx, Number(del.dataset.delAddr), del); return true; }
    const pick = e.target.closest('[data-lang]');
    if (pick) {
        if (pick.dataset.lang !== lang()) { setLang(pick.dataset.lang); tg.haptic('select'); ctx.relabel(); }
        return true;
    }
    if (act === 'lang') {
        const order = Object.keys(LANGS);
        setLang(order[(order.indexOf(lang()) + 1) % order.length]);
        tg.haptic('select');
        ctx.relabel();
        return true;
    }
    return false;
}

async function removeAddress(ctx, id, btn) {
    if (!(await tg.confirm(t('removeAddressAsk')))) return;
    btn.disabled = true;
    try {
        const r = await api.removeAddress(id);
        store.session = { ...store.session, profile: r.profile };
        store.setSession(store.session);
        if (store.checkout.addressId === id) { store.checkout.addressId = null; store.save(); }
        tg.haptic('success');
        ctx.rerender();
    } catch (e) {
        btn.disabled = false;
        ctx.toast(errorText(e.code || 'internal'), 'error');
    }
}
