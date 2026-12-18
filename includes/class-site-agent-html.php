<?php
/**
 * Finds and edits the editable pieces inside an HTML fragment: images
 * (src/alt), links (href) and text. Used for hand-written HTML in Divi
 * code/text modules, core HTML/paragraph blocks, etc.
 *
 * Built on WP_HTML_Tag_Processor, so attribute and text changes are
 * escaped correctly and everything else in the markup is left byte-for-byte.
 *
 * Item keys are positional within the fragment: img1, a2, t7, e3.
 * Callers must guard against stale keys with a page version check.
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_Tag_Processor extends WP_HTML_Tag_Processor {
	/** Byte span of a bookmark, for copying or removing whole elements. */
	public function bookmark_span( string $name ): ?WP_HTML_Span {
		return $this->bookmarks[ $name ] ?? null;
	}
}

class Site_Agent_Html {

	const VOID = array( 'AREA', 'BASE', 'BR', 'COL', 'EMBED', 'HR', 'IMG', 'INPUT', 'LINK', 'META', 'SOURCE', 'TRACK', 'WBR', 'PARAM' );

	/**
	 * Walks the fragment once and returns everything needed by items(),
	 * cards() and the editors.
	 */
	private static function scan( string $html ): array {
		$p        = new Site_Agent_Tag_Processor( $html );
		$stack    = array(); // open elements: [ekey, tag, class]
		$elements = array(); // ekey => [tag, class, parent, texts[], alts[]]
		$items    = array();
		$n        = array( 'e' => 0, 'img' => 0, 'a' => 0, 't' => 0 );

		while ( $p->next_token() ) {
			$type = $p->get_token_type();

			if ( '#text' === $type ) {
				$text = $p->get_modifiable_text();
				if ( '' === trim( $text ) ) {
					continue;
				}
				$key           = 't' . ( ++$n['t'] );
				$items[ $key ] = array(
					'key'     => $key,
					'kind'    => 'text',
					'text'    => trim( $text ),
					'context' => self::context( $stack ),
					'in'      => array_column( $stack, 0 ),
				);
				foreach ( $stack as $open ) {
					$elements[ $open[0] ]['texts'][] = trim( $text );
				}
				continue;
			}

			if ( '#tag' !== $type ) {
				continue;
			}

			$tag = $p->get_tag();
			if ( $p->is_tag_closer() ) {
				// Pop to the matching opener (tolerates sloppy markup).
				for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
					if ( $stack[ $i ][1] === $tag ) {
						$stack = array_slice( $stack, 0, $i );
						break;
					}
				}
				continue;
			}

			$class = trim( (string) $p->get_attribute( 'class' ) );
			$ekey  = 'e' . ( ++$n['e'] );
			$elements[ $ekey ] = array(
				'tag'    => $tag,
				'class'  => $class,
				'parent' => $stack ? end( $stack )[0] : '',
				'texts'  => array(),
				'alts'   => array(),
			);

			if ( 'IMG' === $tag ) {
				$key           = 'img' . ( ++$n['img'] );
				$alt           = (string) $p->get_attribute( 'alt' );
				$items[ $key ] = array(
					'key'     => $key,
					'kind'    => 'image',
					'src'     => (string) $p->get_attribute( 'src' ),
					'alt'     => $alt,
					'context' => self::context( $stack ),
					'in'      => array_column( $stack, 0 ),
				);
				foreach ( $stack as $open ) {
					$elements[ $open[0] ]['alts'][] = $alt;
				}
			} elseif ( 'A' === $tag ) {
				$key           = 'a' . ( ++$n['a'] );
				$items[ $key ] = array(
					'key'     => $key,
					'kind'    => 'link',
					'href'    => (string) $p->get_attribute( 'href' ),
					'context' => self::context( $stack ),
					'in'      => array_column( $stack, 0 ),
				);
			}

			if ( ! in_array( $tag, self::VOID, true ) && ! $p->has_self_closing_flag() ) {
				$stack[] = array( $ekey, $tag, $class );
			}
		}

