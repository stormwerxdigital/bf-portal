<?php
/**
 * Plugin Name: Brilliant Futures Dashboard
 * Update URI: https://github.com/stormwerxdigital/bf-portal
 * Primary Branch: main
 * Plugin URI:  https://bftutoring.com
 * Description: The parent portal and the tutor back end for Brilliant Futures Tutoring. Reading diagnostics, living progress reports, lesson records, per-section conversations, a full activity log, and customisable email with send rules.
 * Version:     1.236.0
 * Author:      Stormwerx Digital
 * Author URI:  https://stormwerxdigital.com
 * Text Domain: bftd
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'BFTD_VERSION', '1.236.0' );
define( 'BFTD_PATH', plugin_dir_path( __FILE__ ) );
define( 'BFTD_URL', plugin_dir_url( __FILE__ ) );

foreach ( array(
	'time', 'picks', 'schema', 'roles', 'cpt', 'access', 'audit', 'access-log',
	'emails', 'notices', 'attachments', 'report-images', 'threads', 'fields', 'library', 'skills', 'activities', 'library-view', 'items',
	'schedule', 'change-notify', 'autosave', 'crm', 'ghl', 'calendars', 'bookings', 'send-window', 'calendar-view', 'attendance', 'schools', 'school-billing', 'invoices', 'privacy', 'privacy-tools', 'session-appt', 'blank', 'forecast', 'start-appt', 'tutor-notes', 'prefill', 'derived', 'charts', 'sample', 'report-view', 'preview', 'metaboxes', 'brand', 'admin-experience',
	'pay-period', 'stat-holidays', 'pay', 'stat-pay', 'pay-profile', 'payroll-rates', 'payroll-calc', 'payroll', 'accessibility', 'panels', 'welcome', 'deactivate', 'hardening', 'totp', 'qr', 'two-factor',
	'availability', 'admin', 'students', 'sessions', 'oversight', 'timecards', 'settings', 'dashboard', 'view-as', 'ajax',
) as $file ) {
	require_once BFTD_PATH . 'includes/class-bftd-' . $file . '.php';
}

register_activation_hook( __FILE__, array( 'BFTD_Roles', 'activate' ) );
register_activation_hook( __FILE__, array( 'BFTD_Audit', 'install' ) );
register_activation_hook( __FILE__, 'bftd_create_portal_page' );
// Its scheduled jobs go with it, rather than firing into a plugin that is off (1.226.7).
register_deactivation_hook( __FILE__, array( 'BFTD_Privacy_Tools', 'deactivate' ) );

/**
 * Make the page the portal lives on, once, at activation. A normal WordPress
 * page holding the shortcode — the theme, the header and the rest of the site
 * are untouched, and nothing about the login or password reset routes changes.
 */
function bftd_create_portal_page() {
	if ( get_option( BFTD_Dashboard::OPTION_PAGE ) ) return;

	$existing = get_page_by_path( 'portal' );
	if ( $existing ) {
		update_option( BFTD_Dashboard::OPTION_PAGE, $existing->ID );
		return;
	}

	$id = wp_insert_post( array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Portal',
		'post_name'    => 'portal',
		'post_content' => '[' . BFTD_Dashboard::SHORTCODE . ']',
	) );
	if ( $id && ! is_wp_error( $id ) ) update_option( BFTD_Dashboard::OPTION_PAGE, $id );
}

final class BFTD_Plugin {

	public static function init() {
		BFTD_Roles::init();
		BFTD_CPT::init();
		BFTD_Access::init();
		BFTD_Audit::init();
		BFTD_Access_Log::init();
		BFTD_Welcome::init();
		BFTD_Deactivate::init();
		BFTD_Emails::init();
		BFTD_Notices::init();
		BFTD_Attachments::init();
		BFTD_Report_Images::init();   // pictures of a child's work kept private (1.226.10); every file (1.226.11); a family's only where shown to them (1.226.12)
		BFTD_Threads::init();
		BFTD_Change_Notify::init();
		BFTD_Autosave::init();
		BFTD_MetaBoxes::init();
		BFTD_Skills::init();
		BFTD_Activities::init();
		BFTD_Library_View::init();
		BFTD_Items::init();
		BFTD_Schedule::init();
		BFTD_CRM::init();
		BFTD_GHL::init();
		BFTD_Calendars::init();
		BFTD_Bookings::init();
		BFTD_Availability::init();
		BFTD_Send_Window::init();
		BFTD_Calendar_View::init();
		BFTD_Attendance::init();
		BFTD_Schools::init();
		BFTD_School_Billing::init();
		BFTD_Invoices::init();
		BFTD_Privacy::init();
		BFTD_Privacy_Tools::init();
		BFTD_Hardening::init();
		BFTD_Two_Factor::init();      // two-step sign-in for everybody (1.227.0)
		BFTD_Session_Appt::init();
		BFTD_Blank::init();
		BFTD_Forecast::init();
		BFTD_Start_Appt::init();
		BFTD_Tutor_Notes::init();
		BFTD_Preview::init();
		BFTD_Brand::init();
		BFTD_Admin_Experience::init();
		BFTD_Accessibility::init();
		BFTD_Panels::init();
		BFTD_Payroll::init();
		BFTD_Admin::init();
		BFTD_Students::init();
		BFTD_Sessions::init();
		BFTD_Oversight::init();
		BFTD_Pay::init();
		BFTD_Pay_Profile::init();
		BFTD_Timecards::init();
		BFTD_Settings::init();
		BFTD_Dashboard::init();
		BFTD_View_As::init();
		BFTD_Ajax::init();

		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
	}

