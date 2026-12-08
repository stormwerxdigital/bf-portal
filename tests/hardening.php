<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * The 1.226.9 pass against scripts: one message for every failed sign in,
 * limits on guesses and on reset emails, failed sign ins grouped in the log,
 * XML-RPC and pingbacks off, comments closed, the portal page's headers, the
 * policy guide wording, and what deleting the plugin always removes.
 * A made-up options table and log stand in for the database.
 */

// Filters a test can set: tag => function ( $value, ...$args ).
$GLOBALS['FILTERS'] = array();
function apply_filters( $tag, $value, ...$args ) { return isset( $GLOBALS['FILTERS'][ $tag ] ) ? $GLOBALS['FILTERS'][ $tag ]( $value, ...$args ) : $value; }
$GLOBALS['DID'] = array();
function did_action( $a ) { return ! empty( $GLOBALS['DID'][ $a ] ); }
function wp_unslash( $s ) { return $s; }
function remove_action() { $GLOBALS['REMOVED'][] = func_get_args(); }
class WP_Error {
	public $errors = array();
	public function __construct( $code = '', $message = '' ) { if ( $code ) $this->errors[ $code ][] = $message; }
	public function get_error_codes() { return array_keys( $this->errors ); }
	public function get_error_code() { $c = $this->get_error_codes(); return $c ? $c[0] : ''; }
	public function get_error_message() { $c = $this->get_error_code(); return $c ? $this->errors[ $c ][0] : ''; }
	public function add( $code, $m ) { $this->errors[ $code ][] = $m; }
}
class Redirected extends Exception {}
function wp_safe_redirect( $to ) { throw new Redirected( $to ); }

// Accounts: 7 is pat (pat@example.test).
function get_user_by( $field, $v ) {
	$v = strtolower( (string) $v );
	if ( ( 'login' === $field && 'pat' === $v ) || ( 'email' === $field && 'pat@example.test' === $v ) ) return (object) array( 'ID' => 7, 'display_name' => 'Pat' );
	return false;
}
function get_userdata( $id ) { return 7 === (int) $id ? (object) array( 'ID' => 7, 'display_name' => 'Pat' ) : false; }
function get_current_user_id() { return 0; }

