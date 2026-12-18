<?php
/**
 * The home page hero banner of the club-hockey theme ([ch_hero]).
 *
 * Its words, background and buttons are post meta on the theme's `ch_hero`
 * post type, not page content, so page tools never see them. This adapter
 * reads and writes those fields for the hero tools. It does nothing on sites
 * without that post type.
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_Hero {

	const FIELDS = array(
		'tag'          => array( 'meta' => '_ch_hero_tag',       'label' => 'small line above the title', 'kind' => 'text',     'max' => 80 ),
		'title'        => array( 'meta' => '_ch_hero_title',     'label' => 'title line 1',               'kind' => 'text',     'max' => 40 ),
		'title_2'      => array( 'meta' => '_ch_hero_title_2',   'label' => 'title line 2',               'kind' => 'text',     'max' => 40 ),
		'tagline'      => array( 'meta' => '_ch_hero_tagline',   'label' => 'tagline',                    'kind' => 'textarea', 'max' => 300 ),
		'background'   => array( 'meta' => '_ch_hero_bg_image',  'label' => 'background image',           'kind' => 'image' ),
		'button_text'  => array( 'meta' => '_ch_hero_btn_text',  'label' => 'main button text',           'kind' => 'text',     'max' => 40 ),
		'button_link'  => array( 'meta' => '_ch_hero_btn_url',   'label' => 'main button link',           'kind' => 'url' ),
		'button2_text' => array( 'meta' => '_ch_hero_btn2_text', 'label' => 'second button text',         'kind' => 'text',     'max' => 40 ),
		'button2_link' => array( 'meta' => '_ch_hero_btn2_url',  'label' => 'second button link',         'kind' => 'url' ),
	);

	public static function available(): bool {
		return post_type_exists( 'ch_hero' );
	}

	public static function init(): void {
		add_filter( 'site_agent_shortcode_owners', array( __CLASS__, 'owner' ) );
	}

	/** [ch_hero] is content owned by the hero tools: page tools refuse it and point here. */
	public static function owner( $owners ): array {
		$owners = (array) $owners;
		if ( self::available() ) {
			$owners[] = array(
				'prefix'    => 'ch_hero',
				'owner'     => 'theme',
				'label'     => 'Home hero banner',
				'edit_with' => array( 'site-agent/get-hero', 'site-agent/update-hero' ),
			);
		}
		return $owners;
	}

	/** The banner showing today: the theme's own picker when present. */
	public static function active(): ?WP_Post {
		if ( function_exists( 'ch_get_active_hero' ) ) {
			$hero = ch_get_active_hero();
			return $hero instanceof WP_Post ? $hero : null;
		}
		$today = current_time( 'Y-m-d' );
		$found = get_posts(
			array(
				'post_type'   => 'ch_hero',
				'numberposts' => 1,
				'meta_query'  => array(
					array( 'key' => '_ch_hero_start_date', 'value' => $today, 'compare' => '<=', 'type' => 'DATE' ),
					array( 'key' => '_ch_hero_end_date', 'value' => $today, 'compare' => '>=', 'type' => 'DATE' ),
				),
			)
		);
		if ( ! $found ) {
			$found = get_posts( array( 'post_type' => 'ch_hero', 'numberposts' => 1, 'meta_key' => '_ch_hero_is_default', 'meta_value' => '1' ) );
		}
		return $found[0] ?? null;
	}

	/**
	 * A banner by id, or the active one for 0.
	 *
	 * @return WP_Post|WP_Error
	 */
	public static function get( int $id ) {
		$post = $id ? get_post( $id ) : self::active();
		if ( ! $post || 'ch_hero' !== $post->post_type || 'publish' !== $post->post_status ) {
			return new WP_Error( 'site_agent_not_found', 'No home banner was found. An administrator can add one under Hero Banners.' );
		}
		return $post;
	}

	/** Stored values, keyed by field. */
	public static function values( int $id ): array {
		$out = array();
		foreach ( self::FIELDS as $key => $f ) {
			$out[ $key ] = (string) get_post_meta( $id, $f['meta'], true );
		}
		return $out;
	}

	public static function version( int $id ): string {
		return substr( md5( (string) wp_json_encode( self::values( $id ) ) ), 0, 12 );
	}

	/** What visitors see for a stored value: mirrors ch_hero_shortcode()'s fallbacks. '' = hidden. */
	public static function shown( string $key, string $value ): string {
		if ( '' !== $value ) {
			return $value;
		}
		$cfg = static fn( string $k, string $d = '' ): string => function_exists( 'ch_config' ) ? (string) ch_config( $k, $d ) : $d;
		switch ( $key ) {
			case 'title':
				return $cfg( 'org_name' );
			case 'button_text':
				return 'View Schedule';
			case 'button_link':
				return $cfg( 'schedule_slug', '/schedule/' );
			case 'tag':
				return implode( ' · ', array_filter( array( $cfg( 'conference' ), $cfg( 'league' ) ) ) );
			default:
				return '';
		}
	}

	/** Published posts whose content shows the banner. */
	public static function pages_using(): array {
		global $wpdb;
		$ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_content LIKE '%[ch\\_hero%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map( 'intval', (array) $ids );
	}

	public static function read( WP_Post $hero ): array {
		$fields = array();
		foreach ( self::values( $hero->ID ) as $key => $value ) {
			$fields[ $key ] = array(
				'label' => self::FIELDS[ $key ]['label'],
				'value' => $value,
				'shown' => self::shown( $key, $value ),
			);
		}
		$active = self::active();
		return array(
			'hero_id'      => $hero->ID,
			'name'         => get_the_title( $hero ),
			'active'       => $active && $active->ID === $hero->ID,
			'shown_on'     => array_map(
				static fn( $id ) => array( 'post_id' => $id, 'title' => get_the_title( $id ), 'url' => get_permalink( $id ) ),
				self::pages_using()
			),
			'hero_version' => self::version( $hero->ID ),
			'fields'       => $fields,
		);
	}

	/** All banners (scheduled ones replace the default for their dates). */
	public static function banners(): array {
		$active = self::active();
		return array_map(
			static fn( $p ) => array(
				'hero_id' => $p->ID,
				'name'    => get_the_title( $p ),
				'default' => '1' === get_post_meta( $p->ID, '_ch_hero_is_default', true ),
				'starts'  => get_post_meta( $p->ID, '_ch_hero_start_date', true ) ?: null,
				'ends'    => get_post_meta( $p->ID, '_ch_hero_end_date', true ) ?: null,
				'active'  => $active && $active->ID === $p->ID,
			),
			get_posts( array( 'post_type' => 'ch_hero', 'numberposts' => 20, 'post_status' => 'publish' ) )
		);
	}

	/**
	 * Sanitized value for a field. $risk collects reasons to ask the user first.
	 *
	 * @throws Site_Agent_Refusal
	 */
	public static function clean( string $key, $value, array &$risk ): string {
		$f = self::FIELDS[ $key ] ?? null;
		if ( ! $f ) {
			throw new Site_Agent_Refusal( "\"$key\" is not a banner field. Fields: " . implode( ', ', array_keys( self::FIELDS ) ) . '.' );
		}
		if ( ! is_scalar( $value ) ) {
			throw new Site_Agent_Refusal( sprintf( 'Pass the %s as text.', $f['label'] ) );
		}
		$value = (string) $value;
		switch ( $f['kind'] ) {
			case 'url':
				$url = trim( $value );
				if ( '' === $url ) {
					return '';
				}
				if ( '#' !== $url && ! preg_match( '#^(https?://|/|mailto:|tel:)#i', $url ) ) {
					throw new Site_Agent_Refusal( 'Links must start with https://, /, mailto: or tel:.' );
				}
				if ( ! Site_Agent_Trust::is_trusted_url( $url ) ) {
					$risk[] = 'links to an outside website (' . wp_parse_url( $url, PHP_URL_HOST ) . ')';
				}
				return esc_url_raw( $url, array( 'http', 'https', 'mailto', 'tel' ) );
			case 'image':
				if ( ! Site_Agent_Content::is_site_url( $value ) ) {
					throw new Site_Agent_Refusal( 'Images must be uploaded to this site first: pass an image object (upload_token from site-agent-request-image-upload, or url/base64).' );
				}
				return esc_url_raw( $value );
			default:
				$text = 'textarea' === $f['kind'] ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
				if ( mb_strlen( $text ) > $f['max'] ) {
					throw new Site_Agent_Refusal( sprintf( 'The %s can be at most %d characters.', $f['label'], $f['max'] ) );
				}
				return $text;
		}
	}

	public static function write( int $id, array $values ): void {
		foreach ( $values as $key => $value ) {
			if ( isset( self::FIELDS[ $key ] ) ) {
				update_post_meta( $id, self::FIELDS[ $key ]['meta'], wp_slash( (string) $value ) );
			}
		}
		clean_post_cache( $id );
		foreach ( self::pages_using() as $page_id ) {
			$page = get_post( $page_id );
			if ( $page ) {
				Site_Agent_Content::purge_caches( $page ); // Divi static CSS + LiteSpeed.
			}
		}
	}
}
