<?php
/**
 * Admin screens: settings, connections and activity (with Undo).
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_Admin {

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_site_agent_save', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_site_agent_revoke', array( __CLASS__, 'revoke' ) );
		add_action( 'admin_post_site_agent_undo', array( __CLASS__, 'undo' ) );
	}

	public static function menu(): void {
		add_menu_page( 'Site Agent', 'Site Agent', 'site_agent_manage', 'site-agent', array( __CLASS__, 'settings_page' ), 'dashicons-format-chat', 81 );
		add_submenu_page( 'site-agent', 'Site Agent settings', 'Settings', 'site_agent_manage', 'site-agent', array( __CLASS__, 'settings_page' ) );
		add_submenu_page( 'site-agent', 'Agent activity', 'Activity', 'site_agent_manage', 'site-agent-activity', array( __CLASS__, 'activity_page' ) );
	}

	private static function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg = isset( $_GET['site_agent_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['site_agent_msg'] ) ) : '';
		if ( $msg ) {
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
	}

	private static function back( string $page, string $msg ): void {
		wp_safe_redirect( add_query_arg( array( 'page' => $page, 'site_agent_msg' => rawurlencode( $msg ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function settings_page(): void {
		$enabled  = Site_Agent::enabled();
		$https_ok = Site_Agent_OAuth::transport_ok();
		$pages    = get_pages( array( 'post_status' => 'publish' ) );
		$selected = array_map( 'intval', (array) get_option( 'site_agent_editable_pages', array() ) );
		$agents   = get_users( array( 'capability' => 'edit_others_posts', 'fields' => array( 'ID', 'display_name', 'user_login' ) ) );
		$conns    = Site_Agent_OAuth::connections();
		?>
		<div class="wrap">
			<h1>Site Agent</h1>
			<?php self::notice(); ?>
			<p>Lets team staff update this site by talking to their AI assistant (Claude, ChatGPT…). They can only do what the tools allow, every change is logged here, and every change can be undone.</p>

			<?php if ( ! $https_ok ) : ?>
				<div class="notice notice-warning inline"><p>This site is not using HTTPS. AI apps will only connect to HTTPS sites.</p></div>
			<?php endif; ?>

			<h2>Connect an AI assistant</h2>
			<p>Address to paste into the AI app: <code style="font-size:14px"><?php echo esc_html( Site_Agent_OAuth::mcp_url() ); ?></code></p>
			<ol>
				<li><strong>Claude</strong> (web, desktop or phone): Settings → Connectors → Add custom connector → paste the address → Connect → log in → Allow.</li>
				<li><strong>ChatGPT</strong>: Settings → Connectors (developer mode) → Create → paste the address → OAuth → log in → Allow.</li>
				<li><strong>Claude Code</strong>: <code>claude mcp add --transport http <?php echo esc_html( sanitize_title( get_bloginfo( 'name' ) ) ); ?> <?php echo esc_html( Site_Agent_OAuth::mcp_url() ); ?></code></li>
			</ol>
			<p>Each person signs in with their own WordPress account. <strong>Editors</strong> and <strong>Administrators</strong> can connect (Users → Add New to add someone).</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'site_agent_save' ); ?>
				<input type="hidden" name="action" value="site_agent_save">
				<table class="form-table" role="presentation">
					<tr><th>Agent access</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked( $enabled ); ?>> On</label><p class="description">Off by default. When off, nothing can connect.</p></td></tr>
					<tr><th>Pages agents may edit</th><td>
						<div style="max-height:220px;overflow:auto;border:1px solid #ddd;padding:8px;background:#fff">
						<?php foreach ( $pages as $p ) : ?>
							<label style="display:block"><input type="checkbox" name="pages[]" value="<?php echo (int) $p->ID; ?>" <?php checked( in_array( $p->ID, $selected, true ) ); ?>> <?php echo esc_html( $p->post_title ); ?></label>
						<?php endforeach; ?>
						</div>
						<p class="description">None ticked = all pages.</p>
					</td></tr>
					<tr><th>Trusted link domains</th><td><textarea name="trusted" rows="4" cols="50" placeholder="example.com"><?php echo esc_textarea( (string) get_option( 'site_agent_trusted_domains', '' ) ); ?></textarea><p class="description">One per line. Links to other sites need the user's confirmation. League, ticketing and social sites are already trusted.</p></td></tr>
					<tr><th>Email me about changes</th><td><label><input type="checkbox" name="notify" value="1" <?php checked( get_option( 'site_agent_notify', true ) ); ?>> Hourly summary, plus right away for site-wide changes</label><br><input type="email" name="notify_email" class="regular-text" value="<?php echo esc_attr( Site_Agent_Notifications::recipient() ); ?>"></td></tr>
					<tr><th>Developer access</th><td><label><input type="checkbox" name="app_passwords" value="1" <?php checked( get_option( 'site_agent_allow_app_passwords', false ) ); ?>> Allow application passwords (for Claude Code and testing tools)</label></td></tr>
					<tr><th>Updates</th><td><label><input type="checkbox" name="auto_update" value="1" <?php checked( get_option( 'site_agent_auto_update', true ) ); ?>> Install Site Agent updates automatically</label></td></tr>
				</table>
				<?php submit_button( 'Save settings' ); ?>
			</form>

			<h2>People with agent access</h2>
			<ul>
				<?php foreach ( $agents as $u ) : ?>
					<li><a href="<?php echo esc_url( get_edit_user_link( $u->ID ) ); ?>"><?php echo esc_html( $u->display_name ); ?></a></li>
				<?php endforeach; ?>
			</ul>

			<h2>Connected assistants</h2>
			<?php if ( ! $conns ) : ?>
				<p>None yet.</p>
			<?php else : ?>
				<table class="widefat striped"><thead><tr><th>Person</th><th>App</th><th>Connected</th><th>Last used</th><th></th></tr></thead><tbody>
				<?php foreach ( $conns as $c ) : ?>
					<?php $u = get_userdata( (int) $c['user_id'] ); ?>
					<tr>
						<td><?php echo esc_html( $u ? $u->display_name : '#' . $c['user_id'] ); ?></td>
						<td><?php echo esc_html( $c['client_name'] ?: $c['client_id'] ); ?></td>
						<td><?php echo esc_html( get_date_from_gmt( $c['connected_at'], 'M j, Y' ) ); ?></td>
						<td><?php echo esc_html( $c['last_used_at'] ? get_date_from_gmt( $c['last_used_at'], 'M j, g:ia' ) : '—' ); ?></td>
						<td><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'site_agent_revoke' ); ?><input type="hidden" name="action" value="site_agent_revoke"><input type="hidden" name="family" value="<?php echo esc_attr( $c['family_id'] ); ?>"><button class="button">Disconnect</button></form></td>
					</tr>
				<?php endforeach; ?>
				</tbody></table>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function save_settings(): void {
		if ( ! current_user_can( 'site_agent_manage' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'site_agent_save' );
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		update_option( 'site_agent_enabled', ! empty( $_POST['enabled'] ) );
		update_option( 'site_agent_editable_pages', array_map( 'intval', (array) ( $_POST['pages'] ?? array() ) ) );
		$domains = array_filter( array_map( static fn( $d ) => preg_replace( '#^https?://|/.*$#', '', strtolower( trim( $d ) ) ), explode( "\n", wp_unslash( (string) ( $_POST['trusted'] ?? '' ) ) ) ) );
		update_option( 'site_agent_trusted_domains', implode( "\n", array_map( 'sanitize_text_field', $domains ) ) );
		update_option( 'site_agent_notify', ! empty( $_POST['notify'] ) );
		update_option( 'site_agent_notify_email', sanitize_email( wp_unslash( (string) ( $_POST['notify_email'] ?? '' ) ) ) );
		update_option( 'site_agent_allow_app_passwords', ! empty( $_POST['app_passwords'] ) );
		update_option( 'site_agent_auto_update', ! empty( $_POST['auto_update'] ) );
		// phpcs:enable
		Site_Agent_OAuth::add_rewrite_rules();
		flush_rewrite_rules();
		self::back( 'site-agent', 'Settings saved.' );
	}

	public static function revoke(): void {
		if ( ! current_user_can( 'site_agent_manage' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'site_agent_revoke' );
		Site_Agent_OAuth::revoke_family( sanitize_text_field( wp_unslash( (string) ( $_POST['family'] ?? '' ) ) ) );
		self::back( 'site-agent', 'Disconnected.' );
	}

	public static function activity_page(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged = max( 1, (int) ( $_GET['paged'] ?? 1 ) );
		$rows  = Site_Agent_Log::recent( null, 50, ( $paged - 1 ) * 50 );
		$total = Site_Agent_Log::count_all();
		?>
		<div class="wrap">
			<h1>Agent activity</h1>
			<?php self::notice(); ?>
			<table class="widefat striped">
				<thead><tr><th>When</th><th>Who</th><th>App</th><th>Change</th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="5">No changes yet.</td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $r ) : ?>
					<?php $u = get_userdata( (int) $r['user_id'] ); ?>
					<tr>
						<td><?php echo esc_html( get_date_from_gmt( $r['created_at'], 'M j, g:ia' ) ); ?></td>
						<td><?php echo esc_html( $u ? $u->display_name : '#' . $r['user_id'] ); ?></td>
						<td><?php echo esc_html( $r['client_id'] ); ?></td>
						<td><?php echo esc_html( $r['summary'] ); ?><?php echo 'global' === $r['scope'] ? ' <span class="dashicons dashicons-admin-site" title="Site-wide"></span>' : ''; ?></td>
						<td>
							<?php if ( $r['reverted_at'] ) : ?>
								<em>Undone</em>
							<?php elseif ( $r['undo_json'] ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'site_agent_undo_' . $r['id'] ); ?><input type="hidden" name="action" value="site_agent_undo"><input type="hidden" name="log_id" value="<?php echo (int) $r['id']; ?>"><button class="button">Undo</button></form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'total'   => (int) ceil( $total / 50 ),
						'current' => $paged,
					)
				) ?? ''
			);
			?>
		</div>
		<?php
	}

	public static function undo(): void {
		$id = (int) ( $_POST['log_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked next line.
		check_admin_referer( 'site_agent_undo_' . $id );
		if ( ! current_user_can( 'site_agent_manage' ) ) {
			wp_die( 'Not allowed.' );
		}
		$result = Site_Agent_Log::undo( $id );
		self::back( 'site-agent-activity', is_wp_error( $result ) ? $result->get_error_message() : $result['summary'] );
	}
}