/* A made-up database: the options table and the activity log. */
class FakeDB {
	public $options = 'wp_options';
	public $prefix  = 'wp_';
	public $opt = array();
	public $log = array();
	public $writes = 0;
	public $insert_id = 0;
	public $queries = array();
	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	public function prepare( $q, ...$a ) {
		if ( isset( $a[0] ) && is_array( $a[0] ) ) $a = $a[0];
		$i = 0;
		return preg_replace_callback( '/%[sd]/', function ( $m ) use ( $a, &$i ) { $v = $a[ $i++ ]; return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'"; }, $q );
	}
	public function query( $q ) {
		$this->queries[] = $q;
		if ( preg_match( "/^INSERT INTO wp_options .* VALUES \\( '([^']+)', '1', 'off' \\) ON DUPLICATE KEY UPDATE/s", $q, $m ) ) {
			$this->writes++;
			$this->opt[ $m[1] ] = isset( $this->opt[ $m[1] ] ) ? $this->opt[ $m[1] ] + 1 : 1;
			return 1;
		}
		if ( preg_match( '/^DELETE FROM wp_options WHERE option_name IN \( (.*) \)$/s', $q, $m ) ) {
			preg_match_all( "/'([^']+)'/", $m[1], $names );
			foreach ( $names[1] as $n ) unset( $this->opt[ $n ] );
			return count( $names[1] );
		}
		if ( preg_match( "/^UPDATE wp_bftd_activity_log SET summary = '([^']*)' WHERE event_type = 'login_failed' AND (actor_id = (\\d+)|actor_id IS NULL AND 0 = 0)/", $q, $m ) ) {
			$actor = isset( $m[3] ) && '' !== $m[3] ? (int) $m[3] : 0;
			for ( $k = count( $this->log ) - 1; $k >= 0; $k-- ) {
				if ( 'login_failed' === $this->log[ $k ]['event'] && $actor === $this->log[ $k ]['actor'] ) { $this->log[ $k ]['summary'] = stripslashes( $m[1] ); return 1; }
			}
			return 0;
		}
		return 0;
	}
	public function get_var( $q ) {
		if ( preg_match( "/SELECT option_value FROM wp_options WHERE option_name = '([^']+)'/", $q, $m ) ) return $this->opt[ $m[1] ] ?? null;
		return null;
	}
	public function get_col( $q ) {
		if ( preg_match( "/option_name LIKE 'bftd\\\\\\\\_rl\\\\\\\\_%' AND option_name > '([^']*)'/", $q, $m ) || preg_match( "/option_name LIKE '[^']*' AND option_name > '([^']*)'/", $q, $m ) ) {
			$names = array_keys( $this->opt );
			sort( $names );
			return array_values( array_filter( $names, function ( $n ) use ( $m ) { return 0 === strpos( $n, 'bftd_rl_' ) && strcmp( $n, $m[1] ) > 0; } ) );
		}
		return array();
	}
}
$GLOBALS['wpdb'] = new FakeDB();

class BFTD_Audit {
	public static function table_name() { return 'wp_bftd_activity_log'; }
	public static function log( $event, $args ) {
		$GLOBALS['wpdb']->log[] = array( 'event' => $event, 'actor' => (int) $args['actor_id'], 'summary' => $args['summary'] );
		return count( $GLOBALS['wpdb']->log );
	}
}
class BFTD_Dashboard { public static $portal = true; public static function is_portal_page() { return self::$portal; } }

require __DIR__ . '/wp-stubs.php';
if ( ! defined( 'HOUR_IN_SECONDS' ) ) define( 'HOUR_IN_SECONDS', 3600 );
require dirname( __DIR__ ) . '/includes/class-bftd-hardening.php';
require dirname( __DIR__ ) . '/includes/class-bftd-access-log.php';
require dirname( __DIR__ ) . '/includes/class-bftd-privacy-tools.php';

$fail = 0;
function check( $ok, $msg ) { global $fail; echo ( $ok ? '  ok ' : 'FAIL' ) . "  $msg\n"; if ( ! $ok ) $fail++; }
function reset_db() { $GLOBALS['wpdb'] = new FakeDB(); }
$_SERVER['REMOTE_ADDR'] = '203.0.113.5';

echo "One message for every wrong sign in:\n";
$wrong_name = BFTD_Hardening::authenticate( new WP_Error( 'invalid_username', 'Unknown username. Check again or try your email address.' ), 'nobody', 'x' );
$wrong_mail = BFTD_Hardening::authenticate( new WP_Error( 'invalid_email', 'Unknown email address.' ), 'nobody@example.test', 'x' );
$wrong_pass = BFTD_Hardening::authenticate( new WP_Error( 'incorrect_password', 'The password you entered for the username pat is incorrect.' ), 'pat', 'x' );
check( $wrong_name->get_error_message() === $wrong_pass->get_error_message() && $wrong_mail->get_error_message() === $wrong_pass->get_error_message(), 'an unknown name, an unknown email and a wrong password read the same' );
check( $wrong_name->get_error_code() === $wrong_pass->get_error_code(), 'and carry the same code' );
check( false === stripos( $wrong_pass->get_error_message(), 'pat' ), 'the account name is not repeated back' );
$empty = new WP_Error( 'empty_password', 'The password field is empty.' );
check( $empty === BFTD_Hardening::authenticate( $empty, 'pat', '' ), 'an empty field still says so' );
$off = new WP_Error( 'bftd_access_off', 'This account is switched off.' );
check( $off === BFTD_Hardening::authenticate( $off, 'pat', 'x' ), 'another plugin\'s own message is left alone' );
$user = (object) array( 'ID' => 7 );
check( $user === BFTD_Hardening::authenticate( $user, 'pat', 'right' ), 'the right password signs in' );
check( null === BFTD_Hardening::authenticate( null, '', '' ), 'a blank form is left to WordPress' );

echo "\nFive wrong tries on one account:\n";
reset_db();
for ( $i = 0; $i < 4; $i++ ) BFTD_Hardening::count_failure( 'pat' );
check( $user === BFTD_Hardening::authenticate( $user, 'pat', 'right' ), 'after four, the right password still works' );
BFTD_Hardening::count_failure( 'PAT@example.test' );
check( BFTD_Hardening::throttled( 'pat' ), 'the fifth, typed as the email, counts against the same account' );
$r = BFTD_Hardening::authenticate( $user, 'pat', 'right' );
check( is_wp_error( $r ) && $r->get_error_message() === $wrong_pass->get_error_message(), 'then even the right password is refused, with the same message' );
check( ! BFTD_Hardening::throttled( 'someone-else' ), 'another account is not affected' );
for ( $i = 0; $i < 5; $i++ ) BFTD_Hardening::count_failure( 'ghost' );
check( BFTD_Hardening::throttled( 'ghost' ), 'a name with no account is limited the same way, so the limit says nothing about who has one' );

echo "\nTwenty from one address:\n";
reset_db();
for ( $i = 0; $i < 20; $i++ ) BFTD_Hardening::count_failure( 'name' . $i );
check( BFTD_Hardening::throttled( 'pat' ), 'after twenty wrong tries at different names, the address is refused for any account' );
$rows = count( $GLOBALS['wpdb']->opt );
for ( $i = 20; $i < 120; $i++ ) BFTD_Hardening::count_failure( 'name' . $i );
check( count( $GLOBALS['wpdb']->opt ) === $rows, 'and its later made-up names add no rows (' . count( $GLOBALS['wpdb']->opt ) . ')' );
$_SERVER['REMOTE_ADDR'] = '198.51.100.9';
check( ! BFTD_Hardening::throttled( 'pat' ), 'another address is not affected' );
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:aaaa::1';
$a = BFTD_Hardening::ip();
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:bbbb::9';
check( $a === BFTD_Hardening::ip() && '2001:db8:1:2::/64' === $a, 'IPv6 addresses count by their /64, got ' . $a );
$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
$GLOBALS['FILTERS']['bftd_login_ip_tries'] = function () { return 500; };
check( ! BFTD_Hardening::throttled( 'pat' ), 'the limit is a filter' );
unset( $GLOBALS['FILTERS']['bftd_login_ip_tries'] );

echo "\nCounters:\n";
reset_db();
check( 1 === BFTD_Hardening::hit( 'k', 900 ) && 2 === BFTD_Hardening::hit( 'k', 900 ) && 2 === BFTD_Hardening::count( 'k', 900 ), 'counted in one statement and read back' );
check( 0 === BFTD_Hardening::count( 'k', 3600 ), 'a different window is a different counter' );
check( false !== strpos( end( $GLOBALS['wpdb']->queries ), 'ON DUPLICATE KEY UPDATE option_value = option_value + 1' ), 'the write is one INSERT ... ON DUPLICATE KEY UPDATE, so requests at the same moment cannot all read the same count' );
$GLOBALS['wpdb']->opt['bftd_rl_900_1_abc'] = 3;                                        // long closed
$GLOBALS['wpdb']->opt[ 'bftd_rl_900_' . floor( time() / 900 ) . '_def' ] = 3;          // open now
$gone = BFTD_Hardening::prune();
check( ! isset( $GLOBALS['wpdb']->opt['bftd_rl_900_1_abc'] ) && isset( $GLOBALS['wpdb']->opt[ 'bftd_rl_900_' . floor( time() / 900 ) . '_def' ] ), 'pruning removes closed windows only (' . $gone . ' removed)' );

echo "\nLost password:\n";
reset_db();
$_POST = array( 'user_login' => 'nobody@example.test' );
$try = function ( $user_data, $errors = null ) {
	try { BFTD_Hardening::lost_password( $errors ?: new WP_Error(), $user_data ); return 'email'; }
	catch ( Redirected $e ) { return $e->getMessage(); }
};
$pat = get_user_by( 'login', 'pat' );
check( 'email' === $try( false ), 'outside the lost password form (an administrator sending a link) nothing changes' );
$GLOBALS['DID']['login_form_lostpassword'] = 1;
check( 'wp-login.php?checkemail=confirm' === $try( false, new WP_Error( 'invalid_email', 'There is no account with that username or email address.' ) ), 'an address with no account gets the "check your email" screen, not "no account"' );
check( 'wp-login.php?checkemail=confirm' === $try( false ), 'so does a username with no account' );
check( 'email' === $try( false, new WP_Error( 'empty_username', 'Please enter a username or email address.' ) ), 'an empty field is still an error' );
$sent = 0;
for ( $i = 0; $i < 5; $i++ ) if ( 'email' === $try( $pat ) ) $sent++;
check( 3 === $sent, 'a real account gets three emails a day, then the same screen and no email (sent ' . $sent . ')' );
$_REQUEST['redirect_to'] = 'https://example.test/portal/';
check( 'https://example.test/portal/' === $try( $pat ), 'where the form said to go next is kept, as WordPress does' );
unset( $_REQUEST['redirect_to'] );
reset_db();
$GLOBALS['FILTERS']['bftd_reset_account_limit'] = function () { return 1000; };
$sent = 0;
for ( $i = 0; $i < 15; $i++ ) if ( 'email' === $try( $pat ) ) $sent++;
check( 10 === $sent, 'one address gets ten an hour (sent ' . $sent . ')' );
unset( $GLOBALS['FILTERS']['bftd_reset_account_limit'] );
reset_db();
for ( $i = 0; $i < 9; $i++ ) $try( false );
check( 1 === count( $GLOBALS['wpdb']->opt ), 'made-up addresses add no rows of their own' );

echo "\nFailed sign ins in the activity log:\n";
reset_db();
class_exists( 'BFTD_Time' ) || require dirname( __DIR__ ) . '/includes/class-bftd-time.php';
for ( $i = 0; $i < 30; $i++ ) BFTD_Access_Log::record_failure( 'pat' );
$mine = array_filter( $GLOBALS['wpdb']->log, function ( $r ) { return 7 === $r['actor']; } );
check( 1 === count( $mine ), 'thirty wrong tries in ten minutes are one row, not thirty (' . count( $mine ) . ')' );
$row = reset( $mine );
check( false !== strpos( $row['summary'], '30 sign in attempts' ), 'and the row says how many: ' . $row['summary'] );
for ( $i = 0; $i < 50; $i++ ) BFTD_Access_Log::record_failure( 'random' . $i . '@example.test' );
$anon = array_filter( $GLOBALS['wpdb']->log, function ( $r ) { return 0 === $r['actor']; } );
check( 1 === count( $anon ), 'fifty made-up addresses are one row too (' . count( $anon ) . ')' );
check( 2 === count( $GLOBALS['wpdb']->log ), 'two rows in all' );

echo "\nXML-RPC and pingbacks:\n";
$methods = array( 'wp.getUsersBlogs' => 1, 'system.multicall' => 1, 'pingback.ping' => 1, 'pingback.extensions.getPingbacks' => 1, 'demo.sayHello' => 1 );
check( array() === BFTD_Hardening::xmlrpc_methods( $methods ) && false === BFTD_Hardening::xmlrpc_enabled( true ), 'off: no methods at all, multicall included' );
$GLOBALS['FILTERS']['bftd_xmlrpc_enabled'] = function () { return true; };
$on = BFTD_Hardening::xmlrpc_methods( $methods );
check( isset( $on['wp.getUsersBlogs'] ) && ! isset( $on['pingback.ping'] ) && ! isset( $on['pingback.extensions.getPingbacks'] ) && true === BFTD_Hardening::xmlrpc_enabled( true ), 'turned back on by the filter: everything but pingbacks' );
unset( $GLOBALS['FILTERS']['bftd_xmlrpc_enabled'] );
check( array( 'Content-Type' => 'text/html' ) === BFTD_Hardening::no_pingback_header( array( 'Content-Type' => 'text/html', 'X-Pingback' => 'https://example.test/xmlrpc.php' ) ), 'no X-Pingback header' );

echo "\nComments and pings:\n";
check( false === BFTD_Hardening::comments_open( true, 12 ) && false === BFTD_Hardening::pings_open( true, 12 ), 'closed on a post that was open' );
$GLOBALS['FILTERS']['bftd_allow_comments'] = function ( $v, $id ) { return 12 === $id; };
check( true === BFTD_Hardening::comments_open( true, 12 ) && false === BFTD_Hardening::comments_open( true, 13 ), 'the filter opens a chosen post again' );
check( false === BFTD_Hardening::comments_open( false, 12 ), 'but never opens one its own setting closed' );
unset( $GLOBALS['FILTERS']['bftd_allow_comments'] );
$threads = file_get_contents( dirname( __DIR__ ) . '/includes/class-bftd-threads.php' );
check( false !== strpos( $threads, 'wp_insert_comment(' ) && false === strpos( $threads, 'wp_handle_comment_submission' ), 'portal conversations are written directly, so closing comments does not touch them' );

echo "\nThe portal page:\n";
$h = BFTD_Hardening::portal_header_list( true );
check( 'SAMEORIGIN' === $h['X-Frame-Options'] && "frame-ancestors 'self'" === $h['Content-Security-Policy'], 'not framed by another site' );
check( 'strict-origin-when-cross-origin' === $h['Referrer-Policy'] && 'nosniff' === $h['X-Content-Type-Options'], 'referrer policy and nosniff' );
$src = file_get_contents( dirname( __DIR__ ) . '/includes/class-bftd-hardening.php' );
check( (bool) preg_match( '/if \( \$signed_in \) nocache_headers\(\);/', $src ), 'never cached for a signed-in account' );

echo "\nPolicy guide:\n";
$t = BFTD_Privacy_Tools::policy_text();
foreach ( array( 'children', 'two years', '180 days', '30 days', 'GoHighLevel', 'family account sees only' ) as $needle ) {
	check( false !== strpos( $t, $needle ), 'says: ' . $needle );
}

echo "\nDeleting the plugin:\n";
$php = escapeshellarg( PHP_BINARY );
foreach ( array( 'keep' => false, 'wipe' => true, 'network' => false ) as $mode => $wipe ) {
	$out = json_decode( (string) shell_exec( $php . ' ' . escapeshellarg( __DIR__ . '/hardening-uninstall.inc' ) . ' ' . $mode ), true );
	if ( ! is_array( $out ) ) { check( false, $mode . ': the uninstall run did not finish' ); continue; }
	check( array( 'bftd_crm_key', 'bftd_crm_key_hash', 'bftd_crm_key_hint', 'bftd_crm_ips' ) === array_values( array_unique( array_intersect( $out['deleted'], array( 'bftd_crm_key', 'bftd_crm_key_hash', 'bftd_crm_key_hint', 'bftd_crm_ips' ) ) ) ), $mode . ': the CRM key, hash, hint and addresses always go' );
	check( $out['rl'] && $out['cron'] >= 4 * $out['sites'], $mode . ': counters, caches and every scheduled job always go (' . $out['sites'] . ' site(s))' );
	check( $wipe === $out['content'], $mode . ': records and the log only with the box ticked' );
}

echo $fail ? "\n$fail failed\n" : "\nall passed\n";
exit( $fail ? 1 : 0 );
