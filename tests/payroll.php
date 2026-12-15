<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * Payroll (1.228.0). The expected deductions below are what the CRA's own
 * Payroll Deductions Online Calculator gave on 14 December 2026 for British
 * Columbia, semi-monthly: they are the CRA's figures, not this code's.
 */
require __DIR__ . '/wp-stubs.php';
define('BFTD_PATH', dirname(__DIR__) . '/');
if (!defined('BFTD_URL')) define('BFTD_URL', '');

$GLOBALS['POSTS'] = array();
$GLOBALS['META']  = array();
$GLOBALS['UMETA'] = array();
$GLOBALS['OPTS']  = array();
$GLOBALS['LOG']   = array();
$GLOBALS['NEXT']  = 1000;

function get_post($id = null) { return $GLOBALS['POSTS'][(int) $id] ?? null; }
function get_post_type($id) { return $GLOBALS['POSTS'][(int) $id]->post_type ?? ''; }
function get_the_title($id) { return $GLOBALS['POSTS'][(int) $id]->post_title ?? ''; }
function get_post_meta($id, $k, $s = false) { return $GLOBALS['META'][$id][$k] ?? ($s ? '' : array()); }
function update_post_meta($id, $k, $v) { $GLOBALS['META'][$id][$k] = $v; return true; }
function delete_post_meta($id, $k) { unset($GLOBALS['META'][$id][$k]); return true; }
function get_user_meta($id, $k, $s = false) { return $GLOBALS['UMETA'][$id][$k] ?? ($s ? '' : array()); }
function update_user_meta($id, $k, $v) { $GLOBALS['UMETA'][$id][$k] = $v; return true; }
function get_option($k, $d = '') { return $GLOBALS['OPTS'][$k] ?? $d; }
function update_option($k, $v) { $GLOBALS['OPTS'][$k] = $v; return true; }
function get_userdata($id) { return isset($GLOBALS['USERS'][$id]) ? (object) $GLOBALS['USERS'][$id] : null; }
function user_can($id, $cap) { return in_array($cap, $GLOBALS['CAPS'][$id] ?? array(), true); }
function get_current_user_id() { return $GLOBALS['ME'] ?? 0; }
function wp_is_post_revision($id) { return false; }
function register_post_type(...$a) {}
function add_action(...$a) {}
function is_admin() { return true; }
function current_user_can(...$a) { return true; }
function absint($n) { return abs((int) $n); }

function wp_insert_post($a, $wp_error = false) {
  $id = $GLOBALS['NEXT']++;
  $GLOBALS['POSTS'][$id] = (object) array_merge(
    array('ID' => $id, 'post_type' => '', 'post_status' => 'publish', 'post_title' => '', 'post_date' => '2026-09-01 09:00:00'),
    $a
  );
  $GLOBALS['POSTS'][$id]->ID = $id;
  return $id;
}
function wp_delete_post($id, $force = false) { unset($GLOBALS['POSTS'][(int) $id], $GLOBALS['META'][(int) $id]); return true; }
function wp_update_post($a) {
  $id = (int) $a['ID'];
  foreach ($a as $k => $v) { if ('ID' !== $k) $GLOBALS['POSTS'][$id]->$k = $v; }
  return $id;
}

/* get_posts, modelling the two queries the ledger actually makes: one by a
   single meta value, and one over a BETWEEN on a date string. A stub that
   ignored meta_query would report every entry as being in every period,
   which is the failure this file exists to catch. */
function get_posts($a) {
  $out = array();
  foreach ($GLOBALS['POSTS'] as $id => $p) {
    if ($p->post_type !== $a['post_type']) continue;
    if (isset($a['post_status']) && $p->post_status !== $a['post_status']) continue;

    if (isset($a['meta_key']) && isset($a['meta_value'])) {
      if ((string) ($GLOBALS['META'][$id][$a['meta_key']] ?? '') !== (string) $a['meta_value']) continue;
    }
    if (!empty($a['meta_query'])) {
      $ok = true;
      foreach ($a['meta_query'] as $q) {
        if (!is_array($q) || !isset($q['key'])) continue;
        $have = (string) ($GLOBALS['META'][$id][$q['key']] ?? '');
        if (($q['compare'] ?? '=') === 'BETWEEN') {
          if ($have < $q['value'][0] || $have > $q['value'][1]) { $ok = false; break; }
        } elseif ($have !== (string) $q['value']) { $ok = false; break; }
      }
      if (!$ok) continue;
    }
    $out[] = $id;
  }
  if (isset($a['posts_per_page']) && $a['posts_per_page'] > 0) $out = array_slice($out, 0, (int) $a['posts_per_page']);
  return $out;
}
function update_meta_cache($t, $ids) { return true; }

