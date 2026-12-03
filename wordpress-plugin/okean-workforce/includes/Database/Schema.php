<?php
/**
 * Versioned database schema for Workforce-owned tables.
 *
 * @package Okean\Workforce
 */

namespace Okean\Workforce\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Schema {
	public const VERSION = '3';

	private const OPTION_NAME = 'owf_schema_version';
	private const LOCK_OPTION = 'owf_schema_upgrade_lock';
	private const LOCK_TTL = 300;

	/**
	 * Upgrade schema only when a version mismatch is detected.
	 *
	 * Called on admin and REST initialization so an updated plugin migrates
	 * before its management/API routes are used, without running dbDelta on
	 * ordinary public front-end page views.
	 */
	public static function maybe_upgrade(): void {
		if ( version_compare( self::installed_version(), self::VERSION, '>=' ) ) {
			return;
		}

		$now = time();
		if ( ! add_option( self::LOCK_OPTION, $now, '', false ) ) {
			$lock_time = (int) get_option( self::LOCK_OPTION, 0 );
			if ( $lock_time > 0 && $lock_time < ( $now - self::LOCK_TTL ) ) {
				delete_option( self::LOCK_OPTION );
				if ( ! add_option( self::LOCK_OPTION, $now, '', false ) ) {
					return;
				}
			} else {
				return;
			}
		}

		try {
			self::install();
		} finally {
			delete_option( self::LOCK_OPTION );
		}
	}

	/**
	 * Install or upgrade plugin-owned tables.
	 *
	 * dbDelta is used intentionally; no existing WordPress or WooCommerce
	 * tables are altered and no destructive migration is run here.
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$tables           = self::tables();

		$sql = array();

		$sql[] = "CREATE TABLE {$tables['organizations']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			slug varchar(80) NOT NULL,
			name varchar(190) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'active',
			timezone varchar(64) NOT NULL DEFAULT 'UTC',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug),
			KEY status (status)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$tables['users']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			organization_id bigint(20) unsigned NOT NULL,
			email varchar(190) NOT NULL,
			password_hash varchar(255) NOT NULL,
			display_name varchar(190) NOT NULL,
			role varchar(20) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'invited',
			token_version bigint(20) unsigned NOT NULL DEFAULT 1,
			last_login_at datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY organization_email (organization_id,email),
			KEY organization_role_status (organization_id,role,status),
			KEY organization_status (organization_id,status)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$tables['departments']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			organization_id bigint(20) unsigned NOT NULL,
			name varchar(190) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'active',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY organization_name (organization_id,name),
			KEY organization_status (organization_id,status)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$tables['audit_events']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			organization_id bigint(20) unsigned NOT NULL,
			actor_user_id bigint(20) unsigned NULL,
			event_key varchar(100) NOT NULL,
			subject_type varchar(60) NOT NULL DEFAULT '',
			subject_id bigint(20) unsigned NULL,
			ip_hash char(64) NOT NULL DEFAULT '',
			user_agent_hash char(64) NOT NULL DEFAULT '',
			metadata_json longtext NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY organization_created (organization_id,created_at),
			KEY actor_created (actor_user_id,created_at),
			KEY subject_lookup (subject_type,subject_id)
		) {$charset_collate};";

		// Version 2: authentication state. Only token hashes are persisted.
		$sql[] = "CREATE TABLE {$tables['sessions']} (
			id char(36) NOT NULL,
			organization_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			family_id char(36) NOT NULL,
			access_token_hash char(64) NOT NULL,
			refresh_token_hash char(64) NOT NULL,
			token_version bigint(20) unsigned NOT NULL,
			access_expires_at datetime NOT NULL,
			refresh_expires_at datetime NOT NULL,
			absolute_expires_at datetime NOT NULL,
			created_at datetime NOT NULL,
			last_used_at datetime NULL,
			revoked_at datetime NULL,
			replaced_by_session_id char(36) NULL,
			device_label varchar(120) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY access_token_hash (access_token_hash),
			UNIQUE KEY refresh_token_hash (refresh_token_hash),
			KEY organization_user (organization_id,user_id),
			KEY family_revoked (family_id,revoked_at),
			KEY refresh_expiry (refresh_expires_at)
		) {$charset_collate};";

		// Version 3: retain consumed refresh-token hashes for replay detection.
		$sql[] = "CREATE TABLE {$tables['session_tokens']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			session_id char(36) NOT NULL,
			family_id char(36) NOT NULL,
			token_hash char(64) NOT NULL,
			token_type varchar(16) NOT NULL,
			issued_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			consumed_at datetime NULL,
			revoked_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY session_tokens (session_id,token_type),
			KEY family_tokens (family_id,token_type),
			KEY token_expiry (expires_at)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$tables['invitations']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			organization_id bigint(20) unsigned NOT NULL,
			email varchar(190) NOT NULL,
			role varchar(20) NOT NULL,
			token_hash char(64) NOT NULL,
			invited_by bigint(20) unsigned NULL,
			expires_at datetime NOT NULL,
			consumed_at datetime NULL,
			revoked_at datetime NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY organization_email (organization_id,email),
			KEY invitation_expiry (expires_at,consumed_at,revoked_at)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$tables['password_resets']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			organization_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			token_hash char(64) NOT NULL,
			expires_at datetime NOT NULL,
			consumed_at datetime NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY organization_user (organization_id,user_id),
			KEY reset_expiry (expires_at,consumed_at)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$tables['auth_attempts']} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			bucket_hash char(64) NOT NULL,
			window_started_at datetime NOT NULL,
			attempt_count int(10) unsigned NOT NULL DEFAULT 0,
			blocked_until datetime NULL,
			expires_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY bucket_hash (bucket_hash),
			KEY attempt_expiry (expires_at),
			KEY blocked_until (blocked_until)
		) {$charset_collate};";

		foreach ( $sql as $statement ) {
			$wpdb->last_error = '';
			dbDelta( $statement );

			if ( ! empty( $wpdb->last_error ) ) {
				wp_die(
					esc_html__(
						'Okean Workforce could not install its database schema. Check database permissions and server logs.',
						'okean-workforce'
					)
				);
			}
		}

		update_option( self::OPTION_NAME, self::VERSION, false );
	}

	/**
	 * Resolve physical table names using the active WordPress prefix.
	 *
	 * @return array<string, string>
	 */
	public static function tables(): array {
		global $wpdb;

		return array(
			'organizations'  => $wpdb->prefix . 'owf_organizations',
			'users'          => $wpdb->prefix . 'owf_users',
			'departments'    => $wpdb->prefix . 'owf_departments',
			'audit_events'   => $wpdb->prefix . 'owf_audit_events',
			'sessions'       => $wpdb->prefix . 'owf_sessions',
			'session_tokens' => $wpdb->prefix . 'owf_session_tokens',
			'invitations'    => $wpdb->prefix . 'owf_invitations',
			'password_resets' => $wpdb->prefix . 'owf_password_resets',
			'auth_attempts'  => $wpdb->prefix . 'owf_auth_attempts',
		);
	}

	/**
	 * Current schema version saved after successful dbDelta calls.
	 */
	public static function installed_version(): string {
		return (string) get_option( self::OPTION_NAME, '0' );
	}
}
