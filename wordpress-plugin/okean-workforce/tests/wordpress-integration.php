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

// Exercise the supported upgrade path from the original v1 table set to v3.
$upgrade_suffixes = array(
	'owf_sessions',
	'owf_session_tokens',
	'owf_invitations',
	'owf_password_resets',
	'owf_auth_attempts',
);

foreach ( $upgrade_suffixes as $suffix ) {
	$table = $wpdb->prefix . $suffix;
	$result = $wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
	if ( false === $result ) {
		WP_CLI::error( 'Could not prepare schema-upgrade fixture: ' . $suffix );
	}
}

update_option( 'owf_schema_version', '1', false );
\Okean\Workforce\Database\Schema::maybe_upgrade();

if ( '3' !== (string) get_option( 'owf_schema_version', '0' ) ) {
	WP_CLI::error( 'Schema upgrade did not advance the installed version from v1 to v3.' );
}

foreach ( $expected_suffixes as $suffix ) {
	$table = $wpdb->prefix . $suffix;
	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	if ( $table !== $found ) {
		WP_CLI::error( 'Schema upgrade did not restore expected table: ' . $suffix );
	}
}

if ( get_option( 'owf_schema_upgrade_lock', false ) ) {
	WP_CLI::error( 'Schema upgrade lock was not released.' );
}

// Verify atomic database-backed authentication rate limiting.
$rate_limit_identifier = 'ci-' . wp_generate_uuid4();
$rate_limit_table      = $wpdb->prefix . 'owf_auth_attempts';
$first_attempt         = \Okean\Workforce\Security\RateLimiter::consume( 'ci-login', $rate_limit_identifier, 2, 60, 30 );
$second_attempt        = \Okean\Workforce\Security\RateLimiter::consume( 'ci-login', $rate_limit_identifier, 2, 60, 30 );
$blocked_attempt       = \Okean\Workforce\Security\RateLimiter::consume( 'ci-login', $rate_limit_identifier, 2, 60, 30 );

if ( ! $first_attempt['allowed'] || 1 !== $first_attempt['attempts'] ) {
	WP_CLI::error( 'First rate-limit attempt should be allowed and counted once.' );
}
if ( ! $second_attempt['allowed'] || 2 !== $second_attempt['attempts'] ) {
	WP_CLI::error( 'Second rate-limit attempt should be allowed and counted twice.' );
}
if ( $blocked_attempt['allowed'] || 3 !== $blocked_attempt['attempts'] || $blocked_attempt['retry_after'] < 1 ) {
	WP_CLI::error( 'Third rate-limit attempt should be blocked with a retry delay.' );
}

$bucket_hash = \Okean\Workforce\Security\RateLimitKey::derive( 'ci-login', $rate_limit_identifier );
$stored_hash = $wpdb->get_var(
	$wpdb->prepare( "SELECT bucket_hash FROM {$rate_limit_table} WHERE bucket_hash = %s", $bucket_hash )
);
if ( ! is_string( $stored_hash ) || ! hash_equals( $bucket_hash, $stored_hash ) ) {
	WP_CLI::error( 'Rate-limit storage did not persist the keyed bucket identifier.' );
}

$past = gmdate( 'Y-m-d H:i:s', time() - 5 );
$wpdb->update(
	$rate_limit_table,
	array( 'blocked_until' => $past ),
	array( 'bucket_hash' => $bucket_hash ),
	array( '%s' ),
	array( '%s' )
);
$after_block_expiry = \Okean\Workforce\Security\RateLimiter::consume( 'ci-login', $rate_limit_identifier, 2, 60, 30 );
if ( ! $after_block_expiry['allowed'] || 1 !== $after_block_expiry['attempts'] ) {
	WP_CLI::error( 'Expired rate-limit blocks must start a fresh attempt window.' );
}

WP_CLI::success( 'Workforce schema, v1-to-v3 upgrade, REST health route, no-user-seeding and database rate-limit integration checks passed.' );
