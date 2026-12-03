<?php
/**
 * Plugin Name: Okean Workforce Server
 * Plugin URI: https://okean.market/
 * Description: Модульная серверная платформа учёта сотрудников Okean и API для приложения СМЕНА.
 * Version: 0.1.0
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Author: Okean
 * Text Domain: okean-workforce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'OWF_VERSION', '0.1.0' );
define( 'OWF_FILE', __FILE__ );
define( 'OWF_PATH', plugin_dir_path( __FILE__ ) );
define( 'OWF_URL', plugin_dir_url( __FILE__ ) );

require_once OWF_PATH . 'includes/Autoloader.php';

\Okean\Workforce\Autoloader::register();

register_activation_hook(
	OWF_FILE,
	static function (): void {
		\Okean\Workforce\Database\Schema::install();
	}
);

register_deactivation_hook(
	OWF_FILE,
	static function (): void {
		/**
		 * Deliberately do not delete data, revoke accounts, or drop tables.
		 * Deactivation must be safe and reversible.
		 */
		wp_clear_scheduled_hook( 'owf_cleanup_auth_attempts' );
		do_action( 'owf_deactivated' );
	}
);

add_action( 'admin_init', array( \Okean\Workforce\Database\Schema::class, 'maybe_upgrade' ), 1 );
add_action( 'rest_api_init', array( \Okean\Workforce\Database\Schema::class, 'maybe_upgrade' ), 1 );

add_action(
	'plugins_loaded',
	static function (): void {
		\Okean\Workforce\Core\Plugin::instance()->boot();
	},
	20
);
