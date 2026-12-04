<?php
/**
 * Inzichten voor het Verymooi-dashboard, zonder cookies en zonder persoonsgegevens: per dag hoe vaak iets gebeurde.
 *
 * Soorten (kolom kind in {prefix}theas_monitor_insights, één rij per dag + soort + naam):
 *   p = bekeken pagina (pad, zonder zoekparameters)   r = herkomst (domein van de verwijzende site, of "direct")
 *   d = apparaat (mobiel, tablet, desktop)            s = zoekopdracht op de website (?s=…)
 *   4 = 404, pagina niet gevonden (pad)               f = formulier verstuurd (naam van het formulier)
 *   k = klik op een contactlink (bellen, e-mail, WhatsApp)
 * Pagina, herkomst, apparaat en zoekopdracht komen mee met het bezoekerssignaal (visits.php, alleen als dat telt);
 * contactklikken met een eigen signaal; 404's en formulieren worden op de server geteld (niet voor robots of ingelogde
 * gebruikers). Het dashboard leest de laatste 35 dagen mee in /status (veld insights: de 25 grootste per soort per dag,
 * en per dag het totaal per soort).
 * Op de website zelf blijven 400 dagen bewaard.
 */

defined( 'ABSPATH' ) || exit;

const THEAS_MONITOR_INSIGHT_KINDS = array( 'p', 'r', 'd', 's', '4', 'f', 'k' );

function theas_monitor_insights_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'theas_monitor_insights';
}

function theas_monitor_insights_install(): void {
	global $wpdb;
	if ( '1' === get_option( 'theas_monitor_insights_db' ) ) {
		return;
	}
	$table = theas_monitor_insights_table();
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$table} ( day DATE NOT NULL, kind CHAR(1) NOT NULL, name VARCHAR(191) NOT NULL, hits INT UNSIGNED NOT NULL DEFAULT 1, PRIMARY KEY ( day, kind, name ) ) " . $wpdb->get_charset_collate() ); // phpcs:ignore -- vaste query
	update_option( 'theas_monitor_insights_db', '1' );
}

/** Eén keer tellen. */
function theas_monitor_insight( string $kind, string $name ): void {
	global $wpdb;
	$name = trim( mb_substr( wp_strip_all_tags( $name ), 0, 191 ) );
	if ( '' === $name || ! in_array( $kind, THEAS_MONITOR_INSIGHT_KINDS, true ) || ! theas_monitor_visits_enabled() ) {
		return;
	}
	theas_monitor_insights_install();
	$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . theas_monitor_insights_table() . ' ( day, kind, name, hits ) VALUES ( %s, %s, %s, 1 ) ON DUPLICATE KEY UPDATE hits = LEAST( hits + 1, 1000000 )', wp_date( 'Y-m-d' ), $kind, $name ) ); // phpcs:ignore -- tabelnaam is vast
	// Eén keer per dag: rijen ouder dan 400 dagen weg.
	if ( get_option( 'theas_monitor_insights_day' ) !== wp_date( 'Y-m-d' ) ) {
		update_option( 'theas_monitor_insights_day', wp_date( 'Y-m-d' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . theas_monitor_insights_table() . ' WHERE day < %s', wp_date( 'Y-m-d', time() - 400 * DAY_IN_SECONDS ) ) ); // phpcs:ignore -- tabelnaam is vast
	}
}

/** Is dit verzoek van een echte bezoeker (geen robot, niet ingelogd)? */
function theas_monitor_insight_human(): bool {
	$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
	return '' !== $agent && ! preg_match( THEAS_MONITOR_BOTS, $agent ) && ! is_user_logged_in();
}

