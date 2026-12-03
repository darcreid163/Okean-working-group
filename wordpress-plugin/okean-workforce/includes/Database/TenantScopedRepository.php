<?php
/**
 * Base repository that makes organization scope mandatory for every query.
 *
 * Role/operation authorization remains the responsibility of the calling
 * application service; this class enforces data isolation at the SQL boundary.
 *
 * @package Okean\Workforce
 */

namespace Okean\Workforce\Database;

use InvalidArgumentException;
use Okean\Workforce\Security\AccessPolicy;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class TenantScopedRepository {
	/** @var int Authenticated organization identifier. */
	private int $organization_id;

	/** @var string Physical table name from the fixed schema registry. */
	private string $table;

	public function __construct( array $principal ) {
		if ( ! AccessPolicy::is_valid_principal( $principal ) ) {
			throw new InvalidArgumentException( 'A valid authenticated Workforce principal is required.' );
		}

		$this->organization_id = (int) $principal['organization_id'];
		$tables = Schema::tables();
		$key = static::table_key();

		if ( ! isset( $tables[ $key ] ) ) {
			throw new InvalidArgumentException( 'Unknown Workforce repository table.' );
		}

		$this->table = $tables[ $key ];
	}

	abstract protected static function table_key(): string;

	/**
	 * Columns writable through this repository. Tenant/id columns are forbidden.
	 *
	 * @return string[]
	 */
	abstract protected function writable_columns(): array;

	/**
	 * Return one row only when it belongs to the authenticated organization.
	 */
	public function find_by_id( int $id ): ?array {
		global $wpdb;

		if ( $id < 1 ) {
			return null;
		}

		$wpdb->last_error = '';
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE id = %d AND organization_id = %d LIMIT 1",
				$id,
				$this->organization_id
			),
			ARRAY_A
		);
		$this->assert_query_succeeded( $wpdb );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * List rows from the authenticated organization only.
	 */
	public function find_many( int $limit = 50, int $offset = 0 ): array {
		global $wpdb;

		if ( $limit < 1 || $limit > 100 || $offset < 0 ) {
			throw new InvalidArgumentException( 'Invalid repository pagination.' );
		}

		$wpdb->last_error = '';
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$this->table} WHERE organization_id = %d ORDER BY id DESC LIMIT %d OFFSET %d",
				$this->organization_id,
				$limit,
				$offset
			),
			ARRAY_A
		);
		$this->assert_query_succeeded( $wpdb );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Insert a row with tenant scope taken only from the authenticated principal.
	 */
	public function insert( array $data ): int {
		global $wpdb;

		$values = $this->filter_writable_data( $data );
		if ( empty( $values ) ) {
			throw new InvalidArgumentException( 'No writable repository fields were supplied.' );
		}
		$values['organization_id'] = $this->organization_id;

		$wpdb->last_error = '';
		$inserted = $wpdb->insert( $this->table, $values );
		$this->assert_write_succeeded( $wpdb, $inserted );

		if ( 1 !== $inserted ) {
			throw new RuntimeException( 'Workforce repository insert did not create one row.' );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Update a row only inside the authenticated organization.
	 * Returns affected rows; zero means absent, out of scope or unchanged.
	 */
	public function update( int $id, array $data ): int {
		global $wpdb;

		if ( $id < 1 ) {
			return 0;
		}
		$values = $this->filter_writable_data( $data );
		if ( empty( $values ) ) {
			throw new InvalidArgumentException( 'No writable repository fields were supplied.' );
		}

		$wpdb->last_error = '';
		$wpdb->last_error = '';
		$updated = $wpdb->update(
			$this->table,
			$values,
			array( 'id' => $id, 'organization_id' => $this->organization_id )
		);
		$this->assert_write_succeeded( $wpdb, $updated );

		return (int) $updated;
	}

	/**
	 * Delete a row only inside the authenticated organization.
	 * Returns affected rows; zero means absent or outside this tenant.
	 */
	public function delete( int $id ): int {
		global $wpdb;

		if ( $id < 1 ) {
			return 0;
		}

		$wpdb->last_error = '';
		$wpdb->last_error = '';
		$deleted = $wpdb->delete(
			$this->table,
			array( 'id' => $id, 'organization_id' => $this->organization_id )
		);
		$this->assert_write_succeeded( $wpdb, $deleted );

		return (int) $deleted;
	}

	private function filter_writable_data( array $data ): array {
		$allowed = array_fill_keys( $this->writable_columns(), true );
		$filtered = array_intersect_key( $data, $allowed );

		if ( count( $filtered ) !== count( $data ) ) {
			throw new InvalidArgumentException( 'Repository data contains unsupported or protected fields.' );
		}

		return $filtered;
	}

	private function assert_query_succeeded( $wpdb ): void {
		if ( ! empty( $wpdb->last_error ) ) {
			throw new RuntimeException( 'Workforce repository query failed.' );
		}
	}

	private function assert_write_succeeded( $wpdb, $result ): void {
		if ( false === $result || ! empty( $wpdb->last_error ) ) {
			throw new RuntimeException( 'Workforce repository write failed.' );
		}
	}
}
