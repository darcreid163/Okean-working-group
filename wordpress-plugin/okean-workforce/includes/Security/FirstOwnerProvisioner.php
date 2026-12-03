<?php
/**
 * Creates an organization and its first OWNER invitation in one transaction.
 *
 * This is an internal primitive only. It is not exposed through REST, admin UI
 * or WP-CLI until invitation acceptance and delivery flows are ready.
 *
 * @package Okean\Workforce
 */

namespace Okean\Workforce\Security;

use InvalidArgumentException;
use RuntimeException;
use Okean\Workforce\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class FirstOwnerProvisioner {
	/**
	 * Create a workspace, an invited OWNER identity and a one-time invitation.
	 *
	 * The returned raw invitation token must be handed directly to a delivery
	 * mechanism once, never logged, persisted or displayed in diagnostics.
	 *
	 * @return array{organization_id:int,user_id:int,invitation_id:int,invitation_token:string,expires_at:string}
	 */
	public static function create(
		string $slug,
		string $organization_name,
		string $owner_email,
		string $owner_display_name
	): array {
		global $wpdb;

		$slug                 = strtolower( trim( $slug ) );
		$organization_name    = trim( $organization_name );
		$owner_email          = strtolower( trim( $owner_email ) );
		$owner_display_name   = trim( $owner_display_name );

		if ( 1 !== preg_match( '/\A[a-z0-9](?:[a-z0-9-]{0,78}[a-z0-9])?\z/D', $slug ) ) {
			throw new InvalidArgumentException( 'Invalid organization slug.' );
		}

		if ( '' === $organization_name || strlen( $organization_name ) > 190 ) {
			throw new InvalidArgumentException( 'Invalid organization name.' );
		}

		if ( ! function_exists( 'is_email' ) || ! is_email( $owner_email ) || strlen( $owner_email ) > 190 ) {
			throw new InvalidArgumentException( 'Invalid owner email.' );
		}

		if ( '' === $owner_display_name || strlen( $owner_display_name ) > 190 ) {
			throw new InvalidArgumentException( 'Invalid owner display name.' );
		}

		$tables = Schema::tables();
		self::assert_transactional_tables( $tables );
		$now_ts  = time();
		$now       = gmdate( 'Y-m-d H:i:s', $now_ts );
		$expires   = gmdate( 'Y-m-d H:i:s', $now_ts + ( 48 * HOUR_IN_SECONDS ) );
		$token     = Token::issue();
		$random_pw = bin2hex( random_bytes( 32 ) );
		$password  = PasswordHasher::hash( $random_pw );
		unset( $random_pw );

		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw new RuntimeException( 'Workspace provisioning is temporarily unavailable.' );
		}

		try {
			$organization_inserted = $wpdb->insert(
				$tables['organizations'],
				array(
					'slug'       => $slug,
					'name'       => $organization_name,
					'status'     => 'active',
					'timezone'   => 'UTC',
					'created_at' => $now,
					'updated_at' => $now,
				),
				array( '%s', '%s', '%s', '%s', '%s', '%s' )
			);

			if ( 1 !== $organization_inserted ) {
				throw new RuntimeException( 'Workspace provisioning could not create the organization.' );
			}
			$organization_id = (int) $wpdb->insert_id;

			$user_inserted = $wpdb->insert(
				$tables['users'],
				array(
					'organization_id' => $organization_id,
					'email'           => $owner_email,
					'password_hash'   => $password,
					'display_name'    => $owner_display_name,
					'role'            => 'owner',
					'status'          => 'invited',
					'token_version'   => 1,
					'created_at'      => $now,
					'updated_at'      => $now,
				),
				array( '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
			);

			if ( 1 !== $user_inserted ) {
				throw new RuntimeException( 'Workspace provisioning could not create the OWNER identity.' );
			}
			$user_id = (int) $wpdb->insert_id;

			$invitation_inserted = $wpdb->insert(
				$tables['invitations'],
				array(
					'organization_id' => $organization_id,
					'email'           => $owner_email,
					'role'            => 'owner',
					'token_hash'      => $token['hash'],
					'invited_by'      => null,
					'expires_at'      => $expires,
					'consumed_at'     => null,
					'revoked_at'      => null,
					'created_at'      => $now,
				),
				array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
			);

			if ( 1 !== $invitation_inserted ) {
				throw new RuntimeException( 'Workspace provisioning could not create the OWNER invitation.' );
			}
			$invitation_id = (int) $wpdb->insert_id;

			$audit_inserted = $wpdb->insert(
				$tables['audit_events'],
				array(
					'organization_id' => $organization_id,
					'actor_user_id'   => null,
					'event_key'       => 'organization.owner_invited',
					'subject_type'    => 'user',
					'subject_id'      => $user_id,
					'ip_hash'         => '',
					'user_agent_hash' => '',
					'metadata_json'   => wp_json_encode(
						array(
							'role'          => 'owner',
							'invitation_id' => $invitation_id,
						)
					),
					'created_at'      => $now,
				),
				array( '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
			);

			if ( 1 !== $audit_inserted ) {
				throw new RuntimeException( 'Workspace provisioning could not record its audit event.' );
			}

			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'Workspace provisioning could not be committed.' );
			}
		} catch ( \Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			if ( $error instanceof InvalidArgumentException ) {
				throw $error;
			}
			throw new RuntimeException( 'Workspace provisioning failed; no credentials were issued.' );
		}

		return array(
			'organization_id'  => $organization_id,
			'user_id'          => $user_id,
			'invitation_id'    => $invitation_id,
			'invitation_token' => $token['plain'],
			'expires_at'       => $expires,
		);
	}

	/**
	 * Transactions are only safe when all participating tables are InnoDB.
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
				throw new RuntimeException( 'Workspace provisioning requires transactional database tables.' );
			}
		}
	}
}
