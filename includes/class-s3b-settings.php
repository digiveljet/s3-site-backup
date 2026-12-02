<?php
defined( 'ABSPATH' ) || exit;

/**
 * Settings storage. Credentials can be locked in wp-config.php with constants:
 *
 *   define( 'S3B_PROVIDER',   'r2' );          // r2 | aws | other
 *   define( 'S3B_ACCESS_KEY', '...' );
 *   define( 'S3B_SECRET_KEY', '...' );
 *   define( 'S3B_BUCKET',     '...' );
 *   define( 'S3B_ENDPOINT',   'https://<account>.r2.cloudflarestorage.com' );
 *   define( 'S3B_REGION',     'auto' );
 *
 * Storage is normally connected through the Storage tab, which detects endpoint, region,
 * addressing and bucket from the credentials. A secret saved there is stored encrypted with
 * the site's AUTH salt, so a leaked copy of the database alone does not expose it.
 */
final class S3B_Settings {

	const OPTION = 's3b_settings';

	const CONSTANTS = array(
		'provider'   => 'S3B_PROVIDER',
		'access_key' => 'S3B_ACCESS_KEY',
		'secret_key' => 'S3B_SECRET_KEY',
		'bucket'     => 'S3B_BUCKET',
		'region'     => 'S3B_REGION',
		'endpoint'   => 'S3B_ENDPOINT',
	);

	const PROVIDERS = array( 'r2', 'aws', 'other' );

	const SCHEDULES = array( 'off', 'twicedaily', 'daily', 'weekly' );

	/** Storage classes each provider accepts ('' = provider default). */
	const STORAGE_CLASSES = array(
		'r2'    => array( '', 'STANDARD_IA' ),
		'aws'   => array( '', 'STANDARD_IA', 'ONEZONE_IA', 'INTELLIGENT_TIERING', 'GLACIER_IR' ),
		'other' => array( '' ),
	);

	const R2_HOST = '.r2.cloudflarestorage.com';

	/** Set while the connect flow writes already-final values, so sanitize passes them through. */
	private static bool $raw_save = false;

	public static function defaults(): array {
		return array(
			'provider'      => 'r2',
			'access_key'    => '',
			'secret_key'    => '',
			'bucket'        => '',
			'region'        => 'auto',
			'endpoint'      => '',
			's3_url'        => '',
			'path_style'    => true,
			'can_list'      => false,
			'verified'      => 0,
			'prefix'        => '',
			'storage_class' => '',
			'schedule'      => 'daily',
			'time'          => '03:00',
			'retention'     => 14,
			'backup_db'     => true,
			'backup_files'  => true,
			'backup_media'  => true,
			'excludes'      => implode(
				"\n",
				array(
					'.git',
					'node_modules',
					'wp-content/cache',
					'wp-content/upgrade',
					'wp-content/upgrade-temp-backup',
					'wp-content/updraft',
					'wp-content/ai1wm-backups',
				)
			),
			'notify_email'  => (string) get_option( 'admin_email' ),
		);
	}

	/**
	 * Effective settings: saved values, decrypted, with wp-config constants on top.
	 */
	public static function get(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$s     = wp_parse_args( $saved, self::defaults() );

		// Settings saved before providers existed: infer from the endpoint.
		if ( ! isset( $saved['provider'] ) && '' !== $s['access_key'] ) {
			$s['provider'] = false !== strpos( $s['endpoint'], self::R2_HOST ) ? 'r2' : ( '' === $s['endpoint'] ? 'aws' : 'other' );
		}

		$s['secret_key'] = self::decrypt( (string) $s['secret_key'] );

		foreach ( self::CONSTANTS as $field => $const ) {
			if ( defined( $const ) ) {
				$s[ $field ] = (string) constant( $const );
			}
		}
		if ( ! in_array( $s['provider'], self::PROVIDERS, true ) ) {
			$s['provider'] = 'r2';
		}
		return $s;
	}

	public static function is_constant( string $field ): bool {
		return isset( self::CONSTANTS[ $field ] ) && defined( self::CONSTANTS[ $field ] );
	}

	/** True when any connection detail is locked in wp-config.php. */
	public static function has_constants(): bool {
		foreach ( self::CONSTANTS as $const ) {
			if ( defined( $const ) ) {
				return true;
			}
		}
		return false;
	}

	public static function is_configured( ?array $s = null ): bool {
		$s = $s ?? self::get();
		return '' !== $s['access_key'] && '' !== $s['secret_key'] && '' !== $s['bucket']
			&& ( 'aws' === $s['provider'] || '' !== $s['endpoint'] );
	}

