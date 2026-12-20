<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * Reads shared across a batch of students (the hourly run, a send, the tidy).
 *
 * Each student used to ask GoHighLevel for its tutor's calendar and blocked
 * time; in a batch each calendar and each tutor's blocks are read once and
 * every student is answered from that copy. What must hold: the batch does
 * exactly what the students one at a time did (the same writes, the same
 * maps, the same states), a change one student makes is seen by the next
 * as a fresh read would see it, and a failed shared read goes the way a
 * failed read always went. GoHighLevel here keeps its own calendar, so a
 * read after a write shows the write.
 */
require __DIR__ . '/wp-stubs.php';
define('BFTD_PATH', dirname(__DIR__) . '/');
if (!defined('MINUTE_IN_SECONDS')) define('MINUTE_IN_SECONDS', 60);
if (!defined('DAY_IN_SECONDS')) define('DAY_IN_SECONDS', 86400);
define('BFTD_GHL_TOKEN', 'pit-test');
define('BFTD_GHL_LOCATION', 'LOC42');

/* ---- GoHighLevel, with a calendar that remembers ---- */
function ghl_reset() { $GLOBALS['CALLS'] = array(); $GLOBALS['EV'] = array(); $GLOBALS['BLK'] = array(); $GLOBALS['NEXT'] = 1; $GLOBALS['FAIL_WIDE'] = false; }
ghl_reset();
function in_span($e, $q) { $s = strtotime($e['startTime']); return $s >= $q['startTime'] / 1000 && $s <= $q['endTime'] / 1000; }
function wp_remote_request($url, $args) {
  $m = $args['method']; $path = parse_url($url, PHP_URL_PATH); parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
  $body = isset($args['body']) ? json_decode($args['body'], true) : null;
  $GLOBALS['CALLS'][] = array($m, $path, $body, $q);
  $ok = function ($b) { return array('code' => 200, 'body' => json_encode($b)); };
  // A read over more than the sixty days and a little is refused, when the test asks for that.
  if ('GET' === $m && !empty($GLOBALS['FAIL_WIDE']) && ($q['endTime'] - $q['startTime']) / 1000 > 63 * 86400) return array('code' => 422, 'body' => json_encode(array('message' => 'range too long')));
  if ('GET' === $m && '/calendars/events' === $path) return $ok(array('events' => array_values(array_filter($GLOBALS['EV'], function ($e) use ($q) { return $e['calendarId'] === $q['calendarId'] && in_span($e, $q); }))));
  if ('GET' === $m && '/calendars/blocked-slots' === $path) return $ok(array('events' => array_values(array_filter($GLOBALS['BLK'], function ($e) use ($q) { return $e['assignedUserId'] === $q['userId'] && in_span($e, $q); }))));
  if ('POST' === $m && '/calendars/events/appointments' === $path) { $id = 'APPT' . $GLOBALS['NEXT']++; $GLOBALS['EV'][$id] = array('id' => $id) + $body; return array('code' => 201, 'body' => json_encode(array('id' => $id))); }
  if ('PUT' === $m && 0 === strpos($path, '/calendars/events/appointments/')) { $id = basename($path); if (!isset($GLOBALS['EV'][$id])) return array('code' => 400, 'body' => json_encode(array('message' => 'The event id is invalid.'))); $GLOBALS['EV'][$id] = array_merge($GLOBALS['EV'][$id], $body); return $ok(array()); }
  if ('DELETE' === $m && 0 === strpos($path, '/calendars/events/')) { $id = basename($path); if (isset($GLOBALS['EV'][$id])) { unset($GLOBALS['EV'][$id]); return $ok(array('succeded' => true)); } if (isset($GLOBALS['BLK'][$id])) { unset($GLOBALS['BLK'][$id]); return $ok(array('succeded' => true)); } return array('code' => 404, 'body' => '{}'); }
  return array('code' => 404, 'body' => '{}');
}
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function calls($method, $prefix = '') { return array_values(array_filter($GLOBALS['CALLS'], function ($c) use ($method, $prefix) { return $c[0] === $method && 0 === strpos($c[1], $prefix); })); }
function writes() { return array_map(function ($c) { return array($c[0], $c[1], $c[2]); }, array_values(array_filter($GLOBALS['CALLS'], function ($c) { return 'GET' !== $c[0]; }))); }

