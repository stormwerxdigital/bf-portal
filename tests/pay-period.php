<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * The pay calendar.
 *
 * Two periods a month and twenty-four a year, which sounds like arithmetic
 * until February. A period that "ends on the 30th" is wrong in two months of
 * every year and wrong by a day every fourth February, and the symptom is a
 * lesson taught on the 31st being paid in the wrong half of the wrong month
 * and nobody noticing until a tutor counts their own.
 *
 * So the edges are what is tested: month ends of every length, the turn of
 * the year, and the two boundary days a period is decided by.
 */
require __DIR__ . '/wp-stubs.php';
define('BFTD_PATH', dirname(__DIR__) . '/');
if (!defined('BFTD_URL')) define('BFTD_URL', '');

require BFTD_PATH . 'includes/class-bftd-pay-period.php';

$fail = 0;
function check($ok, $msg) { global $fail; echo ($ok ? "  ok   " : "FAIL  ") . $msg . "\n"; if (!$ok) $fail++; }
function is($got, $want, $msg) { check($got === $want, $msg . ($got === $want ? '' : " (got " . var_export($got, true) . ", wanted " . var_export($want, true) . ")")); }

/* ---- which period a day is in ---- */
is(BFTD_Pay_Period::key_for('2026-09-09'), '2026-09-A', 'the ninth opens a period');
is(BFTD_Pay_Period::key_for('2026-09-24'), '2026-09-A', 'the twenty-fourth is the last day of it');
is(BFTD_Pay_Period::key_for('2026-09-25'), '2026-09-B', 'and the twenty-fifth opens the next');
is(BFTD_Pay_Period::key_for('2026-10-08'), '2026-09-B', 'which runs to the eighth of the month after');
is(BFTD_Pay_Period::key_for('2026-10-09'), '2026-10-A', 'and the ninth begins again');
is(BFTD_Pay_Period::key_for('2026-12-01'), '2026-11-B', 'the first of December is in the period that began in November');
is(BFTD_Pay_Period::key_for('2027-01-03'), '2026-12-B', 'and the third of January in the one that began in December');

/* The end of a period that crosses a month, including February. */
is(BFTD_Pay_Period::end('2026-09-B'), '2026-10-08', 'a period begun in September ends on 8 October');
is(BFTD_Pay_Period::end('2026-12-B'), '2027-01-08', 'one begun in December ends in January');
is(BFTD_Pay_Period::end('2026-01-B'), '2026-02-08', 'one begun in January ends in February');
is(BFTD_Pay_Period::start('2026-09-A'), '2026-09-09', 'the first period starts on the ninth');
is(BFTD_Pay_Period::start('2026-09-B'), '2026-09-25', 'the second on the twenty-fifth');
is(BFTD_Pay_Period::end('2026-09-A'), '2026-09-24', 'and the first ends on the twenty-fourth');
is(BFTD_Pay_Period::key_for('2028-03-08'), '2028-02-B', 'a period begun in a leap February reaches 8 March');
is(BFTD_Pay_Period::pay_date('2028-02-A'), '2028-02-29', 'and a period ending in a leap February is paid on the 29th');
is(BFTD_Pay_Period::pay_date('2100-02-A'), '2100-02-28', 'a century that is not a leap year is not one here either');
is(BFTD_Pay_Period::pay_date('2000-02-A'), '2000-02-29', 'and one that is, is');

/* ---- bad dates ---- */
is(BFTD_Pay_Period::key_for('2026-09-31'), '', 'a date that does not exist is in no period at all');
is(BFTD_Pay_Period::key_for('2026-02-30'), '', 'nor is the 30th of February');
is(BFTD_Pay_Period::key_for('not a date'), '', 'nor is something that is not a date');
is(BFTD_Pay_Period::key_for(''), '', 'nor is nothing');

/* ---- walking along them ---- */
is(BFTD_Pay_Period::previous('2026-09-B'), '2026-09-A', 'the period before the second is the first');
is(BFTD_Pay_Period::previous('2026-09-A'), '2026-08-B', 'and before the first is last month\'s second');
is(BFTD_Pay_Period::previous('2026-01-A'), '2025-12-B', 'over the turn of the year');
is(BFTD_Pay_Period::next('2026-12-B'), '2027-01-A', 'and forwards over it too');
is(BFTD_Pay_Period::next('2026-09-A'), '2026-09-B', 'the period after the first is the second');

