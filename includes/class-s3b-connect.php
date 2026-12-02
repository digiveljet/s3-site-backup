<?php
defined( 'ABSPATH' ) || exit;

/**
 * Storage tab connect flow. Two steps, each one AJAX request, so the UI shows real progress:
 *
 *   detect   credentials + S3 API URL/endpoint → account, jurisdiction, region, bucket, folder.
 *            Lists buckets when the URL named none; a bucket-scoped token cannot list, so the
 *            user is asked for the name instead.
 *   connect  optional bucket creation, region lookup (AWS), write test, save.
 *
 * Everything is re-derived on the server from the raw inputs; nothing detected is trusted
 * back from the browser except the bucket name the user picked.
 */
final class S3B_Connect {

	/**
	 * @return array{status:string,...}
	 */
	public static function detect( array $in ): array {
		$ctx    = self::resolve( $in );
		$client = $ctx['client'];

		if ( '' === $ctx['bucket'] ) {
			try {
				$buckets = $client->with_bucket( '' )->list_buckets();
			} catch ( S3B_Exception $e ) {
				if ( 'AccessDenied' === $e->s3_code || 403 === $e->getCode() && 'SignatureDoesNotMatch' !== $e->s3_code && 'InvalidAccessKeyId' !== $e->s3_code ) {
					return self::payload( 'need_bucket', $ctx, array( 'can_list' => false ) );
				}
				throw $e;
			}
			if ( 1 !== count( $buckets ) ) {
				return self::payload(
					'choose_bucket',
					$ctx,
					array(
						'buckets'   => $buckets,
						'suggested' => self::suggested_bucket( $buckets ),
						'can_list'  => true,
					)
				);
			}
			$ctx['bucket']   = $buckets[0];
			$ctx['can_list'] = true;
		}

		return self::payload( 'ready', $ctx, array() );
	}

	/**
	 * @return array{status:string,...}
	 */
	public static function connect( array $in ): array {
		$ctx = self::resolve( $in );
		if ( '' === $ctx['bucket'] ) {
			throw new S3B_Exception( __( 'Choose or enter a bucket first.', 's3-site-backup' ) );
		}
		if ( ! preg_match( '/^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$/', $ctx['bucket'] ) ) {
			throw new S3B_Exception( __( 'Bucket names use 3–63 lowercase letters, numbers and hyphens.', 's3-site-backup' ) );
		}

		$client = $ctx['client']->with_bucket( $ctx['bucket'] );

		if ( ! empty( $in['create'] ) ) {
			$client->create_bucket();
		}

		if ( 'aws' === $ctx['provider'] ) {
			$ctx['region'] = $client->bucket_region();
			$client        = $client->with_bucket( $ctx['bucket'], $ctx['region'] );
		}

		$client->test( self::prefix_for_test() );

		S3B_Settings::save_connection(
			array(
				'provider'   => $ctx['provider'],
				'access_key' => $ctx['access_key'],
				'secret_key' => $ctx['secret_key'],
				'bucket'     => $ctx['bucket'],
				'region'     => $ctx['region'],
				'endpoint'   => $ctx['endpoint'],
				's3_url'     => $ctx['s3_url'],
				'path_style' => $ctx['path_style'],
				'can_list'   => ! empty( $in['can_list'] ),
			)
		);
		delete_transient( S3B_Backup_Runner::LIST_CACHE );

		return self::payload( 'connected', $ctx, array() );
	}

	/**
	 * What the inputs settle without any network call (account, jurisdiction, endpoint,
	 * region, folder), so a failed check can keep those rows ticked. Null if the inputs
	 * themselves are invalid.
	 */
	public static function preview( array $in ): ?array {
		try {
			$detected = self::payload( 'preview', self::resolve( $in ), array() )['detected'];
		} catch ( Throwable $e ) {
			return null;
		}
		if ( 'aws' === ( $in['provider'] ?? '' ) ) {
			$detected['region'] = ''; // Not known until the bucket is found.
		}
		return $detected;
	}

