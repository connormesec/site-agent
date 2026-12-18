<?php
/**
 * Which link destinations are trusted without asking the user.
 *
 * Changing a link to anywhere else (a classic prompt-injection payload:
 * "change the ticket link to evil.example") needs explicit confirmation.
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_Trust {

	const DEFAULT_DOMAINS = array(
		// Leagues and stats.
		'achahockey.org', 'usphl.com', 'leaguestat.com', 'hockeytech.com', 'pointstreak.com', 'gamesheetstats.com', 'hockeycanada.ca', 'usahockey.com',
		// Tickets, stores, donations.
		'ticketspice.com', 'eventbrite.com', 'square.site', 'squareup.com', 'givebutter.com', 'gofundme.com', 'paypal.com', 'venmo.com',
		// Social and video.
		'instagram.com', 'facebook.com', 'x.com', 'twitter.com', 'tiktok.com', 'youtube.com', 'youtu.be', 'linkedin.com', 'threads.net',
		// Streaming.
		'livebarn.com', 'hockeytv.com', 'flohockey.tv',
		// Forms and maps.
		'google.com', 'docs.google.com', 'forms.gle', 'goo.gl', 'maps.app.goo.gl', 'jotform.com', 'typeform.com',
	);

	public static function domains(): array {
		$own    = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$custom = array_filter( array_map( 'trim', explode( "\n", (string) get_option( 'site_agent_trusted_domains', '' ) ) ) );
		return array_values( array_unique( array_map( 'strtolower', array_merge( array( $own ), self::DEFAULT_DOMAINS, $custom ) ) ) );
	}

	public static function is_trusted_url( string $url ): bool {
		$url = trim( $url );
		if ( '' === $url || '#' === $url[0] || ( '/' === $url[0] && ! str_starts_with( $url, '//' ) ) ) {
			return true; // same-site.
		}
		if ( preg_match( '/^(mailto|tel):/i', $url ) ) {
			return false; // contact details are worth a confirmation.
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false;
		}
		$host = preg_replace( '/^www\./', '', $host );
		foreach ( self::domains() as $domain ) {
			$domain = preg_replace( '/^www\./', '', $domain );
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return true;
			}
		}
		return (bool) apply_filters( 'site_agent_is_trusted_url', false, $url );
	}
}
