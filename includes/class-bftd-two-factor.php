<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Two-step sign-in, for everybody who signs in (1.227.0).
 *
 * A password alone no longer opens the portal or the dashboard.
 *
 *   - Families get a 6-digit code by email each time they sign in on a
 *     browser they have not said to trust. They set nothing up. They may
 *     switch to an authenticator app from the Setup screen of the portal.
 *   - Staff and administrators must use an authenticator app. One who has
 *     none signs in once with an emailed code and is then held on the set up
 *     screen, away from the portal and the dashboard, until the app is
 *     confirmed. Signing out is always open to them.
 *   - "Trust this browser for 7 days" skips the code on that browser for a
 *     week. Changing the password, signing out everywhere, a reset by a
 *     manager and deactivating the account each end every trusted browser at
 *     once.
 *
 * How the sign in goes (the pattern of WordPress's own Two Factor feature
 * plugin, written here): the password is checked as it always was, by the
 * same throttles and with the same one message for anything wrong. When it is
 * right, no sign-in cookie is sent and the session WordPress made is
 * destroyed; the second step is drawn on wp-login.php instead, carrying a
 * one-time token (32 random bytes, only a hash kept, ten minutes, used once,
 * tied to the account). A right code sets the cookie and runs WordPress's
 * normal sign-in hooks, so the activity log, Last login and the redirect a
 * family or a tutor expects are as they were.
 *
 * Nothing secret is kept readable: codes, tokens, backup codes and trusted
 * browsers are stored as keyed hashes, and the app's key is encrypted with a
 * key made from the site's AUTH salts (sodium, or AES-256-GCM where sodium is
 * missing). No code, key or token is ever written to the activity log.
 *
 * define( 'BFTD_2FA_OFF', true ); in wp-config.php switches the second step
 * off for everybody, while a lost phone or a mail outage is sorted out. A
 * notice says so in wp-admin for as long as it is there.
 *
 * SSO-only accounts (1.227.4). Stormwerx signs in to every site through
 * GridPane's one-click wp-admin login: GridPane's must-use plugin (the
 * WP-CLI login server) checks its own magic link and sets the sign-in cookie
 * itself, never through wp_signon or the password. The account it signs in
 * as can be marked SSO-only (by an administrator, on the profile; or
 * BFTD_SSO_ONLY_USERS in wp-config.php; or the bftd_sso_only filter). For
 * that account two-step sign-in does not apply at all, and its password is
 * refused everywhere a password is checked (the authenticate filter, so
 * wp-login.php, XML-RPC and any wp_signon), with the one generic message and
 * counted like a wrong password; lost password behaves as for an unknown
 * account. A cookie session works as normal. define( 'BFTD_SSO_ONLY_OFF',
 * true ) ignores every mark; BFTD_2FA_OFF does not.
 */
class BFTD_Two_Factor {

	/* User meta. Every key starts _bftd_2fa_ (uninstall.php removes them). */
	const M_SECRET  = '_bftd_2fa_totp';         // the app's key, encrypted
	const M_LAST    = '_bftd_2fa_totp_last';    // last 30-second step accepted
	const M_SINCE   = '_bftd_2fa_totp_since';   // when the app was confirmed
	const M_BACKUP  = '_bftd_2fa_backup';       // hashes of the unused backup codes
	const M_SETUP   = '_bftd_2fa_setup';        // a key being set up, encrypted, not yet confirmed
	const M_EMAIL   = '_bftd_2fa_email';        // the emailed code waiting: hash, expiry, tries
	const M_LOGIN   = '_bftd_2fa_login';        // sign ins waiting for their second step
	const M_TRUSTED = '_bftd_2fa_trusted';      // trusted browsers: hash, expiry, hint, date
	const M_TRUST_V = '_bftd_2fa_trust_v';      // bumped to end every trusted browser
	const M_SSO     = '_bftd_sso_only';         // '1': signs in only through GridPane SSO (1.227.4)

	const ACTION       = 'bftd_2fa';            // wp-login.php?action=bftd_2fa: the code screen
	const SETUP_ACTION = 'bftd_2fa_setup';      // wp-login.php?action=bftd_2fa_setup: the app
	const RESET_ACTION = 'bftd_2fa_reset';
	const SSO_FIELD    = 'bftd_sso_only';       // the profile checkbox, and its nonce action (1.227.4)

	const CODE_TTL      = 600;   // an emailed code, and a sign-in token, last ten minutes
	const LOGIN_MAX_AGE = 1800;  // and a sign in waiting for its code, half an hour at most
	const CODE_TRIES    = 5;     // wrong tries before an emailed code is dead
	const RESEND_GAP    = 60;    // seconds between emails
	const SEND_HOUR     = 5;     // emails per account per hour
	const SEND_IP_HOUR  = 20;    // and per address per hour
	const TRIES_WINDOW  = 900;   // codes typed per account per quarter hour, right or wrong
	const TRIES_MAX     = 10;
	const BACKUP_COUNT  = 10;
	const TRUST_MAX     = 10;    // trusted browsers kept per account, oldest dropped
	const SETUP_TTL     = 900;

	/** The account whose password was right on this request and who still owes a code. */
	private static $holding = 0;
	/** Sessions WordPress made for them on the way, destroyed before the code screen. */
	private static $tokens = array();
	/** needs_setup() per user, for one request. */
	private static $need = array();
	/** The account an application password was accepted for on this request (1.227.4). */
	private static $app_pw = 0;

	public static function init() {
		// The sign in itself.
		add_filter( 'authenticate', array( __CLASS__, 'authenticate' ), 1000, 3 );
		add_action( 'set_logged_in_cookie', array( __CLASS__, 'collect_token' ), 1, 6 );
		add_action( 'set_auth_cookie', array( __CLASS__, 'collect_token' ), 1, 6 );
		add_action( 'wp_login', array( __CLASS__, 'hold_login' ), 0, 2 );
		add_action( 'login_form_' . self::ACTION, array( __CLASS__, 'challenge_screen' ) );
		add_action( 'login_form_' . self::SETUP_ACTION, array( __CLASS__, 'setup_screen' ) );
		add_filter( 'login_message', array( __CLASS__, 'login_message' ), 20 );

		// Staff without an app go nowhere else until they have one.
		add_action( 'admin_init', array( __CLASS__, 'gate_admin' ), 0 );
		add_action( 'template_redirect', array( __CLASS__, 'gate_front' ), -1 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'gate_rest' ), 99 );

		// What ends every trusted browser.
		add_action( 'after_password_reset', array( __CLASS__, 'password_reset' ), 10, 1 );
		add_action( 'wp_set_password', array( __CLASS__, 'password_set' ), 10, 2 );
		add_action( 'profile_update', array( __CLASS__, 'profile_update' ), 10, 3 );
		add_action( 'wp_ajax_destroy_sessions', array( __CLASS__, 'sessions_destroyed' ), 0 );

