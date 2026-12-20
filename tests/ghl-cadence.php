<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * How often the hourly run asks GoHighLevel about people and old invoices
 * (Karl: "contact and user lookups daily instead of hourly", and "old unpaid
 * invoices: hourly for the first two weeks, then daily").
 *
 * What must hold for people: the hourly run reads a student's contacts and
 * staff only when it has never read them, a day has passed, or the record
 * now links different contacts or staff. A run that keeps the earlier read
 * leaves exactly what a read returning the same people would have left.
 * A newly linked caregiver still arrives within the hour; a changed email
 * on someone already linked waits for the daily read. Sync now and a
 * student's own sync button always read fresh. The invoice half is in
 * invoices-cadence.php.
 */
require __DIR__ . '/wp-stubs.php';
define('BFTD_PATH', dirname(__DIR__) . '/');
if (!defined('MINUTE_IN_SECONDS')) define('MINUTE_IN_SECONDS', 60);
if (!defined('DAY_IN_SECONDS')) define('DAY_IN_SECONDS', 86400);
define('BFTD_GHL_TOKEN', 'pit-test');
define('BFTD_GHL_LOCATION', 'LOC42');
function get_current_user_id() { return 1; }
function wp_get_current_user() { return (object) array('display_name' => 'Karl'); }
function set_transient($k, $v, $t = 0) { $GLOBALS['T'][$k] = $v; return true; }
function get_transient($k) { return $GLOBALS['T'][$k] ?? false; }
function delete_transient($k) { unset($GLOBALS['T'][$k]); return true; }
function get_the_title($id) { return 'Student ' . $id; }
function update_option($k, $v, $a = null) { $GLOBALS['OPT'][$k] = $v; $GLOBALS['WRITES'][] = array('option', $k); return true; }
function get_option($k, $d = false) { return $GLOBALS['OPT'][$k] ?? $d; }
function get_posts($a) { return array_keys($GLOBALS['LINKS']); }
function update_post_meta($id, $k, $v) { $GLOBALS['META'][$id][$k] = $v; $GLOBALS['WRITES'][] = array($id, $k); return true; }
function get_post_meta($id, $k = '', $single = false) { return $GLOBALS['META'][$id][$k] ?? ($single ? '' : array()); }
function delete_post_meta($id, $k) { unset($GLOBALS['META'][$id][$k]); $GLOBALS['WRITES'][] = array($id, 'delete ' . $k); return true; }
function get_user_by($f, $v) { return false; }
function sanitize_email($e) { return trim($e); }
if (!function_exists('remove_accents')) { function remove_accents($s) { return $s; } }
function get_post_field($f, $id) { return 'Student ' . $id; }
function wp_update_post($a, $e = false) { return $a['ID']; }
class BFTD_Fields { public static function get($id, $g, $k, $f = array()) { return ''; } public static function set($id, $g, $k, $v) {} }
class BFTD_Roles { public static function is_staff($u) { return false; } public static function can_manage() { return true; } }
class BFTD_Audit { public static function log($e, $a = array()) {} }
class BFTD_CPT { const STUDENT = 'bftd_student';
  public static function client_ids($s) { return array(); } public static function staff_ids($s) { return array(); } public static function primary_client_id($s) { return 0; }
  public static function diagnostic_on($s) { return ''; } }
class BFTD_CRM {
  const LINK_KEY = '_bftd_crm_id';
  const SYNCED_KEY = '_bftd_crm_synced';
  public static function linked($sid) { return $GLOBALS['LINKS'][$sid] ?? ''; }
  public static function upsert($in) { return array('student_id' => 0, 'created' => false); }
}

/* ---- GoHighLevel: students with their links, contacts and users ---- */
$GLOBALS['REC'] = array(); $GLOBALS['CON'] = array(); $GLOBALS['USR'] = array(); $GLOBALS['FAILC'] = array();
function wp_remote_request($url, $args) {
  $m = $args['method']; $path = parse_url($url, PHP_URL_PATH);
  $GLOBALS['REQ'][] = array($m, $path);
  $ok = function ($b) { return array('code' => 200, 'body' => json_encode($b)); };
  if ('POST' === $m && '/records/search' === substr($path, -15)) {
    $recs = array();
    foreach ($GLOBALS['REC'] as $id => $r) {
      $rel = array(); foreach ($r['contacts'] as $c) $rel[] = array('objectKey' => 'contact', 'recordId' => $c);
      $recs[] = array('id' => $id, 'properties' => array('student_name' => 'Student'), 'relations' => $rel, 'followers' => $r['followers'], 'owners' => $r['owners']);
    }
    return $ok(array('total' => count($recs), 'records' => $recs));
  }
  if ('GET' === $m && preg_match('#^/contacts/([^/]+)$#', $path, $mm)) {
    if (!empty($GLOBALS['FAILC'][$mm[1]])) return array('code' => 500, 'body' => json_encode(array('message' => 'busy')));
    return isset($GLOBALS['CON'][$mm[1]]) ? $ok(array('contact' => $GLOBALS['CON'][$mm[1]])) : array('code' => 404, 'body' => '{}');
  }
  if ('GET' === $m && preg_match('#^/users/([^/]+)$#', $path, $mm)) return isset($GLOBALS['USR'][$mm[1]]) ? $ok($GLOBALS['USR'][$mm[1]]) : array('code' => 404, 'body' => '{}');
  return $ok(array());
}
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
require BFTD_PATH . 'includes/class-bftd-ghl.php';

$fail = 0;
function check($ok, $msg) { global $fail; if ($ok) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }
function reads($prefix) { return count(array_filter($GLOBALS['REQ'], function ($r) use ($prefix) { return 'GET' === $r[0] && 0 === strpos($r[1], $prefix); })); }
function fresh() { $GLOBALS['REQ'] = array(); $GLOBALS['WRITES'] = array(); }
function people_writes() { return array_values(array_filter($GLOBALS['WRITES'], function ($w) { return in_array($w[1], array(BFTD_GHL::PEOPLE_KEY, BFTD_GHL::GATHERED_KEY), true); })); }
/* Days pass: each student's last read is moved back, as if it were that much earlier. */
function age($secs) { foreach ($GLOBALS['META'] as $sid => $m) if (isset($m[BFTD_GHL::GATHERED_KEY]['when'])) $GLOBALS['META'][$sid][BFTD_GHL::GATHERED_KEY]['when'] -= $secs; }
function contact($id, $first, $email, $primary = false) { return array('id' => $id, 'firstName' => $first, 'lastName' => 'Lee', 'email' => $email, 'tags' => $primary ? array('primary parent') : array()); }

/*
 * The scene: three linked students. Ana and Bo are brother and sister and
 * share their mother; Cy has his own. Each has a tutor following and the
 * owner owning.
 */
$GLOBALS['LINKS'] = array(11 => 'R1', 12 => 'R2', 13 => 'R3');
$GLOBALS['REC'] = array(
  'R1' => array('contacts' => array('C-MUM', 'C-GRAN'), 'followers' => array('U-T1'), 'owners' => array('U-0')),
  'R2' => array('contacts' => array('C-MUM'), 'followers' => array('U-T1'), 'owners' => array('U-0')),
  'R3' => array('contacts' => array('C-DAD'), 'followers' => array('U-T2'), 'owners' => array('U-0')),
);
$GLOBALS['CON'] = array('C-MUM' => contact('C-MUM', 'Mia', 'mia@example.test', true), 'C-GRAN' => contact('C-GRAN', 'Gran', 'gran@example.test'), 'C-DAD' => contact('C-DAD', 'Dev', 'dev@example.test', true));
$GLOBALS['USR'] = array('U-T1' => array('name' => 'Tutor One', 'email' => 't1@example.test'), 'U-T2' => array('name' => 'Tutor Two', 'email' => 't2@example.test'), 'U-0' => array('name' => 'Owner', 'email' => 'o@example.test'));

/* ---- the first hourly run reads everybody ---- */
fresh(); BFTD_GHL::hourly();
check(3 === reads('/contacts/') && 3 === reads('/users/'), 'the first hourly run reads each linked contact and staff member once (3 contacts, 3 users), got ' . reads('/contacts/') . '/' . reads('/users/'));
check(2 === count(BFTD_GHL::people(11)['contacts']) && 'Mia Lee' === BFTD_GHL::people(11)['contacts'][0]['name'], 'Ana\'s people are kept, her mother first');
check(isset($GLOBALS['META'][11][BFTD_GHL::GATHERED_KEY]['when']) && array('C-GRAN', 'C-MUM') === $GLOBALS['META'][11][BFTD_GHL::GATHERED_KEY]['contacts'] && array('U-T1' => 'follower', 'U-0' => 'owner') === $GLOBALS['META'][11][BFTD_GHL::GATHERED_KEY]['staff'], 'and when they were read, with who the record linked then');
$people1 = array(11 => BFTD_GHL::people(11), 12 => BFTD_GHL::people(12), 13 => BFTD_GHL::people(13));
$wait1 = get_option(BFTD_GHL::WAITING); $offers1 = BFTD_GHL::offers_for(11);
check(4 === $wait1, 'four offers wait (Ana two, Bo one, Cy one), got ' . var_export($wait1, true));

/* ---- an hour later, nothing changed in the links: nobody is asked about ---- */
fresh(); BFTD_GHL::hourly();
check(0 === reads('/contacts/') && 0 === reads('/users/'), 'an hour later, with the same links, no contact or user is read');
check(1 === count(array_filter($GLOBALS['REQ'], function ($r) { return 'POST' === $r[0]; })), 'the student list is still read every hour, which is how a new link is seen');
check(array() === people_writes(), 'nothing is written about anybody\'s people, not even a time');
check($people1 === array(11 => BFTD_GHL::people(11), 12 => BFTD_GHL::people(12), 13 => BFTD_GHL::people(13)), 'everyone keeps exactly the people read before');
check($wait1 === get_option(BFTD_GHL::WAITING) && $offers1 === BFTD_GHL::offers_for(11), 'and the same offers wait, counted the same');

/* ---- a caregiver newly linked in GoHighLevel arrives within the hour ---- */
$GLOBALS['CON']['C-AUNT'] = contact('C-AUNT', 'Ava', 'ava@example.test');
$GLOBALS['REC']['R3']['contacts'][] = 'C-AUNT';
fresh(); BFTD_GHL::hourly();
check(2 === reads('/contacts/') && 2 === reads('/users/'), 'a student linked to someone new is read again, and only that student (Cy: 2 contacts, 2 users), got ' . reads('/contacts/') . '/' . reads('/users/'));
$ids = array_map(function ($c) { return $c['id']; }, BFTD_GHL::people(13)['contacts']);
check(in_array('C-AUNT', $ids, true) && 2 === count(BFTD_GHL::offers_for(13)), 'the new caregiver is on Cy\'s people and offered');
check(5 === get_option(BFTD_GHL::WAITING), 'and counted among those waiting');
check(in_array('C-AUNT', $GLOBALS['META'][13][BFTD_GHL::GATHERED_KEY]['contacts'], true), 'and the read is noted, with the new link');

/* ---- one taken off in GoHighLevel goes within the hour too ---- */
$GLOBALS['REC']['R1']['contacts'] = array('C-MUM');
fresh(); BFTD_GHL::hourly();
check(1 === reads('/contacts/'), 'a student whose link was removed is read again');
check(array('C-MUM') === array_map(function ($c) { return $c['id']; }, BFTD_GHL::people(11)['contacts']) && 4 === get_option(BFTD_GHL::WAITING), 'and the one no longer linked is gone from its people and its offers');

/* ---- a tutor who now owns the record instead of following it ---- */
$GLOBALS['REC']['R2']['followers'] = array(); $GLOBALS['REC']['R2']['owners'] = array('U-0', 'U-T1');
fresh(); BFTD_GHL::hourly();
check(1 === reads('/contacts/') && 2 === reads('/users/'), 'a change in who owns or follows a record has it read again');
$roles = array(); foreach (BFTD_GHL::people(12)['staff'] as $u) $roles[$u['id']] = $u['role'];
check(array('U-0' => 'owner', 'U-T1' => 'owner') === $roles, 'and the roles kept are the record\'s new ones');

/* ---- a changed email on someone already linked waits for the daily read ---- */
$GLOBALS['CON']['C-DAD']['email'] = 'dev.new@example.test';
fresh(); BFTD_GHL::hourly();
check(0 === reads('/contacts/') && 'dev@example.test' === BFTD_GHL::people(13)['contacts'][0]['email'], 'an hour later the old email is still kept: nothing about the links changed');
age(23 * 3600);
fresh(); BFTD_GHL::hourly();
check(0 === reads('/contacts/'), 'still not read 23 hours after the last read');
age(3600);
fresh(); BFTD_GHL::hourly();
check(3 === reads('/contacts/') && 'dev.new@example.test' === BFTD_GHL::people(13)['contacts'][0]['email'], 'a day after the last read everybody is read again, and the new email arrives (' . reads('/contacts/') . ' contact reads)');
check('dev.new@example.test' === BFTD_GHL::offers_for(13)[0]['email'], 'and is what is offered');

/* ---- a read that failed is tried again the next hour ---- */
$GLOBALS['FAILC']['C-GRAN'] = true; $GLOBALS['REC']['R1']['contacts'] = array('C-MUM', 'C-GRAN');
fresh(); BFTD_GHL::hourly();
check('' !== BFTD_GHL::people(11)['error'], 'a contact GoHighLevel would not give is noted as an error');
unset($GLOBALS['FAILC']['C-GRAN']);
fresh(); BFTD_GHL::hourly();
check(2 === reads('/contacts/') && '' === BFTD_GHL::people(11)['error'] && 2 === count(BFTD_GHL::people(11)['contacts']), 'and that student is read again the next hour, not a day later');
fresh(); BFTD_GHL::hourly();
check(0 === reads('/contacts/'), 'once it went through, the student waits for the daily read again');

/* ---- Sync now and a student's own sync always read fresh ---- */
$GLOBALS['CON']['C-MUM']['phone'] = '+15550001111';
fresh(); BFTD_GHL::sync();
check(4 === reads('/contacts/') && 3 === reads('/users/') && '+15550001111' === BFTD_GHL::people(12)['contacts'][0]['phone'], 'Sync now reads everybody, within the day, and the change arrives');
$GLOBALS['CON']['C-DAD']['phone'] = '+15550002222';
fresh(); BFTD_GHL::sync(13);
check(2 === reads('/contacts/') && '+15550002222' === BFTD_GHL::people(13)['contacts'][0]['phone'], 'a student\'s own sync reads its people fresh too');
fresh(); BFTD_GHL::hourly();
check(0 === reads('/contacts/') && 0 === reads('/users/'), 'and the hourly run after counts those reads as the latest');

/* ---- never read before (a student linked since the last run) ---- */
$GLOBALS['LINKS'][14] = 'R4';
$GLOBALS['REC']['R4'] = array('contacts' => array('C-DAD'), 'followers' => array(), 'owners' => array());
fresh(); BFTD_GHL::hourly();
check(1 === reads('/contacts/') && is_array(BFTD_GHL::people(14)), 'a student whose people were never read is read in the next hourly run');
unset($GLOBALS['META'][13][BFTD_GHL::GATHERED_KEY]);
fresh(); BFTD_GHL::hourly();
check(2 === reads('/contacts/'), 'and so is one with people kept from before this change but no note of when they were read');

echo $fail ? "\nFAIL\n" : "\nPASS\n";
exit($fail ? 1 : 0);