/* ---- when each is paid ---- */
is(BFTD_Pay_Period::pay_date('2026-09-A'), '2026-09-30', 'the 9th to the 24th is paid on the last day of the month');
is(BFTD_Pay_Period::pay_date('2026-11-B'), '2026-12-15', '25 November to 8 December is paid on 15 December');
is(BFTD_Pay_Period::pay_date('2026-12-A'), '2026-12-31', 'and 9 to 24 December on 31 December');
is(BFTD_Pay_Period::pay_date('2026-12-B'), '2027-01-15', 'one begun in December is paid in January');
is(BFTD_Pay_Period::tax_year('2026-12-B'), 2027, 'and taxed in the year it is paid');
is(BFTD_Pay_Period::tax_year('2026-12-A'), 2026, 'while 9 to 24 December is taxed in 2026');
is(BFTD_Pay_Period::label('2026-11-B'), '25 November to 8 December 2026', 'a period across a month names both');
is(BFTD_Pay_Period::label('2026-12-B'), '25 December 2026 to 8 January 2027', 'and across a year');
is(BFTD_Pay_Period::label('2026-12-A'), '9 to 24 December 2026', 'one inside a month names it once');

/* ---- the one to run ---- */
is(BFTD_Pay_Period::payable('2026-12-15'), '2026-11-B', 'on pay day, the period paid that day');
is(BFTD_Pay_Period::payable('2026-12-16'), '2026-12-A', 'the day after, the next one');
is(BFTD_Pay_Period::payable('2026-12-31'), '2026-12-A', 'on the 31st, the one paid that day');
is(BFTD_Pay_Period::payable('2027-01-01'), '2026-12-B', 'and then the one paid on 15 January');
is(BFTD_Pay_Period::payable('2026-12-05'), '2026-11-B', 'before the period ends, it is still the next to be paid');
is(BFTD_Pay_Period::PER_YEAR, 24, 'twenty-four periods a year, which is what the tax formula asks for');

/* ---- holding a date ---- */
check(BFTD_Pay_Period::holds('2026-09-A', '2026-09-24'), 'a period holds its own last day');
check(!BFTD_Pay_Period::holds('2026-09-A', '2026-09-25'), 'and not the next one');
check(!BFTD_Pay_Period::holds('2026-09-B', '2026-10-09'), 'nor a day after it ends');
check(BFTD_Pay_Period::holds('2026-09-B', '2026-10-01'), 'while a period holds the first days of the next month');

/* ---- the picker's list ---- */
$recent = BFTD_Pay_Period::recent(4, '2026-01-A');
is($recent, array('2026-01-A', '2025-12-B', '2025-12-A', '2025-11-B'), 'the picker runs backwards from the period given');
is(count(BFTD_Pay_Period::recent(0, '2026-01-A')), 1, 'and always offers at least one');

/* The picker has to contain the period it is showing. A select whose value
   is not one of its options shows the first option instead, so the heading
   says one fortnight and the rows under it are another. */
$ahead = BFTD_Pay_Period::around('2027-06-A', 6);
check(in_array('2027-06-A', $ahead, true), 'the picker always contains the period being looked at, even a future one');
$behind = BFTD_Pay_Period::around('2020-01-A', 6);
check(in_array('2020-01-A', $behind, true), 'and one long past');
check(in_array(BFTD_Pay_Period::current(), BFTD_Pay_Period::around(''), true), 'and today, when nothing was asked for');

/* ---- how it reads ---- */
check(false !== strpos(BFTD_Pay_Period::label('2026-09-B'), 'September'), 'a period reads as dates, not as a key');
is(BFTD_Pay_Period::valid('2026-13-A'), false, 'there is no thirteenth month');
is(BFTD_Pay_Period::valid('2026-09-C'), false, 'and no third half of one');
is(BFTD_Pay_Period::valid('2026-09-A'), true, 'a real key is a real key');

exit($fail ? 1 : 0);
