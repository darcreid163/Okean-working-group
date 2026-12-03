<?php
/**
 * Security primitive contract tests. Run: php tests/security.php
 */

use Okean\Workforce\Security\PasswordHasher;
use Okean\Workforce\Security\Token;

define( 'ABSPATH', __DIR__ . '/' );
require_once dirname( __DIR__ ) . '/includes/Security/Token.php';
require_once dirname( __DIR__ ) . '/includes/Security/PasswordHasher.php';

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

echo "OK: opaque token generation/hash matching and password hashing policy.\n";
