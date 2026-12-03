<?php
/**
 * Main plugin composition root.
 *
 * @package Okean\Workforce
 */

namespace Okean\Workforce\Core;

use Okean\Workforce\Modules\System\HealthModule;
use Okean\Workforce\Modules\Security\RateLimitMaintenanceModule;
use Okean\Workforce\Modules\Security\AuthModule;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {
	private static ?Plugin $instance = null;

	private ?ModuleRegistry $registry = null;

	private function __construct() {}

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Compose and boot the core plus extension modules.
	 */
	public function boot(): void {
		if ( null !== $this->registry ) {
			return;
		}

		$this->registry = new ModuleRegistry();
		$this->registry->add( new HealthModule() );
		$this->registry->add( new RateLimitMaintenanceModule() );
		$this->registry->add( new AuthModule() );

		/**
		 * Extensions may return ModuleInterface instances.
		 *
		 * @param array $modules Extension module instances.
		 */
		$extensions = apply_filters( 'owf_register_modules', array() );
		if ( is_array( $extensions ) ) {
			foreach ( $extensions as $module ) {
				if ( $module instanceof \Okean\Workforce\Contracts\ModuleInterface ) {
					$this->registry->add( $module );
				}
			}
		}

		$this->registry->boot();
		do_action( 'owf_loaded', $this );
	}

	public function modules(): ?ModuleRegistry {
		return $this->registry;
	}
}