class BFTD_Audit { public static function log($what, $args = array()) { $GLOBALS['LOG'][] = $what; } }
class BFTD_Roles {
  const ADMIN_CAP = 'bftd_administer';
  const STAFF_CAP = 'bftd_staff';
  public static function is_staff($id = null) { return user_can($id ?: get_current_user_id(), self::STAFF_CAP); }
}
class BFTD_Schema { public static function meta_key($g, $k) { return '_bftd_' . str_replace('-', '_', $g) . '__' . $k; } }
class BFTD_CPT {
  const SESSION = 'bftd_session'; const ASSESSMENT = 'bftd_assessment'; const STUDENT_KEY = '_bftd_student_id';
  public static function student_id($post_id) { return (int) ($GLOBALS['META'][$post_id][self::STUDENT_KEY] ?? 0); }
}

/* Fields, reading the same meta keys the real one builds. */
class BFTD_Fields {
  public static function get($post_id, $section, $key) {
    return $GLOBALS['META'][$post_id][BFTD_Schema::meta_key($section, $key)] ?? '';
  }
  public static function set($post_id, $section, $key, $value) {
    $GLOBALS['META'][$post_id][BFTD_Schema::meta_key($section, $key)] = $value;
  }
}

function delete_user_meta($id, $k) { unset($GLOBALS['UMETA'][$id][$k]); return true; }
function add_option($k, $v) { if (isset($GLOBALS['OPTS'][$k])) return false; $GLOBALS['OPTS'][$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['OPTS'][$k]); return true; }
function wp_rand($a, $b) { static $n = 100; return ++$n; }
function is_wp_error($x) { return false; }

foreach (array('pay-period', 'stat-holidays', 'pay', 'stat-pay', 'pay-profile', 'payroll-rates', 'payroll-calc', 'payroll') as $f) require BFTD_PATH . "includes/class-bftd-$f.php";

$fail = 0;
function check($ok, $msg) { global $fail; echo ($ok ? "  ok   " : "FAIL  ") . $msg . "\n"; if (!$ok) $fail++; }
function is($got, $want, $msg) { check($got === $want, $msg . ($got === $want ? '' : " (got " . var_export($got, true) . ", wanted " . var_export($want, true) . ")")); }

/* ---- the CRA calculator's answers ---- */
$cra = array(
  // pay date, total pay, federal, provincial, CPP, EI, net (cents)
  array('2026-12-15', 60000, 0, 0, 2702, 978, 56320),
  array('2026-12-15', 130000, 6469, 1489, 6867, 2119, 113056),
  array('2026-12-15', 190000, 14233, 7454, 10437, 3097, 154779),
  array('2026-12-15', 260000, 24180, 12169, 14602, 4238, 204811),
  array('2026-12-15', 500000, 72886, 32635, 28882, 8150, 357447),
  array('2027-01-15', 130000, 6228, 1624, 6636, 2132, 113380),
  array('2027-01-15', 260000, 23561, 11447, 14111, 4264, 206617),
  array('2027-01-15', 135200, 6902, 2077, 6935, 2217, 117069),
  array('2027-01-15', 112840, 4003, 129, 5650, 1851, 101207),
);
foreach ($cra as $c) {
  $r = BFTD_Payroll_Calc::compute(BFTD_Payroll_Rates::for_date($c[0]), array('gross' => $c[1]));
  is(array($r['fed'], $r['prov'], $r['cpp'], $r['ei'], $r['net']), array($c[2], $c[3], $c[4], $c[5], $c[6]),
    'matches the CRA calculator: $' . ($c[1] / 100) . ' paid ' . $c[0]);
}