		// Managers: status and reset on the profile and the Users list.
		add_action( 'show_user_profile', array( __CLASS__, 'profile_panel' ), 5 );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile_panel' ), 5 );
		add_filter( 'user_row_actions', array( __CLASS__, 'row_action' ), 10, 2 );
		add_action( 'admin_post_' . self::RESET_ACTION, array( __CLASS__, 'handle_reset' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );

		// SSO-only accounts (1.227.4): the password is refused in the password
		// paths only. A cookie GridPane's login server sets is never touched.
		add_filter( 'authenticate', array( __CLASS__, 'refuse_sso_password' ), 50, 3 );
		add_action( 'application_password_did_authenticate', array( __CLASS__, 'app_password_used' ), 10, 1 );
		add_filter( 'allow_password_reset', array( __CLASS__, 'sso_no_reset' ), 10, 2 );
		add_filter( 'password_needs_rehash', array( __CLASS__, 'sso_no_rehash' ), 10, 3 );
		add_action( 'personal_options_update', array( __CLASS__, 'save_sso' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_sso' ) );
		add_filter( 'manage_users_custom_column', array( __CLASS__, 'users_column' ), 11, 3 );
	}

	/* ------------------------------------------------------------------ */
	/* Who it applies to                                                   */
	/* ------------------------------------------------------------------ */

	/** The emergency switch: define( 'BFTD_2FA_OFF', true ) in wp-config.php. */
	public static function off() {
		return defined( 'BFTD_2FA_OFF' ) && BFTD_2FA_OFF;
	}

	/** Does this account sign in with a second step? Everybody, unless bftd_2fa_required says not. */
	public static function required( $user ) {
		$user = $user instanceof WP_User ? $user : get_userdata( (int) $user );
		if ( ! $user || ! $user->ID ) return false;
		// An SSO-only account has no password sign in to add a step to (1.227.4).
		if ( self::sso_only( $user ) ) return false;
		return (bool) apply_filters( 'bftd_2fa_required', true, $user );
	}

	/** Staff and administrators: an authenticator app is not optional for them. */
	public static function app_required( $user_id ) {
		return BFTD_Roles::is_staff( (int) $user_id );
	}

	public static function has_app( $user_id ) {
		return '' !== (string) get_user_meta( (int) $user_id, self::M_SECRET, true ) && '' !== self::secret( $user_id );
	}

	/** 'app' or 'email': how this account proves itself at the second step. */
	public static function method( $user_id ) {
		return self::has_app( $user_id ) ? 'app' : 'email';
	}

	/**
	 * A signed-in staff member with no app, while the switch is on: held on
	 * the set up screen. Cheap: two capability checks and a meta read from
	 * the cache WordPress filled when the account was loaded.
	 */
	public static function needs_setup( $user_id ) {
		$user_id = (int) $user_id;
		if ( ! $user_id || self::off() ) return false;
		if ( isset( self::$need[ $user_id ] ) ) return self::$need[ $user_id ];
		// A key that no longer opens (the salts were changed) counts as none.
		return self::$need[ $user_id ] = self::app_required( $user_id ) && '' === self::secret( $user_id ) && self::required( $user_id );
	}

	/* ------------------------------------------------------------------ */
	/* SSO-only accounts (1.227.4)                                         */
	/* ------------------------------------------------------------------ */

	/** The escape hatch: define( 'BFTD_SSO_ONLY_OFF', true ) ignores every SSO-only mark. */
	public static function sso_off() {
		return defined( 'BFTD_SSO_ONLY_OFF' ) && BFTD_SSO_ONLY_OFF;
	}

	/**
	 * Does this account sign in only through GridPane's SSO? Marked on the
	 * profile, or listed in BFTD_SSO_ONLY_USERS (logins or IDs, comma
	 * separated), then the bftd_sso_only filter. Never while BFTD_SSO_ONLY_OFF.
	 */
	public static function sso_only( $user ) {
		$user_id = $user instanceof WP_User ? (int) $user->ID : (int) $user;
		if ( ! $user_id || self::sso_off() ) return false;
		$on = self::sso_marked( $user_id ) || self::sso_listed( $user_id );
		return (bool) apply_filters( 'bftd_sso_only', $on, $user_id );
	}

	/** Ticked on the profile. */
	public static function sso_marked( $user_id ) {
		return '1' === (string) get_user_meta( (int) $user_id, self::M_SSO, true );
	}

	/** Named in BFTD_SSO_ONLY_USERS in wp-config.php. */
	public static function sso_listed( $user_id ) {
		if ( ! defined( 'BFTD_SSO_ONLY_USERS' ) ) return false;
		$list = array_filter( array_map( 'trim', explode( ',', strtolower( (string) BFTD_SSO_ONLY_USERS ) ) ), 'strlen' );
		if ( ! $list ) return false;
		if ( in_array( (string) (int) $user_id, $list, true ) ) return true;
		$u = get_userdata( (int) $user_id );
		return $u && in_array( strtolower( $u->user_login ), $list, true );
	}

	/**
	 * authenticate, after core's password checks (20) and before the
	 * throttles turn every failure into one message (99): a right password
	 * for an SSO-only account is a failed sign in, the same as a wrong one,
	 * so wp_login_failed counts it. No password (a cookie), or an application
	 * password core has just accepted, is left alone.
	 */
	public static function refuse_sso_password( $user, $username = '', $password = '' ) {
		if ( ! $user instanceof WP_User || '' === (string) $password ) return $user;
		if ( self::$app_pw && self::$app_pw === (int) $user->ID ) return $user;
		if ( ! self::sso_only( $user ) ) return $user;
		return new WP_Error( 'incorrect_password', __( BFTD_Hardening::LOGIN_FAILED, 'bftd' ) );
	}

	/** Core accepted an application password: their own policy decides, not this. */
	public static function app_password_used( $user ) {
		if ( $user instanceof WP_User ) self::$app_pw = (int) $user->ID;
	}

	/** No reset key is ever made for an SSO-only account (the lost password form never gets this far; BFTD_Hardening answers first). */
	public static function sso_no_reset( $allow, $user_id = 0 ) {
		return $allow && self::sso_only( (int) $user_id ) ? false : $allow;
	}

	/**
	 * Core rehashes a right password inside its own check (priority 20),
	 * before the refusal above. For an SSO-only account that would change the
	 * stored hash on a refused sign in, and with it end GridPane's cookie
	 * session; so its hash is left as it is.
	 */
	public static function sso_no_rehash( $needs, $hash = '', $user_id = 0 ) {
		return $needs && $user_id && self::sso_only( (int) $user_id ) ? false : $needs;
	}

	/** Only a full administrator marks or clears SSO-only: manage_options and the administrator role. */
	public static function may_mark_sso( $user_id ) {
		$me = wp_get_current_user();
		if ( ! $me || ! $me->ID || ! get_userdata( (int) $user_id ) ) return false;
		return current_user_can( 'manage_options' ) && in_array( 'administrator', (array) $me->roles, true ) && current_user_can( 'edit_user', (int) $user_id );
	}

	/**
	 * Mark or clear. Marking ends every trusted browser and every waiting
	 * sign in, emailed code and half-made app for the account; the app, if
	 * there is one, stays for the day the mark is cleared. Logged either way.
	 */
	public static function set_sso( $user_id, $on, $actor = null ) {
		$user_id = (int) $user_id;
		$on      = (bool) $on;
		if ( ! $user_id || $on === self::sso_marked( $user_id ) ) return false;
		if ( $on ) {
			update_user_meta( $user_id, self::M_SSO, '1' );
			foreach ( array( self::M_LOGIN, self::M_EMAIL, self::M_SETUP ) as $k ) delete_user_meta( $user_id, $k );
			self::forget_browsers( $user_id );
		} else {
			delete_user_meta( $user_id, self::M_SSO );
		}
		self::$need = array();
		$actor = null === $actor ? get_current_user_id() : (int) $actor;
		$a     = $actor ? get_userdata( $actor ) : null;
		$u     = get_userdata( $user_id );
		$by    = $a ? $a->display_name : 'Someone';
		$whom  = $u ? $u->display_name . ' (' . $u->user_login . ')' : 'account #' . $user_id;
		self::log( $user_id, $on ? '2fa_sso_on' : '2fa_sso_off', $on
			? $by . ' marked ' . $whom . ' SSO-only: signs in through GridPane; password sign-in and two-step are off for this account.'
			: $by . ' cleared SSO-only on ' . $whom . ': password and two-step sign-in apply again.', $actor );
		return true;
	}

	/** The profile's checkbox, saved only from a full administrator with the nonce; ignored otherwise. */
	public static function save_sso( $user_id ) {
		$user_id = (int) $user_id;
		if ( ! isset( $_POST[ '_' . self::SSO_FIELD ] ) || ! self::may_mark_sso( $user_id ) ) return;
		if ( ! wp_verify_nonce( (string) wp_unslash( $_POST[ '_' . self::SSO_FIELD ] ), self::SSO_FIELD . '_' . $user_id ) ) return;
		self::set_sso( $user_id, ! empty( $_POST[ self::SSO_FIELD ] ) );
	}

	/** In the Users list's Access column, under Active or Deactivated. */
	public static function users_column( $out, $column, $user_id ) {
		if ( ! class_exists( 'BFTD_Deactivate' ) || BFTD_Deactivate::COLUMN !== $column || ! self::sso_only( $user_id ) ) return $out;
		return $out . '<br><span class="description">SSO-only (GridPane)</span>';
	}

	/** Every account that is SSO-only now: marked ones, the constant's, and staff or administrators the filter makes so. */
	public static function sso_accounts() {
		$ids = array_map( 'intval', array_merge(
			get_users( array( 'meta_key' => self::M_SSO, 'meta_value' => '1', 'fields' => 'ID' ) ),
			get_users( array( 'role__in' => array_unique( array_merge( BFTD_Roles::staff_roles(), array( 'administrator' ) ) ), 'fields' => 'ID' ) )
		) );
		if ( defined( 'BFTD_SSO_ONLY_USERS' ) ) {
			foreach ( array_filter( array_map( 'trim', explode( ',', (string) BFTD_SSO_ONLY_USERS ) ), 'strlen' ) as $x ) {
				$u = ctype_digit( $x ) ? get_userdata( (int) $x ) : get_user_by( 'login', $x );
				if ( $u ) $ids[] = (int) $u->ID;
			}
		}
		return array_values( array_filter( array_unique( $ids ), array( __CLASS__, 'sso_only' ) ) );
	}

	/* ------------------------------------------------------------------ */
	/* Keyed hashes and encryption                                         */
	/* ------------------------------------------------------------------ */

	private static function hmac( $data ) {
		return hash_hmac( 'sha256', (string) $data, wp_salt( 'auth' ) . '|bftd-2fa' );
	}

	private static function key() {
		return hash_hmac( 'sha256', 'bftd-2fa-encryption-key', wp_salt( 'auth' ), true );
	}

	/**
	 * Encrypt for storage. Bound to the account, so a value copied to another
	 * account does not open there. '' when neither sodium nor OpenSSL is
	 * there: nothing is ever kept in the clear.
	 */
	public static function seal( $plain, $user_id ) {
		$plain = (int) $user_id . '|' . $plain;
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return 's1:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
		}
		if ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			$iv  = random_bytes( 12 );
			$tag = '';
			$c   = openssl_encrypt( $plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, 'bftd-2fa', 16 );
			if ( false !== $c ) return 'g1:' . base64_encode( $iv . $tag . $c );
		}
		return '';
	}

