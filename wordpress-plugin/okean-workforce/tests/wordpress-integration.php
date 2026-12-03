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

// Verify cleanup removes expired authentication buckets only.
$expired_bucket = \Okean\Workforce\Security\RateLimitKey::derive( 'ci-cleanup', 'expired-' . wp_generate_uuid4() );
$expired_time   = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
$inserted_expired = $wpdb->insert(
	$rate_limit_table,
	array(
		'bucket_hash'       => $expired_bucket,
		'window_started_at' => $expired_time,
		'attempt_count'     => 4,
		'blocked_until'     => null,
		'expires_at'        => $expired_time,
		'updated_at'        => $expired_time,
	),
	array( '%s', '%s', '%d', '%s', '%s', '%s' )
);
if ( 1 !== $inserted_expired ) {
	WP_CLI::error( 'Could not create expired rate-limit cleanup fixture.' );
}
$cleaned = \Okean\Workforce\Security\RateLimiter::cleanup_expired( 10 );
$expired_remaining = $wpdb->get_var(
	$wpdb->prepare( "SELECT bucket_hash FROM {$rate_limit_table} WHERE bucket_hash = %s", $expired_bucket )
);
if ( $cleaned < 1 || null !== $expired_remaining ) {
	WP_CLI::error( 'Expired rate-limit bucket was not removed by bounded cleanup.' );
}

// Exercise the internal first-OWNER provisioning transaction without sending credentials.
$organization_slug = 'ci-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) );
$provisioned       = \Okean\Workforce\Security\FirstOwnerProvisioner::create(
	$organization_slug,
	'CI Workforce Workspace',
	'owner-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) ) . '@example.invalid',
	'CI Owner'
);

$organization_row = $wpdb->get_row(
	$wpdb->prepare( "SELECT id, status FROM {$wpdb->prefix}owf_organizations WHERE id = %d", $provisioned['organization_id'] ),
	ARRAY_A
);
$owner_row = $wpdb->get_row(
	$wpdb->prepare( "SELECT id, email, role, status, password_hash FROM {$wpdb->prefix}owf_users WHERE id = %d AND organization_id = %d", $provisioned['user_id'], $provisioned['organization_id'] ),
	ARRAY_A
);
$invitation_row = $wpdb->get_row(
	$wpdb->prepare( "SELECT token_hash, role, consumed_at, revoked_at FROM {$wpdb->prefix}owf_invitations WHERE id = %d AND organization_id = %d", $provisioned['invitation_id'], $provisioned['organization_id'] ),
	ARRAY_A
);
$audit_row = $wpdb->get_row(
	$wpdb->prepare( "SELECT event_key, subject_type, subject_id, metadata_json FROM {$wpdb->prefix}owf_audit_events WHERE organization_id = %d AND subject_id = %d AND event_key = %s ORDER BY id DESC LIMIT 1", $provisioned['organization_id'], $provisioned['user_id'], 'organization.owner_invited' ),
	ARRAY_A
);

if ( ! is_array( $organization_row ) || 'active' !== $organization_row['status'] ) {
	WP_CLI::error( 'First-owner provisioning did not create an active organization.' );
}
if ( ! is_array( $owner_row ) || 'owner' !== $owner_row['role'] || 'invited' !== $owner_row['status'] || '' === $owner_row['password_hash'] ) {
	WP_CLI::error( 'First-owner provisioning did not create a password-pending OWNER identity.' );
}
if ( ! is_array( $invitation_row ) || 'owner' !== $invitation_row['role'] || ! \Okean\Workforce\Security\Token::matches( $provisioned['invitation_token'], $invitation_row['token_hash'] ) || null !== $invitation_row['consumed_at'] || null !== $invitation_row['revoked_at'] ) {
	WP_CLI::error( 'First-owner invitation token was not stored as a pending hash.' );
}
if ( ! is_array( $audit_row ) || 'organization.owner_invited' !== $audit_row['event_key'] || 'user' !== $audit_row['subject_type'] || (int) $provisioned['user_id'] !== (int) $audit_row['subject_id'] || false === json_decode( $audit_row['metadata_json'], true ) ) {
	WP_CLI::error( 'First-owner provisioning did not record its audit event.' );
}

