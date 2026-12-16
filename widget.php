<?php
/**
 * Widget "Verymooi" op het dashboard van wp-admin, in de stijl van verymooi.nl (assets/widget.css).
 *
 * - Bezoekers van deze maand (uniek) en paginaweergaven, vergeleken met dezelfde dagen van vorige maand, de laatste
 *   30 dagen als balkjes en de populairste pagina's. Uit de eigen tellingen van de plugin (visits.php, insights.php).
 * - Wat het Verymooi-dashboard meestuurt (POST /dashboard, ondertekend; optie theas_monitor_dashboard): de stand van de
 *   website, snelheid, SEO en bereikbaarheid, het adres van de klantomgeving en de vragen met hun stand. Welke
 *   onderdelen de klant ziet (features) bepaalt het dashboard; zolang er niets is ontvangen alleen de bezoekers.
 * - Een nieuwe vraag stellen (POST /feedback/new, zoals voorheen de widget "Vraag aan Verymooi"); het dashboard haalt
 *   hem op en hij verschijnt in de klantomgeving.
 * Cijfers en vragen alleen voor wie pagina's mag bewerken; het formulier voor iedereen die het dashboard ziet.
 */

defined( 'ABSPATH' ) || exit;

/** Wat het dashboard het laatst stuurde, of een lege lijst. */
function theas_monitor_dashboard_data(): array {
	$data = get_option( 'theas_monitor_dashboard' );
	return is_array( $data ) ? $data : array();
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'theas-monitor/v1', '/dashboard', array(
		'methods'             => 'POST',
		'permission_callback' => 'theas_monitor_verify',
		'callback'            => function ( WP_REST_Request $r ) {
			$text    = function ( $value, int $max = 200 ): string {
				return mb_substr( sanitize_text_field( (string) $value ), 0, $max );
			};
			$num     = function ( $value ) {
				return is_numeric( $value ) ? 0 + $value : null;
			};
			$tickets = array();
			foreach ( array_slice( array_filter( (array) $r['tickets'], 'is_array' ), 0, 10 ) as $t ) {
				$tickets[] = array(
					'subject' => $text( $t['subject'] ?? '', 120 ),
					'type'    => $text( $t['type'] ?? '', 20 ),
					'state'   => sanitize_key( (string) ( $t['state'] ?? '' ) ),
					'label'   => $text( $t['label'] ?? '', 30 ),
					'when'    => absint( $t['when'] ?? 0 ),
					'url'     => esc_url_raw( (string) ( $t['url'] ?? '' ) ),
				);
			}
			$state = (string) $r['state'];
			update_option( 'theas_monitor_dashboard', array(
				'state'    => in_array( $state, array( 'ok', 'warn', 'down' ), true ) ? $state : 'unknown',
				'label'    => $text( $r['label'] ),
				'uptime'   => $num( $r['uptime'] ),
				'speed'    => $num( $r['speed'] ),
				'seo'      => $num( $r['seo'] ),
				'portal'   => esc_url_raw( (string) $r['portal'] ),
				'tickets_url' => esc_url_raw( (string) $r['tickets_url'] ),
				'features' => array_values( array_filter( array_map( 'sanitize_key', (array) $r['features'] ) ) ),
				'open'     => absint( $r['open'] ),
				'tickets'  => $tickets,
				'received' => time(),
			), false );
			return array( 'saved' => true );
		},
	) );
} );

/** Telt dit onderdeel mee? Zolang het dashboard niets heeft gestuurd: alleen de bezoekers. */
function theas_monitor_widget_has( string $feature ): bool {
	$data = theas_monitor_dashboard_data();
	return isset( $data['features'] ) ? in_array( $feature, $data['features'], true ) : 'bezoekers' === $feature;
}

/**
 * Bezoekers van deze maand tot en met vandaag, en dezelfde dagen van vorige maand: [ uniek, weergaven ] per periode,
 * de laatste 30 dagen [ dag, bezoekers ] en de vijf populairste pagina's van deze maand. Null als tellen uit staat.
 */
