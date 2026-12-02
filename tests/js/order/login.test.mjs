// shareAndLink(): the phone login must never spin forever, whatever the
// Telegram client does with requestContact().
import { test } from 'node:test';
import assert from 'node:assert/strict';

// Minimal browser globals for the modules login.js pulls in.
globalThis.window = globalThis.window || {};
globalThis.matchMedia = globalThis.matchMedia || (() => ({ matches: false }));
globalThis.document = globalThis.document || { getElementById: () => null, documentElement: { dataset: {} } };

const { shareAndLink } = await import('../../../order/assets/js/views/login.js');

/** Virtual clock: wait() advances time instantly. */
function clock() {
    let t = 0;
    return { now: () => t, wait: async (ms) => { t += ms; await null; } };
}

const PROFILE = { name: 'Guest', discount_pct: 10 };

test('signed contact is sent to the server', async () => {
    const c = clock();
    let sent = null;
    const p = await shareAndLink({
        ...c,
        request: async () => ({ shared: true, signed: 'contact=…&hash=abc' }),
        contact: async (s) => { sent = s; return { profile: PROFILE }; },
        session: async () => { throw new Error('must not poll'); },
    });
    assert.equal(sent, 'contact=…&hash=abc');
    assert.deepEqual(p, PROFILE);
});

test('declined popup returns null without errors', async () => {
    const c = clock();
    const p = await shareAndLink({ ...c, request: async () => ({ shared: false, signed: null }), session: async () => ({}) });
    assert.equal(p, null);
});

test('contact delivered only to the bot chat is picked up from the session', async () => {
    const c = clock();
    let calls = 0;
    const p = await shareAndLink({
        ...c,
        request: async () => ({ shared: true, signed: null }),
        session: async () => (++calls >= 3 ? { profile: PROFILE } : {}),
    });
    assert.deepEqual(p, PROFILE);
});

test('client that never answers: webhook link still wins', async () => {
    const c = clock();
    let calls = 0;
    const p = await shareAndLink({
        ...c,
        request: () => new Promise(() => {}),
        session: async () => (++calls >= 2 ? { profile: PROFILE } : {}),
    });
    assert.deepEqual(p, PROFILE);
});

test('client that never answers and nothing arrives: times out instead of hanging', async () => {
    const c = clock();
    await assert.rejects(
        shareAndLink({ ...c, request: () => new Promise(() => {}), session: async () => ({}), timeoutMs: 20000 }),
        (e) => e.code === 'contact_timeout',
    );
    assert.ok(c.now() >= 20000 && c.now() < 30000);
});

test('session errors while polling are retried, not fatal', async () => {
    const c = clock();
    let calls = 0;
    const p = await shareAndLink({
        ...c,
        request: async () => ({ shared: true, signed: null }),
        session: async () => { calls++; if (calls < 3) throw new Error('network'); return { profile: PROFILE }; },
    });
    assert.deepEqual(p, PROFILE);
});

test('old Telegram without requestContact asks to update', async () => {
    const c = clock();
    await assert.rejects(
        shareAndLink({ ...c, request: async () => ({ shared: false, signed: null, unsupported: true }), session: async () => ({}) }),
        (e) => e.code === 'telegram_required',
    );
});

test('fresh signed contact wins over an existing profile during recovery', async () => {
    const c = clock();
    const old = { name: 'Stale guest', discount_pct: 0 };
    let resolveContact;
    const profile = await shareAndLink({
        ...c,
        request: () => new Promise((resolve) => { resolveContact = resolve; }),
        session: async () => {
            resolveContact({ shared: true, signed: 'fresh' });
            return { profile: old };
        },
        contact: async (signed) => {
            assert.equal(signed, 'fresh');
            return { profile: PROFILE };
        },
    });
    assert.deepEqual(profile, PROFILE);
});

test('recovery does not accept a cached profile before the guest shares the phone', async () => {
    const c = clock();
    let polled = 0;
    await assert.rejects(
        shareAndLink({
            ...c, reverify: true, request: () => new Promise(() => {}),
            session: async () => { polled++; return { profile: PROFILE }; },
            timeoutMs: 5000,
        }),
        (e) => e.code === 'contact_timeout',
    );
    assert.equal(polled, 0);
});
