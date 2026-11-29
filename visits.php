<?php
/**
 * Bezoekers tellen, voor het Verymooi-dashboard. Zonder cookies en zonder persoonsgegevens.
 *
 * - Op elke pagina van de website stuurt een klein script (alleen voor bezoekers die niet zijn ingelogd) één signaal
 *   naar POST /theas-monitor/v1/hit. Zo telt het ook als de pagina uit een cache (SiteGround) komt.
 * - Een bezoeker is een anonieme code: een hash van IP-adres en browser met een geheim dat elke dag wisselt en daarna
 *   weg is. Dezelfde bezoeker telt dus één keer per dag; elke geladen pagina telt als paginaweergave.
 * - Robots (Google, Lighthouse, monitors, …) tellen niet mee, net als ingelogde gebruikers en de wachtwoordpagina.
 * - Codes van vandaag staan in de tabel {prefix}theas_monitor_visits; na de dag blijven alleen de totalen over
 *   (optie theas_monitor_visits: dag => [ bezoekers, paginaweergaven ]).
 * - Het dashboard leest de laatste 35 dagen mee in /status (veld visits) en bewaart zelf de hele geschiedenis.
 * De route /hit is openbaar (alleen een teller ophogen); alle andere routes vragen een handtekening.
 */

defined( 'ABSPATH' ) || exit;

const THEAS_MONITOR_VISITS_DAYS = 35;   // dagen in /status
const THEAS_MONITOR_VISITS_KEEP = 1100; // dagen aan totalen op de website zelf (± 3 jaar)
const THEAS_MONITOR_BOTS        = '/bot|crawl|spider|slurp|mediapartners|facebookexternalhit|embedly|preview|headless|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|curl|wget|python|java\/|go-http|httpclient|okhttp|axios|node-fetch|php\/|wordpress|scan|check/i';

function theas_monitor_visits_enabled(): bool {
	return (bool) get_option( 'theas_monitor_count', 1 ) && apply_filters( 'theas_monitor_count', true );
}

function theas_monitor_visits_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'theas_monitor_visits';
}

/** De tabel met codes van vandaag aanmaken (één keer; updates via GitHub draaien geen activatie). */
function theas_monitor_visits_install(): void {
	global $wpdb;
	if ( '1' === get_option( 'theas_monitor_visits_db' ) ) {
		return;
	}
	$table = theas_monitor_visits_table();
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$table} ( day DATE NOT NULL, hash CHAR(16) NOT NULL, views INT UNSIGNED NOT NULL DEFAULT 1, PRIMARY KEY ( day, hash ) ) " . $wpdb->get_charset_collate() ); // phpcs:ignore -- vaste query
	update_option( 'theas_monitor_visits_db', '1' );
	if ( ! get_option( 'theas_monitor_visits_since' ) ) {
		update_option( 'theas_monitor_visits_since', wp_date( 'Y-m-d' ), false );
	}
}

/** Afgelopen dagen samenvatten tot totalen en hun codes weggooien. Twee keer tegelijk draaien kan geen kwaad. */
function theas_monitor_visits_roll(): void {
	global $wpdb;
	$today = wp_date( 'Y-m-d' );
	if ( get_option( 'theas_monitor_visits_day' ) === $today || '1' !== get_option( 'theas_monitor_visits_db' ) ) {
		return;
	}
	update_option( 'theas_monitor_visits_day', $today );
	$table = theas_monitor_visits_table();
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT day, COUNT(*) AS visitors, SUM( views ) AS views FROM {$table} WHERE day < %s GROUP BY day", $today ) ); // phpcs:ignore -- tabelnaam is vast
	if ( $rows ) {
		$days = (array) get_option( 'theas_monitor_visits', array() );
		foreach ( $rows as $row ) {
			$old                = $days[ $row->day ] ?? array( 0, 0 );
			$days[ $row->day ] = array( max( (int) $old[0], (int) $row->visitors ), max( (int) $old[1], (int) $row->views ) );
		}
		ksort( $days );
		update_option( 'theas_monitor_visits', array_slice( $days, -THEAS_MONITOR_VISITS_KEEP, null, true ), false );
	}
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day < %s", $today ) ); // phpcs:ignore -- tabelnaam is vast
}

/** Het IP-adres van de bezoeker; achter een proxy (privé-adres) het eerste adres uit X-Forwarded-For. */
function theas_monitor_visitor_ip(): string {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP' ) as $header ) {
			$first = isset( $_SERVER[ $header ] ) ? trim( explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) )[0] ) : '';
			if ( filter_var( $first, FILTER_VALIDATE_IP ) ) {
				return $first;
			}
		}
	}
	return $ip;
}

