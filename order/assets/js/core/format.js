// Formatting helpers shared by every screen.

'use strict';

export const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
})[c]);

/** 351000 → "351 000 ₫" (thin grouping, as on Vietnamese receipts). */
export function vnd(n) {
    const v = Math.round(Number(n) || 0);
    const s = String(Math.abs(v)).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
    return (v < 0 ? '−' : '') + s + ' ₫';
}

/** 10 → "10%", 12.5 → "12,5%". */
export function pct(n) {
    const v = Math.round((Number(n) || 0) * 100) / 100;
    return String(v).replace('.', ',') + '%';
}

/** ISO date-time → "20:45" in the restaurant's local time. */
export function hhmm(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    return d.toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Ho_Chi_Minh' });
}

/** ISO / "Y-m-d H:i:s" → "27 ноя" in the given language. */
export function shortDate(value, lang = 'ru') {
    if (!value) return '';
    const d = new Date(String(value).includes('T') ? value : String(value).replace(' ', 'T') + '+07:00');
    if (Number.isNaN(d.getTime())) return '';
    const locale = { ru: 'ru-RU', en: 'en-GB', vi: 'vi-VN' }[lang] || 'ru-RU';
    return d.toLocaleDateString(locale, { day: 'numeric', month: 'short', timeZone: 'Asia/Ho_Chi_Minh' }).replace('.', '');
}

/** 1.0 → "1", 1.5 → "1,5" */
export function qty(n) {
    const v = Number(n) || 0;
    return Number.isInteger(v) ? String(v) : String(Math.round(v * 100) / 100).replace('.', ',');
}

/**
 * Poster names carry a menu code and both languages:
 * "1.1 Паштет Страусиный/ Ostrich pate". Guests see the dish name only,
 * in their language (Vietnamese guests get the English part).
 */
export function dishName(name, lang = 'ru') {
    let n = String(name || '').trim().replace(/^\d+(?:[.,]\d+)*\.?\s+(?=\S)/u, '');
    const m = n.match(/^(.*?[А-Яа-яЁё].*?)\s*\/\s*([A-Za-z].*)$/u);
    if (m) n = lang === 'ru' ? m[1].trim() : m[2].trim();
    return n || String(name || '');
}

/** +84901234567 → "+84 90 123 45 67" (Vietnamese mobile grouping); others untouched. */
export function phone(p) {
    const d = String(p || '').replace(/\D/g, '');
    if (d.startsWith('84') && d.length === 11) return `+84 ${d.slice(2, 4)} ${d.slice(4, 7)} ${d.slice(7, 9)} ${d.slice(9)}`;
    return String(p || '');
}

/** A Google Maps link standing in for an address (old checkout saved them raw). */
export function isMapsLink(s) {
    return /https?:\/\/\S*(goo\.gl|google\.)/i.test(String(s || ''));
}
