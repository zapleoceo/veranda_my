// App state: session, menu, cart and checkout choices. The cart and the
// checkout choices survive a closed Mini App (Telegram CloudStorage, or
// localStorage outside Telegram); nothing personal is stored.

'use strict';

import { tg } from './tg.js';
import * as cart from './cart.js';
import { dishName } from './format.js';
import { lang } from './i18n.js';

const SAVE_KEY = 'order_v1';
const CHOICE_VERSION = 1;

export const isScheduledTime = (time) => typeof time === 'string' && time.length === 5 && /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(time);

const defaultCheckout = () => ({
    mode: null,            // delivery | pickup after an explicit choice
    addressId: null,       // saved Poster address id
    newAddress: null,      // {address, apartment, note}
    time: null,            // asap | "HH:MM" after an explicit choice
    pay: 'qr',             // qr | cash
    comment: '',
});

export const store = {
    session: null,   // {user, profile, settings}
    menu: null,      // {categories, products, popular, byId: Map}
    cart: [],
    checkout: defaultCheckout(),
    quote: null,     // {key, loading, available, fee_vnd, reason}

    get profile()  { return this.session?.profile || null; },
    get settings() { return this.session?.settings || window.__ORDER__?.settings || {}; },
    /** Orders on/off (cash shift, from 10:00, staff pause); null = unknown, treated as open. */
    get intake()   { return this.session?.intake || null; },
    discountPct()  { return Number(this.profile?.discount_pct) || 0; },
    product(id)    { return this.menu?.byId.get(Number(id)) || null; },
    totals()       { return cart.totals(this.cart, this.menu?.byId || new Map(), this.discountPct()); },

    async restore() {
        try {
            const raw = await tg.get(SAVE_KEY);
            const data = raw ? JSON.parse(raw) : null;
            if (data && Array.isArray(data.cart)) this.cart = data.cart.slice(0, 40);
            if (data?.checkout) {
                const saved = data.checkout;
                // Legacy checkout choices could carry over after an order even when the next cart has items.
                const confirmed = data.choiceVersion === CHOICE_VERSION;
                this.checkout = {
                    ...defaultCheckout(), ...saved,
                    mode: confirmed && ['delivery', 'pickup'].includes(saved.mode) ? saved.mode : null,
                    time: confirmed && (saved.time === 'asap' || isScheduledTime(saved.time)) ? saved.time : null,
                };
            }
        } catch (_) { /* corrupted save: start clean */ }
    },

    save() {
        tg.set(SAVE_KEY, JSON.stringify({ choiceVersion: CHOICE_VERSION, cart: this.cart, checkout: this.checkout }));
    },

    setSession(data) {
        this.session = data;
        const s = this.settings;
        const pickupUnavailable = this.checkout.mode === 'pickup' && !s.pickup;
        if (pickupUnavailable) this.checkout.mode = null;
        if (this.checkout.pay === 'cash' && !s.cash) this.checkout.pay = 'qr';
        if (this.checkout.pay === 'qr' && !s.qr && s.cash) this.checkout.pay = 'cash';
        // Deposit only for a card that has one (another account, or spent to zero).
        if (this.checkout.pay === 'wallet' && (!s.deposit || !(Number(this.profile?.deposit_vnd) > 0))) this.checkout.pay = s.qr || !s.cash ? 'qr' : 'cash';
        // A saved address id from another account (or deleted in Poster) is dropped.
        const ids = new Set((this.profile?.addresses || []).map((a) => a.id));
        if (this.checkout.addressId && !ids.has(this.checkout.addressId)) this.checkout.addressId = null;
        if (!this.checkout.addressId && !this.checkout.newAddress && ids.size) {
            this.checkout.addressId = this.profile.addresses[0].id;
        }
        if (pickupUnavailable) this.save();
    },

    setMenu(data) {
        for (const p of data.products || []) p.display = p.names?.[lang()] || dishName(p.name, lang());
        const byId = new Map((data.products || []).map((p) => [Number(p.id), p]));
        this.menu = { ...data, byId };
        const before = this.cart.length;
        this.cart = cart.pruneMissing(this.cart, byId);
        if (this.cart.length !== before) {
            if (!this.cart.length) this.resetDraftChoices();
            this.save();
        }
        return before - this.cart.length;
    },

    /** Re-derive display names after a language switch. */
    relabelMenu() {
        for (const p of this.menu?.products || []) p.display = p.names?.[lang()] || dishName(p.name, lang());
    },

    add(line) {
        this.cart = cart.addLine(this.cart, line);
        this.save();
    },

    change(index, delta) {
        this.cart = cart.changeCount(this.cart, index, delta);
        if (!this.cart.length) this.resetDraftChoices();
        this.save();
    },

    countOf(productId) {
        return this.cart
            .filter((l) => Number(l.product_id) === Number(productId))
            .reduce((a, l) => a + (Number(l.count) || 0), 0);
    },

    resetDraftChoices() {
        this.checkout.mode = null;
        this.checkout.time = null;
        this.checkout.comment = '';
        this.quote = null;
    },

    replaceCart(lines = []) {
        this.cart = lines;
        this.resetDraftChoices();
        this.save();
    },

    /** What the server needs to place the order. */
    orderPayload() {
        const c = this.checkout;
        const p = {
            items: this.cart.map((l) => ({
                product_id: Number(l.product_id),
                count: Number(l.count),
                modificator_id: Number(l.modificator_id) || 0,
                modifications: (l.modifications || []).map((m) => ({ id: Number(m.id), count: Number(m.count) || 1 })),
                comment: (l.comment || '').trim(),
            })),
            mode: c.mode,
            pay: c.pay,
            time: c.time,
            comment: (c.comment || '').trim(),
        };
        if (c.mode === 'delivery') {
            if (c.addressId) p.address_id = c.addressId;
            else if (c.newAddress) p.address = c.newAddress;
        }
        return p;
    },

    /** Key of the address the current quote belongs to. */
    addressKey() {
        const c = this.checkout;
        if (c.mode !== 'delivery') return '';
        if (c.addressId) return 'id:' + c.addressId;
        if (c.newAddress) return 'new:' + JSON.stringify(c.newAddress);
        return '';
    },
};
