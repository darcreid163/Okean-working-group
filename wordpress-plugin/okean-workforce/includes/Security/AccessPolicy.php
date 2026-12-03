<?php
/**
 * Centralized role and tenant authorization rules.
 *
 * This policy deliberately implements only the currently approved baseline.
 * More granular business permissions must be specified before they are added.
 *
 * @package Okean\\Workforce
 */

namespace Okean\\Workforce\\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AccessPolicy {
	public const ROLE_OWNER    = 'OWNER';
	public const ROLE_MANAGER  = 'MANAGER';
	public const ROLE_EMPLOYEE = 'EMPLOYEE';

	private const ROLES = array(
		self::ROLE_OWNER,
		self::ROLE_MANAGER,
		self::ROLE_EMPLOYEE,
	);

	/**
	 * Check that a principal is a complete, server-derived Workforce identity.
	 *
	 * @param array $principal Authenticated principal.
	 */
	public static function is_valid_principal( array $principal ): bool {
		return isset( $principal['organization_id'], $principal['user_id'], $principal['role'] )
			&& is_numeric( $principal['organization_id'] )
			&& (int) $principal['organization_id'] > 0
			&& is_numeric( $principal['user_id'] )
			&& (int) $principal['user_id'] > 0
			&& in_array( (string) $principal['role'], self::ROLES, true );
	}

	/**
	 * Every resource access must be scoped to the authenticated organization.
	 */
	public static function can_access_organization( array $principal, int $organization_id ): bool {
		return self::is_valid_principal( $principal )
			&& $organization_id > 0
			&& (int) $principal['organization_id'] === $organization_id;
	}

	/**
	 * OWNER and MANAGER may access identities in their own organization.
	 * EMPLOYEE may access only their own identity and related personal records.
	 */
	public static function can_access_user( array $principal, int $organization_id, int $user_id ): bool {
		if ( ! self::can_access_organization( $principal, $organization_id ) || $user_id < 1 ) {
			return false;
		}

		if ( self::ROLE_EMPLOYEE === $principal['role'] ) {
			return (int) $principal['user_id'] === $user_id;
		}

		return in_array( $principal['role'], array( self::ROLE_OWNER, self::ROLE_MANAGER ), true );
	}

	/**
	 * OWNER may manage all Workforce roles; MANAGER may manage EMPLOYEE only.
	 * EMPLOYEE cannot manage or assign roles.
	 */
	public static function can_manage_role( array $principal, string $target_role ): bool {
		if ( ! self::is_valid_principal( $principal ) || ! in_array( $target_role, self::ROLES, true ) ) {
			return false;
		}

		if ( self::ROLE_OWNER === $principal['role'] ) {
			return true;
		}

		return self::ROLE_MANAGER === $principal['role'] && self::ROLE_EMPLOYEE === $target_role;
	}

	/**
	 * Check whether an actor may manage a target user, including their role.
	 */
	public static function can_manage_user( array $principal, int $organization_id, int $user_id, string $target_role ): bool {
		return self::can_access_organization( $principal, $organization_id )
			&& self::can_access_user( $principal, $organization_id, $user_id )
			&& self::can_manage_role( $principal, $target_role );
	}
}