/* Vacation pay paid with every pay: the CRA calculator's Vacation pay box gives the same as one total (1.228.1). */
$v = BFTD_Payroll_Calc::compute(BFTD_Payroll_Rates::for_date('2027-01-15'), array('gross' => 130000, 'vacation_pct' => 4));
is(array($v['vacation'], $v['fed'], $v['prov'], $v['cpp'], $v['ei'], $v['net']), array(5200, 6902, 2077, 6935, 2217, 117069), 'matches the CRA calculator: $1,300 salary and $52 vacation pay');
$v = BFTD_Payroll_Calc::compute(BFTD_Payroll_Rates::for_date('2026-12-15'), array('gross' => 108500, 'vacation_pct' => 4));
is(array($v['vacation'], $v['tax'], $v['cpp'], $v['ei'], $v['net']), array(4340, 4249, 5846, 1839, 100906), 'and $1,085 salary with $43.40 vacation pay');

$t = BFTD_Payroll_Rates::for_date('2026-12-15');
is(BFTD_Payroll_Rates::for_date('2026-12-31')['from'], '2026-07-01', 'December 2026 uses the July 2026 figures');
is(BFTD_Payroll_Rates::for_date('2027-01-01')['from'], '2027-01-01', 'and January the 2027 ones');
check(null === BFTD_Payroll_Rates::for_date('2026-06-30'), 'there are none before July 2026');

/* ---- vacation, the employer's share, contractors, yearly limits ---- */
$r = BFTD_Payroll_Calc::compute($t, array('gross' => 100000, 'vacation_pct' => 4));
is(array($r['vacation'], $r['total']), array(4000, 104000), 'vacation pay is 4% on top');
is($r['er_cpp'], $r['cpp'], 'the employer matches CPP');
is($r['er_ei'], (int) round($r['ei'] * 1.4), 'and pays EI 1.4 times');
is($r['cost'], $r['total'] + $r['er_total'], 'total cost is pay plus the employer share');
is($r['remit'], $r['deductions'] + $r['er_cpp'] + $r['er_cpp2'] + $r['er_ei'], 'the CRA gets the deductions and the employer CPP and EI');
is($r['wcb'], 291, 'WorkSafeBC at the 765009 rate, $0.28 per $100');
$w = BFTD_Payroll_Calc::compute(array('wcb_rate' => 0.5) + $t, array('gross' => 100000));
is($w['wcb'], 500, 'and $5 on $1,000 at 0.50 per $100');
$c = BFTD_Payroll_Calc::compute($t, array('gross' => 100000, 'vacation_pct' => 4, 'contractor' => true));
is(array($c['net'], $c['deductions'], $c['er_total'], $c['vacation']), array(100000, 0, 0, 0), 'a contractor is paid the gross');
$m = BFTD_Payroll_Calc::compute($t, array('gross' => 260000, 'ytd_cpp' => 423045, 'ytd_ei' => 112307));
is(array($m['cpp'], $m['ei']), array(0, 0), 'nothing more once the yearly maximums are reached');
$m = BFTD_Payroll_Calc::compute($t, array('gross' => 500000, 'ytd_pensionable' => 7300000, 'ytd_cpp' => 423045));
is($m['cpp2'], 13600, 'CPP2 is 4% of the part above the first ceiling');

/* ---- remittance due dates ---- */
is(BFTD_Payroll_Rates::due_date('2026-12-15'), '2027-01-15', 'a December pay is due 15 January');
update_option(BFTD_Payroll_Rates::OPT_BUSINESS, array('remit' => 'twice'));
is(BFTD_Payroll_Rates::due_date('2026-12-15'), '2026-12-25', 'twice a month: the 25th');
is(BFTD_Payroll_Rates::due_date('2026-12-31'), '2027-01-10', 'and the 10th');
update_option(BFTD_Payroll_Rates::OPT_BUSINESS, array('remit' => 'quarterly'));
is(BFTD_Payroll_Rates::due_date('2026-11-15'), '2027-01-15', 'quarterly: after the quarter');
is(BFTD_Payroll_Rates::due_date('2027-02-15'), '2027-04-15', 'and April for the first');
unset($GLOBALS['OPTS'][BFTD_Payroll_Rates::OPT_BUSINESS]);

is(BFTD_Payroll_Rates::read_brackets("0, 6.14, 0\n50363, 7.7, 786"), array(array(0.0, 0.0614, 0.0), array(50363.0, 0.077, 786.0)), 'brackets typed in Settings read back');
check(null === BFTD_Payroll_Rates::read_brackets('nonsense'), 'and nonsense changes nothing');