	/**
	 * Build the connection context from raw form input (constants win, a blank secret means
	 * "keep the saved one").
	 */
	private static function resolve( array $in ): array {
		$saved    = S3B_Settings::get();
		$provider = S3B_Settings::is_constant( 'provider' ) ? $saved['provider'] : (string) ( $in['provider'] ?? 'r2' );
		if ( ! in_array( $provider, S3B_Settings::PROVIDERS, true ) ) {
			$provider = 'r2';
		}

		$access = S3B_Settings::is_constant( 'access_key' ) ? $saved['access_key'] : trim( (string) ( $in['access_key'] ?? '' ) );
		$secret = S3B_Settings::is_constant( 'secret_key' ) ? $saved['secret_key'] : trim( (string) ( $in['secret_key'] ?? '' ) );
		if ( '' === $secret && $access === $saved['access_key'] ) {
			$secret = $saved['secret_key'];
		}
		if ( '' === $access ) {
			throw self::field_error( 'access_key', __( 'Enter the Access Key ID.', 's3-site-backup' ) );
		}
		if ( '' === $secret ) {
			throw self::field_error( 'secret_key', __( 'Enter the Secret Access Key.', 's3-site-backup' ) );
		}

		$bucket = strtolower( trim( (string) ( $in['bucket'] ?? '' ) ) );
		$ctx    = array(
			'provider'     => $provider,
			'access_key'   => $access,
			'secret_key'   => $secret,
			'bucket'       => $bucket,
			'account'      => '',
			'jurisdiction' => '',
			's3_url'       => '',
			'endpoint'     => '',
			'region'       => 'auto',
			'path_style'   => true,
			'can_list'     => ! empty( $in['can_list'] ),
		);

		if ( 'r2' === $provider ) {
			$url    = (string) ( $in['s3_url'] ?? '' );
			$parsed = S3B_Settings::is_constant( 'endpoint' ) ? S3B_Settings::parse_r2( $saved['endpoint'] ) : S3B_Settings::parse_r2( $url );
			if ( ! $parsed ) {
				throw self::field_error(
					's3_url',
					'' === trim( $url )
						? __( 'Paste the S3 API URL from Cloudflare.', 's3-site-backup' )
						: __( 'That is not an R2 S3 API URL. It looks like https://<account-id>.r2.cloudflarestorage.com, optionally followed by /bucket-name.', 's3-site-backup' )
				);
			}
			$ctx['account']      = $parsed['account'];
			$ctx['jurisdiction'] = $parsed['jurisdiction'];
			$ctx['endpoint']     = S3B_Settings::r2_endpoint( $parsed['account'], $parsed['jurisdiction'] );
			$ctx['s3_url']       = trim( $url );
			if ( '' === $ctx['bucket'] ) {
				$ctx['bucket'] = $parsed['bucket'];
			}
		} elseif ( 'aws' === $provider ) {
			$ctx['region']     = 'us-east-1'; // Listing works from here for every region; the bucket's own region is looked up on connect.
			$ctx['path_style'] = false;
		} else {
			$endpoint = trim( (string) ( $in['endpoint'] ?? '' ) );
			if ( '' !== $endpoint && ! preg_match( '#^https?://#i', $endpoint ) ) {
				$endpoint = 'https://' . $endpoint;
			}
			$endpoint = untrailingslashit( esc_url_raw( $endpoint, array( 'http', 'https' ) ) );
			if ( '' === $endpoint || ! wp_parse_url( $endpoint, PHP_URL_HOST ) ) {
				throw self::field_error( 'endpoint', __( 'Enter the provider’s S3 endpoint URL.', 's3-site-backup' ) );
			}
			$ctx['endpoint'] = $endpoint;
			$ctx['region']   = sanitize_text_field( (string) ( $in['region'] ?? '' ) ) ?: 'us-east-1';
		}

		$ctx['client'] = ( new S3B_S3_Client(
			array(
				'access_key' => $ctx['access_key'],
				'secret_key' => $ctx['secret_key'],
				'bucket'     => $ctx['bucket'],
				'region'     => $ctx['region'],
				'endpoint'   => $ctx['endpoint'],
				'path_style' => $ctx['path_style'],
			)
		) )->fail_fast();

		return $ctx;
	}

	private static function payload( string $status, array $ctx, array $extra ): array {
		$labels = array(
			''        => __( 'Default', 's3-site-backup' ),
			'eu'      => __( 'EU', 's3-site-backup' ),
			'fedramp' => __( 'FedRAMP', 's3-site-backup' ),
			'us'      => __( 'US', 's3-site-backup' ),
		);
		return array_merge(
			array(
				'status'   => $status,
				'provider' => $ctx['provider'],
				'detected' => array(
					'account'      => $ctx['account'],
					'jurisdiction' => 'r2' === $ctx['provider'] ? $labels[ $ctx['jurisdiction'] ] : '',
					'endpoint'     => 'other' === $ctx['provider'] ? $ctx['endpoint'] : '',
					'region'       => $ctx['region'],
					'bucket'       => $ctx['bucket'],
					'folder'       => S3B_Settings::prefix(),
				),
				'can_list' => (bool) $ctx['can_list'],
			),
			$extra
		);
	}

