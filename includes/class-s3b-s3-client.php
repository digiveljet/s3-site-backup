<?php
defined( 'ABSPATH' ) || exit;

/**
 * Minimal S3 client: Signature V4, streamed multipart uploads, list, delete, presigned GET.
 * No SDK dependency. Works with AWS and S3-compatible providers (Cloudflare R2, Backblaze B2,
 * Wasabi, Hetzner, UpCloud, MinIO, …) through a custom endpoint.
 */
class S3B_S3_Client {

	const MIN_PART_SIZE = 5 * MB_IN_BYTES;
	const MAX_PARTS     = 10000;
	const RETRIES       = 4;

	private string $access_key;
	private string $secret_key;
	private string $bucket;
	private string $region;
	private string $endpoint;
	private bool $path_style;
	private string $storage_class;
	private int $part_size;
	private bool $aws_default_endpoint = false;
	private int $retries               = self::RETRIES;

	public function __construct( array $c ) {
		if ( ! function_exists( 'curl_init' ) ) {
			throw new S3B_Exception( 'The PHP curl extension is required.' );
		}
		$this->access_key    = $c['access_key'];
		$this->secret_key    = $c['secret_key'];
		$this->bucket        = $c['bucket'];
		$this->region        = $c['region'];
		$this->storage_class = $c['storage_class'] ?? '';
		$this->part_size     = max( self::MIN_PART_SIZE, (int) ( $c['part_size'] ?? 64 * MB_IN_BYTES ) );

		if ( ! empty( $c['endpoint'] ) ) {
			$this->endpoint   = rtrim( $c['endpoint'], '/' );
			$this->path_style = (bool) $c['path_style'];
		} else {
			$this->endpoint             = 'https://s3.' . $this->region . '.amazonaws.com';
			$this->aws_default_endpoint = true;
			// Bucket names with dots break virtual-host TLS certificates.
			$this->path_style = (bool) $c['path_style'] || false !== strpos( $this->bucket, '.' );
		}
	}

	public function bucket(): string {
		return $this->bucket;
	}

	/* ------------------------------------------------------------------ uploads */

	/**
	 * Upload a local file, using multipart for anything bigger than one part.
	 *
	 * @param callable|null $progress fn( int $bytes_done, int $bytes_total )
	 * @return array{size:int,sha256:string}
	 */
	public function upload_file( string $path, string $key, ?callable $progress = null ): array {
		clearstatcache( true, $path );
		$size = filesize( $path );
		if ( false === $size ) {
			throw new S3B_Exception( "Cannot read {$path}" );
		}

		$whole = hash_init( 'sha256' );

		if ( $size <= $this->part_size ) {
			$hash = $this->hash_range( $path, 0, $size, $whole );
			$this->with_retries(
				function () use ( $path, $size, $key, $hash ) {
					return $this->request( 'PUT', $key, array(), $this->object_headers(), array( $path, 0, $size, $hash ) );
				}
			);
			if ( $progress ) {
				$progress( $size, $size );
			}
			return array( 'size' => $size, 'sha256' => hash_final( $whole ) );
		}

		$part_size = max( $this->part_size, (int) ceil( $size / ( self::MAX_PARTS - 1 ) ) );

		$res       = $this->request( 'POST', $key, array( 'uploads' => '' ), $this->object_headers() );
		$upload_id = (string) $this->xml( $res['body'] )->UploadId;
		if ( '' === $upload_id ) {
			throw new S3B_Exception( 'CreateMultipartUpload returned no UploadId.' );
		}

		$etags = array();
		try {
			$offset = 0;
			$part   = 1;
			while ( $offset < $size ) {
				$length = min( $part_size, $size - $offset );
				$hash   = $this->hash_range( $path, $offset, $length, $whole );
				$query  = array(
					'partNumber' => (string) $part,
					'uploadId'   => $upload_id,
				);
				$res    = $this->with_retries(
					function () use ( $key, $query, $path, $offset, $length, $hash ) {
						return $this->request( 'PUT', $key, $query, array(), array( $path, $offset, $length, $hash ) );
					}
				);
				if ( empty( $res['headers']['etag'] ) ) {
					throw new S3B_Exception( "UploadPart {$part} returned no ETag." );
				}
				$etags[ $part ] = $res['headers']['etag'];
				$offset        += $length;
				++$part;
				if ( $progress ) {
					$progress( $offset, $size );
				}
			}

			$xml = '<CompleteMultipartUpload>';
			foreach ( $etags as $n => $etag ) {
				$xml .= '<Part><PartNumber>' . $n . '</PartNumber><ETag>' . htmlspecialchars( $etag, ENT_XML1 ) . '</ETag></Part>';
			}
			$xml .= '</CompleteMultipartUpload>';

			$res = $this->with_retries(
				function () use ( $key, $upload_id, $xml ) {
					$r = $this->request( 'POST', $key, array( 'uploadId' => $upload_id ), array( 'content-type' => 'application/xml' ), $xml );
					// CompleteMultipartUpload can fail with HTTP 200 and an <Error> body.
					if ( false !== strpos( $r['body'], '<Error>' ) ) {
						throw new S3B_Exception( 'CompleteMultipartUpload failed: ' . $this->error_message( $r['body'] ) );
					}
					return $r;
				}
			);
		} catch ( Throwable $e ) {
			try {
				$this->request( 'DELETE', $key, array( 'uploadId' => $upload_id ) );
			} catch ( Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
				// Best effort; a bucket lifecycle rule should clean leftovers.
			}
			throw $e;
		}

		return array( 'size' => $size, 'sha256' => hash_final( $whole ) );
	}