/* ---- a pay run ---- */
$GLOBALS['USERS'] = array(7 => array('ID' => 7, 'display_name' => 'Tutor Seven'), 8 => array('ID' => 8, 'display_name' => 'Tutor Eight'), 9 => array('ID' => 9, 'display_name' => 'Boss'));
$GLOBALS['CAPS'] = array(7 => array(BFTD_Roles::STAFF_CAP), 8 => array(BFTD_Roles::STAFF_CAP), 9 => array(BFTD_Roles::STAFF_CAP, BFTD_Roles::ADMIN_CAP));
$GLOBALS['ME'] = 9;
update_user_meta(7, BFTD_Pay::META_KIND, BFTD_Pay::EMPLOYEE);
update_user_meta(7, BFTD_Pay::META_STARTED, '2024-01-10');
update_user_meta(8, BFTD_Pay::META_KIND, BFTD_Pay::CONTRACTOR);

function entry($tutor, $on, $cents, $approve = true) {
  static $n = 0;
  $id = BFTD_Pay::put(array('ref' => 'test:' . (++$n), 'source' => 0, 'tutor' => $tutor, 'student' => 0, 'kind' => BFTD_Pay::TAUGHT, 'on' => $on, 'at' => '', 'rate' => $cents, 'amount' => $cents));
  if ($approve) BFTD_Pay::decide($id, BFTD_Pay::APPROVED);
  return $id;
}

$P = '2026-11-B';
$a = entry(7, '2026-12-01', 65000);
$b = entry(7, '2026-12-02', 60000);
$c = entry(8, '2026-12-03', 40000);
$d = entry(7, '2026-12-04', 5000, false);

$v = BFTD_Payroll::preview(7, $P, '2026-12-15');
is($v['gross'], 125000, 'approved entries only are ready to pay');
is(array($v['vacation'], $v['total'], $v['net']), array(5000, 130000, 113056), 'with vacation, the CRA\'s $1,300 case');
is(BFTD_Payroll::preview(7, $P, '2026-12-15', true)['gross'], 130000, 'the running total counts what is waiting too');
is(BFTD_Payroll::vacation_pct(7, '2029-01-10'), 6.0, 'six percent from the fifth anniversary');
is(BFTD_Payroll::vacation_pct(7, '2029-01-09'), 4.0, 'and four the day before');

$run = BFTD_Payroll::finalize($P, '2026-12-15');
is($run['paid'], 2, 'a run makes a stub each');
is(BFTD_Pay::state($a), BFTD_Pay::PAID, 'and marks their entries paid');
is(BFTD_Pay::state($d), BFTD_Pay::PENDING, 'not the one still waiting');
check(false === BFTD_Pay::decide($a, BFTD_Pay::APPROVED), 'a paid entry cannot be decided again');
is(BFTD_Payroll::finalize($P, '2026-12-15')['paid'], 0, 'running it again pays nobody twice');
is(BFTD_Payroll::ytd(7, 2026)['net'], 113056, 'year to date holds it');
is(BFTD_Payroll::ytd(8, 2026)['net'], 40000, 'and the contractor\'s gross');

/* A late approval in a paid period: the period is worked out again, the difference paid. */
BFTD_Pay::decide($d, BFTD_Pay::APPROVED);
$v = BFTD_Payroll::preview(7, $P, '2026-12-15');
$whole = BFTD_Payroll_Calc::compute($t, array('gross' => 130000, 'vacation_pct' => 4));
is($v['gross'], 5000, 'only the new work');
is($v['cpp'] + 6867, $whole['cpp'], 'and CPP tops up to the period total, with the exemption applied once');
is($v['net'] + 113056, $whole['net'], 'as does net pay');
is(BFTD_Payroll::finalize($P, '2026-12-15')['paid'], 1, 'a second run pays just that person');
is(BFTD_Payroll::ytd(7, 2026)['net'], $whole['net'], 'and the year adds up to the whole period');

/* What the CRA is owed, and marking it sent. */
$rem = BFTD_Payroll::remittances();
$owed = $whole['remit'];
is($rem['2027-01-15']['owed'], $owed, 'owed by 15 January');
check(BFTD_Payroll::mark_sent('2027-01-15'), 'marked as sent');
is(BFTD_Payroll::remittances()['2027-01-15']['sent'], $owed, 'and remembered');

