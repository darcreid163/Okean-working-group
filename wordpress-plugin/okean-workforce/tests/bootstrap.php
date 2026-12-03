<?php
/**
 * Plugin bootstrap and public health route test using a small WordPress API stub.
 *
 * Run: php tests/bootstrap.php
 */

define( 'ABSPATH', __DIR__ . '/wordpress-stubs/' );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['owf_hooks']  = array();
$GLOBALS['owf_routes'] = array();

function plugin_dir_path( string $file ): string {
	return dirname( $file ) . '/';
}
function plugin_dir_url( string $file ): string {
	unset( $file );
	return '';
}
function register_activation_hook( string $file, callable $callback ): void {
	unset( $file, $callback );
}
function register_deactivation_hook( string $file, callable $callback ): void {
	unset( $file );
	$GLOBALS['owf_deactivation_callback'] = $callback;
}
function wp_next_scheduled( string $hook ) {
	unset( $hook );
	return false;
}
function wp_schedule_event( int $timestamp, string $recurrence, string $hook ): bool {
	$GLOBALS['owf_scheduled'][] = array( $timestamp, $recurrence, $hook );
	return true;
}
function wp_clear_scheduled_hook( string $hook ): int {
	$GLOBALS['owf_cleared_hooks'][] = $hook;
	return 1;
}
function add_action( string $hook, callable $callback, int $priority = 10 ): void {
	$GLOBALS['owf_hooks'][ $hook ][ $priority ][] = $callback;
}
function apply_filters( string $hook, $value ) {
	unset( $hook );
	return $value;
}
function do_action( string $hook, ...$args ): void {
	unset( $hook, $args );
}
function register_rest_route( string $namespace, string $route, array $args ): void {
	$GLOBALS['owf_routes'][] = array(
		'namespace' => $namespace,
		'route'     => $route,
		'args'      => $args,
	);
}

class WP_REST_Request {}
class WP_REST_Response {
	private array $data;
	private int $status;

	public function __construct( array $data, int $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
	public function get_data(): array {
		return $this->data;
	}
	public function get_status(): int {
		return $this->status;
	}
}

require_once dirname( __DIR__ ) . '/okean-workforce.php';

foreach ( $GLOBALS['owf_hooks']['plugins_loaded'][20] ?? array() as $callback ) {
	$callback();
}
foreach ( $GLOBALS['owf_hooks']['rest_api_init'][10] ?? array() as $callback ) {
	$callback();
}
foreach ( $GLOBALS['owf_hooks']['init'][10] ?? array() as $callback ) {
	$callback();
}

if ( 1 !== count( $GLOBALS['owf_scheduled'] ?? array() ) || 'daily' !== $GLOBALS['owf_scheduled'][0][1] || 'owf_cleanup_auth_attempts' !== $GLOBALS['owf_scheduled'][0][2] ) {
	fwrite( STDERR, "FAIL: rate-limit maintenance must schedule one daily cleanup event.\\n" );
	exit( 1 );
}
if ( ! isset( $GLOBALS['owf_deactivation_callback'] ) ) {
	fwrite( STDERR, "FAIL: plugin deactivation callback must be registered.\\n" );
	exit( 1 );
}
call_user_func( $GLOBALS['owf_deactivation_callback'] );
if ( array( 'owf_cleanup_auth_attempts' ) !== ( $GLOBALS['owf_cleared_hooks'] ?? array() ) ) {
	fwrite( STDERR, "FAIL: deactivation must clear the rate-limit cleanup event.\\n" );
	exit( 1 );
}

if ( 1 !== count( $GLOBALS['owf_routes'] ) ) {
	fwrite( STDERR, "FAIL: exactly one core health route must be registered.\n" );
	exit( 1 );
}

$route = $GLOBALS['owf_routes'][0];
if ( 'okean-workforce/v1' !== $route['namespace'] || '/health' !== $route['route'] ) {
	fwrite( STDERR, "FAIL: health route namespace/path mismatch.\n" );
	exit( 1 );
}
if ( '__return_true' !== $route['args']['permission_callback'] ) {
	fwrite( STDERR, "FAIL: health route must be intentionally public.\n" );
	exit( 1 );
}

$response = call_user_func( $route['args']['callback'], new WP_REST_Request() );
if ( 200 !== $response->get_status() || 'ok' !== $response->get_data()['status'] ) {
	fwrite( STDERR, "FAIL: health response contract mismatch.\n" );
	exit( 1 );
}

echo "OK: plugin bootstrap and minimal health route contract.\n";
