<?php
/**
 * Tenant-scoped repository for Workforce departments.
 *
 * @package Okean\Workforce
 */

namespace Okean\Workforce\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DepartmentRepository extends TenantScopedRepository {
	protected static function table_key(): string {
		return 'departments';
	}

	protected function writable_columns(): array {
		return array( 'name', 'status' );
	}
}
