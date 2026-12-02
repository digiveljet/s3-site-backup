<?php
defined( 'ABSPATH' ) || exit;

/**
 * Any failure the plugin raises on purpose (S3 errors, dump/archive errors, bad config).
 * For S3 responses the code is the HTTP status (0 = network error), $s3_code the S3 error
 * code (e.g. AccessDenied) and $headers the response headers.
 */
class S3B_Exception extends RuntimeException {

	public string $s3_code = '';

	public array $headers = array();
}
