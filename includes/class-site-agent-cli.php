<?php
/**
 * WP-CLI commands for testing and support.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_CLI_Command' ) ) {
	return;
}

/**
 * Run and inspect Site Agent tools from the command line.
 */
class Site_Agent_CLI extends WP_CLI_Command {

	/**
	 * Calls a tool exactly as an agent would (same permissions, confirmation, logging).
	 *
	 * ## OPTIONS
	 *
	 * <ability>
	 * : Ability name, e.g. puck-press/find-player
	 *
	 * [--input=<json>]
	 * : JSON input. Default {}.
	 *
	 * ## EXAMPLES
	 *
	 *     wp site-agent call site-agent/find-content --input='{"query":"coach"}' --user=admin
	 *
	 * @when after_wp_load
	 */
	public function call( $args, $assoc ) {
		if ( ! get_current_user_id() ) {
			WP_CLI::error( 'Pass --user=<login> so the call runs as someone.' );
		}
		$input = json_decode( $assoc['input'] ?? '{}', true );
		if ( ! is_array( $input ) ) {
			WP_CLI::error( '--input must be a JSON object.' );
		}
		$result = Site_Agent_Policy::execute( $args[0], $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_code() . ': ' . $result->get_error_message() );
		}
		WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Lists the tools an agent would see.
	 *
	 * @subcommand tools
	 * @when after_wp_load
	 */
	public function tools() {
		$rows = array();
		foreach ( Site_Agent::exposed_ability_names() as $name ) {
			$ability = wp_get_ability( $name );
			$rows[]  = array(
				'tool'  => $name,
				'write' => Site_Agent_Policy::is_write( $ability ) ? 'yes' : '',
				'label' => $ability->get_label(),
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'tool', 'write', 'label' ) );
	}

	/**
	 * Shows the activity log.
	 *
	 * [--limit=<n>]
	 * : Rows. Default 20.
	 *
	 * @when after_wp_load
	 */
	public function log( $args, $assoc ) {
		$rows = array_map( array( 'Site_Agent_Log', 'to_public' ), Site_Agent_Log::recent( null, (int) ( $assoc['limit'] ?? 20 ) ) );
		WP_CLI\Utils\format_items( 'table', $rows, array( 'log_id', 'when', 'who', 'summary', 'can_undo', 'undone' ) );
	}

	/**
	 * Undoes a logged change.
	 *
	 * <log_id>
	 * : The log id.
	 *
	 * @when after_wp_load
	 */
	public function undo( $args ) {
		$result = Site_Agent_Log::undo( (int) $args[0] );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::success( $result['summary'] );
	}

	/**
	 * Runs the site health check.
	 *
	 * @when after_wp_load
	 */
	public function audit() {
		$result = Site_Agent_Policy::execute( 'site-agent/audit-site', array() );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		foreach ( $result['issues'] as $issue ) {
			WP_CLI::line( sprintf( '[%s] %s', $issue['severity'], $issue['message'] ) );
		}
		WP_CLI::success( count( $result['issues'] ) . ' issue(s).' );
	}

	/**
	 * Turns the agent endpoint on or off.
	 *
	 * <state>
	 * : on|off
	 *
	 * @when after_wp_load
	 */
	public function enable( $args ) {
		update_option( 'site_agent_enabled', 'on' === $args[0] );
		Site_Agent_OAuth::add_rewrite_rules();
		flush_rewrite_rules();
		WP_CLI::success( 'Site Agent is ' . ( 'on' === $args[0] ? 'on' : 'off' ) . '. Endpoint: ' . Site_Agent_OAuth::mcp_url() );
	}
}
