<?php
/**
 * Lightweight, database-free contract checks for the plugin foundation.
 *
 * Run: php tests/run.php
 */

use Okean\Workforce\Contracts\ModuleInterface;
use Okean\Workforce\Core\ModuleRegistry;
use Okean\Workforce\Database\Schema;

define( 'ABSPATH', __DIR__ . '/' );
define( 'OWF_PATH', dirname( __DIR__ ) . '/' );

require_once OWF_PATH . 'includes/Contracts/ModuleInterface.php';
require_once OWF_PATH . 'includes/Core/ModuleRegistry.php';
require_once OWF_PATH . 'includes/Database/Schema.php';

final class TestModule implements ModuleInterface {
	public int $calls = 0;

	public function register(): void {
		++$this->calls;
	}
}

$registry = new ModuleRegistry();
$module   = new TestModule();
$registry->add( $module );
$registry->add( $module );
$registry->boot();
$registry->boot();

if ( 1 !== $module->calls ) {
	fwrite( STDERR, "FAIL: module must be registered exactly once.\n" );
	exit( 1 );
}

if ( array( TestModule::class ) !== $registry->names() ) {
	fwrite( STDERR, "FAIL: module registry names mismatch.\n" );
	exit( 1 );
}

$GLOBALS['wpdb'] = (object) array( 'prefix' => 'wp_test_' );
$tables          = Schema::tables();
$expected_tables = array(
	'organizations'   => 'wp_test_owf_organizations',
	'users'           => 'wp_test_owf_users',
	'departments'     => 'wp_test_owf_departments',
	'audit_events'    => 'wp_test_owf_audit_events',
	'sessions'        => 'wp_test_owf_sessions',
	'session_tokens'  => 'wp_test_owf_session_tokens',
	'invitations'     => 'wp_test_owf_invitations',
	'password_resets' => 'wp_test_owf_password_resets',
	'auth_attempts'   => 'wp_test_owf_auth_attempts',
);

if ( $expected_tables !== $tables ) {
	fwrite( STDERR, "FAIL: Workforce tables must use the active WordPress prefix.\n" );
	exit( 1 );
}

if ( '3' !== Schema::VERSION ) {
	fwrite( STDERR, "FAIL: Workforce schema version must advance to 3.\n" );
	exit( 1 );
}

echo "OK: module registry, schema version and isolated table naming contracts.\n";