// Expired invitations must fail without changing the invited identity.
$expired_at = gmdate( 'Y-m-d H:i:s', time() - 60 );
$wpdb->update(
	$wpdb->prefix . 'owf_invitations',
	array( 'expires_at' => $expired_at ),
	array( 'id' => $provisioned['invitation_id'] ),
	array( '%s' ),
	array( '%d' )
);
$expired_rejected = false;
try {
	\Okean\Workforce\Security\InvitationAcceptor::accept(
		$provisioned['invitation_token'],
		'CI-Owner-Initial-Password-2026!'
	);
} catch ( RuntimeException $exception ) {
	$expired_rejected = true;
}
$still_pending = $wpdb->get_row(
	$wpdb->prepare( "SELECT status FROM {$wpdb->prefix}owf_users WHERE id = %d", $provisioned['user_id'] ),
	ARRAY_A
);
if ( ! $expired_rejected || ! is_array( $still_pending ) || 'invited' !== $still_pending['status'] ) {
	WP_CLI::error( 'Expired invitation must be rejected without activating the owner.' );
}
$wpdb->update(
	$wpdb->prefix . 'owf_invitations',
	array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ),
	array( 'id' => $provisioned['invitation_id'] ),
	array( '%s' ),
	array( '%d' )
);

// Accept the invitation exactly once and activate the Workforce identity.
$initial_password = 'CI-Owner-Initial-Password-2026!';
$accepted         = \Okean\Workforce\Security\InvitationAcceptor::accept( $provisioned['invitation_token'], $initial_password );
if (
	(int) $provisioned['organization_id'] !== $accepted['organization_id']
	|| (int) $provisioned['user_id'] !== $accepted['user_id']
	|| 'owner' !== $accepted['role']
) {
	WP_CLI::error( 'Invitation acceptance returned an unexpected identity.' );
}

$activated_owner = $wpdb->get_row(
	$wpdb->prepare( "SELECT status, password_hash FROM {$wpdb->prefix}owf_users WHERE id = %d AND organization_id = %d", $provisioned['user_id'], $provisioned['organization_id'] ),
	ARRAY_A
);
$consumed_invitation = $wpdb->get_row(
	$wpdb->prepare( "SELECT consumed_at, revoked_at FROM {$wpdb->prefix}owf_invitations WHERE id = %d", $provisioned['invitation_id'] ),
	ARRAY_A
);
$acceptance_audit = $wpdb->get_row(
	$wpdb->prepare( "SELECT event_key FROM {$wpdb->prefix}owf_audit_events WHERE organization_id = %d AND actor_user_id = %d AND event_key = %s ORDER BY id DESC LIMIT 1", $provisioned['organization_id'], $provisioned['user_id'], 'organization.invitation_accepted' ),
	ARRAY_A
);
if (
	! is_array( $activated_owner )
	|| 'active' !== $activated_owner['status']
	|| ! \Okean\Workforce\Security\PasswordHasher::verify( $initial_password, $activated_owner['password_hash'] )
) {
	WP_CLI::error( 'Invitation acceptance did not activate the OWNER with the selected password.' );
}
if ( ! is_array( $consumed_invitation ) || empty( $consumed_invitation['consumed_at'] ) ) {
	WP_CLI::error( 'Accepted invitation was not marked as consumed.' );
}
if ( ! is_array( $acceptance_audit ) || 'organization.invitation_accepted' !== $acceptance_audit['event_key'] ) {
	WP_CLI::error( 'Invitation acceptance did not record its audit event.' );
}

$replay_rejected = false;
try {
	\Okean\Workforce\Security\InvitationAcceptor::accept( $provisioned['invitation_token'], $initial_password );
} catch ( RuntimeException $exception ) {
	$replay_rejected = true;
}
if ( ! $replay_rejected ) {
	WP_CLI::error( 'A consumed invitation token must not be accepted a second time.' );
}

