/*
 * Save draft saves without reloading the page (1.227.2), as Update has since
 * 1.225.1: the person stays where they were in the report, scrolled to the
 * same place with the same sections open, and is told it saved or did not.
 *
 * A stand-in for WordPress's post.php: the real admin script on a draft
 * record's form, with the save answered by the page WordPress shows after it
 * redirects (the saved edit screen). Made-up values only.
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname } from 'node:path';
import { createServer } from 'node:http';
import { chromium, launchOptions } from './pw.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const root = here + '/../../';
const jq = readFileSync(here + '/jquery.js', 'utf8');
const admin = readFileSync(root + 'assets/js/bftd-admin.js', 'utf8');

let fail = 0;
const check = (ok, msg) => { console.log(`${ok ? '  ok ' : 'FAIL'}  ${msg}`); if (!ok) fail++; };

const page = (o) => `<!doctype html><html><head><meta charset="utf-8">
<script>${jq}</script>
<script>window.BFTD = {"ajax_url":"/wp-admin/admin-ajax.php","nonce":"n","post_id":"5","autosave":"0","modified":"${o.modified}","ajax_update":"${o.ajax ?? '1'}"}; jQuery.fn.sortable = function () { return this; };</script>
</head><body class="wp-admin"><div class="wrap"><h1 class="wp-heading-inline">Edit reading diagnostic</h1><hr class="wp-header-end">
${o.message ? '<div id="message" class="notice notice-success"><p>' + o.message + '</p></div>' : ''}
${o.flash || ''}
<form id="post" method="post" action="post.php">
<input type="hidden" id="original_post_status" name="original_post_status" value="${o.status}">
${'auto-draft' === o.status ? '<input type="hidden" id="auto_draft" name="auto_draft" value="1">' : ''}
<input type="hidden" name="_wpnonce" value="${o.nonce}">
<input type="hidden" name="bftd_rows[assessment][samples][0][id]" value="${o.rowid}">
<div id="submitpost"><div id="major-publishing-actions">
${'publish' === o.status ? '' : '<div id="save-action"><input type="submit" name="save" id="save-post" value="Save Draft"><span class="spinner"></span></div>'}
<div id="publishing-action"><span class="spinner"></span>${'publish' === o.status ? '<input type="submit" name="save" id="publish" value="Update">' : '<input type="submit" name="publish" id="publish" value="Publish">'}</div></div></div>
<div class="postbox" id="box-one"><div class="bftd-section" id="bftd-sec-1"><div class="bftd-section-head"><span class="bftd-section-meta"><span class="bftd-pill bftd-pill-${o.tone}">${o.pill}</span></span></div>
<input type="text" name="bftd[assessment][overview]" id="overview" value="${o.overview}"></div></div>
<div style="height:3000px"></div>
<div class="postbox closed" id="box-two"><div class="bftd-section" id="bftd-sec-2"><input type="text" name="bftd[assessment][plan]" id="plan" value="${o.plan}"></div></div>
</form></div>
<div class="postbox" id="bftd_preview"><div class="inside">${'auto-draft' === o.status ? '' : '<a id="pv" href="/?bftd_preview=5">Preview this report</a>'}<a href="/?bftd_preview=sample-diagnostic">View a sample report</a></div></div>
${o.first ? "<script>window.__stayed = 'yes';</script>" : ""}
<script>${admin}</script></body></html>`;

const before = { first: true, modified: '2026-12-01 09:00:00', status: 'draft', nonce: 'old', rowid: '', tone: 'quiet is-stale', pill: 'Not saved yet', overview: 'Started', plan: 'Plan' };
const after  = { modified: '2026-12-08 10:00:00', status: 'draft', nonce: 'fresh', rowid: 'r77', tone: 'quiet', pill: 'Draft', overview: 'Written', plan: 'Plan', message: 'Reading diagnostic draft updated.' };
const refused = `<!doctype html><html><body id="error-page"><div class="wp-die-message">The link you followed has expired.</div></body></html>`;

/* A real little server, because WordPress answers a save with a redirect
   to the edit screen, and a redirect is what tells the page its address. */
async function run(answer, start = before, opts = {}) {
  const posts = [];
  const server = createServer((req, res) => {
    if ('POST' === req.method) {
      const chunks = [];
      req.on('data', c => chunks.push(c));
      req.on('end', () => {
        posts.push(Buffer.concat(chunks).toString('utf8'));
        if (answer.status) { res.writeHead(answer.status, { 'content-type': 'text/html' }); return res.end(answer.body); }
        res.writeHead(302, { location: '/wp-admin/post.php?post=5&action=edit&message=10' });
        res.end();
      });
      return;
    }
    res.writeHead(200, { 'content-type': 'text/html' });
    res.end(req.url.includes('message=10') ? answer.body : page(start));
  });
  await new Promise(ok => server.listen(0, '127.0.0.1', ok));
  const base = 'http://127.0.0.1:' + server.address().port;
  const browser = await chromium.launch(launchOptions);
  browser.on('disconnected', () => server.close());
  const p = await browser.newPage({ viewport: { width: 1000, height: 700 } });
  const errors = [];
  p.on('pageerror', e => errors.push(e.message));
  await p.goto(base + ('auto-draft' === start.status ? '/wp-admin/post-new.php?post_type=bftd_assessment' : '/wp-admin/post.php?post=5&action=edit'));
  await p.fill('#overview', 'Written');
  if (opts.scroll) {
    // Half way down the report, pressing the button in the side column,
    // which is sticky on the real screen.
    await p.evaluate(() => window.scrollTo(0, 900));
    await p.evaluate(() => { window.__top = document.getElementById('overview').getBoundingClientRect().top; });
    await p.evaluate(b => document.querySelector(b).click(), opts.button || '#save-post');
  } else {
    await p.click(opts.button || '#save-post');
  }
  await p.waitForTimeout(800);
  return { browser, p, posts, errors };
}

