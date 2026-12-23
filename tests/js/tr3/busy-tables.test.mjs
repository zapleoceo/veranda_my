import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { Element } from '../tr3-renderer.test.mjs';

const app = readFileSync(new URL('../../../tr3/assets/app.js', import.meta.url), 'utf8');
const cut = (from, to) => {
    const start = app.indexOf(from);
    const end = app.indexOf(to, start);
    assert.ok(start > 0 && end > start, from);
    return app.slice(start, end);
};

const items = [
    { table_id: '5', table_title: 'A5', status: 0, date_start: '2030-01-15 18:30:00', date_end: '2030-01-15 20:30:00', guests_count: '4' },
    { table_id: '5', table_title: 'A5', status: 0, date_start: '2030-01-15 12:00:00', date_end: '2030-01-15 13:00:00', guests_count: '2' },
];

test('a busy table shows the booked hours and the party size', () => {
    const table = new Element();
    table.dataset.posterTableId = '5';
    table.contains = child => table.children.includes(child);
    const free = new Element();
    free.dataset.posterTableId = '6';
    free.contains = () => false;

    const ctx = {
        getTables: () => [table, free], SOON_BOOK_MIN: 120, t: () => '',
        document: { createElement: tag => new Element(tag) },
    };
    runInNewContext(
        cut('let lastReservationsByTable = {};', "const resDate = document.getElementById('resDate');")
            + '\nglobalThis.apply = applyReservationsItemsToTables;', ctx);
    ctx.apply(items, '2030-01-15', '2030-01-15 18:00');

    assert.equal(table.querySelector('.res-time').textContent, '12:00-13:00 (2) · 18:30-20:30 (4)');
    assert.equal(table.dataset.resBusy, '1');
    assert.equal(free.querySelector('.res-time'), null);
    assert.equal(free.dataset.resBusy, undefined);
});

test('the text list has as many columns as its header', () => {
    const ctx = {};
    runInNewContext(cut('const formatReservationsOnlyText', 'const setStatus = ') + '\nglobalThis.format = formatReservationsOnlyText;', ctx);
    const lines = ctx.format(items, null).split('\n');
    const header = lines.find(line => line.startsWith('Формат:'));
    assert.equal(lines.at(-1), '5 | A5 | 0 | 2030-01-15 12:00:00 | 2030-01-15 13:00:00 | 2');
    assert.equal(lines.at(-1).split('|').length, header.split('|').length);
});
