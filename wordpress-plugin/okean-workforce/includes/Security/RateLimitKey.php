<?php
/**
 * Privacy-preserving keyed identifiers for authentication rate-limit buckets.
 *
 * @package Okean\Workforce
 */

namespace Okean\Workforce\Security;

use InvalidArgumentException;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RateLimitKey {
	/**
	 * Derive a stable, non-reversible bucket key without persisting raw identifiers.
	 *
	 * The WordPress auth salt is used as the HMAC key. Rotating WordPress salts
	 * intentionally invalidates existing buckets rather than exposing identifiers.
	 *
	 * @throws InvalidArgumentException When scope or identifier is invalid.
	 * @throws RuntimeException When a secure WordPress salt is unavailable.
	 */
	public static function derive( string $scope, string $identifier ): string {
		$scope      = strtolower( trim( $scope ) );
		$identifier = strtolower( trim( $identifier ) );

		if ( 1 !== preg_match( '/\A[a-z0-9:_-]{1,64}\z/D', $scope ) ) {
			throw new InvalidArgumentException( 'Invalid rate-limit scope.' );
		}

		if ( '' === $identifier || strlen( $identifier ) > 512 ) {
			throw new InvalidArgumentException( 'Invalid rate-limit identifier.' );
		}

		if ( ! function_exists( 'wp_salt' ) ) {
			throw new RuntimeException( 'WordPress authentication salt is unavailable.' );
		}

		$salt = wp_salt( 'auth' );
		if ( ! is_string( $salt ) || '' === $salt ) {
			throw new RuntimeException( 'WordPress authentication salt is unavailable.' );
		}

		return hash_hmac( 'sha256', $scope . "\0" . $identifier, $salt );
	}
}