	/**
	 * Does this record's edit screen save in place? Update on a published
	 * or private record, Save draft on one not published yet. A scheduled
	 * record, or one in the bin, saves the ordinary way.
	 */
	public static function saves_in_place( $post ) {
		return $post && in_array( $post->post_status, array( 'publish', 'private', 'draft', 'pending', 'auto-draft' ), true );
	}

	/**
	 * Is this screen one of the portal's own? Its records (every post type
	 * is named bftd_something), its pages under the Brilliant Futures menu
	 * (admin.php?page=bftd or page=bftd-something, whose screen ids all
	 * contain bftd).
	 */
	public static function is_plugin_screen( $hook = '' ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 0 === strpos( (string) $screen->post_type, 'bftd_' ) ) return true;
		if ( $screen && false !== strpos( (string) $screen->id, 'bftd' ) ) return true;
		if ( false !== strpos( (string) $hook, 'bftd' ) ) return true;
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return 'bftd' === $page || 0 === strpos( $page, 'bftd-' );
	}

	/**
	 * The WordPress screens that are not the portal's but still need its
	 * admin script. The script lets somebody paste a screenshot into the
	 * media window, and WordPress opens that window on its own post and page
	 * editors and in the Media Library, so those keep the script. The
	 * revisions screen counts as a post editor here (its base is post, for
	 * the portal's records and everybody else's), so it keeps it too. The
	 * Dashboard, Users, Profile and the rest do not: the portal's parts of
	 * those screens (the Dashboard widget, the profile panels, the Users
	 * columns, the notices) bring their own markup and scripts and use
	 * nothing from it. A screen that cannot be told keeps the script, as
	 * before.
	 */
	private static function core_screen_wants_script() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) return true;
		return in_array( $screen->base, array( 'post', 'upload' ), true );
	}

	public static function admin_assets( $hook ) {
		// One font list, shared with the report and the preview. When the back
		// end kept its own, the editor lost the alphabet face the report used,
		// so the letters a tutor typed were not the letters a parent saw.
		wp_enqueue_style( 'bftd-fonts', BFTD_Report_View::fonts_url(), array(), null );
		wp_enqueue_style( 'bftd-admin', BFTD_URL . 'assets/css/bftd-admin.css', array( 'bftd-fonts' ), BFTD_VERSION );

		// The stylesheet above stays on every screen: the Dashboard widget
		// uses its classes, and a notice of ours can show on any screen.
		// Everything below is for the portal's own screens. The media
		// library, the 176 KB script and the data handed to it used to load
		// on the WordPress Dashboard, Users, Plugins and Profile as well,
		// where nothing on the page reads any of it.
		if ( ! self::is_plugin_screen( $hook ) && ! self::core_screen_wants_script() ) return;

		wp_enqueue_media();
		// The search rule every picker and library list uses, on its own so
		// the same file can be tested outside a browser.
		wp_enqueue_script( 'bftd-match', BFTD_URL . 'assets/js/bftd-match.js', array(), BFTD_VERSION, true );
		wp_enqueue_script( 'bftd-availability', BFTD_URL . 'assets/js/bftd-availability.js', array(), BFTD_VERSION, true );
		wp_enqueue_script( 'bftd-admin', BFTD_URL . 'assets/js/bftd-admin.js', array( 'jquery', 'jquery-ui-sortable', 'bftd-match', 'bftd-availability' ), BFTD_VERSION, true );

		// The Skills and Activities lists suggest records as somebody types in
		// their search box, from the same index their search runs on.
		if ( 'edit.php' === $hook ) {
			$type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : '';
			$lib  = array( 'bftd_skill' => 'BFTD_Skills', 'bftd_activity' => 'BFTD_Activities' );
			if ( isset( $lib[ $type ] ) && class_exists( $lib[ $type ] ) ) {
				$tracks = call_user_func( array( $lib[ $type ], 'tracks' ) );
				$rows   = array();
				foreach ( call_user_func( array( $lib[ $type ], 'list_index' ) ) as $id => $r ) {
					$rows[] = array(
						'id'    => $id,
						'name'  => $r['name'],
						'num'   => $r['num'],
						'track' => $tracks[ $r['track'] ] ?? '',
						// The editor for those who may edit it, the read-only page
						// for a tutor, who may not.
						'url'   => BFTD_Library_View::link_for( $id ),
					);
				}
				wp_add_inline_script( 'bftd-admin', 'window.BFTD_LIBRARY = ' . wp_json_encode( $rows ) . ';', 'before' );
			}
		}
		// Whether this screen autosaves, and which of the two things that
		// means. It is the server that decides, not the screen: a tab left
		// open while somebody else published must stop writing the record and
		// start keeping a snapshot instead, and it only finds that out by
		// being told.
		$post = get_post();
		// Every record the autosave keeps, which includes the skills and
		// activities libraries as well as the portal's own records.
		$ours = ( $post && class_exists( 'BFTD_Autosave' ) && in_array( $post->post_type, BFTD_Autosave::types(), true ) );

		// The scripts wp.editor.initialize needs, on our screens only. A rich
		// note inside a repeatable row is built on the click that opens it,
		// and without these already on the page that click has nothing to
		// build with. Loading them everywhere would put the whole editor
		// bundle on screens that have no editor.
		if ( $ours && function_exists( 'wp_enqueue_editor' ) ) wp_enqueue_editor();
		// The portal's full-size picture viewer, so a work sample opens at
		// full size on the tutor's screen too. Its report half does nothing
		// here: it looks for a report on the page and finds none.
		if ( $ours ) wp_enqueue_script( 'bftd-report', BFTD_URL . 'assets/js/bftd-report.js', array(), BFTD_VERSION, true );
		$draft = ( $ours && class_exists( 'BFTD_Autosave' ) ) ? BFTD_Autosave::is_draft( $post ) : false;

		// On a session, every activity's description, so the box under an
		// activity fills the moment one is chosen (1.172).
		if ( $post && BFTD_CPT::SESSION === $post->post_type && class_exists( 'BFTD_Activities' ) ) {
			wp_add_inline_script( 'bftd-admin', 'window.BFTD_ACT_ABOUT = ' . wp_json_encode( BFTD_Activities::about_map() ) . ';', 'before' );
		}

		wp_localize_script( 'bftd-admin', 'BFTD', array(
			'ajax_url' => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'bftd_nonce' ),
			'post_id'  => $post ? (int) $post->ID : 0,
			'autosave' => $ours ? 1 : 0,
			'draft'    => $draft ? 1 : 0,
			// A published record this screen opened on its draft, and the one
			// line autosave ever shows (Karl, 1.148).
			'has_draft'  => ( $ours && class_exists( 'BFTD_Autosave' ) && BFTD_Autosave::showing_draft() ) ? 1 : 0,
			'draft_line' => class_exists( 'BFTD_Autosave' ) ? BFTD_Autosave::DRAFT_LINE : '',
			'modified' => $post ? $post->post_modified_gmt : '',
			// Update (a published record) and Save draft (one not published
			// yet) save without reloading the page, on a record of ours (Karl,
			// 1.225.1 and 1.227.2). A scheduled record saves as before.
			'ajax_update' => ( $ours && $post && self::saves_in_place( $post ) ) ? 1 : 0,
			// What each track is called, so the activity list can head its two
			// groups without the names being written out a second time in a
			// script where nobody would think to look for them.
			'tracks'   => class_exists( 'BFTD_Activities' ) ? BFTD_Activities::tracks() : array(),
			// The editor toolbars, so editors the script builds match the
			// ones drawn with the page.
			'toolbars' => class_exists( 'BFTD_Fields' ) ? BFTD_Fields::toolbars() : array(),
			'groups'   => class_exists( 'BFTD_Skills' ) ? BFTD_Skills::groups() : array(),
			// Accessibility mode, for the editors the script builds itself.
			'a11y'     => class_exists( 'BFTD_Accessibility' ) ? BFTD_Accessibility::script_config() : array( 'on' => 0 ),
		) );
	}
}
add_action( 'plugins_loaded', array( 'BFTD_Plugin', 'init' ) );
