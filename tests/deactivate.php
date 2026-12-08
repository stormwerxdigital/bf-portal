<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * Turning an account off without deleting it (Karl, 1.225.0: "we need an easy
 * way to deactivate access for a user without deleting them"). Made-up
 * accounts only.
 */
$GLOBALS['UMETA'] = array(); $GLOBALS['AUDIT'] = array(); $GLOBALS['TRANS'] = array(); $GLOBALS['DESTROYED'] = array();
$GLOBALS['ME'] = 1; $GLOBALS['MANAGER'] = true; $GLOBALS['EDITABLE'] = array(7 => true, 8 => true);
require __DIR__ . '/wp-stubs.php';
function get_user_meta($u, $k, $s = false) { return $GLOBALS['UMETA'][$u][$k] ?? ($s ? '' : array()); }
function update_user_meta($u, $k, $v) { $GLOBALS['UMETA'][$u][$k] = $v; return true; }
function delete_user_meta($u, $k) { unset($GLOBALS['UMETA'][$u][$k]); return true; }
function get_transient($k) { return $GLOBALS['TRANS'][$k] ?? false; }
function set_transient($k, $v, $t = 0) { $GLOBALS['TRANS'][$k] = $v; return true; }
function delete_transient($k) { unset($GLOBALS['TRANS'][$k]); return true; }
function get_current_user_id() { return $GLOBALS['ME']; }
function current_user_can($cap, $id = 0) { return 'edit_user' === $cap ? !empty($GLOBALS['EDITABLE'][(int) $id]) : false; }
function wp_nonce_url($u, $a) { return $u . '&_wpnonce=x'; }
function is_admin() { return true; }
function is_email($e) { return (bool) filter_var($e, FILTER_VALIDATE_EMAIL); }
class WP_User { public $ID; public $display_name; public $user_email; public $roles = array(); function __construct($id, $n, $e) { $this->ID = $id; $this->display_name = $n; $this->user_email = $e; } }
$GLOBALS['USERS'] = array(1 => new WP_User(1, 'Manager Mo', 'mo@example.test'), 7 => new WP_User(7, 'Parent Pat', 'pat@example.test'), 8 => new WP_User(8, 'Tutor Tam', 'tam@example.test'));
function get_userdata($id) { return $GLOBALS['USERS'][(int) $id] ?? false; }
function get_user_by($f, $v) { foreach ($GLOBALS['USERS'] as $u) if ('email' === $f && $u->user_email === $v) return $u; return false; }
class WP_Session_Tokens { private $id; static function get_instance($id) { $t = new self; $t->id = $id; return $t; } function destroy_all() { $GLOBALS['DESTROYED'][] = $this->id; } }
class BFTD_Audit { public static function log($e, $a = array()) { $GLOBALS['AUDIT'][] = $e . ': ' . ($a['summary'] ?? ''); } }
class BFTD_Roles { public static function can_manage($u = null) { return !empty($GLOBALS['MANAGER']); } public static function is_staff($u = null) { return true; } }
if (!class_exists('BFTD_Time')) require dirname(__DIR__) . '/includes/class-bftd-time.php';
require dirname(__DIR__) . '/includes/class-bftd-deactivate.php';

$fail = 0;
function check($ok, $msg) { global $fail; if ($ok) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }
$D = 'BFTD_Deactivate';

echo "Turning access off:\n";
check($D::may_toggle(7), 'a manager may deactivate an account they can edit');
check(!$D::may_toggle(1), 'but never their own');
$GLOBALS['EDITABLE'][8] = false;
check(!$D::may_toggle(8), 'nor one they may not edit (at or above their rank)');
$GLOBALS['EDITABLE'][8] = true; $GLOBALS['MANAGER'] = false;
check(!$D::may_toggle(7), 'and a tutor may not deactivate anyone');
$GLOBALS['MANAGER'] = true;

check($D::deactivate(7) && $D::is_deactivated(7), 'deactivating marks the account');
check(array(7) === $GLOBALS['DESTROYED'], 'and signs them out everywhere at once');
check(1 === (int) $GLOBALS['UMETA'][7]['_bftd_deactivated_by'] && time() - $D::since(7) < 5, 'it keeps who did it and when');
check(false !== strpos(end($GLOBALS['AUDIT']), 'user_deactivated: Parent Pat was deactivated'), 'and says so in the activity log');
check(!$D::deactivate(7), 'deactivating twice does nothing');
check(isset($GLOBALS['USERS'][7]), 'nothing is deleted');

echo "\nA deactivated account cannot be used:\n";
$r = $D::refuse_sign_in($GLOBALS['USERS'][7]);
check($r instanceof WP_Error && false !== strpos($r->get_error_message(), 'deactivated'), 'signing in is refused, and says why');
check($GLOBALS['USERS'][8] === $D::refuse_sign_in($GLOBALS['USERS'][8]), 'anybody else signs in as normal');
check(0 === $D::refuse_session(7) && 8 === $D::refuse_session(8), 'a cookie or app password still held counts as nobody');
check($D::refuse_reset(true, 7) instanceof WP_Error && true === $D::refuse_reset(true, 8), 'a password reset is refused');
check($D::is_deactivated_email('pat@example.test') && !$D::is_deactivated_email('tam@example.test'), 'and their email address is known as deactivated');
$em = file_get_contents(dirname(__DIR__) . '/includes/class-bftd-emails.php');
check(false !== strpos($em, "BFTD_Deactivate::is_deactivated_email( \$context['to'] ) ) {\n\t\t\treturn 'The account is deactivated.';") && false !== strpos($em, "if ( class_exists( 'BFTD_Deactivate' ) && BFTD_Deactivate::is_deactivated_email( \$to_email ) ) return false;"), 'so the portal sends them no email, templated or by hand');

echo "\nThe Users list:\n";
ob_start(); $col = $D::render_column('', 'bftd_access', 7); ob_end_clean();
check(false !== strpos($col, 'Deactivated') && 'Active' === $D::render_column('', 'bftd_access', 8), 'an Access column says Active or Deactivated');
$a = $D::row_action(array(), $GLOBALS['USERS'][7]);
check(false !== strpos($a['bftd_toggle_access'], '>Reactivate<'), 'a deactivated account offers Reactivate');
$a = $D::row_action(array(), $GLOBALS['USERS'][8]);
check(false !== strpos($a['bftd_toggle_access'], '>Deactivate<') && false !== strpos($a['bftd_toggle_access'], 'confirm('), 'an active one offers Deactivate, with a confirmation');
check(array() === $D::row_action(array(), $GLOBALS['USERS'][1]), 'and your own row offers neither');
$b = $D::bulk_actions(array());
check(isset($b['bftd_deactivate'], $b['bftd_reactivate']), 'Deactivate and Reactivate are bulk actions');
$D::handle_bulk('/users.php', 'bftd_deactivate', array(1, 8));
check($D::is_deactivated(8) && !$D::is_deactivated(1), 'a bulk deactivate skips your own account');
check(false !== strpos($GLOBALS['TRANS']['bftd_access_flash_1'][1], '1 account deactivated. 1 left as it was'), 'and says what it did');

echo "\nTurning it back on:\n";
check($D::reactivate(7) && !$D::is_deactivated(7), 'reactivating gives the account back');
check($GLOBALS['USERS'][7] === $D::refuse_sign_in($GLOBALS['USERS'][7]) && 7 === $D::refuse_session(7), 'and they can sign in again');
check(false !== strpos(end($GLOBALS['AUDIT']), 'user_reactivated: Parent Pat was reactivated'), 'in the activity log too');

echo "\nWired up:\n";
$main = file_get_contents(dirname(__DIR__) . '/bf-tutoring-dashboard.php');
check(false !== strpos($main, "'deactivate',") && false !== strpos($main, 'BFTD_Deactivate::init();'), 'the plugin loads it');
$src = file_get_contents(dirname(__DIR__) . '/includes/class-bftd-deactivate.php');
check(false !== strpos($src, "add_filter( 'authenticate', array( __CLASS__, 'refuse_sign_in' ), 100, 1 );") && false !== strpos($src, "add_filter( 'determine_current_user', array( __CLASS__, 'refuse_session' ), 100 );") && false !== strpos($src, "add_filter( 'allow_password_reset', array( __CLASS__, 'refuse_reset' ), 10, 2 );"), 'on every route in: the sign-in form, an existing session, a password reset');

echo $fail ? "\n$fail failure(s)\n" : "\nAll checks passed.\n";
exit($fail ? 1 : 0);
