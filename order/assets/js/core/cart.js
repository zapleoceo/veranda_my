// Cart math — mirrors the server's CartPricer exactly so the preview the
// guest sees is the amount the server charges:
//   - a chosen modifier option REPLACES the base price;
//   - add-ons ADD price × count;
//   - line sum = round(unit × count);
//   - the guest discount applies to lines whose product isn't no_discount.
// Pure functions only: easy to test, no DOM, no state.

'use strict';

/** Stable identity of a cart line: same product + options + comment merge. */
export function lineKey(line) {
    const mods = (line.modifications || [])
        .map((m) => `${Number(m.id)}x${Number(m.count) || 1}`)
        .sort()
        .join(',');
    return `${Number(line.product_id)}|${Number(line.modificator_id) || 0}|${mods}|${(line.comment || '').trim()}`;
}

/** Price of one unit of a line in VND, or null when the product/option is gone. */
export function lineUnit(product, line) {
    if (!product) return null;
    let unit = Number(product.price) || 0;
    const mid = Number(line.modificator_id) || 0;
    if (mid > 0) {
        let found = null;
        for (const g of product.modifier_groups || []) {
            found = (g.options || []).find((o) => Number(o.id) === mid) || null;
            if (found) break;
        }
        if (!found) return null;
        unit = Number(found.price) || 0;
    }
    for (const m of line.modifications || []) {
        const ref = (product.modifications || []).find((x) => Number(x.id) === Number(m.id));
        if (!ref) return null;
        unit += Math.round((Number(ref.price) || 0) * (Number(m.count) || 1));
    }
    return unit;
}

export function lineSum(product, line) {
    const unit = lineUnit(product, line);
    return unit === null ? null : Math.round(unit * (Number(line.count) || 0));
}

/** Human label: "Бургер (Medium) +сыр". */
export function lineLabel(product, line) {
    if (!product) return '';
    let name = product.display || product.name;
    const mid = Number(line.modificator_id) || 0;
    if (mid > 0) {
        for (const g of product.modifier_groups || []) {
            const o = (g.options || []).find((x) => Number(x.id) === mid);
            if (o) { name += ` (${o.name})`; break; }
        }
    }
    for (const m of line.modifications || []) {
        const ref = (product.modifications || []).find((x) => Number(x.id) === Number(m.id));
        if (ref) name += ` +${ref.name}`;
    }
    return name;
}

/**
 * @param {Array} lines cart lines
 * @param {Map<number,object>} byId catalog
 * @param {number} discountPct guest discount 0..100
 * @returns {{count:number, subtotal:number, discountable:number, discount:number, total:number, missing:number[]}}
 */
export function totals(lines, byId, discountPct = 0) {
    let count = 0, subtotal = 0, discountable = 0;
    const missing = [];
    for (const l of lines) {
        const p = byId.get(Number(l.product_id));
        const sum = lineSum(p, l);
        if (sum === null) { missing.push(Number(l.product_id)); continue; }
        count += Number(l.count) || 0;
        subtotal += sum;
        if (!p.no_discount) discountable += sum;
    }
    const pct = Math.min(100, Math.max(0, Number(discountPct) || 0));
    const discount = pct > 0 ? Math.round(discountable * pct / 100) : 0;
    return { count, subtotal, discountable, discount, total: subtotal - discount, missing };
}

/** Add a line, merging with an identical one. Returns a new array. */
export function addLine(lines, line) {
    const key = lineKey(line);
    const i = lines.findIndex((l) => lineKey(l) === key);
    if (i < 0) return [...lines, { ...line, count: Number(line.count) || 1 }];
    const next = lines.slice();
    next[i] = { ...next[i], count: (Number(next[i].count) || 0) + (Number(line.count) || 1) };
    return next;
}

/** Change the count of line i by delta; drops it at zero. Returns a new array. */
export function changeCount(lines, i, delta, max = 50) {
    if (i < 0 || i >= lines.length) return lines;
    const next = lines.slice();
    const count = Math.min(max, (Number(next[i].count) || 0) + delta);
    if (count <= 0) next.splice(i, 1);
    else next[i] = { ...next[i], count };
    return next;
}

/** Drop lines whose product (or option) disappeared from the menu. */
export function pruneMissing(lines, byId) {
    return lines.filter((l) => lineUnit(byId.get(Number(l.product_id)), l) !== null);
}
