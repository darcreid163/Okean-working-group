<?php
/**
 * Registry for core and extension modules.
 *
 * @package Okean\Workforce
 */

namespace Okean\Workforce\Core;

use Okean\Workforce\Contracts\ModuleInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ModuleRegistry {
	/** @var array<string, ModuleInterface> */
	private array $modules = array();

	/** @var array<string, true> */
	private array $booted = array();

	/**
	 * Add a module. Duplicate module classes are ignored.
	 */
	public function add( ModuleInterface $module ): void {
		$key = get_class( $module );
		if ( isset( $this->modules[ $key ] ) ) {
			return;
		}

		$this->modules[ $key ] = $module;
	}

	/**
	 * Register all modules exactly once.
	 */
	public function boot(): void {
		foreach ( $this->modules as $key => $module ) {
			if ( isset( $this->booted[ $key ] ) ) {
				continue;
			}

			try {
				$module->register();
				$this->booted[ $key ] = true;
			} catch ( \Throwable $error ) {
				// Do not log exception messages: they may contain request data.
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( '[Okean Workforce] Module registration failed: ' . $key ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				}
			}
		}
	}

	/**
	 * Return registered module class names for diagnostics and tests.
	 *
	 * @return string[]
	 */
	public function names(): array {
		return array_keys( $this->modules );
	}
}
