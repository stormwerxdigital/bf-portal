<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * How often a sent, unpaid invoice is asked about (Karl: "old unpaid
 * invoices: hourly for the first two weeks, then daily"). One sent less
 * than two weeks ago is asked about every hourly run; an older one at most
 * once a day, by the "checked" time kept on it, written only when it was
 * asked about. Asking for every invoice still asks about all of them.
 * GoHighLevel is a stand-in here: nothing leaves the machine.
 */
$GLOBALS['OPT_WRITES'] = array();
function update_option($k, $v, $a = null) { $GLOBALS['OPT'][$k] = $v; $GLOBALS['OPT_WRITES'][] = $k; return true; }
require __DIR__ . '/wp-stubs.php';
define('BFTD_PATH', dirname(__DIR__) . '/');
if (!defined('HOUR_IN_SECONDS')) define('HOUR_IN_SECONDS', 3600);
$META = array(); $CALLS = array(); $STATUS_OF = array(); $FAIL = array();
function get_post_meta($id, $k = '', $s = false) { global $META; return $META[$id][$k] ?? ''; }
function update_post_meta($id, $k, $v) { global $META; if (null !== BFTD_Invoices::watch_bank(null, $id, $k, $v)) return true; $META[$id][$k] = $v; return true; }
if (!function_exists('add_action')) { function add_action(...$a) {} }
if (!function_exists('add_filter')) { function add_filter(...$a) {} }
function get_current_user_id() { return 0; }
class BFTD_Schema { public static function meta_key($s, $k) { return '_bftd_' . $s . '__' . $k; } }
class BFTD_Fields {
  public static function get($id, $s, $k) { return get_post_meta($id, BFTD_Schema::meta_key($s, $k), true); }
  public static function set($id, $s, $k, $v) { return update_post_meta($id, BFTD_Schema::meta_key($s, $k), $v); }
}
class BFTD_Roles { public static function can_administer() { return true; } public static function can_manage($u = null) { return true; } }
class BFTD_Forecast { public static function apply($sid) {} }
class BFTD_Audit { public static function log($e, $a = array()) { $GLOBALS['AUDIT'][] = $e; } }
class BFTD_GHL {
  public static function configured() { return true; }
  public static function location() { return 'loc1'; }
  public static function request($m, $path, $q = array(), $b = null, $v = 'v3') {
    $GLOBALS['CALLS'][] = $path;
    $gid = basename($path);
    if (!empty($GLOBALS['FAIL'][$gid])) return array(500, null, 'busy');
    return array(200, array('status' => $GLOBALS['STATUS_OF'][$gid] ?? 'sent'), '');
  }
}
if (!class_exists('BFTD_Time')) require BFTD_PATH . 'includes/class-bftd-time.php';
require BFTD_PATH . 'includes/class-bftd-invoices.php';

$fail = 0;
function check($ok, $msg) { global $fail; if ($ok) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }
function asked() { $c = $GLOBALS['CALLS']; $GLOBALS['CALLS'] = array(); return array_map('basename', $c); }
/* Time passes: every sent and checked time is moved back by that much. */
function age($secs) { $l = BFTD_Invoices::all(); foreach ($l as $id => $inv) { if ($inv['sent']) $l[$id]['sent'] -= $secs; if (isset($inv['checked'])) $l[$id]['checked'] -= $secs; } $GLOBALS['OPT'][BFTD_Invoices::OPTION] = $l; }
function inv($id, $sid, $gid, $sent_days_ago) { return array('id' => $id, 'student' => $sid, 'end' => '2027-06-30', 'status' => 'sent', 'qty' => 10, 'rate' => '50.00', 'due' => '2027-06-30', 'note' => '', 'made' => time(), 'ghl_id' => $gid, 'number' => 'N' . $id, 'sent' => time() - (int) round($sent_days_ago * 86400), 'paid' => 0, 'error' => ''); }

$GLOBALS['OPT'][BFTD_Invoices::OPTION] = array(
  1 => inv(1, 1, 'NEW1', 2),        // sent two days ago
  2 => inv(2, 2, 'NEW2', 13.9),     // just under two weeks
  3 => inv(3, 3, 'OLD3', 20),       // three weeks ago
  4 => inv(4, 4, 'OLD4', 14),       // exactly two weeks
);

BFTD_Fields::set(3, 'student', 'lessons_bank', '500');

/* ---- the first run asks about all of them ---- */
$GLOBALS['OPT_WRITES'] = array();
BFTD_Invoices::check_paid();
check(array('NEW1', 'NEW2', 'OLD3', 'OLD4') === asked(), 'the first run asks about every sent invoice');
$l = BFTD_Invoices::all();
check(!isset($l[1]['checked']) && !isset($l[2]['checked']) && $l[3]['checked'] >= time() - 5 && $l[4]['checked'] >= time() - 5, 'an old one keeps when it was asked about; a new one, asked about every hour anyway, keeps nothing');
check(array(BFTD_Invoices::OPTION) === $GLOBALS['OPT_WRITES'], 'kept in one write for the run');

/* ---- an hour later only the new ones ---- */
age(3600); $GLOBALS['OPT_WRITES'] = array();
BFTD_Invoices::check_paid();
check(array('NEW1', 'NEW2') === asked(), 'an hour later only the invoices sent less than two weeks ago are asked about');
check(array() === $GLOBALS['OPT_WRITES'], 'and nothing is written');

/* ---- one crosses two weeks: from then on daily ---- */
age(3 * 3600);   // invoice 2 is now just past two weeks old
BFTD_Invoices::check_paid();
check(array('NEW1', 'NEW2') === asked(), 'the one that just turned two weeks old is asked about once more, having never been checked as an old one');
check(isset(BFTD_Invoices::all()[2]['checked']), 'and from then on keeps when');
age(3600); BFTD_Invoices::check_paid();
check(array('NEW1') === asked(), 'the hour after, it waits with the other old ones');

/* ---- a day after its last check an old one is asked about again ---- */
age(18 * 3600 + 30 * 60); BFTD_Invoices::check_paid();   // 23.5 hours since invoices 3 and 4 were checked
check(array('NEW1') === asked(), 'not before the day is up');
$GLOBALS['STATUS_OF']['OLD3'] = 'paid'; $GLOBALS['STATUS_OF']['OLD4'] = 'void';
age(3600); BFTD_Invoices::check_paid();
check(array('NEW1', 'OLD3', 'OLD4') === asked(), 'a day after their last check the old ones are asked about again');
$l = BFTD_Invoices::all();
check('paid' === $l[3]['status'] && '510' === (string) BFTD_Fields::get(3, 'student', 'lessons_bank') && 'void' === $l[4]['status'], 'and an old one paid is marked paid with its sessions added; one voided is discarded');
check(!isset($l[3]['checked']) || $l[3]['checked'] < time() - 3600, 'one that was paid in the run is not given a new checked time');
BFTD_Invoices::check_paid();
check(array('NEW1') === asked(), 'and neither is asked about again');

/* ---- a read that failed is asked again the next hour ---- */
$GLOBALS['OPT'][BFTD_Invoices::OPTION][5] = inv(5, 5, 'OLD5', 30);
$GLOBALS['FAIL']['OLD5'] = true;
BFTD_Invoices::check_paid(); asked();
check(!isset(BFTD_Invoices::all()[5]['checked']), 'a read GoHighLevel did not answer is not kept as a check');
unset($GLOBALS['FAIL']['OLD5']);
BFTD_Invoices::check_paid();
check(in_array('OLD5', asked(), true) && isset(BFTD_Invoices::all()[5]['checked']), 'so it is asked about the next hour, and then kept');

/* ---- asking for all of them asks about every one, whatever its age ---- */
BFTD_Invoices::check_paid(true);
check(array('NEW1', 'NEW2', 'OLD5') === asked(), 'asking for every invoice asks about each one still sent, old or new');

/* ---- one with no sent time is treated as new ---- */
$GLOBALS['OPT'][BFTD_Invoices::OPTION][6] = array('sent' => 0) + inv(6, 6, 'NOSENT', 0);
BFTD_Invoices::check_paid(); BFTD_Invoices::check_paid();
check(2 === count(array_filter(asked(), function ($g) { return 'NOSENT' === $g; })), 'an invoice with no sent time is asked about every hour');

/* ---- where it is wired ---- */
$src = file_get_contents(BFTD_PATH . 'includes/class-bftd-invoices.php');
check(false !== strpos($src, "self::make_drafts();\n\t\tself::check_paid();"), 'the hourly run asks with the two-week rule');

echo $fail ? "\nFAIL\n" : "\nPASS\n";
exit($fail ? 1 : 0);
