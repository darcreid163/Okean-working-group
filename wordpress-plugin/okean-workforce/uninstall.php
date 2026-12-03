<?php
/**
 * Uninstall handler.
 *
 * Workforce data is intentionally retained when the plugin is deleted.
 * Data erasure will require a separate, explicit owner-confirmed tool.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Intentionally no DROP TABLE, option deletion, or user deletion.
