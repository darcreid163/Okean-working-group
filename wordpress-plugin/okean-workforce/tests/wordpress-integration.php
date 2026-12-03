<?php
/**
 * WordPress/MySQL integration assertions. Run through: wp eval-file tests/wordpress-integration.php
 */

global $wpdb;

$expected_suffixes = array(
	'owf_organizations',
	'owf_users',
	'owf_departments',
	'owf_audit_events',
	'owf_sessions',
	'owf_session_tokens',
	'owf_invitations',
	'owf_password_resets',
	'owf_auth_attempts',
);

foreach ( $expected_suffixes as $suffix ) {
	$table = $wpdb->prefix . $suffix;
	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	if ( $table !== $found ) {
		WP_CLI::error( 'Missing Workforce-owned table: ' . $suffix );
	}
}

if ( '3' !== (string) get_option( 'owf_schema_version', '0' ) ) {
	WP_CLI::error( 'Unexpected Workforce schema version.' );
}

$request  = new WP_REST_Request( 'GET', '/okean-workforce/v1/health' );
$response = rest_do_request( $request );

if ( is_wp_error( $response ) || 200 !== $response->get_status() ) {
	WP_CLI::error( 'Workforce health REST route did not return HTTP 200.' );
}

$data = $response->get_data();
if ( ! is_array( $data ) || 'ok' !== ( $data['status'] ?? '' ) || 'v1' !== ( $data['api_version'] ?? '' ) ) {
	WP_CLI::error( 'Workforce health response contract mismatch.' );
}

$wordpress_users = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
if ( 1 !== $wordpress_users ) {
	WP_CLI::error( 'Plugin activation must not create WordPress users.' );
}

WP_CLI::success( 'Workforce schema, REST health route and no-user-seeding integration checks passed.' );
