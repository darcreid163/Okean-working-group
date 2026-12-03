<?php
/**
 * Lightweight, database-free contract checks for the plugin foundation.
 *
 * Run: php tests/run.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'OWF_PATH', dirname( __DIR__ ) . '/' );

require_once OWF_PATH . 'includes/Contracts/ModuleInterface.php';
require_once OWF_PATH . 'includes/Core/ModuleRegistry.php';

use Okean\Workforce\Contracts\ModuleInterface;
use Okean\Workforce\Core\ModuleRegistry;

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

echo "OK: module registry idempotency and duplicate protection.\n";
