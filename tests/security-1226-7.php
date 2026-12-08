<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * The 1.226.7 security pass: the pieces that are plain functions, run with
 * made-up accounts and records. The rest is covered where it lives
 * (autosave, schedule, invoices, view-as, crm, ghl-twoway, demo-sample).
 */
require __DIR__ . '/wp-stubs.php';
define('BFTD_PATH', dirname(__DIR__) . '/');

// Who is who: id => roles, and what each role can do.
$GLOBALS['ROLES'] = array(
  1 => array('administrator'), 2 => array('bftd_senior_manager'), 3 => array('bftd_tutor_manager'), 4 => array('bftd_tutor'),
  5 => array('bftd_client'), 6 => array('editor'), 7 => array(), 8 => array('bftd_tutor', 'editor'), 9 => array('bftd_client', 'shop_admin'),
);
$GLOBALS['CAPS'] = array(
  'administrator' => array('manage_options', 'unfiltered_html', 'edit_users', 'promote_users', 'activate_plugins', 'edit_theme_options'),
  'editor' => array('unfiltered_html'), 'bftd_senior_manager' => array('edit_users', 'promote_users'), 'bftd_tutor_manager' => array('edit_users', 'promote_users'),
  'shop_admin' => array('edit_users'),
);
$GLOBALS['CUR'] = 3;
function get_userdata($id) { if (is_object($id)) return $id; if (!isset($GLOBALS['ROLES'][$id])) return false; $u = new stdClass; $u->ID = $id; $u->roles = $GLOBALS['ROLES'][$id]; $u->display_name = 'User ' . $id; $u->user_email = "u$id@example.test"; return $u; }
function user_can($u, $cap) { $id = is_object($u) ? $u->ID : (int) $u; foreach ((array) ($GLOBALS['ROLES'][$id] ?? array()) as $r) if (in_array($cap, $GLOBALS['CAPS'][$r] ?? array(), true)) return true; return false; }
function get_current_user_id() { return $GLOBALS['CUR']; }
function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
function wp_kses_allowed_html($c) { return array('p' => array(), 'a' => array('href' => true), 'img' => array('src' => true), 'strong' => array()); }
function wp_kses($s, $allowed) { return preg_replace_callback('#</?([a-z]+)[^>]*>#i', function ($m) use ($allowed) { return isset($allowed[strtolower($m[1])]) ? $m[0] : ''; }, $s); }
function wpautop($s) { return '<p>' . $s . '</p>'; }
function sanitize_email($e) { $e = trim((string) $e); return preg_match('/^[^@\s<>]+@[^@\s<>]+$/', $e) ? $e : ''; }

require BFTD_PATH . 'includes/class-bftd-roles.php';
require BFTD_PATH . 'includes/class-bftd-emails.php';
require BFTD_PATH . 'includes/class-bftd-school-billing.php';
require BFTD_PATH . 'includes/class-bftd-ghl.php';
require BFTD_PATH . 'includes/class-bftd-threads.php';

$fail = 0;
function check($ok, $msg) { global $fail; if ($ok) echo "  ok  $msg\n"; else { echo "FAIL  $msg\n"; $fail++; } }

echo "Who a manager may act on (BF-A-02):\n";
$m = function ($target) { return in_array('do_not_allow', BFTD_Roles::protect_admin_accounts(array('edit_users'), 'edit_user', 3, array($target)), true) ? 'no' : 'yes'; };
check('yes' === $m(4) && 'yes' === $m(5), 'a tutor manager still edits a tutor and a client');
check('no' === $m(6), 'but not an Editor, which ranked below everyone and can put script on any page');
check('no' === $m(7), 'nor an account with no role of ours');
check('no' === $m(8), 'nor a tutor who is also an Editor');
check('no' === $m(9), 'nor a client who can manage users through another role');
check('no' === $m(2) && 'no' === $m(1), 'nor anyone at or above their own rank, as before');
$GLOBALS['CUR'] = 1;
check(!in_array('do_not_allow', BFTD_Roles::protect_admin_accounts(array(), 'edit_user', 1, array(6)), true), 'an administrator is untouched');
$GLOBALS['CUR'] = 3;

echo "\nNames from GoHighLevel are text (BF-C-02):\n";
$c = BFTD_GHL::shape_contact('C1', array('firstName' => '<img src=x onerror=alert(1)>Pat', 'lastName' => 'Parent<script>', 'email' => ' Pat@Example.TEST ', 'phone' => '<b>555</b>'));
check(false === strpos($c['name'] . $c['first'] . $c['last'] . $c['phone'], '<'), 'no markup survives in a contact\'s name or phone, got ' . json_encode($c));
check('pat@example.test' === $c['email'], 'and the email is an email');
$u = BFTD_GHL::shape_user('U1', array('name' => '<svg onload=x>Tutor'), 'owner');
check(false === strpos($u['name'], '<'), 'nor in a GoHighLevel user\'s');
$bad = array();
foreach (array('settings', 'calendars') as $f) {
  foreach (explode("
", file_get_contents(BFTD_PATH . "includes/class-bftd-$f.php")) as $line) {
    if (false !== strpos($line, 'add_settings_error') && false !== strpos($line, "implode( '; '") && false === strpos($line, 'esc_html(')) $bad[] = trim($line);
  }
}
check(!$bad, 'and every settings notice built from names is escaped first' . ($bad ? ': ' . implode(' | ', $bad) : ''));

echo "\nA typed email (BF-A-03):\n";
list($msg, $plain) = BFTD_Emails::shield_raw("See https://evil.example/login and https://example.test/portal/ %%BFTD_BTN:eA==:eA==%%");
check(false === strpos($msg, 'evil.example') && in_array('https://evil.example/login', $plain, true), 'a link to another site stays words, not one of our buttons');
check(false !== strpos($msg, 'https://example.test/portal/'), 'a link to the portal still becomes its button');
check(false === strpos($msg, '%%BFTD_BTN'), 'and nobody can type a button of their own');

echo "\nSpreadsheet cells (BF-B-10):\n";
foreach (array('=1+1', '+cmd|x', '@SUM(A1)', "\t=x", '|cmd', ' =x', "\r=x") as $v) {
  check("'" === substr(BFTD_School_Billing::csv_cell($v), 0, 1), 'quoted: ' . json_encode($v));
}
check('-12.50' === BFTD_School_Billing::csv_cell('-12.50') && 'Smith' === BFTD_School_Billing::csv_cell('Smith'), 'a negative amount stays a number, a name stays a name');

echo "\nMessages (BF-A-10):\n";
check(false === strpos(BFTD_Threads::clean('<p>Hi</p><img src="https://tracker.example/p.gif">'), '<img'), 'a picture tag is taken out of a message');
check(false === strpos(BFTD_Threads::message_html('Old <img src="https://tracker.example/p.gif"> one'), '<img'), 'and out of one stored before, as it is drawn');
check(false !== strpos(BFTD_Threads::message_html('<a href="https://example.test">x</a>'), '<a href'), 'links stay');

echo $fail ? "\n$fail failure(s)\n" : "\nAll checks passed.\n";
exit($fail ? 1 : 0);
