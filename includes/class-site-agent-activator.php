<?php
/**
 * Capabilities, the one-time role migration, and tables.
 *
 * Agent access comes from editing rights (see Site_Agent_Scope::grant_agent_cap),
 * so there is no agent role any more.
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_Activator {

	const DB_VERSION        = '3';
	const DB_VERSION_OPTION = 'site_agent_db_version';
	const LEGACY_ROLE       = 'site_agent'; // the former "Site Agent (AI editing)" role.

	public static function activate(): void {
		self::install_roles();
		self::install_tables();
		Site_Agent_OAuth::add_rewrite_rules();
		flush_rewrite_rules();
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'site_agent_send_digest' );
		flush_rewrite_rules();
	}

	public static function install_roles(): void {
		// Former "Site Agent (AI editing)" accounts become Editors (keeping any other role they have).
		if ( get_role( self::LEGACY_ROLE ) ) {
			foreach ( get_users( array( 'role' => self::LEGACY_ROLE ) ) as $user ) {
				$user->remove_role( self::LEGACY_ROLE );
				if ( ! user_can( $user, 'edit_others_posts' ) ) {
					$user->add_role( 'editor' );
				}
			}
			remove_role( self::LEGACY_ROLE );
		}
		delete_metadata( 'user', 0, 'site_agent_team_ids', '', true ); // team limits no longer exist.

		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( 'site_agent_manage' ); // settings and activity screens stay admin-only.
		}
	}

	/** Runs on every load; cheap when up to date. */
	public static function maybe_upgrade(): void {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::install_roles();
			self::install_tables();
		}
	}

	public static function install_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$log     = $wpdb->prefix . 'site_agent_log';
		$tokens  = $wpdb->prefix . 'site_agent_tokens';
		$clients = $wpdb->prefix . 'site_agent_clients';

		dbDelta(
			"CREATE TABLE $log (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL,
				client_id VARCHAR(64) DEFAULT '' NOT NULL,
				ability VARCHAR(191) NOT NULL,
				team_id INT DEFAULT NULL,
				object_ref VARCHAR(191) DEFAULT '' NOT NULL,
				summary TEXT,
				input_json LONGTEXT,
				undo_json LONGTEXT,
				after_json LONGTEXT,
				scope VARCHAR(16) DEFAULT 'page' NOT NULL,
				created_at DATETIME NOT NULL,
				reverted_at DATETIME DEFAULT NULL,
				reverted_by_log_id BIGINT UNSIGNED DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY user_id (user_id),
				KEY created_at (created_at)
			) $charset;"
		);

		dbDelta(
			"CREATE TABLE $clients (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				client_id VARCHAR(64) NOT NULL,
				client_name VARCHAR(191) DEFAULT '' NOT NULL,
				redirect_uris TEXT NOT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY client_id (client_id)
			) $charset;"
		);

		dbDelta(
			"CREATE TABLE $tokens (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				token_hash CHAR(64) NOT NULL,
				token_type VARCHAR(16) NOT NULL,
				user_id BIGINT UNSIGNED NOT NULL,
				client_id VARCHAR(64) NOT NULL,
				family_id CHAR(32) NOT NULL,
				expires_at DATETIME NOT NULL,
				revoked_at DATETIME DEFAULT NULL,
				created_at DATETIME NOT NULL,
				last_used_at DATETIME DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY token_hash (token_hash),
				KEY user_id (user_id),
				KEY family_id (family_id)
			) $charset;"
		);

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}
}
