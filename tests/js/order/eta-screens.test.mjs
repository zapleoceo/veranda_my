import { test } from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';

const { window } = new JSDOM('', { url: 'https://veranda.example/order/' });
globalThis.window = window;
globalThis.document = window.document;
globalThis.matchMedia = () => ({ matches: false });
const { initLang } = await import('../../../order/assets/js/core/i18n.js');
const { api } = await import('../../../order/assets/js/core/api.js');
const { renderTrack } = await import('../../../order/assets/js/views/track.js');
const { renderPay } = await import('../../../order/assets/js/views/pay.js');

test('scheduled and ASAP ETA appear on tracking and confirmation; historical fee stays intact', () => {
    const root = document.createElement('div');
    const ctx = { go() {}, toast() {} };
    for (const language of ['ru', 'en', 'vi']) {
        initLang(language, language);
        for (const mode of ['pickup', 'delivery']) {
            for (const scheduled of [null, '2026-12-31T18:25:00+07:00']) {
                const order = { id: 1, mode, stage: 'confirming', eta: '2026-12-31T18:25:00+07:00',
                    scheduled_at: scheduled, eta_min: 60, amount_vnd: 110000, delivery_fee_vnd: 20000,
                    pay_method: 'cash', address: 'Synthetic fixture' };
                api.order = async () => ({ order });
                const stop = renderTrack(root, ctx, { id: 1, order });
                stop();
                assert.ok(root.textContent.includes('18:25 ±10'));
                assert.ok(root.textContent.replace(/\s/gu, '').includes('110000₫'));
                if (mode === 'delivery') assert.ok(root.textContent.replace(/\s/gu, '').includes('20000₫'));
                order.stage = 'await_payment';
                const stopPay = renderPay(root, ctx, { order });
                stopPay();
                assert.ok(root.textContent.includes('18:25 ±10'));
                assert.equal(order.delivery_fee_vnd, 20000);
                assert.equal(order.eta_min, 60);
                assert.equal(order.scheduled_at, scheduled);
            }
        }
    }
});