		return array(
			'items'    => $items,
			'elements' => $elements,
		);
	}

	private static function context( array $stack ): string {
		$parts = array();
		foreach ( array_slice( $stack, -3 ) as $open ) {
			$cls     = $open[2] ? '.' . implode( '.', array_slice( preg_split( '/\s+/', $open[2] ), 0, 2 ) ) : '';
			$parts[] = strtolower( $open[1] ) . $cls;
		}
		return implode( ' > ', $parts );
	}

	/** Editable items: images, links and text. */
	public static function items( string $html ): array {
		if ( '' === trim( $html ) ) {
			return array();
		}
		$items = self::scan( $html )['items'];
		foreach ( $items as &$item ) {
			unset( $item['in'] );
		}
		return array_values( $items );
	}

	/**
	 * Repeated elements ("cards"): siblings with the same tag and class,
	 * e.g. the staff cards on a coaches page. Each card lists the item keys
	 * inside it, so an agent can say "Michael Helm's card" → img2, t5, t6.
	 */
	public static function cards( string $html ): array {
		if ( '' === trim( $html ) ) {
			return array();
		}
		$scan   = self::scan( $html );
		$groups = array();
		foreach ( $scan['elements'] as $ekey => $el ) {
			if ( '' === $el['class'] ) {
				continue;
			}
			$groups[ $el['parent'] . '|' . $el['tag'] . '|' . $el['class'] ][] = $ekey;
		}
		$cards = array();
		foreach ( $groups as $members ) {
			if ( count( $members ) < 2 ) {
				continue;
			}
			foreach ( $members as $i => $ekey ) {
				$el       = $scan['elements'][ $ekey ];
				$inside   = array_keys( array_filter( $scan['items'], static fn( $it ) => in_array( $ekey, $it['in'], true ) ) );
				$summary  = implode( ' · ', array_slice( array_unique( array_filter( array_merge( $el['texts'], $el['alts'] ) ) ), 0, 4 ) );
				$cards[] = array(
					'card'    => $ekey,
					'element' => strtolower( $el['tag'] ) . '.' . preg_split( '/\s+/', $el['class'] )[0],
					'index'   => $i + 1,
					'of'      => count( $members ),
					'summary' => mb_substr( $summary, 0, 160 ),
					'items'   => $inside,
				);
			}
		}
		return $cards;
	}

	/** Current values of one item, or null. */
	public static function get_item( string $html, string $key ): ?array {
		return self::scan( $html )['items'][ $key ] ?? null;
	}

	/**
	 * Applies changes to one item and returns the new HTML.
	 *
	 * @param array $changes image: src, alt, attachment_id; link: href; text: text.
	 * @throws Site_Agent_Refusal When the key or a field is not valid.
	 */
	public static function apply( string $html, string $key, array $changes ): string {
		if ( ! preg_match( '/^(img|a|t)(\d+)$/', $key, $m ) ) {
			throw new Site_Agent_Refusal( "Unknown item \"$key\"." );
		}
		$kind   = $m[1];
		$target = (int) $m[2];
		$count  = 0;
		$p      = new Site_Agent_Tag_Processor( $html );

		while ( $p->next_token() ) {
			$type = $p->get_token_type();
			if ( 't' === $kind && '#text' === $type && '' !== trim( $p->get_modifiable_text() ) ) {
				if ( ++$count === $target ) {
					if ( ! array_key_exists( 'text', $changes ) ) {
						throw new Site_Agent_Refusal( 'Text items only have a "text" field.' );
					}
					$old = $p->get_modifiable_text();
					// Keep the original surrounding whitespace.
					preg_match( '/^\s*/', $old, $lead );
					preg_match( '/\s*$/', $old, $trail );
					$p->set_modifiable_text( $lead[0] . trim( (string) $changes['text'] ) . $trail[0] );
					return $p->get_updated_html();
				}
				continue;
			}
			if ( '#tag' !== $type || $p->is_tag_closer() ) {
				continue;
			}
			$tag = $p->get_tag();
			if ( 'img' === $kind && 'IMG' === $tag && ++$count === $target ) {
				self::apply_image( $p, $changes );
				return $p->get_updated_html();
			}
			if ( 'a' === $kind && 'A' === $tag && ++$count === $target ) {
				if ( ! array_key_exists( 'href', $changes ) ) {
					throw new Site_Agent_Refusal( 'Link items only have an "href" field (change the link text with its text item).' );
				}
				$p->set_attribute( 'href', esc_url_raw( (string) $changes['href'] ) );
				return $p->get_updated_html();
			}
		}
		throw new Site_Agent_Refusal( "Item \"$key\" was not found. Read the page again; it may have changed." );
	}

	private static function apply_image( Site_Agent_Tag_Processor $p, array $changes ): void {
		$unknown = array_diff( array_keys( $changes ), array( 'src', 'alt', 'attachment_id' ) );
		if ( $unknown ) {
			throw new Site_Agent_Refusal( 'Image items have src, alt and attachment_id fields only.' );
		}
		if ( isset( $changes['src'] ) ) {
			$p->set_attribute( 'src', esc_url_raw( (string) $changes['src'] ) );
			// Old responsive variants would keep showing the old photo.
			$p->remove_attribute( 'srcset' );
			$p->remove_attribute( 'sizes' );
			$p->remove_attribute( 'width' );
			$p->remove_attribute( 'height' );
			if ( ! empty( $changes['attachment_id'] ) ) {
				$class = (string) $p->get_attribute( 'class' );
				if ( preg_match( '/\bwp-image-\d+\b/', $class ) ) {
					$p->set_attribute( 'class', preg_replace( '/\bwp-image-\d+\b/', 'wp-image-' . (int) $changes['attachment_id'], $class ) );
				}
			}
		}
		if ( array_key_exists( 'alt', $changes ) ) {
			$p->set_attribute( 'alt', sanitize_text_field( (string) $changes['alt'] ) );
		}
	}

	/** Byte range [start, end) of element $ekey, including its closing tag. */
	private static function element_span( string $html, string $ekey ): array {
		if ( ! preg_match( '/^e(\d+)$/', $ekey, $m ) ) {
			throw new Site_Agent_Refusal( "Unknown card \"$ekey\"." );
		}
		$target = (int) $m[1];
		$count  = 0;
		$p      = new Site_Agent_Tag_Processor( $html );
		$depth  = -1;
		$tag    = '';

		while ( $p->next_token() ) {
			if ( '#tag' !== $p->get_token_type() ) {
				continue;
			}
			if ( $depth < 0 ) {
				if ( $p->is_tag_closer() ) {
					continue;
				}
				if ( ++$count !== $target ) {
					continue;
				}
				$tag = $p->get_tag();
				$p->set_bookmark( 'start' );
				if ( in_array( $tag, self::VOID, true ) ) {
					$s = $p->bookmark_span( 'start' );
					return array( $s->start, $s->start + $s->length );
				}
				$depth = 0;
				continue;
			}
			if ( $p->get_tag() !== $tag ) {
				continue;
			}
			if ( $p->is_tag_closer() ) {
				if ( 0 === $depth ) {
					$p->set_bookmark( 'end' );
					$s = $p->bookmark_span( 'start' );
					$e = $p->bookmark_span( 'end' );
					return array( $s->start, $e->start + $e->length );
				}
				--$depth;
			} else {
				++$depth;
			}
		}
		throw new Site_Agent_Refusal( "Card \"$ekey\" was not found. Read the page again; it may have changed." );
	}

	/** Inserts a copy of a card right after it. Returns [html, ekey of the copy]. */
	public static function duplicate( string $html, string $ekey ): array {
		$cards = array_column( self::cards( $html ), null, 'card' );
		if ( ! isset( $cards[ $ekey ] ) ) {
			throw new Site_Agent_Refusal( 'Only repeated items (like one card in a row of cards) can be copied.' );
		}
		[ $start, $end ] = self::element_span( $html, $ekey );
		$copy            = substr( $html, $start, $end - $start );
		$new_html        = substr( $html, 0, $end ) . $copy . substr( $html, $end );

		// The copy's key: elements are numbered in document order.
		$elements_before = substr_count( strtolower( substr( $html, 0, $end ) ), '<' ) > 0 ? self::count_elements( substr( $html, 0, $end ) ) : 0;
		return array( $new_html, 'e' . ( $elements_before + 1 ) );
	}

	private static function count_elements( string $html ): int {
		$p = new WP_HTML_Tag_Processor( $html );
		$n = 0;
		while ( $p->next_tag( array( 'tag_closers' => 'skip' ) ) ) {
			++$n;
		}
		return $n;
	}

	/** Removes a card; refuses to remove the last one of its kind. */
	public static function remove( string $html, string $ekey ): string {
		$cards = array_column( self::cards( $html ), null, 'card' );
		if ( ! isset( $cards[ $ekey ] ) ) {
			throw new Site_Agent_Refusal( 'Only repeated items (like one card in a row of cards) can be removed.' );
		}
		if ( $cards[ $ekey ]['of'] < 2 ) {
			throw new Site_Agent_Refusal( 'This is the last one of its kind, so it cannot be removed.' );
		}
		[ $start, $end ] = self::element_span( $html, $ekey );
		return substr( $html, 0, $start ) . substr( $html, $end );
	}
}
