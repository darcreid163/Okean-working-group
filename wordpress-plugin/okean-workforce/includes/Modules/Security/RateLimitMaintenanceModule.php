<?php
/**
 * Schedules bounded cleanup of expired authentication rate-limit buckets.
 *
 * @package Okean\Workforce
 */

namespace Okean\Workforce\Modules\Security;

use Okean\Workforce\Contracts\ModuleInterface;
use Okean\Workforce\Security\RateLimiter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RateLimitMaintenanceModule implements ModuleInterface {
	private const HOOK = 'owf_cleanup_auth_attempts';

	public function register(): void {
		add_action( 'init', array( $this, 'schedule' ) );
		add_action( self::HOOK, array( $this, 'cleanup' ) );
	}

	public function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	public function cleanup(): void {
		try {
			RateLimiter::cleanup_expired( 500 );
		} catch ( \Throwable $error ) {
			// Do not log identifiers, SQL or exception messages.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[Okean Workforce] Rate-limit cleanup failed.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}
}