// Exercise the public REST login/refresh/logout/logout-all/me contract.
$bad_login = new WP_REST_Request( 'POST', '/okean-workforce/v1/auth/login' );
$bad_login->set_param( 'organization_slug', $organization_slug );
$bad_login->set_param( 'email', $owner_row['email'] );
$bad_login->set_param( 'password', 'Wrong-Password-For-CI-2026!' );
$bad_login_response = rest_do_request( $bad_login );
if ( is_wp_error( $bad_login_response ) || 401 !== $bad_login_response->get_status() ) {
	WP_CLI::error( 'Invalid Workforce credentials must return the generic HTTP 401 response.' );
}

$login_request = new WP_REST_Request( 'POST', '/okean-workforce/v1/auth/login' );
$login_request->set_param( 'organization_slug', $organization_slug );
$login_request->set_param( 'email', $owner_row['email'] );
$login_request->set_param( 'password', $initial_password );
$login_request->set_param( 'device_label', 'CI REST client' );
$login_response = rest_do_request( $login_request );
if ( is_wp_error( $login_response ) || 200 !== $login_response->get_status() ) {
	WP_CLI::error( 'Valid organization-scoped REST login did not return HTTP 200.' );
}
$login_tokens = $login_response->get_data();
if ( empty( $login_tokens['access_token'] ) || empty( $login_tokens['refresh_token'] ) || 900 !== (int) $login_tokens['expires_in'] ) {
	WP_CLI::error( 'REST login returned an invalid session token contract.' );
}

$me_request = new WP_REST_Request( 'GET', '/okean-workforce/v1/auth/me' );
$me_request->set_header( 'Authorization', 'Bearer ' . $login_tokens['access_token'] );
$me_response = rest_do_request( $me_request );
$me_data = is_wp_error( $me_response ) ? array() : $me_response->get_data();
if (
	is_wp_error( $me_response )
	|| 200 !== $me_response->get_status()
	|| (int) ( $me_data['user']['id'] ?? 0 ) !== (int) $provisioned['user_id']
	|| (int) ( $me_data['organization']['id'] ?? 0 ) !== (int) $provisioned['organization_id']
) {
	WP_CLI::error( 'Authenticated /auth/me did not return the server-derived tenant identity.' );
}

$refresh_request = new WP_REST_Request( 'POST', '/okean-workforce/v1/auth/refresh' );
$refresh_request->set_param( 'refresh_token', $login_tokens['refresh_token'] );
$refresh_response = rest_do_request( $refresh_request );
if ( is_wp_error( $refresh_response ) || 200 !== $refresh_response->get_status() ) {
	WP_CLI::error( 'REST refresh did not rotate a valid refresh token.' );
}
$refreshed_tokens = $refresh_response->get_data();
$old_me_request = new WP_REST_Request( 'GET', '/okean-workforce/v1/auth/me' );
$old_me_request->set_header( 'Authorization', 'Bearer ' . $login_tokens['access_token'] );
$old_me_response = rest_do_request( $old_me_request );
if ( is_wp_error( $old_me_response ) || 401 !== $old_me_response->get_status() ) {
	WP_CLI::error( 'REST refresh must invalidate the previous access token.' );
}

$logout_all_request = new WP_REST_Request( 'POST', '/okean-workforce/v1/auth/logout-all' );
$logout_all_request->set_header( 'Authorization', 'Bearer ' . $refreshed_tokens['access_token'] );
$logout_all_response = rest_do_request( $logout_all_request );
if ( is_wp_error( $logout_all_response ) || 200 !== $logout_all_response->get_status() ) {
	WP_CLI::error( 'Authenticated REST logout-all did not revoke the identity sessions.' );
}
$revoked_me_request = new WP_REST_Request( 'GET', '/okean-workforce/v1/auth/me' );
$revoked_me_request->set_header( 'Authorization', 'Bearer ' . $refreshed_tokens['access_token'] );
$revoked_me_response = rest_do_request( $revoked_me_request );
if ( is_wp_error( $revoked_me_response ) || 401 !== $revoked_me_response->get_status() ) {
	WP_CLI::error( 'REST logout-all must invalidate the bearer token immediately.' );
}

