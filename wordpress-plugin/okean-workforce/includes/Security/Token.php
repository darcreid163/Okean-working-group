<?php
/**
 * Cryptographically secure opaque token generation and hashing.
 *
 * @package Okean\Workforce
 */

namespace Okean\Workforce\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Token {
	/**
	 * Generate a 256-bit opaque token and its persisted SHA-256 hash.
	 *
	 * The plain value must be returned to the caller exactly once and must
	 * never be logged or persisted.
	 *
	 * @return array{plain:string, hash:string}
	 */
	public static function issue(): array {
		$plain = bin2hex( random_bytes( 32 ) );

		return array(
			'plain' => $plain,
			'hash'  => self::hash( $plain ),
		);
	}

	/**
	 * Hash a presented opaque token for database lookup.
	 */
	public static function hash( string $plain ): string {
		return hash( 'sha256', $plain );
	}

	/**
	 * Compare a presented token with a stored lowercase SHA-256 hash.
	 */
	public static function matches( string $plain, string $stored_hash ): bool {
		if ( 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $stored_hash ) ) {
			return false;
		}

		return hash_equals( $stored_hash, self::hash( $plain ) );
	}
}