/* ---- WordPress, stood in for ---- */
$GLOBALS['META'] = array(); $GLOBALS['AUDIT'] = array();
$GLOBALS['STATUS'] = array(40 => 'publish', 41 => 'publish', 42 => 'publish');
$GLOBALS['TITLES'] = array(40 => 'Ana Lee', 41 => 'Ana Lee', 42 => 'Ben Fox');
$GLOBALS['UMETA'] = array(7 => array('_bftd_ghl_contact' => 'C-MUM'), 8 => array('_bftd_ghl_contact' => 'C-DAD'));
function get_post_meta($id, $k = '', $s = false) { $v = $GLOBALS['META'][$id][$k] ?? null; return $s ? (null === $v ? '' : $v) : (null === $v ? array() : (array) $v); }
function update_post_meta($id, $k, $v) { $GLOBALS['META'][$id][$k] = $v; return true; }
function delete_post_meta($id, $k) { unset($GLOBALS['META'][$id][$k]); return true; }
function get_user_meta($u, $k, $s = false) { return $GLOBALS['UMETA'][$u][$k] ?? ($s ? '' : array()); }
function update_user_meta($u, $k, $v) { $GLOBALS['UMETA'][$u][$k] = $v; return true; }
function get_post_type($id) { return isset($GLOBALS['STATUS'][$id]) ? 'bftd_student' : ''; }
function get_post_status($id) { return $GLOBALS['STATUS'][$id] ?? false; }
function get_post_field($f, $id) { return $GLOBALS['TITLES'][$id] ?? ''; }
function wp_parse_args($a, $d) { return array_merge($d, (array) $a); }
function add_action(...$a) {} function get_transient($k) { return false; } function set_transient(...$a) { return true; } function delete_transient($k) { return true; }
function get_option($k, $d = false) { return $d; }
if (!function_exists('sanitize_text_field')) { function sanitize_text_field($v) { return trim(strip_tags((string) $v)); } }
function is_email($e) { return (bool) filter_var($e, FILTER_VALIDATE_EMAIL); }
$GLOBALS['USERS'] = array(
  7 => (object) array('ID' => 7, 'user_email' => 'mum@example.test', 'display_name' => 'Mum Lee'),
  8 => (object) array('ID' => 8, 'user_email' => 'dad@example.test', 'display_name' => 'Dad Fox'),
);
function get_userdata($id) { return $GLOBALS['USERS'][(int) $id] ?? false; }
class BFTD_Audit { public static function log($e, $a = array()) { $GLOBALS['AUDIT'][] = $e . ': ' . $a['summary']; } }
class BFTD_CPT { const STUDENT = 'bftd_student'; public static function client_ids($s) { return array(7, 8); } }
class BFTD_Fields { public static function get($id, $g, $k, $f = array()) { return 'join_url' === $k ? 'https://meet.example.test/' . $id : ''; } }
class BFTD_Schedule { public static function occurrences($s, $from = '', $to = '', $l = 200) { return $GLOBALS['OCC'][$s] ?? array(); } }
class BFTD_Calendars {
  public static function offset() { return -420; }
  public static function zone_offset($z, $at = null) { return -420; }
  public static function calendar_for($uid) { return array(5 => 'CAL-L', 6 => 'CAL-M')[(int) $uid] ?? ''; }
  public static function read() { return array('ok' => true, 'calendars' => array('CAL-L' => array('members' => array('U-L')), 'CAL-M' => array('members' => array('U-M'))), 'users' => array()); }
}
require BFTD_PATH . 'includes/class-bftd-ghl.php';
require BFTD_PATH . 'includes/class-bftd-bookings.php';

