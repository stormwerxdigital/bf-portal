<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * Nothing blank is published (Karl, 1.234.0: "do not allow blank diagnostics
 * or sessions to be published"). Held as a draft on every save, quick edit
 * included, with the reason said on the edit screen. Made-up values only.
 */
require __DIR__ . '/wp-stubs.php';
define('BFTD_PATH', dirname(__DIR__) . '/');
if (!defined('BFTD_URL')) define('BFTD_URL', '');
$GLOBALS['META'] = array(); $GLOBALS['UPDATES'] = array(); $GLOBALS['HOOKS'] = array(); $GLOBALS['TRANS'] = array();
function get_post_meta($id, $k, $s = false) { return $GLOBALS['META'][$id][$k] ?? ''; }
function wp_update_post($a) { $GLOBALS['UPDATES'][] = $a; return $a['ID']; }
function wp_is_post_revision($id) { return false; }
if (!function_exists('wp_unslash')) { function wp_unslash($v) { return $v; } }
function add_action($h, $f, $p = 10, $n = 1) { $GLOBALS['HOOKS'][] = array('add', $h, is_array($f) ? implode('::', $f) : $f, $p); return true; }
function remove_action($h, $f, $p = 10) { $GLOBALS['HOOKS'][] = array('remove', $h, is_array($f) ? implode('::', $f) : $f, $p); return true; }
if (!function_exists('set_transient')) { function set_transient($k, $v, $t = 0) { $GLOBALS['TRANS'][$k] = $v; return true; } }
if (!function_exists('get_current_user_id')) { function get_current_user_id() { return 1; } }
class BFTD_CPT { const SESSION = 'bftd_session'; const ASSESSMENT = 'bftd_assessment'; const PROGRESS = 'bftd_progress'; }
class BFTD_Settings { public static function standing_text($k = null) { return ''; } }
class BFTD_MetaBoxes {
  public static $calls = array(); public static $hold = '';
  public static function claim_session($id) { self::$calls[] = 'claim'; }
  public static function __callStatic($n, $a) { self::$calls[] = $n; return $n === self::$hold; }
  public static function hold_duplicate_draft($i, $p) { return self::__callStatic(__FUNCTION__, $p); }
  public static function hold_unexplained($i, $p) { return self::__callStatic(__FUNCTION__, $p); }
  public static function hold_pending($i, $p) { return self::__callStatic(__FUNCTION__, $p); }
  public static function hold_unclaimed($i, $p) { return self::__callStatic(__FUNCTION__, $p); }
}
class BFTD_Session_Appt { public static function hold_unlinked($i, $p) { BFTD_MetaBoxes::$calls[] = 'hold_unlinked'; return 'hold_unlinked' === BFTD_MetaBoxes::$hold; } }
class BFTD_Activities { public static function for_session($id) { return $GLOBALS['ACTS'][$id] ?? array(); } }
require_once BFTD_PATH . 'includes/class-bftd-fields.php';
require_once BFTD_PATH . 'includes/class-bftd-schema.php';
require_once BFTD_PATH . 'includes/class-bftd-blank.php';
$fail = 0;
function check($ok, $msg) { global $fail; if ($ok) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }
$s = function ($id, $k, $v) { $GLOBALS['META'][$id][BFTD_Schema::meta_key('session', $k)] = $v; };
$d = function ($id, $sec, $k, $v) { $GLOBALS['META'][$id][BFTD_Schema::meta_key($sec, $k)] = $v; };
$post = function ($id, $type, $status = 'publish') { return (object) array('ID' => $id, 'post_type' => $type, 'post_status' => $status); };

echo "Sessions:\n";
check(BFTD_Blank::is_blank_session(1), 'a session with nothing in it is blank');
$s(1, 'status', 'late');
check(BFTD_Blank::is_blank_session(1), 'and so is a late start with nothing in it');
foreach (array('missed', 'rescheduled', 'noshow') as $st) { $s(2, 'status', $st); check(!BFTD_Blank::is_blank_session(2), "a $st session has nothing to write up, so it is never blank"); }
$GLOBALS['ACTS'][3] = array(array('key' => 'a1')); check(!BFTD_Blank::is_blank_session(3), 'an activity is something');
$s(4, 'notes', '<p>Read well.</p>'); check(!BFTD_Blank::is_blank_session(4), 'and so are notes');
$s(5, 'notes', '<p>&nbsp;</p>'); check(BFTD_Blank::is_blank_session(5), 'but an empty paragraph is not');
$s(6, 'homework', 'Read nightly.'); check(!BFTD_Blank::is_blank_session(6), 'homework is something');
$s(7, 'samples', array(55)); check(!BFTD_Blank::is_blank_session(7), 'a work sample is something');
$s(8, 'texts', array(array('title' => 'Frog and Toad', 'level' => '2'))); check(!BFTD_Blank::is_blank_session(8), 'a text read is something');
$s(9, 'texts', array(array('title' => '', 'level' => ''))); check(BFTD_Blank::is_blank_session(9), 'but an empty row is not');
$s(10, 'matrices', array(array('matrix' => '<sign>'))); check(!BFTD_Blank::is_blank_session(10), 'a matrix is something');

echo "\nDiagnostics:\n";
check(BFTD_Blank::is_blank_diagnostic(20), 'a diagnostic with nothing filled in is blank');
$d(21, 'sec-strengths-areas-for-growth', 'strengths', array(array('item' => 'Kind'))); $d(21, 'sec-instructional-plan', 'lines', array('Line'));
check(BFTD_Blank::is_blank_diagnostic(21), 'strengths and a plan with no assessment behind them still are');
$d(22, 'dxsec-5', 'score', '10'); check(!BFTD_Blank::is_blank_diagnostic(22), 'one assessment score is enough');
$d(23, 'dxsec-2', 'body_after', '<p>Tried hard.</p>'); check(!BFTD_Blank::is_blank_diagnostic(23), 'and so are notes on one');
$d(24, 'dxsec-1', 'body', BFTD_Schema::section('dxsec-1')['fields']['body']['shipped']); check(BFTD_Blank::is_blank_diagnostic(24), 'standing wording alone is not');

echo "\nHeld as a draft:\n";
$GLOBALS['UPDATES'] = array();
check(true === BFTD_Blank::hold(20, $post(20, 'bftd_assessment')) && array(array('ID' => 20, 'post_status' => 'draft')) === $GLOBALS['UPDATES'], 'a blank diagnostic being published is kept a draft');
check('blank|diagnostic' === ($GLOBALS['TRANS']['bftd_held_1'] ?? ''), 'and the edit screen is told why');
check(true === BFTD_Blank::hold(1, $post(1, 'bftd_session')) && 'blank|session' === $GLOBALS['TRANS']['bftd_held_1'], 'and so is a blank session');
$GLOBALS['UPDATES'] = array();
check(false === BFTD_Blank::hold(22, $post(22, 'bftd_assessment')) && false === BFTD_Blank::hold(4, $post(4, 'bftd_session')), 'one with something in it publishes');
check(false === BFTD_Blank::hold(20, $post(20, 'bftd_assessment', 'draft')) && false === BFTD_Blank::hold(30, $post(30, 'bftd_progress')), 'a draft, and a progress report, are left alone');
check(array() === $GLOBALS['UPDATES'], 'with nothing written');

echo "\nEvery way of publishing:\n";
$GLOBALS['HOOKS'] = array(); BFTD_Blank::init();
check(in_array(array('add', 'save_post', 'BFTD_Blank::on_save', 40), $GLOBALS['HOOKS'], true), 'on save, after the editor has saved the fields');
$GLOBALS['ACTS'][40] = array(array('key' => 'a1')); $sess = $post(40, 'bftd_session');
$run = function ($id, $p, $post = array(), $req = array()) { $_POST = $post; $_REQUEST = $req; $GLOBALS['UPDATES'] = array(); BFTD_MetaBoxes::$calls = array(); BFTD_Blank::on_save($id, $p); return $GLOBALS['UPDATES']; };
$run(40, $sess, array('action' => 'inline-save'));
check(array('claim', 'hold_duplicate_draft', 'hold_unexplained', 'hold_pending', 'hold_unclaimed', 'hold_unlinked') === BFTD_MetaBoxes::$calls, 'quick edit runs a session\'s own checks, tutor named first (1.234.1)');
BFTD_MetaBoxes::$hold = 'hold_unclaimed';
$run(40, $sess, array(), array('bulk_edit' => 'Update'));
check(array('claim', 'hold_duplicate_draft', 'hold_unexplained', 'hold_pending', 'hold_unclaimed') === BFTD_MetaBoxes::$calls, 'and so does bulk edit, stopping at the first that holds');
BFTD_MetaBoxes::$hold = '';
$run(40, $sess, array('action' => 'editpost', 'bftd_nonce' => 'n'));
check(array() === BFTD_MetaBoxes::$calls, 'the editor ran them already, so they are not run twice');
check(array() === $run(1, $post(1, 'bftd_session'), array()) && array() === BFTD_MetaBoxes::$calls, 'a save the portal makes by itself, of a session already published, unpublishes nothing');
BFTD_Blank::note_going_live('publish', 'draft', $post(1, 'bftd_session'));
check(array(array('ID' => 1, 'post_status' => 'draft')) === $run(1, $post(1, 'bftd_session'), array()), 'while anything being published is judged, however it is published');
$run(20, $post(20, 'bftd_assessment'), array('action' => 'inline-save'));
check(array() === BFTD_MetaBoxes::$calls && array(array('ID' => 20, 'post_status' => 'draft')) === $GLOBALS['UPDATES'], 'a diagnostic gets the blank check only');
check(false !== strpos(file_get_contents(BFTD_PATH . 'includes/class-bftd-sessions.php'), "BFTD_Blank::hold( \$sid, \$as_published )"), 'and Publish on the sessions screen checks first');
check(false !== strpos(file_get_contents(BFTD_PATH . 'includes/class-bftd-metaboxes.php'), "'blank' === \$what"), 'the edit screen says why');
check(false !== strpos(file_get_contents(BFTD_PATH . 'bf-tutoring-dashboard.php'), "'blank'") && false !== strpos(file_get_contents(BFTD_PATH . 'bf-tutoring-dashboard.php'), 'BFTD_Blank::init();'), 'and it is loaded');

echo $fail ? "\n$fail failure(s)\n" : "\nAll checks passed.\n";
exit($fail ? 1 : 0);
