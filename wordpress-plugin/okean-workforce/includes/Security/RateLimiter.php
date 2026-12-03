<?php
/**
 * Atomic database-backed rate limiting for authentication flows.
 *
 * @package Okean\Workforce
 */

namespace Okean\Workforce\Security;

use InvalidArgumentException;
use RuntimeException;
use Okean\Workforce\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RateLimiter {
	/**
	 * Delete a bounded batch of expired rate-limit buckets.
	 *
	 * Only ephemeral authentication counters are removed; user, invitation,
	 * session and audit records are never touched by this maintenance method.
	 */
	public static function cleanup_expired( int $limit = 500 ): int {
		global $wpdb;

		if ( $limit < 1 || $limit > 5000 ) {
			throw new InvalidArgumentException( 'Invalid rate-limit cleanup batch size.' );
		}

		$table = Schema::tables()['auth_attempts'];
		$now   = gmdate( 'Y-m-d H:i:s' );
		$sql   = $wpdb->prepare(
			"DELETE FROM {$table} WHERE expires_at < %s ORDER BY expires_at ASC LIMIT %d",
			$now,
			$limit
		);
		$deleted = $wpdb->query( $sql );

		if ( false === $deleted ) {
			throw new RuntimeException( 'Rate-limit cleanup is temporarily unavailable.' );
		}

		return (int) $deleted;
	}

	/**
	 * Consume one attempt from a scope/identifier bucket.
	 *
	 * This method fails closed by throwing when the database cannot enforce the
	 * limit. Callers must translate that failure into a generic temporary error,
	 * never continue authentication without a rate-limit decision.
	 *
	 * @return array{allowed:bool,attempts:int,retry_after:int}
	 */
	public static function consume(
		string $scope,
		string $identifier,
		int $limit,
		int $window_seconds,
		int $block_seconds = 300
	): array {
		global $wpdb;

		if ( $limit < 1 || $limit > 10000 || $window_seconds < 1 || $window_seconds > 86400 || $block_seconds < 1 || $block_seconds > 86400 ) {
			throw new InvalidArgumentException( 'Invalid rate-limit policy.' );
		}

		$bucket_hash = RateLimitKey::derive( $scope, $identifier );
		$table       = Schema::tables()['auth_attempts'];
		$now_ts      = time();
		$now         = gmdate( 'Y-m-d H:i:s', $now_ts );
		$window_from = gmdate( 'Y-m-d H:i:s', $now_ts - $window_seconds );
		$blocked_to  = gmdate( 'Y-m-d H:i:s', $now_ts + $block_seconds );
		$expires_at  = gmdate( 'Y-m-d H:i:s', $now_ts + $window_seconds + $block_seconds + DAY_IN_SECONDS );

		$sql = $wpdb->prepare(
			"INSERT INTO {$table}
				(bucket_hash, window_started_at, attempt_count, blocked_until, expires_at, updated_at)
			VALUES (%s, %s, 1, IF(%d <= 1, %s, NULL), %s, %s)
			ON DUPLICATE KEY UPDATE
				attempt_count = IF(
					blocked_until IS NOT NULL AND blocked_until > %s,
					attempt_count,
					IF(
						(blocked_until IS NOT NULL AND blocked_until <= %s) OR window_started_at <= %s,
						1,
						attempt_count + 1
					)
				),
				window_started_at = IF(
					blocked_until IS NOT NULL AND blocked_until > %s,
					window_started_at,
					IF(
						(blocked_until IS NOT NULL AND blocked_until <= %s) OR window_started_at <= %s,
						%s,
						window_started_at
					)
				),
				expires_at = IF(
					blocked_until IS NOT NULL AND blocked_until > %s,
					expires_at,
					%s
				),
				blocked_until = IF(
					blocked_until IS NOT NULL AND blocked_until > %s,
					blocked_until,
					IF(attempt_count > %d, %s, NULL)
				),
				updated_at = %s",
			$bucket_hash,
			$now,
			$limit,
			$blocked_to,
			$expires_at,
			$now,
			$now,
			$now,
			$window_from,
			$now,
			$now,
			$now,
			$window_from,
			$now,
			$now,
			$expires_at,
			$now,
			$limit,
			$blocked_to,
			$now
		);

		$result = $wpdb->query( $sql );
		if ( false === $result ) {
			throw new RuntimeException( 'Rate-limit storage is temporarily unavailable.' );
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT attempt_count, blocked_until FROM {$table} WHERE bucket_hash = %s LIMIT 1",
				$bucket_hash
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) || ! isset( $row['attempt_count'] ) ) {
			throw new RuntimeException( 'Rate-limit decision could not be verified.' );
		}

		$retry_after = 0;
		if ( ! empty( $row['blocked_until'] ) ) {
			$blocked_timestamp = strtotime( $row['blocked_until'] . ' UTC' );
			if ( false !== $blocked_timestamp && $blocked_timestamp > $now_ts ) {
				$retry_after = $blocked_timestamp - $now_ts;
			}
		}

		return array(
			'allowed'     => 0 === $retry_after,
			'attempts'    => (int) $row['attempt_count'],
			'retry_after' => $retry_after,
		);
	}
}
