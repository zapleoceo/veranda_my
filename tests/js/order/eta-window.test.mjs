import { test } from 'node:test';
import assert from 'node:assert/strict';
import { initLang, t, missingKeys } from '../../../order/assets/js/core/i18n.js';
import { hhmm } from '../../../order/assets/js/core/format.js';

test('ETA tolerance is localized without changing the selected timestamp', () => {
    const timestamp = '2026-12-31T18:25:00+07:00';
    for (const [language, expected] of [['ru', '18:25 ±10 мин.'], ['en', '18:25 ±10 min'], ['vi', '18:25 ±10 phút']]) {
        initLang(language, language);
        assert.equal(t('etaWindow', { time: hhmm(timestamp) }), expected);
        assert.ok(t('atTime', { time: t('etaWindow', { time: '18:25' }) }).includes(expected));
        assert.ok(t('deliverBy', { time: t('etaWindow', { time: '18:25' }) }).includes(expected));
        assert.ok(t('readyBy', { time: t('etaWindow', { time: '18:25' }) }).includes(expected));
        assert.equal(timestamp, '2026-12-31T18:25:00+07:00');
        assert.equal(hhmm(timestamp), '18:25');
    }
    assert.deepEqual(missingKeys(), {});
});
