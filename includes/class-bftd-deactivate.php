<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Turning someone's access off without deleting them (Karl, 1.225.0: "we
 * need an easy way to deactivate access for a user without deleting them").
 *
 * A deactivated account keeps everything: its role, its links to students,
 * every report, message and the activity log. It simply cannot be used. It
 * cannot sign in, by any route, and anybody signed in as it is signed out at
 * once; a password reset is refused; and the portal sends it no email.
 * Reactivating gives it all back exactly as it was.
 *
 * Deactivate and Reactivate are on the Users list (row and bulk actions) and
 * on the person's profile, for Tutor Managers and above, and only for an
 * account they may edit: the rank rule already stops anyone touching an
 * account at or above their own. Nobody can deactivate themselves.
 */
class BFTD_Deactivate {

	const META    = '_bftd_deactivated';     // when, as a timestamp
	const BY      = '_bftd_deactivated_by';  // who did it
	const ACTION  = 'bftd_toggle_access';
	const COLUMN  = 'bftd_access';
	const VIEW    = 'bftd_access';

	public static function init() {
		// The account cannot be used, however someone tries.
		add_filter( 'authenticate', array( __CLASS__, 'refuse_sign_in' ), 100, 1 );
		add_filter( 'determine_current_user', array( __CLASS__, 'refuse_session' ), 100 );
		add_filter( 'allow_password_reset', array( __CLASS__, 'refuse_reset' ), 10, 2 );

		// The Users list.
		add_filter( 'manage_users_columns', array( __CLASS__, 'add_column' ), 25 );
		add_filter( 'manage_users_custom_column', array( __CLASS__, 'render_column' ), 10, 3 );
		add_filter( 'user_row_actions', array( __CLASS__, 'row_action' ), 10, 2 );
		add_filter( 'bulk_actions-users', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-users', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_filter( 'views_users', array( __CLASS__, 'views' ) );
		add_action( 'pre_get_users', array( __CLASS__, 'filter_list' ) );

		// The profile.
		add_action( 'edit_user_profile', array( __CLASS__, 'profile_panel' ), 1 );

		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_one' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/* ------------------------------------------------------------------ */
	/* State                                                               */
	/* ------------------------------------------------------------------ */

	public static function is_deactivated( $user_id ) {
		return $user_id && (int) get_user_meta( (int) $user_id, self::META, true ) > 0;
	}

	/** When it was turned off, or 0. */
	public static function since( $user_id ) {
		return (int) get_user_meta( (int) $user_id, self::META, true );
	}

	/**
	 * May the person here turn this account off or on? Tutor Managers and
	 * above, for an account they may edit (so below their own rank), never
	 * their own.
	 */
	public static function may_toggle( $user_id ) {
		$user_id = (int) $user_id;
		$me      = get_current_user_id();
		if ( ! $user_id || ! $me || $user_id === $me ) return false;
		if ( ! get_userdata( $user_id ) ) return false;
		return BFTD_Roles::can_manage( $me ) && current_user_can( 'edit_user', $user_id );
	}

	public static function deactivate( $user_id ) {
		$user_id = (int) $user_id;
		if ( self::is_deactivated( $user_id ) ) return false;
		update_user_meta( $user_id, self::META, time() );
		update_user_meta( $user_id, self::BY, get_current_user_id() );
		// Signed out everywhere, now.
		if ( class_exists( 'WP_Session_Tokens' ) ) WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		// And no browser stays trusted to skip the sign-in code (1.227.0).
		if ( class_exists( 'BFTD_Two_Factor' ) ) BFTD_Two_Factor::forget_browsers( $user_id );
		self::log( $user_id, 'user_deactivated', 'was deactivated. They cannot sign in, and nothing is sent to them.' );
		return true;
	}

	public static function reactivate( $user_id ) {
		$user_id = (int) $user_id;
		if ( ! self::is_deactivated( $user_id ) ) return false;
		delete_user_meta( $user_id, self::META );
		delete_user_meta( $user_id, self::BY );
		self::log( $user_id, 'user_reactivated', 'was reactivated. They can sign in again.' );
		return true;
	}

	private static function log( $user_id, $event, $what ) {
		if ( ! class_exists( 'BFTD_Audit' ) ) return;
		$u = get_userdata( $user_id );
		BFTD_Audit::log( $event, array( 'summary' => ( $u ? $u->display_name : 'An account' ) . ' ' . $what ) );
	}

	/* ------------------------------------------------------------------ */
	/* Refusing the account                                                */
	/* ------------------------------------------------------------------ */

	const REFUSED = 'This account has been deactivated. Please contact Brilliant Futures Tutoring if you think this is a mistake.';

	public static function refuse_sign_in( $user ) {
		if ( $user instanceof WP_User && self::is_deactivated( $user->ID ) ) {
			return new WP_Error( 'bftd_deactivated', self::REFUSED );
		}
		return $user;
	}

	/** Whatever signed them in (a cookie, an app password), they are nobody. */
	public static function refuse_session( $user_id ) {
		return ( $user_id && self::is_deactivated( $user_id ) ) ? 0 : $user_id;
	}

	public static function refuse_reset( $allow, $user_id ) {
		return self::is_deactivated( $user_id ) ? new WP_Error( 'bftd_deactivated', self::REFUSED ) : $allow;
	}

	/** The email this address belongs to is a deactivated account's. */
	public static function is_deactivated_email( $email ) {
		$u = $email ? get_user_by( 'email', (string) $email ) : false;
		return $u && self::is_deactivated( $u->ID );
	}

	/* ------------------------------------------------------------------ */
	/* The Users list                                                      */
	/* ------------------------------------------------------------------ */

	public static function link( $user_id, $do ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&do=' . $do . '&user=' . (int) $user_id ), self::ACTION . '_' . (int) $user_id );
	}

	public static function add_column( $cols ) {
		if ( ! BFTD_Roles::is_staff() ) return $cols;
		$cols[ self::COLUMN ] = 'Access';
		return $cols;
	}

	public static function render_column( $out, $column, $user_id ) {
		if ( self::COLUMN !== $column ) return $out;
		if ( ! self::is_deactivated( $user_id ) ) return 'Active';
		return '<strong style="color:#b32d2e">Deactivated</strong><br><span class="description">'
			. esc_html( BFTD_Time::format( get_option( 'date_format' ) ? get_option( 'date_format' ) : 'j F Y', self::since( $user_id ) ) ) . '</span>';
	}

	public static function row_action( $actions, $user ) {
		if ( ! $user || ! self::may_toggle( $user->ID ) ) return $actions;
		if ( self::is_deactivated( $user->ID ) ) {
			$actions[ self::ACTION ] = '<a href="' . esc_url( self::link( $user->ID, 'on' ) ) . '">Reactivate</a>';
		} else {
			$actions[ self::ACTION ] = '<a href="' . esc_url( self::link( $user->ID, 'off' ) ) . '" style="color:#b32d2e" onclick="return confirm(\'Deactivate this account? They will be signed out and cannot sign in until it is reactivated. Nothing is deleted.\');">Deactivate</a>';
		}
		return $actions;
	}

	public static function bulk_actions( $actions ) {
		if ( BFTD_Roles::can_manage() ) {
			$actions['bftd_deactivate'] = 'Deactivate';
			$actions['bftd_reactivate'] = 'Reactivate';
		}
		return $actions;
	}

	public static function handle_bulk( $redirect, $action, $user_ids ) {
		if ( ! in_array( $action, array( 'bftd_deactivate', 'bftd_reactivate' ), true ) ) return $redirect;
		$done = 0;
		$skipped = 0;
		foreach ( (array) $user_ids as $uid ) {
			$uid = (int) $uid;
			if ( ! self::may_toggle( $uid ) ) { $skipped++; continue; }
			$ok = 'bftd_deactivate' === $action ? self::deactivate( $uid ) : self::reactivate( $uid );
			if ( $ok ) $done++; else $skipped++;
		}
		self::flash( 'bftd_deactivate' === $action ? 'off' : 'on', $done, $skipped );
		return $redirect;
	}

	public static function handle_one() {
		$uid = isset( $_GET['user'] ) ? absint( $_GET['user'] ) : 0;
		$do  = isset( $_GET['do'] ) && 'on' === $_GET['do'] ? 'on' : 'off';
		check_admin_referer( self::ACTION . '_' . $uid );
		if ( ! self::may_toggle( $uid ) ) wp_die( 'You cannot change this person\'s access.', 403 );
		$ok = 'off' === $do ? self::deactivate( $uid ) : self::reactivate( $uid );
		self::flash( $do, $ok ? 1 : 0, $ok ? 0 : 1 );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'users.php' ) );
		exit;
	}

