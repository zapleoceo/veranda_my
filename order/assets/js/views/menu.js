// Menu: opens without login. One compact header row (how you get the
// food · discount · search), one scrolling row of categories as the site menu has them (Кухня, Бар),
// then every category. Cart total lives in the Telegram MainButton.

'use strict';

import { store } from '../core/store.js';
import { esc, vnd, pct, dishName } from '../core/format.js';
import { icon, sheetIsOpen, thumb } from '../core/ui.js';
import { t, lang } from '../core/i18n.js';
import { tg } from '../core/tg.js';
import { openProduct } from './product.js';
import { openLogin } from './login.js';
import { openMode, closedBanner } from './checkout.js';
import { openMenuStop } from './stops.js';

let query = '';
let activeCat = null;
let scrollBound = null;

const canManageStops = () => store.session?.can_manage_delivery;

function itemControl(p) {
    const n = store.countOf(p.id);
    const hasOptions = (p.modifier_groups || []).length || (p.modifications || []).length;
    if (n && !hasOptions) {
        return `<div class="stepper" data-stop>
            <button type="button" data-dec="${p.id}" aria-label="${esc(t('less'))}">−</button>
            <span class="num">${n}</span>
            <button type="button" data-inc="${p.id}" aria-label="${esc(t('more'))}">+</button></div>`;
    }
    return `<button class="add num" type="button" data-add="${p.id}" aria-label="${esc(t('addItem', { name: p.display || p.name }))}">${n || '+'}</button>`;
}

function priceOf(p) {
    const pctOff = store.discountPct();
    return pctOff > 0 && !p.no_discount ? Math.round(p.price * (100 - pctOff) / 100) : p.price;
}

function itemHtml(p) {
    const fromPrice = (p.modifier_groups || []).length && !p.price
        ? Math.min(...p.modifier_groups.flatMap((g) => g.options.map((o) => o.price)))
        : p.price;
    const price = priceOf({ ...p, price: fromPrice });
    const meta = `<div class="meta"><span class="price num">${(p.modifier_groups || []).length && !p.price ? t('from') + ' ' : ''}${vnd(price)}</span>`
        + (p.prep_min ? `<span class="prep">${icon.clock}~${p.prep_min} ${t('min')}</span>` : '') + '</div>';
    const open = `data-open="${Number(p.id)}"`;
    const staff = canManageStops();
    // A staff action must never be a descendant of a product opener.
    const rowOpen = staff ? '' : open;
    const text = `<div class="item-text" ${staff ? open : ''}><div class="name">${esc(p.display || p.name)}</div>${meta}</div>`;
    const stop = staff
        ? `<button class="quick-stop" type="button" data-quick-stop="${Number(p.id)}" aria-label="Поставить на стоп: ${esc(p.display || p.name)}"><span>Стоп</span></button>`
        : '';
    if (!p.photo) {
        const controls = stop ? `<div class="item-actions">${stop}${itemControl(p)}</div>` : itemControl(p);
        return `<div class="item text" ${rowOpen}>${text}${controls}</div>`;
    }
    const photo = staff ? `<div ${open}>${thumb(p)}</div>` : thumb(p);
    return `<div class="item" ${rowOpen}>${text}<div class="pic">${photo}${itemControl(p)}${stop}</div></div>`;
}

function skeleton() {
    const row = '<div class="sk-row"><div class="sk sk-line"></div><div class="sk sk-pic"></div></div>';
    return `<div class="menu-top"><div class="sk sk-pill"></div></div><div class="sk sk-banner"></div>${row.repeat(6)}`;
}

