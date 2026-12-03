import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
import { JSDOM } from 'jsdom';
import * as libphonenumber from 'libphonenumber-js';

const read = path => readFileSync(new URL('../../../' + path, import.meta.url), 'utf8');
const app = read('tr3/assets/app.js');
const html = read('tr3/index.php');
const server = read('tr3/api_states.php');
const section = (start, end) => {
  const i = app.indexOf(start), j = app.indexOf(end, i + 1);
  assert.ok(i >= 0 && j > i, start);
  return app.slice(i, j);
};

function mount() {
  const { window } = new JSDOM('<input id="phone" type="tel"><button id="reqEditPhone" hidden>Edit</button>');
  const { document, Event } = window;
  const reqPhone = document.getElementById('phone');
  const button = document.getElementById('reqEditPhone');
  const api = runInNewContext(
    section('const phoneDigits =', '    if (reqGuests) {') +
    section('const getPhoneE164 =', '      const syncSubmitState') +
    ';({ getPhoneE164, setTelegramPhoneLock, isPhoneValid, applyPhoneMask })',
    { document, reqPhone, messengerLinked: { telegram: true }, linkedTg: { user_id: 1, username: 'fixture' },
      formatTgUsername: s => s, syncSubmitState() {}, libphonenumber }
  );
  const input = value => { reqPhone.value = value; reqPhone.dispatchEvent(new Event('input')); };
  return { ...api, reqPhone, button, input };
}

test('explicit international country codes survive formatting and are not guessed for local digits', () => {
  const ui = mount();
  ui.input('+380 50 000 00 00');
  assert.equal(ui.getPhoneE164(), '+380500000000');
  assert.equal(ui.isPhoneValid(ui.getPhoneE164()), true);
  ui.input('+84 90 000 00 00');
  assert.equal(ui.getPhoneE164(), '+84900000000');
  ui.input('0900000000');
  assert.equal(ui.getPhoneE164(), '');
  ui.input('+');
  assert.equal(ui.reqPhone.value, '+');
});

test('a returned Telegram draft supplies both displayed and submitted phone despite competing autofill', () => {
  const ui = mount();
  const phone = '+380500000000';
  ui.setTelegramPhoneLock(phone);
  assert.equal(ui.reqPhone.readOnly, true);
  assert.equal(ui.button.hidden, false);
  assert.equal(ui.reqPhone.value, phone);
  ui.reqPhone.value = '+84900000000'; // silent autofill-like write
  assert.equal(ui.getPhoneE164(), phone);
  ui.input('+84900000000'); // autofill-like input event
  assert.equal(ui.reqPhone.value.split(' |')[0], phone);
  assert.equal(ui.getPhoneE164(), phone);
  ui.button.click();
  assert.equal(ui.reqPhone.readOnly, false);
  assert.equal(ui.button.hidden, true);
  assert.equal(ui.getPhoneE164(), phone);
  ui.input('+12025550123'); // intentional edit
  assert.equal(ui.getPhoneE164(), '+12025550123');
});

test('Telegram create stores the canonical field, and restore uses that field, not identity data', () => {
  const outbound = section('const startTelegramFlow =', '    if (msgrTgBtn) {');
  const back = section('const restoreFromTgState =', '    const restoreFromWaState =');
  assert.match(outbound, /const phone = getPhoneE164\(\)/);
  assert.match(outbound, /JSON\.stringify\(\{[^\n]+\bphone\b/);
  assert.match(back, /const phone = String\(p\.phone/);
  assert.match(back, /openRequestForm\(\{[^\n]+\bphone\b[^\n]+lockTelegramPhone:/);
  assert.match(server, /\$payload\['phone'\] = \$phone;/);
  assert.match(html, /id="reqPhone"[^>]+autocomplete="off"[^>]+inputmode="tel"/);
});
