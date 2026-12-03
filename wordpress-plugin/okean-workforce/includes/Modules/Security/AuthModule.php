<?php
/**
 * REST authentication endpoints for Workforce identities.
 *
 * @package Okean\Workforce
 */

namespace Okean\Workforce\Modules\Security;

use Okean\Workforce\Contracts\ModuleInterface;
use Okean\Workforce\Database\Schema;
use Okean\Workforce\Security\PasswordHasher;
use Okean\Workforce\Security\RateLimiter;
use Okean\Workforce\Security\SessionService;
use Okean\Workforce\Security\Token;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AuthModule implements ModuleInterface {
	private const API_NAMESPACE = 'okean-workforce/v1';
	private const GENERIC_LOGIN_ERROR = 'The supplied credentials are invalid or the account is unavailable.';
	private const DUMMY_PASSWORD_HASH = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			self::API_NAMESPACE,
			'/auth/login',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'login' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'organization_slug' => array( 'required' => true, 'type' => 'string' ),
					'email'             => array( 'required' => true, 'type' => 'string' ),
					'password'          => array( 'required' => true, 'type' => 'string' ),
					'device_label'      => array( 'required' => false, 'type' => 'string' ),
				),
			)
		);
		register_rest_route(
			self::API_NAMESPACE,
			'/auth/refresh',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'refresh' ),
				'permission_callback' => '__return_true',
				'args'                => array( 'refresh_token' => array( 'required' => true, 'type' => 'string' ) ),
			)
		);
		register_rest_route(
			self::API_NAMESPACE,
			'/auth/logout',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'logout' ),
				'permission_callback' => array( $this, 'require_authentication' ),
			)
		);
		register_rest_route(
			self::API_NAMESPACE,
			'/auth/logout-all',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'logout_all' ),
				'permission_callback' => array( $this, 'require_authentication' ),
			)
		);
		register_rest_route(
			self::API_NAMESPACE,
			'/auth/me',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'me' ),
				'permission_callback' => array( $this, 'require_authentication' ),
			)
		);
	}

	/**
	 * Authenticate an organization-scoped Workforce identity and issue tokens.
	 */
	public function login( WP_REST_Request $request ) {
		global $wpdb;

		$slug     = strtolower( trim( (string) $request->get_param( 'organization_slug' ) ) );
		$email    = strtolower( trim( (string) $request->get_param( 'email' ) ) );
		$password = (string) $request->get_param( 'password' );

		try {
			$ip_result = RateLimiter::consume( 'login-ip', self::client_ip(), 10, 900, 900 );
			if ( ! $ip_result['allowed'] ) {
				return self::rate_limited_response( (int) $ip_result['retry_after'] );
			}
			$identity = substr( $slug, 0, 80 ) . ':' . substr( $email, 0, 190 );
			$account_result = RateLimiter::consume( 'login-identity', $identity, 5, 900, 900 );
			if ( ! $account_result['allowed'] ) {
				return self::rate_limited_response( (int) $account_result['retry_after'] );
			}
		} catch ( \Throwable $error ) {
			return new WP_Error( 'owf_auth_unavailable', 'Authentication is temporarily unavailable.', array( 'status' => 503 ) );
		}

		$valid_identity = 1 === preg_match( '/\A[a-z0-9](?:[a-z0-9-]{0,78}[a-z0-9])?\z/D', $slug )
			&& function_exists( 'is_email' )
			&& is_email( $email )
			&& strlen( $email ) <= 190
			&& strlen( $password ) <= 1024;

		$user = null;
		if ( $valid_identity ) {
			$tables = Schema::tables();
			$wpdb->last_error = '';
			$user = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT u.id, u.organization_id, u.email, u.password_hash, u.display_name,
						u.role, u.status, u.token_version, o.status AS organization_status
					FROM {$tables['organizations']} o
					INNER JOIN {$tables['users']} u ON u.organization_id = o.id
					WHERE o.slug = %s AND u.email = %s
					LIMIT 1",
					$slug,
					$email
				),
				ARRAY_A
			);
			if ( ! empty( $wpdb->last_error ) ) {
				return new WP_Error( 'owf_auth_unavailable', 'Authentication is temporarily unavailable.', array( 'status' => 503 ) );
			}
		}

		$stored_hash = is_array( $user ) ? (string) $user['password_hash'] : self::DUMMY_PASSWORD_HASH;
		$password_ok = PasswordHasher::verify( $password, $stored_hash );
		if (
			! $valid_identity
			|| ! is_array( $user )
			|| ! $password_ok
			|| 'active' !== $user['status']
			|| 'active' !== $user['organization_status']
		) {
			return new WP_Error( 'owf_invalid_credentials', self::GENERIC_LOGIN_ERROR, array( 'status' => 401 ) );
		}

		try {
			if ( PasswordHasher::needs_rehash( $stored_hash ) ) {
				$rehash = PasswordHasher::hash( $password );
				$updated = $wpdb->update(
					$tables['users'],
					array( 'password_hash' => $rehash, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ),
					array( 'id' => (int) $user['id'], 'organization_id' => (int) $user['organization_id'], 'status' => 'active' ),
					array( '%s', '%s' ),
					array( '%d', '%d', '%s' )
				);
				if ( false === $updated ) {
					throw new RuntimeException( 'Password maintenance failed.' );
				}
			}
			$last_login_updated = $wpdb->update(
				$tables['users'],
				array( 'last_login_at' => gmdate( 'Y-m-d H:i:s' ) ),
				array( 'id' => (int) $user['id'], 'organization_id' => (int) $user['organization_id'] ),
				array( '%s' ),
				array( '%d', '%d' )
			);
			if ( false === $last_login_updated ) {
				throw new RuntimeException( 'Login timestamp maintenance failed.' );
			}
			$session = SessionService::issue(
				(int) $user['organization_id'],
				(int) $user['id'],
				(string) $request->get_param( 'device_label' )
			);
		} catch ( \Throwable $error ) {
			return new WP_Error( 'owf_auth_unavailable', 'Authentication is temporarily unavailable.', array( 'status' => 503 ) );
		}

		return self::no_store( new WP_REST_Response( $session, 200 ) );
	}

	/**
	 * Rotate the refresh token. The old token is consumed by SessionService.
	 */
	public function refresh( WP_REST_Request $request ) {
		$token = (string) $request->get_param( 'refresh_token' );
		try {
			$ip = RateLimiter::consume( 'refresh-ip', self::client_ip(), 30, 900, 900 );
			if ( ! $ip['allowed'] ) {
				return self::rate_limited_response( (int) $ip['retry_after'] );
			}
			$key = RateLimiter::consume( 'refresh-token', Token::hash( $token ), 10, 900, 900 );
			if ( ! $key['allowed'] ) {
				return self::rate_limited_response( (int) $key['retry_after'] );
			}
		} catch ( \Throwable $error ) {
			return new WP_Error( 'owf_auth_unavailable', 'Authentication is temporarily unavailable.', array( 'status' => 503 ) );
		}
		try {
			return self::no_store( new WP_REST_Response( SessionService::refresh( $token ), 200 ) );
		} catch ( \Throwable $error ) {
			return new WP_Error( 'owf_invalid_refresh', 'The refresh token is invalid or expired.', array( 'status' => 401 ) );
		}
	}

	public function logout( WP_REST_Request $request ) {
		try {
			SessionService::logout( self::bearer_token( $request ) );
			return new WP_REST_Response( array( 'status' => 'logged_out' ), 200 );
		} catch ( RuntimeException $error ) {
			if ( 'Authentication required.' === $error->getMessage() ) {
				return new WP_Error( 'owf_auth_required', 'Authentication is required.', array( 'status' => 401 ) );
			}
			return new WP_Error( 'owf_auth_unavailable', 'Session could not be revoked. Try again.', array( 'status' => 503 ) );
		} catch ( \Throwable $error ) {
			return new WP_Error( 'owf_auth_unavailable', 'Session could not be revoked. Try again.', array( 'status' => 503 ) );
		}
	}

	public function logout_all( WP_REST_Request $request ) {
		$principal = self::principal( $request );
		if ( is_wp_error( $principal ) ) {
			return $principal;
		}
		try {
			SessionService::logout_all( $principal['organization_id'], $principal['user_id'] );
			return new WP_REST_Response( array( 'status' => 'all_sessions_revoked' ), 200 );
		} catch ( \Throwable $error ) {
			return new WP_Error( 'owf_auth_unavailable', 'Sessions could not be revoked. Try again.', array( 'status' => 503 ) );
		}
	}

	public function me( WP_REST_Request $request ) {
		global $wpdb;
		$principal = self::principal( $request );
		if ( is_wp_error( $principal ) ) {
			return $principal;
		}
		$tables = Schema::tables();
		$wpdb->last_error = '';
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT u.id, u.email, u.display_name, u.role, o.id AS organization_id,
					o.slug AS organization_slug, o.name AS organization_name
				FROM {$tables['users']} u
				INNER JOIN {$tables['organizations']} o ON o.id = u.organization_id
				WHERE u.id = %d AND u.organization_id = %d AND u.status = 'active' AND o.status = 'active'
				LIMIT 1",
				$principal['user_id'],
				$principal['organization_id']
			),
			ARRAY_A
		);
		if ( ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'owf_auth_unavailable', 'Authentication is temporarily unavailable.', array( 'status' => 503 ) );
		}
		if ( ! is_array( $row ) ) {
			return new WP_Error( 'owf_auth_required', 'Authentication is required.', array( 'status' => 401 ) );
		}
		return new WP_REST_Response(
			array(
				'user' => array(
					'id' => (int) $row['id'],
					'email' => (string) $row['email'],
					'display_name' => (string) $row['display_name'],
					'role' => (string) $row['role'],
				),
				'organization' => array(
					'id' => (int) $row['organization_id'],
					'slug' => (string) $row['organization_slug'],
					'name' => (string) $row['organization_name'],
				),
				'session_id' => $principal['session_id'],
			),
			200
		);
	}

	/**
	 * WordPress REST permission callback for all protected auth routes.
	 */
	public function require_authentication( WP_REST_Request $request ) {
		$principal = self::principal( $request );
		return is_wp_error( $principal ) ? $principal : true;
	}

	/**
	 * Resolve identity exclusively from a validated bearer token.
	 *
	 * @return array|WP_Error
	 */
	private static function principal( WP_REST_Request $request ) {
		try {
			return SessionService::authenticate( self::bearer_token( $request ) );
		} catch ( RuntimeException $error ) {
			if ( 'Authentication service unavailable.' === $error->getMessage() ) {
				return new WP_Error( 'owf_auth_unavailable', 'Authentication is temporarily unavailable.', array( 'status' => 503 ) );
			}
			return new WP_Error( 'owf_auth_required', 'Authentication is required.', array( 'status' => 401 ) );
		} catch ( \Throwable $error ) {
			return new WP_Error( 'owf_auth_unavailable', 'Authentication is temporarily unavailable.', array( 'status' => 503 ) );
		}
	}

	private static function bearer_token( WP_REST_Request $request ): string {
		$header = trim( (string) $request->get_header( 'authorization' ) );
		if ( 1 !== preg_match( '/\ABearer\s+([a-f0-9]{64})\z/i', $header, $matches ) ) {
			throw new RuntimeException( 'Authentication required.' );
		}
		return strtolower( $matches[1] );
	}

	private static function rate_limited_response( int $retry_after ): WP_REST_Response {
		$response = new WP_REST_Response(
			array( 'code' => 'owf_rate_limited', 'message' => 'Too many authentication attempts. Try again later.' ),
			429
		);
		$response->header( 'Retry-After', (string) max( 1, $retry_after ) );
		return $response;
	}

	private static function no_store( WP_REST_Response $response ): WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	private static function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) $_SERVER['REMOTE_ADDR'] ) : '';
		if ( '' === $ip || false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return 'unavailable-client-address';
		}
		return $ip;
	}
}