/* Every run is on record, with its totals (1.228.3). */
$runs = BFTD_Payroll::runs();
is(count($runs), 2, 'both runs are recorded');
$first = end($runs);
is(array(count($first['stubs']), $first['sums']['net']), array(2, 113056 + 40000), 'the first run: two stubs and what they paid');
$sum = 0; foreach ($runs as $r) $sum += $r['sums']['remit'];
is($sum, BFTD_Payroll::remittances()['2027-01-15']['owed'], 'and the runs add up to what the CRA is owed');

/* Undo takes back only the last run. */
is(BFTD_Payroll::undo('not the last'), 0, 'an older or unknown run cannot be undone');
is(BFTD_Payroll::undo(BFTD_Payroll::last_run()), 1, 'the last one can');
is(BFTD_Pay::state($d), BFTD_Pay::APPROVED, 'its entry is approved again');
is(BFTD_Pay::state($a), BFTD_Pay::PAID, 'the earlier run stands');

/* Nothing at $0.00 is paid by accident. */
$z = entry(7, '2026-12-20', 0);
$held = BFTD_Payroll::finalize('2026-12-A', '2026-12-31');
is($held['held'], array(7), 'somebody with an entry approved at nothing is left out and named');
is(BFTD_Pay::state($z), BFTD_Pay::APPROVED, 'and nothing is marked paid');

/* Extra pay, and a correction. */
$x = BFTD_Payroll::adjust(7, '2026-11-20', 10000, 'Workshop');
is(array(BFTD_Pay::state($x), BFTD_Pay::row($x)['kind']), array(BFTD_Pay::APPROVED, BFTD_Pay::ADJUSTMENT), 'added as approved');
$win = BFTD_Stat_Pay::window(7, '2026-11-01', '2026-11-30');
is(array($win['wages'], count($win['days'])), array(10000, 0), 'it is wages, not a day worked');

/* Opening figures count toward the year's limits. */
update_user_meta(7, BFTD_Payroll::META_OPENING, array(2027 => array('total' => 6000000, 'cpp' => 420900, 'ei' => 116112, 'pensionable' => 6000000)));
entry(7, '2027-01-05', 100000);
$v = BFTD_Payroll::preview(7, '2026-12-B', '2027-01-15');
is(array($v['cpp'], $v['ei']), array(0, 0), 'what was paid before the portal counts toward the maximums');

/* A stub is its own person's, or an approver's. */
$mine = BFTD_Payroll::stubs(7)[0]['id'];
$GLOBALS['ME'] = 8;
check(null === BFTD_Payroll::visible_stub($mine), 'another tutor cannot open it');
$GLOBALS['ME'] = 7;
check(null !== BFTD_Payroll::visible_stub($mine), 'its own tutor can');

/* Somebody not paid through the portal (1.228.2). */
$GLOBALS['USERS'][10] = array('ID' => 10, 'display_name' => 'Not Paid');
$GLOBALS['CAPS'][10] = array(BFTD_Roles::STAFF_CAP);
$n1 = entry(10, '2026-12-05', 3500, false);
update_user_meta(10, BFTD_Pay::META_KIND, BFTD_Pay::NONE);
is(BFTD_Pay::withdraw_tutor(10), 1, 'their undecided entries come off');
check(!in_array(10, BFTD_Payroll::people('2026-11-B'), true), 'and they are not in the pay run');
check(!BFTD_Pay_Profile::is_paid_staff(10), 'nor on the time cards');
$ls = wp_insert_post(array('post_type' => BFTD_CPT::SESSION, 'post_status' => 'publish', 'post_title' => 'A session'));
BFTD_Fields::set($ls, 'session', 'session_date', '2026-12-06');
BFTD_Fields::set($ls, 'session', 'delivered_by', '10');
is(BFTD_Pay::record(get_post($ls)), 0, 'and a session they teach makes no entry');

