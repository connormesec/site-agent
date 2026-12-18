<?php
/**
 * "What's wrong with my site?" — read-only checks agents can offer to fix.
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_Audit {

	public static function run( $input = array() ): array {
		$issues = array();
		$user   = get_current_user_id();
		$https  = 0 === strpos( home_url(), 'https://' );
		$year   = (int) gmdate( 'Y' );

		foreach ( Site_Agent_Page_Abilities::editable_posts() as $post ) {
			if ( true !== Site_Agent_Scope::check_post( $user, $post->ID ) ) {
				continue;
			}
			$map  = Site_Agent_Content::read( $post );
			$page = $map['post'];
			$base = array(
				'page'         => $page['title'],
				'post_id'      => $post->ID,
				'page_version' => $page['page_version'],
			);

			foreach ( $map['modules'] as $m ) {
				$emails_shown = array();
				$mailtos      = array();
				foreach ( (array) ( $m['items'] ?? array() ) as $it ) {
					$fix = array( 'target' => $it['id'], 'fix_with' => 'site-agent/update-content' );
					if ( 'link' === $it['kind'] ) {
						if ( '#' === trim( $it['href'] ) || '' === trim( $it['href'] ) ) {
							$issues[] = $base + $fix + array( 'severity' => 'medium', 'message' => sprintf( 'A link on "%s" goes nowhere (%s). %s', $page['title'], $it['href'] ?: 'empty', $it['context'] ) );
						}
						if ( 0 === stripos( $it['href'], 'mailto:' ) ) {
							$mailtos[ $it['id'] ] = strtolower( preg_replace( '/^mailto:|\?.*$/i', '', $it['href'] ) );
						}
					}
					if ( 'image' === $it['kind'] ) {
						if ( $https && 0 === strpos( $it['src'], 'http://' ) ) {
							$issues[] = $base + $fix + array( 'severity' => 'medium', 'message' => sprintf( 'An image on "%s" uses an insecure http:// address and may not show: %s', $page['title'], $it['src'] ) );
						}
						if ( '' === trim( $it['alt'] ) ) {
							$issues[] = $base + $fix + array( 'severity' => 'low', 'message' => sprintf( 'An image on "%s" has no description (alt text) for screen readers and search engines: %s', $page['title'], basename( $it['src'] ) ) );
						}
					}
					if ( 'text' === $it['kind'] ) {
						if ( preg_match( '/(©|&copy;|copyright)\s*(\d{4})(?!\s*[-–]\s*\d)/iu', $it['text'], $mm ) && (int) $mm[2] < $year ) {
							$issues[] = $base + $fix + array( 'severity' => 'low', 'message' => sprintf( 'The copyright year on "%s" says %s.', $page['title'], $mm[2] ) );
						}
						if ( preg_match_all( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $it['text'], $em ) ) {
							foreach ( $em[0] as $e ) {
								$emails_shown[] = strtolower( $e );
							}
						}
						if ( preg_match( '/lorem ipsum|coming soon|tbd\b|placeholder/i', $it['text'] ) ) {
							$issues[] = $base + $fix + array( 'severity' => 'medium', 'message' => sprintf( 'Placeholder text on "%s": "%s"', $page['title'], mb_substr( $it['text'], 0, 80 ) ) );
						}
					}
				}
				foreach ( $mailtos as $id => $addr ) {
					if ( $emails_shown && ! in_array( $addr, $emails_shown, true ) ) {
						$issues[] = $base + array(
							'target'   => $id,
							'fix_with' => 'site-agent/update-content',
							'severity' => 'high',
							'message'  => sprintf( 'On "%s" the email shown (%s) is not where the email link sends (%s).', $page['title'], implode( ', ', array_unique( $emails_shown ) ), $addr ),
						);
					}
				}
			}
		}

		/** Plugins add their own checks (Puck Press: games without scores, placeholder numbers, duplicates...). */
		$issues = array_merge( $issues, (array) apply_filters( 'site_agent_audit', array(), $user ) );

		$rank = array( 'high' => 0, 'medium' => 1, 'low' => 2 );
		usort( $issues, static fn( $a, $b ) => ( $rank[ $a['severity'] ] ?? 3 ) <=> ( $rank[ $b['severity'] ] ?? 3 ) );

		return array(
			'issues' => array_slice( $issues, 0, 60 ),
			'total'  => count( $issues ),
			'tip'    => 'Explain the most important issues to the user in plain words and offer to fix them one at a time.',
		);
	}
}
