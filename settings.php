<?php
/**
 * Instellingen → Verymooi Monitor. Bovenaan de naam van de website en hoe het ervoor staat (koppeling, afscherming,
 * bezoekers), daaronder tabbladen: Koppeling, Afschermen, Beheermenu, Meldingen en Bezoekers. Elk tabblad heeft een
 * eigen formulier en slaat alleen zijn eigen instellingen op (bij load-…, daarna terug naar het tabblad).
 * Opmaak in assets/settings.css.
 */

defined( 'ABSPATH' ) || exit;

const THEAS_MONITOR_TABS = array(
	'koppeling'  => 'Koppeling',
	'afschermen' => 'Afschermen',
	'menu'       => 'Beheermenu',
	'meldingen'  => 'Meldingen',
	'bezoekers'  => 'Bezoekers',
);

add_action( 'admin_menu', function () {
	$hook = add_options_page( 'Verymooi Monitor', 'Verymooi Monitor', 'manage_options', 'theas-monitor', 'theas_monitor_settings_page' );
	if ( $hook ) {
		add_action( 'load-' . $hook, 'theas_monitor_settings_save' );
	}
} );

add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( 'settings_page_theas-monitor' === $hook ) {
		wp_enqueue_style( 'theas-monitor-settings', plugin_dir_url( THEAS_MONITOR_FILE ) . 'assets/settings.css', array(), THEAS_MONITOR_VERSION );
	}
} );

add_filter( 'plugin_action_links_' . plugin_basename( THEAS_MONITOR_FILE ), function ( array $links ) {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=theas-monitor' ) ) . '">Instellingen</a>' );
	return $links;
} );

add_filter( 'removable_query_args', function ( array $args ) {
	$args[] = 'vm';
	return $args;
} );

