<?php
/**
 * Updates Site Agent from GitHub releases (same model as Puck Press's PDUpdater).
 *
 * Differences: the package is the release asset site-agent.zip (built by
 * .github/workflows/release.yml, includes vendor/), with the source zipball
 * as a fallback; and the plugin opts itself into WordPress auto-updates.
 * Runs on every request so cron auto-updates and `wp plugin update` see releases.
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_Updater {

	const OWNER     = 'connormesec';
	const REPO      = 'site-agent';
	const ASSET     = 'site-agent.zip';
	const CACHE_KEY = 'site_agent_github_release';
	const CACHE_TTL = 6 * HOUR_IN_SECONDS;

	private static ?array $release = null;

	public static function init(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'modify_transient' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_popup' ), 10, 3 );
		add_filter( 'upgrader_post_install', array( __CLASS__, 'after_install' ), 10, 3 );
		add_action( 'delete_site_transient_update_plugins', array( __CLASS__, 'clear_cache' ) );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto_update' ), 10, 2 );
	}

	private static function basename(): string {
		return plugin_basename( SITE_AGENT_FILE );
	}

	private static function release(): array {
		if ( null !== self::$release ) {
			return self::$release;
		}
		$cached = get_site_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			return self::$release = $cached;
		}
		$raw  = wp_remote_get(
			sprintf( 'https://api.github.com/repos/%s/%s/releases/latest', self::OWNER, self::REPO ),
			array( 'headers' => array( 'Accept' => 'application/vnd.github+json' ) )
		);
		$body = json_decode( wp_remote_retrieve_body( $raw ), true );
		if ( 200 === wp_remote_retrieve_response_code( $raw ) && is_array( $body ) && isset( $body['tag_name'] ) ) {
			set_site_transient( self::CACHE_KEY, $body, self::CACHE_TTL );
			return self::$release = $body;
		}
		return self::$release = array(); // don't cache failures.
	}

	public static function clear_cache(): void {
		delete_site_transient( self::CACHE_KEY );
		self::$release = null;
	}

	/** Prefer the built zip (has vendor/); fall back to the source zipball. */
	public static function package_url( array $release ): string {
		foreach ( (array) ( $release['assets'] ?? array() ) as $asset ) {
			if ( self::ASSET === ( $asset['name'] ?? '' ) && ! empty( $asset['browser_download_url'] ) ) {
				return $asset['browser_download_url'];
			}
		}
		return (string) ( $release['zipball_url'] ?? '' );
	}

	private static function version( array $release ): string {
		return ltrim( (string) ( $release['tag_name'] ?? '' ), 'vV' );
	}

	public static function modify_transient( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) || ! isset( $transient->checked[ self::basename() ] ) ) {
			return $transient;
		}
		$release = self::release();
		if ( empty( $release['tag_name'] ) ) {
			return $transient;
		}
		$item = (object) array(
			'id'          => self::basename(),
			'plugin'      => self::basename(),
			'slug'        => dirname( self::basename() ),
			'url'         => 'https://github.com/' . self::OWNER . '/' . self::REPO,
			'package'     => self::package_url( $release ),
			'new_version' => self::version( $release ),
		);
		if ( version_compare( self::version( $release ), $transient->checked[ self::basename() ], 'gt' ) ) {
			$transient->response[ self::basename() ] = $item;
		} else {
			$transient->no_update[ self::basename() ] = $item;
		}
		return $transient;
	}

	public static function plugin_popup( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || dirname( self::basename() ) !== $args->slug ) {
			return $result;
		}
		$release = self::release();
		if ( empty( $release['tag_name'] ) ) {
			return $result;
		}
		return (object) array(
			'name'          => 'Site Agent',
			'slug'          => dirname( self::basename() ),
			'version'       => self::version( $release ),
			'author'        => 'Connor Mesec',
			'homepage'      => 'https://github.com/' . self::OWNER . '/' . self::REPO,
			'requires'      => '6.9',
			'last_updated'  => $release['published_at'] ?? '',
			'sections'      => array(
				'description' => 'Lets AI agents safely edit this site over MCP, within limits you set.',
				'changelog'   => nl2br( esc_html( (string) ( $release['body'] ?? '' ) ) ),
			),
			'download_link' => self::package_url( $release ),
		);
	}

	/** Zipballs unpack to "connormesec-site-agent-abc123"; move back to site-agent/. */
	public static function after_install( $response, $hook_extra, $result ) {
		global $wp_filesystem;
		if ( empty( $hook_extra['plugin'] ) || self::basename() !== $hook_extra['plugin'] ) {
			return $response;
		}
		$target = WP_PLUGIN_DIR . '/' . dirname( self::basename() );
		if ( untrailingslashit( $result['destination'] ) !== untrailingslashit( $target ) ) {
			$wp_filesystem->move( $result['destination'], $target );
			$result['destination'] = $target;
		}
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( is_plugin_active( self::basename() ) ) {
			activate_plugin( self::basename() );
		}
		return $result;
	}

	public static function auto_update( $update, $item ) {
		if ( isset( $item->plugin ) && self::basename() === $item->plugin ) {
			return (bool) get_option( 'site_agent_auto_update', true );
		}
		return $update;
	}
}
