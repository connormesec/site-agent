<?php
/**
 * Reads and edits page content as "modules" and "items".
 *
 * One engine covers Divi 5 (divi/* blocks with JSON attributes), Gutenberg
 * core blocks, custom blocks and classic HTML, because they all serialize
 * as blocks. Content owned by other plugins (e.g. Puck Press [pp-*]
 * shortcodes) is reported but locked.
 *
 * Ids:
 *   module  "3.0.0.1"                 block path (indexes into the block tree)
 *   field   "3.0.0.1#button.text"     a module setting
 *   item    "3.0.0.1/0:img2"          image/link/text inside HTML source 0 of the module
 *   card    "3.0.0.1/0:e5"            a repeated HTML element (one staff card)
 *   sc attr "3.0.0.1/0:sc1.bg"        an attribute of a non-owned shortcode
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_Content {

	/** Layout containers: never edited directly. */
	const CONTAINERS = array( 'divi/placeholder', 'divi/section', 'divi/row', 'divi/row-inner', 'divi/column', 'divi/column-inner', 'divi/group', 'core/group', 'core/columns', 'core/column', 'core/buttons' );

	/** Settings that must never be changed by an agent (form recipients, form structure, code). */
	const LOCKED_FIELDS = array(
		'divi/contact-form'  => array( 'email', 'fieldItem', 'redirectUrl', 'captcha' ),
		'divi/contact-field' => array( '*' ),
		'divi/signup'        => array( '*' ),
		'divi/login'         => array( '*' ),
		'divi/code'          => array( 'content' ), // edited item-by-item only.
		'divi/fullwidth-code' => array( 'content' ),
	);

	/** Blocks whose `content` holds HTML that may be replaced whole (sanitized). */
	const RICH_HTML_FIELDS = array( 'divi/text' => array( 'content' ), 'divi/accordion-item' => array( 'content' ), 'divi/toggle' => array( 'content' ), 'divi/tab' => array( 'content' ), 'divi/blurb' => array( 'content' ), 'divi/team-member' => array( 'content' ), 'divi/cta' => array( 'content' ) );

	/** Fields that carry HTML to scan for items. */
	const HTML_FIELDS = array( 'content' );

	// ------------------------------------------------------------------
	// Ownership (plugin-managed content)
	// ------------------------------------------------------------------

	/** [['prefix' => 'pp-', 'owner' => 'puck-press', 'label' => 'Puck Press', 'edit_with' => [...], 'group_attrs' => [...]]] */
	public static function shortcode_owners(): array {
		return (array) apply_filters( 'site_agent_shortcode_owners', array() );
	}

	/** ['club-hockey/roster' => ['owner' => 'puck-press', 'label' => ..., 'edit_with' => [...]]] */
	public static function block_owners(): array {
		return (array) apply_filters( 'site_agent_block_owners', array() );
	}

	/** Owned shortcodes inside a string: [['tag','attrs','owner','label','edit_with']]. */
	public static function owned_shortcodes( string $text ): array {
		if ( false === strpos( $text, '[' ) ) {
			return array();
		}
		$found = array();
		preg_match_all( '/\[([a-zA-Z0-9_-]+)([^\]]*)\]/', $text, $m, PREG_SET_ORDER );
		foreach ( $m as $sc ) {
			foreach ( self::shortcode_owners() as $owner ) {
				if ( 0 === strpos( $sc[1], $owner['prefix'] ) ) {
					$found[] = array(
						'shortcode' => $sc[1],
						'attrs'     => (array) shortcode_parse_atts( trim( $sc[2] ) ),
						'owner'     => $owner['owner'],
						'label'     => $owner['label'] ?? $owner['owner'],
						'edit_with' => $owner['edit_with'] ?? array(),
					);
				}
			}
		}
		return $found;
	}

	/** All shortcode tags in a string, for "no shortcode added/removed" checks. */
	private static function shortcode_tags( string $text ): array {
		preg_match_all( '/\[\/?([a-zA-Z0-9_-]+)/', $text, $m );
		$tags = $m[1];
		sort( $tags );
		return $tags;
	}

	// ------------------------------------------------------------------
	// Reading
	// ------------------------------------------------------------------

	public static function version( WP_Post $post ): string {
		return substr( md5( $post->post_content ), 0, 12 );
	}

	public static function scope_of( WP_Post $post ): string {
		return Site_Agent_Scope::is_global_post( $post ) ? 'global' : 'page';
	}

	public static function post_summary( WP_Post $post ): array {
		$global = Site_Agent_Scope::is_global_post( $post );
		$teams  = Site_Agent_Scope::page_team_ids( $post->ID );
		$names  = Site_Agent_Scope::team_choices();
		return array(
			'post_id'      => $post->ID,
			'title'        => get_the_title( $post ) ?: '(untitled ' . $post->post_type . ')',
			'type'         => $post->post_type,
			'url'          => $global ? null : get_permalink( $post ),
			'scope'        => $global ? 'global: appears on many pages' : ( $teams ? 'team page' : 'site-wide page' ),
			'teams'        => array_map( static fn( $id ) => $names[ $id ] ?? "team $id", $teams ),
			'page_version' => self::version( $post ),
		);
	}

	/**
	 * Full editable map of a post.
	 *
	 * @return array{post: array, modules: array}
	 */
	public static function read( WP_Post $post ): array {
		$modules = array();
		self::walk( parse_blocks( $post->post_content ), '', $modules );
		return array(
			'post'    => self::post_summary( $post ),
			'modules' => $modules,
		);
	}

	private static function walk( array $blocks, string $prefix, array &$out ): void {
		foreach ( $blocks as $i => $block ) {
			$path = '' === $prefix ? (string) $i : $prefix . '.' . $i;
			$name = $block['blockName'];

			if ( null === $name ) {
				// Classic/freeform HTML between blocks.
				if ( '' !== trim( (string) $block['innerHTML'] ) ) {
					$module = self::describe( $block, $path );
					if ( $module ) {
						$out[] = $module;
					}
				}
				continue;
			}

			if ( ! in_array( $name, self::CONTAINERS, true ) ) {
				$module = self::describe( $block, $path );
				if ( $module ) {
					$out[] = $module;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				self::walk( $block['innerBlocks'], $path, $out );
			}
		}
	}

	/** Describes one block for agents, or null when it has nothing editable. */
	private static function describe( array $block, string $path ): ?array {
		$name   = $block['blockName'] ?? 'core/freeform';
		$name   = $name ?: 'core/freeform';
		$module = array(
			'id'   => $path,
			'type' => $name,
		);

		// Plugin-owned blocks or embedded shortcodes: report, don't edit.
		$owners = self::block_owners();
		if ( isset( $owners[ $name ] ) ) {
			return $module + array(
				'owner'     => $owners[ $name ]['owner'],
				'locked'    => true,
				'edit_with' => $owners[ $name ]['edit_with'] ?? array(),
				'note'      => 'Managed by ' . ( $owners[ $name ]['label'] ?? $owners[ $name ]['owner'] ) . '. Use its tools, not page tools.',
				'attrs'     => array_filter( $block['attrs'] ?? array(), 'is_scalar' ),
			);
		}
		$owned = self::owned_shortcodes( wp_json_encode( $block['attrs'] ?? array() ) . ' ' . $block['innerHTML'] );
		if ( $owned ) {
			return $module + array(
				'owner'     => $owned[0]['owner'],
				'locked'    => true,
				'embeds'    => array_map( static fn( $o ) => array( 'shortcode' => $o['shortcode'], 'attrs' => $o['attrs'] ), $owned ),
				'edit_with' => array_values( array_unique( array_merge( ...array_map( static fn( $o ) => $o['edit_with'], $owned ) ) ) ),
				'note'      => 'Shows ' . $owned[0]['label'] . ' content. Edit it with ' . $owned[0]['label'] . ' tools; page tools will refuse.',
			);
		}

		$fields = array();
		foreach ( self::fields( $block ) as $field ) {
			$fields[] = array(
				'id'    => $path . '#' . $field['name'],
				'name'  => $field['name'],
				'kind'  => $field['kind'],
				'value' => self::short( $field['value'] ),
			);
		}

		$items = array();
		$cards = array();
		foreach ( self::html_sources( $block ) as $s => $source ) {
			foreach ( Site_Agent_Html::items( $source['html'] ) as $item ) {
				$item['id'] = $path . '/' . $s . ':' . $item['key'];
				unset( $item['key'] );
				foreach ( array( 'text', 'alt', 'src', 'href' ) as $k ) {
					if ( isset( $item[ $k ] ) ) {
						$item[ $k ] = self::short( $item[ $k ] );
					}
				}
				$items[] = $item;
			}
			foreach ( Site_Agent_Html::cards( $source['html'] ) as $card ) {
				$card['id']    = $path . '/' . $s . ':' . $card['card'];
				$card['items'] = array_map( static fn( $k ) => $path . '/' . $s . ':' . $k, $card['items'] );
				unset( $card['card'] );
				$cards[] = $card;
			}
			foreach ( self::shortcode_items( $source['html'] ) as $sc ) {
				$sc['id'] = $path . '/' . $s . ':' . $sc['key'];
				unset( $sc['key'] );
				$items[] = $sc;
			}
		}

		if ( ! $fields && ! $items ) {
			return null;
		}
		$module['label'] = self::label( $name );
		if ( $fields ) {
			$module['fields'] = $fields;
		}
		if ( $items ) {
			$module['items'] = $items;
		}
		if ( $cards ) {
			$module['cards'] = $cards;
		}
		return $module;
	}

	private static function short( string $value, int $max = 300 ): string {
		$value = trim( $value );
		return mb_strlen( $value ) > $max ? mb_substr( $value, 0, $max ) . '…' : $value;
	}

	private static function label( string $name ): string {
		$base = preg_replace( '#^[a-z0-9-]+/#', '', $name );
		return ucfirst( str_replace( '-', ' ', $base ) );
	}

	// ------------------------------------------------------------------
	// Fields (block settings)
	// ------------------------------------------------------------------

	/**
	 * Editable settings of a block: [name, kind, value, path(array)].
	 * Divi 5: any "<field>.innerContent.desktop.value[.<sub>]" string.
	 * Other blocks: string attributes whose names look like content.
	 */
	public static function fields( array $block ): array {
		$name   = $block['blockName'] ?? '';
		$attrs  = $block['attrs'] ?? array();
		$locked = self::LOCKED_FIELDS[ $name ] ?? array();
		if ( in_array( '*', $locked, true ) ) {
			return array();
		}
		$out = array();

		if ( 0 === strpos( (string) $name, 'divi/' ) ) {
			foreach ( $attrs as $key => $value ) {
				$v = $value['innerContent']['desktop']['value'] ?? null;
				if ( null === $v || in_array( $key, $locked, true ) ) {
					continue;
				}
				if ( is_string( $v ) ) {
					$out[] = self::field( $name, $key, $v, array( $key, 'innerContent', 'desktop', 'value' ) );
				} elseif ( is_array( $v ) ) {
					foreach ( $v as $sub => $subval ) {
						if ( is_string( $subval ) && ! in_array( "$key.$sub", $locked, true ) ) {
							$out[] = self::field( $name, "$key.$sub", $subval, array( $key, 'innerContent', 'desktop', 'value', $sub ) );
						}
					}
				}
			}
			return array_values( array_filter( $out ) );
		}

		// Custom/third-party blocks: content-looking string attributes, one level of nesting into lists.
		if ( $name && 0 !== strpos( $name, 'core/' ) ) {
			self::collect_attr_fields( $name, $attrs, array(), $out );
		}
		return array_values( array_filter( $out ) );
	}

	private static function collect_attr_fields( string $block, array $attrs, array $path, array &$out ): void {
		foreach ( $attrs as $key => $value ) {
			$p = array_merge( $path, array( $key ) );
			if ( is_string( $value ) && preg_match( '/(title|heading|text|label|subtitle|eyebrow|caption|description|content|body|name|url|link|href|image|img|photo|src|alt|bg|background|cta|tagline|quote)/i', (string) $key ) ) {
				$out[] = self::field( $block, implode( '.', $p ), $value, $p );
			} elseif ( is_array( $value ) && count( $p ) < 3 ) {
				self::collect_attr_fields( $block, $value, $p, $out );
			}
		}
	}

	private static function field( string $block, string $name, string $value, array $path ): ?array {
		$leaf = strtolower( str_contains( $name, '.' ) ? substr( $name, strrpos( $name, '.' ) + 1 ) : $name );
		// Settings, not content.
		if ( preg_match( '/(^id$|class|css|style|color|font|size$|width|height|icon|target$|^rel$|^type$|format|^order$|layout|align|animation|^admin|^use)/i', $leaf ) ) {
			return null;
		}
		if ( in_array( $value, array( 'on', 'off' ), true ) ) {
			return null; // Divi toggles.
		}
		if ( 'url' === $leaf && preg_match( '/\.(jpe?g|png|webp|gif|svg|avif)(\?|$)/i', $value ) ) {
			$kind = 'image';
		} elseif ( preg_match( '/(src|image|img|photo|bg|background)$/i', $leaf ) ) {
			$kind = 'image';
		} elseif ( preg_match( '/(url|href|link)$/i', $leaf ) ) {
			$kind = 'url';
		} elseif ( 'alt' === $leaf ) {
			$kind = 'alt';
		} elseif ( in_array( $name, self::RICH_HTML_FIELDS[ $block ] ?? array(), true ) ) {
			$kind = 'html';
		} else {
			$kind = 'text';
		}
		return array(
			'name'  => $name,
			'kind'  => $kind,
			'value' => $value,
			'path'  => $path,
		);
	}

	// ------------------------------------------------------------------
	// HTML sources (where hand-written HTML lives in a block)
	// ------------------------------------------------------------------

	/** [['html' => string, 'where' => ['attr', path] | ['inner', index]]] */
	private static function html_sources( array $block ): array {
		$name = $block['blockName'] ?? null;
		$out  = array();

		if ( $name && 0 === strpos( $name, 'divi/' ) ) {
			foreach ( self::HTML_FIELDS as $key ) {
				$v = $block['attrs'][ $key ]['innerContent']['desktop']['value'] ?? null;
				if ( is_string( $v ) && preg_match( '/<[a-z]|\[[a-z]/i', $v ) && ! in_array( '*', self::LOCKED_FIELDS[ $name ] ?? array(), true ) ) {
					$out[] = array( 'html' => $v, 'where' => array( 'attr', array( $key, 'innerContent', 'desktop', 'value' ) ) );
				}
			}
			return $out;
		}

		// Static blocks and freeform HTML: the saved markup.
		foreach ( (array) ( $block['innerContent'] ?? array() ) as $idx => $chunk ) {
			if ( is_string( $chunk ) && '' !== trim( $chunk ) ) {
				$out[] = array( 'html' => $chunk, 'where' => array( 'inner', $idx ) );
			}
		}
		if ( ! $out && '' !== trim( (string) ( $block['innerHTML'] ?? '' ) ) ) {
			$out[] = array( 'html' => $block['innerHTML'], 'where' => array( 'inner', 0 ) );
		}
		return $out;
	}

	/** Shortcode attributes that hold "Label[:id], Label[:id]" lists (page-hero section links). */
	public static function list_attrs(): array {
		return array_map( 'strtolower', (array) apply_filters( 'site_agent_shortcode_list_attrs', array( 'navs' ) ) );
	}

	/** Entries of a list attribute, parsed exactly like the theme does, with their byte position. */
	private static function list_entries( string $raw ): array {
		$out = array();
		$pos = 0;
		foreach ( explode( ',', $raw ) as $piece ) {
			$trim = trim( $piece );
			if ( '' !== $trim ) {
				$parts = array_map( 'trim', explode( ':', $trim, 2 ) );
				$out[] = array(
					'label'  => $parts[0],
					'id'     => isset( $parts[1] ) ? $parts[1] : sanitize_title( $trim ),
					'start'  => $pos,
					'length' => strlen( $piece ),
				);
			}
			$pos += strlen( $piece ) + 1;
		}
		return $out;
	}

	/** String attributes of non-owned shortcodes inside HTML (e.g. a hero's background image). */
	private static function shortcode_items( string $html ): array {
		$items = array();
		if ( false === strpos( $html, '[' ) ) {
			return $items;
		}
		preg_match_all( '/\[([a-zA-Z0-9_-]+)(\s[^\]]*)?\]/', $html, $m, PREG_SET_ORDER );
		foreach ( $m as $n => $sc ) {
			if ( self::owned_shortcodes( $sc[0] ) ) {
				continue;
			}
			foreach ( (array) shortcode_parse_atts( trim( $sc[2] ?? '' ) ) as $attr => $value ) {
				if ( ! is_string( $attr ) || ! is_string( $value ) ) {
					continue;
				}
				if ( in_array( strtolower( $attr ), self::list_attrs(), true ) ) {
					// One item per section link, so a rename can never break its #anchor.
					foreach ( self::list_entries( $value ) as $i => $e ) {
						$items[] = array(
							'key'     => 'sc' . ( $n + 1 ) . '.' . $attr . '.' . ( $i + 1 ),
							'kind'    => 'shortcode_text',
							'value'   => $e['label'],
							'context' => '[' . $sc[1] . '] section link → #' . $e['id'],
						);
					}
					continue;
				}
				$kind    = preg_match( '/(bg|background|image|img|photo|src)$/i', $attr ) ? 'image' : ( preg_match( '/(url|href|link)$/i', $attr ) ? 'url' : 'text' );
				$items[] = array(
					'key'     => 'sc' . ( $n + 1 ) . '.' . $attr,
					'kind'    => 'shortcode_' . $kind,
					'value'   => self::short( $value ),
					'context' => '[' . $sc[1] . ']',
				);
			}
		}
		return $items;
	}

	// ------------------------------------------------------------------
	// Writing
	// ------------------------------------------------------------------

	/**
	 * Locates a module by path; returns a reference into $blocks.
	 *
	 * @throws Site_Agent_Refusal
	 */
	private static function &find( array &$blocks, string $path ): array {
		$parts = explode( '.', $path );
		$ref   = &$blocks;
		$block = null;
		foreach ( $parts as $n => $index ) {
			if ( ! ctype_digit( $index ) || ! isset( $ref[ (int) $index ] ) ) {
				throw new Site_Agent_Refusal( "Module $path was not found. Read the page again." );
			}
			$block = &$ref[ (int) $index ];
			if ( $n < count( $parts ) - 1 ) {
				$ref = &$block['innerBlocks'];
			}
		}
		return $block;
	}

	/** Parent block list and index of a path, for sibling operations. */
	private static function &find_parent_list( array &$blocks, string $path, ?int &$index ): array {
		$parts = explode( '.', $path );
		$index = (int) array_pop( $parts );
		if ( ! $parts ) {
			return $blocks;
		}
		$parent = &self::find( $blocks, implode( '.', $parts ) );
		return $parent['innerBlocks'];
	}

	private static function assert_not_owned( array $block ): void {
		$name   = $block['blockName'] ?? '';
		$owners = self::block_owners();
		if ( $name && isset( $owners[ $name ] ) ) {
			throw new Site_Agent_Refusal( 'This part is managed by ' . ( $owners[ $name ]['label'] ?? $owners[ $name ]['owner'] ) . '. Use: ' . implode( ', ', $owners[ $name ]['edit_with'] ?? array() ) );
		}
		$owned = self::owned_shortcodes( wp_json_encode( $block['attrs'] ?? array() ) . ' ' . $block['innerHTML'] );
		if ( $owned ) {
			throw new Site_Agent_Refusal( 'This part shows ' . $owned[0]['label'] . ' content (' . $owned[0]['shortcode'] . '). Change it with ' . $owned[0]['label'] . ' tools instead: ' . implode( ', ', $owned[0]['edit_with'] ) );
		}
	}

	/**
	 * Parses a target id into [module path, kind, detail].
	 * kinds: field (detail = field name), item/card/sc (detail = [source idx, key]).
	 */
	public static function parse_target( string $target ): array {
		if ( preg_match( '/^([\d.]+)#(.+)$/', $target, $m ) ) {
			return array( $m[1], 'field', $m[2] );
		}
		if ( preg_match( '/^([\d.]+)\/(\d+):((?:img|a|t|e)\d+|sc\d+\.[A-Za-z0-9_-]+(?:\.\d+)?)$/', $target, $m ) ) {
			$kind = 0 === strpos( $m[3], 'e' ) ? 'card' : ( 0 === strpos( $m[3], 'sc' ) ? 'sc' : 'item' );
			return array( $m[1], $kind, array( (int) $m[2], $m[3] ) );
		}
		if ( preg_match( '/^[\d.]+$/', $target ) ) {
			return array( $target, 'module', null );
		}
		throw new Site_Agent_Refusal( "\"$target\" is not a valid id. Use the ids from site-agent-get-page or site-agent-find-content." );
	}

	/**
	 * Applies a change to a copy of the post content.
	 *
	 * @param array $changes field: ['value' => ...]; item: kind-specific fields.
	 * @return array{content: string, before: mixed, after: mixed, label: string, risk: string[]}
	 */
	public static function apply_change( WP_Post $post, string $target, array $changes ): array {
		[ $path, $kind, $detail ] = self::parse_target( $target );
		$blocks                    = parse_blocks( $post->post_content );
		$block                     = &self::find( $blocks, $path );
		self::assert_not_owned( $block );
		$risk = array();

		if ( 'field' === $kind ) {
			$field = null;
			foreach ( self::fields( $block ) as $f ) {
				if ( $f['name'] === $detail ) {
					$field = $f;
				}
			}
			if ( ! $field ) {
				throw new Site_Agent_Refusal( "\"$detail\" cannot be changed on this " . self::label( (string) $block['blockName'] ) . ' module.' );
			}
			if ( ! array_key_exists( 'value', $changes ) ) {
				throw new Site_Agent_Refusal( 'Pass the new value as changes.value.' );
			}
			$new = self::clean_value( $field['kind'], $changes['value'], $field['value'], $risk );
			self::set_path( $block['attrs'], $field['path'], $new );
			$before = $field['value'];
			$after  = $new;
			$label  = strtolower( self::label( (string) $block['blockName'] ) ) . ' ' . $field['name'];
		} elseif ( 'item' === $kind || 'sc' === $kind ) {
			[ $s, $key ] = $detail;
			$sources     = self::html_sources( $block );
			if ( ! isset( $sources[ $s ] ) ) {
				throw new Site_Agent_Refusal( "Item $target was not found. Read the page again." );
			}
			$html = $sources[ $s ]['html'];
			if ( 'sc' === $kind ) {
				[ $new_html, $before, $after ] = self::apply_shortcode_attr( $html, $key, $changes, $risk );
			} else {
				$item = Site_Agent_Html::get_item( $html, $key );
				if ( ! $item ) {
					throw new Site_Agent_Refusal( "Item $target was not found. Read the page again." );
				}
				$clean = self::clean_item_changes( $item, $changes, $risk );
				$new_html = Site_Agent_Html::apply( $html, $key, $clean );
				$before   = array_intersect_key( $item, $clean + array( 'src' => 1 ) );
				$after    = $clean;
			}
			self::set_source( $block, $sources[ $s ]['where'], $new_html );
			$card  = '';
			foreach ( Site_Agent_Html::cards( $html ) as $c ) {
				if ( in_array( $key, $c['items'], true ) ) {
					$card = ' in "' . $c['summary'] . '"';
				}
			}
			$label = ( 'sc' === $kind ? ( preg_match( '/\.\d+$/', $key ) ? 'section link' : 'setting' ) : $item['kind'] ) . $card;
		} else {
			throw new Site_Agent_Refusal( 'Use a field or item id (from site-agent-get-page), not a whole module.' );
		}

		$content = serialize_blocks( $blocks );
		self::assert_shortcodes_unchanged( $post->post_content, $content );
		return compact( 'content', 'before', 'after', 'label', 'risk' );
	}

	/** Current value of a target: an item array, or ['value' => ...] for fields and shortcode attributes. */
	public static function current( WP_Post $post, string $target ): ?array {
		try {
			[ $path, $kind, $detail ] = self::parse_target( $target );
			$blocks                    = parse_blocks( $post->post_content );
			$block                     = &self::find( $blocks, $path );
		} catch ( Site_Agent_Refusal $e ) {
			return null;
		}
		if ( 'field' === $kind ) {
			foreach ( self::fields( $block ) as $f ) {
				if ( $f['name'] === $detail ) {
					return array( 'kind' => $f['kind'], 'value' => $f['value'] );
				}
			}
			return null;
		}
		if ( 'item' === $kind || 'sc' === $kind ) {
			$sources = self::html_sources( $block );
			$html    = $sources[ $detail[0] ]['html'] ?? '';
			if ( 'item' === $kind ) {
				return Site_Agent_Html::get_item( $html, $detail[1] );
			}
			foreach ( self::shortcode_items( $html ) as $sc ) {
				if ( $sc['key'] === $detail[1] ) {
					return array( 'kind' => $sc['kind'], 'value' => $sc['value'] );
				}
			}
		}
		return null;
	}

	/** Width/height ratio of an image on this site, from its URL, or null. */
	public static function image_ratio( string $src ): ?float {
		if ( '' === $src ) {
			return null;
		}
		$abs = 0 === strpos( $src, '/' ) && 0 !== strpos( $src, '//' ) ? home_url( $src ) : $src;
		$id  = attachment_url_to_postid( preg_replace( '/-\d+x\d+(\.\w+)$/', '$1', $abs ) );
		if ( $id ) {
			$meta = wp_get_attachment_metadata( $id );
			if ( ! empty( $meta['width'] ) && ! empty( $meta['height'] ) ) {
				return $meta['width'] / $meta['height'];
			}
		}
		$uploads = wp_get_upload_dir();
		if ( self::is_site_url( $abs ) && str_contains( $abs, '/wp-content/uploads/' ) ) {
			$file = $uploads['basedir'] . substr( (string) wp_parse_url( $abs, PHP_URL_PATH ), strpos( (string) wp_parse_url( $abs, PHP_URL_PATH ), '/uploads/' ) + 8 );
			$size = is_readable( $file ) ? wp_getimagesize( $file ) : false;
			if ( $size && $size[1] ) {
				return $size[0] / $size[1];
			}
		}
		return null;
	}

	/** Copies a card (repeated HTML element) or a module, right after itself. */
	public static function apply_duplicate( WP_Post $post, string $target ): array {
		[ $path, $kind, $detail ] = self::parse_target( $target );
		$blocks                    = parse_blocks( $post->post_content );

		if ( 'card' === $kind ) {
			$block = &self::find( $blocks, $path );
			self::assert_not_owned( $block );
			[ $s, $key ] = $detail;
			$sources     = self::html_sources( $block );
			if ( ! isset( $sources[ $s ] ) ) {
				throw new Site_Agent_Refusal( "Card $target was not found." );
			}
			[ $html, $new_key ] = Site_Agent_Html::duplicate( $sources[ $s ]['html'], $key );
			self::set_source( $block, $sources[ $s ]['where'], $html );
			$new_id = $path . '/' . $s . ':' . $new_key;
		} elseif ( 'module' === $kind ) {
			$list  = &self::find_parent_list( $blocks, $path, $index );
			$block = $list[ $index ] ?? null;
			if ( ! $block || in_array( $block['blockName'], self::CONTAINERS, true ) ) {
				throw new Site_Agent_Refusal( 'Only content modules (not sections, rows or columns) can be copied.' );
			}
			self::assert_not_owned( $block );
			array_splice( $list, $index + 1, 0, array( $block ) );
			self::fix_inner_content_placeholders( $blocks, $path );
			$parts            = explode( '.', $path );
			$parts[ count( $parts ) - 1 ] = (string) ( $index + 1 );
			$new_id           = implode( '.', $parts );
		} else {
			throw new Site_Agent_Refusal( 'Pass a card id (…:e5) or a module id to copy.' );
		}

		$content = serialize_blocks( $blocks );
		return array(
			'content' => $content,
			'new_id'  => $new_id,
			'risk'    => array(),
		);
	}

	/** Removes a card or a module; never the last of its kind. */
	public static function apply_remove( WP_Post $post, string $target ): array {
		[ $path, $kind, $detail ] = self::parse_target( $target );
		$blocks                    = parse_blocks( $post->post_content );

		if ( 'card' === $kind ) {
			$block = &self::find( $blocks, $path );
			self::assert_not_owned( $block );
			[ $s, $key ] = $detail;
			$sources     = self::html_sources( $block );
			if ( ! isset( $sources[ $s ] ) ) {
				throw new Site_Agent_Refusal( "Card $target was not found." );
			}
			self::set_source( $block, $sources[ $s ]['where'], Site_Agent_Html::remove( $sources[ $s ]['html'], $key ) );
		} elseif ( 'module' === $kind ) {
			$list  = &self::find_parent_list( $blocks, $path, $index );
			$block = $list[ $index ] ?? null;
			if ( ! $block || in_array( $block['blockName'], self::CONTAINERS, true ) ) {
				throw new Site_Agent_Refusal( 'Only content modules (not sections, rows or columns) can be removed.' );
			}
			self::assert_not_owned( $block );
			$same = array_filter( $list, static fn( $b ) => ( $b['blockName'] ?? null ) === $block['blockName'] );
			if ( count( $same ) < 2 ) {
				throw new Site_Agent_Refusal( 'This is the only module of its kind here, so it cannot be removed.' );
			}
			array_splice( $list, $index, 1 );
			self::fix_inner_content_placeholders( $blocks, $path );
		} else {
			throw new Site_Agent_Refusal( 'Pass a card id (…:e5) or a module id to remove.' );
		}

		$content = serialize_blocks( $blocks );
		self::assert_shortcodes_unchanged( $post->post_content, $content );
		return array(
			'content' => $content,
			'risk'    => array( 'removes content' ),
		);
	}

	/**
	 * After adding/removing inner blocks, the parent's innerContent must have
	 * one null placeholder per inner block, or serialize_blocks() drops or
	 * duplicates children.
	 */
	private static function fix_inner_content_placeholders( array &$blocks, string $path ): void {
		$parts = explode( '.', $path );
		array_pop( $parts );
		if ( ! $parts ) {
			return; // top level has no parent innerContent.
		}
		$parent = &self::find( $blocks, implode( '.', $parts ) );
		$want   = count( $parent['innerBlocks'] );
		$have   = count( array_filter( $parent['innerContent'], 'is_null' ) );
		if ( $want === $have ) {
			return;
		}
		$strings = array_values( array_filter( $parent['innerContent'], 'is_string' ) );
		$open    = $strings[0] ?? '';
		$close   = count( $strings ) > 1 ? end( $strings ) : '';
		$between = "\n\n";
		$inner   = array( $open );
		for ( $i = 0; $i < $want; $i++ ) {
			if ( $i > 0 ) {
				$inner[] = $between;
			}
			$inner[] = null;
		}
		$inner[]                = $close;
		$parent['innerContent'] = $inner;
	}

	private static function set_path( array &$arr, array $path, $value ): void {
		$ref = &$arr;
		foreach ( $path as $key ) {
			if ( ! isset( $ref[ $key ] ) || ! is_array( $ref[ $key ] ) ) {
				$ref[ $key ] = isset( $ref[ $key ] ) ? $ref[ $key ] : array();
			}
			$ref = &$ref[ $key ];
		}
		$ref = $value;
	}

	private static function set_source( array &$block, array $where, string $html ): void {
		if ( 'attr' === $where[0] ) {
			self::set_path( $block['attrs'], $where[1], $html );
			return;
		}
		$idx                           = $where[1];
		$block['innerContent'][ $idx ] = $html;
		$block['innerHTML']            = implode( '', array_filter( $block['innerContent'], 'is_string' ) );
	}

	/** A page edit must never add, remove or alter any shortcode tag. */
	private static function assert_shortcodes_unchanged( string $old, string $new ): void {
		if ( self::shortcode_tags( $old ) !== self::shortcode_tags( $new ) ) {
			throw new Site_Agent_Refusal( 'That change would add or remove a shortcode, which page tools are not allowed to do.' );
		}
		foreach ( self::shortcode_owners() as $owner ) {
			preg_match_all( '/\[' . preg_quote( $owner['prefix'], '/' ) . '[^\]]*\]/', $old, $a );
			preg_match_all( '/\[' . preg_quote( $owner['prefix'], '/' ) . '[^\]]*\]/', $new, $b );
			if ( $a[0] !== $b[0] ) {
				throw new Site_Agent_Refusal( 'That change would alter ' . ( $owner['label'] ?? $owner['owner'] ) . ' content. Use ' . ( $owner['label'] ?? $owner['owner'] ) . ' tools instead.' );
			}
		}
	}

	private static function apply_shortcode_attr( string $html, string $key, array $changes, array &$risk ): array {
		if ( ! preg_match( '/^sc(\d+)\.([A-Za-z0-9_-]+)(?:\.(\d+))?$/', $key, $k ) ) {
			throw new Site_Agent_Refusal( "Unknown item $key." );
		}
		$nth   = (int) $k[1];
		$attr  = $k[2];
		$entry = isset( $k[3] ) ? (int) $k[3] : 0;
		preg_match_all( '/\[([a-zA-Z0-9_-]+)(\s[^\]]*)?\]/', $html, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		if ( ! isset( $m[ $nth - 1 ] ) ) {
			throw new Site_Agent_Refusal( "Item $key was not found. Read the page again." );
		}
		$full  = $m[ $nth - 1 ][0][0];
		$start = $m[ $nth - 1 ][0][1];
		$atts  = (array) shortcode_parse_atts( trim( $m[ $nth - 1 ][2][0] ?? '' ) );
		if ( ! array_key_exists( 'value', $changes ) && isset( $changes['text'] ) ) {
			$changes['value'] = $changes['text']; // text-kind items may arrive as changes.text.
		}
		if ( ! isset( $atts[ $attr ] ) || ! array_key_exists( 'value', $changes ) ) {
			throw new Site_Agent_Refusal( "Pass changes.value for $attr." );
		}
		$is_list = in_array( strtolower( $attr ), self::list_attrs(), true );
		if ( $is_list && ! $entry ) {
			throw new Site_Agent_Refusal( 'Rename one section link at a time, using its own id from site-agent-get-page.' );
		}
		if ( $is_list ) {
			$raw = (string) $atts[ $attr ];
			$e   = self::list_entries( $raw )[ $entry - 1 ] ?? null;
			if ( ! $e ) {
				throw new Site_Agent_Refusal( "Item $key was not found. Read the page again." );
			}
			$label = trim( sanitize_text_field( (string) $changes['value'] ) );
			if ( '' === $label || mb_strlen( $label ) > 40 || preg_match( '/[,:\[\]"]/', $label ) ) {
				throw new Site_Agent_Refusal( 'A section link name must be 1–40 characters, without commas, colons, quotes or brackets.' );
			}
			$piece  = substr( $raw, $e['start'], $e['length'] );
			$lead   = substr( $piece, 0, strlen( $piece ) - strlen( ltrim( $piece ) ) );
			$value  = substr_replace( $raw, $lead . $label . ':' . $e['id'], $e['start'], $e['length'] ); // keeps the #anchor.
			$before = $e['label'];
			$after  = $label . ' (still jumps to #' . $e['id'] . ')';
		} else {
			$kind   = preg_match( '/(bg|background|image|img|photo|src)$/i', $attr ) ? 'image' : ( preg_match( '/(url|href|link)$/i', $attr ) ? 'url' : 'text' );
			$value  = self::clean_value( $kind, $changes['value'], $atts[ $attr ], $risk );
			$value  = str_replace( array( '"', '[', ']' ), array( '&quot;', '&#91;', '&#93;' ), $value );
			$before = $atts[ $attr ];
			$after  = $value;
		}
		$pattern = '/(\s' . preg_quote( $attr, '/' ) . '\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s\]]+)/';
		$new_sc  = preg_replace( $pattern, '${1}"' . str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), $value ) . '"', $full, 1 );
		return array( substr( $html, 0, $start ) . $new_sc . substr( $html, $start + strlen( $full ) ), $before, $after );
	}

	/**
	 * Sanitizes a new value for a field kind. Images arrive as an image input
	 * (resolved by the caller before apply) or a Media Library URL.
	 */
	private static function clean_value( string $kind, $value, string $old, array &$risk ) {
		switch ( $kind ) {
			case 'image':
				$url = is_array( $value ) ? (string) ( $value['url'] ?? '' ) : (string) $value;
				if ( ! self::is_site_url( $url ) ) {
					throw new Site_Agent_Refusal( 'Images must be uploaded to this site first: pass an "image" object (upload_token, url or base64) instead of a raw link.' );
				}
				return esc_url_raw( $url );
			case 'url':
				$url = trim( (string) $value );
				if ( '#' !== $url && ! preg_match( '#^(https?://|/|mailto:|tel:)#i', $url ) ) {
					throw new Site_Agent_Refusal( 'Links must start with https://, /, mailto: or tel:.' );
				}
				if ( ! Site_Agent_Trust::is_trusted_url( $url ) ) {
					$risk[] = 'links to an outside website (' . wp_parse_url( $url, PHP_URL_HOST ) . ')';
				}
				return esc_url_raw( $url, array( 'http', 'https', 'mailto', 'tel' ) );
			case 'html':
				$html = wp_kses_post( (string) $value );
				foreach ( Site_Agent_Html::items( $html ) as $item ) {
					if ( 'link' === $item['kind'] && ! Site_Agent_Trust::is_trusted_url( $item['href'] ) ) {
						$risk[] = 'adds a link to an outside website';
					}
				}
				return $html;
			case 'alt':
				return sanitize_text_field( (string) $value );
			default:
				// Plain text; allow the few inline tags titles commonly use.
				$text = wp_kses( (string) $value, array( 'strong' => array(), 'em' => array(), 'br' => array(), 'span' => array( 'class' => true ) ) );
				if ( mb_strlen( $text ) > 5000 ) {
					throw new Site_Agent_Refusal( 'That text is too long.' );
				}
				return $text;
		}
	}

	private static function clean_item_changes( array $item, array $changes, array &$risk ): array {
		switch ( $item['kind'] ) {
			case 'text':
				if ( ! isset( $changes['text'] ) ) {
					throw new Site_Agent_Refusal( 'Pass changes.text for a text item.' );
				}
				$text = sanitize_text_field( (string) $changes['text'] );
				if ( '' === $text ) {
					throw new Site_Agent_Refusal( 'Text cannot be empty. To remove a whole card, use site-agent-remove-item.' );
				}
				return array( 'text' => $text );
			case 'link':
				if ( ! isset( $changes['href'] ) ) {
					throw new Site_Agent_Refusal( 'Pass changes.href for a link item (its words are a separate text item).' );
				}
				return array( 'href' => self::clean_value( 'url', $changes['href'], $item['href'], $risk ) );
			case 'image':
				$out = array();
				if ( isset( $changes['src'] ) ) {
					$out['src'] = self::clean_value( 'image', $changes['src'], $item['src'], $risk );
				}
				if ( isset( $changes['attachment_id'] ) ) {
					$out['attachment_id'] = (int) $changes['attachment_id'];
				}
				if ( isset( $changes['alt'] ) ) {
					$out['alt'] = sanitize_text_field( (string) $changes['alt'] );
				}
				if ( ! $out ) {
					throw new Site_Agent_Refusal( 'Pass an image (upload_token, url or base64) and/or alt text.' );
				}
				return $out;
		}
		throw new Site_Agent_Refusal( 'That item cannot be changed.' );
	}

	/** Uploaded to this site's Media Library (or a relative path on this site). */
	public static function is_site_url( string $url ): bool {
		if ( '' === $url ) {
			return false;
		}
		if ( 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' ) ) {
			return true;
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return $host && strtolower( $host ) === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	// ------------------------------------------------------------------
	// Saving, snapshots, caches
	// ------------------------------------------------------------------

	/**
	 * Saves new content for a post. Our own validated change is the only
	 * difference, so kses is bypassed: running it over the whole document
	 * would rewrite unrelated Divi settings for users without unfiltered_html.
	 *
	 * @return string snapshot key of the previous content (for undo).
	 */
	public static function save( WP_Post $post, string $content ): string {
		$snapshot = wp_generate_password( 16, false, false );
		add_post_meta( $post->ID, '_site_agent_snap_' . $snapshot, wp_slash( $post->post_content ), true );

		$kses = has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		kses_remove_filters();
		wp_save_post_revision( $post->ID );
		$result = wp_update_post(
			wp_slash(
				array(
					'ID'           => $post->ID,
					'post_content' => $content,
				)
			),
			true
		);
		if ( $kses ) {
			kses_init_filters();
		}
		if ( is_wp_error( $result ) ) {
			throw new Site_Agent_Refusal( 'The page could not be saved: ' . $result->get_error_message() );
		}
		update_post_meta( $post->ID, '_site_agent_last_edit', time() );
		self::purge_caches( get_post( $post->ID ) );
		return $snapshot;
	}

	public static function snapshot( int $post_id, string $key ): ?string {
		$key = preg_replace( '/[^A-Za-z0-9]/', '', $key );
		$val = get_post_meta( $post_id, '_site_agent_snap_' . $key, true );
		return is_string( $val ) && '' !== $val ? $val : null;
	}

	public static function purge_caches( WP_Post $post ): void {
		clean_post_cache( $post->ID );
		$global = Site_Agent_Scope::is_global_post( $post );
		if ( class_exists( 'ET_Core_PageResource' ) ) {
			ET_Core_PageResource::remove_static_resources( $global ? 'all' : $post->ID, 'all' );
		}
		if ( $global ) {
			do_action( 'litespeed_purge_all' );
		} else {
			do_action( 'litespeed_purge_post', $post->ID );
		}
		do_action( 'site_agent_content_saved', $post->ID, $global );
	}
}