	/** "Deactivated (2)" beside All, Administrator and the rest. */
	public static function views( $views ) {
		if ( ! BFTD_Roles::is_staff() ) return $views;
		$n = count( get_users( array( 'meta_key' => self::META, 'meta_compare' => 'EXISTS', 'fields' => 'ID' ) ) );
		if ( ! $n ) return $views;
		$on = isset( $_GET[ self::VIEW ] ) && 'off' === $_GET[ self::VIEW ];
		$views[ self::VIEW ] = '<a href="' . esc_url( admin_url( 'users.php?' . self::VIEW . '=off' ) ) . '"' . ( $on ? ' class="current" aria-current="page"' : '' ) . '>Deactivated <span class="count">(' . (int) $n . ')</span></a>';
		return $views;
	}

	public static function filter_list( $query ) {
		if ( ! is_admin() || ! $query instanceof WP_User_Query ) return;
		if ( ! isset( $_GET[ self::VIEW ] ) || 'off' !== $_GET[ self::VIEW ] ) return;
		$mq   = (array) $query->get( 'meta_query' );
		$mq[] = array( 'key' => self::META, 'compare' => 'EXISTS' );
		$query->set( 'meta_query', $mq );
	}

	/* ------------------------------------------------------------------ */
	/* The profile                                                         */
	/* ------------------------------------------------------------------ */

