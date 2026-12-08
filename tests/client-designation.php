<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * Naming the client is also giving them access.
 *
 * A caregiver is anyone responsible for the child, and they all see the same
 * portal. The client is one person: the contact the practice deals with and
 * the one the invoice goes to. They are separate facts, so they are separate
 * meta keys — but a billing contact who cannot open the portal is a support
 * call, and nothing on the screen would say why. So the client is folded into
 * the caregiver list on save rather than being a second list somebody has to
 * remember to keep in step.
 *
 * Only the save is under test, lifted out rather than booting the plugin,
 * which would want a database.
 */
require __DIR__ . '/wp-stubs.php';

$GLOBALS['META']  = array();
$GLOBALS['AUDIT'] = array();
$GLOBALS['WELCOMED'] = array();

function get_the_title($id) { return 'Kaine M'; }
// 5 and 6 are tutors, 1 an administrator; everybody else here is a client account.
function get_userdata($id) {
  if (999 === (int) $id) return false;
  $role = in_array((int) $id, array(5, 6), true) ? 'bftd_tutor' : (1 === (int) $id ? 'administrator' : 'bftd_client');
  return (object) array('ID' => $id, 'display_name' => 'User ' . $id, 'roles' => array($role));
}
function get_post_meta($id, $k, $single = false) {
  $v = $GLOBALS['META'][$id][$k] ?? null;
  if (null === $v) return $single ? '' : array();
  return $single ? (is_array($v) ? ($v[0] ?? '') : $v) : (array) $v;
}
function update_post_meta($id, $k, $v) { $GLOBALS['META'][$id][$k] = $v; return true; }
function delete_post_meta($id, $k, $v = '') { unset($GLOBALS['META'][$id][$k]); return true; }
function add_post_meta($id, $k, $v) {
  if (!isset($GLOBALS['META'][$id][$k])) $GLOBALS['META'][$id][$k] = array();
  $GLOBALS['META'][$id][$k] = array_merge((array) $GLOBALS['META'][$id][$k], array($v));
  return true;
}
function wp_unslash($v) { return $v; }

class BFTD_CPT {
  const CLIENT_KEY  = '_bftd_client_user_id';
  const PRIMARY_KEY = '_bftd_client_primary';
  const STAFF_KEY   = '_bftd_assigned_staff';
  public static function primary_client_id($id) { return (int) get_post_meta($id, self::PRIMARY_KEY, true); }
}
class BFTD_Roles {
  public static function can_manage($u = null) { return true; }
  public static function is_client($u) { return in_array('bftd_client', (array) $u->roles, true); }
}
class BFTD_Audit { public static function log($e, $a) { $GLOBALS['AUDIT'][] = $e . ': ' . $a['summary']; } }

$src = file_get_contents(dirname(__DIR__) . '/includes/class-bftd-metaboxes.php');
$a = strpos($src, "\tprivate static function save_relationships(");
$b = strpos($src, "\n\t/**", $a);
if (false === $a || false === $b) { echo "FAIL: save_relationships() is not in the file\n"; exit(1); }
$c = strpos($src, "\tpublic static function is_client_id(");
$e = strpos($src, "\n\t}\n", $c);
if (false === $c || false === $e) { echo "FAIL: is_client_id() is not in the file\n"; exit(1); }
eval('class SR { public static function welcome($u, $p, $e) { $GLOBALS["WELCOMED"][] = $u; } '
  . ' public static function carried($f) { return isset($_POST[$f]) || isset($_POST[$f . "_present"]); } '
  . substr($src, $c, $e + 4 - $c)
  . str_replace('private static function save_relationships', 'public static function save_relationships', substr($src, $a, $b - $a))
  . ' }');

$fail = 0;
function check($ok, $msg) { global $fail; if ($ok) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }

$S = 11;

/* Somebody who is not on the caregiver list is designated the client. */
$_POST = array(
  'bftd_client_primary' => array(20),
  'bftd_clients'        => array(30),
  'bftd_staff'          => array(5),
);
SR::save_relationships($S);

check(20 === BFTD_CPT::primary_client_id($S), 'the client is stored');
$care = array_map('intval', get_post_meta($S, BFTD_CPT::CLIENT_KEY));
check(in_array(20, $care, true), 'and can open the portal, got ' . json_encode($care));
check(in_array(30, $care, true), 'without displacing the caregivers somebody listed');
check(in_array(20, $GLOBALS['WELCOMED'], true), 'and is welcomed like any caregiver, because that is what they now are');

