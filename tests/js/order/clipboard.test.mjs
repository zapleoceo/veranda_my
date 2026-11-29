// copyText() must say true only when the clipboard really took the text.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { copyText } from '../../../order/assets/js/core/clipboard.js';

test('success: the clipboard got exactly the text', async () => {
    let got = null;
    const ok = await copyText('12.251234, 109.190987', { clipboard: { writeText: async (t) => { got = t; } } });
    assert.equal(ok, true);
    assert.equal(got, '12.251234, 109.190987');
});

test('reject (permission / no gesture): false, never a fake success', async () => {
    const ok = await copyText('x', { clipboard: { writeText: async () => { throw new Error('NotAllowedError'); } } });
    assert.equal(ok, false);
});

test('no Clipboard API at all: false', async () => {
    assert.equal(await copyText('x', {}), false);
    assert.equal(await copyText('x', { clipboard: {} }), false);
    assert.equal(await copyText('x', undefined), false);
});

test('writeText throwing synchronously: false', async () => {
    const ok = await copyText('x', { clipboard: { writeText: () => { throw new Error('boom'); } } });
    assert.equal(ok, false);
});