	/** Test object goes under the backup folder, which is where write access matters. */
	private static function prefix_for_test(): string {
		return S3B_Settings::prefix();
	}

	private static function suggested_bucket( array $existing ): string {
		$base = strtolower( preg_replace( '/[^a-z0-9]+/i', '-', S3B_Settings::auto_prefix() ) );
		$name = trim( substr( $base, 0, 52 ), '-' ) . '-backups';
		return in_array( $name, $existing, true ) ? '' : $name;
	}

	private static function field_error( string $field, string $message ): S3B_Exception {
		$e          = new S3B_Exception( $message );
		$e->s3_code = 'field:' . $field;
		return $e;
	}

	/**
	 * Turn an exception into what went wrong and how to fix it, in the user's terms.
	 *
	 * @return array{message:string,field:string,detail:string}
	 */
	public static function explain( Throwable $e, string $provider = 'r2' ): array {
		$code   = $e instanceof S3B_Exception ? $e->s3_code : '';
		$raw    = $e->getMessage();
		$field  = '';
		$token  = 'r2' === $provider ? __( 'the R2 API token screen', 's3-site-backup' ) : __( 'your provider', 's3-site-backup' );
		$detail = $raw;

		if ( 0 === strpos( $code, 'field:' ) ) {
			return array(
				'message' => $raw,
				'field'   => substr( $code, 6 ),
				'detail'  => '',
			);
		}

		switch ( $code ) {
			case 'SignatureDoesNotMatch':
				/* translators: %s: where the keys come from */
				$message = sprintf( __( 'The Secret Access Key does not match the Access Key ID. Copy both again from %s.', 's3-site-backup' ), $token );
				$field   = 'secret_key';
				break;
			case 'InvalidAccessKeyId':
			case 'InvalidArgument':
				/* translators: %s: where the keys come from */
				$message = sprintf( __( 'This Access Key ID is not recognised. Check it was copied in full from %s, and that the token has not been deleted.', 's3-site-backup' ), $token );
				$field   = 'access_key';
				break;
			case 'AccessDenied':
				$message = 'r2' === $provider
					? __( 'The token is not allowed to write to this bucket. Give it Object Read & Write permission on the bucket, or use an Admin Read & Write token.', 's3-site-backup' )
					: __( 'These credentials are not allowed to write to this bucket. Allow PutObject, GetObject, DeleteObject and ListBucket on it.', 's3-site-backup' );
				break;
			case 'NoSuchBucket':
				$message = 'r2' === $provider
					? __( 'No bucket with that name in this account. EU and FedRAMP buckets need their own URL (…eu.r2.cloudflarestorage.com); copy the URL from the bucket’s Settings page.', 's3-site-backup' )
					: __( 'No bucket with that name exists for these credentials.', 's3-site-backup' );
				$field   = 'bucket';
				break;
			case 'BucketAlreadyExists':
				$message = __( 'That bucket name is taken by another account. Bucket names are global on this provider; pick another.', 's3-site-backup' );
				$field   = 'bucket';
				break;
			case 'BucketAlreadyOwnedByYou':
				$message = __( 'You already own a bucket with that name. Choose it from the list instead of creating it.', 's3-site-backup' );
				$field   = 'bucket';
				break;
			case 'PermanentRedirect':
			case 'AuthorizationHeaderMalformed':
				$message = __( 'The bucket is in a different region than expected. Reconnect so the region is detected again.', 's3-site-backup' );
				break;
			default:
				if ( $e instanceof S3B_Exception && 0 === $e->getCode() && false !== stripos( $raw, 'resolve' ) ) {
					$message = __( 'The storage server could not be found. Check the URL for typos.', 's3-site-backup' );
					$field   = 'r2' === $provider ? 's3_url' : ( 'other' === $provider ? 'endpoint' : '' );
				} elseif ( $e instanceof S3B_Exception && 0 === $e->getCode() ) {
					$message = __( 'Could not reach the storage server from this website. The host may block outgoing connections; ask them to allow HTTPS to the storage endpoint.', 's3-site-backup' );
				} else {
					$message = $raw;
					$detail  = '';
				}
		}

		return array(
			'message' => $message,
			'field'   => $field,
			'detail'  => $detail,
		);
	}
}