/* Designating somebody already listed adds nobody twice. */
$_POST['bftd_client_primary'] = array(30);
SR::save_relationships($S);
$care = array_map('intval', get_post_meta($S, BFTD_CPT::CLIENT_KEY));
check(1 === count(array_keys($care, 30)), 'a caregiver made the client is still one caregiver, got ' . json_encode($care));

/* Clearing it. */
$_POST['bftd_client_primary'] = array();
SR::save_relationships($S);
check(0 === BFTD_CPT::primary_client_id($S), 'the client can be cleared');
check(in_array(30, array_map('intval', get_post_meta($S, BFTD_CPT::CLIENT_KEY)), true),
  'and clearing it does not take their access away, because that is a separate decision');

/* A screen that does not carry the field must not wipe it. Every tutor-facing
   save posts a subset of the form, and treating "not posted" as "cleared" is
   how a student silently loses their billing contact. */
$_POST = array('bftd_clients' => array(30));
update_post_meta($S, BFTD_CPT::PRIMARY_KEY, 20);
SR::save_relationships($S);
check(20 === BFTD_CPT::primary_client_id($S), 'a save from a screen without the field leaves the client alone');

/* Changing it says so in the log, because who a family's money and messages
   go through is not an edit to the copy. */
$GLOBALS['AUDIT'] = array();
$_POST = array('bftd_client_primary' => array(31), 'bftd_clients' => array(30));
SR::save_relationships($S);
check(1 === count(array_filter($GLOBALS['AUDIT'], function ($l) { return false !== strpos($l, 'is now the client'); })),
  'changing the client is logged once, got ' . json_encode($GLOBALS['AUDIT']));

$GLOBALS['AUDIT'] = array();
SR::save_relationships($S);
check(0 === count(array_filter($GLOBALS['AUDIT'], function ($l) { return false !== strpos($l, 'is now the client'); })),
  'and saving again with the same client is not a change');


/* ---- a list the form did not carry is left alone (1.148) ----
   An autosave once sent no people lists, and each one read as "everybody
   removed": a student's caregivers and tutors went every twenty-five seconds. */
$_POST = array('bftd_client_primary' => array(31), 'bftd_clients' => array(30, 31), 'bftd_staff' => array(5, 6));
SR::save_relationships($S);
$_POST = array('bftd' => array('student' => array('school' => 'x')));   // a form with no people lists in it
SR::save_relationships($S);
$care = array_map('intval', get_post_meta($S, BFTD_CPT::CLIENT_KEY));
$staff = array_map('intval', get_post_meta($S, BFTD_CPT::STAFF_KEY));
check(in_array(30, $care, true) && in_array(31, $care, true), 'caregivers survive a save that did not carry them, got ' . json_encode($care));
check(array(5, 6) === $staff, 'and so do tutors, got ' . json_encode($staff));
check(31 === BFTD_CPT::primary_client_id($S), 'and the client');

/* While a list that was carried with nobody in it is emptied, as the person asked. */
$_POST = array('bftd_staff_present' => '1', 'bftd_clients_present' => '1', 'bftd_client_primary_present' => '1');
SR::save_relationships($S);
check(array() === get_post_meta($S, BFTD_CPT::STAFF_KEY), 'removing every tutor on screen removes them');
check(0 === BFTD_CPT::primary_client_id($S) && array() === get_post_meta($S, BFTD_CPT::CLIENT_KEY),
  'and removing the client and every caregiver does too');

/* Only client accounts are caregivers (1.226.4). A tutor typing a staff
   member's or an administrator's id would otherwise have put that account's
   login and email into the family search. */
$_POST = array('bftd_client_primary' => array(5), 'bftd_clients' => array(30, 1, 6, 999));
SR::save_relationships($S);
check(0 === BFTD_CPT::primary_client_id($S), 'a tutor cannot be named the client');
check(array(30) === array_map('intval', get_post_meta($S, BFTD_CPT::CLIENT_KEY)),
  'and only the client account is kept as a caregiver, not an administrator, a tutor or nobody, got ' . json_encode(get_post_meta($S, BFTD_CPT::CLIENT_KEY)));

echo $fail ? "\nFAIL\n" : "\nPASS\n";
exit($fail ? 1 : 0);