function theas_monitor_settings_tab(): string {
	$tab = sanitize_key( $_REQUEST['tab'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification -- alleen kiezen welk tabblad
	return isset( THEAS_MONITOR_TABS[ $tab ] ) ? $tab : 'koppeling';
}

/* ---------- Opslaan ---------- */

function theas_monitor_settings_save(): void {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST['theas_monitor_tab'] ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$tab = sanitize_key( $_POST['theas_monitor_tab'] );
	if ( ! isset( THEAS_MONITOR_TABS[ $tab ] ) ) {
		return;
	}
	check_admin_referer( 'theas_monitor_' . $tab );
	$on   = fn( $name ) => ! empty( $_POST[ $name ] );
	$code = 'opgeslagen';

	switch ( $tab ) {
		case 'koppeling':
			update_option( 'theas_monitor_sso', $on( 'sso' ) ? 1 : 0, false );
			update_option( 'theas_monitor_user', absint( $_POST['user'] ?? 0 ), false );
			if ( $on( 'renew' ) ) {
				theas_monitor_secret( true );
				delete_option( 'theas_monitor_contact' );
				$code = 'geheim';
			}
			break;

		case 'afschermen':
			$saved = theas_monitor_gate_save( array(
				'enabled'  => $on( 'gate' ),
				'admins'   => $on( 'gate_admins' ),
				'users'    => $on( 'gate_users' ),
				'feeds'    => $on( 'gate_feeds' ),
				'rest'     => $on( 'gate_rest' ),
				'ips'      => sanitize_textarea_field( wp_unslash( $_POST['gate_ips'] ?? '' ) ),
				'remember' => $on( 'gate_remember' ),
				'days'     => max( 1, absint( $_POST['gate_days'] ?? 14 ) ),
			), wp_unslash( $_POST['gate_password'] ?? '' ) ); // phpcs:ignore -- wachtwoorden niet opschonen
			$code  = $saved ? $code : 'wachtwoord';
			break;

		case 'menu':
			if ( ! theas_monitor_overig_enabled() ) {
				break;
			}
			if ( $on( 'menu_reset' ) ) {
				delete_option( 'theas_monitor_menu' );
				$code = 'standaard';
				break;
			}
			// Alleen menu-items die er echt zijn; bewaard wordt alleen wat afwijkt van de standaard.
			$top     = array_map( 'strval', wp_unslash( (array) ( $_POST['menu_top'] ?? array() ) ) );
			$choices = theas_monitor_menu_choices();
			foreach ( theas_monitor_menu_items() as $item ) {
				$visible = in_array( $item['slug'], $top, true );
				if ( $visible === $item['default'] ) {
					unset( $choices[ $item['slug'] ] );
				} else {
					$choices[ $item['slug'] ] = $visible ? 1 : 0;
				}
			}
			update_option( 'theas_monitor_menu', $choices );
			break;

		case 'meldingen':
			update_option( 'theas_monitor_feedback', array( 'button' => $on( 'feedback_button' ), 'widget' => $on( 'feedback_widget' ) ) );
			break;

		case 'bezoekers':
			update_option( 'theas_monitor_count', $on( 'count' ) ? 1 : 0, false );
			break;
	}

	wp_safe_redirect( add_query_arg( array( 'page' => 'theas-monitor', 'tab' => $tab, 'vm' => $code ), admin_url( 'options-general.php' ) ) );
	exit;
}

/* ---------- Onderdelen ---------- */

/** Een schakelaar (een checkbox die eruitziet als een schuifje) met titel en uitleg. */
function theas_monitor_switch( string $name, bool $on, string $title, string $help = '', bool $disabled = false ): void {
	printf(
		'<label class="vm-switch"><input type="checkbox" role="switch" name="%s" value="1"%s%s><span class="vm-switch__text"><strong>%s</strong>%s</span></label>',
		esc_attr( $name ),
		checked( $on, true, false ),
		disabled( $disabled, true, false ),
		wp_kses_post( $title ),
		$help ? '<small>' . wp_kses_post( $help ) . '</small>' : ''
	);
}

function theas_monitor_card_open( string $title, string $intro = '', string $class = '' ): void {
	printf( '<section class="vm-card %s"><header class="vm-card__head"><h2>%s</h2>%s</header><div class="vm-card__body">', esc_attr( $class ), esc_html( $title ), $intro ? '<p>' . wp_kses_post( $intro ) . '</p>' : '' );
}

function theas_monitor_card_close(): void {
	echo '</div></section>';
}

/** "3 minuten geleden", altijd in het Nederlands (human_time_diff volgt de taal van de website). */
function theas_monitor_ago( int $time ): string {
	$diff = max( 0, time() - $time );
	if ( $diff < MINUTE_IN_SECONDS ) {
		return 'zojuist';
	}
	foreach ( array( array( DAY_IN_SECONDS, 'dag', 'dagen' ), array( HOUR_IN_SECONDS, 'uur', 'uur' ), array( MINUTE_IN_SECONDS, 'minuut', 'minuten' ) ) as $unit ) {
		$count = (int) floor( $diff / $unit[0] );
		if ( $count >= 1 ) {
			return $count . ' ' . ( 1 === $count ? $unit[1] : $unit[2] ) . ' geleden';
		}
	}
	return 'zojuist';
}

/** Hoe het ervoor staat, voor de kop: [ tabblad, toestand (ok, warn, off), tekst ]. */
function theas_monitor_settings_status(): array {
	$contact = (int) get_option( 'theas_monitor_contact' );
	if ( ! $contact ) {
		$link = array( 'koppeling', 'off', 'Nog geen contact met het dashboard' );
	} elseif ( time() - $contact > DAY_IN_SECONDS ) {
		$link = array( 'koppeling', 'warn', 'Laatste contact ' . theas_monitor_ago( $contact ) );
	} else {
		$link = array( 'koppeling', 'ok', 'Gekoppeld · contact ' . theas_monitor_ago( $contact ) );
	}
	$gate = theas_monitor_gate_settings();
	return array(
		$link,
		$gate['enabled'] ? array( 'afschermen', 'warn', 'Afgeschermd met een wachtwoord' ) : array( 'afschermen', 'ok', 'Openbaar' ),
		theas_monitor_visits_enabled() ? array( 'bezoekers', 'ok', 'Bezoekers tellen aan' ) : array( 'bezoekers', 'off', 'Bezoekers tellen uit' ),
	);
}

/** Pictogram van een menu-item: dashicon, SVG (data-URI) of afbeelding. */
function theas_monitor_menu_icon( string $icon ): string {
	if ( 0 === strpos( $icon, 'dashicons-' ) ) {
		return '<span class="dashicons ' . esc_attr( $icon ) . '"></span>';
	}
	if ( 0 === strpos( $icon, 'data:image/' ) ) {
		return '<span class="vm-menu__svg" style="background-image:url(\'' . esc_attr( $icon ) . '\')"></span>';
	}
	if ( preg_match( '#^https?://#', $icon ) ) {
		return '<img src="' . esc_url( $icon ) . '" alt="" width="20" height="20">';
	}
	return '<span class="dashicons dashicons-admin-generic"></span>';
}

/* ---------- Pagina ---------- */

function theas_monitor_settings_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$tab     = theas_monitor_settings_tab();
	$code    = sanitize_key( $_GET['vm'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification -- alleen een melding
	$notices = array(
		'opgeslagen' => array( 'success', 'Opgeslagen.' ),
		'standaard'  => array( 'success', 'Het beheermenu staat weer op de standaardinstelling.' ),
		'geheim'     => array( 'warning', 'Nieuw geheim aangemaakt. Plak de nieuwe koppelcode in het dashboard (Monitor koppelen).' ),
		'wachtwoord' => array( 'error', 'Kies een wachtwoord om de website af te schermen. De afscherming is niet ingeschakeld; de andere instellingen zijn opgeslagen.' ),
	);
	$icon    = get_site_icon_url( 96 );
	?>
	<div class="wrap vm">
		<header class="vm-head">
			<span class="vm-head__mark"><?php echo $icon ? '<img src="' . esc_url( $icon ) . '" alt="">' : esc_html( theas_monitor_site_letter() ); ?></span>
			<div class="vm-head__title">
				<h1>Verymooi Monitor</h1>
				<p><?php echo esc_html( theas_monitor_site_name() ); ?> · <?php echo esc_html( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ); ?></p>
			</div>
			<span class="vm-head__version">Versie <?php echo esc_html( THEAS_MONITOR_VERSION ); ?></span>
			<ul class="vm-head__status">
				<?php foreach ( theas_monitor_settings_status() as $status ) : ?>
					<li><a class="vm-pill vm-pill--<?php echo esc_attr( $status[1] ); ?>" href="<?php echo esc_url( add_query_arg( array( 'page' => 'theas-monitor', 'tab' => $status[0] ), admin_url( 'options-general.php' ) ) ); ?>"><?php echo esc_html( $status[2] ); ?></a></li>
				<?php endforeach; ?>
			</ul>
		</header>
		<hr class="wp-header-end">
		<?php if ( isset( $notices[ $code ] ) ) : ?>
			<div class="notice notice-<?php echo esc_attr( $notices[ $code ][0] ); ?> is-dismissible"><p><?php echo esc_html( $notices[ $code ][1] ); ?></p></div>
		<?php endif; ?>

		<nav class="vm-tabs" aria-label="Onderdelen">
			<?php foreach ( THEAS_MONITOR_TABS as $key => $label ) : ?>
				<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'theas-monitor', 'tab' => $key ), admin_url( 'options-general.php' ) ) ); ?>" class="vm-tabs__tab"<?php echo $key === $tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</nav>

		<form method="post" action="<?php echo esc_url( add_query_arg( array( 'page' => 'theas-monitor', 'tab' => $tab ), admin_url( 'options-general.php' ) ) ); ?>" class="vm-form">
			<?php wp_nonce_field( 'theas_monitor_' . $tab ); ?>
			<input type="hidden" name="theas_monitor_tab" value="<?php echo esc_attr( $tab ); ?>">
			<?php call_user_func( 'theas_monitor_settings_tab_' . $tab ); ?>
		</form>
	</div>
	<?php
}

