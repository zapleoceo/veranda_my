// Small UI kit shared by every screen: bottom sheet, toast, icons.

'use strict';

import { tg } from './tg.js';
import { esc } from './format.js';

let toastTimer = null;

export function toast(message, kind = '') {
    const el = document.getElementById('toast');
    if (!el) return;
    el.textContent = message;
    el.className = 'toast' + (kind ? ' ' + kind : '');
    el.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { el.hidden = true; }, 2600);
    if (kind === 'error') tg.haptic('error');
}

let sheetClose = null;

/**
 * Open a bottom sheet. Returns the sheet element; `onClose` runs when it is
 * dismissed (tap outside, Back button, or closeSheet()).
 */
export function openSheet(html, { photo = false, onClose = null, label = '' } = {}) {
    const scrim = document.getElementById('scrim');
    scrim.innerHTML = `<div class="sheet${photo ? ' photo' : ''}" role="dialog" aria-modal="true"${label ? ` aria-label="${esc(label)}"` : ''}>${html}</div>`;
    scrim.hidden = false;
    document.body.classList.add('sheet-open');
    sheetClose = onClose;
    const sheet = scrim.firstElementChild;
    const first = sheet.querySelector('input:not([type=hidden]),textarea,button');
    if (first && !photo) setTimeout(() => first.focus({ preventScroll: true }), 50);
    return sheet;
}

export function closeSheet() {
    const scrim = document.getElementById('scrim');
    if (!scrim || scrim.hidden) return false;
    scrim.hidden = true;
    scrim.innerHTML = '';
    document.body.classList.remove('sheet-open');
    const cb = sheetClose;
    sheetClose = null;
    if (cb) cb();
    return true;
}

export const sheetIsOpen = () => !document.getElementById('scrim').hidden;

export function bindScrim() {
    const scrim = document.getElementById('scrim');
    scrim.addEventListener('click', (e) => { if (e.target === scrim) closeSheet(); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeSheet(); });
}

const svg = (body, size = 20, sw = 2) =>
    `<svg width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="${sw}" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${body}</svg>`;

export const icon = {
    chevR:   svg('<path d="m9 6 6 6-6 6"/>', 16),
    chevD:   svg('<path d="m6 9 6 6 6-6"/>', 16),
    search:  svg('<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>'),
    close:   svg('<path d="M6 6l12 12M18 6 6 18"/>', 18),
    clock:   svg('<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>', 13, 2.2),
    menu:    svg('<path d="M4 7h16M4 12h16M4 17h10"/>', 22, 1.8),
    receipt: svg('<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>', 22, 1.8),
    user:    svg('<circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/>', 22, 1.8),
    flame:   svg('<path d="M12 3c1 3 4 4.5 4 8.5a4 4 0 0 1-8 0c0-1.6.7-2.7 1.6-3.6.2 1.4 1 2.2 1.9 2.3C11 8 10.6 5.6 12 3z"/><path d="M6 21h12"/>', 22, 1.8),
    glass:   svg('<path d="M6 4h10l-1 16H7z"/><path d="M16 8h2a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2h-2.4M6.5 9h9"/>', 22, 1.8),
    bowl:    svg('<path d="M3 11h18a9 9 0 0 1-18 0z"/><path d="M8 8c0-2 1-3 1-4M12 8c0-2 1-3 1-4M16 8c0-2 1-3 1-4"/>', 22, 1.8),
    phone:   svg('<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>', 18),
    pin:     svg('<path d="M12 21s7-6.3 7-12a7 7 0 0 0-14 0c0 5.7 7 12 7 12z"/><circle cx="12" cy="9" r="2.5"/>', 18),
    locate:  svg('<circle cx="12" cy="12" r="7"/><circle cx="12" cy="12" r="2.2" fill="currentColor"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3"/>', 22),
    link:    svg('<path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/>', 18),
    bank:    svg('<path d="M3 10 12 4l9 6M5 10v8M9.5 10v8M14.5 10v8M19 10v8M3 20h18"/>', 18),
    copy:    svg('<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h9"/>', 16),
    check:   svg('<path d="m5 12 5 5 9-10"/>', 16, 2.4),
};

/** Placeholder for dishes without a Poster photo. */
export function placeholder(product, cls = '') {
    const name = String(product?.name || '').toLowerCase();
    // Whole words only: «свиной» must not match «вино».
    const word = (list) => new RegExp('(^|[^\\p{L}])(' + list + ')([^\\p{L}]|$)', 'u');
    const drink = word('пиво|beer|морс|сок|чай|кофе|coffee|tea|juice|лимонад|lemonade|вода|water|кола|cola|вино|wine|коктейль|cocktail|смузи|smoothie|латте|latte|капучино|cappuccino|эспрессо|espresso|американо|americano|джин|gin|виски|whisky|ром|rum|водка|vodka').test(name);
    const soup = word('суп|борщ|уха|soup|бульон|солянка|рамен|ramen|фо|pho').test(name);
    return `<div class="ph ${cls}">${drink ? icon.glass : soup ? icon.bowl : icon.flame}</div>`;
}

export function thumb(product, cls = '') {
    return product && product.photo
        ? `<img class="${cls}" src="${esc(product.photo)}" alt="" loading="lazy" decoding="async">`
        : placeholder(product, cls);
}