	public function put_string( string $key, string $body, string $content_type = 'application/octet-stream' ): void {
		$headers                 = $this->object_headers();
		$headers['content-type'] = $content_type;
		$this->with_retries(
			function () use ( $key, $headers, $body ) {
				return $this->request( 'PUT', $key, array(), $headers, $body );
			}
		);
	}

	public function delete( string $key ): void {
		$this->request( 'DELETE', $key );
	}

	/**
	 * @return array<int,array{key:string,size:int,modified:string}>
	 */
	public function list_objects( string $prefix ): array {
		$out   = array();
		$token = null;
		do {
			$query = array(
				'list-type' => '2',
				'prefix'    => $prefix,
			);
			if ( null !== $token ) {
				$query['continuation-token'] = $token;
			}
			$xml = $this->xml( $this->request( 'GET', null, $query )['body'] );
			foreach ( $xml->Contents as $c ) {
				$out[] = array(
					'key'      => (string) $c->Key,
					'size'     => (int) $c->Size,
					'modified' => (string) $c->LastModified,
				);
			}
			$token = 'true' === (string) $xml->IsTruncated ? (string) $xml->NextContinuationToken : null;
		} while ( $token );

		return $out;
	}

	/**
	 * Write + delete a small object: proves credentials, bucket, region and write access.
	 */
	public function test( string $prefix ): void {
		$key = $prefix . '.s3-site-backup-test';
		$this->put_string( $key, 'ok ' . gmdate( 'c' ), 'text/plain' );
		$this->delete( $key );
	}

	/**
	 * A copy that never retries: interactive checks should answer in seconds, not back off.
	 */
	public function fail_fast(): self {
		$clone          = clone $this;
		$clone->retries = 1;
		return $clone;
	}

	/**
	 * The same credentials and endpoint, pointed at another bucket ('' = service level).
	 */
	public function with_bucket( string $bucket, ?string $region = null ): self {
		$clone         = clone $this;
		$clone->bucket = $bucket;
		if ( null !== $region ) {
			$clone->region = $region;
			if ( $this->aws_default_endpoint ) {
				$clone->endpoint = 'https://s3.' . $region . '.amazonaws.com';
			}
		}
		if ( $clone->aws_default_endpoint ) {
			$clone->path_style = false !== strpos( $bucket, '.' );
		}
		return $clone;
	}

	/**
	 * Bucket names the credentials can see. Needs a service-level client (bucket '').
	 * Bucket-scoped tokens get AccessDenied here; callers treat that as "ask for the name".
	 *
	 * @return string[]
	 */
	public function list_buckets(): array {
		$xml   = $this->xml( $this->with_bucket( '' )->request( 'GET', null )['body'] );
		$names = array();
		if ( isset( $xml->Buckets ) ) {
			foreach ( $xml->Buckets->Bucket as $b ) {
				$names[] = (string) $b->Name;
			}
		}
		sort( $names, SORT_STRING );
		return $names;
	}

