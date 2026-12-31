import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { setTimeout as pause } from 'node:timers/promises';
import { JSDOM } from 'jsdom';
import * as libphonenumber from 'libphonenumber-js';

const read = path => readFileSync(new URL('../../../' + path, import.meta.url), 'utf8');
const app = read('tr3/assets/app.js');
const template = read('tr3/index.php');
// PHP tags are cut from the text; scripts and links are removed from the parsed DOM.
const source = new JSDOM(template.slice(template.toLowerCase().indexOf('<!doctype'))
  .replace(/<\?[\s\S]*?\?>/g, ''));
source.window.document.querySelectorAll('script, link').forEach(node => node.remove());
const html = source.serialize();
source.window.close();

async function until(check, description) {
  for (let i = 0; i < 100; i++) { if (check()) return; await pause(10); }
  assert.fail(description);
}

for (const [label, original, edit] of [
  ['Ukraine', '+380500000000', false],
  ['Thailand', '+66812345678', false],
  ['explicit edit', '+380500000000', true],
]) {
  test('Telegram return in Vietnamese: form, review and outbound booking agree (' + label + ')', async () => {
    // No external resources, vendor calls, session keys or actual reservations.
    const dom = new JSDOM(html, {
      url: 'https://veranda.test/tr3/?tg_state=fixture', runScripts: 'outside-only', pretendToBeVisual: true,
    });
    const w = dom.window;
    const d = w.document;
    const bookings = [];
    const day = new Date(Date.now() + 7 * 86400_000).toISOString().slice(0, 10);
    try {
      w.__TR_CONFIG__ = { lang: 'vi', locale: 'vi-VN' };
      w.libphonenumber = libphonenumber;
      w.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {} });
      w.scrollTo = () => {};
      w.HTMLElement.prototype.scrollIntoView = () => {};
      w.fetch = async (input, options = {}) => {
        const url = new URL(input);
        assert.equal(url.origin, 'https://veranda.test');
        const action = url.searchParams.get('ajax');
        const result = { ok: true };
        if (action === 'tg_state_get') {
          assert.equal(url.searchParams.get('code'), 'fixture');
          result.payload = { res_date: day, table_label: '4', poster_table_id: '4', guests: 2,
            start: day + 'T18:00:00', name: 'Test guest', phone: original, spot_id: 1, hall_id: 2 };
          result.tg = { user_id: 1, username: 'test_guest' };
        }
        if (action === 'free_tables') result.free_table_ids = ['4'];
        if (action === 'submit_booking') bookings.push(JSON.parse(options.body));
        return new Response(JSON.stringify(result), { headers: { 'Content-Type': 'application/json' } });
      };

      // Execute the full unmodified entrypoint, not extracted phone helpers.
      w.eval(app);
      await until(() => !new URL(w.location.href).searchParams.has('tg_state'), 'return did not finish');
      const phone = d.getElementById('reqPhone');
      const shown = () => phone.value.split('|')[0].trim();
      assert.equal(shown(), original);
      assert.equal(phone.readOnly, true);
      const foreign = '+84900000000';
      phone.value = foreign;
      phone.dispatchEvent(new w.Event('input', { bubbles: true }));
      assert.equal(shown(), original, 'autofill input must not change the restored draft');

      if (edit) {
        d.getElementById('reqEditPhone').click();
        assert.equal(phone.readOnly, false);
      }
      phone.value = foreign; // silent replacement in locked mode; intentional input only after edit
      if (edit) phone.dispatchEvent(new w.Event('input', { bubbles: true }));
      const expected = edit ? foreign : original;
      d.getElementById('reqForm').dispatchEvent(new w.Event('submit', { bubbles: true, cancelable: true }));
      await until(() => d.querySelector('.bc-summary'), 'review not displayed');
      assert.ok(d.querySelector('.bc-summary').textContent.includes(expected));
      assert.equal(bookings.length, 0, 'review alone must not submit');
      d.getElementById('capModalYes').click();
      await until(() => bookings.length > 0, 'confirmation did not send a local request');
      assert.equal(bookings.length, 1);
      assert.equal(bookings[0].phone, expected);
      assert.equal(bookings[0].lang, 'vi');
    } finally { w.close(); }
  });
}
