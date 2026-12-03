<?php
/**
 * Security primitive contract tests. Run: php tests/security.php
 */

use Okean\Workforce\Security\AccessPolicy;
use Okean\Workforce\Security\PasswordHasher;
use Okean\Workforce\Security\RateLimitKey;
use Okean\Workforce\Security\RateLimiter;
use Okean\Workforce\Security\Token;

define( 'ABSPATH', __DIR__ . '/' );
function wp_salt( string $scheme = 'auth' ): string {
	return 'workforce-test-auth-salt-' . $scheme;
}
require_once dirname( __DIR__ ) . '/includes/Security/AccessPolicy.php';
require_once dirname( __DIR__ ) . '/includes/Security/Token.php';
require_once dirname( __DIR__ ) . '/includes/Security/PasswordHasher.php';
require_once dirname( __DIR__ ) . '/includes/Security/RateLimitKey.php';
require_once dirname( __DIR__ ) . '/includes/Database/Schema.php';
require_once dirname( __DIR__ ) . '/includes/Security/RateLimiter.php';
require_once dirname( __DIR__ ) . '/includes/Security/InvitationAcceptor.php';
require_once dirname( __DIR__ ) . '/includes/Security/SessionService.php';

$issued = Token::issue();
if ( 64 !== strlen( $issued['plain'] ) || 64 !== strlen( $issued['hash'] ) ) {
	fwrite( STDERR, "FAIL: token must contain 256 random bits and a SHA-256 hash.\n" );
	exit( 1 );
}
if ( ! Token::matches( $issued['plain'], $issued['hash'] ) ) {
	fwrite( STDERR, "FAIL: issued token must match its stored hash.\n" );
	exit( 1 );
}
if ( Token::matches( 'wrong-token', $issued['hash'] ) || Token::matches( $issued['plain'], 'invalid' ) ) {
	fwrite( STDERR, "FAIL: invalid token must not match.\n" );
	exit( 1 );
}
$second = Token::issue();
if ( hash_equals( $issued['plain'], $second['plain'] ) || hash_equals( $issued['hash'], $second['hash'] ) ) {
	fwrite( STDERR, "FAIL: independently issued tokens must differ.\n" );
	exit( 1 );
}

$bucket = RateLimitKey::derive( 'login-ip', '203.0.113.10' );
if ( 64 !== strlen( $bucket ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $bucket ) ) {
	fwrite( STDERR, "FAIL: rate-limit bucket key must be a SHA-256 HMAC.\n" );
	exit( 1 );
}
if ( ! hash_equals( $bucket, RateLimitKey::derive( 'login-ip', '203.0.113.10' ) ) ) {
	fwrite( STDERR, "FAIL: identical rate-limit inputs must derive a stable key.\n" );
	exit( 1 );
}
if ( hash_equals( $bucket, RateLimitKey::derive( 'login-account', '203.0.113.10' ) ) || hash_equals( $bucket, RateLimitKey::derive( 'login-ip', '203.0.113.11' ) ) ) {
	fwrite( STDERR, "FAIL: rate-limit scopes and identifiers must be isolated.\n" );
	exit( 1 );
}
if ( false !== strpos( $bucket, '203.0.113.10' ) ) {
	fwrite( STDERR, "FAIL: rate-limit key must not expose the raw identifier.\n" );
	exit( 1 );
}
$invalid_scope = false;
try {
	RateLimitKey::derive( 'invalid scope', 'identifier' );
} catch ( InvalidArgumentException $exception ) {
	$invalid_scope = true;
}
if ( ! $invalid_scope ) {
	fwrite( STDERR, "FAIL: invalid rate-limit scopes must be rejected.\n" );
	exit( 1 );
}

$invalid_policy = false;
try {
	RateLimiter::consume( 'login-ip', 'identifier', 0, 60 );
} catch ( InvalidArgumentException $exception ) {
	$invalid_policy = true;
}
if ( ! $invalid_policy ) {
	fwrite( STDERR, "FAIL: invalid rate-limit policies must be rejected before database access.\n" );
	exit( 1 );
}
$invalid_cleanup_batch = false;
try {
	RateLimiter::cleanup_expired( 0 );
} catch ( InvalidArgumentException $exception ) {
	$invalid_cleanup_batch = true;
}
if ( ! $invalid_cleanup_batch ) {
	fwrite( STDERR, "FAIL: invalid cleanup batch sizes must be rejected before database access.\n" );
	exit( 1 );
}

$password = 'Workforce-Test-Passphrase-2026';
$hash     = PasswordHasher::hash( $password );
if ( ! PasswordHasher::verify( $password, $hash ) ) {
	fwrite( STDERR, "FAIL: valid password did not verify.\n" );
	exit( 1 );
}
if ( PasswordHasher::verify( 'incorrect-password', $hash ) ) {
	fwrite( STDERR, "FAIL: incorrect password verified.\n" );
	exit( 1 );
}
if ( PasswordHasher::verify( $password . str_repeat( 'x', 200 ), $hash ) ) {
	fwrite( STDERR, "FAIL: oversized password must not be silently truncated.\n" );
	exit( 1 );
}

