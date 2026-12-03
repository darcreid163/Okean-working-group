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
	public const VERSION = '1';

	private const OPTION_NAME = 'owf_schema_version';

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
			'organizations' => $wpdb->prefix . 'owf_organizations',
			'users'         => $wpdb->prefix . 'owf_users',
			'departments'   => $wpdb->prefix . 'owf_departments',
			'audit_events'  => $wpdb->prefix . 'owf_audit_events',
		);
	}

	/**
	 * Current schema version saved after successful dbDelta calls.
	 */
	public static function installed_version(): string {
		return (string) get_option( self::OPTION_NAME, '0' );
	}
}
