<?php
/**
 * Bezoekers tellen, voor het Verymooi-dashboard. Zonder cookies en zonder persoonsgegevens.
 *
 * - Op elke pagina van de website stuurt een klein script (alleen voor bezoekers die niet zijn ingelogd) één signaal
 *   naar POST /theas-monitor/v1/hit. Zo telt het ook als de pagina uit een cache (SiteGround) komt.
 * - Een bezoeker is een anonieme code: een hash van IP-adres en browser met een geheim dat elke dag wisselt en daarna
 *   weg is. Dezelfde bezoeker telt dus één keer per dag; elke geladen pagina telt als paginaweergave.
 * - Unieke bezoekers per maand en per week (zoals in de rapporten van het dashboard): de browser onthoudt alleen de datum
 *   van zijn vorige getelde bezoek (localStorage, geen code of cookie) en stuurt die mee. Was dat in een eerdere maand
 *   (of week), dan telt hij vandaag als nieuw voor deze maand (of week). Opgeteld per maand is dat het aantal unieke
 *   bezoekers, ook als iemand op vijf dagen langskomt of van IP-adres wisselt.
 * - Robots (Google, Lighthouse, monitors, …) tellen niet mee, net als ingelogde gebruikers en de wachtwoordpagina.
 *   Een browser waarin ooit een beheerder of redacteur (edit_posts) heeft ingelogd telt ook daarna niet mee: eigen
 *   bezoeken horen niet in de cijfers. Hetzelfde zonder in te loggen: open eenmalig ?niet-tellen=1 in die browser
 *   (?wel-tellen=1 zet het terug). Een pagina in een achtergrondtabblad telt pas als hij echt bekeken wordt.
 * - Codes van vandaag staan in de tabel {prefix}theas_monitor_visits; na de dag blijven alleen de totalen over
 *   (optie theas_monitor_visits: dag => [ bezoekers, paginaweergaven, nieuw deze maand, nieuw deze week ]).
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
	$version = (string) get_option( 'theas_monitor_visits_db' );
	if ( '2' === $version ) {
		return;
	}
	$table = theas_monitor_visits_table();
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$table} ( day DATE NOT NULL, hash CHAR(16) NOT NULL, views INT UNSIGNED NOT NULL DEFAULT 1, m TINYINT UNSIGNED NOT NULL DEFAULT 0, w TINYINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY ( day, hash ) ) " . $wpdb->get_charset_collate() ); // phpcs:ignore -- vaste query
	if ( '1' === $version && ! $wpdb->get_var( "SHOW COLUMNS FROM {$table} LIKE 'm'" ) ) { // tabel uit 1.10 en eerder: kolommen voor nieuw deze maand/week erbij
		$wpdb->query( "ALTER TABLE {$table} ADD COLUMN m TINYINT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN w TINYINT UNSIGNED NOT NULL DEFAULT 0" ); // phpcs:ignore -- vaste query
	}
	update_option( 'theas_monitor_visits_db', '2' );
	if ( ! get_option( 'theas_monitor_visits_since' ) ) {
		update_option( 'theas_monitor_visits_since', wp_date( 'Y-m-d' ), false );
	}
}

/** Afgelopen dagen samenvatten tot totalen en hun codes weggooien. Twee keer tegelijk draaien kan geen kwaad. */
function theas_monitor_visits_roll(): void {
	global $wpdb;
	$today = wp_date( 'Y-m-d' );
	if ( get_option( 'theas_monitor_visits_day' ) === $today || '2' !== get_option( 'theas_monitor_visits_db' ) ) {
		return;
	}
	update_option( 'theas_monitor_visits_day', $today );
	$table = theas_monitor_visits_table();
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT day, COUNT(*) AS visitors, SUM( views ) AS views, SUM( m ) AS m, SUM( w ) AS w FROM {$table} WHERE day < %s GROUP BY day", $today ) ); // phpcs:ignore -- tabelnaam is vast
	if ( $rows ) {
		$days = (array) get_option( 'theas_monitor_visits', array() );
		foreach ( $rows as $row ) {
			$old                = $days[ $row->day ] ?? array( 0, 0, 0, 0 );
			$days[ $row->day ] = array( max( (int) $old[0], (int) $row->visitors ), max( (int) $old[1], (int) $row->views ), max( (int) ( $old[2] ?? 0 ), (int) $row->m ), max( (int) ( $old[3] ?? 0 ), (int) $row->w ) );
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

/**
 * Is dit bezoek het eerste van deze browser in deze maand en in deze week? $last = de datum (jjjj-mm-dd) van zijn vorige
 * getelde bezoek, zoals de browser die onthoudt; leeg of ongeldig = nooit eerder (of geen opslag, zoals in een privévenster).
 */
function theas_monitor_visits_new( string $last, string $today ): array {
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $last ) || $last > $today ) {
		return array( 1, 1 );
	}
	$week = fn( string $d ) => gmdate( 'o-W', strtotime( $d . ' 12:00:00 UTC' ) );
	return array( substr( $last, 0, 7 ) !== substr( $today, 0, 7 ) ? 1 : 0, $week( $last ) !== $week( $today ) ? 1 : 0 );
}

/** Eén paginaweergave tellen; true als hij geteld is (geen robot, niet van een andere site, tellen staat aan). */
function theas_monitor_visits_hit( string $last = '' ): bool {
	global $wpdb;
	$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
	if ( ! theas_monitor_visits_enabled() || '' === $agent || preg_match( THEAS_MONITOR_BOTS, $agent ) ) {
		return false;
	}
	// Alleen signalen vanaf de website zelf (met of zonder www).
	$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ), PHP_URL_HOST ) : '';
	$home   = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	if ( $origin && preg_replace( '/^www\./', '', strtolower( $origin ) ) !== preg_replace( '/^www\./', '', strtolower( $home ) ) ) {
		return false;
	}
	theas_monitor_visits_install();
	theas_monitor_visits_roll();
	$day       = wp_date( 'Y-m-d' );
	$hash      = substr( hash_hmac( 'sha256', theas_monitor_visitor_ip() . '|' . $agent, theas_monitor_visits_salt( $day ) ), 0, 16 );
	[ $m, $w ] = theas_monitor_visits_new( $last, $day );
	$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . theas_monitor_visits_table() . ' ( day, hash, views, m, w ) VALUES ( %s, %s, 1, %d, %d ) ON DUPLICATE KEY UPDATE views = LEAST( views + 1, 10000 ), m = GREATEST( m, VALUES( m ) ), w = GREATEST( w, VALUES( w ) )', $day, $hash, $m, $w ) ); // phpcs:ignore -- tabelnaam is vast
	return true;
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
	$now   = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS visitors, COALESCE( SUM( views ), 0 ) AS views, COALESCE( SUM( m ), 0 ) AS m, COALESCE( SUM( w ), 0 ) AS w FROM ' . theas_monitor_visits_table() . ' WHERE day = %s', $today ) ); // phpcs:ignore -- tabelnaam is vast
	$days[ $today ] = array( (int) ( $now->visitors ?? 0 ), (int) ( $now->views ?? 0 ), (int) ( $now->m ?? 0 ), (int) ( $now->w ?? 0 ) );
	$rows = array();
	foreach ( $days as $day => $row ) {
		// [ dag, bezoekers, paginaweergaven ] en vanaf 1.11.0 ook [ nieuw deze maand, nieuw deze week ] (dagen daarvoor niet).
		$rows[] = isset( $row[2], $row[3] ) ? array( (string) $day, (int) $row[0], (int) $row[1], (int) $row[2], (int) $row[3] ) : array( (string) $day, (int) $row[0], (int) $row[1] );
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
		'callback'            => function ( WP_REST_Request $r ) {
			// Klik op een contactlink (insights.php): alleen tellen, geen paginaweergave.
			$click = array( 'tel' => 'Bellen', 'mail' => 'E-mail', 'wa' => 'WhatsApp' )[ (string) $r->get_param( 'k' ) ] ?? '';
			if ( $click ) {
				if ( theas_monitor_insight_human() ) {
					theas_monitor_insight( 'k', $click );
				}
				return new WP_REST_Response( null, 204 );
			}
			if ( theas_monitor_visits_hit( substr( (string) $r->get_param( 'last' ), 0, 10 ) ) ) {
				theas_monitor_insights_from_hit( $r ); // pagina, herkomst, apparaat, zoekopdracht
			}
			return new WP_REST_Response( null, 204 );
		},
	) );
} );

