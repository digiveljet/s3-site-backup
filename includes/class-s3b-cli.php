<?php
defined( 'ABSPATH' ) || exit;

/**
 * Back up the site to S3.
 *
 * Recommended for large sites: run from system cron so no web-server timeout applies, e.g.
 *   15 3 * * *  cd /path/to/site && wp s3-backup run --quiet
 */
class S3B_CLI {

	/**
	 * Run a backup now, in the foreground.
	 *
	 * ## OPTIONS
	 *
	 * [--skip-db]
	 * : Do not include the database.
	 *
	 * [--skip-files]
	 * : Do not include site files.
	 *
	 * ## EXAMPLES
	 *
	 *     wp s3-backup run
	 *     wp s3-backup run --skip-files
	 */
	public function run( $args, $assoc ) {
		$record = ( new S3B_Backup_Runner() )->run(
			array(
				'trigger'    => 'cli',
				'skip_db'    => (bool) \WP_CLI\Utils\get_flag_value( $assoc, 'skip-db', false ),
				'skip_files' => (bool) \WP_CLI\Utils\get_flag_value( $assoc, 'skip-files', false ),
				'logger'     => static function ( $line ) {
					WP_CLI::log( $line );
				},
			)
		);

		if ( 'skipped' === $record['status'] ) {
			WP_CLI::warning( 'Another backup is already running.' );
			return;
		}
		if ( 'success' !== $record['status'] ) {
			WP_CLI::error( $record['error'] );
		}
		WP_CLI::success( 'Backup stored in ' . $record['location'] );
	}

	/**
	 * Check credentials and write access by writing and deleting a test object.
	 */
	public function test( $args, $assoc ) {
		try {
			$s = S3B_Settings::get();
			S3B_Settings::client( $s )->test( S3B_Settings::prefix( $s ) );
			WP_CLI::success( 'Connection OK: s3://' . $s['bucket'] . '/' . S3B_Settings::prefix( $s ) );
		} catch ( Throwable $e ) {
			WP_CLI::error( $e->getMessage() );
		}
	}

	/**
	 * List backups in the bucket.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand list
	 */
	public function list_( $args, $assoc ) {
		try {
			$s      = S3B_Settings::get();
			$prefix = S3B_Settings::prefix( $s );
			$rows   = array();
			foreach ( S3B_Settings::client( $s )->list_objects( $prefix ) as $o ) {
				$rows[] = array(
					'key'      => $o['key'],
					'size'     => size_format( $o['size'], 1 ),
					'modified' => $o['modified'],
				);
			}
			\WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'key', 'size', 'modified' ) );
		} catch ( Throwable $e ) {
			WP_CLI::error( $e->getMessage() );
		}
	}
}