$second_login_request = new WP_REST_Request( 'POST', '/okean-workforce/v1/auth/login' );
$second_login_request->set_param( 'organization_slug', $organization_slug );
$second_login_request->set_param( 'email', $owner_row['email'] );
$second_login_request->set_param( 'password', $initial_password );
$second_login_response = rest_do_request( $second_login_request );
if ( is_wp_error( $second_login_response ) || 200 !== $second_login_response->get_status() ) {
	WP_CLI::error( 'A new login after logout-all should create a fresh session.' );
}
$second_login_tokens = $second_login_response->get_data();
$logout_request = new WP_REST_Request( 'POST', '/okean-workforce/v1/auth/logout' );
$logout_request->set_header( 'Authorization', 'Bearer ' . $second_login_tokens['access_token'] );
$logout_response = rest_do_request( $logout_request );
if ( is_wp_error( $logout_response ) || 200 !== $logout_response->get_status() ) {
	WP_CLI::error( 'Authenticated REST logout did not revoke the current session.' );
}

// Verify tenant identity cannot be switched by request parameters, including
// when the same email address exists in two independent organizations.
$tenant_two_slug = 'ci-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) );
$tenant_two_password = 'CI-Tenant-Two-Password-2026!';
$tenant_two = \Okean\Workforce\Security\FirstOwnerProvisioner::create(
	$tenant_two_slug,
	'CI Workforce Tenant Two',
	$owner_row['email'],
	'CI Tenant Two Owner'
);
\Okean\Workforce\Security\InvitationAcceptor::accept( $tenant_two['invitation_token'], $tenant_two_password );

// Verify department repository queries and writes cannot cross tenant boundaries.
$tenant_one_department_repo = new \Okean\Workforce\Database\DepartmentRepository(
	array(
		'organization_id' => (int) $provisioned['organization_id'],
		'user_id' => (int) $provisioned['user_id'],
		'role' => 'owner',
	)
);
$tenant_two_department_repo = new \Okean\Workforce\Database\DepartmentRepository(
	array(
		'organization_id' => (int) $tenant_two['organization_id'],
		'user_id' => (int) $tenant_two['user_id'],
		'role' => 'owner',
	)
);
$tenant_one_department_id = $tenant_one_department_repo->insert(
	array(
		'name' => 'Tenant One CI Department',
		'status' => 'active',
	)
);
if ( ! is_array( $tenant_one_department_repo->find_by_id( $tenant_one_department_id ) ) ) {
	WP_CLI::error( 'Tenant-one repository could not read its own department.' );
}
if ( null !== $tenant_two_department_repo->find_by_id( $tenant_one_department_id ) ) {
	WP_CLI::error( 'Tenant-two repository must not read a tenant-one department.' );
}
if ( 1 !== count( $tenant_one_department_repo->find_many( 100, 0 ) ) || 0 !== count( $tenant_two_department_repo->find_many( 100, 0 ) ) ) {
	WP_CLI::error( 'Department list queries must remain organization-scoped.' );
}
if ( 0 !== $tenant_two_department_repo->update( $tenant_one_department_id, array( 'name' => 'Cross-tenant mutation' ) ) ) {
	WP_CLI::error( 'Tenant-two repository must not update a tenant-one department.' );
}
if ( 0 !== $tenant_two_department_repo->delete( $tenant_one_department_id ) ) {
	WP_CLI::error( 'Tenant-two repository must not delete a tenant-one department.' );
}
$tenant_override_rejected = false;
try {
	$tenant_one_department_repo->insert(
		array(
			'name' => 'Forged tenant department',
			'status' => 'active',
			'organization_id' => (int) $tenant_two['organization_id'],
		)
	);
} catch ( InvalidArgumentException $exception ) {
	$tenant_override_rejected = true;
}
if ( ! $tenant_override_rejected ) {
	WP_CLI::error( 'Repository must reject caller-supplied organization_id.' );
}
if ( 1 !== $tenant_one_department_repo->delete( $tenant_one_department_id ) ) {
	WP_CLI::error( 'Could not clean up tenant-one department repository fixture.' );
}


