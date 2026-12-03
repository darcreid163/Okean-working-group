<?php
/**
 * Accepts one-time Workforce invitations and activates the invited identity.
 *
 * @package Okean\\Workforce
 */

namespace Okean\\Workforce\\Security;

use InvalidArgumentException;
use RuntimeException;
use Okean\\Workforce\\Database\\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class InvitationAcceptor {
	/**
	 * Consume an invitation and set the invited user's initial password.
	 *
	 * The invitation, user activation and audit record are committed together.
	 * The token is looked up only by its SHA-256 hash and is consumed under a
	 * row lock so concurrent requests cannot activate the same invitation.
	 *
	 * @return array{organization_id:int,user_id:int,role:string}
	 */
	public static function accept( string $plain_token, string $password ): array {
		global $wpdb;

		if ( 64 !== strlen( $plain_token ) || 1 !== preg_match( '/\\A[a-f0-9]{64}\\z/D', $plain_token ) ) {
			throw new RuntimeException( 'Invitation is invalid or no longer available.' );
		}

		$password_hash = PasswordHasher::hash( $password );
		$token_hash    = Token::hash( $plain_token );
		$tables        = Schema::tables();
		self::assert_transactional_tables( $tables );

		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw new RuntimeException( 'Invitation is temporarily unavailable.' );
		}

		try {
			$invitation = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, organization_id, email, role, expires_at, consumed_at, revoked_at
					FROM {$tables['invitations']}
					WHERE token_hash = %s
					LIMIT 1
					FOR UPDATE",
					$token_hash
				),
				ARRAY_A
			);

			$now = gmdate( 'Y-m-d H:i:s' );
			if (
				! is_array( $invitation )
				|| null !== $invitation['consumed_at']
				|| null !== $invitation['revoked_at']
				|| strtotime( (string) $invitation['expires_at'] . ' UTC' ) <= time()
			) {
				throw new RuntimeException( 'Invitation is invalid or no longer available.' );
			}

			$organization_id = (int) $invitation['organization_id'];
			$user = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, email, role, status
					FROM {$tables['users']}
					WHERE organization_id = %d AND email = %s
					LIMIT 1
					FOR UPDATE",
					$organization_id,
					(string) $invitation['email']
				),
				ARRAY_A
			);

			$organization = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, status
					FROM {$tables['organizations']}
					WHERE id = %d
					LIMIT 1
					FOR UPDATE",
					$organization_id
				),
				ARRAY_A
			);

			if (
				! is_array( $user )
				|| 'invited' !== $user['status']
				|| (string) $invitation['role'] !== (string) $user['role']
				|| ! is_array( $organization )
				|| 'active' !== $organization['status']
			) {
				throw new RuntimeException( 'Invitation is invalid or no longer available.' );
			}

			$user_id = (int) $user['id'];
			$updated = $wpdb->update(
				$tables['users'],
				array(
					'password_hash' => $password_hash,
					'status'        => 'active',
					'updated_at'    => $now,
				),
				array(
					'id'              => $user_id,
					'organization_id' => $organization_id,
					'status'          => 'invited',
				),
				array( '%s', '%s', '%s' ),
				array( '%d', '%d', '%s' )
			);

			if ( 1 !== $updated ) {
				throw new RuntimeException( 'Invitation is invalid or no longer available.' );
			}

			$consumed = $wpdb->update(
				$tables['invitations'],
				array( 'consumed_at' => $now ),
				array(
					'id'          => (int) $invitation['id'],
					'token_hash'  => $token_hash,
					'consumed_at' => null,
					'revoked_at'  => null,
				),
				array( '%s' ),
				array( '%d', '%s', '%s', '%s' )
			);

			if ( 1 !== $consumed ) {
				throw new RuntimeException( 'Invitation is invalid or no longer available.' );
			}

			// A user can have only one active invitation; retire any older pending links.
			$wpdb->update(
				$tables['invitations'],
				array( 'revoked_at' => $now ),
				array(
					'organization_id' => $organization_id,
					'email'           => (string) $user['email'],
					'consumed_at'     => null,
					'revoked_at'      => null,
				),
				array( '%s' ),
				array( '%d', '%s', '%s', '%s' )
			);

			$audit_inserted = $wpdb->insert(
				$tables['audit_events'],
				array(
					'organization_id' => $organization_id,
					'actor_user_id'   => $user_id,
					'event_key'       => 'organization.invitation_accepted',
					'subject_type'    => 'user',
					'subject_id'      => $user_id,
					'ip_hash'         => '',
					'user_agent_hash' => '',
					'metadata_json'   => wp_json_encode(
						array(
							'role'          => (string) $user['role'],
							'invitation_id' => (int) $invitation['id'],
						)
					),
					'created_at'      => $now,
				),
				array( '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
			);

			if ( 1 !== $audit_inserted ) {
				throw new RuntimeException( 'Invitation acceptance could not be recorded.' );
			}

			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'Invitation acceptance could not be committed.' );
			}
		} catch ( \\Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			if ( $error instanceof InvalidArgumentException ) {
				throw $error;
			}
			throw new RuntimeException( 'Invitation is invalid or no longer available.' );
		}

		return array(
			'organization_id' => $organization_id,
			'user_id'         => $user_id,
			'role'            => (string) $user['role'],
		);
	}

	/**
	 * Transactions are safe only when every participating table is InnoDB.
	 *
	 * @param array<string,string> $tables Workforce table names.
	 */
	private static function assert_transactional_tables( array $tables ): void {
		global $wpdb;

		foreach ( array( 'organizations', 'users', 'invitations', 'audit_events' ) as $key ) {
			$table  = $tables[ $key ];
			$status = $wpdb->get_row(
				$wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ),
				ARRAY_A
			);

			if ( ! is_array( $status ) || ! isset( $status['Engine'] ) || 'innodb' !== strtolower( (string) $status['Engine'] ) ) {
				throw new RuntimeException( 'Invitation acceptance requires transactional database tables.' );
			}
		}
	}
}