	/**
	 * The bucket's real region. AWS reports it in x-amz-bucket-region even on the 301/403
	 * answers it gives when asked in the wrong region.
	 */
	public function bucket_region(): string {
		try {
			$res = $this->request( 'HEAD', null );
			return $res['headers']['x-amz-bucket-region'] ?? $this->region;
		} catch ( S3B_Exception $e ) {
			if ( ! empty( $e->headers['x-amz-bucket-region'] ) ) {
				return $e->headers['x-amz-bucket-region'];
			}
			throw $e;
		}
	}

	public function create_bucket(): void {
		$body = '';
		// AWS wants a location for anything outside us-east-1; R2 ('auto') and most others do not.
		if ( $this->aws_default_endpoint && 'us-east-1' !== $this->region ) {
			$body = '<CreateBucketConfiguration xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><LocationConstraint>' . $this->region . '</LocationConstraint></CreateBucketConfiguration>';
		}
		$this->request( 'PUT', null, array(), '' !== $body ? array( 'content-type' => 'application/xml' ) : array(), $body );
	}

	public function presigned_url( string $key, int $expires = HOUR_IN_SECONDS ): string {
		list( $scheme, $host, $path ) = $this->target( $key );
		$amz_date                     = $this->amz_date();
		$scope                        = substr( $amz_date, 0, 8 ) . "/{$this->region}/s3/aws4_request";

		$query = array(
			'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
			'X-Amz-Credential'    => $this->access_key . '/' . $scope,
			'X-Amz-Date'          => $amz_date,
			'X-Amz-Expires'       => (string) $expires,
			'X-Amz-SignedHeaders' => 'host',
		);
		$qs    = $this->canonical_query( $query );
		$creq  = "GET\n{$path}\n{$qs}\nhost:{$host}\n\nhost\nUNSIGNED-PAYLOAD";
		$sig   = $this->signature( $amz_date, $creq );

		return "{$scheme}://{$host}{$path}?{$qs}&X-Amz-Signature={$sig}";
	}

	/* ------------------------------------------------------------------ transport */