/* Paid training, by the hour (1.229.0). */
is(BFTD_Payroll::training(7, '2026-11-24', 250, 'Orton-Gillingham'), 'rate', 'no training rate set: nothing is added at $0.00');
update_option(BFTD_Pay::OPT_TRAINING, 2000);
$tr = BFTD_Payroll::training(7, '2026-11-24', 250, 'Orton-Gillingham');
check(is_int($tr), 'with a default rate it is added');
$row = BFTD_Pay::row($tr);
is(array($row['kind'], $row['state'], $row['hours'], $row['rate'], $row['amount']), array(BFTD_Pay::TRAINING, BFTD_Pay::APPROVED, 250, 2000, 5000), '2.5 hours at $20.00 an hour is $50.00, approved');
update_user_meta(7, BFTD_Pay::META_TRAINING, '2550');
is(BFTD_Pay::row(BFTD_Payroll::training(7, '2026-11-25', 150, ''))['amount'], 3825, 'their own rate wins: 1.5 hours at $25.50 is $38.25');
is(BFTD_Pay::row($tr)['amount'], 5000, 'and an entry already made keeps its amount');
is(BFTD_Payroll::training(7, '2026-11-25', 0, ''), 'missing', 'no hours, nothing added');
is(BFTD_Payroll::training(7, '2026-11-25', 2500, ''), 'missing', 'nor more than a day');
is(BFTD_Payroll::training(0, '2026-11-25', 100, ''), 'missing', 'nor with nobody chosen');
is(BFTD_Payroll::training(10, '2026-11-25', 100, ''), 'none', 'nor for somebody not paid through the portal');
$win = BFTD_Stat_Pay::window(7, '2026-11-24', '2026-11-25');
is(array($win['wages'], count($win['days'])), array(8825, 2), 'training is wages and days worked for statutory holidays');
$day = BFTD_Stat_Pay::on_the_day(7, '2026-11-11');
BFTD_Payroll::training(7, '2026-11-11', 200, 'On Remembrance Day');
is(BFTD_Stat_Pay::on_the_day(7, '2026-11-11')['extra'] - $day['extra'], 2550, 'two hours of training on a holiday earn half again: $25.50');
$day = BFTD_Stat_Pay::on_the_day(7, '2026-09-30');
BFTD_Payroll::training(7, '2026-09-30', 1300, 'A long day');
is(BFTD_Stat_Pay::on_the_day(7, '2026-09-30')['extra'] - $day['extra'], 17850, 'and its own hours decide the twelfth: 12 at half again, 1 at double');
$pv = BFTD_Payroll::preview(7, '2026-11-A', '2026-11-30');
$tl = array_values(array_filter($pv['lines'], function ($l) { return BFTD_Pay::TRAINING === $l['kind']; }));
is(count($tl), 2, 'training entries are in the pay of the period that holds their date');
check(in_array('Paid training, 2.5 hours at $20.00 an hour: Orton-Gillingham', array_map(array('BFTD_Payroll', 'line_text'), $tl), true), 'and the pay stub says what it was');
$pv = BFTD_Payroll::preview(7, '2026-11-B', '2026-12-15');
$tl = array_values(array_filter($pv['lines'], function ($l) { return BFTD_Pay::TRAINING === $l['kind']; }));
is(count($tl), 1, 'and one dated the next day is in the next period\'s');

/* Stubs made under the old calendar keep their own label and cannot collide (1.230.0). */
$legacy = wp_insert_post(array('post_type' => BFTD_Payroll::STUB, 'post_status' => 'publish', 'post_title' => 'Old'));
update_post_meta($legacy, 'bftd_stub', array('tutor' => 7, 'period' => '2026-12-A', 'pay_date' => '2026-12-15', 'run' => 'old-run', 'name' => 'Tutor Seven', 'contractor' => false,
  'vacation_pct' => 4, 'table' => '2026-07-01', 'ids' => array(), 'lines' => array()) + array_fill_keys(BFTD_Payroll::SUMS, 100));
BFTD_Payroll::migrate_calendar();
$old = null; foreach (BFTD_Payroll::stubs(7) as $sx) if ('old-run' === $sx['run']) $old = $sx;
is($old['label'], '1 to 15 December 2026', 'an old stub keeps its own label');
is(array($old['period_from'], $old['period_to']), array('2026-12-01', '2026-12-15'), 'and its dates');
check('2026-12-A' !== $old['period'] && $old['period'] !== BFTD_Pay_Period::key_for('2026-12-10'), 'and a key the new calendar never uses');
is(get_option('bftd_pay_calendar'), 2, 'it is done once');
wp_delete_post($legacy, true);

exit($fail ? 1 : 0);