$tenant_two_login = new WP_REST_Request( 'POST', '/okean-workforce/v1/auth/login' );
$tenant_two_login->set_param( 'organization_slug', $tenant_two_slug );
$tenant_two_login->set_param( 'email', $owner_row['email'] );
$tenant_two_login->set_param( 'password', $tenant_two_password );
$tenant_two_login_response = rest_do_request( $tenant_two_login );
if ( is_wp_error( $tenant_two_login_response ) || 200 !== $tenant_two_login_response->get_status() ) {
	WP_CLI::error( 'The same email must authenticate independently inside a second organization.' );
}
$tenant_two_tokens = $tenant_two_login_response->get_data();

// The earlier tenant-one session was deliberately logged out; issue a fresh
// token for the cross-tenant parameter-tampering assertion.
$tenant_one_probe_login = new WP_REST_Request( 'POST', '/okean-workforce/v1/auth/login' );
$tenant_one_probe_login->set_param( 'organization_slug', $organization_slug );
$tenant_one_probe_login->set_param( 'email', $owner_row['email'] );
$tenant_one_probe_login->set_param( 'password', $initial_password );
$tenant_one_probe_response = rest_do_request( $tenant_one_probe_login );
if ( is_wp_error( $tenant_one_probe_response ) || 200 !== $tenant_one_probe_response->get_status() ) {
	WP_CLI::error( 'Could not issue a fresh tenant-one session for isolation testing.' );
}
$tenant_one_probe_tokens = $tenant_one_probe_response->get_data();

$tenant_one_forged_me = new WP_REST_Request( 'GET', '/okean-workforce/v1/auth/me' );
$tenant_one_forged_me->set_header( 'Authorization', 'Bearer ' . $tenant_one_probe_tokens['access_token'] );
$tenant_one_forged_me->set_param( 'organization_id', $tenant_two['organization_id'] );
$tenant_one_forged_response = rest_do_request( $tenant_one_forged_me );
$tenant_one_forged_data = is_wp_error( $tenant_one_forged_response ) ? array() : $tenant_one_forged_response->get_data();

$tenant_two_forged_me = new WP_REST_Request( 'GET', '/okean-workforce/v1/auth/me' );
$tenant_two_forged_me->set_header( 'Authorization', 'Bearer ' . $tenant_two_tokens['access_token'] );
$tenant_two_forged_me->set_param( 'organization_id', $provisioned['organization_id'] );
$tenant_two_forged_response = rest_do_request( $tenant_two_forged_me );
$tenant_two_forged_data = is_wp_error( $tenant_two_forged_response ) ? array() : $tenant_two_forged_response->get_data();

if (
	is_wp_error( $tenant_one_forged_response )
	|| 200 !== $tenant_one_forged_response->get_status()
	|| (int) ( $tenant_one_forged_data['organization']['id'] ?? 0 ) !== (int) $provisioned['organization_id']
	|| is_wp_error( $tenant_two_forged_response )
	|| 200 !== $tenant_two_forged_response->get_status()
	|| (int) ( $tenant_two_forged_data['organization']['id'] ?? 0 ) !== (int) $tenant_two['organization_id']
	|| (int) $tenant_one_forged_data['organization']['id'] === (int) $tenant_two_forged_data['organization']['id']
) {
	WP_CLI::error( 'Authenticated tenant identity must come from the session, never a client-supplied organization_id.' );
}