export function renderMenu(root, ctx) {
    if (!store.menu) {
        root.innerHTML = skeleton();
        tg.mainButton(null);
        return;
    }

    const s = store.settings;
    const c = store.checkout;
    const addr = (store.profile?.addresses || []).find((a) => a.id === c.addressId);
    const modeSub = !c.mode ? t('chooseMode') : c.mode === 'pickup'
        ? (s.restaurant || 'Veranda')
        : (addr ? addr.line : c.newAddress ? c.newAddress.address : t('addAddress'));

    const stops = new Set(((c.mode === 'delivery' ? store.menu.delivery_stop_ids : store.menu.stop_ids) || []).map(Number));
    const products = (store.menu.products || []).filter(p => !stops.has(Number(p.id)));
    // Categories as the site menu has them; sections (Кухня, Бар) when given.
    const cats = (store.menu.categories || []).filter((cat) => products.some((p) => Number(p.category_id) === Number(cat.id)));
    const catName = (cat) => cat.names?.[lang()] || dishName(cat.name || '', lang());
    const secName = (cat) => cat.section?.[lang()] || '';
    const multiSection = new Set(cats.map((x) => x.section_id ?? 0)).size > 1;
    const q = query.trim().toLowerCase();

    let list;
    if (q) {
        const found = products.filter((p) => (p.name + ' ' + (p.display || '')).toLowerCase().includes(q));
        list = found.length
            ? `<div class="items">${found.map(itemHtml).join('')}</div>`
            : `<div class="empty">${esc(t('nothingFound', { q: query }))}</div>`;
    } else {
        list = cats.map((cat, i) => {
            const items = products.filter((p) => Number(p.category_id) === Number(cat.id));
            const newSection = multiSection && (i === 0 || cats[i - 1].section_id !== cat.section_id);
            return (newSection ? `<div class="sec-title">${esc(secName(cat))}</div>` : '')
                + `<h2 class="cat-title" id="cat-${cat.id}">${esc(catName(cat))}</h2><div class="items">${items.map(itemHtml).join('')}</div>`;
        }).join('');
    }

    const chipIds = cats.map((cat) => String(cat.id));
    if (!activeCat || !chipIds.includes(activeCat)) activeCat = chipIds[0] || null;

    root.innerHTML = `
        <div class="menu-top" id="menuTop">
            ${canManageStops() ? `<button class="staff-link" type="button" data-go="stops">Стоп-лист${(store.menu.delivery_stop_ids || []).length ? ` <span class="num">${(store.menu.delivery_stop_ids || []).length}</span>` : ''}</button>` : ''}
            <div class="top-row">
                <button class="mode-pill" type="button" data-act="mode">
                    <span class="t"><b>${esc(c.mode ? t(c.mode) : t('howToGet'))}</b><span>${esc(modeSub)}</span></span>${icon.chevD}
                </button>
                ${store.discountPct() > 0 ? `<button class="disc-chip num" type="button" data-act="disc">−${pct(store.discountPct())}</button>` : ''}
                <button class="icon-btn" type="button" data-act="search" aria-label="${esc(t('search'))}">${icon.search}</button>
            </div>
            <div class="search" id="searchBox" ${q ? '' : 'hidden'}>
                <input id="q" type="search" value="${esc(query)}" placeholder="${esc(t('searchHint'))}" autocomplete="off" enterkeyhint="search" aria-label="${esc(t('search'))}">
                <button type="button" data-act="search-close" aria-label="${esc(t('close'))}">${icon.close}</button>
            </div>
            <div class="chips" ${q ? 'hidden' : ''} role="tablist">
                ${cats.map((cat, i) => {
                    const sep = multiSection && (i === 0 || cats[i - 1].section_id !== cat.section_id)
                        ? `<span class="chip-sec" aria-hidden="true">${esc(secName(cat))}</span>` : '';
                    return `${sep}<button class="chip" type="button" role="tab" data-cat="${cat.id}" aria-selected="${String(cat.id) === activeCat}">${esc(catName(cat))}</button>`;
                }).join('')}
            </div>
        </div>
        ${closedBanner()}
        ${store.profile ? '' : `<div class="login-banner"><div class="grow"><b>${esc(t('cardTitle'))}</b>${esc(t('cardHint'))}</div><button class="btn primary sm" type="button" data-act="login">${esc(t('login'))}</button></div>`}
        <div id="menuList">${list}</div>`;

    const tot = store.totals();
    if (tot.count > 0 && !sheetIsOpen()) {
        tg.mainButton(`${t('yourOrder')} · ${tot.count} · ${vnd(tot.total)}`, () => ctx.go('checkout'));
    } else {
        tg.mainButton(null);
    }

    const input = root.querySelector('#q');
    if (input) {
        input.oninput = () => {
            query = input.value;
            const pos = input.selectionStart;
            renderMenu(root, ctx);
            const again = root.querySelector('#q');
            again.focus();
            again.setSelectionRange(pos, pos);
        };
    }
    bindScrollSpy(root);
}

/** Scrolls only the chip row so that chip is in the middle (never the list itself). */
function centerChip(root, id) {
    const box = root.querySelector('.chips');
    const c = box?.querySelector(`.chip[data-cat="${id}"]`);
    if (!c) return;
    const b = box.getBoundingClientRect();
    const r = c.getBoundingClientRect();
    box.scrollTo({ left: box.scrollLeft + (r.left - b.left) - (b.width - r.width) / 2, behavior: 'smooth' });
}

// A tap on a category scrolls the list there smoothly. While that runs the
// scroll spy stays quiet: it would see the categories passing by, select
// them and (worse) start its own scroll, which cancels the jump.
let jump = null; // { to, until }

