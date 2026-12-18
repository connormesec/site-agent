<?php
/**
 * The safety layer every agent call passes through, over MCP or WP-CLI:
 * rate limits, dry-run + confirmation for risky changes, audit logging
 * and notifications.
 *
 * Contract for write abilities (any plugin):
 * - accept an optional boolean `dry_run` in the input schema; on dry run,
 *   change nothing and return { summary, diff?, requires_confirmation?, confirmation_reason? };
 * - on a real run return { ok, summary, undo: {ability, input}, team_id?, object_ref?, scope?, after?, view_url? }.
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_Policy {

	const CONFIRM_TTL        = 900;
	const WRITES_PER_HOUR    = 60;
	const REFUSALS_ALERT_AT  = 5;

	/** Calls rewritten to a dry run by the MCP pre-call hook, keyed by tool name. */
	private static array $pending = array();

	public static function is_write( WP_Ability $ability ): bool {
		$annotations = $ability->get_meta()['annotations'] ?? array();
		return true !== ( $annotations['readonly'] ?? null );
	}

	public static function supports_dry_run( WP_Ability $ability ): bool {
		$schema = $ability->get_input_schema();
		return is_array( $schema ) && isset( $schema['properties']['dry_run'] );
	}

	private static function is_our_server( $server ): bool {
		return is_object( $server ) && method_exists( $server, 'get_server_id' ) && Site_Agent::SERVER_ID === $server->get_server_id();
	}

	private static function ability_from_tool( $tool ): ?WP_Ability {
		if ( ! is_object( $tool ) || ! method_exists( $tool, 'get_observability_context' ) ) {
			return null;
		}
		$name = $tool->get_observability_context()['ability_name'] ?? '';
		return $name ? wp_get_ability( $name ) : null;
	}

	// ---------------------------------------------------------------------
	// MCP hooks
	// ---------------------------------------------------------------------

	public static function mcp_pre_tool_call( $args, $tool_name, $tool, $server ) {
		if ( ! self::is_our_server( $server ) ) {
			return $args;
		}
		$ability = self::ability_from_tool( $tool );
		if ( ! $ability || ! self::is_write( $ability ) ) {
			return $args;
		}
		$args = is_array( $args ) ? $args : array();

		$limited = self::check_rate_limit( get_current_user_id() );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		if ( ! empty( $args['dry_run'] ) || ! self::supports_dry_run( $ability ) ) {
			return $args;
		}

		// Preview first; the result hook decides whether to apply it or ask the user.
		self::$pending[ $tool_name ] = $args;
		$args['dry_run']             = true;
		return $args;
	}

	public static function mcp_tool_call_result( $result, $args, $tool_name, $tool, $server ) {
		if ( ! self::is_our_server( $server ) ) {
			return $result;
		}
		$ability = self::ability_from_tool( $tool );
		if ( ! $ability || ! self::is_write( $ability ) ) {
			return $result;
		}

		if ( array_key_exists( $tool_name, self::$pending ) ) {
			$original = self::$pending[ $tool_name ];
			unset( self::$pending[ $tool_name ] );
			return self::after_preview( $ability, $original, $result );
		}

		if ( ! empty( $args['dry_run'] ) ) {
			return $result; // the agent asked for a preview itself.
		}
		return self::after_write( $ability, (array) $args, $result );
	}

	// ---------------------------------------------------------------------
	// Shared path (WP-CLI, confirm-change)
	// ---------------------------------------------------------------------

	/**
	 * Runs an ability through the same rules as an MCP call.
	 *
	 * @return mixed|WP_Error
	 */
	public static function execute( string $name, array $input, bool $skip_confirmation = false ) {
		$ability = wp_get_ability( $name );
		if ( ! $ability ) {
			return new WP_Error( 'site_agent_unknown_tool', "Unknown tool: $name" );
		}
		if ( ! in_array( strtok( $name, '/' ), Site_Agent::namespaces(), true ) ) {
			return new WP_Error( 'site_agent_not_exposed', "$name is not available to agents." );
		}
		if ( ! self::is_write( $ability ) ) {
			return self::guard( static fn() => $ability->execute( $input ) );
		}

		$limited = self::check_rate_limit( get_current_user_id() );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		if ( ! empty( $input['dry_run'] ) ) {
			return self::guard( static fn() => $ability->execute( $input ) );
		}

		if ( ! $skip_confirmation && self::supports_dry_run( $ability ) ) {
			$preview = self::guard( static fn() => $ability->execute( array_merge( $input, array( 'dry_run' => true ) ) ) );
			return self::after_preview( $ability, $input, $preview );
		}

		$result = self::guard( static fn() => $ability->execute( $input ) );
		return self::after_write( $ability, $input, $result );
	}

	/** Dry run done: apply now, or hand back a confirmation request. */
	private static function after_preview( WP_Ability $ability, array $input, $preview ) {
		if ( is_wp_error( $preview ) ) {
			self::note_refusal( $ability->get_name(), $preview );
			return $preview;
		}
		if ( is_array( $preview ) && ! empty( $preview['requires_confirmation'] ) ) {
			$token = self::store_confirmation( $ability->get_name(), $input );
			return array(
				'status'        => 'needs_confirmation',
				'reason'        => (string) ( $preview['confirmation_reason'] ?? 'This change needs the user\'s OK.' ),
				'preview'       => $preview['summary'] ?? '',
				'diff'          => $preview['diff'] ?? null,
				'preview_url'   => $preview['preview_url'] ?? null,
				'confirm_token' => $token,
				'next_step'     => 'Describe this change to the user in plain words. Only if they agree, call site-agent-confirm-change with this confirm_token. It expires in 15 minutes.',
			);
		}
		$result = self::guard( static fn() => $ability->execute( $input ) );
		return self::after_write( $ability, $input, $result );
	}

	/** Successful write: log, count, notify. */
	private static function after_write( WP_Ability $ability, array $input, $result ) {
		if ( is_wp_error( $result ) ) {
			self::note_refusal( $ability->get_name(), $result );
			return $result;
		}
		self::bump_rate( get_current_user_id() );
		if ( is_array( $result ) && ( ! empty( $result['undo'] ) || ! empty( $result['summary'] ) ) ) {
			$log_id           = Site_Agent_Log::record( $ability->get_name(), $input, $result );
			$result['log_id'] = $log_id;
			if ( ! empty( $result['undo'] ) ) {
				$result['how_to_undo'] = "Call site-agent-undo with log_id $log_id.";
			}
			unset( $result['undo'], $result['after'] );
			Site_Agent_Notifications::change_made( $log_id, $result['scope'] ?? 'data' );
		}
		return $result;
	}

	private static function guard( callable $fn ) {
		try {
			return $fn();
		} catch ( Site_Agent_Refusal $e ) {
			return new WP_Error( 'site_agent_refused', $e->getMessage() );
		} catch ( Throwable $e ) {
			error_log( 'Site Agent: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return new WP_Error( 'site_agent_failed', 'Something went wrong while making that change. Nothing was saved.' );
		}
	}

	// ---------------------------------------------------------------------
	// Confirmation tokens
	// ---------------------------------------------------------------------

	private static function store_confirmation( string $ability, array $input ): string {
		unset( $input['dry_run'] );
		$token = wp_generate_password( 24, false, false );
		set_transient(
			'site_agent_confirm_' . $token,
			array(
				'user_id' => get_current_user_id(),
				'ability' => $ability,
				'input'   => $input,
			),
			self::CONFIRM_TTL
		);
		return $token;
	}

	/** Called by site-agent/confirm-change. */
	public static function confirm( string $token ) {
		$key  = 'site_agent_confirm_' . preg_replace( '/[^A-Za-z0-9]/', '', $token );
		$data = get_transient( $key );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'site_agent_confirm_expired', 'That confirmation has expired or was already used. Make the request again.' );
		}
		if ( (int) $data['user_id'] !== get_current_user_id() ) {
			return new WP_Error( 'site_agent_forbidden', 'That confirmation belongs to someone else.' );
		}
		delete_transient( $key ); // single use.
		return self::execute( $data['ability'], $data['input'], true );
	}

	// ---------------------------------------------------------------------
	// Rate limits and refusals
	// ---------------------------------------------------------------------

	private static function rate_key( int $user_id ): string {
		return 'site_agent_rl_' . $user_id . '_' . gmdate( 'YmdH' );
	}

	public static function check_rate_limit( int $user_id ) {
		$max = (int) apply_filters( 'site_agent_writes_per_hour', self::WRITES_PER_HOUR, $user_id );
		if ( (int) get_transient( self::rate_key( $user_id ) ) >= $max ) {
			return new WP_Error( 'site_agent_rate_limited', "You've made a lot of changes this hour. Please wait a bit and try again, or ask the site administrator." );
		}
		return true;
	}

	private static function bump_rate( int $user_id ): void {
		$key = self::rate_key( $user_id );
		set_transient( $key, (int) get_transient( $key ) + 1, HOUR_IN_SECONDS );
	}

	private static function note_refusal( string $ability, WP_Error $error ): void {
		$user_id = get_current_user_id();
		$key     = 'site_agent_refusals_' . $user_id . '_' . gmdate( 'YmdH' );
		$count   = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, HOUR_IN_SECONDS );
		if ( self::REFUSALS_ALERT_AT === $count ) {
			Site_Agent_Notifications::many_refusals( $user_id, $ability, $error->get_error_message() );
		}
	}
}

/** Thrown by abilities and adapters to refuse with a message meant for the user. */
class Site_Agent_Refusal extends RuntimeException {}