$fail = 0;
function check($ok, $msg) { global $fail; if ($ok) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }
function occ($date, $time, $tutor = 5) { return array('key' => "$date $time", 'date' => $date, 'time' => $time, 'minutes' => 50, 'tutor' => $tutor, 'status' => 'booked', 'reason' => ''); }
$T = BFTD_Time::today();
foreach (array('D1' => 1, 'D8' => 8, 'D15' => 15, 'D70' => 70) as $n => $d) $$n = BFTD_Time::add_days($T, $d);
$ev  = function ($id, $date, $title, $contact, $cal = 'CAL-L') { return array('id' => $id, 'calendarId' => $cal, 'contactId' => $contact, 'title' => $title, 'startTime' => $date . 'T16:00:00-07:00', 'endTime' => $date . 'T16:50:00-07:00', 'appointmentStatus' => 'confirmed'); };
$blk = function ($id, $date, $time, $title, $user = 'U-L') { return array('id' => $id, 'title' => $title, 'assignedUserId' => $user, 'startTime' => $date . 'T' . $time . ':00-07:00', 'endTime' => $date . 'T' . $time . ':00-07:00'); };

/*
 * The scene. Two students named Ana Lee (twins, one caregiver) with a
 * session at the same time, and Ben Fox. GoHighLevel already holds two
 * copies of one of Ben's sessions, and Laurel has blocked the first Ana
 * session's time with "ana" and one of Ben's with "Ben". So the first Ana
 * books the session and removes the block; the second Ana must then find
 * that booking and keep it, and find the block already gone, exactly as a
 * fresh read shows them; Ben's copy is removed and his block too.
 */
function scene() {
  global $D8, $D15, $ev, $blk;
  ghl_reset();
  $GLOBALS['META'] = array(); $GLOBALS['AUDIT'] = array();
  foreach (array(40 => 7, 41 => 7, 42 => 8) as $sid => $uid) $GLOBALS['META'][$sid]['_bftd_booking_prefs'] = array('notify' => $uid, 'location' => '', 'notes' => '', 'custom' => 0);
  $GLOBALS['OCC'] = array(40 => array(occ($D8, '16:00')), 41 => array(occ($D8, '16:00')), 42 => array(occ($D8, '17:00'), occ($D15, '16:00')));
  $GLOBALS['EV']  = array('X1' => $ev('X1', $D15, 'Reading session: Ben Fox', 'C-DAD'), 'X2' => $ev('X2', $D15, 'Reading session: Ben Fox', 'C-DAD'), 'OTHER' => $ev('OTHER', $D8, 'Staff meeting', ''));
  $GLOBALS['BLK'] = array('B1' => $blk('B1', $D8, '16:00', 'ana'), 'B2' => $blk('B2', $D15, '16:00', 'Ben'), 'B3' => $blk('B3', $D8, '16:00', 'Dentist'));
}
/* What a run did: its writes, and what it kept on each student, with the times taken out. */
function outcome() {
  $meta = array();
  foreach ($GLOBALS['META'] as $sid => $m) { $st = $m['_bftd_ghl_booking_state'] ?? array(); unset($st['when']); $meta[$sid] = array($m['_bftd_ghl_appts'] ?? null, $st); }
  return array('writes' => writes(), 'meta' => $meta, 'ev' => $GLOBALS['EV'], 'blk' => $GLOBALS['BLK'], 'audit' => $GLOBALS['AUDIT']);
}
function one_at_a_time() { foreach (array(40, 41, 42) as $sid) BFTD_Bookings::sync_student($sid); }
function as_batch() { BFTD_Bookings::begin_batch(); try { foreach (array(40, 41, 42) as $sid) BFTD_Bookings::sync_student($sid); } finally { BFTD_Bookings::end_batch(); } }