$tenant_two_logout = new WP_REST_Request( 'POST', '/okean-workforce/v1/auth/logout' );
$tenant_two_logout->set_header( 'Authorization', 'Bearer ' . $tenant_two_tokens['access_token'] );
$tenant_two_logout_response = rest_do_request( $tenant_two_logout );
if ( is_wp_error( $tenant_two_logout_response ) || 200 !== $tenant_two_logout_response->get_status() ) {
	WP_CLI::error( 'Could not revoke the second-tenant integration session.' );
}

$tenant_one_probe_logout = new WP_REST_Request( 'POST', '/okean-workforce/v1/auth/logout' );
$tenant_one_probe_logout->set_header( 'Authorization', 'Bearer ' . $tenant_one_probe_tokens['access_token'] );
$tenant_one_probe_logout_response = rest_do_request( $tenant_one_probe_logout );
if ( is_wp_error( $tenant_one_probe_logout_response ) || 200 !== $tenant_one_probe_logout_response->get_status() ) {
	WP_CLI::error( 'Could not revoke the tenant-one isolation-test session.' );
}

// Remove only the second-tenant CI fixture.
$wpdb->delete( $wpdb->prefix . 'owf_invitations', array( 'organization_id' => $tenant_two['organization_id'] ), array( '%d' ) );
$wpdb->delete( $wpdb->prefix . 'owf_audit_events', array( 'organization_id' => $tenant_two['organization_id'] ), array( '%d' ) );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}owf_session_tokens WHERE session_id IN (SELECT id FROM {$wpdb->prefix}owf_sessions WHERE organization_id = %d)", $tenant_two['organization_id'] ) );
$wpdb->delete( $wpdb->prefix . 'owf_sessions', array( 'organization_id' => $tenant_two['organization_id'] ), array( '%d' ) );
$wpdb->delete( $wpdb->prefix . 'owf_users', array( 'organization_id' => $tenant_two['organization_id'] ), array( '%d' ) );
$wpdb->delete( $wpdb->prefix . 'owf_organizations', array( 'id' => $tenant_two['organization_id'] ), array( '%d' ) );

// Exercise session issue, access validation, refresh rotation and replay-family revocation.
$session_one = \Okean\Workforce\Security\SessionService::issue(
	$provisioned['organization_id'],
	$provisioned['user_id'],
	'CI Android'
);
$stored_session_one = $wpdb->get_row(
	$wpdb->prepare( "SELECT access_token_hash, refresh_token_hash, token_version, absolute_expires_at FROM {$wpdb->prefix}owf_sessions WHERE id = %s", $session_one['session_id'] ),
	ARRAY_A
);
$initial_token_count = (int) $wpdb->get_var(
	$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}owf_session_tokens WHERE session_id = %s", $session_one['session_id'] )
);
$initial_refresh_ledger_expiry = $wpdb->get_var(
	$wpdb->prepare(
		"SELECT expires_at FROM {$wpdb->prefix}owf_session_tokens WHERE token_hash = %s AND token_type = 'refresh'",
		\Okean\Workforce\Security\Token::hash( $session_one['refresh_token'] )
	)
);
if (
	! is_array( $stored_session_one )
	|| ! \Okean\Workforce\Security\Token::matches( $session_one['access_token'], $stored_session_one['access_token_hash'] )
	|| ! \Okean\Workforce\Security\Token::matches( $session_one['refresh_token'], $stored_session_one['refresh_token_hash'] )
	|| $session_one['access_token'] === $stored_session_one['access_token_hash']
	|| $session_one['refresh_token'] === $stored_session_one['refresh_token_hash']
	|| 2 !== $initial_token_count
	|| $stored_session_one['absolute_expires_at'] !== $initial_refresh_ledger_expiry
) {
	WP_CLI::error( 'Session creation must persist only token hashes and register both token types.' );
}

$principal_one = \Okean\Workforce\Security\SessionService::authenticate( $session_one['access_token'] );
if (
	(int) $provisioned['organization_id'] !== $principal_one['organization_id']
	|| (int) $provisioned['user_id'] !== $principal_one['user_id']
	|| $session_one['session_id'] !== $principal_one['session_id']
) {
	WP_CLI::error( 'Session access validation returned an incorrect principal.' );
}

