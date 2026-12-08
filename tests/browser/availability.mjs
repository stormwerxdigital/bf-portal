/*
 * Conflicts said while a booking is picked (Karl, 1.226.0), in a browser:
 * the real bftd-availability.js on a small booking form, the server stood in
 * for. Made-up values only.
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname } from 'node:path';
import { chromium, launchOptions } from './pw.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const js = readFileSync(here + '/../../assets/js/bftd-availability.js', 'utf8');
let fail = 0;
const check = (ok, msg) => { console.log(`${ok ? '  ok ' : 'FAIL'}  ${msg}`); if (!ok) fail++; };

const html = `<!doctype html><meta charset="utf-8"><form id="f">
<input name="date" value="2027-03-01"><input name="time" value="15:00"><input name="minutes" value="50">
<div id="box"></div></form>
<script>${js}</script>
<script>
  var f = document.getElementById('f');
  window.W = bftdAvail(document.getElementById('box'), function () {
    return f.elements.time.value ? { student_id: 40, date: f.elements.date.value, time: f.elements.time.value, minutes: f.elements.minutes.value, repeat: 'once' } : null;
  }, { ajax: '/wp-admin/admin-ajax.php', nonce: 'n', name: function () { return 'bftd_sched[0][override]'; } });
  f.addEventListener('change', function (e) { if (!e.target.classList.contains('bftd-avail-override')) W.run(); });
</script>`;

const browser = await chromium.launch(launchOptions);
const p = await browser.newPage();
const asked = [];
await p.route('http://portal.test/**', async route => {
  const req = route.request();
  if ('POST' === req.method()) {
    const body = req.postData() || '';
    asked.push(body);
    const time = (/name="time"\r?\n\r?\n([0-9:]+)/.exec(body) || [])[1];
    const data = '16:00' === time
      ? { conflicts: [{ when: 'Mon 1 Mar, 16:00', kind: 'blocked', label: 'Blocked off: Dentist', hard: false }, { when: 'Mon 8 Mar, 16:00', kind: 'unavailable', label: 'Outside the tutor\'s availability in GoHighLevel', hard: false }], hard: false, note: '', checked: true }
      : '18:00' === time
        ? { conflicts: [{ when: 'Mon 1 Mar, 18:00', kind: 'session', label: 'Already teaching a session with Ben Ray at 18:00', hard: true }], hard: true, note: '', checked: true }
        : { conflicts: [], hard: false, note: '', checked: true };
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data }) });
  }
  return route.fulfill({ status: 200, contentType: 'text/html', body: html });
});
await p.goto('http://portal.test/wp-admin/post.php');
const errors = [];
p.on('pageerror', e => errors.push(e.message));

await p.fill('input[name=time]', '16:00');
await p.dispatchEvent('input[name=time]', 'change');
await p.waitForSelector('.bftd-avail-list');
check(/action"\r?\n\r?\nbftd_availability/.test(asked[0]) && /student_id"\r?\n\r?\n40/.test(asked[0]), 'a change asks the server about this booking');
check(2 === await p.locator('.bftd-avail-list li').count() && /Blocked off: Dentist/.test(await p.textContent('#box')), 'each conflict is said straight away, with its date');
check(await p.isVisible('.bftd-avail-override') && 'bftd_sched[0][override]' === await p.getAttribute('.bftd-avail-override', 'name'), 'with Book anyway for this booking, posted with the form');
check(false === await p.evaluate(() => W.override()), 'not ticked until somebody ticks it');
await p.check('.bftd-avail-override');
check(true === await p.evaluate(() => W.override()) && 1 === asked.length, 'ticked, it says so, and ticking does not ask again');

await p.fill('input[name=time]', '17:00');
await p.dispatchEvent('input[name=time]', 'change');
await p.waitForSelector('.bftd-avail-clear');
check(/Free in GoHighLevel/.test(await p.textContent('#box')) && 0 === await p.locator('.bftd-avail-override').count(), 'a free time says so, and offers nothing to override');

await p.fill('input[name=time]', '18:00');
await p.dispatchEvent('input[name=time]', 'change');
await p.waitForSelector('.bftd-avail-list');
check(/cannot be booked/.test(await p.textContent('#box')) && 0 === await p.locator('.bftd-avail-override').count(), 'another of the portal\'s own sessions cannot be overridden: no tick box');
check(0 === errors.length, 'no errors' + (errors.length ? ': ' + errors[0] : ''));

await browser.close();
console.log(fail ? `\n${fail} failure(s)` : '\nAll checks passed.');
process.exit(fail ? 1 : 0);
