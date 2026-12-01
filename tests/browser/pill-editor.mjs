/*
 * A section's pill says "Not saved yet" only once somebody changes something
 * (Karl, 1.224.1: "why does it say not saved yet when its published"). A text
 * editor loading its saved words is not a change.
 */
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { dirname } from 'node:path';
import { chromium, launchOptions } from './pw.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const page_path = execFileSync('php', [here + '/build-pill-editor.php']).toString().trim();
let fail = 0;
const check = (ok, msg) => { console.log(`${ok ? '  ok ' : 'FAIL'}  ${msg}`); if (!ok) fail++; };

const browser = await chromium.launch(launchOptions);
const p = await browser.newPage();
const errors = [];
p.on('pageerror', e => errors.push(e.message));
await p.goto('file://' + page_path);
await p.waitForFunction(() => window.tinymce && tinymce.get('ed1') && tinymce.get('ed1').initialized, null, { timeout: 10000 });
await p.waitForTimeout(400);
const pill = id => p.evaluate(i => document.querySelector('#bftd-' + i + ' .bftd-pill').textContent, id);

check(errors.length === 0, 'the page loads without errors' + (errors.length ? ': ' + errors[0] : ''));
check('Shown to the family' === await pill('overview'), 'opening a saved report leaves the pill as it was, got ' + await pill('overview'));
check('Shown to the family' === await pill('other'), 'and the section without an editor too');

// Clicking into the editor and moving around is not a change either.
await p.frameLocator('#ed1_ifr').locator('body').click();
await p.keyboard.press('End');
await p.waitForTimeout(150);
check('Shown to the family' === await pill('overview'), 'clicking into the text and moving the cursor changes nothing');

await p.keyboard.type(' More.');
await p.waitForTimeout(150);
check('Not saved yet' === await pill('overview'), 'typing in the editor does say Not saved yet');
check('Shown to the family' === await pill('other'), 'only for that section');

await p.fill('#box1', 'changed');
await p.waitForTimeout(100);
check('Not saved yet' === await pill('other'), 'and a typed box still says so for its own section');

// A save repaints the pills; the editor's words are then the saved ones.
await p.evaluate(() => { const el = document.querySelector('#bftd-overview .bftd-pill'); el.className = 'bftd-pill bftd-pill-good'; el.textContent = 'Shown to the family'; jQuery(document).trigger('bftd:saved'); });
await p.frameLocator('#ed1_ifr').locator('body').click();
await p.keyboard.press('Home');
await p.waitForTimeout(150);
check('Shown to the family' === await pill('overview'), 'after a save, moving the cursor does not bring Not saved yet back');
await p.keyboard.type('Then ');
await p.waitForTimeout(150);
check('Not saved yet' === await pill('overview'), 'but typing again does');

await browser.close();
console.log(fail ? `\n${fail} failure(s)` : '\nAll checks passed.');
process.exit(fail ? 1 : 0);