/** Beheerders en redacteuren: deze browser voortaan niet meer tellen (ook als ze later uitgelogd kijken). */
function theas_monitor_visits_mark_own(): void {
	if ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) {
		echo "<script>try{localStorage.setItem('theas_monitor_own','1')}catch(e){}</script>\n";
	}
}
add_action( 'admin_footer', 'theas_monitor_visits_mark_own' );

// Het script: één signaal (sendBeacon) zodra de pagina echt te zien is; niet voor robots, vooraf geladen pagina's,
// ingelogde gebruikers of browsers van beheerders. Het stuurt de datum van het vorige getelde bezoek mee (zie boven).
add_action( 'wp_footer', function () {
	if ( is_user_logged_in() ) {
		theas_monitor_visits_mark_own();
		return;
	}
	if ( is_admin() || is_feed() || is_preview() || is_customize_preview() || is_404() || ! theas_monitor_visits_enabled() ) {
		return;
	}
	$url = wp_json_encode( rest_url( 'theas-monitor/v1/hit' ) );
	// nowprocket en de andere kenmerken: optimalisatieplugins (WP Rocket, Autoptimize, LiteSpeed, Cloudflare) laten het
	// script dan staan; anders draait het pas na een klik of scroll en tellen bezoekers die meteen weggaan niet mee.
	// Leesbaar: ?niet-tellen=1 / ?wel-tellen=1 zet of wist de eigen browser; if(robot of eigen browser) stop; last = vorige datum; zodra zichtbaar: vandaag bewaren en last meesturen,
	// met pagina (p), herkomst (r), apparaat (d) en zoekopdracht (s). Klik op tel:, mailto: of WhatsApp: signaal met k.
	echo "<script nowprocket data-no-optimize=\"1\" data-no-defer=\"1\" data-cfasync=\"false\">(function(){var n=navigator,d=document,u={$url},k='theas_monitor_last',l='',t;if(n.webdriver||/bot|crawl|spider|lighthouse|headless/i.test(n.userAgent))return;try{var L=localStorage,S=location.search;if(/[?&]niet-tellen=1/.test(S))L.setItem('theas_monitor_own','1');if(/[?&]wel-tellen=1/.test(S))L.removeItem('theas_monitor_own');if(L.getItem('theas_monitor_own'))return;l=L.getItem(k)||'';}catch(e){}function q(b){try{if(!(n.sendBeacon&&n.sendBeacon(u,new Blob([b],{type:'application/x-www-form-urlencoded'}))))fetch(u,{method:'POST',keepalive:true,headers:{'Content-Type':'application/x-www-form-urlencoded'},body:b});}catch(e){}}d.addEventListener('click',function(e){var a=e.target.closest&&e.target.closest('a[href]');if(!a)return;var h=a.getAttribute('href')||'',k=/^tel:/i.test(h)?'tel':/^mailto:/i.test(h)?'mail':/(wa\\.me|whatsapp\\.com)/i.test(h)?'wa':'';if(k)q('k='+k);},true);function s(){var w=window.innerWidth||0,r='';try{r=d.referrer?new URL(d.referrer).hostname:''}catch(e){}var b='last='+encodeURIComponent(l)+'&p='+encodeURIComponent(location.pathname)+'&r='+encodeURIComponent(r)+'&d='+(w<768?'mobiel':w<1100?'tablet':'desktop')+'&s='+encodeURIComponent(new URLSearchParams(location.search).get('s')||''),t=new Date();try{localStorage.setItem(k,t.getFullYear()+'-'+('0'+(t.getMonth()+1)).slice(-2)+'-'+('0'+t.getDate()).slice(-2));}catch(e){}q(b);}if(d.visibilityState!=='visible'){d.addEventListener('visibilitychange',function f(){if(d.visibilityState==='visible'){d.removeEventListener('visibilitychange',f);s();}});}else{s();}})();</script>\n"; // phpcs:ignore -- vaste tekst, adres via wp_json_encode
}, 100 );