/* ---- the same outcome, one student at a time or as a batch ---- */
scene(); one_at_a_time(); $alone = outcome(); $alone_gets = count(calls('GET'));
scene(); as_batch();      $batch = outcome(); $batch_gets = count(calls('GET'));
check($alone === $batch, 'a batch sends exactly the writes the students sent one at a time, and keeps the same maps, states, calendar and history');
check(1 === count(array_filter($alone['writes'], function ($w) { return 'POST' === $w[0] && 'Reading session: Ana Lee' === ($w[2]['title'] ?? ''); })), 'the second Ana keeps the first Ana\'s booking rather than booking it again (they share a caregiver, a time and a name)');
check(isset($batch['meta'][41][0][$D8 . ' 16:00']['id']) && 'APPT1' === $batch['meta'][41][0][$D8 . ' 16:00']['id'] && 1 === ($batch['meta'][41][1]['adopted'] ?? 0), 'in the batch too: the booking made for one student in the batch is seen by the next, as a fresh read would see it');
check(1 === count(array_filter($batch['writes'], function ($w) { return 'DELETE' === $w[0] && '/calendars/events/B1' === $w[1]; })) && 0 === ($batch['meta'][41][1]['unblocked'] ?? -1), 'and the block the first one removed is not removed a second time');
check(!isset($batch['ev']['X2']) && isset($batch['ev']['X1'], $batch['ev']['OTHER'], $batch['blk']['B3']) && !isset($batch['blk']['B2']), 'Ben\'s second copy and his block go; everything else on the calendar stays');
check($batch_gets < $alone_gets, 'and the batch asked GoHighLevel less: ' . $batch_gets . ' reads against ' . $alone_gets);

/* ---- nothing to change: one read per calendar and per tutor for the whole batch ---- */
scene(); one_at_a_time();                    // everything booked and tidied
$GLOBALS['CALLS'] = array(); one_at_a_time(); $alone = outcome(); $ag = count(calls('GET'));
$GLOBALS['CALLS'] = array(); as_batch();      $batch = outcome(); $bg = count(calls('GET'));
check(array() === $alone['writes'] && array() === $batch['writes'] && $alone['meta'] === $batch['meta'], 'with nothing to change, neither way writes anything, and both leave the same');
check(6 === $ag && 2 === $bg && 1 === count(calls('GET', '/calendars/events')) && 1 === count(calls('GET', '/calendars/blocked-slots')), 'one at a time each student read the calendar and the blocks (6 reads); the batch reads each once (2)');
$q = calls('GET', '/calendars/events')[0][3];
check($q['startTime'] / 1000 <= strtotime($T . ' 00:00:00 UTC') - 86400 && $q['endTime'] / 1000 >= strtotime(BFTD_Time::add_days($T, 60) . ' 00:00:00 UTC') + 86400, 'the shared read covers the sixty days ahead, with time to spare either side');

/* ---- outside a batch, nothing is kept ---- */
$GLOBALS['CALLS'] = array();
BFTD_Bookings::sync_student(40); BFTD_Bookings::sync_student(40);
check(4 === count(calls('GET')), 'a student on their own still asks GoHighLevel each time, as before');

/* ---- a shared read that fails goes the way a failed read went ---- */
scene(); one_at_a_time(); $alone = outcome();
scene(); $GLOBALS['FAIL_WIDE'] = true; as_batch(); $batch = outcome();
check($alone === $batch, 'when GoHighLevel refuses the shared read, each student asks for its own dates, and the outcome is the same as before');
$wide = array_filter(calls('GET'), function ($c) { return ($c[3]['endTime'] - $c[3]['startTime']) / 1000 > 63 * 86400; });
check(2 === count($wide), 'and the shared read is not tried again in that batch once it has failed (one for the calendar, one for the blocks)');

/* ---- a session outside the shared span is asked about on its own ---- */
scene(); $GLOBALS['OCC'][42][] = occ($D70, '16:00');
BFTD_Bookings::begin_batch(); BFTD_Bookings::sync_student(42); $narrow = count(calls('GET')); BFTD_Bookings::end_batch();
check(2 === $narrow && 0 === count(array_filter(calls('GET'), function ($c) { return ($c[3]['endTime'] - $c[3]['startTime']) / 1000 > 63 * 86400; })), 'dates past what the shared copy covers are asked of GoHighLevel directly, for exactly those dates');

