<?php
/**
 * Contract implemented by independently deployable Workforce modules.
 *
 * @package Okean\Workforce
 */

namespace Okean\Workforce\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface ModuleInterface {
	/**
	 * Register WordPress hooks and REST routes owned by this module.
	 *
	 * Implementations must be idempotent and must not perform schema changes
	 * on ordinary web requests.
	 */
	public function register(): void;
}
