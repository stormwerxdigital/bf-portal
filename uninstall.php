<?php
/**
 * Deleting the plugin (1.226.7, 1.226.9).
 *
 * Always, whatever is ticked (1.226.9): the scheduled jobs, the CRM key (and
 * its hash, hint and the addresses it was used from), the sign-in and reset
 * counters, and the plugin's caches, some of which hold contact details read
 * from GoHighLevel. A key left behind by a deleted plugin still opens the
 * door if the plugin is ever put back, and nobody would think to rotate it.
 * Two-step sign-in's user meta (authenticator keys, backup codes, trusted
 * browsers, waiting codes) goes the same way (1.227.0).
 *
 * Content only when an administrator ticked "Delete all portal data when the
 * plugin is deleted" (Settings, Permissions). The default keeps it, because
 * the data is children's assessments and a family's conversations, and
 * deleting a plugin to reinstall it must never cost them.
 *
 * With it ticked: every portal record and its meta, message files and
 * conversations, the activity log, the portal's options, user meta and roles.
 * Accounts themselves are left: they are WordPress's, and may sign in to
 * anything else on the site.
 *
 * On a network, every site is done.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

function bftd_uninstall_site() {
	global $wpdb;

	// Scheduled jobs go either way.
	foreach ( array( 'bftd_retention_daily', 'bftd_ghl_hourly', 'bftd_ghl_nightly', 'bftd_ghl_send_queued' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}

	// Secrets, counters and caches go either way (1.226.9).
	foreach ( array( 'bftd_crm_key', 'bftd_crm_key_hash', 'bftd_crm_key_hint', 'bftd_crm_ips' ) as $option ) {
		delete_option( $option );
	}
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'bftd\\_rl\\_%' OR option_name LIKE 'bftd\\_2fa\\_%' OR option_name LIKE '\\_transient\\_bftd\\_%' OR option_name LIKE '\\_transient\\_timeout\\_bftd\\_%'" );
	wp_cache_flush();

	if ( ! get_option( 'bftd_delete_data_on_uninstall' ) ) return;

	// Records, with their meta and anything attached to them.
	$types = array( 'bftd_student', 'bftd_assessment', 'bftd_progress', 'bftd_session', 'bftd_resource', 'bftd_pay_entry', 'bftd_pay_stub', 'bftd_skill', 'bftd_activity' );
	foreach ( $types as $type ) {
		do {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s LIMIT 200", $type ) );
			foreach ( $ids as $id ) {
				foreach ( get_children( array( 'post_parent' => (int) $id, 'post_type' => 'attachment', 'fields' => 'ids' ) ) as $att ) {
					wp_delete_attachment( (int) $att, true );
				}
				wp_delete_post( (int) $id, true );   // its comments (the conversations) and meta go with it
			}
		} while ( $ids );
	}

	// Message files, and pictures of a child's work (1.226.10), that outlived their record.
	foreach ( $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( '_bftd_comment_id', '_bftd_report_student' )" ) as $att ) {
		wp_delete_attachment( (int) $att, true );
	}

	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}bftd_activity_log" );
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'bftd\\_%' OR option_name LIKE '\\_transient\\_bftd\\_%' OR option_name LIKE '\\_transient\\_timeout\\_bftd\\_%'" );

	foreach ( array( 'bftd_client', 'bftd_tutor', 'bftd_tutor_manager', 'bftd_senior_manager' ) as $role ) {
		remove_role( $role );
	}
}

// User meta is one table for the whole network: it goes only with the box
// ticked on this (or the main) site. Read before the options are removed.
$bftd_wipe_users = is_multisite()
	? (bool) get_blog_option( get_main_site_id(), 'bftd_delete_data_on_uninstall' )
	: (bool) get_option( 'bftd_delete_data_on_uninstall' );

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $bftd_site ) {
		switch_to_blog( (int) $bftd_site );
		bftd_uninstall_site();
		restore_current_blog();
	}
} else {
	bftd_uninstall_site();
}

// Two-step sign-in's keys, backup codes, trusted browsers and waiting codes
// go either way (1.227.0): secrets left by a deleted plugin help nobody.
// So does the SSO-only mark (1.227.4).
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE '\\_bftd\\_2fa\\_%' OR meta_key = '_bftd_sso_only'" );

if ( $bftd_wipe_users ) {
	$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE 'bftd\\_%' OR meta_key LIKE '\\_bftd\\_%'" );
}
