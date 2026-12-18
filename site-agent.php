<?php
/**
 * Plugin Name:       Site Agent
 * Plugin URI:        https://github.com/connormesec/site-agent
 * Description:       Lets AI agents (Claude, ChatGPT, Cursor) safely edit this site over MCP, within limits you set.
 * Version:           0.1.0
 * Requires at least: 6.9
 * Requires PHP:      8.0
 * Author:            Connor Mesec
 * License:           GPL-2.0-or-later
 * Text Domain:       site-agent
 */

defined( 'ABSPATH' ) || exit;

define( 'SITE_AGENT_VERSION', '0.1.0' );
define( 'SITE_AGENT_FILE', __FILE__ );
define( 'SITE_AGENT_DIR', plugin_dir_path( __FILE__ ) );
define( 'SITE_AGENT_URL', plugin_dir_url( __FILE__ ) );

if ( ! file_exists( SITE_AGENT_DIR . 'vendor/autoload_packages.php' ) ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>Site Agent is missing its <code>vendor/</code> folder. Install a release zip, or run <code>composer install</code>.</p></div>';
		}
	);
	return;
}

require_once SITE_AGENT_DIR . 'vendor/autoload_packages.php';

foreach ( glob( SITE_AGENT_DIR . 'includes/*.php' ) as $site_agent_file ) {
	require_once $site_agent_file;
}
foreach ( glob( SITE_AGENT_DIR . 'includes/*/*.php' ) as $site_agent_file ) {
	require_once $site_agent_file;
}
unset( $site_agent_file );

register_activation_hook( __FILE__, array( 'Site_Agent_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Site_Agent_Activator', 'deactivate' ) );

Site_Agent::instance()->boot();
