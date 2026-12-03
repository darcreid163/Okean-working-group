<?php
/**
 * Minimal, non-sensitive system health endpoint.
 *
 * @package Okean\Workforce
 */

namespace Okean\Workforce\Modules\System;

use Okean\Workforce\Contracts\ModuleInterface;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class HealthModule implements ModuleInterface {
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			'okean-workforce/v1',
			'/health',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'health' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public function health( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		return new WP_REST_Response(
			array(
				'status'      => 'ok',
				'product'     => 'Okean Workforce',
				'version'     => OWF_VERSION,
				'api_version' => 'v1',
			),
			200
		);
	}
}
