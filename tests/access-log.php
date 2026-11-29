<?php
/*
 * Last Login on the Users screen (Karl, 1.223.2: "I am logged in as admin,
 * why is my last login showing months ago? I login almost every day"). It
 * counted only sign ins through the form. Now any sign in that sets the
 * sign-in cookie counts, once, and the column says when the account was last
 * active. Made-up accounts only.
 */
$UMETA = array(); $NOW_USER = 0; $NOW = 2000000000;
require __DIR__ . '/wp-stubs.php';
function get_user_meta($id, $k, $s = false) { return $GLOBALS['UMETA'][$id][$k] ?? ''; }
function update_user_meta($id, $k, $v) { $GLOBALS['UMETA'][$id][$k] = $v; return true; }
function get_current_user_id() { return $GLOBALS['NOW_USER']; }
function get_userdata($id) { return $id ? (object) array('ID' => $id, 'user_login' => 'user' . $id) : false; }
if (!function_exists('human_time_diff')) { function human_time_diff($a, $b) { $m = (int) round(abs($b - $a) / 60); return $m < 60 ? "$m mins" : round($m / 60) . ' hours'; } }
if (!function_exists('number_format_i18n')) { function number_format_i18n($n) { return number_format((float) $n); } }
if (!class_exists('BFTD_Time')) require dirname(__DIR__) . '/includes/class-bftd-time.php';
class BFTD_Roles { public static function role_name($id) { return 'Administrator'; } }
require dirname(__DIR__) . '/includes/class-bftd-access-log.php';

$fail = 0;
function check($ok, $msg) { global $fail; echo ($ok ? '  ok ' : 'FAIL') . "  $msg\n"; if (!$ok) $fail++; }
$L = BFTD_Access_Log::LAST_LOGIN; $C = BFTD_Access_Log::LOGIN_COUNT; $S = BFTD_Access_Log::LAST_SEEN;
$src = file_get_contents(dirname(__DIR__) . '/includes/class-bftd-access-log.php');

echo "Signing in:\n";
check(false !== strpos($src, "add_action( 'set_logged_in_cookie', array( __CLASS__, 'record_cookie' ), 10, 4 );"), 'a sign in is counted when the sign-in cookie is set, whatever the route');
$GLOBALS['UMETA'][7] = array($L => time() - 80 * 86400);   // backfilled months ago, never a real sign in
BFTD_Access_Log::record_cookie('c', 0, 0, 7);
check(time() - (int) get_user_meta(7, $L, true) < 5 && 1 === (int) get_user_meta(7, $C, true), 'a one-click sign in (cookie only) updates Last Login and counts once');
BFTD_Access_Log::record_login('user7', get_userdata(7));
check(1 === (int) get_user_meta(7, $C, true), 'the form saying it signed in straight after is the same sign in, not a second');
$GLOBALS['UMETA'][7][$L] = time() - 3600;
BFTD_Access_Log::record_login('user7', get_userdata(7));
check(2 === (int) get_user_meta(7, $C, true), 'a later sign in counts');

echo "\nLast active:\n";
$GLOBALS['NOW_USER'] = 9; $GLOBALS['UMETA'][9] = array($L => time() - 80 * 86400, $C => 3);
BFTD_Access_Log::record_seen();
$first = (int) get_user_meta(9, $S, true);
check(time() - $first < 5, 'loading a page while signed in records when the account was active');
$GLOBALS['UMETA'][9][$S] = time() - 300;
BFTD_Access_Log::record_seen();
check(time() - 300 === (int) get_user_meta(9, $S, true), 'but not again within 15 minutes');
$GLOBALS['NOW_USER'] = 0; BFTD_Access_Log::record_seen();
check(!isset($GLOBALS['UMETA'][0]), 'nothing for somebody signed out');

echo "\nThe Users column:\n";
$GLOBALS['UMETA'][9][$S] = time() - 2 * 3600;
$col = BFTD_Access_Log::render_column('', 'bftd_last_login', 9);
check(false !== strpos($col, '3 sign ins') && 1 === preg_match('#<br><span[^>]*>Last active [^<]+ ago</span>#', $col), 'shows the last sign in and, under it, when the account was last active, got ' . strip_tags($col));
$GLOBALS['UMETA'][10] = array($L => time() - 600, $C => 1, $S => time() - 600);
check(false === strpos(BFTD_Access_Log::render_column('', 'bftd_last_login', 10), 'Last active'), 'no second line when last active is the sign in itself');

echo $fail ? "\n$fail failure(s)\n" : "\nAll checks passed.\n";
exit($fail ? 1 : 0);
