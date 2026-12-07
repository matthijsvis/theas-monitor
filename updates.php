<?php
/**
 * Plugins en thema's bijwerken vanuit het dashboard (POST /update, ondertekend zoals elke route van deze plugin).
 *
 * Body: { "plugins": ["map/bestand.php", …], "themes": ["slug", …] }. Alleen wat WordPress zelf als update kent
 * (de transients update_plugins en update_themes) wordt bijgewerkt, met de gewone upgraders van WordPress; actieve
 * plugins blijven actief. Antwoord: per onderdeel gelukt of de fout, en daarna de nieuwe status.
 */

defined( 'ABSPATH' ) || exit;

function theas_monitor_update( WP_REST_Request $request ) {
	$plugins = array_values( array_filter( array_map( 'strval', (array) $request->get_param( 'plugins' ) ) ) );
	$themes  = array_values( array_filter( array_map( 'strval', (array) $request->get_param( 'themes' ) ) ) );
	if ( ! $plugins && ! $themes ) {
		return new WP_Error( 'theas_monitor_nothing', 'Geen plugins of thema\'s opgegeven.', array( 'status' => 400 ) );
	}

	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 300 ); // phpcs:ignore -- downloaden en uitpakken kan even duren
	}
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

	// Zonder directe schrijfrechten (FTP-gegevens nodig) kan het niet vanaf hier.
	if ( 'direct' !== get_filesystem_method() ) {
		return new WP_Error( 'theas_monitor_filesystem', 'WordPress kan hier niet zelf bestanden schrijven (FTP-gegevens nodig); werk bij in wp-admin.', array( 'status' => 409 ) );
	}

	// Verse lijst met beschikbare updates, zodat er niet met een oude stand gewerkt wordt.
	wp_update_plugins();
	wp_update_themes();
	$available_plugins = (array) ( get_site_transient( 'update_plugins' )->response ?? array() );
	$available_themes  = (array) ( get_site_transient( 'update_themes' )->response ?? array() );

	$results = array();
	$todo    = array_values( array_filter( $plugins, fn( $file ) => isset( $available_plugins[ $file ] ) ) );
	foreach ( array_diff( $plugins, $todo ) as $file ) {
		$results[] = array( 'type' => 'plugin', 'id' => $file, 'ok' => false, 'error' => 'Geen update beschikbaar.' );
	}
	if ( $todo ) {
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$done     = (array) $upgrader->bulk_upgrade( $todo );
		foreach ( $todo as $file ) {
			$result    = $done[ $file ] ?? null;
			$results[] = array( 'type' => 'plugin', 'id' => $file, 'ok' => is_array( $result ), 'error' => is_array( $result ) ? '' : theas_monitor_update_error( $result, $skin ) );
		}
	}

	$todo = array_values( array_filter( $themes, fn( $slug ) => isset( $available_themes[ $slug ] ) ) );
	foreach ( array_diff( $themes, $todo ) as $slug ) {
		$results[] = array( 'type' => 'theme', 'id' => $slug, 'ok' => false, 'error' => 'Geen update beschikbaar.' );
	}
	if ( $todo ) {
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Theme_Upgrader( $skin );
		$done     = (array) $upgrader->bulk_upgrade( $todo );
		foreach ( $todo as $slug ) {
			$result    = $done[ $slug ] ?? null;
			$results[] = array( 'type' => 'theme', 'id' => $slug, 'ok' => is_array( $result ), 'error' => is_array( $result ) ? '' : theas_monitor_update_error( $result, $skin ) );
		}
	}

	// Nieuwe stand bewaren, zodat de status meteen klopt.
	wp_clean_plugins_cache( true );
	wp_clean_themes_cache( true );
	wp_update_plugins();
	wp_update_themes();

	return array( 'results' => $results, 'status' => theas_monitor_status() );
}

/** Leesbare fout uit een upgrader-resultaat of de meldingen van de skin. */
function theas_monitor_update_error( $result, WP_Ajax_Upgrader_Skin $skin ): string {
	if ( is_wp_error( $result ) ) {
		return $result->get_error_message();
	}
	$errors = $skin->get_errors();
	if ( $errors->has_errors() ) {
		return $errors->get_error_message();
	}
	return 'Bijwerken mislukt.';
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'theas-monitor/v1', '/update', array(
		'methods'             => 'POST',
		'callback'            => 'theas_monitor_update',
		'permission_callback' => 'theas_monitor_verify',
	) );
} );
