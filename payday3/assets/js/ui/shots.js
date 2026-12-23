import { api } from '../api.js';

const TZ = 'Asia/Ho_Chi_Minh';
const LANG = 'ru-RU';
const NAME = /^\d{8}_\d{6}_(?:\d{6}_)?[0-9a-f]{6}\.(?:jpg|png)$/;
const keyFmt = new Intl.DateTimeFormat('en', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' });
const timeFmt = new Intl.DateTimeFormat(LANG, { timeZone: TZ, hour: '2-digit', minute: '2-digit' });
const dayFmt = new Intl.DateTimeFormat(LANG, { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long' });
const monthFmt = new Intl.DateTimeFormat(LANG, { timeZone: 'UTC', month: 'long', year: 'numeric' });
const countFmt = new Intl.PluralRules(LANG);
const $ = id => document.getElementById(id);
const cap = s => s.charAt(0).toUpperCase() + s.slice(1);
const pad = n => String(n).padStart(2, '0');
const keyOf = (y, m, d) => y + '-' + pad(m + 1) + '-' + pad(d);
const fromKey = key => new Date(key + 'T00:00:00Z');
const fileUrl = name => '/payday3/api/balances/shots/' + encodeURIComponent(name);
const count = n => n + ' ' + ({ one: 'снимок', few: 'снимка' }[countFmt.select(n)] || 'снимков');

let grouped = new Map();
let selected = null;
let month = null;
let revision = 0;
let mounted = false;

export function vietnamDay(d) {
    const parts = Object.fromEntries(keyFmt.formatToParts(d).map(x => [x.type, x.value]));
    return parts.year + '-' + parts.month + '-' + parts.day;
}

export function groupShots(data) {
    const days = new Map();
    for (const it of Array.isArray(data?.items) ? data.items : []) {
        if (typeof it?.name !== 'string' || !NAME.test(it.name) || typeof it.at !== 'string') continue;
        const d = new Date(it.at);
        if (Number.isNaN(d.getTime())) continue;
        const key = vietnamDay(d);
        if (!days.has(key)) days.set(key, []);
        days.get(key).push({
            name: it.name, time: timeFmt.format(d), order: d.getTime(),
            author: typeof it.author === 'string' && it.author.trim() ? it.author.trim() : 'Автор не указан',
            latest: it.name === data.latest, sent: it.daily_sent === true,
            difference: typeof it.discrepancy === 'boolean' ? it.discrepancy : null,
        });
    }
    for (const rows of days.values()) rows.sort((a, b) => b.order - a.order || b.name.localeCompare(a.name));
    return days;
}

function mark(kind = '') {
    const i = document.createElement('i');
    i.className = 'pd3-shot-mark' + (kind ? ' pd3-shot-mark--' + kind : '');
    i.setAttribute('aria-hidden', 'true');
    return i;
}

function drawMonth() {
    const y = month.getUTCFullYear(), m = month.getUTCMonth();
    $('pd3ShotsMonth').textContent = cap(monthFmt.format(month).replace(/\sг\.$/, ''));
    const days = $('pd3ShotsDays');
    days.replaceChildren();
    for (let i = 0; i < (month.getUTCDay() + 6) % 7; i++) {
        const blank = document.createElement('span');
        blank.setAttribute('aria-hidden', 'true');
        days.append(blank);
    }
    for (let d = 1; d <= new Date(Date.UTC(y, m + 1, 0)).getUTCDate(); d++) {
        const key = keyOf(y, m, d), list = grouped.get(key) || [];
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.dataset.day = key;
        btn.className = 'pd3-shots__date' + (list.length ? ' pd3-shots__date--has' : '');
        btn.setAttribute('aria-label', dayFmt.format(fromKey(key)) + ': ' + (list.length ? count(list.length) : 'снимков нет')
            + (list.some(x => x.difference) ? ', есть расхождение' : ''));
        btn.setAttribute('aria-pressed', String(key === selected && !$('pd3ShotsDay').hidden));
        const number = document.createElement('span');
        number.textContent = String(d);
        const marks = document.createElement('span');
        marks.className = 'pd3-shots__marks';
        if (list.some(x => x.latest || x.sent)) marks.append(mark('daily'));
        if (list.some(x => !x.latest && !x.sent)) marks.append(mark());
        if (list.some(x => x.difference)) marks.append(mark('diff'));
        btn.append(number, marks);
        btn.onclick = () => {
            selected = key;
            drawDay();
            drawMonth();
            days.querySelector('[data-day="' + key + '"]')?.focus({ preventScroll: true });
            const panel = $('pd3ShotsDay');
            if (panel.getBoundingClientRect().top > window.innerHeight - 120) {
                panel.scrollIntoView({ block: 'nearest' });
            }
        };
        days.append(btn);
    }
}

function drawDay() {
    const panel = $('pd3ShotsDay');
    panel.hidden = false;
    $('pd3ShotsDayTitle').textContent = cap(dayFmt.format(fromKey(selected)));
    const rows = grouped.get(selected) || [];
    $('pd3ShotsCount').textContent = rows.length ? count(rows.length) : 'Снимков нет';
    const list = $('pd3ShotsList');
    list.replaceChildren();
    for (const row of rows) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'pd3-shots__entry';
        const time = document.createElement('strong');
        time.textContent = row.time;
        const author = document.createElement('span');
        author.textContent = row.author;
        const arrow = document.createElement('span');
        arrow.setAttribute('aria-hidden', 'true');
        arrow.textContent = '›';
        btn.append(time, author, arrow);
        btn.onclick = () => openShot(row);
        list.append(btn);
    }
}

function openShot(row) {
    const dialog = $('pd3ShotDialog');
    const url = fileUrl(row.name);
    if (typeof dialog.showModal !== 'function') {
        window.open(url, '_blank', 'noopener,noreferrer');
        return;
    }
    $('pd3ShotTitle').textContent = cap(dayFmt.format(fromKey(selected))) + ' · ' + row.time;
    const img = $('pd3ShotImage');
    img.hidden = false;
    $('pd3ShotError').hidden = true;
    $('pd3ShotOpen').href = url;
    img.src = url;
    dialog.showModal();
}

function moveMonth(offset) {
    month = new Date(Date.UTC(month.getUTCFullYear(), month.getUTCMonth() + offset, 1));
    const prefix = month.toISOString().slice(0, 7);
    selected = [...grouped.keys()].sort().reverse().find(k => k.startsWith(prefix)) || prefix + '-01';
    drawDay();
    drawMonth();
}

export async function loadShots() {
    if (!$('pd3Shots')) return;
    const version = ++revision;
    try {
        const data = await api.get('/payday3/api/balances/shots');
        if (version !== revision) return;
        grouped = groupShots(data);
        const visible = !$('pd3ShotsDay').hidden;
        if (!month) {
            selected = [...grouped.keys()].sort().at(-1) ?? vietnamDay(new Date());
            month = fromKey(selected.slice(0, 7) + '-01');
        }
        if (visible || version === 1 || !$('pd3ShotsDayTitle').textContent) drawDay();
        drawMonth();
        const total = [...grouped.values()].reduce((n, rows) => n + rows.length, 0);
        $('pd3ShotsStatus').textContent = total ? 'Всего: ' + total : 'Снимков пока нет';
    } catch {
        if (version === revision) $('pd3ShotsStatus').textContent = 'Не удалось загрузить снимки';
    }
}

/** Narrowest usable sidebar and its gap to the tables, CSS px (= payday3.css). */
const SIDE_MIN = 150;
const SIDE_GAP = 8;

/** Does the calendar fit right of the tables without squeezing them? Pure. */
export function fitsBeside({ room, tables, zoom = 1 }) {
    return tables > 0 && tables + (SIDE_GAP + SIDE_MIN) * zoom <= room;
}

/**
 * Beside the tables and open when there is room, otherwise one folded line
 * under them. The fold is touched only when the place changes, so the
 * operator's own open/close survives resizes and table reloads.
 */
function initPlacement() {
    const row = $('pd3MainRow'), fold = $('pd3ShotsFold'), page = $('pd3Root');
    const card = row?.querySelector('.pd3-graph-card');
    const grid = card?.querySelector('.pd3-graph__grid');
    if (!row || !fold || !grid || !page?.parentElement) return;
    let beside = null;
    const place = () => {
        const next = fitsBeside({
            room: page.parentElement.getBoundingClientRect().right - row.getBoundingClientRect().left,
            tables: grid.getBoundingClientRect().width,
            zoom: row.offsetWidth ? row.getBoundingClientRect().width / row.offsetWidth : 1,
        });
        if (next === beside) return;
        beside = next;
        row.classList.toggle('is-beside', beside);
        fold.open = beside;
    };
    place();
    if (typeof ResizeObserver === 'function') {
        const ro = new ResizeObserver(place);
        ro.observe(page.parentElement);
        ro.observe(grid);
    } else {
        window.addEventListener('resize', place);
    }
}

export function initShots() {
    if (mounted || !$('pd3Shots')) return;
    mounted = true;
    initPlacement();
    $('pd3ShotsPrev').onclick = () => { if (month) moveMonth(-1); };
    $('pd3ShotsNext').onclick = () => { if (month) moveMonth(1); };
    $('pd3ShotsClose').onclick = () => {
        $('pd3ShotsDay').hidden = true;
        drawMonth();
        $('pd3ShotsDays').querySelector('[data-day="' + selected + '"]')?.focus();
    };
    const dialog = $('pd3ShotDialog');
    const img = $('pd3ShotImage');
    img.addEventListener('error', () => {
        if (dialog.open) {
            img.hidden = true;
            $('pd3ShotError').hidden = false;
        }
    });
    dialog.addEventListener('close', () => img.removeAttribute('src'));
    dialog.addEventListener('click', e => {
        if (e.target !== dialog) return;
        const r = dialog.getBoundingClientRect();
        if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) dialog.close();
    });
    loadShots();
    document.addEventListener('pd3:shot-saved', loadShots);
}