	/** Decrypt, or '' if it does not open (wrong account, changed salts, tampered). */
	public static function unseal( $sealed, $user_id ) {
		$sealed = (string) $sealed;
		$raw    = base64_decode( substr( $sealed, 3 ), true );
		if ( false === $raw ) return '';
		$plain = false;
		if ( 0 === strpos( $sealed, 's1:' ) && function_exists( 'sodium_crypto_secretbox_open' ) && strlen( $raw ) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
		} elseif ( 0 === strpos( $sealed, 'g1:' ) && function_exists( 'openssl_decrypt' ) && strlen( $raw ) > 28 ) {
			$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ), 'bftd-2fa' );
		}
		$prefix = (int) $user_id . '|';
		if ( ! is_string( $plain ) || 0 !== strpos( $plain, $prefix ) ) return '';
		return substr( $plain, strlen( $prefix ) );
	}

	/** The app's key, raw bytes, or ''. */
	public static function secret( $user_id ) {
		$sealed = (string) get_user_meta( (int) $user_id, self::M_SECRET, true );
		return '' === $sealed ? '' : self::unseal( $sealed, $user_id );
	}

	/* ------------------------------------------------------------------ */
	/* Step one: a right password sends no cookie                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Last of every check (BFTD_Hardening at 99, a deactivated account at
	 * 100). A right password for an account that owes a code: WordPress may
	 * carry on and make its session, but no cookie leaves, and hold_login()
	 * takes it from there.
	 */
	public static function authenticate( $user, $username = '', $password = '' ) {
		if ( ! $user instanceof WP_User || self::off() || ! self::required( $user ) ) return $user;

		// Already signed in (wp-login.php with no password checks the cookie
		// it has): that cookie was only ever given after a code.
		if ( '' === (string) $password ) {
			global $auth_secure_cookie;
			$scheme = $auth_secure_cookie ? 'secure_auth' : 'auth';
			if ( (int) wp_validate_auth_cookie( '', $scheme ) === (int) $user->ID ) return $user;
		}

		if ( self::trusted( $user->ID ) ) return $user;

		self::$holding = (int) $user->ID;
		self::$tokens  = array();
		add_filter( 'send_auth_cookies', '__return_false', PHP_INT_MAX );
		return $user;
	}

	/** The session token WordPress made while the code is still owed. */
	public static function collect_token( $cookie, $expire, $expiration, $user_id, $scheme = '', $token = '' ) {
		if ( self::$holding && (int) $user_id === self::$holding && '' !== (string) $token ) self::$tokens[ $token ] = true;
	}

	/** True while this request is holding back a sign in (BFTD_Access_Log does not count it). */
	public static function holding( $user_id = 0 ) {
		return self::$holding && ( ! $user_id || (int) $user_id === self::$holding );
	}

	/**
	 * wp_login, before anything else hears of it: the session goes, the
	 * second step is drawn, and the request ends. Nothing after this runs, so
	 * Last login and "Signed in" wait for the code.
	 */
	public static function hold_login( $user_login, $user ) {
		if ( ! $user instanceof WP_User || ! self::holding( $user->ID ) ) return;

		$sessions = class_exists( 'WP_Session_Tokens' ) ? WP_Session_Tokens::get_instance( $user->ID ) : null;
		foreach ( array_keys( self::$tokens ) as $t ) {
			if ( $sessions ) $sessions->destroy( $t );
		}
		self::$tokens = array();
		wp_set_current_user( 0 );

		$ctx = array(
			'redirect' => isset( $_REQUEST['redirect_to'] ) && is_string( $_REQUEST['redirect_to'] ) ? wp_unslash( $_REQUEST['redirect_to'] ) : '',
			'remember' => ! empty( $_POST['rememberme'] ),
			'interim'  => isset( $_REQUEST['interim-login'] ),
		);
		$token = self::new_login( $user->ID, $ctx );
		$note  = '';
		if ( 'email' === self::method( $user->ID ) ) {
			$sent = self::send_code( $user, true );
			$note = $sent['message'];
		}
		self::$holding = 0;

		if ( function_exists( 'login_header' ) ) {
			self::render_challenge( $user, $token, self::method( $user->ID ), '', $note );
			self::halt();
		}
		// wp_signon from anywhere but wp-login.php: send them there to finish.
		wp_safe_redirect( add_query_arg( array( 'action' => self::ACTION, 'bftd_uid' => (int) $user->ID, 'bftd_token' => $token ), wp_login_url() ) );
		self::halt();
	}

	/** End the request. Tests listen for bftd_2fa_halt and stop there instead. */
	private static function halt() {
		do_action( 'bftd_2fa_halt' );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* The one-time sign-in token                                          */
	/* ------------------------------------------------------------------ */

	/** A new token for a waiting sign in; only its hash is kept. Up to five at once per account. */
	public static function new_login( $user_id, $ctx, $started = 0 ) {
		$token = bin2hex( random_bytes( 32 ) );
		$now   = time();
		$list  = array();
		foreach ( (array) get_user_meta( $user_id, self::M_LOGIN, true ) as $row ) {
			if ( is_array( $row ) && (int) $row['exp'] > $now ) $list[] = $row;
		}
		$list[] = array(
			'h'        => self::hmac( 'login|' . (int) $user_id . '|' . $token ),
			'exp'      => $now + self::CODE_TTL,
			'started'  => $started ? (int) $started : $now,
			'redirect' => (string) ( $ctx['redirect'] ?? '' ),
			'remember' => ! empty( $ctx['remember'] ),
			'interim'  => ! empty( $ctx['interim'] ),
			'mode'     => (string) ( $ctx['mode'] ?? '' ),
		);
		update_user_meta( $user_id, self::M_LOGIN, array_slice( $list, -5 ) );
		return $token;
	}

	/**
	 * Use a token: its waiting sign in, or null if it is wrong, spent or past
	 * its ten minutes (or the sign in is past its half hour). Used once: it is
	 * gone from the list whether or not the code that comes with it is right.
	 */
	public static function take_login( $user_id, $token ) {
		$user_id = (int) $user_id;
		$token   = (string) $token;
		if ( ! $user_id || ! preg_match( '/^[0-9a-f]{64}$/', $token ) ) return null;
		$want  = self::hmac( 'login|' . $user_id . '|' . $token );
		$now   = time();
		$found = null;
		$keep  = array();
		foreach ( (array) get_user_meta( $user_id, self::M_LOGIN, true ) as $row ) {
			if ( ! is_array( $row ) || empty( $row['h'] ) ) continue;
			if ( null === $found && hash_equals( (string) $row['h'], $want ) ) { $found = $row; continue; }
			if ( (int) $row['exp'] > $now ) $keep[] = $row;
		}
		if ( $keep ) update_user_meta( $user_id, self::M_LOGIN, $keep ); else delete_user_meta( $user_id, self::M_LOGIN );
		if ( ! $found || (int) $found['exp'] <= $now || (int) $found['started'] + self::LOGIN_MAX_AGE <= $now ) return null;
		return $found;
	}

	/* ------------------------------------------------------------------ */
	/* Emailed codes                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Email a new code, within the limits: one a minute, five an hour per
	 * account, twenty an hour per address. Returns ok and the line to show.
	 * $first: the one sent on arriving at the screen, which keeps a code
	 * still good rather than sending another.
	 */
	public static function send_code( $user, $first = false ) {
		$user = $user instanceof WP_User ? $user : get_userdata( (int) $user );
		if ( ! $user ) return array( 'ok' => false, 'message' => '' );
		$now  = time();
		$have = get_user_meta( $user->ID, self::M_EMAIL, true );
		$have = is_array( $have ) ? $have : array();
		$live = $have && (int) $have['exp'] > $now && (int) $have['tries'] < self::CODE_TRIES;
		$to   = self::mask_email( $user->user_email );

		if ( ! is_email( $user->user_email ) ) {
			return array( 'ok' => false, 'message' => 'There is no email address on this account to send a code to. Please contact Brilliant Futures Tutoring.' );
		}
		if ( $first && $live ) {
			return array( 'ok' => true, 'message' => 'We have already emailed a 6-digit code to ' . $to . '. Use the newest one.' );
		}
		if ( ! empty( $have['sent'] ) && $now - (int) $have['sent'] < self::RESEND_GAP ) {
			return array( 'ok' => false, 'message' => 'We sent a code less than a minute ago. Please wait a moment before asking for another.' );
		}
		$hour_a = (int) apply_filters( 'bftd_2fa_send_limit', self::SEND_HOUR );
		$hour_i = (int) apply_filters( 'bftd_2fa_send_ip_limit', self::SEND_IP_HOUR );
		if ( BFTD_Hardening::count( '2fa_send|a|' . $user->ID, HOUR_IN_SECONDS ) >= $hour_a
			|| BFTD_Hardening::count( '2fa_send|i|' . BFTD_Hardening::ip(), HOUR_IN_SECONDS ) >= $hour_i ) {
			return array( 'ok' => false, 'message' => $live
				? 'We have sent as many codes as we can for now. Use the newest one we sent, or try again later.'
				: 'We have sent as many codes as we can for now. Please try again in an hour.' );
		}
		BFTD_Hardening::hit( '2fa_send|a|' . $user->ID, HOUR_IN_SECONDS );
		BFTD_Hardening::hit( '2fa_send|i|' . BFTD_Hardening::ip(), HOUR_IN_SECONDS );

		$code = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		$salt = bin2hex( random_bytes( 16 ) );
		update_user_meta( $user->ID, self::M_EMAIL, array(
			's'     => $salt,
			'h'     => self::hmac( 'email|' . $user->ID . '|' . $salt . '|' . $code ),
			'exp'   => $now + self::CODE_TTL,
			'tries' => 0,
			'sent'  => $now,
		) );

		$first_name = trim( (string) $user->first_name ) !== '' ? $user->first_name : $user->display_name;
		$message = 'Hello ' . $first_name . ",\n\n"
			. "Here is your code to finish signing in to the Brilliant Futures portal:\n\n"
			. '<strong style="font-size:26px;letter-spacing:5px;">' . $code . "</strong>\n\n"
			. "Type it on the sign-in page. It works once, for the next 10 minutes.\n\n"
			. "If this wasn't you, someone else may know your password. Change your password, and let us know.";
		$sent = class_exists( 'BFTD_Emails' ) && BFTD_Emails::send_security(
			$user->user_email,
			'Your Brilliant Futures sign-in code',
			'Your code to finish signing in. It works for 10 minutes.',
			$message,
			array( 'actor_id' => (int) $user->ID, 'summary' => 'Sign-in code emailed.' )
		);
		if ( ! $sent ) {
			return array( 'ok' => false, 'message' => 'We could not send the email just now. Please try again in a minute, or contact Brilliant Futures Tutoring.' );
		}
		return array( 'ok' => true, 'message' => 'We have emailed a 6-digit code to ' . $to . '.' );
	}

	/** True for the right code. A wrong one counts; five and the code is gone. */
	public static function check_email_code( $user_id, $code, &$why = '' ) {
		$code = preg_replace( '/\D+/', '', (string) $code );
		$have = get_user_meta( $user_id, self::M_EMAIL, true );
		if ( ! is_array( $have ) || empty( $have['h'] ) ) { $why = 'none'; return false; }
		if ( (int) $have['exp'] <= time() ) { $why = 'expired'; return false; }
		if ( (int) $have['tries'] >= self::CODE_TRIES ) { $why = 'used_up'; return false; }
		if ( 6 === strlen( $code ) && hash_equals( (string) $have['h'], self::hmac( 'email|' . (int) $user_id . '|' . $have['s'] . '|' . $code ) ) ) {
			delete_user_meta( $user_id, self::M_EMAIL );
			return true;
		}
		$have['tries'] = (int) $have['tries'] + 1;
		update_user_meta( $user_id, self::M_EMAIL, $have );
		$why = $have['tries'] >= self::CODE_TRIES ? 'used_up' : 'wrong';
		if ( 'used_up' === $why ) self::log( $user_id, '2fa_failed', 'An emailed sign-in code had five wrong tries and no longer works.' );
		return false;
	}

	/** j•••@gmail.com */
	public static function mask_email( $email ) {
		$email = (string) $email;
		$at    = strrpos( $email, '@' );
		if ( false === $at || 0 === $at ) return '•••';
		return mb_substr( $email, 0, 1 ) . '•••' . substr( $email, $at );
	}

	/* ------------------------------------------------------------------ */
	/* The app, and backup codes                                           */
	/* ------------------------------------------------------------------ */

	/** True for a current code not used before. The step is claimed in one statement, so two at once cannot both use it. */
	public static function check_app_code( $user_id, $code, $time = null ) {
		$secret = self::secret( $user_id );
		if ( '' === $secret ) return false;
		$last = get_user_meta( $user_id, self::M_LAST, true );
		$step = BFTD_TOTP::verify( $secret, $code, $time, 1, '' === $last ? null : (int) $last );
		if ( false === $step ) return false;
		if ( BFTD_Hardening::hit( '2fa_step|' . (int) $user_id . '|' . $step, 300 ) > 1 ) return false;
		update_user_meta( $user_id, self::M_LAST, $step );
		return true;
	}

	/** Ten new backup codes: shown once, kept only as hashes. */
	public static function new_backup_codes( $user_id ) {
		$codes  = array();
		$hashes = array();
		while ( count( $codes ) < self::BACKUP_COUNT ) {
			$c = str_pad( (string) random_int( 0, 99999 ), 5, '0', STR_PAD_LEFT ) . str_pad( (string) random_int( 0, 99999 ), 5, '0', STR_PAD_LEFT );
			if ( isset( $codes[ $c ] ) ) continue;
			$codes[ $c ] = substr( $c, 0, 5 ) . '-' . substr( $c, 5 );
			$hashes[]    = self::hmac( 'backup|' . (int) $user_id . '|' . $c );
		}
		update_user_meta( $user_id, self::M_BACKUP, $hashes );
		return array_values( $codes );
	}

	public static function backup_left( $user_id ) {
		$list = get_user_meta( $user_id, self::M_BACKUP, true );
		return is_array( $list ) ? count( $list ) : 0;
	}

	/** True for an unused backup code, which is then used up. */
	public static function use_backup_code( $user_id, $code, $why = 'Signed in with a backup code.' ) {
		$code = preg_replace( '/\D+/', '', (string) $code );
		if ( 10 !== strlen( $code ) ) return false;
		$want = self::hmac( 'backup|' . (int) $user_id . '|' . $code );
		$list = get_user_meta( $user_id, self::M_BACKUP, true );
		if ( ! is_array( $list ) ) return false;
		foreach ( $list as $i => $h ) {
			if ( ! hash_equals( (string) $h, $want ) ) continue;
			if ( BFTD_Hardening::hit( '2fa_backup|' . $want, DAY_IN_SECONDS ) > 1 ) return false;
			unset( $list[ $i ] );
			update_user_meta( $user_id, self::M_BACKUP, array_values( $list ) );
			self::log( $user_id, '2fa_backup_used', $why . ' ' . count( $list ) . ' left.' );
			return true;
		}
		return false;
	}

	/** Does a code match the key being set up? Checks only; nothing is saved. */
	public static function pending_code_ok( $user_id, $code ) {
		$pending = get_user_meta( $user_id, self::M_SETUP, true );
		if ( ! is_array( $pending ) || (int) $pending['exp'] <= time() ) return false;
		$secret = self::unseal( $pending['k'], $user_id );
		return '' !== $secret && false !== BFTD_TOTP::verify( $secret, $code );
	}

	/**
	 * Proof of the factor the account has now, before its app is replaced
	 * or turned off, or its backup codes remade: a current code from the
	 * app or (where $backup) an unused backup code, which is then used up.
	 * Under the same throttles and step rules as signing in; a wrong one
	 * counts against them like a wrong sign-in code and is logged. A
	 * manager's reset of somebody else's account needs none of this.
	 *
	 * @return true, false (wrong), or 'throttled'.
	 */
	public static function prove_current( $user, $code, $what, $backup = true ) {
		if ( BFTD_Hardening::throttled( $user->user_login )
			|| BFTD_Hardening::hit( '2fa_try|' . (int) $user->ID, self::TRIES_WINDOW ) > (int) apply_filters( 'bftd_2fa_tries', self::TRIES_MAX ) ) {
			return 'throttled';
		}
		$digits = preg_replace( '/\D+/', '', (string) $code );
		if ( $backup && 10 === strlen( $digits ) ) {
			$ok = self::use_backup_code( $user->ID, $digits, 'Used a backup code to ' . $what . '.' );
		} else {
			$ok = 6 === strlen( $digits ) && self::check_app_code( $user->ID, $digits );
		}
		if ( $ok ) return true;
		self::failed( $user );
		self::log( $user->ID, '2fa_failed', 'A wrong code was given to ' . $what . '.' );
		return false;
	}

	private static function proof_error( $proof, $backup = true ) {
		if ( 'throttled' === $proof ) return 'There have been too many tries. Wait 15 minutes, then try again.';
		return $backup ? 'The code from the app you use now (or the backup code) was not right.' : 'The code from your app was not right.';
	}

	/** Confirm a new app: the code must come from the key being set up. */
	public static function enrol( $user_id, $code, $time = null ) {
		$pending = get_user_meta( $user_id, self::M_SETUP, true );
		if ( ! is_array( $pending ) || (int) $pending['exp'] <= time() ) return false;
		$secret = self::unseal( $pending['k'], $user_id );
		if ( '' === $secret ) return false;
		$step = BFTD_TOTP::verify( $secret, $code, $time, 1 );
		if ( false === $step ) return false;
		$sealed = self::seal( $secret, $user_id );
		if ( '' === $sealed ) return false;
		$replacing = self::has_app( $user_id );
		update_user_meta( $user_id, self::M_SECRET, $sealed );
		update_user_meta( $user_id, self::M_LAST, $step );
		update_user_meta( $user_id, self::M_SINCE, time() );
		delete_user_meta( $user_id, self::M_SETUP );
		self::$need = array();
		self::log( $user_id, '2fa_enrolled', $replacing ? 'Replaced their authenticator app.' : 'Set up an authenticator app for signing in.' );
		return true;
	}

	/** The key being set up: the same one until it is confirmed or its quarter hour is up. */
	public static function pending_secret( $user_id ) {
		$pending = get_user_meta( $user_id, self::M_SETUP, true );
		if ( is_array( $pending ) && (int) $pending['exp'] > time() ) {
			$s = self::unseal( $pending['k'], $user_id );
			if ( '' !== $s ) return $s;
		}
		$s      = BFTD_TOTP::new_secret();
		$sealed = self::seal( $s, $user_id );
		if ( '' === $sealed ) return '';
		update_user_meta( $user_id, self::M_SETUP, array( 'k' => $sealed, 'exp' => time() + self::SETUP_TTL ) );
		return $s;
	}

	/** A family going back to emailed codes. Staff cannot. */
	public static function remove_app( $user_id ) {
		foreach ( array( self::M_SECRET, self::M_LAST, self::M_SINCE, self::M_BACKUP, self::M_SETUP ) as $k ) delete_user_meta( $user_id, $k );
		self::$need = array();
	}

	/* ------------------------------------------------------------------ */
	/* Trusted browsers                                                    */
	/* ------------------------------------------------------------------ */

	public static function trust_days( $user = null ) {
		return max( 0, (int) apply_filters( 'bftd_2fa_trust_days', 7, $user ) );
	}

	/** One cookie per account, so two family members on one computer each keep theirs. */
	public static function cookie_name( $user_id ) {
		return 'bftd_2fa_tb_' . substr( self::hmac( 'cookie|' . (int) $user_id ), 0, 16 );
	}

	private static function trust_version( $user_id ) {
		return (int) get_user_meta( $user_id, self::M_TRUST_V, true );
	}

	/** This browser carries a trust token for the account that is still good. */
	public static function trusted( $user_id ) {
		$name = self::cookie_name( $user_id );
		if ( empty( $_COOKIE[ $name ] ) || ! is_string( $_COOKIE[ $name ] ) || ! self::trust_days() ) return false;
		$want = self::hmac( 'trust|' . (int) $user_id . '|' . $_COOKIE[ $name ] );
		$v    = self::trust_version( $user_id );
		foreach ( self::browsers( $user_id ) as $b ) {
			if ( hash_equals( (string) $b['h'], $want ) && (int) $b['v'] === $v ) return true;
		}
		return false;
	}

	/** Trusted browsers still good, newest last. */
	public static function browsers( $user_id ) {
		$out = array();
		$now = time();
		$v   = self::trust_version( $user_id );
		foreach ( (array) get_user_meta( $user_id, self::M_TRUSTED, true ) as $b ) {
			if ( is_array( $b ) && (int) $b['exp'] > $now && (int) $b['v'] === $v ) $out[] = $b;
		}
		return $out;
	}

	/** Trust this browser: a random token in an HttpOnly cookie, its hash kept here. */
	public static function trust_browser( $user ) {
		$days = self::trust_days( $user );
		if ( ! $days ) return '';
		$token  = bin2hex( random_bytes( 32 ) );
		$now    = time();
		$list   = self::browsers( $user->ID );
		$list[] = array(
			'h'  => self::hmac( 'trust|' . (int) $user->ID . '|' . $token ),
			'exp'=> $now + $days * DAY_IN_SECONDS,
			'at' => $now,
			'ua' => self::browser_hint(),
			'v'  => self::trust_version( $user->ID ),
		);
		update_user_meta( $user->ID, self::M_TRUSTED, array_slice( $list, -self::TRUST_MAX ) );
		self::set_cookie( self::cookie_name( $user->ID ), $token, $now + $days * DAY_IN_SECONDS );
		return $token;
	}

	private static function set_cookie( $name, $value, $expires ) {
		$_COOKIE[ $name ] = $value;
		if ( '' === $value ) unset( $_COOKIE[ $name ] );
		if ( headers_sent() || ! apply_filters( 'send_auth_cookies', true, $expires, $expires, 0, 'bftd_2fa', '' ) ) return;
		setcookie( $name, $value, array(
			'expires'  => $expires,
			'path'     => SITECOOKIEPATH,
			'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		) );
	}

	/** "Chrome on Windows": enough to recognise a browser in a list, no more. */
	public static function browser_hint( $ua = null ) {
		$ua = null === $ua ? ( isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '' ) : (string) $ua;
		$b = 'A browser';
		foreach ( array( 'Edg/' => 'Edge', 'OPR/' => 'Opera', 'Firefox/' => 'Firefox', 'Chrome/' => 'Chrome', 'CriOS/' => 'Chrome', 'Safari/' => 'Safari' ) as $k => $name ) {
			if ( false !== strpos( $ua, $k ) ) { $b = $name; break; }
		}
		$o = '';
		foreach ( array( 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Mac OS X' => 'Mac', 'CrOS' => 'Chromebook', 'Linux' => 'Linux' ) as $k => $name ) {
			if ( false !== strpos( $ua, $k ) ) { $o = $name; break; }
		}
		return $o ? $b . ' on ' . $o : $b;
	}

	/**
	 * End every trusted browser for an account: the version moves on, so a
	 * token from before can never match, and the list is emptied.
	 */
	public static function forget_browsers( $user_id ) {
		$user_id = (int) $user_id;
		if ( ! $user_id ) return;
		update_user_meta( $user_id, self::M_TRUST_V, self::trust_version( $user_id ) + 1 );
		delete_user_meta( $user_id, self::M_TRUSTED );
		$name = self::cookie_name( $user_id );
		if ( isset( $_COOKIE[ $name ] ) ) self::set_cookie( $name, '', time() - YEAR_IN_SECONDS );
	}

	public static function password_reset( $user ) {
		if ( $user && ! empty( $user->ID ) ) self::forget_browsers( $user->ID );
	}

	public static function password_set( $password, $user_id ) {
		self::forget_browsers( $user_id );
	}

	/** A profile save that changed the password. */
	public static function profile_update( $user_id, $old = null, $data = array() ) {
		if ( ! $old || ! is_array( $data ) || empty( $data['user_pass'] ) ) return;
		if ( (string) $data['user_pass'] !== (string) $old->user_pass ) self::forget_browsers( $user_id );
	}

	/** "Log Out Everywhere" on a profile, checked as core checks it, just before core acts. */
	public static function sessions_destroyed() {
		$uid = isset( $_POST['user_id'] ) ? (int) $_POST['user_id'] : 0;
		$nonce = isset( $_POST['nonce'] ) ? (string) wp_unslash( $_POST['nonce'] ) : '';
		if ( ! $uid || ! current_user_can( 'edit_user', $uid ) || ! wp_verify_nonce( $nonce, 'update-user_' . $uid ) ) return;
		self::forget_browsers( $uid );
	}

	/* ------------------------------------------------------------------ */
	/* Step two: the code screen                                           */
	/* ------------------------------------------------------------------ */

	private static function req( $key ) {
		return isset( $_REQUEST[ $key ] ) && is_scalar( $_REQUEST[ $key ] ) ? trim( wp_unslash( (string) $_REQUEST[ $key ] ) ) : '';
	}

	/** Back to the sign-in form, with a line saying why. */
	private static function restart( $why = 'expired' ) {
		wp_safe_redirect( add_query_arg( 'bftd_2fa', $why, wp_login_url() ) );
		self::halt();
	}

	public static function login_message( $message ) {
		$why = isset( $_GET['bftd_2fa'] ) ? sanitize_key( wp_unslash( $_GET['bftd_2fa'] ) ) : '';
		if ( 'expired' === $why ) $message .= '<p class="message">That sign in took too long, or the page was used already. Please sign in again.</p>';
		return $message;
	}

	/**
	 * wp-login.php?action=bftd_2fa. Every request spends its token and, if
	 * the sign in carries on, the screen comes back with a new one.
	 */
	public static function challenge_screen() {
		$uid   = (int) self::req( 'bftd_uid' );
		$token = self::req( 'bftd_token' );
		$user  = $uid ? get_userdata( $uid ) : false;
		$login = $user ? self::take_login( $uid, $token ) : null;
		// A sign in waiting when the account was made SSO-only goes no further (1.227.4).
		if ( ! $user || ! $login || self::off() || self::sso_only( $uid ) ) self::restart();
		if ( class_exists( 'BFTD_Deactivate' ) && BFTD_Deactivate::is_deactivated( $uid ) ) self::restart();

		$method = self::method( $uid );
		$mode   = in_array( $login['mode'], array( 'app', 'email', 'backup' ), true ) ? $login['mode'] : $method;
		if ( 'email' === $method ) $mode = 'email';
		if ( 'email' === $mode && 'app' === $method ) $mode = 'app';
		$do     = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ? self::req( 'bftd_do' ) : 'show';
		$error  = '';
		$note   = '';

		if ( 'resend' === $do && 'email' === $mode ) {
			$sent = self::send_code( $user );
			$sent['ok'] ? $note = $sent['message'] : $error = $sent['message'];
		} elseif ( 'use_backup' === $do && 'app' === $method ) {
			$mode = 'backup';
		} elseif ( 'use_app' === $do && 'app' === $method ) {
			$mode = 'app';
		} elseif ( 'verify' === $do ) {
			$ok = false;
			if ( BFTD_Hardening::throttled( $user->user_login )
				|| BFTD_Hardening::hit( '2fa_try|' . $uid, self::TRIES_WINDOW ) > (int) apply_filters( 'bftd_2fa_tries', self::TRIES_MAX ) ) {
				$error = 'There have been too many tries. Wait 15 minutes, then sign in again.';
			} else {
				$code = self::req( 'bftd_code' );
				$why  = '';
				if ( 'email' === $mode )      $ok = self::check_email_code( $uid, $code, $why );
				elseif ( 'backup' === $mode ) $ok = self::use_backup_code( $uid, $code );
				else                          $ok = self::check_app_code( $uid, $code );

				if ( $ok ) {
					self::finish( $user, $login, ! empty( $_POST['bftd_trust'] ) );
					return;
				}
				self::failed( $user );
				if ( 'expired' === $why )      $error = 'That code has expired. Press "Email me a new code".';
				elseif ( 'used_up' === $why )  $error = 'That code has had too many wrong tries. Press "Email me a new code".';
				elseif ( 'none' === $why )     $error = 'There is no code waiting. Press "Email me a new code".';
				elseif ( 'backup' === $mode )  $error = 'That backup code is not right, or it has been used.';
				else                           $error = 'That code is not right. Check it and try again.';
			}
		}

		$login['mode'] = $mode;
		$next = self::new_login( $uid, $login, (int) $login['started'] );
		self::render_challenge( $user, $next, $mode, $error, $note );
		self::halt();
	}

	/** A wrong code counts against the account and the address, as a wrong password does. */
	private static function failed( $user ) {
		do_action( 'wp_login_failed', $user->user_login, new WP_Error( 'bftd_2fa_failed', 'Wrong sign-in code.' ) );
		if ( 3 === BFTD_Hardening::hit( '2fa_fail|' . (int) $user->ID, 600 ) ) {
			self::log( $user->ID, '2fa_failed', 'Three wrong sign-in codes for this account within ten minutes.' );
		}
	}

	/** The code was right: the cookie, the normal sign-in hooks, and on to where they were going. */
	private static function finish( $user, $login, $trust ) {
		if ( $trust ) self::trust_browser( $user );
		delete_user_meta( $user->ID, self::M_EMAIL );

		wp_set_auth_cookie( $user->ID, ! empty( $login['remember'] ), is_ssl() );
		wp_set_current_user( $user->ID );
		do_action( 'wp_login', $user->user_login, $user );

		$requested = (string) $login['redirect'];
		$to        = $requested ? wp_validate_redirect( $requested, admin_url() ) : admin_url();
		$to        = apply_filters( 'login_redirect', $to, $requested, $user );

		if ( self::needs_setup( $user->ID ) ) {
			wp_safe_redirect( self::setup_url( $to ) );
			self::halt();
		}

		if ( ! empty( $login['interim'] ) && function_exists( 'login_header' ) ) {
			$GLOBALS['interim_login'] = 'success';
			login_header( '', '<p class="message">' . esc_html__( 'You have logged in successfully.' ) . '</p>' );
			echo '</div>';
			do_action( 'login_footer' );
			echo '</body></html>';
			self::halt();
		}

		// As wp-login.php does: somebody with nowhere to go and no use for
		// wp-admin goes to their profile.
		if ( ( empty( $to ) || 'wp-admin/' === $to || admin_url() === $to ) && ! $user->has_cap( 'edit_posts' ) ) {
			$to = $user->has_cap( 'read' ) ? admin_url( 'profile.php' ) : home_url();
		}
		wp_safe_redirect( $to );
		self::halt();
	}

	private static function styles() {
		?>
		<style>
			.bftd-2fa p{margin:0 0 14px;line-height:1.5}
			.bftd-2fa .bftd-2fa-code{font-size:24px;letter-spacing:.3em;text-align:center;font-family:'IBM Plex Mono',Consolas,monospace;width:100%;padding:6px}
			.bftd-2fa .bftd-2fa-alt{display:flex;flex-wrap:wrap;gap:8px 14px;margin-top:16px;padding-top:14px;border-top:1px solid #E2D9E6}
			.bftd-2fa .bftd-2fa-link{background:none;border:0;padding:0;color:#5F5769;text-decoration:underline;cursor:pointer;font-size:13px}
			.bftd-2fa .bftd-2fa-link:hover,.bftd-2fa .bftd-2fa-link:focus{color:#70567F}
			.bftd-2fa label.bftd-2fa-trust{display:flex;gap:8px;align-items:flex-start;font-size:13px;margin:4px 0 16px}
			.bftd-2fa .bftd-2fa-qr{text-align:center;margin:6px 0 12px}
			.bftd-2fa .bftd-2fa-qr svg{max-width:100%;height:auto}
			.bftd-2fa .bftd-2fa-key{font-family:'IBM Plex Mono',Consolas,monospace;font-size:14px;word-break:break-all;background:#F9F4F2;padding:8px;border-radius:4px;text-align:center}
			.bftd-2fa ol{margin:0 0 14px 18px}
			.bftd-2fa ol li{margin-bottom:6px;line-height:1.45}
			.bftd-2fa .bftd-2fa-codes{columns:2;font-family:'IBM Plex Mono',Consolas,monospace;font-size:15px;list-style:none;margin:0 0 14px;padding:0}
			.bftd-2fa .bftd-2fa-codes li{margin:0 0 6px}
			.bftd-2fa .submit{margin-top:6px}
			.bftd-2fa .bftd-2fa-actions{display:flex;flex-direction:column;gap:10px;margin-top:10px}
			@media print{#backtoblog,#nav,.bftd-2fa-noprint{display:none}}
		</style>
		<?php
	}

	/** The code screen, branded as the sign-in page is (BFTD_Brand styles wp-login.php). */
	public static function render_challenge( $user, $token, $mode, $error = '', $note = '' ) {
		$errors = new WP_Error();
		if ( $error ) $errors->add( 'bftd_2fa', esc_html( $error ) );
		$message = $note ? '<p class="message">' . esc_html( $note ) . '</p>' : '';
		$staff   = self::app_required( $user->ID );
		$title   = 'Enter your sign-in code';

		login_header( $title, $message, $errors );
		self::styles();
		?>
		<form class="bftd-2fa" name="bftd_2fa" id="loginform" action="<?php echo esc_url( add_query_arg( 'action', self::ACTION, wp_login_url() ) ); ?>" method="post" autocomplete="off">
			<input type="hidden" name="bftd_uid" value="<?php echo (int) $user->ID; ?>">
			<input type="hidden" name="bftd_token" value="<?php echo esc_attr( $token ); ?>">
			<?php if ( 'email' === $mode ) : ?>
				<p>We've emailed a 6-digit code to <strong><?php echo esc_html( self::mask_email( $user->user_email ) ); ?></strong>. It can take a minute to arrive; check your junk folder too.</p>
				<?php if ( $staff ) : ?><p>Staff accounts sign in with an authenticator app. After this code you will be asked to set one up.</p><?php endif; ?>
				<label for="bftd_code">Code from the email</label>
			<?php elseif ( 'backup' === $mode ) : ?>
				<p>Type one of the backup codes you saved when you set up your app. Each one works once.</p>
				<label for="bftd_code">Backup code</label>
			<?php else : ?>
				<p>Open your authenticator app and type the 6-digit code it shows for Brilliant Futures.</p>
				<label for="bftd_code">Code from your app</label>
			<?php endif; ?>
			<input type="text" name="bftd_code" id="bftd_code" class="input bftd-2fa-code" value="" size="12"
				inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 \-]*"
				maxlength="<?php echo 'backup' === $mode ? 11 : 7; ?>" required autofocus
				aria-describedby="bftd_code_help">
			<p id="bftd_code_help" class="screen-reader-text"><?php echo 'backup' === $mode ? 'Ten digits, with or without the dash.' : 'Six digits.'; ?></p>
			<?php if ( self::trust_days( $user ) ) : ?>
				<label class="bftd-2fa-trust" for="bftd_trust">
					<input type="checkbox" name="bftd_trust" id="bftd_trust" value="1" checked>
					<span>Trust this browser for <?php echo (int) self::trust_days( $user ); ?> days, so it doesn't ask for a code. Untick this on a shared or public computer.</span>
				</label>
			<?php endif; ?>
			<p class="submit"><button type="submit" name="bftd_do" value="verify" class="button button-primary button-large">Sign in</button></p>
			<div class="bftd-2fa-alt">
				<?php if ( 'email' === $mode ) : ?>
					<button type="submit" name="bftd_do" value="resend" class="bftd-2fa-link" formnovalidate>Email me a new code</button>
				<?php elseif ( 'backup' === $mode ) : ?>
					<button type="submit" name="bftd_do" value="use_app" class="bftd-2fa-link" formnovalidate>Use a code from my app</button>
				<?php else : ?>
					<button type="submit" name="bftd_do" value="use_backup" class="bftd-2fa-link" formnovalidate>Use a backup code</button>
				<?php endif; ?>
				<a class="bftd-2fa-link" href="<?php echo esc_url( wp_login_url() ); ?>">Start again</a>
			</div>
			<?php if ( 'email' !== $mode ) : ?>
				<p style="margin-top:14px;font-size:12px;color:#5F5769">Lost your phone and your backup codes? Contact Brilliant Futures Tutoring and we can reset it.</p>
			<?php endif; ?>
		</form>
		<?php
		login_footer( 'bftd_code' );
	}

	/* ------------------------------------------------------------------ */
	/* Setting up the app                                                  */
	/* ------------------------------------------------------------------ */

	public static function setup_url( $redirect = '' ) {
		$args = array( 'action' => self::SETUP_ACTION );
		if ( $redirect ) $args['redirect_to'] = rawurlencode( $redirect );
		return add_query_arg( $args, wp_login_url() );
	}

	private static function default_after( $user_id ) {
		return BFTD_Roles::is_staff( $user_id ) ? admin_url() : ( class_exists( 'BFTD_Dashboard' ) ? BFTD_Dashboard::url() : home_url() );
	}

	/**
	 * wp-login.php?action=bftd_2fa_setup, for anybody signed in: put an app
	 * on the account, replace it, get new backup codes, or (families) go back
	 * to emailed codes. Staff without an app are sent here and kept here.
	 */
	public static function setup_screen() {
		$user = wp_get_current_user();
		if ( ! $user || ! $user->ID ) {
			wp_safe_redirect( wp_login_url( self::setup_url() ) );
			self::halt();
		}
		$uid    = (int) $user->ID;
		$after  = self::req( 'redirect_to' );
		$after  = $after ? wp_validate_redirect( $after, self::default_after( $uid ) ) : self::default_after( $uid );
		$forced = self::needs_setup( $uid );
		$error  = '';
		$note   = '';
		$codes  = array();

		if ( self::off() ) {
			login_header( 'Two-step sign-in', '<p class="message">Two-step sign-in is switched off on this site for now.</p>' );
			echo '<p><a class="button button-primary" href="' . esc_url( $after ) . '">Continue</a></p>';
			login_footer();
			self::halt();
		}
		// Never asked to enrol (1.227.4).
		if ( self::sso_only( $uid ) ) {
			login_header( 'Two-step sign-in', '<p class="message">This account signs in through GridPane single sign-on. Password sign-in and two-step sign-in are off for it.</p>' );
			echo '<p><a class="button button-primary" href="' . esc_url( $after ) . '">Continue</a></p>';
			login_footer();
			self::halt();
		}

		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) {
			$do = self::req( 'bftd_do' );
			if ( ! wp_verify_nonce( self::req( '_bftd_2fa' ), self::SETUP_ACTION . '_' . $uid ) ) {
				$error = 'That form was out of date. Please try again.';
			} elseif ( 'confirm' === $do ) {
				$had = self::has_app( $uid );
				if ( BFTD_Hardening::hit( '2fa_setup|' . $uid, self::TRIES_WINDOW ) > 20 ) {
					$error = 'Too many tries. Please wait a few minutes and try again.';
				} elseif ( ! self::pending_code_ok( $uid, self::req( 'bftd_code' ) ) ) {
					// The new app's code is checked first, so a typing slip does not use up the proof below.
					$error = 'That code did not match. Check the app is showing the code for Brilliant Futures, and that your phone\'s clock is set automatically, then try the newest code.';
				} elseif ( $had && true !== ( $proof = self::prove_current( $user, self::req( 'bftd_current' ), 'replace the authenticator app' ) ) ) {
					$error = self::proof_error( $proof );
				} elseif ( self::enrol( $uid, self::req( 'bftd_code' ) ) ) {
					$codes = self::new_backup_codes( $uid );
					$forced = false;
				} else {
					$error = 'That code did not match. Please try the newest code.';
				}
			} elseif ( 'backup_new' === $do && self::has_app( $uid ) ) {
				$proof = self::prove_current( $user, self::req( 'bftd_current' ), 'make new backup codes', false );
				if ( true === $proof ) {
					$codes = self::new_backup_codes( $uid );
					self::log( $uid, '2fa_backup_new', 'Made new backup codes, confirmed with a code from their app; the old ones no longer work.' );
				} else {
					$error = self::proof_error( $proof, false );
				}
			} elseif ( 'app_off' === $do && self::has_app( $uid ) && ! self::app_required( $uid ) ) {
				$proof = self::prove_current( $user, self::req( 'bftd_current' ), 'turn the authenticator app off' );
				if ( true === $proof ) {
					self::remove_app( $uid );
					self::log( $uid, '2fa_app_off', 'Stopped using an authenticator app (confirmed with a current code); sign-in codes are emailed again.' );
					$note = 'Done. From now on we will email you a code when you sign in.';
				} else {
					$error = self::proof_error( $proof );
				}
			}
		}

		login_header( $codes ? 'Your backup codes' : 'Two-step sign-in', $note ? '<p class="message">' . esc_html( $note ) . '</p>' : '', $error ? new WP_Error( 'bftd_2fa', esc_html( $error ) ) : null );
		self::styles();
		$nonce = wp_create_nonce( self::SETUP_ACTION . '_' . $uid );
		$form  = esc_url( add_query_arg( array( 'action' => self::SETUP_ACTION ), wp_login_url() ) );

		if ( $codes ) {
			?>
			<div class="bftd-2fa" id="loginform" style="padding-bottom:26px">
				<p><strong>Your authenticator app is set up.</strong></p>
				<p>Keep these backup codes somewhere safe, away from your phone: printed, or in a password manager. If you lose your phone, each one signs you in once. You will not see them again.</p>
				<ul class="bftd-2fa-codes" aria-label="Backup codes">
					<?php foreach ( $codes as $c ) echo '<li>' . esc_html( $c ) . '</li>'; ?>
				</ul>
				<div class="bftd-2fa-actions bftd-2fa-noprint">
					<button type="button" class="button" onclick="window.print()">Print these codes</button>
					<a class="button button-primary" href="<?php echo esc_url( $after ); ?>">I've saved them. Continue</a>
				</div>
			</div>
			<?php
			login_footer();
			self::halt();
		}

		$has     = self::has_app( $uid );
		$replace = ! empty( $_GET['replace'] ) || ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) && 'confirm' === self::req( 'bftd_do' ) );

		if ( $has && ! $replace ) {
			$since = (int) get_user_meta( $uid, self::M_SINCE, true );
			?>
			<div class="bftd-2fa" id="loginform" style="padding-bottom:26px">
				<p>You sign in with a code from your authenticator app<?php echo $since ? ', set up ' . esc_html( BFTD_Time::format( 'j F Y', $since ) ) : ''; ?>. You have <?php echo (int) self::backup_left( $uid ); ?> unused backup codes.</p>
				<div class="bftd-2fa-actions">
					<a class="button" href="<?php echo esc_url( add_query_arg( array( 'action' => self::SETUP_ACTION, 'replace' => 1, 'redirect_to' => rawurlencode( $after ) ), wp_login_url() ) ); ?>">Move to a new phone or app</a>
					<form method="post" action="<?php echo $form; ?>">
						<input type="hidden" name="_bftd_2fa" value="<?php echo esc_attr( $nonce ); ?>">
						<input type="hidden" name="redirect_to" value="<?php echo esc_attr( $after ); ?>">
						<label for="bftd_current_new" style="font-size:13px">Code from your app</label>
						<input type="text" name="bftd_current" id="bftd_current_new" class="input" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="7" required>
						<button type="submit" name="bftd_do" value="backup_new" class="button" style="width:100%">Make new backup codes</button>
					</form>
					<?php if ( ! self::app_required( $uid ) ) : ?>
						<form method="post" action="<?php echo $form; ?>" onsubmit="return confirm('Stop using the app? We will email you a code each time you sign in instead.');">
							<input type="hidden" name="_bftd_2fa" value="<?php echo esc_attr( $nonce ); ?>">
							<input type="hidden" name="redirect_to" value="<?php echo esc_attr( $after ); ?>">
							<label for="bftd_current_off" style="font-size:13px">Code from your app, or a backup code</label>
							<input type="text" name="bftd_current" id="bftd_current_off" class="input" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 \-]*" maxlength="11" required>
							<button type="submit" name="bftd_do" value="app_off" class="button" style="width:100%">Stop using the app, email me codes instead</button>
						</form>
					<?php endif; ?>
					<a class="button button-primary" href="<?php echo esc_url( $after ); ?>">Done</a>
				</div>
			</div>
			<?php
			login_footer();
			self::halt();
		}

		$secret = self::pending_secret( $uid );
		if ( '' === $secret ) {
			echo '<div id="login_error" class="notice notice-error"><p>This server cannot store an authenticator key safely (it has neither sodium nor OpenSSL). Please contact Stormwerx Digital.</p></div>';
			login_footer();
			self::halt();
		}
		$b32 = BFTD_TOTP::base32_encode( $secret );
		$uri = BFTD_TOTP::uri( $b32, $user->user_email ? $user->user_email : $user->user_login, 'Brilliant Futures' );
		?>
		<form class="bftd-2fa" id="loginform" method="post" action="<?php echo $form; ?>" autocomplete="off">
			<input type="hidden" name="_bftd_2fa" value="<?php echo esc_attr( $nonce ); ?>">
			<input type="hidden" name="redirect_to" value="<?php echo esc_attr( $after ); ?>">
			<?php if ( $forced ) : ?>
				<p><strong>Staff accounts sign in with an authenticator app.</strong> Set one up now; the portal and the dashboard open once it's done.</p>
			<?php else : ?>
				<p>Use a code from an app on your phone instead of an emailed one.</p>
			<?php endif; ?>
			<ol>
				<li>Install an authenticator app on your phone, such as Google Authenticator, Microsoft Authenticator or 1Password.</li>
				<li>In the app, add an account and scan this code.</li>
			</ol>
			<div class="bftd-2fa-qr"><?php echo BFTD_QR::svg( $uri, 4, 'QR code to add Brilliant Futures to your authenticator app' ); // phpcs:ignore WordPress.Security.EscapeOutput -- built here, digits and fixed markup only ?></div>
			<p style="font-size:13px">Can't scan it? Choose "enter a setup key" in the app and type this key (time based):</p>
			<p class="bftd-2fa-key" aria-label="Setup key"><?php echo esc_html( trim( chunk_split( $b32, 4, ' ' ) ) ); ?></p>
			<ol start="3"><li>Type the 6-digit code the app now shows.</li></ol>
			<label for="bftd_code">Code from your app</label>
			<input type="text" name="bftd_code" id="bftd_code" class="input bftd-2fa-code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="7" required>
			<?php if ( $has ) : ?>
				<label for="bftd_current">And a code from the app you use now, or one of your backup codes</label>
				<input type="text" name="bftd_current" id="bftd_current" class="input" inputmode="numeric" autocomplete="off" pattern="[0-9 \-]*" maxlength="11" required>
				<p style="font-size:12px;color:#5F5769">Lost the old phone and your backup codes? Contact Brilliant Futures Tutoring and we can reset it.</p>
			<?php endif; ?>
			<p class="submit"><button type="submit" name="bftd_do" value="confirm" class="button button-primary button-large">Turn it on</button></p>
			<div class="bftd-2fa-alt">
				<?php if ( ! $forced ) : ?><a class="bftd-2fa-link" href="<?php echo esc_url( $after ); ?>">Not now</a><?php endif; ?>
				<a class="bftd-2fa-link" href="<?php echo esc_url( wp_logout_url() ); ?>">Sign out</a>
			</div>
		</form>
		<?php
		login_footer( 'bftd_code' );
		self::halt();
	}

	/* ------------------------------------------------------------------ */
	/* Staff without an app are held at the set up screen                  */
	/* ------------------------------------------------------------------ */

	/** The person really signed in: the staff member, while they "View as client". */
	private static function real_user() {
		if ( class_exists( 'BFTD_View_As' ) && BFTD_View_As::active() ) return BFTD_View_As::viewer_id();
		return get_current_user_id();
	}

	private static function here() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		return $uri ? home_url( $uri ) : '';
	}

	public static function gate_admin() {
		$uid = self::real_user();
		if ( ! $uid || ! self::needs_setup( $uid ) ) return;
		if ( wp_doing_ajax() ) wp_die( -1, 403 );
		wp_safe_redirect( self::setup_url( is_admin() && ! wp_doing_ajax() ? self::here() : '' ) );
		self::halt();
	}

	public static function gate_front() {
		$uid = self::real_user();
		if ( ! $uid || ! self::needs_setup( $uid ) ) return;
		wp_safe_redirect( self::setup_url( self::here() ) );
		self::halt();
	}

	public static function gate_rest( $result ) {
		if ( ! empty( $result ) ) return $result;
		$uid = get_current_user_id();
		if ( ! $uid || ! self::needs_setup( $uid ) ) return $result;
		return new WP_Error( 'bftd_2fa_setup', 'Set up your authenticator app first.', array( 'status' => 403 ) );
	}

	/* ------------------------------------------------------------------ */
	/* Reset, for managers                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * May the person here reset this account's two-step sign-in? A manager,
	 * for an account they may edit (so below their own rank), never their
	 * own; a staff account only by an administrator.
	 */
	public static function may_reset( $user_id ) {
		$user_id = (int) $user_id;
		$me      = get_current_user_id();
		if ( ! $user_id || ! $me || $user_id === $me || ! get_userdata( $user_id ) ) return false;
		if ( ! BFTD_Roles::can_manage( $me ) || ! current_user_can( 'edit_user', $user_id ) ) return false;
		if ( BFTD_Roles::is_staff( $user_id ) && ! BFTD_Roles::is_administrator( $me ) ) return false;
		return true;
	}

	/** Everything off the account: app, backup codes, waiting codes and every trusted browser. */
	public static function reset( $user_id ) {
		$user_id = (int) $user_id;
		foreach ( array( self::M_SECRET, self::M_LAST, self::M_SINCE, self::M_BACKUP, self::M_SETUP, self::M_EMAIL, self::M_LOGIN ) as $k ) delete_user_meta( $user_id, $k );
		self::forget_browsers( $user_id );
		self::$need = array();
		$u   = get_userdata( $user_id );
		$who = $u ? $u->display_name : 'An account';
		self::log( $user_id, '2fa_reset', $who . '\'s two-step sign-in was reset. ' . ( self::app_required( $user_id ) ? 'They will be asked to set up an authenticator app at their next sign in.' : 'They will get an emailed code at their next sign in.' ), get_current_user_id() );
		return true;
	}

	public static function reset_link( $user_id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::RESET_ACTION . '&user=' . (int) $user_id ), self::RESET_ACTION . '_' . (int) $user_id );
	}

	public static function handle_reset() {
		$uid = isset( $_GET['user'] ) ? absint( $_GET['user'] ) : 0;
		check_admin_referer( self::RESET_ACTION . '_' . $uid );
		if ( ! self::may_reset( $uid ) ) wp_die( 'You cannot reset this person\'s two-step sign-in.', 403 );
		self::reset( $uid );
		// Said by the address, not a stored flash, so other pages read nothing for it.
		wp_safe_redirect( add_query_arg( 'bftd_2fa_reset', 1, wp_get_referer() ? wp_get_referer() : admin_url( 'users.php' ) ) );
		self::halt();
	}

	public static function row_action( $actions, $user ) {
		if ( self::off() || ! $user || ! self::may_reset( $user->ID ) ) return $actions;
		if ( ! self::has_app( $user->ID ) && ! self::browsers( $user->ID ) ) return $actions;
		$actions[ self::RESET_ACTION ] = '<a href="' . esc_url( self::reset_link( $user->ID ) ) . '" onclick="return confirm(\'Reset two-step sign-in for this account? Their app and backup codes stop working and no browser is trusted.\');">Reset two-step sign-in</a>';
		return $actions;
	}

	public static function profile_panel( $user ) {
		if ( ! $user || ! $user->ID ) return;
		$own = (int) $user->ID === get_current_user_id();
		if ( ! $own && ! BFTD_Roles::is_staff() ) return;
		$app      = self::has_app( $user->ID );
		$browsers = self::browsers( $user->ID );
		$fmt      = get_option( 'date_format' ) ? get_option( 'date_format' ) : 'j F Y';
		echo '<h2 id="bftd-2fa">Two-step sign-in</h2><table class="form-table" role="presentation"><tr><th scope="row">How ' . ( $own ? 'you sign in' : 'they sign in' ) . '</th><td>';
		$sso = self::sso_only( $user->ID );
		if ( $sso ) {
			echo '<p><strong>SSO-only.</strong> Signs in through GridPane single sign-on. Password sign-in and two-step sign-in are off for this account.</p>';
		} elseif ( self::off() ) {
			echo '<p><strong style="color:#b32d2e">Switched off for everyone</strong> (BFTD_2FA_OFF in wp-config.php).</p>';
		} elseif ( $app ) {
			$since = (int) get_user_meta( $user->ID, self::M_SINCE, true );
			echo '<p>Password and a code from an authenticator app' . ( $since ? ', since ' . esc_html( BFTD_Time::format( $fmt, $since ) ) : '' ) . '. ' . (int) self::backup_left( $user->ID ) . ' backup codes left.</p>';
		} elseif ( self::app_required( $user->ID ) ) {
			echo '<p><strong>No authenticator app yet.</strong> Staff need one; ' . ( $own ? 'you' : 'they' ) . ' will be asked to set it up at the next sign in.</p>';
		} else {
			echo '<p>Password and a 6-digit code emailed to ' . esc_html( $user->user_email ) . '.</p>';
		}
		if ( $browsers ) {
			echo '<p class="description">Trusted browsers (no code asked):</p><ul style="margin-top:4px">';
			foreach ( $browsers as $b ) echo '<li>' . esc_html( $b['ua'] . ', from ' . BFTD_Time::format( $fmt, (int) $b['at'] ) . ' until ' . BFTD_Time::format( $fmt, (int) $b['exp'] ) ) . '</li>';
			echo '</ul>';
		}
		if ( $own && ! self::off() && ! $sso ) {
			echo '<p><a class="button" href="' . esc_url( self::setup_url( admin_url( 'profile.php#bftd-2fa' ) ) ) . '">' . ( $app ? 'Manage your authenticator app' : 'Set up an authenticator app' ) . '</a></p>';
		}
		if ( ! $own && self::may_reset( $user->ID ) && ( $app || $browsers ) ) {
			echo '<p><a class="button" href="' . esc_url( self::reset_link( $user->ID ) ) . '" onclick="return confirm(\'Reset two-step sign-in for this account? Their app and backup codes stop working and no browser is trusted.\');">Reset two-step sign-in</a></p>'
				. '<p class="description">For a lost phone. ' . ( self::app_required( $user->ID ) ? 'They set up a new app at their next sign in.' : 'They go back to emailed codes.' ) . '</p>';
		}
		echo '</td></tr>';
		// SSO-only (1.227.4): the checkbox for a full administrator, the state for anyone else who sees this.
		if ( self::may_mark_sso( $user->ID ) ) {
			echo '<tr><th scope="row">SSO-only</th><td><input type="hidden" name="_' . esc_attr( self::SSO_FIELD ) . '" value="' . esc_attr( wp_create_nonce( self::SSO_FIELD . '_' . (int) $user->ID ) ) . '">'
				. '<label for="' . esc_attr( self::SSO_FIELD ) . '"><input type="checkbox" name="' . esc_attr( self::SSO_FIELD ) . '" id="' . esc_attr( self::SSO_FIELD ) . '" value="1"' . checked( self::sso_marked( $user->ID ), true, false ) . '> '
				. 'SSO-only: signs in through GridPane; password sign-in and two-step are off for this account</label>'
				. '<p class="description">For the account GridPane\'s one-click wp-admin login signs in as (the user ID in the site\'s wpadmin_id.env on the server; by default the lowest ID). Its password is refused everywhere and lost password sends nothing.</p>';
			if ( ! self::sso_marked( $user->ID ) && $sso ) echo '<p class="description">Also SSO-only through BFTD_SSO_ONLY_USERS in wp-config.php or the bftd_sso_only filter.</p>';
			if ( self::sso_off() ) echo '<p class="description" style="color:#b32d2e">BFTD_SSO_ONLY_OFF is set in wp-config.php: every SSO-only mark is ignored for now.</p>';
			echo '</td></tr>';
		}
		echo '</table>';
	}

	public static function notices() {
		if ( ! empty( $_GET['bftd_2fa_reset'] ) && BFTD_Roles::can_manage() ) {
			echo '<div class="notice notice-success is-dismissible"><p>Two-step sign-in was reset. Their app and backup codes no longer work, and no browser skips the code.</p></div>';
		}
		if ( self::off() && BFTD_Roles::can_manage() ) {
			echo '<div class="notice notice-error"><p><strong>Two-step sign-in is switched off</strong> (BFTD_2FA_OFF in wp-config.php). Anyone with a password can sign in. Remove that line to switch it back on.</p></div>';
		}
		if ( self::sso_off() && BFTD_Roles::is_administrator() ) {
			echo '<div class="notice notice-error"><p><strong>SSO-only marks are ignored</strong> (BFTD_SSO_ONLY_OFF in wp-config.php). Accounts marked SSO-only can sign in with their password, and two-step sign-in applies to them, until that line is removed.</p></div>';
		}
	}

	/* ------------------------------------------------------------------ */
	/* The portal's Setup screen, and Settings                             */
	/* ------------------------------------------------------------------ */

	/** A family's own card on the portal's Setup screen. Not in a staff view, a preview or "View as". */
	public static function portal_card() {
		$uid = get_current_user_id();
		if ( ! $uid || self::off() || BFTD_Roles::is_staff( $uid ) || ! self::required( $uid ) ) return;
		if ( class_exists( 'BFTD_View_As' ) && BFTD_View_As::active() ) return;
		if ( class_exists( 'BFTD_Preview' ) && BFTD_Preview::active() ) return;
		$back = class_exists( 'BFTD_Dashboard' ) ? add_query_arg( 'screen', BFTD_Schema::SCREEN_SETUP, BFTD_Dashboard::url() ) : home_url();
		echo '<div class="bf-card bf-2fa-card"><h3>Two-step sign-in</h3>';
		if ( self::has_app( $uid ) ) {
			echo '<p>You sign in with your password and a code from your authenticator app. ' . (int) self::backup_left( $uid ) . ' backup codes left.</p>'
				. '<p><a class="bf-btn bf-btn-ghost" href="' . esc_url( self::setup_url( $back ) ) . '">Manage your app</a></p>';
		} else {
			echo '<p>When you sign in, we email you a 6-digit code. If you would rather, you can use an authenticator app on your phone instead.</p>'
				. '<p><a class="bf-btn bf-btn-ghost" href="' . esc_url( self::setup_url( $back ) ) . '">Use an authenticator app</a></p>';
		}
		echo '</div>';
	}

	/** The short status block on Settings, Login page. */
	public static function settings_section() {
		$sso     = self::sso_accounts();
		// SSO-only staff are not "still to set up an app" (1.227.4).
		$staff   = array_values( array_diff( array_map( 'intval', get_users( array( 'role__in' => BFTD_Roles::staff_roles(), 'fields' => 'ID' ) ) ), $sso ) );
		$with    = array_filter( $staff, array( __CLASS__, 'has_app' ) );
		$without = array_diff( $staff, $with );
		$fam_app = (int) count( array_diff( get_users( array( 'meta_key' => self::M_SECRET, 'meta_compare' => 'EXISTS', 'fields' => 'ID' ) ), $staff ) );
		?>
		<h2>Two-step sign-in</h2>
		<table class="form-table" role="presentation">
			<tr><th scope="row">Status</th><td>
				<?php if ( self::off() ) : ?>
					<strong style="color:#b32d2e">Off for everyone.</strong> <code>BFTD_2FA_OFF</code> is set in wp-config.php. Remove it to switch it back on.
				<?php else : ?>
					On for everyone who signs in. Families get a code by email; staff use an authenticator app. A browser can be trusted for <?php echo (int) self::trust_days(); ?> days.
				<?php endif; ?>
			</td></tr>
			<tr><th scope="row">Staff with an app</th><td>
				<?php echo (int) count( $with ) . ' of ' . (int) count( $staff ); ?>
				<?php if ( $without ) : ?>
					<p class="description">Not yet: <?php echo esc_html( implode( ', ', array_map( function ( $id ) { $u = get_userdata( $id ); return $u ? $u->display_name : '#' . $id; }, $without ) ) ); ?>. They set one up at their next sign in.</p>
				<?php endif; ?>
			</td></tr>
			<tr><th scope="row">Families using an app</th><td><?php echo (int) $fam_app; ?> <span class="description">(the rest get emailed codes)</span></td></tr>
			<tr><th scope="row">SSO-only accounts</th><td>
				<?php if ( self::sso_off() ) : ?>
					<strong style="color:#b32d2e">Ignored.</strong> <code>BFTD_SSO_ONLY_OFF</code> is set in wp-config.php: accounts marked SSO-only sign in with their password and two-step sign-in. Remove it once you are back in.
				<?php elseif ( $sso ) : ?>
					<?php echo esc_html( implode( ', ', array_map( function ( $id ) { $u = get_userdata( $id ); return $u ? $u->display_name . ' (' . $u->user_login . ')' : '#' . $id; }, $sso ) ) ); ?>
					<p class="description">These sign in only through GridPane's one-click wp-admin login. Their password is refused everywhere and two-step sign-in does not apply to them. The GridPane account itself must have two-factor on.</p>
					<?php
					$admins = array_map( 'intval', get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) ) );
					if ( $admins && ! array_diff( $admins, $sso ) ) :
					?>
						<p class="description"><strong>Every administrator is SSO-only.</strong> They can only sign in through GridPane. <code>BFTD_2FA_OFF</code> does not bring their password back; if GridPane cannot be reached, <code>define( 'BFTD_SSO_ONLY_OFF', true );</code> in wp-config.php ignores every SSO-only mark until it is removed.</p>
					<?php endif; ?>
				<?php else : ?>
					None. <span class="description">Mark the account GridPane's one-click login signs in as (the user ID in the site's wpadmin_id.env; by default the lowest ID) on its profile.</span>
				<?php endif; ?>
			</td></tr>
		</table>
		<p class="description">Emergency switch: <code>define( 'BFTD_2FA_OFF', true );</code> in wp-config.php turns the second step off for everyone until it is removed. A lost phone is better fixed with "Reset two-step sign-in" on the person's profile.</p>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Privacy                                                             */
	/* ------------------------------------------------------------------ */

	/** For Export Personal Data: how they sign in and their trusted browsers. Never a key or a code. */
	public static function export_data( $user_id ) {
		$fmt  = 'Y-m-d';
		if ( self::sso_only( $user_id ) ) {
			// (1.227.4)
			return array( array( 'name' => 'How you sign in', 'value' => 'GridPane single sign-on only; password sign-in and two-step sign-in are off' ) );
		}
		$rows = array( array( 'name' => 'Second step', 'value' => self::has_app( $user_id ) ? 'Authenticator app' : 'Code by email' ) );
		if ( self::has_app( $user_id ) ) {
			$since = (int) get_user_meta( $user_id, self::M_SINCE, true );
			if ( $since ) $rows[] = array( 'name' => 'App set up', 'value' => gmdate( $fmt, $since ) );
			$rows[] = array( 'name' => 'Backup codes left', 'value' => (string) self::backup_left( $user_id ) );
		}
		foreach ( self::browsers( $user_id ) as $i => $b ) {
			$rows[] = array( 'name' => 'Trusted browser ' . ( $i + 1 ), 'value' => $b['ua'] . ', ' . gmdate( $fmt, (int) $b['at'] ) . ' to ' . gmdate( $fmt, (int) $b['exp'] ) );
		}
		return $rows;
	}

	/** For Erase Personal Data: trusted browsers and waiting codes go; the app stays, to keep the account safe. */
	public static function erase_data( $user_id ) {
		$had = (bool) self::browsers( $user_id ) || get_user_meta( $user_id, self::M_EMAIL, true ) || get_user_meta( $user_id, self::M_LOGIN, true );
		self::forget_browsers( $user_id );
		delete_user_meta( $user_id, self::M_EMAIL );
		delete_user_meta( $user_id, self::M_LOGIN );
		return array( 'removed' => $had, 'retained' => self::has_app( $user_id ) );
	}

	/* ------------------------------------------------------------------ */

	/** To the activity log. Never a code, a key or a token. */
	private static function log( $user_id, $event, $summary, $actor = null ) {
		if ( ! class_exists( 'BFTD_Audit' ) ) return;
		BFTD_Audit::log( $event, array( 'actor_id' => null === $actor ? (int) $user_id : (int) $actor, 'summary' => $summary ) );
	}
}
