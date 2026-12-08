<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The front door against scripts (1.226.9).
 *
 *   - Signing in said "unknown username" for a name that did not exist and
 *     "incorrect password" for one that did, so a script could list every
 *     family's address. It now says one thing for both.
 *   - Nothing limited guesses. Five wrong tries on one account, or twenty
 *     from one address, in a quarter of an hour and sign in is refused with
 *     the same message until the quarter is up.
 *   - Lost password said whether an address had an account and would mail a
 *     family as often as a script asked. It now always answers "check your
 *     email", and sends at most three a day per account, ten an hour per address.
 *   - XML-RPC is off (nothing here uses it; it is a second, unthrottled
 *     password form), and pingbacks are gone.
 *   - Comments and pings are closed on everything. The portal's
 *     conversations are written directly, not through the comment form.
 *   - The portal page cannot be framed by another site, is never cached for
 *     a signed-in family, and does not send its address on as a referrer.
 *
 * Each has a filter to turn it back on or adjust it.
 */
class BFTD_Hardening {

	/** One message for every failed sign in, whatever went wrong. */
	const LOGIN_FAILED = 'The email address or password is not right, or there have been too many tries. Wait a few minutes and try again, or reset your password.';

	/** Login: wrong tries per account and per address in WINDOW seconds. */
	const ACCOUNT_TRIES = 5;
	const IP_TRIES      = 20;
	const WINDOW        = 900;

	/** Lost password: requests per account per day, per address per hour. */
	const RESET_ACCOUNT = 3;
	const RESET_IP      = 10;

	/** Counter rows in the options table; uninstall.php removes them with the rest. */
	const PREFIX = 'bftd_rl_';

	public static function init() {
		// After every core check (priority 20) has had its say.
		add_filter( 'authenticate', array( __CLASS__, 'authenticate' ), 99, 3 );
		add_action( 'wp_login_failed', array( __CLASS__, 'count_failure' ), 5 );
		add_action( 'lostpassword_post', array( __CLASS__, 'lost_password' ), 99, 2 );

		add_action( 'init', array( __CLASS__, 'refuse_xmlrpc' ), 1 );
		add_filter( 'xmlrpc_enabled', array( __CLASS__, 'xmlrpc_enabled' ) );
		add_filter( 'xmlrpc_methods', array( __CLASS__, 'xmlrpc_methods' ), 999 );
		add_filter( 'wp_headers', array( __CLASS__, 'no_pingback_header' ) );
		add_action( 'wp_head', array( __CLASS__, 'no_rsd_link' ), 0 );

		add_filter( 'comments_open', array( __CLASS__, 'comments_open' ), 99, 2 );
		add_filter( 'pings_open', array( __CLASS__, 'pings_open' ), 99, 2 );

		add_action( 'template_redirect', array( __CLASS__, 'portal_headers' ), 0 );
	}

