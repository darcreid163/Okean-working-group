<?php
/**
 * Opaque-token session lifecycle with refresh rotation and replay revocation.
 *
 * @package Okean\Workforce
 */

namespace Okean\Workforce\Security;

use RuntimeException;
use Okean\Workforce\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SessionService {
	private const ACCESS_TTL = 900;
	private const REFRESH_IDLE_TTL = 2592000;
	private const REFRESH_ABSOLUTE_TTL = 7776000;

	/**
	 * Create a session for an active Workforce identity.
	 *
	 * @return array{session_id:string,access_token:string,refresh_token:string,token_type:string,expires_in:int}
	 */
	public static function issue( int $organization_id, int $user_id, string $device_label = '' ): array {
		global $wpdb;

		if ( $organization_id < 1 || $user_id < 1 ) {
			throw new RuntimeException( 'Unable to create a session.' );
		}

		$tables = Schema::tables();
		self::assert_transactional_tables( $tables );
		self::begin();

		try {
			$user = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, organization_id, role, status, token_version
					FROM {$tables['users']}
					WHERE id = %d AND organization_id = %d
					LIMIT 1 FOR UPDATE",
					$user_id,
					$organization_id
				),
				ARRAY_A
			);
			$organization = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, status
					FROM {$tables['organizations']}
					WHERE id = %d
					LIMIT 1 FOR UPDATE",
					$organization_id
				),
				ARRAY_A
			);

			if ( ! is_array( $user ) || 'active' !== $user['status'] || ! is_array( $organization ) || 'active' !== $organization['status'] ) {
				throw new RuntimeException( 'Unable to create a session.' );
			}

			$now              = time();
			$created_at       = gmdate( 'Y-m-d H:i:s', $now );
			$access_expires   = gmdate( 'Y-m-d H:i:s', $now + self::ACCESS_TTL );
			$refresh_expires  = gmdate( 'Y-m-d H:i:s', $now + self::REFRESH_IDLE_TTL );
			$absolute_expires = gmdate( 'Y-m-d H:i:s', $now + self::REFRESH_ABSOLUTE_TTL );
			$session_id       = self::uuid();
			$family_id        = self::uuid();
			$access           = Token::issue();
			$refresh          = Token::issue();
			$device_label     = self::device_label( $device_label );

			$inserted = $wpdb->insert(
				$tables['sessions'],
				array(
					'id'                  => $session_id,
					'organization_id'     => $organization_id,
					'user_id'             => $user_id,
					'family_id'            => $family_id,
					'access_token_hash'   => $access['hash'],
					'refresh_token_hash'  => $refresh['hash'],
					'token_version'       => (int) $user['token_version'],
					'access_expires_at'   => $access_expires,
					'refresh_expires_at'  => $refresh_expires,
					'absolute_expires_at' => $absolute_expires,
					'created_at'          => $created_at,
					'last_used_at'        => null,
					'revoked_at'          => null,
					'replaced_by_session_id' => null,
					'device_label'        => $device_label,
				),
				array( '%s', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
			if ( 1 !== $inserted ) {
				throw new RuntimeException( 'Unable to create a session.' );
			}

			self::insert_token_record( $tables['session_tokens'], $session_id, $family_id, $access['hash'], 'access', $created_at, $access_expires );
			self::insert_token_record( $tables['session_tokens'], $session_id, $family_id, $refresh['hash'], 'refresh', $created_at, $absolute_expires );

			self::audit(
				$tables['audit_events'],
				$organization_id,
				$user_id,
				'session.created',
				$session_id,
				array( 'device_label' => $device_label, 'session_id' => $session_id )
			);
			self::commit();
		} catch ( \Throwable $error ) {
			self::rollback();
			throw new RuntimeException( 'Unable to create a session.' );
		}

		return array(
			'session_id'   => $session_id,
			'access_token' => $access['plain'],
			'refresh_token' => $refresh['plain'],
			'token_type'   => 'Bearer',
			'expires_in'   => self::ACCESS_TTL,
		);
	}

	/**
	 * Validate an access token and return a server-derived principal.
	 *
	 * @return array{organization_id:int,user_id:int,role:string,session_id:string}
	 */
	public static function authenticate( string $plain_access_token ): array {
		global $wpdb;

		if ( ! self::valid_token( $plain_access_token ) ) {
			throw new RuntimeException( 'Authentication required.' );
		}

		$tables = Schema::tables();
		$wpdb->last_error = '';
		$row    = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT s.id AS session_id, s.organization_id, s.user_id, s.token_version,
					s.access_expires_at, s.revoked_at, u.role, u.status AS user_status,
					u.token_version AS current_token_version, o.status AS organization_status
				FROM {$tables['sessions']} s
				INNER JOIN {$tables['users']} u ON u.id = s.user_id AND u.organization_id = s.organization_id
				INNER JOIN {$tables['organizations']} o ON o.id = s.organization_id
				WHERE s.access_token_hash = %s
				LIMIT 1",
				Token::hash( $plain_access_token )
			),
			ARRAY_A
		);

		if ( ! empty( $wpdb->last_error ) ) {
			throw new RuntimeException( 'Authentication service unavailable.' );
		}

		if (
			! is_array( $row )
			|| null !== $row['revoked_at']
			|| 'active' !== $row['user_status']
			|| 'active' !== $row['organization_status']
			|| (int) $row['token_version'] !== (int) $row['current_token_version']
			|| strtotime( (string) $row['access_expires_at'] . ' UTC' ) <= time()
		) {
			throw new RuntimeException( 'Authentication required.' );
		}

		return array(
			'organization_id' => (int) $row['organization_id'],
			'user_id'         => (int) $row['user_id'],
			'role'            => (string) $row['role'],
			'session_id'      => (string) $row['session_id'],
		);
	}

	/**
	 * Rotate a refresh token. Reuse of a consumed token revokes its whole family.
	 *
	 * @return array{session_id:string,access_token:string,refresh_token:string,token_type:string,expires_in:int}
	 */
	public static function refresh( string $plain_refresh_token ): array {
		global $wpdb;

		if ( ! self::valid_token( $plain_refresh_token ) ) {
			throw new RuntimeException( 'Refresh token is invalid or expired.' );
		}

		$tables     = Schema::tables();
		$token_hash = Token::hash( $plain_refresh_token );
		self::assert_transactional_tables( $tables );
		self::begin();

		try {
			$session = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, organization_id, user_id, family_id, access_token_hash,
						refresh_token_hash, token_version, refresh_expires_at, absolute_expires_at, revoked_at
					FROM {$tables['sessions']}
					WHERE refresh_token_hash = %s
					LIMIT 1 FOR UPDATE",
					$token_hash
				),
				ARRAY_A
			);

			if ( ! is_array( $session ) ) {
				// Read first without locking so every refresh path locks the session
				// row before its token-ledger row (consistent lock order).
				$historical = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT id, session_id, family_id, token_type, consumed_at, revoked_at
						FROM {$tables['session_tokens']}
						WHERE token_hash = %s
						LIMIT 1",
						$token_hash
					),
					ARRAY_A
				);

				if ( is_array( $historical ) && 'refresh' === $historical['token_type'] && null !== $historical['consumed_at'] && null === $historical['revoked_at'] ) {
					$family_session = $wpdb->get_row(
						$wpdb->prepare(
							"SELECT id, organization_id, user_id, family_id
							FROM {$tables['sessions']}
							WHERE id = %s AND family_id = %s
							LIMIT 1 FOR UPDATE",
							(string) $historical['session_id'],
							(string) $historical['family_id']
						),
						ARRAY_A
					);
					$locked_token = $wpdb->get_row(
						$wpdb->prepare(
							"SELECT id, consumed_at, revoked_at
							FROM {$tables['session_tokens']}
							WHERE id = %d AND token_hash = %s
							LIMIT 1 FOR UPDATE",
							(int) $historical['id'],
							$token_hash
						),
						ARRAY_A
					);
					if ( is_array( $family_session ) && is_array( $locked_token ) && null !== $locked_token['consumed_at'] && null === $locked_token['revoked_at'] ) {
						self::revoke_family( $tables, (string) $historical['family_id'] );
						self::audit(
							$tables['audit_events'],
							(int) $family_session['organization_id'],
							(int) $family_session['user_id'],
							'session.refresh_reuse_detected',
							(string) $family_session['id'],
							array( 'session_id' => (string) $family_session['id'] )
						);
					}
				}
				self::commit();
				throw new RuntimeException( 'Refresh token is invalid or expired.' );
			}

			$current_refresh = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, consumed_at, revoked_at
					FROM {$tables['session_tokens']}
					WHERE session_id = %s AND token_hash = %s AND token_type = 'refresh'
					LIMIT 1 FOR UPDATE",
					(string) $session['id'],
					$token_hash
				),
				ARRAY_A
			);
			if ( ! is_array( $current_refresh ) || null !== $current_refresh['consumed_at'] || null !== $current_refresh['revoked_at'] ) {
				throw new RuntimeException( 'Refresh token is invalid or expired.' );
			}

			$now = time();
			if (
				null !== $session['revoked_at']
				|| strtotime( (string) $session['refresh_expires_at'] . ' UTC' ) <= $now
				|| strtotime( (string) $session['absolute_expires_at'] . ' UTC' ) <= $now
			) {
				self::commit();
				throw new RuntimeException( 'Refresh token is invalid or expired.' );
			}

			$user = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, role, status, token_version FROM {$tables['users']} WHERE id = %d AND organization_id = %d LIMIT 1 FOR UPDATE",
					(int) $session['user_id'],
					(int) $session['organization_id']
				),
				ARRAY_A
			);
			$organization = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, status FROM {$tables['organizations']} WHERE id = %d LIMIT 1 FOR UPDATE",
					(int) $session['organization_id']
				),
				ARRAY_A
			);
			if (
				! is_array( $user )
				|| 'active' !== $user['status']
				|| ! is_array( $organization )
				|| 'active' !== $organization['status']
				|| (int) $session['token_version'] !== (int) $user['token_version']
			) {
				self::revoke_family( $tables, (string) $session['family_id'] );
				self::commit();
				throw new RuntimeException( 'Refresh token is invalid or expired.' );
			}

			$access  = Token::issue();
			$refresh = Token::issue();
			$created = gmdate( 'Y-m-d H:i:s', $now );
			$access_expires = gmdate( 'Y-m-d H:i:s', $now + self::ACCESS_TTL );
			$idle_expiry    = $now + self::REFRESH_IDLE_TTL;
			$absolute_expiry = strtotime( (string) $session['absolute_expires_at'] . ' UTC' );
			$refresh_expiry = gmdate( 'Y-m-d H:i:s', min( $idle_expiry, $absolute_expiry ) );

			$old_access = $wpdb->update(
				$tables['session_tokens'],
				array( 'revoked_at' => $created ),
				array( 'session_id' => (string) $session['id'], 'token_hash' => (string) $session['access_token_hash'], 'token_type' => 'access', 'revoked_at' => null ),
				array( '%s' ),
				array( '%s', '%s', '%s', '%s' )
			);
			$old_refresh = $wpdb->update(
				$tables['session_tokens'],
				array( 'consumed_at' => $created ),
				array( 'session_id' => (string) $session['id'], 'token_hash' => $token_hash, 'token_type' => 'refresh', 'consumed_at' => null, 'revoked_at' => null ),
				array( '%s' ),
				array( '%s', '%s', '%s', '%s', '%s' )
			);
			if ( 1 !== $old_access || 1 !== $old_refresh ) {
				throw new RuntimeException( 'Refresh token is invalid or expired.' );
			}

			$updated = $wpdb->update(
				$tables['sessions'],
				array(
					'access_token_hash'  => $access['hash'],
					'refresh_token_hash' => $refresh['hash'],
					'access_expires_at'  => $access_expires,
					'refresh_expires_at' => $refresh_expiry,
					'last_used_at'       => $created,
				),
				array( 'id' => (string) $session['id'], 'refresh_token_hash' => $token_hash, 'revoked_at' => null ),
				array( '%s', '%s', '%s', '%s', '%s' ),
				array( '%s', '%s', '%s' )
			);
			if ( 1 !== $updated ) {
				throw new RuntimeException( 'Refresh token is invalid or expired.' );
			}

			self::insert_token_record( $tables['session_tokens'], (string) $session['id'], (string) $session['family_id'], $access['hash'], 'access', $created, $access_expires );
			self::insert_token_record( $tables['session_tokens'], (string) $session['id'], (string) $session['family_id'], $refresh['hash'], 'refresh', $created, (string) $session['absolute_expires_at'] );
			self::commit();
		} catch ( \Throwable $error ) {
			self::rollback();
			if ( $error instanceof RuntimeException && 'Refresh token is invalid or expired.' === $error->getMessage() ) {
				throw $error;
			}
			throw new RuntimeException( 'Refresh token is invalid or expired.' );
		}

		return array(
			'session_id'    => (string) $session['id'],
			'access_token'  => $access['plain'],
			'refresh_token' => $refresh['plain'],
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_TTL,
		);
	}

	/**
	 * Revoke the session represented by an access token.
	 */
	public static function logout( string $plain_access_token ): void {
		$principal = self::authenticate( $plain_access_token );
		$tables    = Schema::tables();
		self::assert_transactional_tables( $tables );
		self::begin();
		try {
			$session = self::lock_session( $tables['sessions'], $principal['session_id'] );
			if ( ! is_array( $session ) ) {
				throw new RuntimeException( 'Unable to revoke session.' );
			}
			if ( null === $session['revoked_at'] ) {
				self::revoke_session( $tables, $principal['session_id'] );
				self::audit( $tables['audit_events'], $principal['organization_id'], $principal['user_id'], 'session.revoked', $principal['session_id'], array( 'reason' => 'logout', 'session_id' => $principal['session_id'] ) );
			}
			self::commit();
		} catch ( \Throwable $error ) {
			self::rollback();
			throw new RuntimeException( 'Unable to revoke session.' );
		}
	}

	/**
	 * Revoke all sessions for an identity and increment its token version.
	 */
	public static function logout_all( int $organization_id, int $user_id ): void {
		global $wpdb;

		$tables = Schema::tables();
		self::assert_transactional_tables( $tables );
		self::begin();
		try {
			// Lock sessions before the user row. Refresh follows the same
			// session -> user lock order, avoiding a logout-all/refresh inversion.
			$locked_sessions = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id FROM {$tables['sessions']}
					WHERE organization_id = %d AND user_id = %d AND revoked_at IS NULL
					ORDER BY id FOR UPDATE",
					$organization_id,
					$user_id
				),
				ARRAY_A
			);
			if ( ! is_array( $locked_sessions ) ) {
				throw new RuntimeException( 'Unable to revoke sessions.' );
			}

			$user = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, token_version FROM {$tables['users']} WHERE id = %d AND organization_id = %d LIMIT 1 FOR UPDATE",
					$user_id,
					$organization_id
				),
				ARRAY_A
			);
			if ( ! is_array( $user ) ) {
				throw new RuntimeException( 'Unable to revoke sessions.' );
			}
			$now = gmdate( 'Y-m-d H:i:s' );
			$version_updated = $wpdb->update(
				$tables['users'],
				array( 'token_version' => (int) $user['token_version'] + 1, 'updated_at' => $now ),
				array( 'id' => $user_id, 'organization_id' => $organization_id ),
				array( '%d', '%s' ),
				array( '%d', '%d' )
			);
			$sessions_revoked = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$tables['sessions']} SET revoked_at = %s WHERE organization_id = %d AND user_id = %d AND revoked_at IS NULL",
					$now,
					$organization_id,
					$user_id
				)
			);
			$tokens_revoked = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$tables['session_tokens']} SET revoked_at = %s WHERE session_id IN (SELECT id FROM {$tables['sessions']} WHERE organization_id = %d AND user_id = %d)",
					$now,
					$organization_id,
					$user_id
				)
			);
			if ( 1 !== $version_updated || false === $sessions_revoked || false === $tokens_revoked ) {
				throw new RuntimeException( 'Unable to revoke sessions.' );
			}
			self::audit( $tables['audit_events'], $organization_id, $user_id, 'session.all_revoked', (string) $user_id, array() );
			self::commit();
		} catch ( \Throwable $error ) {
			self::rollback();
			throw new RuntimeException( 'Unable to revoke sessions.' );
		}
	}

	private static function revoke_family( array $tables, string $family_id ): void {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );
		$sessions = $wpdb->query( $wpdb->prepare( "UPDATE {$tables['sessions']} SET revoked_at = %s WHERE family_id = %s AND revoked_at IS NULL", $now, $family_id ) );
		$tokens   = $wpdb->query( $wpdb->prepare( "UPDATE {$tables['session_tokens']} SET revoked_at = %s WHERE family_id = %s AND revoked_at IS NULL", $now, $family_id ) );
		if ( false === $sessions || false === $tokens ) {
			throw new RuntimeException( 'Unable to revoke session family.' );
		}
	}

	private static function revoke_session( array $tables, string $session_id ): void {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );
		$session_updated = $wpdb->update( $tables['sessions'], array( 'revoked_at' => $now ), array( 'id' => $session_id, 'revoked_at' => null ), array( '%s' ), array( '%s', '%s' ) );
		$tokens_updated  = $wpdb->update( $tables['session_tokens'], array( 'revoked_at' => $now ), array( 'session_id' => $session_id, 'revoked_at' => null ), array( '%s' ), array( '%s', '%s' ) );
		if ( false === $session_updated || false === $tokens_updated ) {
			throw new RuntimeException( 'Unable to revoke session.' );
		}
	}

	private static function lock_session( string $table, string $session_id ) {
		global $wpdb;

		return $wpdb->get_row( $wpdb->prepare( "SELECT id, revoked_at FROM {$table} WHERE id = %s LIMIT 1 FOR UPDATE", $session_id ), ARRAY_A );
	}

	private static function insert_token_record( string $table, string $session_id, string $family_id, string $hash, string $type, string $issued_at, string $expires_at ): void {
		global $wpdb;

		$inserted = $wpdb->insert(
			$table,
			array(
				'session_id' => $session_id,
				'family_id'  => $family_id,
				'token_hash' => $hash,
				'token_type' => $type,
				'issued_at'  => $issued_at,
				'expires_at' => $expires_at,
				'consumed_at' => null,
				'revoked_at' => null,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( 1 !== $inserted ) {
			throw new RuntimeException( 'Unable to store session token.' );
		}
	}

	private static function audit( string $table, int $organization_id, int $actor_user_id, string $event, string $subject_id, array $metadata ): void {
		global $wpdb;

		$inserted = $wpdb->insert(
			$table,
			array(
				'organization_id' => $organization_id,
				'actor_user_id'   => $actor_user_id,
				'event_key'       => $event,
				'subject_type'    => 'session',
				'subject_id'      => ctype_digit( $subject_id ) ? (int) $subject_id : null,
				'ip_hash'         => '',
				'user_agent_hash' => '',
				'metadata_json'   => wp_json_encode( $metadata ),
				'created_at'      => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
		if ( 1 !== $inserted ) {
			throw new RuntimeException( 'Unable to record session audit event.' );
		}
	}

	private static function begin(): void {
		global $wpdb;
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw new RuntimeException( 'Unable to start session transaction.' );
		}
	}

	private static function commit(): void {
		global $wpdb;
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			throw new RuntimeException( 'Unable to commit session transaction.' );
		}
	}

	private static function rollback(): void {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' );
	}

	private static function valid_token( string $token ): bool {
		return 64 === strlen( $token ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $token );
	}

	private static function device_label( string $label ): string {
		$label = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $label ) : trim( strip_tags( $label ) );
		return substr( $label, 0, 120 );
	}

	private static function uuid(): string {
		$bytes = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex = bin2hex( $bytes );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
	}

	/**
	 * Verify that all tables participating in a transaction use InnoDB.
	 */
	private static function assert_transactional_tables( array $tables ): void {
		global $wpdb;

		foreach ( array( 'organizations', 'users', 'sessions', 'session_tokens', 'audit_events' ) as $key ) {
			$status = $wpdb->get_row(
				$wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $tables[ $key ] ) ),
				ARRAY_A
			);
			if ( ! is_array( $status ) || ! isset( $status['Engine'] ) || 'innodb' !== strtolower( (string) $status['Engine'] ) ) {
				throw new RuntimeException( 'Session lifecycle requires transactional database tables.' );
			}
		}
	}
}