function jumpTo(root, id) {
    const h = root.querySelector('#cat-' + id);
    const top = root.querySelector('#menuTop');
    if (!h) return;
    const offset = (top ? top.getBoundingClientRect().height : 0) + 4;
    const max = root.scrollHeight - root.clientHeight;
    const to = Math.max(0, Math.min(max, Math.round(root.scrollTop + h.getBoundingClientRect().top - root.getBoundingClientRect().top - offset)));
    jump = { to, until: Date.now() + 1500 };
    centerChip(root, id);
    root.scrollTo({ top: to, behavior: 'smooth' });
}

function bindScrollSpy(root) {
    if (scrollBound === root) return;
    scrollBound = root;
    // The guest grabbing the list ends a jump at once.
    const stopJump = () => { jump = null; };
    root.addEventListener('touchstart', stopJump, { passive: true });
    root.addEventListener('wheel', stopJump, { passive: true });
    root.addEventListener('scroll', () => {
        const top = root.querySelector('#menuTop');
        if (!top || query) return;
        top.classList.toggle('stuck', root.scrollTop > 4);
        if (jump) {
            if (Math.abs(root.scrollTop - jump.to) > 2 && Date.now() < jump.until) return;
            jump = null;
        }
        const limit = top.getBoundingClientRect().bottom + 12;
        let current = null;
        root.querySelectorAll('.cat-title').forEach((h) => {
            if (h.getBoundingClientRect().top <= limit) current = h.id.replace('cat-', '');
        });
        current ??= root.querySelector('.chip')?.dataset.cat || null;
        if (current && current !== activeCat) {
            activeCat = current;
            root.querySelectorAll('.chip').forEach((x) => x.setAttribute('aria-selected', String(x.dataset.cat === current)));
            centerChip(root, current);
        }
    }, { passive: true });
}

/** Delegated clicks for the menu screen. Returns true when handled. */
export function onMenuClick(e, root, ctx) {
    const el = e.target;
    const stop = el.closest('[data-quick-stop]');
    if (stop) {
        e.preventDefault();
        e.stopPropagation();
        if (canManageStops()) openMenuStop(Number(stop.dataset.quickStop), ctx);
        return true;
    }
    const add = el.closest('[data-add]');
    if (add) {
        e.stopPropagation();
        const p = store.product(add.dataset.add);
        if (!p) return true;
        if ((p.modifier_groups || []).length || (p.modifications || []).length) {
            openProduct(p.id, ctx);
        } else {
            store.add({ product_id: p.id, count: 1, modificator_id: 0, modifications: [], comment: '' });
            tg.haptic('light');
            renderMenu(root, ctx);
        }
        return true;
    }
    const inc = el.closest('[data-inc]');
    const dec = el.closest('[data-dec]');
    if (inc || dec) {
        const pid = Number((inc || dec).dataset.inc || (inc || dec).dataset.dec);
        // The simple (no options) line of this product.
        const i = store.cart.findIndex((l) => Number(l.product_id) === pid && !l.modificator_id && !(l.modifications || []).length && !(l.comment || ''));
        if (i >= 0) store.change(i, inc ? 1 : -1);
        tg.haptic('select');
        renderMenu(root, ctx);
        return true;
    }
    if (el.closest('[data-stop]')) return true;
    const chip = el.closest('[data-cat]');
    if (chip) {
        activeCat = chip.dataset.cat;
        root.querySelectorAll('.chip').forEach((x) => x.setAttribute('aria-selected', String(x === chip)));
        tg.haptic('select');
        jumpTo(root, chip.dataset.cat);
        return true;
    }
    const open = el.closest('[data-open]');
    if (open) { openProduct(Number(open.dataset.open), ctx); return true; }
    const act = el.closest('[data-act]')?.dataset.act;
    if (!act) return false;
    if (act === 'mode') openMode(ctx, () => renderMenu(root, ctx));
    else if (act === 'login') openLogin(ctx);
    else if (act === 'disc') ctx.toast(t('discountInPrices', { pct: pct(store.discountPct()) }));
    else if (act === 'search') {
        const box = root.querySelector('#searchBox');
        box.hidden = false;
        root.querySelector('.chips').hidden = true;
        root.querySelector('#q').focus();
    } else if (act === 'search-close') {
        query = '';
        renderMenu(root, ctx);
    } else return false;
    return true;
}

export function onMenuKey(e) {
    if ((e.key === 'Enter' || e.key === ' ') && e.target.classList?.contains('hit')) {
        e.preventDefault();
        e.target.click();
    }
}