	/**
	 * @param string|null              $key  Object key, or null for bucket-level requests.
	 * @param string|array|null        $body String body, or [path, offset, length, sha256] to stream a file range.
	 * @return array{status:int,headers:array,body:string}
	 */
	private function request( string $method, ?string $key, array $query = array(), array $headers = array(), $body = null ): array {
		list( $scheme, $host, $path ) = $this->target( $key );

		$file = is_array( $body ) ? $body : null;
		if ( $file ) {
			$payload_hash = $file[3];
		} else {
			$body         = (string) $body;
			$payload_hash = hash( 'sha256', $body );
		}

		$qs      = $this->canonical_query( $query );
		$headers = $this->sign( $method, $host, $path, $qs, $headers, $payload_hash );

		$curl_headers = array( 'Expect:' );
		foreach ( $headers as $name => $value ) {
			$curl_headers[] = $name . ': ' . $value;
		}

		$url  = "{$scheme}://{$host}{$path}" . ( '' !== $qs ? '?' . $qs : '' );
		$ch   = curl_init( $url );
		$resp = array();
		$fh   = null;

		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER  => true,
				CURLOPT_HTTPHEADER      => $curl_headers,
				CURLOPT_CONNECTTIMEOUT  => 1 === $this->retries ? 10 : 30,
				// No total timeout (big parts on slow links); abort only on a stalled transfer.
				CURLOPT_LOW_SPEED_LIMIT => 1024,
				CURLOPT_LOW_SPEED_TIME  => 120,
				CURLOPT_HEADERFUNCTION  => static function ( $ch, $line ) use ( &$resp ) {
					$parts = explode( ':', $line, 2 );
					if ( 2 === count( $parts ) ) {
						$resp[ strtolower( trim( $parts[0] ) ) ] = trim( $parts[1] );
					}
					return strlen( $line );
				},
			)
		);

		$ca_bundle = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
		if ( is_readable( $ca_bundle ) ) {
			curl_setopt( $ch, CURLOPT_CAINFO, $ca_bundle );
		}

		if ( $file ) {
			list( $fpath, $offset, $length ) = $file;
			$fh                              = fopen( $fpath, 'rb' );
			if ( ! $fh || 0 !== fseek( $fh, $offset ) ) {
				throw new S3B_Exception( "Cannot read {$fpath}" );
			}
			$remaining = $length;
			curl_setopt_array(
				$ch,
				array(
					CURLOPT_UPLOAD       => true,
					CURLOPT_INFILE       => $fh,
					CURLOPT_INFILESIZE   => $length,
					CURLOPT_READFUNCTION => static function ( $ch, $unused, $len ) use ( $fh, &$remaining ) {
						if ( $remaining <= 0 ) {
							return '';
						}
						$data       = (string) fread( $fh, min( $len, $remaining ) );
						$remaining -= strlen( $data );
						return $data;
					},
				)
			);
		} elseif ( 'HEAD' === $method ) {
			curl_setopt( $ch, CURLOPT_NOBODY, true );
		} elseif ( 'POST' === $method ) {
			curl_setopt( $ch, CURLOPT_POST, true );
			curl_setopt( $ch, CURLOPT_POSTFIELDS, $body );
		} else {
			curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, $method );
			if ( '' !== $body ) {
				curl_setopt( $ch, CURLOPT_POSTFIELDS, $body );
			}
		}

		$response = curl_exec( $ch );
		$status   = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		$error    = curl_error( $ch );
		if ( PHP_VERSION_ID < 80000 ) {
			curl_close( $ch );
		}
		if ( $fh ) {
			fclose( $fh );
		}

		if ( false === $response ) {
			throw new S3B_Exception( "{$method} {$url} failed: {$error}", 0 );
		}
		if ( $status < 200 || $status >= 300 ) {
			$e          = new S3B_Exception( "S3 {$method} " . ( $key ?? '/' ) . " → HTTP {$status}: " . $this->error_message( (string) $response ), $status );
			$e->headers = $resp;
			$e->s3_code = preg_match( '#<Code>(.*?)</Code>#s', (string) $response, $m ) ? $m[1] : self::status_code_name( $status );
			throw $e;
		}

		return array(
			'status'  => $status,
			'headers' => $resp,
			'body'    => (string) $response,
		);
	}

	/**
	 * Add host, x-amz-date, x-amz-content-sha256 and the SigV4 Authorization header.
	 */
	private function sign( string $method, string $host, string $path, string $qs, array $headers, string $payload_hash ): array {
		$amz_date                        = $this->amz_date();
		$headers                         = array_change_key_case( $headers, CASE_LOWER );
		$headers['host']                 = $host;
		$headers['x-amz-date']           = $amz_date;
		$headers['x-amz-content-sha256'] = $payload_hash;
		ksort( $headers );

		$canonical_headers = '';
		foreach ( $headers as $name => $value ) {
			$canonical_headers .= $name . ':' . trim( preg_replace( '/\s+/', ' ', (string) $value ) ) . "\n";
		}
		$signed_headers = implode( ';', array_keys( $headers ) );
		$creq           = "{$method}\n{$path}\n{$qs}\n{$canonical_headers}\n{$signed_headers}\n{$payload_hash}";
		$scope          = substr( $amz_date, 0, 8 ) . "/{$this->region}/s3/aws4_request";

		$headers['authorization'] = "AWS4-HMAC-SHA256 Credential={$this->access_key}/{$scope}, SignedHeaders={$signed_headers}, Signature=" . $this->signature( $amz_date, $creq );
		return $headers;
	}

	protected function amz_date(): string {
		return gmdate( 'Ymd\THis\Z' );
	}

	/**
	 * Retry network errors, throttling and 5xx with exponential backoff; fail fast on 4xx.
	 */
	private function with_retries( callable $fn ) {
		for ( $attempt = 1; ; $attempt++ ) {
			try {
				return $fn();
			} catch ( S3B_Exception $e ) {
				$code      = $e->getCode();
				$retryable = 0 === $code || 429 === $code || $code >= 500 || false !== strpos( $e->getMessage(), 'CompleteMultipartUpload failed' );
				if ( ! $retryable || $attempt >= $this->retries ) {
					throw $e;
				}
				sleep( 2 ** $attempt );
			}
		}
	}

	/**
	 * [scheme, host(:port), canonical path] for an object or the bucket.
	 */
	private function target( ?string $key ): array {
		$p      = wp_parse_url( $this->endpoint );
		$scheme = $p['scheme'] ?? 'https';
		$host   = ( $p['host'] ?? '' ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		$base   = rtrim( $p['path'] ?? '', '/' );

		if ( '' === $this->bucket ) {
			return array( $scheme, $host, $base . '/' ); // Service-level request (ListBuckets).
		}
		if ( $this->path_style ) {
			$base .= '/' . rawurlencode( $this->bucket );
		} else {
			$host = $this->bucket . '.' . $host;
		}

		$path = $base . '/';
		if ( null !== $key && '' !== $key ) {
			$path .= implode( '/', array_map( 'rawurlencode', explode( '/', $key ) ) );
		}
		return array( $scheme, $host, $path );
	}

	private function object_headers(): array {
		$h = array( 'content-type' => 'application/octet-stream' );
		if ( '' !== $this->storage_class ) {
			$h['x-amz-storage-class'] = $this->storage_class;
		}
		return $h;
	}

	private function canonical_query( array $query ): string {
		ksort( $query, SORT_STRING );
		$pairs = array();
		foreach ( $query as $k => $v ) {
			$pairs[] = rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $v );
		}
		return implode( '&', $pairs );
	}

	private function signature( string $amz_date, string $canonical_request ): string {
		$date  = substr( $amz_date, 0, 8 );
		$scope = "{$date}/{$this->region}/s3/aws4_request";
		$sts   = "AWS4-HMAC-SHA256\n{$amz_date}\n{$scope}\n" . hash( 'sha256', $canonical_request );

		$k = hash_hmac( 'sha256', $date, 'AWS4' . $this->secret_key, true );
		$k = hash_hmac( 'sha256', $this->region, $k, true );
		$k = hash_hmac( 'sha256', 's3', $k, true );
		$k = hash_hmac( 'sha256', 'aws4_request', $k, true );
		return hash_hmac( 'sha256', $sts, $k );
	}

	/**
	 * sha256 of a byte range; also feeds the whole-file hash context.
	 */
	private function hash_range( string $path, int $offset, int $length, $whole ): string {
		$fh = fopen( $path, 'rb' );
		if ( ! $fh || 0 !== fseek( $fh, $offset ) ) {
			throw new S3B_Exception( "Cannot read {$path}" );
		}
		$ctx       = hash_init( 'sha256' );
		$remaining = $length;
		while ( $remaining > 0 ) {
			$buf = fread( $fh, min( MB_IN_BYTES, $remaining ) );
			if ( false === $buf || '' === $buf ) {
				fclose( $fh );
				throw new S3B_Exception( "Unexpected end of {$path}" );
			}
			hash_update( $ctx, $buf );
			hash_update( $whole, $buf );
			$remaining -= strlen( $buf );
		}
		fclose( $fh );
		return hash_final( $ctx );
	}

	private static function status_code_name( int $status ): string {
		$names = array(
			301 => 'PermanentRedirect',
			400 => 'BadRequest',
			403 => 'AccessDenied',
			404 => 'NoSuchBucket',
		);
		return $names[ $status ] ?? 'HTTP' . $status;
	}

	private function xml( string $body ): SimpleXMLElement {
		// Drop the default namespace so plain property access works everywhere.
		$body = preg_replace( '/\sxmlns="[^"]*"/', '', $body, 1 );
		$prev = libxml_use_internal_errors( true );
		$xml  = simplexml_load_string( $body );
		libxml_use_internal_errors( $prev );
		if ( false === $xml ) {
			throw new S3B_Exception( 'Unexpected S3 response: ' . substr( $body, 0, 300 ) );
		}
		return $xml;
	}

	private function error_message( string $body ): string {
		if ( preg_match( '#<Code>(.*?)</Code>#s', $body, $code ) ) {
			$msg = preg_match( '#<Message>(.*?)</Message>#s', $body, $m ) ? $m[1] : '';
			return trim( $code[1] . ' ' . html_entity_decode( $msg, ENT_QUOTES | ENT_XML1 ) );
		}
		return '' === trim( $body ) ? '(empty body)' : substr( wp_strip_all_tags( $body ), 0, 300 );
	}
}
