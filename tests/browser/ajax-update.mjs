/*
 * Update saves without reloading the page (Karl, 1.225.1: "whenever update is
 * clicked, it must update with ajax, instead of reloading the page").
 *
 * A stand-in for WordPress's post.php: the real admin script on a published
 * record's form, with the save answered by the page WordPress shows after
 * it redirects (the saved edit screen). Made-up values only.
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname } from 'node:path';
import { chromium, launchOptions } from './pw.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const root = here + '/../../';
const jq = readFileSync(here + '/jquery.js', 'utf8');
const admin = readFileSync(root + 'assets/js/bftd-admin.js', 'utf8');

let fail = 0;
const check = (ok, msg) => { console.log(`${ok ? '  ok ' : 'FAIL'}  ${msg}`); if (!ok) fail++; };

const page = (o) => `<!doctype html><html><head><meta charset="utf-8">
<script>${jq}</script>
<script>window.BFTD = {"ajax_url":"/wp-admin/admin-ajax.php","nonce":"n","post_id":"5","autosave":"0","modified":"${o.modified}","ajax_update":"${o.ajax}"}; jQuery.fn.sortable = function () { return this; };</script>
</head><body class="wp-admin"><div class="wrap"><h1 class="wp-heading-inline">Edit student</h1><hr class="wp-header-end">
${o.message ? '<div id="message" class="notice notice-success"><p>' + o.message + '</p></div>' : ''}
<form id="post" method="post" action="post.php">
<input type="hidden" id="original_post_status" value="${o.status}">
<input type="hidden" name="_wpnonce" value="${o.nonce}">
<input type="hidden" name="bftd_rows[student][sched][0][id]" value="${o.rowid}">
${o.extra || ''}
<div class="bftd-section" id="bftd-student"><div class="bftd-section-head"><span class="bftd-section-meta"><span class="bftd-pill bftd-pill-${o.tone}">${o.pill}</span></span></div>
<input type="text" name="bftd[student][grade]" id="grade" value="${o.grade}"></div>
<div id="submitpost"><div id="publishing-action"><span class="spinner"></span><input type="submit" name="save" id="publish" value="Update"></div></div>
</form></div>
${o.first ? "<script>window.__stayed = 'yes';</script>" : ""}
<script>${admin}</script></body></html>`;

const before = { first: true, modified: '2026-12-01 09:00:00', ajax: '1', status: 'publish', nonce: 'old', rowid: '', tone: 'quiet is-stale', pill: 'Not saved yet', grade: '4' };
const after  = { modified: '2026-12-06 10:00:00', ajax: '1', status: 'publish', nonce: 'fresh', rowid: 'r123', tone: 'good', pill: 'Shown to the family', grade: '5', message: 'Student updated.' };

async function run(savedPage, start = before) {
  const browser = await chromium.launch(launchOptions);
  const p = await browser.newPage();
  const posts = [];
  const errors = [];
  p.on('pageerror', e => errors.push(e.message));
  await p.route('http://portal.test/wp-admin/post.php**', async route => {
    const req = route.request();
    if ('POST' === req.method()) {
      posts.push(req.postData() || '');
      // WordPress redirects to the edit screen; the page that arrives is the saved one.
      return route.fulfill({ status: 200, contentType: 'text/html', body: savedPage });
    }
    return route.fulfill({ status: 200, contentType: 'text/html', body: posts.length ? savedPage : page(start) });
  });
  await p.goto('http://portal.test/wp-admin/post.php?post=5&action=edit');
  await p.fill('#grade', '5');
  await p.click('#publish');
  await p.waitForTimeout(800);
  return { browser, p, posts, errors };
}

/* A plain update stays on the page. */
let { browser, p, posts, errors } = await run(page(after));
check(errors.length === 0, 'the page runs without errors' + (errors.length ? ': ' + errors[0] : ''));
check(1 === posts.length && /name="save"[\s\S]*Update/.test(posts[0]) && /name="bftd\[student\]\[grade\]"\r?\n\r?\n5/.test(posts[0]), 'Update sends the whole form, the button included, to post.php');
check('yes' === await p.evaluate(() => window.__stayed), 'and the page does not reload');
check('Student updated.' === await p.textContent('.bftd-update-notice p'), 'the saved page\'s own notice is shown');
check('Shown to the family' === await p.textContent('#bftd-student .bftd-pill'), 'the section pill is the saved one, not "Not saved yet"');
check('r123' === await p.inputValue('input[name="bftd_rows[student][sched][0][id]"]') && 'fresh' === await p.inputValue('input[name="_wpnonce"]'), 'a new row\'s id and the fresh nonce are taken in, so the next Update does not add the row twice');
check(!(await p.isDisabled('#publish')), 'and Update can be pressed again');
await p.fill('#grade', '6');
await p.click('#publish');
await p.waitForTimeout(800);
check(2 === posts.length && 'yes' === await p.evaluate(() => window.__stayed), 'a second Update also saves in place');
await browser.close();

/* A save the server kept as a draft: show it as WordPress would. */
({ browser, p, posts } = await run(page({ ...after, status: 'draft' })));
check(null === await p.evaluate(() => window.__stayed || null), 'a record that is no longer published after the save opens the saved page');
await browser.close();

/* The form came back with new parts: show the saved page. */
({ browser, p, posts } = await run(page({ ...after, extra: '<input type="hidden" name="bftd_rows[student][sched][1][id]" value="r124">' })));
check(null === await p.evaluate(() => window.__stayed || null), 'a form that came back with new parts opens the saved page');
await browser.close();

/* Not a published record: Update reloads as before. */
({ browser, p, posts } = await run(page(after), { ...before, ajax: '0' }));
check(1 === posts.length && null === await p.evaluate(() => window.__stayed || null), 'a draft or a screen that is not ours submits the ordinary way');
await browser.close();

console.log(fail ? `\n${fail} failure(s)` : '\nAll checks passed.');
process.exit(fail ? 1 : 0);