/** Het geheim van vandaag; dat van gisteren wordt overschreven, zodat codes niet terug te rekenen zijn. */
function theas_monitor_visits_salt( string $day ): string {
	$salt = (array) get_option( 'theas_monitor_visits_salt', array() );
	if ( ( $salt['day'] ?? '' ) !== $day || empty( $salt['salt'] ) ) {
		$salt = array( 'day' => $day, 'salt' => wp_generate_password( 32, false, false ) );
		update_option( 'theas_monitor_visits_salt', $salt );
	}
	return $salt['salt'];
}

/** Eén paginaweergave tellen. */
function theas_monitor_visits_hit(): void {
	global $wpdb;
	$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
	if ( ! theas_monitor_visits_enabled() || '' === $agent || preg_match( THEAS_MONITOR_BOTS, $agent ) ) {
		return;
	}
	// Alleen signalen vanaf de website zelf (met of zonder www).
	$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ), PHP_URL_HOST ) : '';
	$home   = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	if ( $origin && preg_replace( '/^www\./', '', strtolower( $origin ) ) !== preg_replace( '/^www\./', '', strtolower( $home ) ) ) {
		return;
	}
	theas_monitor_visits_install();
	theas_monitor_visits_roll();
	$day  = wp_date( 'Y-m-d' );
	$hash = substr( hash_hmac( 'sha256', theas_monitor_visitor_ip() . '|' . $agent, theas_monitor_visits_salt( $day ) ), 0, 16 );
	$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . theas_monitor_visits_table() . ' ( day, hash, views ) VALUES ( %s, %s, 1 ) ON DUPLICATE KEY UPDATE views = LEAST( views + 1, 10000 )', $day, $hash ) ); // phpcs:ignore -- tabelnaam is vast
}

/**
 * Voor /status: sinds wanneer er geteld wordt en per dag [ 'jjjj-mm-dd', bezoekers, paginaweergaven ] van de laatste
 * dagen, met vandaag (tot nu toe) als laatste.
 */
function theas_monitor_visits(): array {
	global $wpdb;
	theas_monitor_visits_install();
	theas_monitor_visits_roll();
	$today = wp_date( 'Y-m-d' );
	$days  = array_slice( (array) get_option( 'theas_monitor_visits', array() ), -THEAS_MONITOR_VISITS_DAYS, null, true );
	$now   = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS visitors, COALESCE( SUM( views ), 0 ) AS views FROM ' . theas_monitor_visits_table() . ' WHERE day = %s', $today ) ); // phpcs:ignore -- tabelnaam is vast
	$days[ $today ] = array( (int) ( $now->visitors ?? 0 ), (int) ( $now->views ?? 0 ) );
	$rows = array();
	foreach ( $days as $day => $row ) {
		$rows[] = array( (string) $day, (int) $row[0], (int) $row[1] );
	}
	return array(
		'enabled' => theas_monitor_visits_enabled(),
		'since'   => (string) get_option( 'theas_monitor_visits_since', $today ),
		'days'    => $rows,
	);
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'theas-monitor/v1', '/hit', array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true', // openbaar: hoogt alleen een teller op
		'callback'            => function () {
			theas_monitor_visits_hit();
			return new WP_REST_Response( null, 204 );
		},
	) );
} );

// Het script: na het laden één signaal (sendBeacon), niet voor robots, vooraf geladen pagina's of ingelogde gebruikers.
add_action( 'wp_footer', function () {
	if ( is_user_logged_in() || is_admin() || is_feed() || is_preview() || is_customize_preview() || is_404() || ! theas_monitor_visits_enabled() ) {
		return;
	}
	$url = wp_json_encode( rest_url( 'theas-monitor/v1/hit' ) );
	// nowprocket en de andere kenmerken: optimalisatieplugins (WP Rocket, Autoptimize, LiteSpeed, Cloudflare) laten het
	// script dan staan; anders draait het pas na een klik of scroll en tellen bezoekers die meteen weggaan niet mee.
	echo "<script nowprocket data-no-optimize=\"1\" data-no-defer=\"1\" data-cfasync=\"false\">(function(){var n=navigator,d=document,u={$url};if(n.webdriver||/bot|crawl|spider|lighthouse|headless/i.test(n.userAgent))return;function s(){try{if(!(n.sendBeacon&&n.sendBeacon(u)))fetch(u,{method:'POST',keepalive:true});}catch(e){}}if(d.visibilityState==='prerender'){d.addEventListener('visibilitychange',function f(){if(d.visibilityState!=='prerender'){d.removeEventListener('visibilitychange',f);s();}});}else{s();}})();</script>\n"; // phpcs:ignore -- vaste tekst, adres via wp_json_encode
}, 100 );
