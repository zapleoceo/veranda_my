// Dish sheet: photo, cooking time, one variant choice (Poster modifier
// options — the chosen one replaces the price), optional add-ons, a note
// for the kitchen, quantity.

'use strict';

import { store } from '../core/store.js';
import { esc, vnd } from '../core/format.js';
import { icon, openSheet, closeSheet, thumb } from '../core/ui.js';
import { t } from '../core/i18n.js';
import { tg } from '../core/tg.js';
import { lineUnit } from '../core/cart.js';

export function openProduct(productId, ctx) {
    const p = store.product(productId);
    if (!p) return;
    const groups = p.modifier_groups || [];
    const addons = p.modifications || [];
    const off = store.discountPct() > 0 && !p.no_discount ? store.discountPct() : 0;
    const withOff = (v) => Math.round(v * (100 - off) / 100);

    const groupsHtml = groups.map((g, gi) => `
        <fieldset class="opts"><legend class="eyebrow">${esc(g.name || t('variant'))}</legend>
        ${(g.options || []).map((o, oi) => `
            <label class="opt"><input type="radio" name="variant" value="${o.id}" ${gi === 0 && oi === 0 ? 'checked' : ''}>
            <span class="grow">${esc(o.name)}</span><span class="muted num">${vnd(withOff(o.price))}</span></label>`).join('')}
        </fieldset>`).join('');

    const byGroup = new Map();
    for (const m of addons) {
        const k = m.group_name || t('extras');
        byGroup.set(k, [...(byGroup.get(k) || []), m]);
    }
    const addonsHtml = [...byGroup.entries()].map(([name, list]) => `
        <fieldset class="opts"><legend class="eyebrow">${esc(name)} · ${esc(t('optional'))}</legend>
        ${list.map((m) => `
            <label class="opt"><input type="checkbox" name="addon" value="${m.id}">
            <span class="grow">${esc(m.name)}</span><span class="muted num">+${vnd(withOff(m.price))}</span></label>`).join('')}
        </fieldset>`).join('');

    const sheet = openSheet(`
        ${p.photo ? `<div class="hero-photo">${thumb(p)}</div><div class="grab over"></div>` : '<div class="grab"></div>'}
        <div class="stack-6">
            <h2>${esc(p.display || p.name)}</h2>
            ${p.prep_min ? `<span class="pill mute">${icon.clock} ${esc(t('cookTime', { min: p.prep_min }))}</span>` : ''}
        </div>
        ${groupsHtml}${addonsHtml}
        <div class="field"><label for="lineNote">${esc(t('dishNote'))}</label>
            <input id="lineNote" maxlength="120" placeholder="${esc(t('dishNoteHint'))}" autocomplete="off"></div>
        <div class="row-btns center">
            <div class="stepper lg" id="shQty"><button type="button" data-d="-1" aria-label="${esc(t('less'))}">−</button><span class="num">1</span><button type="button" data-d="1" aria-label="${esc(t('more'))}">+</button></div>
            <button class="btn primary grow" type="button" id="shAdd">${esc(t('add'))} · <span class="num" id="shSum"></span></button>
        </div>`, { photo: !!p.photo, label: p.display || p.name });

    let qty = 1;
    const pick = () => ({
        product_id: p.id,
        count: qty,
        modificator_id: Number(sheet.querySelector('input[name=variant]:checked')?.value || 0),
        modifications: [...sheet.querySelectorAll('input[name=addon]:checked')].map((i) => ({ id: Number(i.value), count: 1 })),
        comment: sheet.querySelector('#lineNote').value.trim(),
    });
    const recalc = () => {
        const line = pick();
        const unit = lineUnit(p, line) ?? p.price;
        sheet.querySelector('#shSum').textContent = vnd(withOff(unit) * qty);
    };
    recalc();
    sheet.addEventListener('change', recalc);
    sheet.querySelector('#shQty').addEventListener('click', (e) => {
        const d = Number(e.target.closest('[data-d]')?.dataset.d || 0);
        if (!d) return;
        qty = Math.min(50, Math.max(1, qty + d));
        sheet.querySelector('#shQty span').textContent = qty;
        tg.haptic('select');
        recalc();
    });
    sheet.querySelector('#shAdd').addEventListener('click', () => {
        store.add(pick());
        tg.haptic('medium');
        closeSheet();
        ctx.rerender();
        ctx.toast(t('addedToOrder', { name: p.display || p.name }));
    });
}