/** Wat het bezoekerssignaal meestuurt (pagina, herkomst, apparaat, zoekopdracht); aangeroepen vanuit visits.php. */
function theas_monitor_insights_from_hit( WP_REST_Request $r ): void {
	$path = (string) $r->get_param( 'p' );
	if ( '' !== $path && '/' === $path[0] ) {
		theas_monitor_insight( 'p', strtok( $path, '?#' ) );
	}
	$ref  = strtolower( (string) $r->get_param( 'r' ) );
	$home = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	$ref  = preg_replace( '/^(www|m|l|lm)\./', '', $ref );
	if ( preg_match( '/^[a-z0-9.-]+$/', $ref ) && $ref !== $home ) {
		theas_monitor_insight( 'r', $ref );
	} elseif ( '' === $ref ) {
		theas_monitor_insight( 'r', 'direct' );
	}
	$device = (string) $r->get_param( 'd' );
	if ( in_array( $device, array( 'mobiel', 'tablet', 'desktop' ), true ) ) {
		theas_monitor_insight( 'd', $device );
	}
	$search = trim( mb_strtolower( (string) $r->get_param( 's' ) ) );
	if ( '' !== $search ) {
		theas_monitor_insight( 's', mb_substr( $search, 0, 60 ) );
	}
}

// 404's (op de server: de pagina "niet gevonden" krijgt geen bezoekersscript).
add_action( 'template_redirect', function () {
	if ( is_404() && theas_monitor_insight_human() ) {
		$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore
		theas_monitor_insight( '4', $path ?: '/' );
	}
}, 99 );

// Formulieren: de bekendste formulierplugins melden zelf dat er iets is verstuurd.
add_action( 'wpcf7_mail_sent', fn( $form ) => theas_monitor_insight( 'f', is_object( $form ) && method_exists( $form, 'title' ) ? $form->title() : 'Contact Form 7' ) );
add_action( 'gform_after_submission', fn( $entry, $form ) => theas_monitor_insight( 'f', (string) ( $form['title'] ?? 'Gravity Forms' ) ), 10, 2 );
add_action( 'wpforms_process_complete', fn( $fields, $entry, $form ) => theas_monitor_insight( 'f', (string) ( $form['settings']['form_title'] ?? 'WPForms' ) ), 10, 3 );
add_action( 'elementor_pro/forms/new_record', fn( $record ) => theas_monitor_insight( 'f', is_object( $record ) ? (string) $record->get_form_settings( 'form_name' ) : 'Elementor-formulier' ) );
add_action( 'ninja_forms_after_submission', fn( $data ) => theas_monitor_insight( 'f', (string) ( $data['settings']['title'] ?? 'Ninja Forms' ) ) );
add_action( 'fluentform/submission_inserted', fn( $id, $data, $form ) => theas_monitor_insight( 'f', is_object( $form ) ? (string) $form->title : 'Fluent Forms' ), 10, 3 );
add_action( 'frm_after_create_entry', function ( $entry_id, $form_id ) {
	$form = class_exists( 'FrmForm' ) ? FrmForm::getOne( $form_id ) : null;
	theas_monitor_insight( 'f', $form && ! empty( $form->name ) ? (string) $form->name : 'Formidable-formulier' );
}, 10, 2 );

/** Voor /status: per dag (laatste 35) per soort de 25 grootste [ naam, aantal ]. */
function theas_monitor_insights(): array {
	global $wpdb;
	theas_monitor_insights_install();
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT day, kind, name, hits FROM ' . theas_monitor_insights_table() . ' WHERE day >= %s ORDER BY day, kind, hits DESC LIMIT 40000', wp_date( 'Y-m-d', time() - 34 * DAY_IN_SECONDS ) ) ); // phpcs:ignore -- tabelnaam is vast
	$days   = array();
	$totals = array();
	foreach ( $rows as $row ) {
		$totals[ $row->day ][ $row->kind ] = ( $totals[ $row->day ][ $row->kind ] ?? 0 ) + (int) $row->hits; // alles, ook buiten de 25
		$list = &$days[ $row->day ][ $row->kind ];
		if ( count( (array) $list ) < 25 ) {
			$list[] = array( (string) $row->name, (int) $row->hits );
		}
		unset( $list );
	}
	return array( 'since' => (string) get_option( 'theas_monitor_insights_since', wp_date( 'Y-m-d' ) ), 'days' => $days, 'totals' => $totals );
}

add_action( 'init', function () {
	if ( ! get_option( 'theas_monitor_insights_since' ) ) {
		update_option( 'theas_monitor_insights_since', wp_date( 'Y-m-d' ), false );
	}
} );