function theas_monitor_widget_stats(): ?array {
	global $wpdb;
	if ( ! function_exists( 'theas_monitor_visits' ) || ! theas_monitor_visits_enabled() ) {
		return null;
	}
	$live = theas_monitor_visits(); // laatste 35 dagen, met vandaag
	$days = (array) get_option( 'theas_monitor_visits', array() ); // ouder: dag => [ bezoekers, weergaven, nieuw deze maand, … ]
	foreach ( $live['days'] as $row ) {
		$days[ $row[0] ] = array_slice( $row, 1 );
	}
	$now   = new DateTimeImmutable( 'now', wp_timezone() );
	$first = $now->modify( 'first day of this month' )->setTime( 0, 0 );
	$prev  = $first->modify( '-1 month' );
	$span  = (int) $now->format( 'j' );
	$sum   = function ( DateTimeImmutable $from, int $count, DateTimeImmutable $limit ) use ( $days ): array {
		$unique = 0;
		$views  = 0;
		for ( $i = 0; $i < $count; $i++ ) {
			$day = $from->modify( "+{$i} days" );
			if ( $day >= $limit ) {
				break;
			}
			$row     = $days[ $day->format( 'Y-m-d' ) ] ?? null;
			$unique += $row ? (int) ( $row[2] ?? $row[0] ) : 0; // nieuw deze maand = uniek; oude dagen: bezoekers
			$views  += $row ? (int) $row[1] : 0;
		}
		return array( $unique, $views );
	};
	$bars = array();
	for ( $i = 29; $i >= 0; $i-- ) {
		$day    = $now->modify( "-{$i} days" )->format( 'Y-m-d' );
		$bars[] = array( $day, (int) ( $days[ $day ][0] ?? 0 ) );
	}
	$pages = array();
	if ( function_exists( 'theas_monitor_insights_table' ) ) {
		theas_monitor_insights_install();
		$pages = $wpdb->get_results( $wpdb->prepare( 'SELECT name, SUM( hits ) AS hits FROM ' . theas_monitor_insights_table() . " WHERE kind = 'p' AND day >= %s GROUP BY name ORDER BY hits DESC LIMIT 5", $first->format( 'Y-m-d' ) ), ARRAY_N ); // phpcs:ignore -- tabelnaam is vast
	}
	return array(
		'now'     => $sum( $first, $span, $now->modify( '+1 day' )->setTime( 0, 0 ) ),
		'before'  => $sum( $prev, $span, $first ),
		'compare' => $live['since'] <= $prev->format( 'Y-m-d' ), // alleen als er vorige maand al werd geteld
		'today'   => (int) ( $days[ $now->format( 'Y-m-d' ) ][0] ?? 0 ),
		'bars'    => $bars,
		'pages'   => array_map( fn( $p ) => array( (string) $p[0], (int) $p[1] ), (array) $pages ),
	);
}

add_action( 'wp_dashboard_setup', function () {
	if ( ! theas_monitor_feedback_settings()['widget'] ) {
		return;
	}
	// Zelfde id als de oude widget "Vraag aan Verymooi", zodat hij op zijn plek blijft staan.
	wp_add_dashboard_widget( 'theas_monitor_question', 'Verymooi', 'theas_monitor_widget', null, null, 'normal', 'high' );
} );

add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( 'index.php' === $hook && theas_monitor_feedback_settings()['widget'] ) {
		wp_enqueue_style( 'theas-monitor-widget', plugin_dir_url( THEAS_MONITOR_FILE ) . 'assets/widget.css', array(), THEAS_MONITOR_VERSION );
	}
} );

