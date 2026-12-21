<?php
/**
 * Removes everything Emailit SMTP stored when the plugin is deleted.
 *
 * @package EmailitSMTP
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove the plugin's data from the current site.
 *
 * @return void
 */
function emailit_smtp_uninstall_site() {
	global $wpdb;

	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}emailit_smtp_emails" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping the plugin's own table.

	foreach ( array( 'emailit_smtp_settings', 'emailit_smtp_throttle', 'emailit_smtp_db_version', 'emailit_smtp_queue_lock' ) as $option ) {
		delete_option( $option );
	}
	wp_clear_scheduled_hook( 'emailit_smtp_process_queue' );
	wp_clear_scheduled_hook( 'emailit_smtp_cleanup' );

	// Stored attachments: uploads/emailit-smtp, and uploads/emailit-smtp-queue from version 2.0 and older.
	$uploads = wp_upload_dir( null, false );
	if ( empty( $uploads['error'] ) ) {
		foreach ( array( 'emailit-smtp', 'emailit-smtp-queue' ) as $folder ) {
			$dir = trailingslashit( $uploads['basedir'] ) . $folder;
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			foreach ( (array) scandir( $dir ) as $file ) {
				if ( is_file( $dir . '/' . $file ) ) {
					wp_delete_file( $dir . '/' . $file );
				}
			}
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty folder the plugin created.
		}
	}
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $emailit_smtp_site_id ) {
		switch_to_blog( $emailit_smtp_site_id );
		emailit_smtp_uninstall_site();
		restore_current_blog();
	}
} else {
	emailit_smtp_uninstall_site();
}
