<?php
/**
 * Password hashing and verification policy.
 *
 * @package Okean\Workforce
 */

namespace Okean\Workforce\Security;

use InvalidArgumentException;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PasswordHasher {
	private const MIN_BYTES = 12;
	private const MAX_ARGON_BYTES = 1024;
	private const MAX_BCRYPT_BYTES = 72;

	/**
	 * Hash a new password using Argon2id where available, otherwise PHP's
	 * current PASSWORD_DEFAULT algorithm. Never truncate password input.
	 *
	 * @throws InvalidArgumentException When the password violates policy.
	 * @throws RuntimeException When hashing fails.
	 */
	public static function hash( string $password ): string {
		self::validate( $password );

		$hash = password_hash( $password, self::algorithm() );
		if ( false === $hash ) {
			throw new RuntimeException( 'Password hashing failed.' );
		}

		return $hash;
	}

	/**
	 * Verify a password without exposing whether an account exists.
	 */
	public static function verify( string $password, string $stored_hash ): bool {
		if ( '' === $stored_hash || strlen( $password ) > self::maximum_bytes() ) {
			return false;
		}

		return password_verify( $password, $stored_hash );
	}

	/**
	 * Determine whether a stored hash should be upgraded after successful login.
	 */
	public static function needs_rehash( string $stored_hash ): bool {
		return password_needs_rehash( $stored_hash, self::algorithm() );
	}

	/**
	 * Validate length in bytes so bcrypt's 72-byte truncation is never silent.
	 */
	private static function validate( string $password ): void {
		$length = strlen( $password );

		if ( $length < self::MIN_BYTES || $length > self::maximum_bytes() ) {
			throw new InvalidArgumentException( 'Password length is outside the accepted range.' );
		}
	}

	/**
	 * Select the strongest algorithm supported by this PHP runtime.
	 *
	 * @return string|int
	 */
	private static function algorithm() {
		return defined( 'PASSWORD_ARGON2ID' ) ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
	}

	private static function maximum_bytes(): int {
		return defined( 'PASSWORD_ARGON2ID' ) ? self::MAX_ARGON_BYTES : self::MAX_BCRYPT_BYTES;
	}
}
