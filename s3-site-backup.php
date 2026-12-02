<?php
/**
 * Plugin Name:       S3 Site Backup
 * Description:       Backs up the whole site (database, files and media) to Cloudflare R2, Amazon S3 or any S3-compatible storage. Connect with a key pair; bucket, region and folder are detected.
 * Version:           1.1.0
 * Requires at least: 5.9
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * Text Domain:       s3-site-backup
 */

defined( 'ABSPATH' ) || exit;

define( 'S3B_VERSION', '1.1.0' );
define( 'S3B_FILE', __FILE__ );
define( 'S3B_DIR', plugin_dir_path( __FILE__ ) );
define( 'S3B_CRON_HOOK', 's3b_run_backup' );

require_once S3B_DIR . 'includes/class-s3b-exception.php';
require_once S3B_DIR . 'includes/class-s3b-settings.php';
require_once S3B_DIR . 'includes/class-s3b-s3-client.php';
require_once S3B_DIR . 'includes/class-s3b-backup-runner.php';
require_once S3B_DIR . 'includes/class-s3b-connect.php';

/**
 * Cron entry point. Scheduled events carry no args; manual runs pass 'manual'.
 */
add_action(
	S3B_CRON_HOOK,
	static function ( $trigger = 'scheduled' ) {
		( new S3B_Backup_Runner() )->run( array( 'trigger' => $trigger ) );
	}
);

// Keep the recurring event in sync with the saved schedule.
add_action( 'add_option_' . S3B_Settings::OPTION, array( 'S3B_Settings', 'reschedule' ) );
add_action( 'update_option_' . S3B_Settings::OPTION, array( 'S3B_Settings', 'reschedule' ) );

register_activation_hook( __FILE__, array( 'S3B_Settings', 'reschedule' ) );
register_deactivation_hook(
	__FILE__,
	static function () {
		wp_unschedule_hook( S3B_CRON_HOOK );
	}
);

if ( is_admin() ) {
	require_once S3B_DIR . 'includes/class-s3b-admin.php';
	S3B_Admin::init();
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once S3B_DIR . 'includes/class-s3b-cli.php';
	WP_CLI::add_command( 's3-backup', 'S3B_CLI' );
}
