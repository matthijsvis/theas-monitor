<?php
/**
 * Tijdelijk wachtwoord: bij een gebruiker aanvinken dat het wachtwoord tijdelijk is (Gebruikers → bewerken of nieuwe
 * gebruiker). Die gebruiker gaat na het inloggen meteen naar zijn profiel en ziet in wp-admin (ook in de editor) een
 * melding die niet weg te klikken is, tot hij zelf een nieuw wachtwoord instelt (profiel of "Wachtwoord vergeten").
 * Daarna gaat het vinkje vanzelf uit. Verandert een ander het wachtwoord, dan blijft het staan.
 *
 * Het vinkje is alleen zichtbaar en te wijzigen voor de eigenaar (Matthijs). Die herkennen we aan het e-mailadres; de
 * inlognaam verschilt per website. In de code staat alleen de hash van het adres, want de repo is openbaar.
 */

defined( 'ABSPATH' ) || exit;

const THEAS_MONITOR_OWNER_EMAIL = 'ac24b44efe42924afdb3967f474131a833dc6d8264ac5a198b128eb731ced264'; // sha256 van het e-mailadres
const THEAS_MONITOR_TEMP_META   = 'theas_monitor_temp_password';

/** Is de ingelogde gebruiker de eigenaar? */
function theas_monitor_is_owner(): bool {
	$user = wp_get_current_user();
	return $user->exists() && hash_equals( THEAS_MONITOR_OWNER_EMAIL, hash( 'sha256', strtolower( trim( $user->user_email ) ) ) );
}

function theas_monitor_has_temp_password( int $user_id ): bool {
	return (bool) get_user_meta( $user_id, THEAS_MONITOR_TEMP_META, true );
}

/** Het vinkje, op het profiel van een gebruiker en bij een nieuwe gebruiker. */
function theas_monitor_temp_password_field( $user = null ): void {
	if ( ! theas_monitor_is_owner() ) {
		return;
	}
	$checked = $user instanceof WP_User && theas_monitor_has_temp_password( $user->ID );
	?>
	<h2>Tijdelijk wachtwoord</h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row">Wachtwoord</th>
			<td>
				<label for="theas_monitor_temp_password">
					<input type="checkbox" name="theas_monitor_temp_password" id="theas_monitor_temp_password" value="1" <?php checked( $checked ); ?>>
					Deze gebruiker heeft een tijdelijk wachtwoord
				</label>
				<p class="description">Na het inloggen krijgt de gebruiker een melding om een eigen wachtwoord in te stellen. Die blijft staan tot hij dat gedaan heeft; daarna gaat dit vinkje vanzelf uit. Alleen jij ziet deze optie.</p>
			</td>
		</tr>
	</table>
	<?php
}
add_action( 'show_user_profile', 'theas_monitor_temp_password_field' );
add_action( 'edit_user_profile', 'theas_monitor_temp_password_field' );
add_action( 'user_new_form', function ( $context ) {
	if ( 'add-new-user' === $context ) {
		theas_monitor_temp_password_field();
	}
} );

/** Het vinkje opslaan (WordPress heeft de nonce van het formulier dan al gecontroleerd). */
function theas_monitor_temp_password_save( int $user_id ): void {
	if ( ! theas_monitor_is_owner() || ! current_user_can( 'edit_user', $user_id ) ) {
		return;
	}
	if ( ! empty( $_POST['theas_monitor_temp_password'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- gecontroleerd door WordPress
		update_user_meta( $user_id, THEAS_MONITOR_TEMP_META, 1 );
	} else {
		delete_user_meta( $user_id, THEAS_MONITOR_TEMP_META );
	}
}
add_action( 'personal_options_update', 'theas_monitor_temp_password_save' );
add_action( 'edit_user_profile_update', 'theas_monitor_temp_password_save' );
add_action( 'user_register', function ( $user_id ) {
	if ( is_admin() && isset( $_POST['action'] ) && 'createuser' === $_POST['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification -- gecontroleerd door user-new.php
		theas_monitor_temp_password_save( (int) $user_id );
	}
} );

// Zelf een nieuw wachtwoord ingesteld (profiel, WooCommerce-account of via de link): vinkje uit.
add_action( 'profile_update', function ( $user_id, $old_user ) {
	$user = get_userdata( $user_id );
	if ( (int) $user_id === get_current_user_id() && $user && $old_user instanceof WP_User && $old_user->user_pass !== $user->user_pass ) {
		delete_user_meta( $user_id, THEAS_MONITOR_TEMP_META );
	}
}, 10, 2 );
add_action( 'after_password_reset', function ( $user ) {
	delete_user_meta( $user->ID, THEAS_MONITOR_TEMP_META );
} );

// Na het inloggen meteen naar het wachtwoord op het eigen profiel (na het thema, dat ook een bestemming kiest).
add_filter( 'login_redirect', function ( $redirect_to, $requested, $user ) {
	return $user instanceof WP_User && theas_monitor_has_temp_password( $user->ID ) ? admin_url( 'profile.php#password' ) : $redirect_to;
}, 99, 3 );

function theas_monitor_temp_password_text(): string {
	return 'Je gebruikt een tijdelijk wachtwoord. Stel nu een eigen wachtwoord in; deze melding blijft staan tot je dat gedaan hebt.';
}

// De melding in wp-admin, niet weg te klikken. Op het profiel gaat het wachtwoordveld meteen open.
add_action( 'admin_notices', function () {
	if ( ! theas_monitor_has_temp_password( get_current_user_id() ) ) {
		return;
	}
	$profile = 'profile' === ( get_current_screen()->id ?? '' );
	printf(
		'<div class="notice notice-warning"><p><strong>%s</strong>%s</p></div>',
		esc_html( theas_monitor_temp_password_text() ),
		$profile ? '' : ' <a class="button button-primary" style="margin-left:8px" href="' . esc_url( admin_url( 'profile.php#password' ) ) . '">Wachtwoord wijzigen</a>'
	);
	if ( $profile ) {
		echo "<script>window.addEventListener('load',function(){var b=document.querySelector('#password .wp-generate-pw');if(b&&b.offsetParent!==null){b.click();}var p=document.getElementById('password');if(p){p.scrollIntoView({block:'center'});}});</script>\n";
	}
} );

// Ook in de blokeditor, waar gewone meldingen niet verschijnen.
add_action( 'enqueue_block_editor_assets', function () {
	if ( ! theas_monitor_has_temp_password( get_current_user_id() ) ) {
		return;
	}
	wp_register_script( 'theas-monitor-temp-password', '', array( 'wp-data', 'wp-notices', 'wp-dom-ready' ), THEAS_MONITOR_VERSION, true );
	wp_enqueue_script( 'theas-monitor-temp-password' );
	wp_add_inline_script( 'theas-monitor-temp-password', 'wp.domReady(function(){wp.data.dispatch("core/notices").createWarningNotice(' . wp_json_encode( theas_monitor_temp_password_text() ) . ',{id:"theas-monitor-temp-password",isDismissible:false,actions:[{label:"Wachtwoord wijzigen",url:' . wp_json_encode( admin_url( 'profile.php#password' ) ) . '}]});});' );
} );
