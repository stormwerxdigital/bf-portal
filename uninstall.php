<?php
/**
 * Deleting the plugin (1.226.7).
 *
 * Nothing is removed unless an administrator ticked "Delete all portal data
 * when the plugin is deleted" (Settings, Permissions). The default keeps
 * everything, because the data is children's assessments and a family's
 * conversations, and deleting a plugin to reinstall it must never cost them.
 *
 * With it ticked: every portal record and its meta, message files and
 * conversations, the activity log, the portal's options, user meta and roles.
 * Accounts themselves are left: they are WordPress's, and may sign in to
 * anything else on the site.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

// Scheduled jobs go either way.
foreach ( array( 'bftd_retention_daily', 'bftd_ghl_hourly', 'bftd_ghl_nightly', 'bftd_ghl_send_queued' ) as $bftd_hook ) {
	wp_unschedule_hook( $bftd_hook );
}

if ( ! get_option( 'bftd_delete_data_on_uninstall' ) ) return;

global $wpdb;

// Records, with their meta and anything attached to them.
$bftd_types = array( 'bftd_student', 'bftd_assessment', 'bftd_progress', 'bftd_session', 'bftd_resource', 'bftd_pay_entry', 'bftd_skill', 'bftd_activity' );
foreach ( $bftd_types as $bftd_type ) {
	do {
		$bftd_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s LIMIT 200", $bftd_type ) );
		foreach ( $bftd_ids as $bftd_id ) {
			foreach ( get_children( array( 'post_parent' => (int) $bftd_id, 'post_type' => 'attachment', 'fields' => 'ids' ) ) as $bftd_att ) {
				wp_delete_attachment( (int) $bftd_att, true );
			}
			wp_delete_post( (int) $bftd_id, true );   // its comments (the conversations) and meta go with it
		}
	} while ( $bftd_ids );
}

// Message files that outlived their record.
foreach ( $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_bftd_comment_id'" ) as $bftd_att ) {
	wp_delete_attachment( (int) $bftd_att, true );
}

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}bftd_activity_log" );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'bftd\\_%' OR option_name LIKE '\\_transient\\_bftd\\_%' OR option_name LIKE '\\_transient\\_timeout\\_bftd\\_%'" );
$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE 'bftd\\_%' OR meta_key LIKE '\\_bftd\\_%'" );

foreach ( array( 'bftd_client', 'bftd_tutor', 'bftd_tutor_manager', 'bftd_senior_manager' ) as $bftd_role ) {
	remove_role( $bftd_role );
}