$rotated_session = \Okean\Workforce\Security\SessionService::refresh( $session_one['refresh_token'] );
$rotated_old_tokens = $wpdb->get_results(
	$wpdb->prepare(
		"SELECT token_type, consumed_at, revoked_at
		FROM {$wpdb->prefix}owf_session_tokens
		WHERE session_id = %s AND token_hash IN (%s, %s)",
		$session_one['session_id'],
		\Okean\Workforce\Security\Token::hash( $session_one['access_token'] ),
		\Okean\Workforce\Security\Token::hash( $session_one['refresh_token'] )
	),
	ARRAY_A
);
$old_access_ledger_ok = false;
$old_refresh_ledger_ok = false;
foreach ( $rotated_old_tokens as $old_token_row ) {
	if ( 'access' === $old_token_row['token_type'] && null !== $old_token_row['revoked_at'] ) {
		$old_access_ledger_ok = true;
	}
	if ( 'refresh' === $old_token_row['token_type'] && null !== $old_token_row['consumed_at'] ) {
		$old_refresh_ledger_ok = true;
	}
}
if ( ! $old_access_ledger_ok || ! $old_refresh_ledger_ok ) {
	WP_CLI::error( 'Refresh rotation must revoke the old access token and consume the old refresh token.' );
}

$old_access_rejected = false;
try {
	\Okean\Workforce\Security\SessionService::authenticate( $session_one['access_token'] );
} catch ( RuntimeException $exception ) {
	$old_access_rejected = true;
}
if ( ! $old_access_rejected ) {
	WP_CLI::error( 'Refresh rotation must invalidate the previous access token.' );
}
\Okean\Workforce\Security\SessionService::authenticate( $rotated_session['access_token'] );

$refresh_replay_rejected = false;
try {
	\Okean\Workforce\Security\SessionService::refresh( $session_one['refresh_token'] );
} catch ( RuntimeException $exception ) {
	$refresh_replay_rejected = true;
}
$rotated_access_after_replay_rejected = false;
try {
	\Okean\Workforce\Security\SessionService::authenticate( $rotated_session['access_token'] );
} catch ( RuntimeException $exception ) {
	$rotated_access_after_replay_rejected = true;
}
$replayed_session_row = $wpdb->get_row(
	$wpdb->prepare( "SELECT revoked_at FROM {$wpdb->prefix}owf_sessions WHERE id = %s", $session_one['session_id'] ),
	ARRAY_A
);
$replay_audit = $wpdb->get_row(
	$wpdb->prepare(
		"SELECT event_key FROM {$wpdb->prefix}owf_audit_events
		WHERE organization_id = %d AND actor_user_id = %d AND event_key = %s
		ORDER BY id DESC LIMIT 1",
		$provisioned['organization_id'],
		$provisioned['user_id'],
		'session.refresh_reuse_detected'
	),
	ARRAY_A
);
if (
	! $refresh_replay_rejected
	|| ! $rotated_access_after_replay_rejected
	|| ! is_array( $replayed_session_row )
	|| empty( $replayed_session_row['revoked_at'] )
	|| ! is_array( $replay_audit )
) {
	WP_CLI::error( 'Refresh-token replay must revoke the entire token family and record an audit event.' );
}

$session_two = \Okean\Workforce\Security\SessionService::issue( $provisioned['organization_id'], $provisioned['user_id'], 'CI logout device' );
$session_three = \Okean\Workforce\Security\SessionService::issue( $provisioned['organization_id'], $provisioned['user_id'], 'CI second device' );
\Okean\Workforce\Security\SessionService::logout( $session_two['access_token'] );
$logout_rejected = false;
try {
	\Okean\Workforce\Security\SessionService::authenticate( $session_two['access_token'] );
} catch ( RuntimeException $exception ) {
	$logout_rejected = true;
}
if ( ! $logout_rejected ) {
	WP_CLI::error( 'Logout must revoke the current session.' );
}
\Okean\Workforce\Security\SessionService::authenticate( $session_three['access_token'] );
\Okean\Workforce\Security\SessionService::logout_all( $provisioned['organization_id'], $provisioned['user_id'] );
$logout_all_rejected = false;
try {
	\Okean\Workforce\Security\SessionService::authenticate( $session_three['access_token'] );
} catch ( RuntimeException $exception ) {
	$logout_all_rejected = true;
}
if ( ! $logout_all_rejected ) {
	WP_CLI::error( 'Logout-all must revoke every session for the Workforce identity.' );
}