	public static function client( ?array $s = null ): S3B_S3_Client {
		$s = $s ?? self::get();
		if ( ! self::is_configured( $s ) ) {
			throw new S3B_Exception( __( 'Storage is not connected yet. Open the Storage tab to connect it.', 's3-site-backup' ) );
		}
		return new S3B_S3_Client(
			array(
				'access_key'    => $s['access_key'],
				'secret_key'    => $s['secret_key'],
				'bucket'        => $s['bucket'],
				'region'        => $s['region'] ?: ( 'r2' === $s['provider'] ? 'auto' : 'us-east-1' ),
				'endpoint'      => 'aws' === $s['provider'] ? '' : $s['endpoint'],
				'path_style'    => (bool) $s['path_style'],
				'storage_class' => in_array( $s['storage_class'], self::STORAGE_CLASSES[ $s['provider'] ], true ) ? $s['storage_class'] : '',
				'part_size'     => defined( 'S3B_PART_SIZE_MB' ) ? (int) S3B_PART_SIZE_MB * MB_IN_BYTES : 64 * MB_IN_BYTES,
			)
		);
	}

	/**
	 * Object key prefix for this site, with trailing slash ('' = bucket root).
	 * Left empty it follows the site's current host, so a staging clone with a copied
	 * database never writes into (or prunes) production's folder.
	 */
	public static function prefix( ?array $s = null ): string {
		$s      = $s ?? self::get();
		$prefix = '' !== $s['prefix'] ? $s['prefix'] : self::auto_prefix();
		return '' === $prefix ? '' : $prefix . '/';
	}

	public static function auto_prefix(): string {
		return self::sanitize_prefix( preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	}

	public static function sanitize_prefix( string $prefix ): string {
		$prefix = preg_replace( '#[^A-Za-z0-9._/\-]#', '', $prefix );
		$prefix = preg_replace( '#/+#', '/', $prefix );
		return trim( $prefix, '/' );
	}

	/**
	 * Parse what Cloudflare shows as the S3 API URL, with or without a bucket path, or a bare
	 * 32-character account ID.
	 *
	 * @return array{account:string,jurisdiction:string,bucket:string}|null
	 */
	public static function parse_r2( string $input ): ?array {
		$input = trim( $input );
		if ( preg_match( '/^[0-9a-f]{32}$/i', $input ) ) {
			return array(
				'account'      => strtolower( $input ),
				'jurisdiction' => '',
				'bucket'       => '',
			);
		}
		if ( ! preg_match( '#^(?:https?://)?([0-9a-f]{32})(?:\.(eu|fedramp|us))?\.r2\.cloudflarestorage\.com(?::443)?(?:/([a-z0-9][a-z0-9-]{1,61}[a-z0-9]))?/?$#i', $input, $m ) ) {
			return null;
		}
		return array(
			'account'      => strtolower( $m[1] ),
			'jurisdiction' => strtolower( $m[2] ?? '' ),
			'bucket'       => strtolower( $m[3] ?? '' ),
		);
	}

	public static function r2_endpoint( string $account, string $jurisdiction ): string {
		return 'https://' . $account . ( '' !== $jurisdiction ? '.' . $jurisdiction : '' ) . self::R2_HOST;
	}

	/**
	 * Store a verified connection from the Storage tab. Values are final (secret in plain text,
	 * encrypted here); schedule and contents settings are left as they are.
	 */
	public static function save_connection( array $conn ): void {
		$saved = get_option( self::OPTION, array() );
		$saved = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );

		foreach ( array( 'provider', 'access_key', 'bucket', 'region', 'endpoint', 's3_url', 'path_style', 'can_list' ) as $f ) {
			if ( array_key_exists( $f, $conn ) && ! self::is_constant( $f ) ) {
				$saved[ $f ] = $conn[ $f ];
			}
		}
		if ( isset( $conn['secret_key'] ) && '' !== $conn['secret_key'] && ! self::is_constant( 'secret_key' ) ) {
			$saved['secret_key'] = self::encrypt( $conn['secret_key'] );
		}
		if ( ! in_array( $saved['storage_class'], self::STORAGE_CLASSES[ $saved['provider'] ], true ) ) {
			$saved['storage_class'] = '';
		}
		$saved['verified'] = time();

		self::$raw_save = true;
		update_option( self::OPTION, $saved, false );
		self::$raw_save = false;
	}