/* Save draft stays on the page. */
let { browser, p, posts, errors } = await run({ body: page(after) }, before, { scroll: true });
check(errors.length === 0, 'the page runs without errors' + (errors.length ? ': ' + errors[0] : ''));
check(1 === posts.length && /name="save"\r?\n\r?\nSave Draft/.test(posts[0]) && /name="bftd\[assessment\]\[overview\]"\r?\n\r?\nWritten/.test(posts[0]), 'Save draft sends the whole form, the button included, to post.php');
check(!/name="publish"/.test(posts[0]), 'and not as Publish');
check('yes' === await p.evaluate(() => window.__stayed), 'the page does not reload');
check(await p.evaluate(() => Math.abs(document.getElementById('overview').getBoundingClientRect().top - window.__top) < 1), 'the report stays exactly where it was on screen, the notice at the top pushing nothing down');
check('Reading diagnostic draft updated.' === await p.textContent('#major-publishing-actions .bftd-save-line'), 'and the same words show beside the buttons, which are in view');
check(await p.evaluate(() => document.getElementById('box-two').classList.contains('closed') && !document.getElementById('box-one').classList.contains('closed')), 'and the sections stay open or closed as they were');
check('Reading diagnostic draft updated.' === await p.textContent('.bftd-update-notice p'), 'the saved page\'s own message is shown');
check('status' === await p.getAttribute('.bftd-update-notice', 'role'), 'and read out to a screen reader');
check('Draft' === await p.textContent('#bftd-sec-1 .bftd-pill'), 'the section pill is the saved one');
check('r77' === await p.inputValue('input[name="bftd_rows[assessment][samples][0][id]"]') && 'fresh' === await p.inputValue('input[name="_wpnonce"]'), 'a new row\'s id and the fresh nonce are taken in');
check(!(await p.isDisabled('#save-post')) && !(await p.isDisabled('#publish')), 'and both buttons can be pressed again');
await p.fill('#overview', 'Written again');
await p.click('#save-post');
await p.waitForTimeout(800);
check(2 === posts.length && 'yes' === await p.evaluate(() => window.__stayed), 'a second Save draft also saves in place');
await browser.close();

/* A one-time warning from the save comes across. */
const flash = '<div class="notice notice-warning"><p><strong>Kept as a draft.</strong> There is already a draft for this student on this date.</p></div>';
// WordPress's own browser backup notice, kept hidden until its script needs it.
const backup = '<div id="local-storage-notice" class="notice is-dismissible hidden"><p>The backup of this post in your browser is different.</p></div>';
({ browser, p } = await run({ body: page({ ...after, flash: flash + backup }) }));
check('yes' === await p.evaluate(() => window.__stayed) && 1 === await p.locator('.notice-warning:has-text("There is already a draft")').count(), 'a warning the saved page shows once is shown here too');
check(0 === await p.locator('#local-storage-notice').count(), 'but not a notice WordPress keeps hidden');
await browser.close();
const named = '<div id="bftd-named" class="notice notice-info"><p>A notice with a name, already here (v1).</p></div>';
({ browser, p } = await run({ body: page({ ...after, flash: named.replace('v1', 'v2') }) }, { ...before, flash: named }));
check(1 === await p.locator('#bftd-named').count(), 'nor a second copy of one already on the page');
await browser.close();

/* Publish on a draft changes what the screen is: it goes to the saved page. */
({ browser, p, posts } = await run({ body: page({ ...after, status: 'publish', message: 'Published.' }) }, before, { button: '#publish' }));
check(1 === posts.length && null === await p.evaluate(() => window.__stayed || null), 'Publish on a draft submits the ordinary way');
await browser.close();

/* A brand new record: saved in place, and the address becomes the record's. */
({ browser, p, posts } = await run({ body: page(after) }, { ...before, status: 'auto-draft' }));
check('yes' === await p.evaluate(() => window.__stayed), 'a brand new record\'s first Save draft stays on the page');
check(/post\.php\?post=5&action=edit$/.test(p.url()), 'and the address is the saved record\'s, so a refresh opens it');
check(0 === await p.locator('#auto_draft').count() && 'draft' === await p.inputValue('#original_post_status'), 'and the form is a draft\'s now');
check('/?bftd_preview=5' === await p.getAttribute('#bftd_preview a', 'href'), 'and the preview link is there at once, not only the sample (1.231.0)');
await browser.close();

/* A refused save: said here, nothing lost. */
({ browser, p } = await run({ status: 403, body: refused }));
check('yes' === await p.evaluate(() => window.__stayed), 'a refused save keeps the page');
check(/Not saved: The link you followed has expired\..*press Save draft again/.test(await p.textContent('.bftd-update-notice.notice-error p')), 'and says it was not saved, and why');
check('alert' === await p.getAttribute('.bftd-update-notice', 'role'), 'out loud');
check('Not saved. Press Save draft again.' === await p.textContent('.bftd-save-line.is-bad'), 'and beside the buttons');
check('Written' === await p.inputValue('#overview') && !(await p.isDisabled('#save-post')), 'with what was typed still there to try again');
await browser.close();

/* Not a record of ours: Save draft submits as before. */
({ browser, p, posts } = await run({ body: page(after) }, { ...before, ajax: '0' }));
check(1 === posts.length && null === await p.evaluate(() => window.__stayed || null), 'a screen that is not ours submits the ordinary way');
await browser.close();

console.log(fail ? `\n${fail} failure(s)` : '\nAll checks passed.');
process.exit(fail ? 1 : 0);
