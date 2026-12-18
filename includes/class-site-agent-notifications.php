<?php
/**
 * Tells the site administrator what agents changed: an hourly digest,
 * plus instant mail for site-wide changes and repeated refusals.
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_Notifications {

	const LAST_DIGEST_OPTION = 'site_agent_last_digest_id';

	public static function init(): void {
		add_action( 'site_agent_send_digest', array( __CLASS__, 'send_digest' ) );
	}

	public static function recipient(): string {
		return (string) get_option( 'site_agent_notify_email', get_option( 'admin_email' ) );
	}

	public static function change_made( int $log_id, string $scope ): void {
		if ( ! get_option( 'site_agent_notify', true ) ) {
			return;
		}
		if ( 'global' === $scope ) {
			$row = Site_Agent_Log::get( $log_id );
			if ( $row ) {
				self::mail(
					'Site-wide change made by AI agent',
					self::line( $row ) . "\n\nThis part appears on every page.\n\n" . self::footer()
				);
			}
		}
		if ( ! wp_next_scheduled( 'site_agent_send_digest' ) ) {
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'site_agent_send_digest' );
		}
	}

	public static function many_refusals( int $user_id, string $ability, string $message ): void {
		$user = get_userdata( $user_id );
		self::mail(
			'AI agent keeps getting refused',
			sprintf(
				"%s's agent was refused %d times in the last hour.\nLast attempt: %s\nReason: %s\n\nThis is usually harmless (asking for something outside their access), but check it if it keeps happening.\n\n%s",
				$user ? $user->display_name : "User #$user_id",
				Site_Agent_Policy::REFUSALS_ALERT_AT,
				$ability,
				$message,
				self::footer()
			)
		);
	}

	public static function send_digest(): void {
		global $wpdb;
		$last  = (int) get_option( self::LAST_DIGEST_OPTION, 0 );
		$table = Site_Agent_Log::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE id > %d ORDER BY id ASC LIMIT 200", $last ), ARRAY_A );
		if ( ! $rows ) {
			return;
		}
		$lines = array_map( array( __CLASS__, 'line' ), $rows );
		self::mail(
			sprintf( '%d change%s made by AI agents', count( $rows ), 1 === count( $rows ) ? '' : 's' ),
			implode( "\n", $lines ) . "\n\n" . self::footer()
		);
		update_option( self::LAST_DIGEST_OPTION, (int) end( $rows )['id'], false );
	}

	private static function line( array $row ): string {
		$user = get_userdata( (int) $row['user_id'] );
		return sprintf(
			'- %s  %s: %s',
			get_date_from_gmt( $row['created_at'], 'M j g:ia' ),
			$user ? $user->display_name : 'unknown',
			$row['summary']
		);
	}

	private static function footer(): string {
		return 'Review or undo changes: ' . admin_url( 'admin.php?page=site-agent-activity' );
	}

	private static function mail( string $subject, string $body ): void {
		wp_mail( self::recipient(), '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] ' . $subject, $body );
	}
}