function theas_monitor_widget(): void {
	$user  = wp_get_current_user();
	$data  = theas_monitor_dashboard_data();
	$team  = current_user_can( 'edit_pages' ); // cijfers en vragen
	$stats = $team && theas_monitor_widget_has( 'bezoekers' ) ? theas_monitor_widget_stats() : null;
	$num   = fn( $n ) => number_format_i18n( (float) $n );
	$cls   = fn( $score ) => $score >= 90 ? 'good' : ( $score >= 50 ? 'avg' : 'poor' );
	$state = array(
		'ok'   => 'Alles in orde',
		'warn' => 'Aandacht nodig',
		'down' => 'Niet bereikbaar',
	)[ $data['state'] ?? '' ] ?? '';
	?>
	<div class="vmw">
		<div class="vmw__head">
			<span class="vmw__brand"><span class="vmw__dots" aria-hidden="true"><i></i><i></i><i></i></span>Verymooi</span>
			<?php if ( $state && $team && theas_monitor_widget_has( 'status' ) ) : ?>
				<span class="vmw__state is-<?php echo esc_attr( $data['state'] ); ?>" title="<?php echo esc_attr( $data['label'] ?? '' ); ?>"><?php echo esc_html( $state ); ?></span>
			<?php endif; ?>
		</div>

		<?php if ( $stats ) : ?>
			<?php
			[ $unique, $views ] = $stats['now'];
			$diff               = $stats['compare'] && $stats['before'][0] ? round( 100 * ( $unique - $stats['before'][0] ) / $stats['before'][0] ) : null;
			$max                = max( 1, max( array_column( $stats['bars'], 1 ) ) );
			?>
			<div class="vmw__stats">
				<div class="vmw__stat">
					<span class="vmw__label">Bezoekers deze maand</span>
					<b><?php echo esc_html( $num( $unique ) ); ?></b>
					<?php if ( null !== $diff ) : ?>
						<small class="<?php echo $diff >= 0 ? 'is-up' : 'is-down'; ?>"><?php echo esc_html( ( $diff >= 0 ? '+' : '' ) . $diff . '% t.o.v. vorige maand' ); ?></small>
					<?php endif; ?>
				</div>
				<div class="vmw__stat">
					<span class="vmw__label">Paginaweergaven</span>
					<b><?php echo esc_html( $num( $views ) ); ?></b>
					<small>vandaag <?php echo esc_html( $num( $stats['today'] ) ); ?> <?php echo 1 === $stats['today'] ? 'bezoeker' : 'bezoekers'; ?></small>
				</div>
			</div>
			<div class="vmw__bars" role="img" aria-label="Bezoekers per dag, laatste 30 dagen">
				<?php foreach ( $stats['bars'] as [ $day, $n ] ) : ?>
					<span title="<?php echo esc_attr( wp_date( 'j M', strtotime( $day . ' 12:00' ) ) . ': ' . $num( $n ) ); ?>"><i style="height:<?php echo (int) max( 4, round( 100 * $n / $max ) ); ?>%"></i></span>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php
		$scores = array();
		if ( $team && isset( $data['speed'] ) && theas_monitor_widget_has( 'snelheid' ) ) {
			$scores[] = array( 'Snelheid', $data['speed'], $cls( $data['speed'] ) );
		}
		if ( $team && isset( $data['seo'] ) && theas_monitor_widget_has( 'seo' ) ) {
			$scores[] = array( 'SEO', $data['seo'], $cls( $data['seo'] ) );
		}
		if ( $team && isset( $data['uptime'] ) && theas_monitor_widget_has( 'status' ) ) {
			$scores[] = array( 'Bereikbaar', $data['uptime'] . '%', $data['uptime'] >= 99.5 ? 'good' : ( $data['uptime'] >= 97 ? 'avg' : 'poor' ) );
		}
		?>
		<?php if ( $scores ) : ?>
			<div class="vmw__scores">
				<?php foreach ( $scores as [ $label, $value, $c ] ) : ?>
					<span><span class="vmw__label"><?php echo esc_html( $label ); ?></span><b class="is-<?php echo esc_attr( $c ); ?>"><?php echo esc_html( is_numeric( $value ) ? (string) (int) $value : $value ); ?></b></span>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php if ( $stats && $stats['pages'] && theas_monitor_widget_has( 'inzichten' ) ) : ?>
			<div class="vmw__block">
				<h3 class="vmw__label">Meest bekeken deze maand</h3>
				<ol class="vmw__list">
					<?php foreach ( $stats['pages'] as [ $path, $hits ] ) : ?>
						<li><a href="<?php echo esc_url( home_url( $path ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( '/' === $path ? 'Home' : urldecode( $path ) ); ?></a><span><?php echo esc_html( $num( $hits ) ); ?></span></li>
					<?php endforeach; ?>
				</ol>
			</div>
		<?php endif; ?>

		<?php if ( $team && ! empty( $data['tickets_url'] ) ) : ?>
			<div class="vmw__block">
				<h3 class="vmw__label">Je vragen<?php echo ! empty( $data['open'] ) ? ' · ' . (int) $data['open'] . ' open' : ''; ?></h3>
				<?php if ( ! empty( $data['tickets'] ) ) : ?>
					<ul class="vmw__list vmw__list--tickets">
						<?php foreach ( array_slice( $data['tickets'], 0, 4 ) as $t ) : ?>
							<li>
								<a href="<?php echo esc_url( $t['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $t['subject'] ); ?></a>
								<span class="vmw__pill is-<?php echo esc_attr( $t['state'] ); ?>"><?php echo esc_html( $t['label'] ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<p class="vmw__muted">Nog geen vragen gesteld.</p>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<form class="vmw__ask" id="theas-monitor-question">
			<label class="vmw__label" for="theas-monitor-question-text">Vraag aan Verymooi</label>
			<textarea id="theas-monitor-question-text" rows="3" required placeholder="Een vraag, een wens of iets dat niet goed werkt…"></textarea>
			<div class="vmw__row">
				<select id="theas-monitor-question-type" aria-label="Soort">
					<?php foreach ( THEAS_MONITOR_FEEDBACK_TYPES as $type => $label ) : ?>
						<option value="<?php echo esc_attr( $type ); ?>" <?php selected( 'question', $type ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="vmw__btn">Versturen</button>
			</div>
			<p class="vmw__muted" role="status">Je krijgt antwoord per mail op <?php echo esc_html( $user->user_email ); ?>.</p>
		</form>

		<?php if ( ! empty( $data['portal'] ) ) : ?>
			<a class="vmw__portal" href="<?php echo esc_url( $data['portal'] ); ?>" target="_blank" rel="noopener">
				<span><b>Je klantomgeving</b><small>Alle vragen, rapporten<?php echo theas_monitor_widget_has( 'uren' ) ? ' en uren' : ''; ?> op één plek</small></span>
				<span aria-hidden="true">→</span>
			</a>
		<?php endif; ?>
	</div>
	<script>
		( function () {
			var form = document.getElementById( 'theas-monitor-question' );
			var text = document.getElementById( 'theas-monitor-question-text' );
			var status = form.querySelector( '[role=status]' );
			var button = form.querySelector( 'button' );
			var intro = status.textContent;
			form.addEventListener( 'submit', function ( event ) {
				event.preventDefault();
				button.disabled = true;
				status.textContent = 'Versturen…';
				fetch( <?php echo wp_json_encode( rest_url( 'theas-monitor/v1/feedback/new' ) ); ?>, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': <?php echo wp_json_encode( wp_create_nonce( 'wp_rest' ) ); ?> },
					body: JSON.stringify( { type: document.getElementById( 'theas-monitor-question-type' ).value, message: text.value, url: location.href, title: document.title, admin: true, viewport: innerWidth + '×' + innerHeight } )
				} ).then( function ( res ) {
					return res.json().then( function ( data ) { if ( ! res.ok ) { throw new Error( data.message || 'Versturen lukte niet.' ); } } );
				} ).then( function () {
					text.value = '';
					status.textContent = <?php echo wp_json_encode( ! empty( $data['tickets_url'] ) ? 'Verstuurd, dank je! Binnen een kwartier staat hij ook in je klantomgeving.' : 'Verstuurd, dank je! ' ); ?> + ( <?php echo wp_json_encode( empty( $data['tickets_url'] ) ); ?> ? intro : '' );
				} ).catch( function ( err ) {
					status.textContent = err.message || 'Versturen lukte niet.';
				} ).finally( function () {
					button.disabled = false;
				} );
			} );
		} )();
	</script>
	<?php
}
