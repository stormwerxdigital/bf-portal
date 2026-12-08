<?php
if ( 'cli' !== PHP_SAPI ) { exit; }
/*
 * Runs uninstall.php once against made-up WordPress, for tests/hardening.php,
 * and prints what it did as JSON. Its own process, because uninstall.php
 * defines a function and runs on load. Modes: keep, wipe, network.
 */
$mode = isset( $argv[1] ) ? $argv[1] : 'keep';
define( 'WP_UNINSTALL_PLUGIN', 'bf-portal/bf-tutoring-dashboard.php' );
$GLOBALS['R'] = array( 'deleted' => array(), 'rl' => false, 'cron' => 0, 'content' => false, 'sites' => 0 );
$GLOBALS['SITE'] = 1;
function wp_unschedule_hook( $h ) { $GLOBALS['R']['cron']++; }
function delete_option( $k ) { $GLOBALS['R']['deleted'][] = $k; }
function get_option( $k, $d = false ) { return 'bftd_delete_data_on_uninstall' === $k ? ( 'wipe' === $GLOBALS['mode'] ) : $d; }
function get_blog_option( $id, $k ) { return get_option( $k ); }
function get_main_site_id() { return 1; }
function wp_cache_flush() {}
function is_multisite() { return 'network' === $GLOBALS['mode']; }
function get_sites() { return array( 1, 2, 3 ); }
function switch_to_blog( $id ) { $GLOBALS['SITE'] = $id; }
function restore_current_blog() {}
function get_children() { return array(); }
function wp_delete_attachment() {}
function wp_delete_post() {}
function remove_role() {}
class FakeDB {
	public $options = 'wp_options', $posts = 'wp_posts', $postmeta = 'wp_postmeta', $usermeta = 'wp_usermeta', $prefix = 'wp_';
	public function prepare( $q ) { return $q; }
	public function get_col( $q ) { return array(); }
	public function query( $q ) {
		if ( false !== strpos( $q, "bftd\\_rl\\_%" ) ) $GLOBALS['R']['rl'] = true;
		if ( false !== strpos( $q, 'DROP TABLE' ) ) $GLOBALS['R']['content'] = true;
	}
}
$wpdb = new FakeDB();
$GLOBALS['mode'] = $mode;
require dirname( __DIR__ ) . '/uninstall.php';
$GLOBALS['R']['sites'] = is_multisite() ? 3 : 1;
echo json_encode( $GLOBALS['R'] );
