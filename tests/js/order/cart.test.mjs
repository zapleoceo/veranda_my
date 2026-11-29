// /order cart math must match the server (CartPricer) to the dong, and the
// three dictionaries must stay complete.
// Run: node --test "tests/js/**/*.test.mjs"

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { lineKey, lineUnit, lineSum, lineLabel, totals, addLine, changeCount, pruneMissing } from '../../../order/assets/js/core/cart.js';
import { vnd, pct, qty } from '../../../order/assets/js/core/format.js';
import { missingKeys, errorText, t } from '../../../order/assets/js/core/i18n.js';

const MENU = new Map([
    [301, { id: 301, name: 'Борщ', price: 95000, modifier_groups: [], modifications: [], no_discount: false }],
    [101, { id: 101, name: 'Шашлык', price: 120000, modifier_groups: [], modifications: [{ id: 55, name: 'Сацебели', price: 10000 }], no_discount: false }],
    [204, { id: 204, name: 'Бургер', price: 0, modifier_groups: [{ id: 1, name: 'Прожарка', options: [{ id: 81, name: 'Medium', price: 140000 }, { id: 82, name: 'Well', price: 150000 }] }], modifications: [], no_discount: false }],
    [700, { id: 700, name: 'Кальян', price: 400000, modifier_groups: [], modifications: [], no_discount: true }],
]);

test('unit: variant replaces the price, add-ons add', () => {
    assert.equal(lineUnit(MENU.get(204), { product_id: 204, modificator_id: 82 }), 150000);
    assert.equal(lineUnit(MENU.get(101), { product_id: 101, modifications: [{ id: 55, count: 1 }] }), 130000);
    assert.equal(lineUnit(MENU.get(204), { product_id: 204, modificator_id: 999 }), null, 'unknown variant');
    assert.equal(lineUnit(MENU.get(101), { product_id: 101, modifications: [{ id: 999 }] }), null, 'unknown add-on');
    assert.equal(lineUnit(undefined, { product_id: 1 }), null);
});

test('sum: same rounding as the server for fractional counts', () => {
    // server: unit = 120000 + round(10000 × 1.5) = 135000; × 1.5 = 202500
    assert.equal(lineSum(MENU.get(101), { product_id: 101, count: 1.5, modifications: [{ id: 55, count: 1.5 }] }), 202500);
});

test('totals: discount skips no_discount items (matches PricedCart)', () => {
    const lines = [{ product_id: 301, count: 2 }, { product_id: 700, count: 1 }];
    const r = totals(lines, MENU, 10);
    assert.deepEqual(r, { count: 3, subtotal: 590000, discountable: 190000, discount: 19000, total: 571000, missing: [] });
    assert.equal(totals(lines, MENU, 250).discount, 190000, 'capped at 100%');
    assert.equal(totals(lines, MENU, 0).total, 590000);
});

test('totals report items that disappeared from the menu', () => {
    const r = totals([{ product_id: 301, count: 1 }, { product_id: 999, count: 1 }], MENU, 0);
    assert.deepEqual(r.missing, [999]);
    assert.equal(r.subtotal, 95000);
    assert.equal(pruneMissing([{ product_id: 999, count: 1 }, { product_id: 301, count: 1 }], MENU).length, 1);
});

test('identical lines merge, different options or notes do not', () => {
    let c = addLine([], { product_id: 101, count: 1, modifications: [{ id: 55, count: 1 }] });
    c = addLine(c, { product_id: 101, count: 2, modifications: [{ id: 55, count: 1 }] });
    assert.equal(c.length, 1);
    assert.equal(c[0].count, 3);
    c = addLine(c, { product_id: 101, count: 1, modifications: [], comment: '' });
    c = addLine(c, { product_id: 101, count: 1, modifications: [], comment: 'без лука' });
    assert.equal(c.length, 3);
    assert.notEqual(lineKey({ product_id: 1, comment: 'a' }), lineKey({ product_id: 1, comment: 'b' }));
});

test('count changes drop the line at zero and cap at 50', () => {
    let c = [{ product_id: 301, count: 1 }];
    assert.equal(changeCount(c, 0, 100)[0].count, 50);
    c = changeCount(c, 0, -1);
    assert.equal(c.length, 0);
    assert.deepEqual(changeCount([{ product_id: 1, count: 1 }], 5, 1), [{ product_id: 1, count: 1 }], 'bad index is a no-op');
});

test('labels name the variant and add-ons', () => {
    assert.equal(lineLabel(MENU.get(204), { product_id: 204, modificator_id: 81 }), 'Бургер (Medium)');
    assert.equal(lineLabel(MENU.get(101), { product_id: 101, modifications: [{ id: 55 }] }), 'Шашлык +Сацебели');
});

test('format', () => {
    assert.equal(vnd(351000), '351 000 ₫');
    assert.equal(vnd(-5000), '−5 000 ₫');
    assert.equal(pct(12.5), '12,5%');
    assert.equal(qty(1.5), '1,5');
    assert.equal(qty(2), '2');
});

test('i18n: every language has every key; errors fall back sensibly', () => {
    assert.deepEqual(missingKeys(), {});
    assert.match(errorText('out_of_zone'), /зоны доставки/);
    assert.equal(errorText('unknown_product:9'), errorText('unknown_product'), 'suffixes are ignored');
    assert.equal(errorText('something_new'), t('err_internal'));
    assert.equal(t('orderNo', { id: 1001 }), 'Заказ №1001');
});