$rejected = false;
try {
	PasswordHasher::hash( 'short' );
} catch ( InvalidArgumentException $exception ) {
	$rejected = true;
}
if ( ! $rejected ) {
	fwrite( STDERR, "FAIL: short passwords must be rejected.\n" );
	exit( 1 );
}

$invalid_invitation = false;
try {
	\Okean\Workforce\Security\InvitationAcceptor::accept( 'not-a-token', 'Valid-Enough-Test-Password-2026!' );
} catch ( RuntimeException $exception ) {
	$invalid_invitation = true;
}
if ( ! $invalid_invitation ) {
	fwrite( STDERR, "FAIL: malformed invitation tokens must be rejected before database access.\n" );
	exit( 1 );
}

$invalid_invitation_password = false;
try {
	\Okean\Workforce\Security\InvitationAcceptor::accept( str_repeat( 'a', 64 ), 'short' );
} catch ( InvalidArgumentException $exception ) {
	$invalid_invitation_password = true;
}
if ( ! $invalid_invitation_password ) {
	fwrite( STDERR, "FAIL: invitation acceptance must enforce the password policy before database access.\n" );
	exit( 1 );
}

$invalid_access_token = false;
try {
	\Okean\Workforce\Security\SessionService::authenticate( 'invalid' );
} catch ( RuntimeException $exception ) {
	$invalid_access_token = true;
}
if ( ! $invalid_access_token ) {
	fwrite( STDERR, "FAIL: malformed access tokens must be rejected before database access.\n" );
	exit( 1 );
}

$invalid_refresh_token = false;
try {
	\Okean\Workforce\Security\SessionService::refresh( 'invalid' );
} catch ( RuntimeException $exception ) {
	$invalid_refresh_token = true;
}
if ( ! $invalid_refresh_token ) {
	fwrite( STDERR, "FAIL: malformed refresh tokens must be rejected before database access.\n" );
	exit( 1 );
}

$owner = array( 'organization_id' => 10, 'user_id' => 1, 'role' => AccessPolicy::ROLE_OWNER );
$manager = array( 'organization_id' => 10, 'user_id' => 2, 'role' => AccessPolicy::ROLE_MANAGER );
$employee = array( 'organization_id' => 10, 'user_id' => 3, 'role' => AccessPolicy::ROLE_EMPLOYEE );

$policy_checks = array(
	'role constants match persisted lowercase values' => 'owner' === AccessPolicy::ROLE_OWNER && 'manager' === AccessPolicy::ROLE_MANAGER && 'employee' === AccessPolicy::ROLE_EMPLOYEE,
	'OWNER may access own organization' => AccessPolicy::can_access_organization( $owner, 10 ),
	'cross-tenant organization access is denied' => ! AccessPolicy::can_access_organization( $owner, 11 ),
	'OWNER may manage OWNER' => AccessPolicy::can_manage_role( $owner, AccessPolicy::ROLE_OWNER ),
	'MANAGER cannot manage OWNER' => ! AccessPolicy::can_manage_role( $manager, AccessPolicy::ROLE_OWNER ),
	'MANAGER may manage EMPLOYEE' => AccessPolicy::can_manage_role( $manager, AccessPolicy::ROLE_EMPLOYEE ),
	'EMPLOYEE cannot manage roles' => ! AccessPolicy::can_manage_role( $employee, AccessPolicy::ROLE_EMPLOYEE ),
	'EMPLOYEE may access own user record' => AccessPolicy::can_access_user( $employee, 10, 3 ),
	'EMPLOYEE cannot access another user record' => ! AccessPolicy::can_access_user( $employee, 10, 2 ),
	'MANAGER may access users in own organization' => AccessPolicy::can_access_user( $manager, 10, 3 ),
	'MANAGER cannot access another organization' => ! AccessPolicy::can_access_user( $manager, 11, 3 ),
	'MANAGER cannot manage an OWNER identity' => ! AccessPolicy::can_manage_user( $manager, 10, 1, AccessPolicy::ROLE_OWNER ),
	'invalid principal is denied' => ! AccessPolicy::can_access_organization( array( 'organization_id' => 10, 'user_id' => 1, 'role' => 'SUPERADMIN' ), 10 ),
);

foreach ( $policy_checks as $description => $passed ) {
	if ( ! $passed ) {
		fwrite( STDERR, "FAIL: authorization policy: " . $description . ".\n" );
		exit( 1 );
	}
}

echo "OK: token, rate-limit, password, invitation and session input security checks.\n";