/* ---- what drops a copy ---- */
scene(); BFTD_Bookings::begin_batch();
BFTD_Bookings::sync_student(42);   // reads CAL-L and U-L, removes X2 and B2: both copies dropped
$GLOBALS['CALLS'] = array(); BFTD_Bookings::sync_student(42);
check(2 === count(calls('GET')), 'a student who changed something leaves the next read to GoHighLevel');
$GLOBALS['CALLS'] = array(); BFTD_Bookings::sync_student(42);
check(0 === count(calls('GET')), 'and a student who changed nothing leaves the copy for the next one');
BFTD_GHL::request('PUT', '/calendars/events/appointments/OTHER', array(), array('title' => 'Moved meeting'), BFTD_Bookings::VERSION);
$GLOBALS['CALLS'] = array(); BFTD_Bookings::sync_student(42);
check(1 === count(calls('GET', '/calendars/events')) && 0 === count(calls('GET', '/calendars/blocked-slots')), 'a change to an appointment the copy holds drops that calendar\'s copy, and only that one');
BFTD_GHL::request('POST', '/calendars/events/appointments', array(), array('calendarId' => 'CAL-L', 'assignedUserId' => 'U-L', 'title' => 'x', 'startTime' => $D1 . 'T09:00:00-07:00'), BFTD_Bookings::VERSION);
$GLOBALS['CALLS'] = array(); BFTD_Bookings::sync_student(42);
check(1 === count(calls('GET', '/calendars/events')) && 1 === count(calls('GET', '/calendars/blocked-slots')), 'a booking on a calendar drops that calendar and its tutor\'s blocks');
BFTD_GHL::request('GET', '/calendars/events', array('calendarId' => 'CAL-L', 'startTime' => 0, 'endTime' => 1000), null, BFTD_Bookings::VERSION);
BFTD_GHL::request('POST', '/contacts/', array(), array('email' => 'x@example.test'), '2021-07-28');
$GLOBALS['CALLS'] = array(); BFTD_Bookings::sync_student(42);
check(0 === count(calls('GET')), 'a read, or a change somewhere else in GoHighLevel, drops nothing');
BFTD_Bookings::end_batch();

/* ---- batches inside batches: the hourly run's queue sends inside it ---- */
scene(); BFTD_Bookings::begin_batch(); BFTD_Bookings::begin_batch(); BFTD_Bookings::sync_student(40); BFTD_Bookings::end_batch();
$GLOBALS['CALLS'] = array(); BFTD_Bookings::sync_student(42);
check(1 === count(calls('GET', '/calendars/events')), 'a send that ends inside the hourly run leaves the run\'s copies in place');
BFTD_Bookings::end_batch();
$GLOBALS['CALLS'] = array(); BFTD_Bookings::sync_student(42); BFTD_Bookings::sync_student(42);
check(4 === count(calls('GET')), 'and once the run ends nothing is kept');

/* ---- where it is wired ---- */
$sw = file_get_contents(BFTD_PATH . 'includes/class-bftd-send-window.php');
check(3 === substr_count($sw, 'BFTD_Bookings::begin_batch();') && 3 === substr_count($sw, 'BFTD_Bookings::end_batch();') && 3 === substr_count($sw, '} finally {'), 'the hourly run, a send and the tidy each read as one batch, always closed');
$gh = file_get_contents(BFTD_PATH . 'includes/class-bftd-ghl.php');
check(false !== strpos($gh, "if ( 'GET' !== strtoupper( (string) \$method ) ) self::wrote( \$path, \$body );"), 'every change sent to GoHighLevel passes the copies first');

echo $fail ? "\nFAIL\n" : "\nPASS\n";
exit($fail ? 1 : 0);
