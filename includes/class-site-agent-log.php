<?php
/**
 * Audit log of every change an agent makes, with undo.
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_Log {

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'site_agent_log';
	}

	/**
	 * Records a successful write. $result is the ability's result array:
	 * { summary, undo: {ability, input}, team_id?, object_ref?, scope?, after? }.
	 */
	public static function record( string $ability, array $input, array $result ): int {
		global $wpdb;
		unset( $input['dry_run'] );
		$wpdb->insert(
			self::table(),
			array(
				'user_id'    => get_current_user_id(),
				'client_id'  => Site_Agent_Auth::current_client_id(),
				'ability'    => $ability,
				'team_id'    => isset( $result['team_id'] ) ? (int) $result['team_id'] : null,
				'object_ref' => substr( (string) ( $result['object_ref'] ?? '' ), 0, 191 ),
				'summary'    => (string) ( $result['summary'] ?? '' ),
				'input_json' => wp_json_encode( self::redact( $input ) ),
				'undo_json'  => isset( $result['undo'] ) ? wp_json_encode( $result['undo'] ) : null,
				'after_json' => isset( $result['after'] ) ? wp_json_encode( $result['after'] ) : null,
				'scope'      => in_array( $result['scope'] ?? '', array( 'page', 'global', 'data', 'display' ), true ) ? $result['scope'] : 'data',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/** Keeps big blobs (base64 images) out of the log. */
	private static function redact( array $input ): array {
		array_walk_recursive(
			$input,
			static function ( &$value, $key ) {
				if ( is_string( $value ) && ( 'base64' === $key || strlen( $value ) > 4000 ) ) {
					$value = '[' . strlen( $value ) . ' bytes omitted]';
				}
			}
		);
		return $input;
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A );
		return $row ?: null;
	}

	/** Recent entries; limited to one user unless $user_id is null. */
	public static function recent( ?int $user_id, int $limit = 20, int $offset = 0 ): array {
		global $wpdb;
		$table = self::table();
		if ( null === $user_id ) {
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset ), ARRAY_A );
		}
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE user_id = %d ORDER BY id DESC LIMIT %d OFFSET %d", $user_id, $limit, $offset ), ARRAY_A );
	}

	public static function count_all(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() );
	}

	public static function latest_created_at(): ?string {
		global $wpdb;
		return $wpdb->get_var( 'SELECT MAX(created_at) FROM ' . self::table() );
	}

	/**
	 * Reverts one logged change. The ability named in the undo payload runs
	 * with the current user's permissions and refuses (conflict) when the
	 * value was changed again after this entry.
	 *
	 * @return array|WP_Error
	 */
	public static function undo( int $log_id ) {
		$row = self::get( $log_id );
		if ( ! $row ) {
			return new WP_Error( 'site_agent_not_found', 'That change was not found in the activity log.' );
		}
		$user_id = get_current_user_id();
		if ( (int) $row['user_id'] !== $user_id && ! current_user_can( 'site_agent_manage' ) ) {
			return new WP_Error( 'site_agent_forbidden', 'Only the person who made this change, or an administrator, can undo it.' );
		}
		if ( $row['reverted_at'] ) {
			return new WP_Error( 'site_agent_already_reverted', 'This change was already undone.' );
		}
		$undo = json_decode( (string) $row['undo_json'], true );
		if ( empty( $undo['ability'] ) || ! isset( $undo['input'] ) || ! is_array( $undo['input'] ) ) {
			return new WP_Error( 'site_agent_no_undo', 'This change cannot be undone automatically.' );
		}
		$ability = wp_get_ability( $undo['ability'] );
		if ( ! $ability ) {
			return new WP_Error( 'site_agent_no_undo', 'The tool needed to undo this change is not available (is the plugin active?).' );
		}

		$result = $ability->execute( $undo['input'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$summary          = 'Undid: ' . $row['summary'];
		$result['summary'] = $summary;
		$new_id            = is_array( $result ) && ! empty( $result['undo'] ) ? self::record( $undo['ability'], $undo['input'], $result ) : 0;

		global $wpdb;
		$wpdb->update(
			self::table(),
			array(
				'reverted_at'        => current_time( 'mysql', true ),
				'reverted_by_log_id' => $new_id ?: null,
			),
			array( 'id' => $log_id )
		);

		return array(
			'ok'      => true,
			'summary' => $summary,
			'log_id'  => $new_id,
		);
	}

	/** Shape returned to agents. */
	public static function to_public( array $row ): array {
		$user = get_userdata( (int) $row['user_id'] );
		return array(
			'log_id'   => (int) $row['id'],
			'when'     => get_date_from_gmt( $row['created_at'], 'Y-m-d H:i' ),
			'who'      => $user ? $user->display_name : 'unknown',
			'summary'  => $row['summary'],
			'can_undo' => ! $row['reverted_at'] && ! empty( $row['undo_json'] ),
			'undone'   => (bool) $row['reverted_at'],
		);
	}
}