// A duplicate workspace slug must roll back without creating orphaned rows.
$duplicate_rejected = false;
try {
	\Okean\Workforce\Security\FirstOwnerProvisioner::create(
		$organization_slug,
		'Duplicate CI Workspace',
		'duplicate-' . strtolower( str_replace( '-', '', wp_generate_uuid4() ) ) . '@example.invalid',
		'Duplicate Owner'
	);
} catch ( RuntimeException $exception ) {
	$duplicate_rejected = true;
}
if ( ! $duplicate_rejected ) {
	WP_CLI::error( 'Duplicate organization slugs must be rejected.' );
}
$workspace_count = (int) $wpdb->get_var(
	$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}owf_organizations WHERE slug = %s", $organization_slug )
);
if ( 1 !== $workspace_count ) {
	WP_CLI::error( 'Failed duplicate provisioning left an orphan organization.' );
}

// Remove only this disposable CI fixture; production uninstall remains non-destructive.
$wpdb->delete( $wpdb->prefix . 'owf_invitations', array( 'id' => $provisioned['invitation_id'] ), array( '%d' ) );
$wpdb->delete( $wpdb->prefix . 'owf_audit_events', array( 'organization_id' => $provisioned['organization_id'], 'subject_id' => $provisioned['user_id'], 'event_key' => 'organization.owner_invited' ), array( '%d', '%d', '%s' ) );
$wpdb->delete( $wpdb->prefix . 'owf_audit_events', array( 'organization_id' => $provisioned['organization_id'], 'subject_id' => $provisioned['user_id'], 'event_key' => 'organization.invitation_accepted' ), array( '%d', '%d', '%s' ) );
$wpdb->delete( $wpdb->prefix . 'owf_audit_events', array( 'organization_id' => $provisioned['organization_id'], 'actor_user_id' => $provisioned['user_id'] ), array( '%d', '%d' ) );
$wpdb->delete( $wpdb->prefix . 'owf_session_tokens', array( 'session_id' => $session_one['session_id'] ), array( '%s' ) );
$wpdb->delete( $wpdb->prefix . 'owf_session_tokens', array( 'session_id' => $session_two['session_id'] ), array( '%s' ) );
$wpdb->delete( $wpdb->prefix . 'owf_session_tokens', array( 'session_id' => $session_three['session_id'] ), array( '%s' ) );
$wpdb->delete( $wpdb->prefix . 'owf_sessions', array( 'id' => $session_one['session_id'] ), array( '%s' ) );
$wpdb->delete( $wpdb->prefix . 'owf_sessions', array( 'id' => $session_two['session_id'] ), array( '%s' ) );
$wpdb->delete( $wpdb->prefix . 'owf_sessions', array( 'id' => $session_three['session_id'] ), array( '%s' ) );
$wpdb->delete( $wpdb->prefix . 'owf_users', array( 'id' => $provisioned['user_id'] ), array( '%d' ) );
$wpdb->delete( $wpdb->prefix . 'owf_organizations', array( 'id' => $provisioned['organization_id'] ), array( '%d' ) );

$wordpress_users_after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
if ( 1 !== $wordpress_users_after ) {
	WP_CLI::error( 'Workforce provisioning must not create WordPress users.' );
}

WP_CLI::success( 'Workforce schema, upgrade, health, rate-limit, invitation and session lifecycle integration checks passed.' );
