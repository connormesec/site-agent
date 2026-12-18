<?php
/**
 * Who may use the agent, and which pages it may touch.
 *
 * Anyone who can edit other people's posts (Editors and Administrators)
 * may use the agent on every page the admin has opened to it. Team tags
 * on pages only label log entries; they do not limit anyone.
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_Scope {

	const PAGE_TEAMS_META = '_site_agent_team_ids';

	public static function init(): void {
		add_filter( 'user_has_cap', array( __CLASS__, 'grant_agent_cap' ), 10, 3 );
	}

	/** Anyone who can edit other people's posts (Editors, Admins) may use the agent. */
	public static function grant_agent_cap( array $allcaps, array $caps, array $args ): array {
		if ( in_array( 'site_agent_edit', $caps, true ) && ! empty( $allcaps['edit_others_posts'] ) ) {
			$allcaps['site_agent_edit'] = true;
		}
		return $allcaps;
	}

	/** Teams a page belongs to (empty array = site-wide page). */
	public static function page_team_ids( int $post_id ): array {
		$ids = get_post_meta( $post_id, self::PAGE_TEAMS_META, true );
		$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
		/** Plugins (Puck Press) can tag pages they generated for a team. */
		$ids = (array) apply_filters( 'site_agent_page_team_ids', $ids, $post_id );
		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/** Pages the agent may edit at all, by admin setting. Empty selection = all pages. */
	public static function page_is_editable( int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, self::editable_post_types(), true ) ) {
			return false;
		}
		if ( 'page' === $post->post_type || 'post' === $post->post_type ) {
			if ( ! in_array( $post->post_status, array( 'publish', 'draft', 'private', 'future' ), true ) ) {
				return false;
			}
			$selected = (array) get_option( 'site_agent_editable_pages', array() );
			if ( array() !== $selected && ! in_array( $post_id, array_map( 'intval', $selected ), true ) ) {
				return false;
			}
		}
		return true;
	}

	/** Post types an adapter may edit: pages, posts and global layout parts. */
	public static function editable_post_types(): array {
		return (array) apply_filters(
			'site_agent_editable_post_types',
			array( 'page', 'post', 'et_header_layout', 'et_body_layout', 'et_footer_layout', 'et_pb_layout', 'wp_template_part', 'wp_block' )
		);
	}

	/** Layout types that render on many pages. */
	public static function is_global_post( WP_Post $post ): bool {
		return in_array( $post->post_type, array( 'et_header_layout', 'et_body_layout', 'et_footer_layout', 'et_pb_layout', 'wp_template_part', 'wp_block' ), true );
	}

	/**
	 * May this user edit this page/layout? Returns true or a WP_Error that explains why not.
	 *
	 * @return true|WP_Error
	 */
	public static function check_post( int $user_id, int $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'site_agent_not_found', 'That page does not exist.' );
		}
		if ( ! user_can( $user_id, 'site_agent_edit' ) ) {
			return new WP_Error( 'site_agent_forbidden', 'This account is not allowed to use the site agent.' );
		}
		if ( ! self::page_is_editable( $post_id ) ) {
			return new WP_Error( 'site_agent_page_locked', sprintf( '"%s" is not open to agent editing. The site administrator can allow it in Site Agent settings.', get_the_title( $post ) ) );
		}
		return true;
	}

	/** [team_id => label] from plugins that know about teams. */
	public static function team_choices(): array {
		return (array) apply_filters( 'site_agent_team_choices', array() );
	}
}
