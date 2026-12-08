<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Keeping personal data no longer than it is needed, and handing it over or
 * removing it when somebody asks (1.226.7).
 *
 *   - The activity log was kept forever, while the privacy policy promises
 *     records go two years after a child's last session. A daily job now
 *     removes log rows older than that, and sign-in rows (sign-ins and
 *     failed ones, with addresses and IPs) sooner.
 *   - WordPress's own Export and Erase Personal Data tools did not know the
 *     portal existed. They now include a person's portal messages and their
 *     entries in the activity log, and erasing takes their name, email and
 *     IP off both. A message's words stay: a conversation about a child is
 *     part of that child's record, and the erase says so.
 *   - Anybody could list the site's accounts with ?author=N or the REST
 *     users list. Both are closed to visitors who are not signed in.
 *   - Deactivating the plugin clears its scheduled jobs. Deleting it removes
 *     its data only when an administrator has ticked that on (uninstall.php).
 */
class BFTD_Privacy_Tools {

	const CRON          = 'bftd_retention_daily';
	/** Ticked by an administrator: deleting the plugin deletes the portal's data. */
	const DELETE_OPTION = 'bftd_delete_data_on_uninstall';

	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'purge' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );

		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_content' ) );

		// Account listing for visitors who are not signed in.
		add_action( 'template_redirect', array( __CLASS__, 'block_author_pages' ), 1 );
		add_filter( 'rest_endpoints', array( __CLASS__, 'hide_rest_users' ) );
		add_filter( 'wp_sitemaps_add_provider', array( __CLASS__, 'no_user_sitemap' ), 10, 2 );
	}

	/* ------------------------------------------------------------------ */
	/* Retention                                                           */
	/* ------------------------------------------------------------------ */

	/** Days the activity log keeps a row: two years, as the policy says. */
	public static function log_days() {
		return max( 30, (int) apply_filters( 'bftd_audit_retention_days', 730 ) );
	}

	/** Days a sign-in row is kept: they carry addresses and IPs and age fast. */
	public static function access_days() {
		return max( 7, (int) apply_filters( 'bftd_access_log_retention_days', 180 ) );
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/**
	 * Remove what is past its time, a few thousand rows at a time so one run
	 * never holds the table for long. Returns the number of rows removed.
	 */
	public static function purge( $now = null ) {
		global $wpdb;
		if ( ! class_exists( 'BFTD_Audit' ) ) return 0;
		$now   = $now ? (int) $now : time();
		$table = BFTD_Audit::table_name();
		$all   = gmdate( 'Y-m-d H:i:s', $now - self::log_days() * DAY_IN_SECONDS );
		$sign  = gmdate( 'Y-m-d H:i:s', $now - self::access_days() * DAY_IN_SECONDS );
		$gone  = 0;
		for ( $i = 0; $i < 20; $i++ ) {
			// Sign-in rows only on the shorter clock; who was given access to
			// a child stays for the full two years.
			$n = (int) $wpdb->query( $wpdb->prepare(
				"DELETE FROM $table WHERE created_at < %s OR ( event_type IN ( 'user_login', 'user_logout', 'login_failed' ) AND created_at < %s ) LIMIT 5000",
				$all, $sign
			) );
			$gone += $n;
			if ( $n < 5000 ) break;
		}
		// Sign-in and reset counters whose window has closed (1.226.9).
		if ( class_exists( 'BFTD_Hardening' ) ) BFTD_Hardening::prune( $now );
		return $gone;
	}

	/* ------------------------------------------------------------------ */
	/* Policy guide                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Suggested wording for the site's privacy policy, under Tools > Privacy
	 * > Policy Guide (1.226.9). The policy page the plugin drafts once
	 * (BFTD_Privacy) is the practice's to edit; this keeps what the portal
	 * actually stores next to it, so the two can be checked against each other.
	 */
	public static function policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) return;
		wp_add_privacy_policy_content( __( 'Brilliant Futures portal', 'bftd' ), self::policy_text() );
	}

	public static function policy_text() {
		$p = array(
			__( 'The portal holds information about children: their name, school and grade, reading and spelling assessments, progress reports, session notes and recordings, and the work samples and messages their family and tutors exchange about them. It also holds the family members\' and staff accounts: name, email address, phone number, and which children each account may see.', 'bftd' ),
			__( 'Who sees what: a family account sees only the children linked to it. A tutor sees the students they teach. Managers and administrators of the practice see every record. Nothing in the portal is public; message files, pictures of children\'s work and every other file uploaded to the portal are stored outside the public uploads folder and opened through a link made out to the person signed in, which checks access every time. Only the practice\'s logos and site icon are public.', 'bftd' ),   // (1.226.11)
			__( 'Activity log: the portal records who viewed or changed a record, sent or read a message, and when, with the IP address it came from. Sign-ins, sign-outs and failed sign-ins are recorded with the IP address and kept 180 days. The rest of the log is kept two years.', 'bftd' ),
			__( 'Retention: a child\'s records and reports are kept while they are tutored and for two years after their last session, then deleted or stripped of anything that identifies the child. Session recordings are deleted 30 days after the session. Billing records are kept six years, as Canadian tax law requires.', 'bftd' ),
			__( 'Shared with: GoHighLevel (client records, messages, appointments and invoices), Dropbox (session recordings) and the site\'s host. Email notifications go through the site\'s mail service. Nothing is sold or used for advertising.', 'bftd' ),
			__( 'Your rights: a parent or guardian can ask for a copy of the information held about them and their child, or for it to be corrected or removed, through the practice. The site\'s Export and Erase Personal Data tools include the portal; a message\'s words are kept as part of the child\'s record, with the sender\'s name, email and IP address removed.', 'bftd' ),
		);
		return '<p>' . implode( '</p><p>', array_map( 'esc_html', $p ) ) . '</p>';
	}

	/* ------------------------------------------------------------------ */
	/* Export and erase                                                    */
	/* ------------------------------------------------------------------ */

	public static function register_exporter( $exporters ) {
		$exporters['bftd-portal'] = array(
			'exporter_friendly_name' => __( 'Brilliant Futures portal', 'bftd' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['bftd-portal'] = array(
			'eraser_friendly_name' => __( 'Brilliant Futures portal', 'bftd' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	const PER_PAGE = 100;

	/** One page of a person's portal data: their messages, then their log rows. */
	public static function export( $email, $page = 1 ) {
		global $wpdb;
		$page = max( 1, (int) $page );
		$user = get_user_by( 'email', $email );
		$data = array();
		if ( ! $user ) return array( 'data' => array(), 'done' => true );

		if ( 1 === $page && class_exists( 'BFTD_CPT' ) ) {
			$kids = array();
			foreach ( (array) get_posts( array(
				'post_type' => BFTD_CPT::STUDENT, 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids', 'no_found_rows' => true,
				'meta_query' => array( array( 'key' => BFTD_CPT::CLIENT_KEY, 'value' => (int) $user->ID ) ),
			) ) as $sid ) $kids[] = get_the_title( $sid );
			if ( $kids ) {
				$data[] = array(
					'group_id' => 'bftd-portal-account', 'group_label' => __( 'Portal account', 'bftd' ),
					'item_id'  => 'bftd-account-' . $user->ID,
					'data'     => array( array( 'name' => __( 'Students you can see', 'bftd' ), 'value' => implode( ', ', $kids ) ) ),
				);
			}
		}

		// How they sign in, and their trusted browsers (1.227.0). No key, code or token.
		if ( 1 === $page && class_exists( 'BFTD_Two_Factor' ) ) {
			$data[] = array(
				'group_id' => 'bftd-portal-2fa', 'group_label' => __( 'Two-step sign-in', 'bftd' ),
				'item_id'  => 'bftd-2fa-' . $user->ID,
				'data'     => BFTD_Two_Factor::export_data( $user->ID ),
			);
		}

		$comments = get_comments( array(
			'user_id' => (int) $user->ID, 'type' => 'bftd_thread', 'status' => 'all',
			'number'  => self::PER_PAGE, 'offset' => ( $page - 1 ) * self::PER_PAGE, 'orderby' => 'comment_ID', 'order' => 'ASC',
		) );
		foreach ( $comments as $c ) {
			$data[] = array(
				'group_id' => 'bftd-portal-messages', 'group_label' => __( 'Portal messages', 'bftd' ),
				'item_id'  => 'bftd-message-' . $c->comment_ID,
				'data'     => array(
					array( 'name' => __( 'Sent', 'bftd' ), 'value' => $c->comment_date ),
					array( 'name' => __( 'Message', 'bftd' ), 'value' => wp_strip_all_tags( $c->comment_content ) ),
				),
			);
		}

		$rows = array();
		if ( class_exists( 'BFTD_Audit' ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT id, created_at, event_type, summary, actor_ip FROM ' . BFTD_Audit::table_name() . ' WHERE actor_id = %d ORDER BY id ASC LIMIT %d OFFSET %d',
				(int) $user->ID, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE
			) );
			foreach ( (array) $rows as $r ) {
				$data[] = array(
					'group_id' => 'bftd-portal-activity', 'group_label' => __( 'Portal activity log', 'bftd' ),
					'item_id'  => 'bftd-log-' . $r->id,
					'data'     => array(
						array( 'name' => __( 'When', 'bftd' ), 'value' => $r->created_at ),
						array( 'name' => __( 'What', 'bftd' ), 'value' => $r->event_type . ( $r->summary ? ': ' . $r->summary : '' ) ),
						array( 'name' => __( 'IP address', 'bftd' ), 'value' => (string) $r->actor_ip ),
					),
				);
			}
		}

		$done = count( $comments ) < self::PER_PAGE && count( (array) $rows ) < self::PER_PAGE;
		return array( 'data' => $data, 'done' => $done );
	}

	/** Take a person's name, email and IP off their messages and log rows. */
	public static function erase( $email, $page = 1 ) {
		global $wpdb;
		$out  = array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true );
		$user = get_user_by( 'email', $email );
		if ( ! $user ) return $out;

		$n = (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->comments} SET comment_author = %s, comment_author_email = '', comment_author_IP = '', comment_author_url = '' WHERE user_id = %d AND comment_type = %s",
			__( 'Removed', 'bftd' ), (int) $user->ID, 'bftd_thread'
		) );
		if ( $n ) {
			$out['items_removed']  = true;
			$out['items_retained'] = true;
			$out['messages'][]     = __( 'Portal messages keep their words, as part of the child\'s record; the name, email and IP address on them were removed.', 'bftd' );
			clean_comment_cache( $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE user_id = %d AND comment_type = %s", (int) $user->ID, 'bftd_thread' ) ) );
		}

		if ( class_exists( 'BFTD_Audit' ) ) {
			$t = BFTD_Audit::table_name();
			$m = (int) $wpdb->query( $wpdb->prepare( "UPDATE $t SET actor_name = %s, actor_ip = NULL WHERE actor_id = %d", __( 'Removed', 'bftd' ), (int) $user->ID ) );
			$k = (int) $wpdb->query( $wpdb->prepare( "UPDATE $t SET recipients = REPLACE( recipients, %s, %s ) WHERE recipients LIKE %s", $email, '[removed]', '%' . $wpdb->esc_like( $email ) . '%' ) );
			if ( $m || $k ) $out['items_removed'] = true;
		}

		// Trusted browsers and waiting codes go; an authenticator app stays,
		// or erasing would quietly weaken the account (1.227.0).
		if ( class_exists( 'BFTD_Two_Factor' ) ) {
			$tf = BFTD_Two_Factor::erase_data( $user->ID );
			if ( $tf['removed'] ) $out['items_removed'] = true;
			if ( $tf['retained'] ) {
				$out['items_retained'] = true;
				$out['messages'][]     = __( 'The account\'s authenticator app is kept so it stays protected; a manager can reset it from the person\'s profile.', 'bftd' );
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Who has an account here                                             */
	/* ------------------------------------------------------------------ */

	/** On unless a practice turns it off: return false from bftd_block_user_enumeration. */
	private static function blocking() {
		return ! is_user_logged_in() && (bool) apply_filters( 'bftd_block_user_enumeration', true );
	}

	/** ?author=N and /author/name/ are a not-found page for visitors. */
	public static function block_author_pages() {
		if ( ! self::blocking() ) return;
		if ( ! is_author() && ! isset( $_GET['author'] ) ) return;
		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}

	/** The REST users list and each user, gone for visitors. */
	public static function hide_rest_users( $endpoints ) {
		if ( ! self::blocking() ) return $endpoints;
		foreach ( array_keys( $endpoints ) as $route ) {
			if ( 0 === strpos( $route, '/wp/v2/users' ) ) unset( $endpoints[ $route ] );
		}
		return $endpoints;
	}

	/** No sitemap of user pages. */
	public static function no_user_sitemap( $provider, $name ) {
		return ( 'users' === $name && apply_filters( 'bftd_block_user_enumeration', true ) ) ? false : $provider;
	}

	/* ------------------------------------------------------------------ */
	/* Deactivation                                                        */
	/* ------------------------------------------------------------------ */

	/** Every job the plugin schedules, so none is left running without it. */
	public static function cron_hooks() {
		return array( self::CRON, 'bftd_ghl_hourly', 'bftd_ghl_nightly', 'bftd_ghl_send_queued' );
	}

	public static function deactivate() {
		foreach ( self::cron_hooks() as $hook ) wp_unschedule_hook( $hook );
	}
}
