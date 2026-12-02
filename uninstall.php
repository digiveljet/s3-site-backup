<?php
/**
 * Removes the plugin's options and schedule. Backups already in the bucket are left alone.
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

wp_unschedule_hook( 's3b_run_backup' );

foreach ( array( 's3b_settings', 's3b_status', 's3b_history', 's3b_last_log' ) as $option ) {
	delete_option( $option );
}
delete_transient( 's3b_backup_list' );
