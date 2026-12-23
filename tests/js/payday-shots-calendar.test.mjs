import assert from 'node:assert/strict';
import test from 'node:test';
import { fitsBeside, groupShots, vietnamDay } from '../../payday3/assets/js/ui/shots.js';

test('night captures are grouped by Vietnam date irrespective of browser timezone', () => {
    assert.equal(vietnamDay(new Date('2026-12-04T17:00:10Z')), '2026-12-05');
    assert.equal(vietnamDay(new Date('2026-12-04T16:59:59Z')), '2026-12-04');
});
test('calendar goes beside the tables only when it does not squeeze them', () => {
    assert.equal(fitsBeside({ room: 1376, tables: 1184 }), true);
    assert.equal(fitsBeside({ room: 1341, tables: 1184 }), false, 'ноутбук: уходит под таблицы');
    assert.equal(fitsBeside({ room: 350, tables: 1184 }), false, 'телефон');
    assert.equal(fitsBeside({ room: 1600, tables: 1420, zoom: 1.2 }), false, 'крупный шрифт учитывается');
    assert.equal(fitsBeside({ room: 1376, tables: 0 }), false, 'таблицы ещё не отрисованы');
});
test('calendar retains same-minute archived files, distinct statuses, and validates paths', () => {
    const a = '20261205_112200_100000_abcdef.png';
    const b = '20261205_112200_200000_abcdef.png';
    const at = '2026-12-05T11:22:00+07:00';
    const result = groupShots({ latest: b, items: [
        { name: a, at, daily_sent: true, discrepancy: true, author: "Анна" },
        { name: b, at }, { name: '../private.png', at },
        { name: '20261205_112245_abcdef.png', at: 'invalid' },
    ] }).get('2026-12-05');
    assert.deepEqual(result.map(x => x.author), ['Автор не указан', 'Анна']);
    assert.deepEqual(result.map(x => [x.name, x.latest, x.sent, x.difference]),
        [[b, true, false, null], [a, false, true, true]]);
});