	public static function disconnect(): void {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			return;
		}
		foreach ( array( 'access_key', 'secret_key', 'bucket', 'endpoint', 's3_url' ) as $f ) {
			$saved[ $f ] = '';
		}
		$saved['verified'] = 0;
		self::$raw_save    = true;
		update_option( self::OPTION, $saved, false );
		self::$raw_save = false;
	}

	public static function mark_verified(): void {
		$saved = get_option( self::OPTION, array() );
		if ( is_array( $saved ) ) {
			$saved['verified'] = time();
			self::$raw_save    = true;
			update_option( self::OPTION, $saved, false );
			self::$raw_save = false;
		}
	}

	/**
	 * register_setting() sanitize callback for the Schedule & contents and Storage advanced
	 * forms. Each form submits only its own fields; missing fields keep their stored value.
	 * Connection details are only ever written by save_connection().
	 */
	public static function sanitize( $input ): array {
		if ( self::$raw_save ) {
			return is_array( $input ) ? $input : array();
		}
		$input = is_array( $input ) ? wp_unslash( $input ) : array();
		$old   = get_option( self::OPTION, array() );
		$out   = wp_parse_args( is_array( $old ) ? $old : array(), self::defaults() );

		if ( isset( $input['prefix'] ) ) {
			$out['prefix'] = self::sanitize_prefix( $input['prefix'] );
		}

		if ( isset( $input['storage_class'] ) ) {
			$allowed              = self::STORAGE_CLASSES[ in_array( $out['provider'], self::PROVIDERS, true ) ? $out['provider'] : 'r2' ];
			$out['storage_class'] = in_array( $input['storage_class'], $allowed, true ) ? $input['storage_class'] : '';
		}

		if ( isset( $input['schedule'] ) ) {
			$out['schedule'] = in_array( $input['schedule'], self::SCHEDULES, true ) ? $input['schedule'] : 'off';
		}

		if ( isset( $input['time'] ) ) {
			$out['time'] = preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $input['time'] ) ? $input['time'] : '03:00';
		}

		if ( isset( $input['retention'] ) ) {
			$out['retention'] = max( 0, min( 1000, (int) $input['retention'] ) );
		}

		if ( isset( $input['excludes'] ) ) {
			$lines           = array_filter( array_map( array( __CLASS__, 'sanitize_exclude' ), explode( "\n", $input['excludes'] ) ) );
			$out['excludes'] = implode( "\n", array_unique( $lines ) );
		}

		if ( isset( $input['notify_email'] ) ) {
			$out['notify_email'] = sanitize_email( $input['notify_email'] );
		}

		// Checkboxes: the form lists the ones it rendered, so an unchecked box reads as false
		// while boxes on other tabs keep their value.
		foreach ( (array) ( $input['_checkboxes'] ?? array() ) as $f ) {
			if ( in_array( $f, array( 'backup_db', 'backup_files', 'backup_media' ), true ) ) {
				$out[ $f ] = ! empty( $input[ $f ] );
			}
		}

		return $out;
	}

	private static function sanitize_exclude( string $line ): string {
		$line = trim( str_replace( '\\', '/', $line ) );
		$line = ltrim( preg_replace( '#^\./#', '', $line ), '/' );
		return rtrim( $line, '/' );
	}

	/**
	 * Recreate the recurring cron event from the current settings.
	 */
	public static function reschedule(): void {
		wp_clear_scheduled_hook( S3B_CRON_HOOK );

		$s = self::get();
		if ( 'off' === $s['schedule'] || ! self::is_configured( $s ) ) {
			return;
		}

		list( $h, $m ) = array_map( 'intval', explode( ':', $s['time'] ) );
		$now           = new DateTimeImmutable( 'now', wp_timezone() );
		$next          = $now->setTime( $h, $m );
		if ( $next <= $now ) {
			$next = $next->modify( '+1 day' );
		}
		wp_schedule_event( $next->getTimestamp(), $s['schedule'], S3B_CRON_HOOK );
	}

	private static function crypto_key(): string {
		return sodium_crypto_generichash( wp_salt( 'auth' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	private static function encrypt( string $plain ): string {
		if ( '' === $plain || ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return $plain;
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return 'enc:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::crypto_key() ) );
	}

	private static function decrypt( string $value ): string {
		if ( 0 !== strpos( $value, 'enc:' ) || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return $value;
		}
		$raw = base64_decode( substr( $value, 4 ), true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::crypto_key()
		);
		// Salts changed since it was saved: treat as not set, the admin reconnects.
		return false === $plain ? '' : $plain;
	}
}