	/* ------------------------------------------------------------------ */
	/* Counters                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Count one use of $key in the current $window-second window and return
	 * the new count. One INSERT ... ON DUPLICATE KEY UPDATE, so requests sent
	 * together cannot all read the same number the way a transient's
	 * read-then-write can. The window is in the row's name, so an old window
	 * is simply never read again and the daily purge removes it.
	 */
	public static function hit( $key, $window ) {
		global $wpdb;
		$name = self::row( $key, $window );
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, '1', 'off' ) ON DUPLICATE KEY UPDATE option_value = option_value + 1",
			$name
		) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	}

	/** The count so far in this window, without adding to it. */
	public static function count( $key, $window ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::row( $key, $window ) ) );
	}

	private static function row( $key, $window ) {
		$window = max( 60, (int) $window );
		return self::PREFIX . $window . '_' . (int) floor( time() / $window ) . '_' . md5( (string) $key );
	}

	/** Counter rows from windows that have closed. Run from the daily purge. */
	public static function prune( $now = null ) {
		global $wpdb;
		$now  = $now ? (int) $now : time();
		$gone = array();
		$like = $wpdb->esc_like( self::PREFIX ) . '%';
		$after = '';
		$total = 0;
		// Name order, 5000 at a time, so a day of a script's rows is cleared in one run.
		for ( $i = 0; $i < 50; $i++ ) {
			$names = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name > %s ORDER BY option_name LIMIT 5000", $like, $after ) );
			if ( ! $names ) break;
			$after = end( $names );
			$gone  = array();
			foreach ( $names as $name ) {
				if ( ! preg_match( '/^' . preg_quote( self::PREFIX, '/' ) . '(\d+)_(\d+)_/', $name, $m ) ) continue;
				if ( ( (int) $m[2] + 1 ) * (int) $m[1] <= $now ) $gone[] = $name;
			}
			foreach ( array_chunk( $gone, 500 ) as $chunk ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN ( " . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ' )', $chunk ) );
			}
			$total += count( $gone );
			if ( count( $names ) < 5000 ) break;
		}
		return $total;
	}

	/** The address asking. IPv6 by its /64, which one machine usually owns whole. */
	public static function ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
		if ( false !== strpos( $ip, ':' ) && false !== ( $bin = @inet_pton( $ip ) ) && 16 === strlen( $bin ) ) {
			return inet_ntop( substr( $bin, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
		}
		return $ip;
	}

	/**
	 * The account a typed name points at: its id when it is a real account
	 * (by username or email, so switching between them does not reset the
	 * count), else the name itself. Both are counted the same way, so the
	 * limit says nothing about whether the account exists.
	 */
	public static function account_key( $login ) {
		$login = strtolower( trim( (string) $login ) );
		$user  = false;
		if ( function_exists( 'get_user_by' ) && '' !== $login ) {
			$user = get_user_by( 'login', $login );
			if ( ! $user && false !== strpos( $login, '@' ) ) $user = get_user_by( 'email', $login );
		}
		return $user ? 'u' . (int) $user->ID : 'n' . $login;
	}

	/* ------------------------------------------------------------------ */
	/* Signing in                                                          */
	/* ------------------------------------------------------------------ */

	private static function limits() {
		return array(
			'account' => max( 1, (int) apply_filters( 'bftd_login_account_tries', self::ACCOUNT_TRIES ) ),
			'ip'      => max( 1, (int) apply_filters( 'bftd_login_ip_tries', self::IP_TRIES ) ),
			'window'  => max( 60, (int) apply_filters( 'bftd_login_window', self::WINDOW ) ),
		);
	}

	public static function throttled( $login ) {
		$l = self::limits();
		return self::count( 'login|a|' . self::account_key( $login ), $l['window'] ) >= $l['account']
			|| self::count( 'login|i|' . self::ip(), $l['window'] ) >= $l['ip'];
	}

	/**
	 * Over the limit: refused, right password or not. A wrong username, a
	 * wrong email and a wrong password: one message. Anything else WordPress
	 * or another plugin says (an empty field, a switched-off account) is left.
	 */
	public static function authenticate( $user, $username, $password ) {
		if ( '' === trim( (string) $username ) ) return $user;
		if ( self::throttled( $username ) ) {
			return new WP_Error( 'incorrect_password', __( self::LOGIN_FAILED, 'bftd' ) );
		}
		if ( is_wp_error( $user ) && array_intersect( $user->get_error_codes(), array( 'invalid_username', 'invalid_email', 'incorrect_password' ) ) ) {
			return new WP_Error( 'incorrect_password', __( self::LOGIN_FAILED, 'bftd' ) );
		}
		return $user;
	}

	/**
	 * Every failed sign in counts against the address and the account. An
	 * address already over its limit is refused whatever name it types, so
	 * its made-up names are not counted: one script cannot fill the table.
	 */
	public static function count_failure( $username ) {
		$l = self::limits();
		if ( self::hit( 'login|i|' . self::ip(), $l['window'] ) > $l['ip'] ) return;
		self::hit( 'login|a|' . self::account_key( $username ), $l['window'] );
	}

	/* ------------------------------------------------------------------ */
	/* Lost password                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * On the lost password form only (an administrator sending a reset link
	 * from Users is not limited): no account, or too many requests, gets
	 * exactly what a sent email gets, the "check your email" screen, and no
	 * email. An empty field is still an error.
	 */
	public static function lost_password( $errors, $user_data ) {
		if ( ! did_action( 'login_form_lostpassword' ) && ! did_action( 'login_form_retrievepassword' ) ) return;
		if ( is_wp_error( $errors ) && in_array( 'empty_username', $errors->get_error_codes(), true ) ) return;

		// An SSO-only account is answered exactly as an unknown one (1.227.4):
		// the same screen, nothing sent, and no count kept under its name.
		if ( $user_data && class_exists( 'BFTD_Two_Factor' ) && BFTD_Two_Factor::sso_only( $user_data ) ) $user_data = null;

		// Only a real account's count is kept: a made-up address gets no email
		// whatever happens, so counting it would only let a script fill the table.
		$over = self::hit( 'reset|i|' . self::ip(), HOUR_IN_SECONDS ) > (int) apply_filters( 'bftd_reset_ip_limit', self::RESET_IP );
		if ( $user_data && ! $over ) {
			$over = self::hit( 'reset|a|u' . (int) $user_data->ID, DAY_IN_SECONDS ) > (int) apply_filters( 'bftd_reset_account_limit', self::RESET_ACCOUNT );
		}
		if ( $user_data && ! $over ) return;   // a real account within its limit: WordPress sends the email

		// What wp-login.php does after sending one.
		$to = ! empty( $_REQUEST['redirect_to'] ) && is_string( $_REQUEST['redirect_to'] ) ? wp_unslash( $_REQUEST['redirect_to'] ) : 'wp-login.php?checkemail=confirm';
		wp_safe_redirect( $to );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* XML-RPC and pingbacks                                               */
	/* ------------------------------------------------------------------ */

	private static function xmlrpc_on() {
		return (bool) apply_filters( 'bftd_xmlrpc_enabled', false );
	}

	/**
	 * Refused outright while it is off. Emptying the method list still left
	 * system.multicall, which WordPress's XML-RPC server adds itself.
	 */
	public static function refuse_xmlrpc() {
		if ( ! defined( 'XMLRPC_REQUEST' ) || ! XMLRPC_REQUEST || self::xmlrpc_on() ) return;
		// Not wp_die: under XML-RPC it answers 200 with an empty body before the server exists.
		status_header( 403 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo 'XML-RPC is not available on this site.';
		exit;
	}

	public static function xmlrpc_enabled( $on ) {
		return self::xmlrpc_on() ? $on : false;
	}

	/** No methods at all while it is off (system.multicall included); never pingbacks. */
	public static function xmlrpc_methods( $methods ) {
		if ( ! self::xmlrpc_on() ) return array();
		unset( $methods['pingback.ping'], $methods['pingback.extensions.getPingbacks'] );
		return $methods;
	}

	public static function no_pingback_header( $headers ) {
		unset( $headers['X-Pingback'] );
		return $headers;
	}

	public static function no_rsd_link() {
		if ( ! self::xmlrpc_on() ) remove_action( 'wp_head', 'rsd_link' );
	}

	/* ------------------------------------------------------------------ */
	/* Comments and pings                                                  */
	/* ------------------------------------------------------------------ */

	/** Closed everywhere unless bftd_allow_comments says otherwise. Site options are not touched. */
	public static function comments_open( $open, $post_id = 0 ) {
		return $open && (bool) apply_filters( 'bftd_allow_comments', false, $post_id );
	}

	public static function pings_open( $open, $post_id = 0 ) {
		return $open && (bool) apply_filters( 'bftd_allow_pings', false, $post_id );
	}

	/* ------------------------------------------------------------------ */
	/* The portal page                                                     */
	/* ------------------------------------------------------------------ */

	/** The headers the portal page goes out with. */
	public static function portal_header_list( $signed_in ) {
		$h = array(
			'X-Frame-Options'         => 'SAMEORIGIN',
			'Content-Security-Policy' => "frame-ancestors 'self'",
			'Referrer-Policy'         => 'strict-origin-when-cross-origin',
			'X-Content-Type-Options'  => 'nosniff',
		);
		return (array) apply_filters( 'bftd_portal_headers', $h, $signed_in );
	}

	public static function portal_headers() {
		if ( headers_sent() || ! class_exists( 'BFTD_Dashboard' ) || ! BFTD_Dashboard::is_portal_page() ) return;
		$signed_in = is_user_logged_in();
		// A family's page must never be kept by a browser or a proxy for the next person.
		if ( $signed_in ) nocache_headers();
		foreach ( self::portal_header_list( $signed_in ) as $name => $value ) {
			header( $name . ': ' . $value );
		}
	}
}
