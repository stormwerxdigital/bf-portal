<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * Conflicts and availability while booking (Karl, 1.226.0: "We need the
 * portal to detect conflicts and availability in real time ... we must be
 * able to override per appointment"). A stand-in GoHighLevel; made-up
 * people and times only.
 */
require __DIR__ . '/wp-stubs.php';
define('BFTD_PATH', dirname(__DIR__) . '/');
if (!defined('MINUTE_IN_SECONDS')) define('MINUTE_IN_SECONDS', 60);
$GLOBALS['TRANS'] = array(); $GLOBALS['AUDIT'] = array(); $GLOBALS['META'] = array(); $GLOBALS['CALLS'] = array();
function get_transient($k) { return $GLOBALS['TRANS'][$k] ?? false; }
function set_transient($k, $v, $t = 0) { $GLOBALS['TRANS'][$k] = $v; return true; }
function get_post_meta($id, $k = '', $s = false) { return $GLOBALS['META'][$id][$k] ?? ''; }
function get_the_title($id) { return array(40 => 'Ana Lee', 41 => 'Ben Ray')[$id] ?? ''; }
class BFTD_Audit { public static function log($e, $a = array()) { $GLOBALS['AUDIT'][] = $e . ': ' . ($a['summary'] ?? ''); } }
class BFTD_Roles {
  public static function is_staff($u = null) { return true; }
  public static function can_manage($u = null) { return in_array((int) ($u ?: get_current_user_id()), $GLOBALS['MANAGERS'] ?? array(), true); }
}
// Who is asking (1.226.4): 0 is nobody in particular, as on a save with no user.
function get_current_user_id() { return $GLOBALS['CUR'] ?? 0; }
class BFTD_Access { public static function can_staff_view($sid, $u = 0) { return in_array((int) $sid, $GLOBALS['SEES'][(int) $u] ?? array(), true); } }
class BFTD_CPT { const STUDENT = 'bftd_student'; }
class BFTD_Calendars {
  const CHECKED = 'bftd_tz_check';
  public static function offset() { return -420; }
  public static function calendar_for($uid) { return 5 === (int) $uid ? 'CAL-L' : ''; }
  public static function read($fresh = false, $o = array()) { $GLOBALS['READ_OPTS'][] = $o; return array('calendars' => array('CAL-L' => array('members' => array('U-L')))); }
}
class BFTD_Schedule {
  public static function closed_on($d) { return '7' === gmdate('N', strtotime($d . ' 12:00:00 UTC')) ? 'Sunday' : ''; }
  public static function pretty_time($t) { return $t; }
  public static function scheduled_students() { return array(40); }
  public static function effective_tutor($s, $t = 0) { return $t ? $t : 5; }
  public static function clash_at($tutor, $date, $time, $mins, $ignore = 0) { return $GLOBALS['CLASH'][$date] ?? false; }
}
class BFTD_GHL {
  const QUICK = array('timeout' => 6, 'max_tries' => 1);
  public static function configured() { return true; }
  public static function location() { return 'LOC'; }
  public static function request($m, $path, $q = array(), $b = null, $v = '', $o = array()) {
    $GLOBALS['CALLS'][] = array($m, $path, $q);
    $GLOBALS['OPTS'][] = $o;
    if ('/calendars/events' === $path) return array(200, array('events' => $GLOBALS['GHL_EVENTS']), '');
    if ('/calendars/blocked-slots' === $path && !empty($GLOBALS['BLOCKS_DOWN'])) return array(503, null, 'Service Unavailable');
    if ('/calendars/blocked-slots' === $path) return array(200, array('events' => $GLOBALS['GHL_BLOCKS']), '');
    if (false !== strpos($path, '/free-slots')) return !empty($GLOBALS['FREE_FAILS']) ? array(500, null, 'try later') : array(200, $GLOBALS['GHL_FREE'], '');
    return array(404, null, 'not found');
  }
}
require BFTD_PATH . 'includes/class-bftd-bookings.php';
require BFTD_PATH . 'includes/class-bftd-availability.php';

$fail = 0;
function check($ok, $msg) { global $fail; if ($ok) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }
$A = 'BFTD_Availability';

/* Dates: a Monday a week from now, so every date is ahead. */
$T = BFTD_Time::today();
$mon = $T; while ('1' !== gmdate('N', strtotime($mon . ' 12:00:00 UTC'))) $mon = BFTD_Time::add_days($mon, 1);
$mon = BFTD_Time::add_days($mon, 7);
$d = function ($n) use ($mon) { return BFTD_Time::add_days($mon, 7 * $n); };
$iso = function ($date, $hm) { return $date . 'T' . $hm . ':00-07:00'; };

echo "Which dates a booking falls on:\n";
check(array($mon) === $A::dates($mon, 'once'), 'a one-time booking is its date');
$w = $A::dates($mon, 'weekly');
check(count($w) >= 7 && $w[0] === $mon && $w[1] === $d(1), 'a weekly one is every seventh day for sixty days, got ' . count($w));
check(array($mon, $d(1)) === $A::dates($mon, 'weekly', $d(1)), 'up to its end date');
check(array() === $A::dates(BFTD_Time::add_days($T, -1), 'once') && array() === $A::dates(BFTD_Time::add_days($T, 61), 'once'), 'a date already gone, or past the sixty days, is not checked');

echo "\nOpen time from GoHighLevel's free slots:\n";
$r = $A::runs(array(1000, 2800, 4600, 10000, 11800));
check(array(array(1000, 6400), array(10000, 13600)) === $r, 'slots one interval apart make one stretch of open time');

echo "\nThe check:\n";
// Open 15:00 to 18:00 on every date but the fourth; the slots are every 30 minutes.
$GLOBALS['GHL_FREE'] = array();
foreach (array(0, 1, 2, 4, 5) as $n) {
  $day = $d($n); $slots = array();
  foreach (array('15:00', '15:30', '16:00', '16:30', '17:00', '17:30') as $hm) $slots[] = $iso($day, $hm);
  $GLOBALS['GHL_FREE'][$day] = array('slots' => $slots);
}
$GLOBALS['GHL_EVENTS'] = array(
  array('id' => 'MEET', 'title' => 'Staff meeting', 'startTime' => $iso($d(2), '16:15'), 'endTime' => $iso($d(2), '17:00')),
  array('id' => 'OURS', 'title' => 'Reading session: Ana Lee', 'startTime' => $iso($d(0), '16:00'), 'endTime' => $iso($d(0), '16:50')),
  array('id' => 'GONE', 'title' => 'Cancelled thing', 'appointmentStatus' => 'cancelled', 'startTime' => $iso($d(5), '16:00'), 'endTime' => $iso($d(5), '17:00')),
);
$GLOBALS['META'][40][BFTD_Bookings::MAP_KEY] = array('x' => array('id' => 'OURS'));
$GLOBALS['GHL_BLOCKS'] = array(
  array('id' => 'B1', 'title' => 'Dentist', 'startTime' => $iso($d(1), '15:30'), 'endTime' => $iso($d(1), '16:30')),
  array('id' => 'B2', 'title' => 'ana', 'startTime' => $iso($d(5), '16:00'), 'endTime' => $iso($d(5), '17:00')),
);
$GLOBALS['CLASH'] = array();
$r = $A::check(5, 40, array('date' => $mon, 'time' => '16:00', 'minutes' => 50, 'repeat' => 'weekly', 'until' => $d(5)));
$by = array(); foreach ($r['conflicts'] as $c) $by[$c[0]] = $c;
check($r['checked'] && !isset($by[$d(0)]), 'free, and the portal\'s own appointment there is not called a conflict');
check('blocked' === ($by[$d(1)][2] ?? '') && 'Blocked off: Dentist' === $by[$d(1)][3], 'a blocked-off slot over the time is a conflict, with its name');
check('booked' === ($by[$d(2)][2] ?? '') && false !== strpos($by[$d(2)][3], 'Staff meeting'), 'an appointment over the time that the portal did not make is a conflict');
check('unavailable' === ($by[$d(3)][2] ?? ''), 'outside the tutor\'s availability is a conflict');
check(!isset($by[$d(4)]), 'a free date is not');
check(!isset($by[$d(5)]), 'the student\'s own placeholder block, named for them, is not a conflict (it is replaced), and a cancelled appointment is not either');
$paths = array_count_values(array_map(function ($c) { return false !== strpos($c[1], 'free-slots') ? 'free' : $c[1]; }, $GLOBALS['CALLS']));
check(1 === ($paths['/calendars/events'] ?? 0) && 1 === ($paths['/calendars/blocked-slots'] ?? 0) && ($paths['free'] ?? 0) >= 1 && ($paths['free'] ?? 0) <= 2, 'GoHighLevel is read once for the whole span, not once per date, got ' . json_encode($paths));
$calls = count($GLOBALS['CALLS']);
$A::check(5, 40, array('date' => $mon, 'time' => '16:00', 'minutes' => 50, 'repeat' => 'weekly', 'until' => $d(5)));
check($calls === count($GLOBALS['CALLS']), 'and not again for a minute, so checking as somebody types is cheap');
check($GLOBALS['OPTS'] && array() === array_filter($GLOBALS['OPTS'], function ($o) { return BFTD_GHL::QUICK !== $o; }) && array() === array_filter($GLOBALS['READ_OPTS'], function ($o) { return BFTD_GHL::QUICK !== $o; }),
  'somebody is waiting on a check, so each read of GoHighLevel gets one quick try, the calendars included (no retries and sleeps on a busy GoHighLevel)');

echo "\nThe portal's own sessions:\n";
$GLOBALS['TRANS'] = array();
$GLOBALS['CLASH'][$d(4)] = array('time' => '16:00', 'student' => 41);
$r = $A::check(5, 40, array('date' => $d(4), 'time' => '16:00', 'minutes' => 50, 'repeat' => 'once'));
check($A::hard($r) && false !== strpos($r['conflicts'][0][3], 'Already teaching a session with Ben Ray'), 'another of the tutor\'s sessions is a conflict nobody can override');
$GLOBALS['CLASH'] = array();

echo "\nSaving:\n";
$GLOBALS['TRANS'] = array();
$b = array('date' => $d(1), 'time' => '16:00', 'minutes' => 50, 'repeat' => 'once');
$no = $A::guard(5, 40, $b, false);
check(0 === strpos($no, 'Not booked, because of conflicts in GoHighLevel:') && false !== strpos($no, 'Blocked off: Dentist') && false !== strpos($no, 'Tick Book anyway'), 'a conflict stops the booking, says why, and how to book it anyway');
check('' === $A::guard(5, 40, $b, true) && false !== strpos(end($GLOBALS['AUDIT']), 'booking_override: Booked over availability conflicts, by choice'), 'Book anyway books it, and the history says it was a choice');
$GLOBALS['CLASH'][$d(1)] = array('time' => '16:00', 'student' => 41);
check(0 === strpos($A::guard(5, 40, $b, true), 'Not booked: '), 'but never over another of the portal\'s own sessions');
$GLOBALS['CLASH'] = array();
check('' === $A::guard(5, 40, array('date' => $d(4), 'time' => '16:00', 'minutes' => 50, 'repeat' => 'once'), false), 'a free time books with nothing said');

// The check at a save decides whether a booking goes in over a clash, and
// does not say when GoHighLevel could not be read, so it is patient.
$GLOBALS['TRANS'] = array(); $GLOBALS['OPTS'] = array(); $GLOBALS['READ_OPTS'] = array();
$A::guard(5, 40, $b, false);
check($GLOBALS['OPTS'] && array() === array_filter($GLOBALS['OPTS'], function ($o) { return array() !== $o; }) && array() === array_filter($GLOBALS['READ_OPTS'], function ($o) { return array() !== $o; }),
  'a save asks GoHighLevel with the patient defaults (retries on a busy answer), not the quick try');
$GLOBALS['TRANS'] = array(); $GLOBALS['FREE_FAILS'] = 1;
$A::check(5, 40, array('date' => $d(6), 'time' => '16:00', 'minutes' => 50, 'repeat' => 'once'));
$GLOBALS['FREE_FAILS'] = 0; $n = count($GLOBALS['CALLS']);
$A::guard(5, 40, array('date' => $d(6), 'time' => '16:00', 'minutes' => 50, 'repeat' => 'once'), false);
check(count($GLOBALS['CALLS']) > $n, 'and it asks again rather than take a failure kept from a check a moment ago');
$GLOBALS['OPTS'] = array(); $GLOBALS['TRANS'] = array();
$A::check(5, 40, array('date' => $d(4), 'time' => '16:00', 'minutes' => 50, 'repeat' => 'once'));
check($GLOBALS['OPTS'] && array() === array_filter($GLOBALS['OPTS'], function ($o) { return BFTD_GHL::QUICK !== $o; }), 'while checking as somebody types after a save is quick again');

echo "\nAsked by a tutor about somebody else's time (1.226.4):\n";
$GLOBALS['MANAGERS'] = array(9); $GLOBALS['SEES'] = array(7 => array(40), 5 => array(40, 41));
$GLOBALS['TRANS'] = array();
$GLOBALS['CLASH'][$d(1)] = array('time' => '16:00', 'student' => 41);
$r = $A::check(5, 40, $b, 7);
$labels = implode(' | ', array_column($r['conflicts'], 3));
check(false !== strpos($labels, 'Busy: already teaching at 16:00') && false === strpos($labels, 'Ben Ray'), 'a session with a student they cannot open is busy, not named: ' . $labels);
check(false === strpos($labels, 'Dentist'), 'and what another tutor\'s GoHighLevel entry is called is not shown either');
$GLOBALS['TRANS'] = array();
$GLOBALS['CLASH'] = array(); $GLOBALS['CLASH'][$d(1)] = array('time' => '16:00', 'student' => 41);
$r = $A::check(5, 40, $b, 5);
$labels = implode(' | ', array_column($r['conflicts'], 3));
check(false !== strpos($labels, 'with Ben Ray') && false !== strpos($labels, 'Blocked off: Dentist'), 'their own diary is named in full: ' . $labels);
$r = $A::check(5, 40, $b, 9);
check(false !== strpos(implode(' | ', array_column($r['conflicts'], 3)), 'with Ben Ray'), 'and a manager sees everything');
$GLOBALS['SEES'][7][] = 41;
$r = $A::check(5, 40, $b, 7);
check(false !== strpos(implode(' | ', array_column($r['conflicts'], 3)), 'with Ben Ray'), 'a student the asker can open is named');
$GLOBALS['CLASH'] = array(); $GLOBALS['SEES'][7] = array(40);

class BFTD_Json extends Exception { public $data; public $ok; }
function check_ajax_referer($a, $f) { return true; }
if (!function_exists("wp_unslash")) { function wp_unslash($v) { return $v; } }
function wp_send_json_error($d = null, $c = 0) { $e = new BFTD_Json('error'); $e->ok = false; $e->data = $c; throw $e; }
function wp_send_json_success($d = null) { $e = new BFTD_Json('ok'); $e->ok = true; $e->data = $d; throw $e; }
function current_user_can($cap, $id = 0) { return 'edit_post' === $cap && BFTD_Access::can_staff_view($id, get_current_user_id()); }
function get_post_type($id) { return in_array((int) $id, array(40, 41), true) ? 'bftd_student' : 'bftd_progress'; }
$ask = function ($who, $post) use ($A) {
  $GLOBALS['CUR'] = $who; $GLOBALS['TRANS'] = array(); $_POST = $post;
  try { $A::ajax_check(); } catch (BFTD_Json $e) { return $e; }
  return null;
};
$e = $ask(7, array('student_id' => 41, 'date' => $d(1), 'time' => '16:00'));
check($e && !$e->ok && 403 === $e->data, 'a tutor cannot ask about a student who is not theirs');
$e = $ask(7, array('student_id' => 99, 'date' => $d(1), 'time' => '16:00'));
check($e && !$e->ok && 403 === $e->data, 'nor about a post that is not a student');
$e = $ask(7, array('tutor' => 5, 'date' => $d(1), 'time' => '16:00'));
check($e && $e->ok && false !== strpos((string) $e->data['note'], 'no GoHighLevel calendar linked'), 'with no student, the tutor asked about is themselves, whoever was named');
$e = $ask(7, array('student_id' => 40, 'tutor' => 5, 'date' => $d(1), 'time' => '16:00'));
check($e && $e->ok && $e->data['conflicts'] && false === strpos(implode(' ', array_column($e->data['conflicts'], 'label')), 'Dentist'), 'booking their own student with another tutor checks that tutor, without the names on their entries');
$e = $ask(9, array('tutor' => 5, 'date' => $d(1), 'time' => '16:00'));
check($e && $e->ok && false !== strpos(implode(' ', array_column($e->data['conflicts'], 'label')), 'Dentist'), 'a manager may ask about anyone, in full');
$GLOBALS['CUR'] = 0; $_POST = array();

echo "\nWhen it cannot check:\n";
$GLOBALS['TRANS'] = array(); $GLOBALS['FREE_FAILS'] = true;
$r = $A::check(5, 40, array('date' => $d(3), 'time' => '16:00', 'minutes' => 50, 'repeat' => 'once'));
check(!$r['checked'] && array() === $r['conflicts'] && false !== strpos($r['note'], 'could not be read'), 'GoHighLevel not answering does not stop the booking; it says it could not check');
unset($GLOBALS['FREE_FAILS']);
$r = $A::check(6, 40, array('date' => $d(3), 'time' => '16:00', 'minutes' => 50, 'repeat' => 'once'));
check(false !== strpos($r['note'], 'no GoHighLevel calendar linked'), 'nor a tutor with no calendar linked');

echo "\nBlocked-off time on the portal's calendar:\n";
class BFTD_Calendar_View { public static function wall($iso) { $t = strtotime($iso); return $t ? array('date' => gmdate('Y-m-d', $t - 7 * 3600), 'time' => gmdate('H:i', $t - 7 * 3600)) : null; } }
$GLOBALS['TRANS'] = array();
$ev = $A::blocked_events(array(5), $mon, $d(6));
check(2 === count($ev) && 'blocked' === $ev[0]['kind'] && 'Blocked off: Dentist' === $ev[0]['title'] && '15:30' === $ev[0]['start'] && false === $ev[0]['can_edit'], 'each blocked-off slot is shown, named, and cannot be changed from the portal');

echo "\nAn all-day block (1.226.1):\n";
$GLOBALS['TRANS'] = array();
$GLOBALS['GHL_BLOCKS'] = array(array('id' => 'ALL', 'title' => '', 'startTime' => $d(2) . 'T22:00:00+00:00', 'endTime' => BFTD_Time::add_days($d(2), 1) . 'T22:00:00+00:00'));
$GLOBALS['GHL_EVENTS'] = array();
$fri = $A::check(5, 40, array('date' => $d(2), 'time' => '09:00', 'minutes' => 50, 'repeat' => 'once'));
$sat = $A::check(5, 40, array('date' => BFTD_Time::add_days($d(2), 1), 'time' => '10:00', 'minutes' => 50, 'repeat' => 'once'));
$kinds = function ($r) { return array_column($r['conflicts'], 2); };
check(in_array('blocked', $kinds($fri), true) && !in_array('blocked', $kinds($sat), true), 'a block of a whole day covers the day it starts on, morning included, and not the next morning');
$ev = $A::blocked_events(array(5), $mon, $d(6));
check(1 === count($ev) && '00:00' === $ev[0]['start'] && '23:59' === $ev[0]['end'] && $d(2) === $ev[0]['date'], 'and shows on the calendar as all of that day');
$GLOBALS['TRANS'] = array(); $GLOBALS['BLOCKS_DOWN'] = 1; $GLOBALS['OPTS'] = array(); $n = count($GLOBALS['CALLS']);
$a = $A::blocked_events(array(5), $mon, $d(6)); $b = $A::blocked_events(array(5), $mon, $d(6));
check(array() === $a && array() === $b && 1 === count($GLOBALS['CALLS']) - $n && array(BFTD_GHL::QUICK) === $GLOBALS['OPTS'], 'GoHighLevel down: nothing blocked is shown, as before, one quick try, and not asked again within the minute');
$GLOBALS['BLOCKS_DOWN'] = 0;

echo "\nWired in:\n";
$sc = file_get_contents(BFTD_PATH . 'includes/class-bftd-schedule.php');
check(3 === substr_count($sc, 'BFTD_Availability::guard('), 'a booking from the calendar, the student\'s own rows, and a move are all checked');
check(false !== strpos($sc, "! empty( \$raw['override'] )") && false !== strpos($sc, "\$ok = ! empty( \$row['override'] );") && false !== strpos($sc, '(bool) $override'), 'each with its own Book anyway');
$cv = file_get_contents(BFTD_PATH . 'includes/class-bftd-calendar-view.php');
check(false !== strpos($cv, "'override' => ! empty( \$_POST['override'] ) ? 1 : 0,") && false !== strpos($cv, 'BFTD_Availability::blocked_events( $tutors, $from, $to )'), 'the calendar sends it, and shows blocked time');
$cj = file_get_contents(BFTD_PATH . 'assets/js/bftd-calendar.js');
$aj = file_get_contents(BFTD_PATH . 'assets/js/bftd-admin.js');
check(2 === substr_count($cj, 'window.bftdAvail(') && 2 === substr_count($aj, 'window.bftdAvail('), 'checked as it is picked: adding and moving on the calendar, a row and a reschedule on the student');

echo $fail ? "\n$fail failure(s)\n" : "\nAll checks passed.\n";
exit($fail ? 1 : 0);
