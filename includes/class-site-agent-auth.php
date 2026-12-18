<?php
/**
 * Who is calling: Bearer tokens (OAuth), optionally application passwords.
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_Auth {

	private static string $client_id = '';
	private static string $method    = '';

	public static function current_client_id(): string {
		if ( '' !== self::$client_id ) {
			return self::$client_id;
		}
		return defined( 'WP_CLI' ) && WP_CLI ? 'wp-cli' : self::$method;
	}

	public static function set_client( string $client_id, string $method ): void {
		self::$client_id = $client_id;
		self::$method    = $method;
	}

	/** Raw Authorization header, including the copies some hosts (Hostinger/LiteSpeed) use. */
	public static function authorization_header(): string {
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) ) {
				return trim( wp_unslash( $_SERVER[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
		}
		if ( function_exists( 'getallheaders' ) ) {
			foreach ( (array) getallheaders() as $name => $value ) {
				if ( 'authorization' === strtolower( $name ) ) {
					return trim( (string) $value );
				}
			}
		}
		return '';
	}

	public static function bearer_token(): string {
		$header = self::authorization_header();
		return 0 === stripos( $header, 'Bearer ' ) ? trim( substr( $header, 7 ) ) : '';
	}

	/**
	 * MCP transport permission. Runs on every MCP request.
	 *
	 * @return bool|WP_Error
	 */
	public static function transport_permission( $context = null ) {
		if ( ! Site_Agent::enabled() ) {
			return new WP_Error( 'site_agent_disabled', 'The site agent is turned off for this site.', array( 'status' => 403 ) );
		}
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false; // 401 + WWW-Authenticate added in Site_Agent_OAuth::add_www_authenticate().
		}
		if ( did_action( 'application_password_did_authenticate' ) && ! get_option( 'site_agent_allow_app_passwords', false ) ) {
			return new WP_Error( 'site_agent_app_passwords_off', 'Application passwords are turned off for the site agent. Connect with OAuth instead.', array( 'status' => 403 ) );
		}
		if ( did_action( 'application_password_did_authenticate' ) && '' === self::$client_id ) {
			self::set_client( 'app-password', 'app-password' );
		}
		return user_can( $user_id, 'site_agent_edit' );
	}
}
