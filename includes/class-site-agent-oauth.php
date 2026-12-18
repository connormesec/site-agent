<?php
/**
 * Minimal OAuth 2.1 authorization server for MCP clients (Claude, ChatGPT…):
 * protected-resource + server metadata, dynamic client registration,
 * authorization code with PKCE (S256 only), rotating refresh tokens.
 *
 * Login is the site's own WordPress login, so login limiters and 2FA
 * plugins keep working. Tokens are random and stored as SHA-256 hashes.
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_OAuth {

	const ACCESS_TTL  = HOUR_IN_SECONDS;
	const REFRESH_TTL = 30 * DAY_IN_SECONDS;
	const CODE_TTL    = 600;
	const SCOPE       = 'site-agent';

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'route' ), 0 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
		add_filter( 'determine_current_user', array( __CLASS__, 'authenticate_bearer' ), 25 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'add_www_authenticate' ), 10, 3 );
		add_filter( 'redirect_canonical', array( __CLASS__, 'no_canonical_redirect' ), 10, 2 );
	}

	// ------------------------------------------------------------------
	// URLs
	// ------------------------------------------------------------------

	/** The friendly MCP URL people paste into their AI app. */
	public static function mcp_url(): string {
		return home_url( '/agent' );
	}

	public static function issuer(): string {
		return untrailingslashit( home_url() );
	}

	public static function add_rewrite_rules(): void {
		add_rewrite_rule( '^agent/?$', 'index.php?rest_route=/site-agent/mcp', 'top' );
		add_rewrite_rule( '^agent/authorize/?$', 'index.php?site_agent_route=authorize', 'top' );
		add_rewrite_rule( '^agent/upload/([A-Za-z0-9]+)/?$', 'index.php?site_agent_route=upload&site_agent_token=$matches[1]', 'top' );
		add_rewrite_rule( '^\.well-known/oauth-protected-resource(/.*)?$', 'index.php?site_agent_route=resource-metadata', 'top' );
		add_rewrite_rule( '^\.well-known/oauth-authorization-server(/.*)?$', 'index.php?site_agent_route=server-metadata', 'top' );
	}

	public static function query_vars( array $vars ): array {
		$vars[] = 'site_agent_route';
		$vars[] = 'site_agent_token';
		return $vars;
	}

	public static function no_canonical_redirect( $redirect, $requested ) {
		return get_query_var( 'site_agent_route' ) ? false : $redirect;
	}

	/** OAuth only over HTTPS, except on local development hosts. */
	public static function transport_ok(): bool {
		if ( is_ssl() ) {
			return true;
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return in_array( $host, array( 'localhost', '127.0.0.1' ), true ) || str_ends_with( (string) $host, '.local' ) || str_ends_with( (string) $host, '.test' );
	}

	/**
	 * Local development only. Agents refuse to send tokens over plain http
	 * except to localhost, and local sites (marquette.local) are plain http.
	 * Local by Flywheel also serves each site on http://localhost:<port>, so
	 * when the option site_agent_local_base is set (e.g. http://localhost:10012)
	 * the token endpoints are advertised there. Ignored unless the site itself
	 * is a .local/.test/localhost site and the base is a localhost URL.
	 */
	public static function local_url( string $url ): string {
		$base = (string) get_option( 'site_agent_local_base', '' );
		if ( '' === $base || is_ssl() ) {
			return $url;
		}
		$site = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$dev  = in_array( $site, array( 'localhost', '127.0.0.1' ), true ) || str_ends_with( $site, '.local' ) || str_ends_with( $site, '.test' );
		$to   = wp_parse_url( $base );
		if ( ! $dev || ! in_array( $to['host'] ?? '', array( 'localhost', '127.0.0.1' ), true ) ) {
			return $url;
		}
		return untrailingslashit( $base ) . substr( $url, strlen( untrailingslashit( home_url() ) ) );
	}

	public static function route(): void {
		$route = get_query_var( 'site_agent_route' );
		if ( ! $route ) {
			return;
		}
		nocache_headers();
		header( 'X-LiteSpeed-Cache-Control: no-cache' );

		switch ( $route ) {
			case 'resource-metadata':
				self::json( self::resource_metadata() );
				break;
			case 'server-metadata':
				self::json( self::server_metadata() );
				break;
			case 'authorize':
				self::authorize();
				break;
			case 'upload':
				Site_Agent_Uploads::render_page( (string) get_query_var( 'site_agent_token' ) );
				break;
		}
		exit;
	}

	private static function json( array $data, int $status = 200 ): void {
		status_header( $status );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Access-Control-Allow-Origin: *' );
		echo wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
	}

	public static function resource_metadata(): array {
		return array(
			'resource'                 => self::mcp_url(),
			'authorization_servers'    => array( self::issuer() ),
			'scopes_supported'         => array( self::SCOPE ),
			'bearer_methods_supported' => array( 'header' ),
			'resource_name'            => get_bloginfo( 'name' ),
		);
	}

	public static function server_metadata(): array {
		return array(
			'issuer'                                => self::issuer(),
			'authorization_endpoint'                => home_url( '/agent/authorize' ),
			'token_endpoint'                        => self::local_url( rest_url( 'site-agent/oauth/token' ) ),
			'registration_endpoint'                 => self::local_url( rest_url( 'site-agent/oauth/register' ) ),
			'revocation_endpoint'                   => self::local_url( rest_url( 'site-agent/oauth/revoke' ) ),
			'response_types_supported'              => array( 'code' ),
			'grant_types_supported'                 => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'      => array( 'S256' ),
			'token_endpoint_auth_methods_supported' => array( 'none' ),
			'scopes_supported'                      => array( self::SCOPE ),
		);
	}

	/** 401s from the MCP route tell the client where to log in. */
	public static function add_www_authenticate( $response, $server, $request ) {
		if ( ! ( $response instanceof WP_HTTP_Response ) || 0 !== strpos( (string) $request->get_route(), '/site-agent/mcp' ) ) {
			return $response;
		}
		if ( in_array( $response->get_status(), array( 401, 403 ), true ) && ! get_current_user_id() ) {
			$response->set_status( 401 );
			$response->header(
				'WWW-Authenticate',
				sprintf( 'Bearer resource_metadata="%s", scope="%s"', home_url( '/.well-known/oauth-protected-resource' ), self::SCOPE )
			);
		}
		return $response;
	}

	// ------------------------------------------------------------------
	// REST: register, token, revoke
	// ------------------------------------------------------------------

	public static function register_rest_routes(): void {
		$common = array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true', // public OAuth endpoints; checks are inside.
		);
		register_rest_route( 'site-agent', '/oauth/register', $common + array( 'callback' => array( __CLASS__, 'rest_register' ) ) );
		register_rest_route( 'site-agent', '/oauth/token', $common + array( 'callback' => array( __CLASS__, 'rest_token' ) ) );
		register_rest_route( 'site-agent', '/oauth/revoke', $common + array( 'callback' => array( __CLASS__, 'rest_revoke' ) ) );
	}

	private static function oauth_error( string $error, string $description, int $status = 400 ): WP_REST_Response {
		// Clients usually hide the reason ("connection failed"), so record it for whoever debugs.
		error_log( sprintf( 'Site Agent OAuth: %s (%s) on %s', $error, $description, wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions, WordPress.Security.ValidatedSanitizedInput
		$response = new WP_REST_Response( array( 'error' => $error, 'error_description' => $description ), $status );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	private static function ip_limited( string $bucket, int $max, int $window ): bool {
		$ip  = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		$key = 'site_agent_ip_' . $bucket . '_' . md5( $ip ) . '_' . floor( time() / $window );
		$n   = (int) get_transient( $key ) + 1;
		set_transient( $key, $n, $window );
		return $n > $max;
	}

	public static function valid_redirect_uri( string $uri ): bool {
		$parts = wp_parse_url( $uri );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}
		if ( 'https' === $parts['scheme'] ) {
			return true;
		}
		// Loopback redirects for desktop clients (Claude Desktop/Code, Inspector).
		return 'http' === $parts['scheme'] && in_array( $parts['host'], array( 'localhost', '127.0.0.1', '[::1]' ), true );
	}

	public static function rest_register( WP_REST_Request $request ) {
		if ( ! Site_Agent::enabled() || ! self::transport_ok() ) {
			return self::oauth_error( 'temporarily_unavailable', 'The site agent is not available.', 503 );
		}
		if ( self::ip_limited( 'register', 20, HOUR_IN_SECONDS ) ) {
			return self::oauth_error( 'temporarily_unavailable', 'Too many registrations. Try again later.', 429 );
		}
		$body = $request->get_json_params();
		$uris = array_values( array_filter( (array) ( $body['redirect_uris'] ?? array() ), 'is_string' ) );
		if ( array() === $uris || count( $uris ) > 10 ) {
			return self::oauth_error( 'invalid_redirect_uri', 'Provide between 1 and 10 redirect_uris.' );
		}
		foreach ( $uris as $uri ) {
			if ( ! self::valid_redirect_uri( $uri ) ) {
				return self::oauth_error( 'invalid_redirect_uri', 'Redirect URIs must use https (or http on localhost).' );
			}
		}
		global $wpdb;
		$client_id = 'sa_' . wp_generate_password( 32, false, false );
		$name      = sanitize_text_field( substr( (string) ( $body['client_name'] ?? 'AI assistant' ), 0, 100 ) );
		$wpdb->insert(
			$wpdb->prefix . 'site_agent_clients',
			array(
				'client_id'     => $client_id,
				'client_name'   => $name,
				'redirect_uris' => wp_json_encode( $uris ),
				'created_at'    => current_time( 'mysql', true ),
			)
		);
		$response = new WP_REST_Response(
			array(
				'client_id'                  => $client_id,
				'client_id_issued_at'        => time(),
				'client_name'                => $name,
				'redirect_uris'              => $uris,
				'grant_types'                => array( 'authorization_code', 'refresh_token' ),
				'response_types'             => array( 'code' ),
				'token_endpoint_auth_method' => 'none',
			),
			201
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	public static function get_client( string $client_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}site_agent_clients WHERE client_id = %s", $client_id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$row['redirect_uris'] = (array) json_decode( $row['redirect_uris'], true );
		return $row;
	}

	public static function rest_token( WP_REST_Request $request ) {
		if ( ! Site_Agent::enabled() || ! self::transport_ok() ) {
			return self::oauth_error( 'temporarily_unavailable', 'The site agent is not available.', 503 );
		}
		if ( self::ip_limited( 'token', 60, 300 ) ) {
			return self::oauth_error( 'slow_down', 'Too many requests.', 429 );
		}
		$p     = $request->get_body_params() ?: (array) $request->get_json_params();
		$grant = (string) ( $p['grant_type'] ?? '' );

		if ( 'authorization_code' === $grant ) {
			return self::grant_code( $p );
		}
		if ( 'refresh_token' === $grant ) {
			return self::grant_refresh( $p );
		}
		return self::oauth_error( 'unsupported_grant_type', 'Use authorization_code or refresh_token.' );
	}

	private static function grant_code( array $p ) {
		$code = preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $p['code'] ?? '' ) );
		$data = get_transient( 'site_agent_code_' . $code );
		delete_transient( 'site_agent_code_' . $code ); // single use.
		if ( ! is_array( $data ) ) {
			return self::oauth_error( 'invalid_grant', 'The authorization code is invalid or expired.' );
		}
		if ( ( $p['client_id'] ?? '' ) !== $data['client_id'] || ( $p['redirect_uri'] ?? '' ) !== $data['redirect_uri'] ) {
			return self::oauth_error( 'invalid_grant', 'client_id or redirect_uri does not match.' );
		}
		$verifier  = (string) ( $p['code_verifier'] ?? '' );
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
		if ( strlen( $verifier ) < 43 || ! hash_equals( $data['code_challenge'], $challenge ) ) {
			return self::oauth_error( 'invalid_grant', 'PKCE verification failed.' );
		}
		if ( ! user_can( (int) $data['user_id'], 'site_agent_edit' ) ) {
			return self::oauth_error( 'access_denied', 'This account is not allowed to use the site agent.' );
		}
		return self::issue_tokens( (int) $data['user_id'], $data['client_id'], wp_generate_password( 32, false, false ) );
	}

	private static function grant_refresh( array $p ) {
		global $wpdb;
		$table = $wpdb->prefix . 'site_agent_tokens';
		$hash  = hash( 'sha256', (string) ( $p['refresh_token'] ?? '' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE token_hash = %s AND token_type = 'refresh'", $hash ), ARRAY_A );
		if ( ! $row ) {
			return self::oauth_error( 'invalid_grant', 'Unknown refresh token.' );
		}
		if ( $row['revoked_at'] ) {
			// A used refresh token came back: assume theft and end the whole connection.
			self::revoke_family( $row['family_id'] );
			return self::oauth_error( 'invalid_grant', 'This connection was ended. Please reconnect.' );
		}
		if ( strtotime( $row['expires_at'] . ' UTC' ) < time() ) {
			return self::oauth_error( 'invalid_grant', 'The refresh token expired. Please reconnect.' );
		}
		if ( isset( $p['client_id'] ) && $p['client_id'] !== $row['client_id'] ) {
			return self::oauth_error( 'invalid_grant', 'client_id does not match.' );
		}
		if ( ! user_can( (int) $row['user_id'], 'site_agent_edit' ) ) {
			self::revoke_family( $row['family_id'] );
			return self::oauth_error( 'access_denied', 'This account is no longer allowed to use the site agent.' );
		}
		$wpdb->update( $table, array( 'revoked_at' => current_time( 'mysql', true ) ), array( 'id' => $row['id'] ) );
		return self::issue_tokens( (int) $row['user_id'], $row['client_id'], $row['family_id'] );
	}

	private static function issue_tokens( int $user_id, string $client_id, string $family_id ): WP_REST_Response {
		global $wpdb;
		$table   = $wpdb->prefix . 'site_agent_tokens';
		$now     = time();
		$access  = 'saa_' . wp_generate_password( 48, false, false );
		$refresh = 'sar_' . wp_generate_password( 48, false, false );
		foreach ( array( array( $access, 'access', self::ACCESS_TTL ), array( $refresh, 'refresh', self::REFRESH_TTL ) ) as $t ) {
			$wpdb->insert(
				$table,
				array(
					'token_hash' => hash( 'sha256', $t[0] ),
					'token_type' => $t[1],
					'user_id'    => $user_id,
					'client_id'  => $client_id,
					'family_id'  => $family_id,
					'expires_at' => gmdate( 'Y-m-d H:i:s', $now + $t[2] ),
					'created_at' => gmdate( 'Y-m-d H:i:s', $now ),
				)
			);
		}
		$response = new WP_REST_Response(
			array(
				'access_token'  => $access,
				'token_type'    => 'Bearer',
				'expires_in'    => self::ACCESS_TTL,
				'refresh_token' => $refresh,
				'scope'         => self::SCOPE,
			)
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	public static function rest_revoke( WP_REST_Request $request ) {
		global $wpdb;
		$hash = hash( 'sha256', (string) ( $request->get_param( 'token' ) ?? '' ) );
		$row  = $wpdb->get_row( $wpdb->prepare( "SELECT family_id FROM {$wpdb->prefix}site_agent_tokens WHERE token_hash = %s", $hash ), ARRAY_A );
		if ( $row ) {
			self::revoke_family( $row['family_id'] );
		}
		return new WP_REST_Response( null, 200 ); // RFC 7009: always 200.
	}

	public static function revoke_family( string $family_id ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}site_agent_tokens SET revoked_at = %s WHERE family_id = %s AND revoked_at IS NULL",
				current_time( 'mysql', true ),
				$family_id
			)
		);
	}

	/** Active connections (one per token family) for the admin screen. */
	public static function connections( ?int $user_id = null ): array {
		global $wpdb;
		$t     = $wpdb->prefix . 'site_agent_tokens';
		$c     = $wpdb->prefix . 'site_agent_clients';
		$where = $user_id ? $wpdb->prepare( 'AND t.user_id = %d', $user_id ) : '';
		return $wpdb->get_results(
			// A connection is a family with a live refresh token. Its dates come
			// from every token in the family: refresh tokens rotate, and only
			// access tokens record use.
			"SELECT t.family_id, t.user_id, t.client_id, c.client_name,
			        ( SELECT MIN(f.created_at) FROM $t f WHERE f.family_id = t.family_id ) AS connected_at,
			        ( SELECT MAX(f.last_used_at) FROM $t f WHERE f.family_id = t.family_id ) AS last_used_at
			 FROM $t t LEFT JOIN $c c ON c.client_id = t.client_id
			 WHERE t.token_type = 'refresh' AND t.revoked_at IS NULL AND t.expires_at > UTC_TIMESTAMP() $where
			 ORDER BY connected_at DESC",
			ARRAY_A
		);
	}

	// ------------------------------------------------------------------
	// Bearer authentication
	// ------------------------------------------------------------------

	/**
	 * Agent tokens are only valid on the MCP endpoint. Accepting them
	 * everywhere would let a token drive the whole core REST API as that user.
	 */
	public static function is_mcp_request(): bool {
		$uri  = (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$rel  = '/' . ltrim( substr( $path, strlen( $home ) ), '/' );
		if ( preg_match( '#^/agent/?$#', $rel ) ) {
			return true;
		}
		$prefix = '/' . rest_get_url_prefix() . '/site-agent/mcp';
		if ( 0 === strpos( $rel, $prefix ) ) {
			return true;
		}
		// Plain permalinks: ?rest_route=/site-agent/mcp
		parse_str( (string) wp_parse_url( $uri, PHP_URL_QUERY ), $query );
		return isset( $query['rest_route'] ) && 0 === strpos( (string) $query['rest_route'], '/site-agent/mcp' );
	}

	public static function authenticate_bearer( $user_id ) {
		static $running = false;
		if ( $user_id || $running ) {
			// $running: functions used below (home_url, user_can...) can run other
			// plugins' hooks that ask for the current user, which calls us again.
			return $user_id;
		}
		$token = Site_Agent_Auth::bearer_token();
		if ( '' === $token || 0 !== strpos( $token, 'saa_' ) ) {
			return $user_id;
		}
		$running = true;
		try {
			return self::user_for_token( $token, $user_id );
		} finally {
			$running = false;
		}
	}

	private static function user_for_token( string $token, $user_id ) {
		if ( ! self::is_mcp_request() ) {
			return $user_id;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'site_agent_tokens';
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE token_hash = %s AND token_type = 'access'", hash( 'sha256', $token ) ), ARRAY_A );
		if ( ! $row || $row['revoked_at'] || strtotime( $row['expires_at'] . ' UTC' ) < time() ) {
			return $user_id;
		}
		if ( ! user_can( (int) $row['user_id'], 'site_agent_edit' ) ) {
			return $user_id;
		}
		if ( ! $row['last_used_at'] || strtotime( $row['last_used_at'] . ' UTC' ) < time() - 300 ) {
			$wpdb->update( $table, array( 'last_used_at' => current_time( 'mysql', true ) ), array( 'id' => $row['id'] ) );
		}
		Site_Agent_Auth::set_client( $row['client_id'], 'oauth' );
		return (int) $row['user_id'];
	}

	// ------------------------------------------------------------------
	// Authorize + consent screen
	// ------------------------------------------------------------------

	private static function authorize(): void {
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: frame-ancestors 'none'" );

		if ( ! Site_Agent::enabled() || ! self::transport_ok() ) {
			self::page( 'Not available', '<p>The site agent is turned off for this site, or the site is not using HTTPS.</p>' );
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth parameters; the consent POST is nonce-checked below.
		$req = array();
		foreach ( array( 'response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource' ) as $k ) {
			$req[ $k ] = isset( $_REQUEST[ $k ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $k ] ) ) : '';
		}
		$req['redirect_uri'] = isset( $_REQUEST['redirect_uri'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_uri'] ) ) : '';
		// phpcs:enable

		$client = self::get_client( $req['client_id'] );
		if ( ! $client || ! in_array( $req['redirect_uri'], $client['redirect_uris'], true ) ) {
			// Never redirect to an unverified URI.
			self::page( 'Connection problem', '<p>This app is not registered correctly with the site. Try removing and adding the connector again.</p>' );
			return;
		}
		if ( 'code' !== $req['response_type'] || 'S256' !== $req['code_challenge_method'] || strlen( $req['code_challenge'] ) < 43 ) {
			self::redirect_error( $req, 'invalid_request', 'PKCE S256 and response_type=code are required.' );
			return;
		}

		if ( ! is_user_logged_in() ) {
			auth_redirect(); // back here after WordPress login.
			return;
		}

		$user = wp_get_current_user();
		if ( ! user_can( $user, 'site_agent_edit' ) ) {
			self::page(
				'Not allowed',
				'<p>You are logged in as <strong>' . esc_html( $user->display_name ) . '</strong>, but this account is not set up to use AI editing on this site. Ask your site administrator to give you access.</p>'
					. '<p><a href="' . esc_url( wp_logout_url( home_url( add_query_arg( null, null ) ) ) ) . '">Log in as someone else</a></p>'
			);
			return;
		}

		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			check_admin_referer( 'site_agent_consent_' . $req['client_id'] );
			if ( empty( $_POST['approve'] ) ) {
				self::redirect_error( $req, 'access_denied', 'The user denied access.' );
				return;
			}
			$code = wp_generate_password( 40, false, false );
			set_transient(
				'site_agent_code_' . $code,
				array(
					'client_id'      => $req['client_id'],
					'redirect_uri'   => $req['redirect_uri'],
					'code_challenge' => $req['code_challenge'],
					'user_id'        => $user->ID,
				),
				self::CODE_TTL
			);
			self::redirect_to_client( $req['redirect_uri'], array( 'code' => $code, 'state' => $req['state'], 'iss' => self::issuer() ) );
			return;
		}

		self::consent_page( $user, $client, $req );
	}

	private static function redirect_error( array $req, string $error, string $description ): void {
		self::redirect_to_client( $req['redirect_uri'], array( 'error' => $error, 'error_description' => $description, 'state' => $req['state'] ) );
	}

	private static function redirect_to_client( string $uri, array $params ): void {
		$params = array_filter( $params, static fn( $v ) => '' !== $v && null !== $v );
		// Registered redirect URI (verified above), possibly on another host.
		wp_redirect( add_query_arg( array_map( 'rawurlencode', $params ), $uri ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
	}

	private static function consent_page( WP_User $user, array $client, array $req ): void {
		$site  = get_bloginfo( 'name' );
		$app   = $client['client_name'] ?: 'An AI assistant';

		$can  = (array) apply_filters(
			'site_agent_consent_can',
			array( 'Find and change text and photos on pages you are allowed to edit', 'Update players, games, colors and other team content', 'Undo changes it made' )
		);
		$cant = array( 'Install or change plugins and themes', 'Add or remove users, or change passwords', 'Change site settings or delete pages' );

		ob_start();
		?>
		<p><strong><?php echo esc_html( $app ); ?></strong> wants to edit <strong><?php echo esc_html( $site ); ?></strong> as <strong><?php echo esc_html( $user->display_name ); ?></strong>.</p>
		<h2>It will be able to</h2>
		<ul><?php foreach ( $can as $line ) : ?><li><?php echo esc_html( $line ); ?></li><?php endforeach; ?></ul>
		<h2>It will not be able to</h2>
		<ul><?php foreach ( $cant as $line ) : ?><li><?php echo esc_html( $line ); ?></li><?php endforeach; ?></ul>
		<p class="note">Every change is recorded and can be undone. You can disconnect at any time from your profile or by asking the site administrator.</p>
		<form method="post">
			<?php wp_nonce_field( 'site_agent_consent_' . $req['client_id'] ); ?>
			<?php foreach ( $req as $k => $v ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $v ); ?>">
			<?php endforeach; ?>
			<button type="submit" name="approve" value="1" class="primary">Allow</button>
			<button type="submit" name="deny" value="1">Deny</button>
		</form>
		<?php
		self::page( 'Allow access?', (string) ob_get_clean() );
	}

	/** Small standalone page (no theme), used by consent and upload screens. */
	public static function page( string $title, string $body_html ): void {
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		$site = get_bloginfo( 'name' );
		$icon = get_site_icon_url( 64 );
		?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo esc_html( $title . ' · ' . $site ); ?></title>
<style>
body{font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#f3f4f6;color:#111;margin:0;padding:24px}
.card{max-width:460px;margin:24px auto;background:#fff;border-radius:12px;padding:24px 28px;box-shadow:0 1px 3px rgba(0,0,0,.12)}
h1{font-size:22px;margin:0 0 12px}h2{font-size:15px;margin:18px 0 4px;text-transform:uppercase;letter-spacing:.04em;color:#555}
ul{margin:4px 0 0;padding-left:20px}.note{color:#555;font-size:14px}
button,.button{font-size:16px;padding:12px 18px;border-radius:8px;border:1px solid #bbb;background:#fff;cursor:pointer;margin:12px 8px 0 0;display:inline-block;text-decoration:none;color:#111}
button.primary,.button.primary{background:#1d4ed8;border-color:#1d4ed8;color:#fff}
.site{display:flex;align-items:center;gap:10px;color:#555;font-size:14px;margin-bottom:10px}.site img{width:28px;height:28px;border-radius:6px}
.error{color:#b91c1c}.ok{color:#15803d}
</style></head><body><div class="card">
<div class="site"><?php if ( $icon ) : ?><img src="<?php echo esc_url( $icon ); ?>" alt=""><?php endif; ?><?php echo esc_html( $site ); ?></div>
<h1><?php echo esc_html( $title ); ?></h1>
		<?php echo $body_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts by callers. ?>
</div></body></html>
		<?php
	}
}