function theas_monitor_settings_save_bar( string $extra = '' ): void {
	echo '<div class="vm-actions">' . $extra; // phpcs:ignore -- vaste knoppen
	submit_button( 'Opslaan', 'primary', 'submit', false );
	echo '</div>';
}

/* ---------- Tabbladen ---------- */

function theas_monitor_settings_tab_koppeling(): void {
	$contact = (int) get_option( 'theas_monitor_contact' );
	$admins  = get_users( array( 'role' => 'administrator', 'orderby' => 'display_name' ) );
	$chosen  = theas_monitor_login_user();

	theas_monitor_card_open( 'Koppelcode', 'Plak deze code in het Verymooi-dashboard bij de website (<em>Monitor koppelen</em>). Behandel hem als een wachtwoord.' );
	?>
	<div class="vm-code">
		<textarea readonly rows="3" class="code" id="vm-pair" onclick="this.select()"><?php echo esc_textarea( theas_monitor_pair_code() ); ?></textarea>
		<button type="button" class="button" onclick="var t=document.getElementById('vm-pair'),b=this;t.select();(navigator.clipboard?navigator.clipboard.writeText(t.value):Promise.reject()).catch(function(){document.execCommand('copy');}).finally(function(){b.textContent='Gekopieerd';setTimeout(function(){b.textContent='Kopiëren';},2000);});">Kopiëren</button>
	</div>
	<p class="vm-note"><?php echo $contact ? esc_html( 'Laatste opvraag door het dashboard: ' . theas_monitor_ago( $contact ) . ' (' . wp_date( 'j F Y, H:i', $contact ) . ').' ) : 'Het dashboard heeft deze website nog niet opgevraagd sinds deze versie. Dat gebeurt elk kwartier zodra de koppeling werkt.'; ?></p>
	<?php
	theas_monitor_card_close();

	theas_monitor_card_open( 'Inloggen vanuit het dashboard' );
	?>
	<div class="vm-row"><?php theas_monitor_switch( 'sso', (bool) get_option( 'theas_monitor_sso', 1 ), 'Direct inloggen toestaan', 'Het dashboard mag een eenmalige inloglink aanvragen (één minuut geldig, werkt één keer).' ); ?></div>
	<div class="vm-row vm-row--field">
		<div class="vm-row__label"><label for="theas-monitor-user">Inloggen als</label><small>Voor Verymooi. Klanten loggen vanuit hun eigen omgeving in als hun eigen gebruiker.</small></div>
		<div class="vm-row__field">
			<select name="user" id="theas-monitor-user">
				<?php foreach ( $admins as $admin ) : ?>
					<option value="<?php echo (int) $admin->ID; ?>" <?php selected( $chosen && $chosen->ID === $admin->ID ); ?>><?php echo esc_html( $admin->display_name . ' (' . $admin->user_login . ')' ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
	</div>
	<?php
	theas_monitor_card_close();

	theas_monitor_card_open( 'Geheim vernieuwen', 'Maakt een nieuwe koppelcode. De huidige koppeling werkt dan meteen niet meer, tot je de nieuwe code in het dashboard plakt.', 'vm-card--danger' );
	echo '<div class="vm-row"><button type="submit" name="renew" value="1" class="button vm-button-danger" onclick="return confirm(\'Nieuw geheim maken? De koppeling met het dashboard werkt dan niet meer tot je de nieuwe code daar plakt.\');">Nieuw geheim maken</button></div>';
	theas_monitor_card_close();

	theas_monitor_settings_save_bar();
}

function theas_monitor_settings_tab_afschermen(): void {
	$gate = theas_monitor_gate_settings();

	theas_monitor_card_open( 'Website afschermen', 'Bezoekers zien dan alleen een pagina met een wachtwoordveld. <em>Zoekmachines ontmoedigen</em> (Instellingen → Lezen) gaat automatisch mee aan en uit.' );
	if ( $gate['enabled'] && is_plugin_active( 'password-protected/password-protected.php' ) ) {
		echo '<div class="notice notice-warning inline"><p>De plugin Password Protected staat ook aan. Zet die uit, anders krijgen bezoekers twee keer een wachtwoord.</p></div>';
	}
	echo '<div class="vm-row">';
	theas_monitor_switch( 'gate', $gate['enabled'], 'Website afschermen met een wachtwoord' );
	echo '</div>';
	?>
	<div class="vm-row vm-row--field">
		<div class="vm-row__label"><label for="theas-monitor-gate-password">Wachtwoord</label><small><?php echo $gate['password'] ? 'Er is een wachtwoord ingesteld. Laat leeg om het te houden; een nieuw wachtwoord vraagt iedereen opnieuw om in te loggen.' : 'Nog geen wachtwoord ingesteld.'; ?></small></div>
		<div class="vm-row__field"><input type="text" name="gate_password" id="theas-monitor-gate-password" class="regular-text" autocomplete="off" placeholder="<?php echo $gate['password'] ? 'Ongewijzigd' : 'Nieuw wachtwoord'; ?>"></div>
	</div>
	<?php
	theas_monitor_card_close();

	theas_monitor_card_open( 'Altijd toegang', 'Wie de website ook zonder wachtwoord mag zien.' );
	echo '<div class="vm-row">';
	theas_monitor_switch( 'gate_admins', $gate['admins'], 'Ingelogde beheerders' );
	echo '</div><div class="vm-row">';
	theas_monitor_switch( 'gate_users', $gate['users'], 'Alle ingelogde gebruikers' );
	echo '</div><div class="vm-row">';
	theas_monitor_switch( 'gate_feeds', $gate['feeds'], 'RSS-feeds' );
	echo '</div><div class="vm-row">';
	theas_monitor_switch( 'gate_rest', $gate['rest'], 'REST-API', 'Voor koppelingen en apps die de website uitlezen.' );
	echo '</div>';
	?>
	<div class="vm-row vm-row--field">
		<div class="vm-row__label"><label for="theas-monitor-gate-ips">IP-adressen</label><small>Eén adres per regel.</small></div>
		<div class="vm-row__field"><textarea name="gate_ips" id="theas-monitor-gate-ips" rows="3" class="regular-text code"><?php echo esc_textarea( $gate['ips'] ); ?></textarea></div>
	</div>
	<?php
	theas_monitor_card_close();

	theas_monitor_card_open( 'Onthouden' );
	echo '<div class="vm-row vm-row--inline">';
	theas_monitor_switch( 'gate_remember', $gate['remember'], '"Onthoud mij" aanbieden', 'Bezoekers hoeven het wachtwoord dan een tijd niet opnieuw in te vullen.' );
	echo '<label class="vm-days"><input type="number" name="gate_days" value="' . (int) $gate['days'] . '" min="1" class="small-text"> dagen</label></div>';
	theas_monitor_card_close();

	theas_monitor_settings_save_bar();
}

function theas_monitor_settings_tab_menu(): void {
	$enabled = theas_monitor_overig_enabled();
	$items   = theas_monitor_menu_items();
	$groups  = array(
		'Direct zichtbaar' => array_filter( $items, fn( $i ) => $i['top'] ),
		'Onder Overig'     => array_filter( $items, fn( $i ) => ! $i['top'] ),
	);

	theas_monitor_card_open( 'Beheermenu', 'Kies welke onderdelen van het menu links in wp-admin direct zichtbaar zijn. De rest staat ingeklapt onder <em>Overig</em>. Dit geldt voor alle gebruikers; ieder ziet alleen wat hij mag gebruiken. Nieuwe onderdelen (van een plugin die later komt) volgen de standaard.' );
	if ( ! $enabled ) {
		echo '<div class="notice notice-info inline"><p>Het thema van deze website regelt het menu zelf. Deze instelling heeft hier geen effect.</p></div>';
	}
	foreach ( $groups as $title => $group ) {
		echo '<h3 class="vm-menu__group">' . esc_html( $title ) . ' <span>' . count( $group ) . '</span></h3><ul class="vm-menu">';
		foreach ( $group as $item ) {
			printf(
				'<li class="vm-menu__item%1$s"><span class="vm-menu__icon">%2$s</span><span class="vm-menu__name">%3$s<small>%4$s</small></span><label class="vm-switch vm-switch--bare"><input type="checkbox" role="switch" name="menu_top[]" value="%5$s" aria-label="%3$s direct zichtbaar"%6$s%7$s></label></li>',
				$item['top'] ? '' : ' is-off',
				theas_monitor_menu_icon( $item['icon'] ), // phpcs:ignore -- al ontsnapt
				esc_html( $item['label'] ),
				$item['default'] ? 'Standaard direct zichtbaar' : 'Standaard onder Overig',
				esc_attr( $item['slug'] ),
				checked( $item['top'], true, false ),
				disabled( ! $enabled, true, false )
			);
		}
		echo '</ul>';
	}
	echo '<script>document.querySelectorAll(".vm-menu input").forEach(function(i){i.addEventListener("change",function(){i.closest("li").classList.toggle("is-off",!i.checked);});});</script>';
	theas_monitor_card_close();

	if ( $enabled ) {
		theas_monitor_settings_save_bar( '<button type="submit" name="menu_reset" value="1" class="button vm-actions__secondary"' . ( theas_monitor_menu_choices() ? '' : ' disabled' ) . ' onclick="return confirm(\'Het menu terugzetten naar de standaard?\');">Standaard herstellen</button>' );
	}
}

function theas_monitor_settings_tab_meldingen(): void {
	$feedback = theas_monitor_feedback_settings();
	theas_monitor_card_open( 'Meldingen en vragen', 'Meldingen en vragen komen in het Verymooi-dashboard. Vragen gaan direct per mail naar de beheerder, fouten en wensen elke nacht om 0:00 in één mail.' );
	echo '<div class="vm-row">';
	theas_monitor_switch( 'feedback_button', $feedback['button'], 'Balk op de website', 'Ingelogde gebruikers zien op de website een balk met <em>Live</em>, <em>Pagina bewerken</em> en <em>Iets melden</em> (met schermafbeelding en een gekozen element). Op een telefoon is het een klein rond knopje.' );
	echo '</div><div class="vm-row">';
	theas_monitor_switch( 'feedback_widget', $feedback['widget'], 'Widget op het dashboard', 'De widget <em>Verymooi</em> op het dashboard van wp-admin: bezoekers, je vragen en een nieuwe vraag stellen.' );
	echo '</div>';
	theas_monitor_card_close();
	theas_monitor_settings_save_bar();
}

function theas_monitor_settings_tab_bezoekers(): void {
	$visits = theas_monitor_visits();
	$today  = end( $visits['days'] );
	$month  = array_sum( array_map( fn( $d ) => $d[1], array_slice( $visits['days'], -30 ) ) );

	theas_monitor_card_open( 'Bezoekers', 'Telt bezoekers zonder cookies en zonder persoonsgegevens: elke bezoeker telt één keer per dag, robots en ingelogde gebruikers tellen niet mee. De grafieken staan in het Verymooi-dashboard.' );
	echo '<div class="vm-row">';
	theas_monitor_switch( 'count', (bool) get_option( 'theas_monitor_count', 1 ), 'Bezoekers tellen' );
	echo '</div>';
	?>
	<dl class="vm-stats">
		<div><dt>Vandaag</dt><dd><?php echo esc_html( number_format_i18n( $today[1] ) ); ?></dd></div>
		<div><dt>Paginaweergaven vandaag</dt><dd><?php echo esc_html( number_format_i18n( $today[2] ) ); ?></dd></div>
		<div><dt>Laatste 30 dagen</dt><dd><?php echo esc_html( number_format_i18n( $month ) ); ?></dd></div>
	</dl>
	<p class="vm-note">Geteld sinds <?php echo esc_html( wp_date( 'j F Y', strtotime( $visits['since'] ) ) ); ?>.</p>
	<?php
	theas_monitor_card_close();
	theas_monitor_settings_save_bar();
}
