<?php
defined( 'ABSPATH' ) || exit;

/**
 * One backup run:
 *   1. database → database.sql.gz   (mysqldump, or a pure-PHP dumper if that is unavailable)
 *   2. upload it, delete the local copy
 *   3. site files → files.tar.gz    (system tar, or ZipArchive → files.zip)
 *   4. upload it, delete the local copy
 *   5. manifest.json last — its presence marks the run as complete
 *   6. prune old runs beyond the retention count
 *
 * Objects land in  s3://<bucket>/<prefix>/<YYYY-MM-DD_HHMMSS>/  (UTC).
 * One run at a time, guarded by flock() so a crashed run never leaves a stale lock.
 */
class S3B_Backup_Runner {

	const STATUS_OPTION  = 's3b_status';
	const HISTORY_OPTION = 's3b_history';
	const LOG_OPTION     = 's3b_last_log';
	const LIST_CACHE     = 's3b_backup_list';
	const STAMP_REGEX    = '/^\d{4}-\d{2}-\d{2}_\d{6}$/';

	/** Already-compressed formats: stored, not deflated, in the ZIP fallback. */
	const STORED_EXT = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'mp4', 'mov', 'webm', 'mp3', 'm4a', 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'woff', 'woff2', 'pdf' );

	private array $settings = array();
	private array $log      = array();
	/** @var callable|null */
	private $logger;
	private string $work_dir;
	/** @var resource|null */
	private $lock;
	private array $temp_files = array();
	private int $started      = 0;

	public static function work_dir(): string {
		return untrailingslashit( defined( 'S3B_WORK_DIR' ) ? S3B_WORK_DIR : WP_CONTENT_DIR . '/s3-backup-tmp' );
	}

	public static function is_running(): bool {
		$file = self::work_dir() . '/.lock';
		if ( ! file_exists( $file ) ) {
			return false;
		}
		$fh = @fopen( $file, 'c' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $fh ) {
			return false;
		}
		$free = flock( $fh, LOCK_EX | LOCK_NB );
		if ( $free ) {
			flock( $fh, LOCK_UN );
		}
		fclose( $fh );
		return ! $free;
	}

	/**
	 * @param array $args trigger (manual|scheduled|cli), skip_db, skip_files, logger (callable)
	 * @return array Run record (status: success|failed|skipped).
	 */
	public function run( array $args = array() ): array {
		$args           = wp_parse_args(
			$args,
			array(
				'trigger'    => 'manual',
				'skip_db'    => false,
				'skip_files' => false,
				'logger'     => null,
			)
		);
		$this->logger   = $args['logger'];
		$this->settings = S3B_Settings::get();
		$this->work_dir = self::work_dir();
		$this->started  = time();

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		ignore_user_abort( true );
		wp_raise_memory_limit( 'admin' );

		$record = array(
			'started'  => $this->started,
			'finished' => 0,
			'trigger'  => (string) $args['trigger'],
			'status'   => 'running',
			'error'    => '',
			'location' => '',
			'files'    => array(),
		);

		try {
			$this->prepare_work_dir();
		} catch ( Throwable $e ) {
			return $this->finish( $record, $e );
		}

		if ( ! $this->acquire_lock() ) {
			$this->log( 'Another backup is already running; this one was skipped.' );
			$record['status'] = 'skipped';
			return $record;
		}

		$error = null;
		try {
			$this->clean_work_dir();
			$this->set_status( 'Starting' );

			$client   = S3B_Settings::client( $this->settings );
			$do_db    = $this->settings['backup_db'] && ! $args['skip_db'];
			$do_files = ( $this->settings['backup_files'] || $this->settings['backup_media'] ) && ! $args['skip_files'];
			if ( ! $do_db && ! $do_files ) {
				throw new S3B_Exception( __( 'Nothing to back up: the database, site files and media uploads are all switched off.', 's3-site-backup' ) );
			}

			$prefix             = S3B_Settings::prefix( $this->settings );
			$stamp              = gmdate( 'Y-m-d_His', $this->started );
			$run_prefix         = $prefix . $stamp . '/';
			$token              = wp_generate_password( 20, false, false );
			$record['location'] = 's3://' . $client->bucket() . '/' . $run_prefix;

			$this->log( 'Backup to ' . $record['location'] );
			$free = @disk_free_space( $this->work_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $free ) {
				$this->log( 'Free disk space for temp files: ' . size_format( $free, 1 ) );
			}

			if ( $do_db ) {
				$this->set_status( 'Dumping database' );
				$gz                = $this->dump_database( $token );
				$record['files'][] = $this->upload( $client, $gz, $run_prefix . 'database.sql.gz' );
				$this->delete_temp( $gz );
			}

			if ( $do_files ) {
				$this->set_status( 'Archiving files' );
				$archive           = $this->archive_files( $token );
				$name              = 'files.' . ( substr( $archive, -4 ) === '.zip' ? 'zip' : 'tar.gz' );
				$record['files'][] = $this->upload( $client, $archive, $run_prefix . $name );
				$this->delete_temp( $archive );
			}

			$this->set_status( 'Writing manifest' );
			$client->put_string( $run_prefix . 'manifest.json', (string) wp_json_encode( $this->manifest( $record ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), 'application/json' );

			$this->set_status( 'Pruning old backups' );
			$this->apply_retention( $client, $prefix, $stamp );

			$record['status'] = 'success';
		} catch ( Throwable $e ) {
			$error = $e;
		}

		return $this->finish( $record, $error );
	}

	/* ------------------------------------------------------------------ database */

	private function dump_database( string $token ): string {
		$gz  = $this->temp( "database-{$token}.sql.gz" );
		$bin = $this->find_binary( array( 'mysqldump', 'mariadb-dump' ), 'S3B_MYSQLDUMP' );

		if ( $bin ) {
			$sql = $this->temp( "database-{$token}.sql" );
			try {
				$this->mysqldump( $bin, $sql, $token );
				$this->set_status( 'Compressing database' );
				$this->gzip( $sql, $gz );
				$this->delete_temp( $sql );
				$this->log( 'Database dumped with ' . basename( $bin ) . ': ' . size_format( filesize( $gz ), 1 ) . ' compressed' );
				return $gz;
			} catch ( S3B_Exception $e ) {
				$this->log( 'mysqldump failed (' . $e->getMessage() . '); falling back to the PHP dumper.' );
				$this->delete_temp( $sql );
			}
		} else {
			$this->log( 'mysqldump not available; using the PHP dumper.' );
		}

		$this->php_dump( $gz );
		$this->log( 'Database dumped with PHP: ' . size_format( filesize( $gz ), 1 ) . ' compressed' );
		return $gz;
	}

	private function mysqldump( string $bin, string $sql, string $token ): void {
		global $wpdb;

		// Credentials go through an option file so they never show up in the process list.
		$cnf   = $this->temp( "my-{$token}.cnf" );
		$q     = static function ( $v ) {
			return '"' . str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), (string) $v ) . '"';
		};
		$lines = array( '[client]', 'user=' . $q( DB_USER ), 'password=' . $q( DB_PASSWORD ) );

		$host = $wpdb->parse_db_host( DB_HOST );
		if ( $host ) {
			list( $h, $port, $socket ) = $host;
			if ( $h ) {
				$lines[] = 'host=' . $q( $h );
			}
			if ( $port ) {
				$lines[] = 'port=' . (int) $port;
			}
			if ( $socket ) {
				$lines[] = 'socket=' . $q( $socket );
			}
		}
		file_put_contents( $cnf, implode( "\n", $lines ) . "\n" );
		chmod( $cnf, 0600 );

		$cmd = array(
			$bin,
			'--defaults-extra-file=' . $cnf,
			'--single-transaction',
			'--quick',
			'--skip-lock-tables',
			'--no-tablespaces',
			'--hex-blob',
			'--default-character-set=utf8mb4',
			'--result-file=' . $sql,
			DB_NAME,
		);

		try {
			list( $code, , $stderr ) = $this->run_cmd( $cmd );
			// MySQL 8 client against MariaDB / older servers.
			if ( 0 !== $code && false !== stripos( $stderr, 'COLUMN_STATISTICS' ) ) {
				array_splice( $cmd, 2, 0, array( '--column-statistics=0' ) );
				list( $code, , $stderr ) = $this->run_cmd( $cmd );
			}
		} finally {
			$this->delete_temp( $cnf );
		}

		if ( 0 !== $code ) {
			throw new S3B_Exception( "exit {$code}: " . $this->tail( $stderr ) );
		}

		$fh = fopen( $sql, 'rb' );
		fseek( $fh, -300, SEEK_END );
		$end = (string) fread( $fh, 300 );
		fclose( $fh );
		if ( false === strpos( $end, 'Dump completed' ) ) {
			throw new S3B_Exception( 'dump is incomplete. ' . $this->tail( $stderr ) );
		}

		$warnings = trim( preg_replace( '/^.*(Deprecated program name|Using a password).*$/mi', '', $stderr ) );
		if ( '' !== $warnings ) {
			$this->log( 'mysqldump: ' . $this->tail( $warnings ) );
		}
	}

	/**
	 * Pure-PHP dump for hosts without exec rights. Streams each table with an unbuffered
	 * query so memory stays flat regardless of table size.
	 */
	private function php_dump( string $gz ): void {
		global $wpdb;

		$dbh = $wpdb->dbh;
		if ( ! ( $dbh instanceof mysqli ) ) {
			throw new S3B_Exception( 'The PHP dumper needs a mysqli connection.' );
		}

		$out = gzopen( $gz, 'wb6' );
		if ( ! $out ) {
			throw new S3B_Exception( "Cannot write {$gz}" );
		}

		mysqli_set_charset( $dbh, 'utf8mb4' );
		mysqli_query( $dbh, 'SET SESSION net_write_timeout = 600' );

		gzwrite(
			$out,
			"-- S3 Site Backup SQL dump\n-- Site: " . home_url() . "\n-- Created: " . gmdate( 'c' ) . "\n\n" .
			"SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET UNIQUE_CHECKS=0;\n\n"
		);

		$numeric = array( MYSQLI_TYPE_TINY, MYSQLI_TYPE_SHORT, MYSQLI_TYPE_LONG, MYSQLI_TYPE_LONGLONG, MYSQLI_TYPE_INT24, MYSQLI_TYPE_FLOAT, MYSQLI_TYPE_DOUBLE, MYSQLI_TYPE_DECIMAL, MYSQLI_TYPE_NEWDECIMAL, MYSQLI_TYPE_YEAR );
		$blobish = array( MYSQLI_TYPE_TINY_BLOB, MYSQLI_TYPE_MEDIUM_BLOB, MYSQLI_TYPE_LONG_BLOB, MYSQLI_TYPE_BLOB, MYSQLI_TYPE_STRING, MYSQLI_TYPE_VAR_STRING, MYSQLI_TYPE_GEOMETRY, MYSQLI_TYPE_BIT );

		$views = array();
		$count = 0;
		foreach ( (array) $wpdb->get_results( 'SHOW FULL TABLES', ARRAY_N ) as $row ) {
			list( $table, $type ) = $row;
			$t                    = '`' . str_replace( '`', '``', $table ) . '`';
			if ( 'VIEW' === $type ) {
				$views[] = $t;
				continue;
			}
			$this->set_status( "Dumping table {$table}" );

			$create = $wpdb->get_row( "SHOW CREATE TABLE {$t}", ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( ! $create ) {
				throw new S3B_Exception( "SHOW CREATE TABLE {$table} failed: " . $wpdb->last_error );
			}
			gzwrite( $out, "DROP TABLE IF EXISTS {$t};\n{$create[1]};\n\n" );

			$res = mysqli_query( $dbh, "SELECT * FROM {$t}", MYSQLI_USE_RESULT ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( ! $res ) {
				throw new S3B_Exception( "Reading {$table} failed: " . mysqli_error( $dbh ) );
			}

			$kinds = array();
			foreach ( mysqli_fetch_fields( $res ) as $f ) {
				if ( in_array( $f->type, $numeric, true ) ) {
					$kinds[] = 'n';
				} elseif ( 63 === (int) $f->charsetnr && in_array( $f->type, $blobish, true ) ) {
					$kinds[] = 'b';
				} else {
					$kinds[] = 's';
				}
			}

			$insert = "INSERT INTO {$t} VALUES ";
			$buffer = '';
			while ( $r = mysqli_fetch_row( $res ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
				$vals = array();
				foreach ( $r as $i => $v ) {
					if ( null === $v ) {
						$vals[] = 'NULL';
					} elseif ( 'n' === $kinds[ $i ] ) {
						$vals[] = $v;
					} elseif ( 'b' === $kinds[ $i ] ) {
						$vals[] = '' === $v ? "''" : '0x' . bin2hex( $v );
					} else {
						$vals[] = "'" . mysqli_real_escape_string( $dbh, $v ) . "'";
					}
				}
				$buffer .= ( '' === $buffer ? $insert : ',' ) . '(' . implode( ',', $vals ) . ')';
				if ( strlen( $buffer ) > MB_IN_BYTES ) {
					gzwrite( $out, $buffer . ";\n" );
					$buffer = '';
				}
			}
			if ( '' !== $buffer ) {
				gzwrite( $out, $buffer . ";\n" );
			}
			$failed = mysqli_errno( $dbh ) ? mysqli_error( $dbh ) : '';
			mysqli_free_result( $res );
			if ( $failed ) {
				throw new S3B_Exception( "Reading {$table} failed: {$failed}" );
			}
			gzwrite( $out, "\n" );
			++$count;
		}

		foreach ( $views as $v ) {
			$create = $wpdb->get_row( "SHOW CREATE VIEW {$v}", ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $create ) {
				gzwrite( $out, "DROP VIEW IF EXISTS {$v};\n{$create[1]};\n\n" );
			}
		}

		gzwrite( $out, "SET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n-- Dump completed " . gmdate( 'c' ) . "\n" );
		if ( ! gzclose( $out ) ) {
			throw new S3B_Exception( "Writing {$gz} failed (disk full?)" );
		}

		$wpdb->set_charset( $dbh, $wpdb->charset, $wpdb->collate );
		$this->log( "PHP dumper: {$count} tables, " . count( $views ) . ' views' );
	}

	private function gzip( string $src, string $dest ): void {
		$in  = fopen( $src, 'rb' );
		$out = gzopen( $dest, 'wb6' );
		if ( ! $in || ! $out ) {
			throw new S3B_Exception( "Cannot compress {$src}" );
		}
		while ( ! feof( $in ) ) {
			$chunk = fread( $in, 4 * MB_IN_BYTES );
			if ( false === $chunk || ( '' !== $chunk && false === gzwrite( $out, $chunk ) ) ) {
				throw new S3B_Exception( "Compressing {$src} failed" );
			}
		}
		fclose( $in );
		if ( ! gzclose( $out ) ) {
			throw new S3B_Exception( "Writing {$dest} failed (disk full?)" );
		}
	}

	/* ------------------------------------------------------------------ files */

	/**
	 * Where media uploads live, as WordPress itself resolves it (UPLOADS constant,
	 * upload_path option, filters), and whether that is inside the site root.
	 *
	 * @return array{path:string,relative:string}  relative is '' when outside ABSPATH.
	 */
	public static function uploads_dir(): array {
		$dir  = wp_upload_dir( null, false );
		$path = untrailingslashit( str_replace( '\\', '/', (string) $dir['basedir'] ) );
		$real = realpath( $path );
		$path = $real ? $real : $path;
		$root = realpath( ABSPATH );
		$root = untrailingslashit( $root ? $root : ABSPATH );
		return array(
			'path'     => $path,
			'relative' => 0 === strpos( $path . '/', $root . '/' ) ? substr( $path, strlen( $root ) + 1 ) : '',
		);
	}

	/**
	 * Archive roots as [directory, member name]: the site root as '.', plus the uploads folder
	 * by its own name when it lives outside the site root (or is the only thing included).
	 */
	private function archive_roots( string $root, array &$excludes ): array {
		$files   = (bool) $this->settings['backup_files'];
		$media   = (bool) $this->settings['backup_media'];
		$uploads = self::uploads_dir();
		$roots   = array();

		if ( $files ) {
			$roots[] = array( $root, '.' );
			if ( '' !== $uploads['relative'] && ! $media ) {
				$excludes[] = $uploads['relative'];
			}
		}
		// The Media uploads checkbox is the one switch for media: a skip-list line naming the
		// same folder must not silently cancel it.
		if ( $media && '' !== $uploads['relative'] ) {
			$excludes = array_values( array_diff( $excludes, array( $uploads['relative'] ) ) );
		}
		if ( $media && is_dir( $uploads['path'] ) && ( ! $files || '' === $uploads['relative'] ) ) {
			$roots[] = array( dirname( $uploads['path'] ), basename( $uploads['path'] ) );
		}
		return $roots;
	}

	private function archive_files( string $token ): string {
		$root     = untrailingslashit( ABSPATH );
		$excludes = $this->exclude_patterns( $root );
		$roots    = $this->archive_roots( $root, $excludes );
		if ( ! $roots ) {
			throw new S3B_Exception( __( 'Media uploads are switched on but the uploads folder does not exist.', 's3-site-backup' ) );
		}
		$this->log(
			'Archiving ' . implode( ' + ', array_map( static fn( $r ) => '.' === $r[1] ? $r[0] : $r[0] . '/' . $r[1], $roots ) ) .
			( $excludes ? ' (excluding: ' . implode( ', ', $excludes ) . ')' : '' )
		);

		$tar = $this->find_binary( array( 'tar' ), 'S3B_TAR' );
		if ( $tar ) {
			$path = $this->temp( "files-{$token}.tar.gz" );
			$this->tar( $tar, $roots, $path, $excludes );
			return $path;
		}

		if ( class_exists( 'ZipArchive' ) ) {
			$this->log( 'tar not available; using ZipArchive.' );
			$path = $this->temp( "files-{$token}.zip" );
			$this->zip( $roots, $path, $excludes );
			return $path;
		}

		throw new S3B_Exception( 'Cannot archive files: neither the tar command nor the PHP zip extension is available.' );
	}

	private function exclude_patterns( string $root ): array {
		$patterns = array_filter( array_map( 'trim', explode( "\n", (string) $this->settings['excludes'] ) ) );

		// Never archive our own temp files.
		if ( 0 === strpos( $this->work_dir . '/', $root . '/' ) ) {
			$patterns[] = substr( $this->work_dir, strlen( $root ) + 1 );
		}
		return array_values( array_unique( $patterns ) );
	}

	private function tar( string $bin, array $roots, string $dest, array $excludes ): void {
		list( , $version ) = $this->run_cmd( array( $bin, '--version' ) );
		$gnu               = false !== stripos( $version, 'GNU tar' );

		$cmd = array( $bin, '-czf', $dest );
		if ( $gnu ) {
			// Live site: files changing mid-archive (logs, caches) are expected, not errors.
			$cmd[] = '--warning=no-file-changed';
			$cmd[] = '--warning=no-file-removed';
		}
		foreach ( $excludes as $pattern ) {
			$cmd[] = '--exclude=' . $pattern;
		}
		foreach ( $roots as list( $dir, $member ) ) {
			array_push( $cmd, '-C', $dir, $member );
		}

		list( $code, , $stderr ) = $this->run_cmd( $cmd );

		clearstatcache( true, $dest );
		$size = file_exists( $dest ) ? filesize( $dest ) : 0;

		// Exit 1 = some files changed or could not be read; the archive is still usable.
		if ( 1 === $code && $size > 0 ) {
			$this->log( 'tar finished with warnings: ' . $this->tail( $stderr ) );
		} elseif ( 0 !== $code ) {
			throw new S3B_Exception( "tar failed (exit {$code}): " . $this->tail( $stderr ) );
		}
		$this->log( 'Files archived with tar: ' . size_format( $size, 1 ) );
	}

	private function zip( array $roots, string $dest, array $excludes ): void {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $dest, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new S3B_Exception( "Cannot create {$dest}" );
		}

		$count = 0;
		foreach ( $roots as list( $dir, $member ) ) {
			$this->zip_tree( $zip, '.' === $member ? $dir : $dir . '/' . $member, '.' === $member ? '' : $member . '/', $excludes, $count );
		}

		$this->set_status( "Writing zip ({$count} files)" );
		if ( ! $zip->close() ) {
			throw new S3B_Exception( 'Writing the zip archive failed: ' . $zip->getStatusString() );
		}
		$this->log( "Files archived with ZipArchive: {$count} files, " . size_format( filesize( $dest ), 1 ) );
	}

	private function zip_tree( ZipArchive $zip, string $root, string $prefix, array $excludes, int &$count ): void {
		$len    = strlen( $root ) + 1;
		$filter = new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
			function ( SplFileInfo $f ) use ( $len, $excludes, $prefix ) {
				return ! $this->is_excluded( $prefix . str_replace( '\\', '/', substr( $f->getPathname(), $len ) ), $excludes );
			}
		);
		$items  = new RecursiveIteratorIterator( $filter, RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD );

		foreach ( $items as $f ) {
			$rel = $prefix . str_replace( '\\', '/', substr( $f->getPathname(), $len ) );
			if ( $f->isDir() ) {
				$zip->addEmptyDir( $rel );
			} elseif ( $f->isReadable() ) {
				$zip->addFile( $f->getPathname(), $rel );
				if ( in_array( strtolower( $f->getExtension() ), self::STORED_EXT, true ) ) {
					$zip->setCompressionName( $rel, ZipArchive::CM_STORE );
				}
				++$count;
			} else {
				$this->log( "Skipped unreadable file: {$rel}" );
			}
		}
	}

	/**
	 * Same semantics as tar's unanchored --exclude: a pattern matches a path if it matches the
	 * path or any trailing run of whole path components (so "node_modules" hits every one).
	 */
	private function is_excluded( string $rel, array $patterns ): bool {
		$parts = explode( '/', $rel );
		$n     = count( $parts );
		foreach ( $patterns as $p ) {
			for ( $i = 0; $i < $n; $i++ ) {
				if ( fnmatch( $p, implode( '/', array_slice( $parts, $i ) ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------ upload & retention */

	private function upload( S3B_S3_Client $client, string $path, string $key ): array {
		$name  = basename( $key );
		$t0    = microtime( true );
		$size  = filesize( $path );
		$last  = 0;
		$this->set_status( "Uploading {$name}" );
		$this->log( "Uploading {$name} (" . size_format( $size, 1 ) . ')' );

		$result = $client->upload_file(
			$path,
			$key,
			function ( $done, $total ) use ( $name, &$last ) {
				$pct = $total ? (int) floor( $done * 100 / $total ) : 100;
				if ( $pct !== $last ) {
					$last = $pct;
					$this->set_status( "Uploading {$name}: {$pct}%" );
				}
			}
		);

		$secs = max( 0.001, microtime( true ) - $t0 );
		$this->log( sprintf( 'Uploaded %s in %ds (%s/s)', $name, (int) round( $secs ), size_format( $size / $secs, 1 ) ) );

		return array(
			'name'   => $name,
			'key'    => $key,
			'size'   => $result['size'],
			'sha256' => $result['sha256'],
		);
	}

	/**
	 * Keep the newest N complete runs (those with manifest.json), delete the rest.
	 * Only touches folders named like our timestamps. Incomplete runs are left alone for a
	 * day in case another run is still uploading into them.
	 */
	private function apply_retention( S3B_S3_Client $client, string $prefix, string $current ): void {
		$keep = (int) $this->settings['retention'];
		if ( $keep < 1 ) {
			return;
		}

		$runs = array();
		foreach ( $client->list_objects( $prefix ) as $o ) {
			$rest  = substr( $o['key'], strlen( $prefix ) );
			$slash = strpos( $rest, '/' );
			if ( false === $slash ) {
				continue;
			}
			$stamp = substr( $rest, 0, $slash );
			if ( ! preg_match( self::STAMP_REGEX, $stamp ) ) {
				continue;
			}
			$runs[ $stamp ]['keys'][] = $o['key'];
			if ( 'manifest.json' === substr( $rest, $slash + 1 ) ) {
				$runs[ $stamp ]['complete'] = true;
			}
		}
		krsort( $runs, SORT_STRING );

		$kept    = 0;
		$deleted = 0;
		$day_ago = gmdate( 'Y-m-d_His', time() - DAY_IN_SECONDS );
		foreach ( $runs as $stamp => $run ) {
			if ( ! empty( $run['complete'] ) ) {
				if ( $kept < $keep || $stamp === $current ) {
					++$kept;
					continue;
				}
			} elseif ( strcmp( $stamp, $day_ago ) > 0 ) {
				continue;
			}
			foreach ( $run['keys'] as $key ) {
				$client->delete( $key );
			}
			++$deleted;
		}

		$this->log( sprintf( 'Retention: keeping %d backup(s), deleted %d old one(s).', $kept, $deleted ) );
	}

	private function manifest( array $record ): array {
		global $wpdb;
		return array(
			'generator'    => 'S3 Site Backup ' . S3B_VERSION,
			'site_url'     => home_url(),
			'created'      => gmdate( 'c', $record['started'] ),
			'trigger'      => $record['trigger'],
			'wp_version'   => get_bloginfo( 'version' ),
			'php_version'  => PHP_VERSION,
			'db_name'      => DB_NAME,
			'table_prefix' => $wpdb->prefix,
			'abspath'      => ABSPATH,
			'uploads_dir'  => self::uploads_dir()['path'],
			'contents'     => array(
				'database'      => (bool) $this->settings['backup_db'],
				'site_files'    => (bool) $this->settings['backup_files'],
				'media_uploads' => (bool) $this->settings['backup_media'],
			),
			'files'        => array_map(
				static function ( $f ) {
					return array(
						'name'   => $f['name'],
						'size'   => $f['size'],
						'sha256' => $f['sha256'],
					);
				},
				$record['files']
			),
		);
	}

	/* ------------------------------------------------------------------ bookkeeping */

	private function finish( array $record, ?Throwable $error ): array {
		if ( $error ) {
			$record['status'] = 'failed';
			$record['error']  = $error->getMessage();
			// What to do about it, in plain words, for the Overview tab and the failure email.
			$hint = S3B_Connect::explain( $error, $this->settings['provider'] ?? 'r2' );
			if ( '' !== $hint['detail'] ) {
				$record['hint'] = $hint['message'];
			}
			$this->log( 'ERROR: ' . $error->getMessage() );
		}

		foreach ( array_keys( $this->temp_files ) as $path ) {
			$this->delete_temp( $path );
		}

		$record['finished'] = time();
		$total              = array_sum( wp_list_pluck( $record['files'], 'size' ) );
		$this->log(
			sprintf(
				'Backup %s in %s%s.',
				'success' === $record['status'] ? 'finished' : 'FAILED',
				human_time_diff( $record['started'], $record['finished'] + ( $record['finished'] === $record['started'] ? 1 : 0 ) ),
				$total ? ', ' . size_format( $total, 1 ) . ' uploaded' : ''
			)
		);

		$history = get_option( self::HISTORY_OPTION, array() );
		array_unshift( $history, $record );
		update_option( self::HISTORY_OPTION, array_slice( $history, 0, 20 ), false );
		update_option( self::LOG_OPTION, $this->log, false );
		delete_option( self::STATUS_OPTION );
		delete_transient( self::LIST_CACHE );

		if ( 'failed' === $record['status'] ) {
			$this->notify_failure( $record );
		}

		if ( $this->lock ) {
			flock( $this->lock, LOCK_UN );
			fclose( $this->lock );
			$this->lock = null;
		}
		return $record;
	}

	private function notify_failure( array $record ): void {
		$to = $this->settings['notify_email'] ?? '';
		if ( ! is_email( $to ) ) {
			return;
		}
		$site = wp_parse_url( home_url(), PHP_URL_HOST );
		wp_mail(
			$to,
			"[{$site}] Site backup to S3 failed",
			"The backup started at " . wp_date( 'Y-m-d H:i', $record['started'] ) . " failed:\n\n" . ( ! empty( $record['hint'] ) ? $record['hint'] . "\n\n" : '' ) . "{$record['error']}\n\nLog:\n" .
			implode( "\n", array_slice( $this->log, -30 ) ) . "\n\n" . admin_url( 'tools.php?page=s3-site-backup' )
		);
	}

	private function prepare_work_dir(): void {
		if ( ! wp_mkdir_p( $this->work_dir ) || ! is_writable( $this->work_dir ) ) {
			throw new S3B_Exception( "Temp directory {$this->work_dir} is not writable." );
		}
		// Temp files have random names and live only for the run, but keep the folder closed anyway.
		if ( ! file_exists( $this->work_dir . '/index.php' ) ) {
			file_put_contents( $this->work_dir . '/index.php', "<?php\n// Silence is golden.\n" );
			file_put_contents( $this->work_dir . '/.htaccess', "Require all denied\nDeny from all\n" );
		}
	}

	/**
	 * Anything left in the work dir while we hold the lock is from a run that was killed.
	 */
	private function clean_work_dir(): void {
		foreach ( (array) glob( $this->work_dir . '/*' ) as $f ) {
			if ( is_file( $f ) && 'index.php' !== basename( $f ) ) {
				@unlink( $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
	}

	private function acquire_lock(): bool {
		$fh = fopen( $this->work_dir . '/.lock', 'c' );
		if ( ! $fh || ! flock( $fh, LOCK_EX | LOCK_NB ) ) {
			if ( $fh ) {
				fclose( $fh );
			}
			return false;
		}
		$this->lock = $fh;
		return true;
	}

	private function set_status( string $phase ): void {
		update_option(
			self::STATUS_OPTION,
			array(
				'phase'   => $phase,
				'started' => $this->started,
				'updated' => time(),
			),
			false
		);
	}

	private function log( string $line ): void {
		$line        = '[' . wp_date( 'H:i:s' ) . '] ' . $line;
		$this->log[] = $line;
		if ( $this->logger ) {
			( $this->logger )( $line );
		}
	}

	private function temp( string $name ): string {
		$path                      = $this->work_dir . '/' . $name;
		$this->temp_files[ $path ] = true;
		return $path;
	}

	private function delete_temp( string $path ): void {
		if ( file_exists( $path ) ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		unset( $this->temp_files[ $path ] );
	}

	private function tail( string $text, int $lines = 5 ): string {
		$all = array_filter( array_map( 'trim', explode( "\n", trim( $text ) ) ) );
		return implode( ' | ', array_slice( $all, -$lines ) );
	}

	private function find_binary( array $names, string $const ): ?string {
		if ( ! function_exists( 'proc_open' ) ) {
			return null;
		}
		if ( defined( $const ) && is_executable( constant( $const ) ) ) {
			return constant( $const );
		}
		$dirs = array_merge(
			array_filter( explode( PATH_SEPARATOR, (string) getenv( 'PATH' ) ) ),
			array( '/usr/bin', '/bin', '/usr/local/bin', '/usr/local/mysql/bin', '/opt/homebrew/bin', '/opt/local/bin' )
		);
		foreach ( $names as $name ) {
			foreach ( array_unique( $dirs ) as $dir ) {
				$p = rtrim( $dir, '/' ) . '/' . $name;
				if ( @is_executable( $p ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
					return $p;
				}
			}
		}
		return null;
	}

	/**
	 * Run a command without a shell (array form: no escaping issues). Output goes to files,
	 * so a chatty process can never deadlock on a full pipe.
	 *
	 * @return array{0:int,1:string,2:string} exit code, stdout, stderr
	 */
	private function run_cmd( array $cmd ): array {
		$id   = wp_generate_password( 8, false, false );
		$out  = $this->temp( "stdout-{$id}.txt" );
		$err  = $this->temp( "stderr-{$id}.txt" );
		$proc = proc_open(
			$cmd,
			array(
				0 => array( 'file', '/dev/null', 'r' ),
				1 => array( 'file', $out, 'w' ),
				2 => array( 'file', $err, 'w' ),
			),
			$pipes,
			$this->work_dir
		);
		if ( ! is_resource( $proc ) ) {
			throw new S3B_Exception( 'Could not start ' . basename( $cmd[0] ) );
		}
		$code   = proc_close( $proc );
		$stdout = (string) file_get_contents( $out );
		$stderr = (string) file_get_contents( $err );
		$this->delete_temp( $out );
		$this->delete_temp( $err );
		return array( $code, $stdout, $stderr );
	}
}