	public static function profile_panel( $user ) {
		if ( ! $user || ! BFTD_Roles::is_staff() ) return;
		$off = self::is_deactivated( $user->ID );
		echo '<h2>Portal access</h2><table class="form-table" role="presentation"><tr><th scope="row">Access</th><td>';
		if ( $off ) {
			$by = get_userdata( (int) get_user_meta( $user->ID, self::BY, true ) );
			echo '<strong style="color:#b32d2e">Deactivated</strong> on ' . esc_html( BFTD_Time::format( get_option( 'date_format' ) ? get_option( 'date_format' ) : 'j F Y', self::since( $user->ID ) ) )
				. ( $by ? ' by ' . esc_html( $by->display_name ) : '' ) . '.'
				. '<p class="description">They cannot sign in, and the portal sends them nothing. Their account, links and history are kept.</p>';
			if ( self::may_toggle( $user->ID ) ) echo '<p><a class="button" href="' . esc_url( self::link( $user->ID, 'on' ) ) . '">Reactivate</a></p>';
		} else {
			echo 'Active';
			if ( self::may_toggle( $user->ID ) ) {
				echo '<p class="description">Deactivating signs them out and stops them signing in until reactivated. Nothing is deleted.</p>'
					. '<p><a class="button" href="' . esc_url( self::link( $user->ID, 'off' ) ) . '" onclick="return confirm(\'Deactivate this account? They will be signed out and cannot sign in until it is reactivated. Nothing is deleted.\');">Deactivate</a></p>';
			}
		}
		echo '</td></tr></table>';
	}

	/* ------------------------------------------------------------------ */
	/* Messages                                                            */
	/* ------------------------------------------------------------------ */

	private static function flash( $do, $done, $skipped ) {
		$verb = 'off' === $do ? 'deactivated' : 'reactivated';
		$msg  = $done ? ( $done . ' ' . ( 1 === $done ? 'account' : 'accounts' ) . ' ' . $verb . '.' ) : 'No account was ' . $verb . '.';
		if ( $skipped ) $msg .= ' ' . $skipped . ' left as ' . ( 1 === $skipped ? 'it was' : 'they were' ) . ': already ' . $verb . ', your own, or an account you cannot change.';
		set_transient( 'bftd_access_flash_' . get_current_user_id(), array( $done ? 'success' : 'warning', $msg ), 60 );
	}

	public static function notice() {
		$k = 'bftd_access_flash_' . get_current_user_id();
		$m = get_transient( $k );
		if ( ! is_array( $m ) ) return;
		delete_transient( $k );
		echo '<div class="notice notice-' . esc_attr( $m[0] ) . ' is-dismissible"><p>' . esc_html( $m[1] ) . '</p></div>';
	}
}
