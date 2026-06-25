<?php
/**
 * [gold_price_chart] shortcode + asset loading.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register (but don't enqueue) assets so we only load them on pages that use the shortcode.
 */
add_action( 'wp_enqueue_scripts', function () {
	wp_register_script(
		'chartjs',
		'https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js',
		array(),
		'4.4.1',
		true
	);

	// Date adapter required by Chart.js v4 time scale (bundles date-fns).
	wp_register_script(
		'chartjs-adapter',
		'https://cdn.jsdelivr.net/npm/chartjs-adapter-date-fns@3.0.0/dist/chartjs-adapter-date-fns.bundle.min.js',
		array( 'chartjs' ),
		'3.0.0',
		true
	);

	wp_register_script(
		'gptracker',
		GPTRACKER_URL . 'assets/gold-price-tracker.js',
		array( 'chartjs', 'chartjs-adapter' ),
		GPTRACKER_VERSION,
		true
	);

	wp_register_style(
		'gptracker',
		GPTRACKER_URL . 'assets/gold-price-tracker.css',
		array(),
		GPTRACKER_VERSION
	);

	wp_localize_script(
		'gptracker',
		'GPTracker',
		array(
			'rest'        => esc_url_raw( rest_url( 'gold-price/v1/data' ) ),
			'spotRest'    => esc_url_raw( rest_url( 'gold-price/v1/spot' ) ),
			'predictRest' => esc_url_raw( rest_url( 'gold-price/v1/predict' ) ),
		)
	);
} );

add_shortcode( 'gold_price_chart', function ( $atts ) {
	$atts = shortcode_atts(
		array(
			'range'    => '1y',  // 1m | 3m | 6m | 1y | all
			'unit'     => 'g',   // g | oz | kg
			'currency' => 'eur', // eur | usd
			'height'   => '340',
			'title'    => 'Gold Price',
		),
		$atts,
		'gold_price_chart'
	);

	wp_enqueue_style( 'gptracker' );
	wp_enqueue_script( 'gptracker' );

	$id       = 'gptracker-' . wp_unique_id();
	$range    = preg_replace( '/[^a-z0-9]/', '', strtolower( $atts['range'] ) );
	$unit     = in_array( $atts['unit'], array( 'g', 'oz', 'kg' ), true ) ? $atts['unit'] : 'g';
	$currency = in_array( strtolower( $atts['currency'] ), array( 'eur', 'usd' ), true ) ? strtolower( $atts['currency'] ) : 'eur';
	$height   = (int) $atts['height'];

	$ranges     = array( '1d' => '1D', '1m' => '1M', '3m' => '3M', '6m' => '6M', '1y' => '1Y', 'all' => 'All' );
	$units      = array( 'g' => 'g', 'oz' => 'oz', 'kg' => 'kg' );
	$currencies = array( 'eur' => '€ EUR', 'usd' => '$ USD' );

	ob_start();
	?>
	<div class="gptracker-widget" id="<?php echo esc_attr( $id ); ?>"
		data-range="<?php echo esc_attr( $range ); ?>"
		data-unit="<?php echo esc_attr( $unit ); ?>"
		data-currency="<?php echo esc_attr( $currency ); ?>"
		data-height="<?php echo esc_attr( $height ); ?>">

		<div class="gptracker-header">
			<div class="gptracker-titles">
				<h3 class="gptracker-title"><?php echo esc_html( $atts['title'] ); ?></h3>
				<span class="gptracker-updated" data-role="updated"></span>
			</div>
			<div class="gptracker-quote">
				<span class="gptracker-price" data-role="price">&hellip;</span>
				<span class="gptracker-change" data-role="change"></span>
			</div>
		</div>

		<div class="gptracker-toolbar">
			<div class="gptracker-ranges" data-role="ranges">
				<?php foreach ( $ranges as $key => $label ) : ?>
				<button type="button"
					class="gptracker-range-btn<?php echo $key === $range ? ' is-active' : ''; ?>"
					data-range="<?php echo esc_attr( $key ); ?>">
					<?php echo esc_html( $label ); ?>
				</button>
				<?php endforeach; ?>
			</div>

			<div class="gptracker-side">
				<div class="gptracker-currencies" data-role="currencies">
					<?php foreach ( $currencies as $key => $label ) : ?>
					<button type="button"
						class="gptracker-cur-btn<?php echo $key === $currency ? ' is-active' : ''; ?>"
						data-cur="<?php echo esc_attr( $key ); ?>">
						<?php echo esc_html( $label ); ?>
					</button>
					<?php endforeach; ?>
				</div>

				<div class="gptracker-units" data-role="units">
					<?php foreach ( $units as $key => $label ) : ?>
					<button type="button"
						class="gptracker-unit-btn<?php echo $key === $unit ? ' is-active' : ''; ?>"
						data-unit="<?php echo esc_attr( $key ); ?>"
						title="Cijena po <?php echo esc_attr( $key === 'g' ? 'gramu' : ( $key === 'oz' ? 'unci' : 'kilogramu' ) ); ?>">
						<?php echo esc_html( $label ); ?>
					</button>
					<?php endforeach; ?>
				</div>
			</div>
		</div>

		<div class="gptracker-predict-bar">
			<label class="gptracker-switch">
				<input type="checkbox" data-role="predict-toggle">
				<span class="gptracker-switch__track"><span class="gptracker-switch__thumb"></span></span>
				<span class="gptracker-switch__label">Predviđanje cijene</span>
			</label>
			<span class="gptracker-accuracy" data-role="accuracy-wrap" hidden>
				Točnost modela: <strong data-role="forecast-accuracy">—</strong>
			</span>
		</div>

		<div class="gptracker-canvas-wrap" style="height:<?php echo esc_attr( $height ); ?>px;">
			<canvas data-role="canvas"></canvas>
		</div>

		<div class="gptracker-forecast-panel" data-role="forecast-panel" hidden>
			<p class="gptracker-fc-summary" data-role="forecast-summary"></p>
			<div class="gptracker-news">
				<div class="gptracker-news__head">
					Najnovije vijesti o zlatu
					<span class="gptracker-news__sentiment" data-role="forecast-sentiment"></span>
				</div>
				<ul class="gptracker-news__list" data-role="forecast-news"></ul>
			</div>
			<p class="gptracker-fc-disclaimer">
				⚠ Procjena našeg statističkog modela (trend + volatilnost iz povijesnih podataka),
				blago korigirana sentimentom vijesti. Edukativno &mdash; <strong>nije financijski savjet</strong>.
			</p>
		</div>

		<p class="gptracker-error" data-role="error" hidden>Podaci o cijeni trenutno nisu dostupni.</p>

		<div class="gptracker-footer">
			<button type="button" class="gptracker-sources-toggle" data-role="sources-toggle" aria-expanded="false">
				ⓘ Izvori podataka
			</button>
		</div>

		<div class="gptracker-sources-panel" data-role="sources-panel" hidden>
			<div class="gptracker-source">
				<div class="gptracker-source__head">
					<span class="gptracker-source__badge gptracker-source__badge--live">LIVE</span>
					<strong>Cijena u realnom vremenu</strong>
				</div>
				<p>
					Spot cijena zlata u EUR dohvaća se s <strong>goldprice.org</strong>
					(<code>data-asg.goldprice.org/dbXRates/EUR</code>) svakih sat vremena putem
					WordPress Cron. Zahtjev zahtijeva <code>Referer: goldprice.org</code> zaglavlje
					jer inače vraća 403 &mdash; sve se obrađuje server-side u PHP-u.
					Cijena dolazi u EUR/troy oz i dijeli se s <strong>31.1034768</strong> za gram.
				</p>
			</div>
			<div class="gptracker-source">
				<div class="gptracker-source__head">
					<span class="gptracker-source__badge gptracker-source__badge--hist">POVIJEST</span>
					<strong>Dnevni zatvarači (2 godine)</strong>
				</div>
				<p>
					Povijesni podaci dolaze s <strong>Yahoo Finance</strong> putem dva simbola:
				</p>
				<ul>
					<li><code>GC=F</code> &mdash; gold futures (COMEX), cijena u <strong>USD/troy oz</strong></li>
					<li><code>EURUSD=X</code> &mdash; EUR/USD tečaj za svaki datum</li>
				</ul>
				<p>
					Za svaki dan: <code>USD/oz ÷ EURUSD = EUR/oz</code>, zatim <code>÷ 31.1035 = EUR/g</code>.
					Podaci se osvježavaju jednom dnevno (WP Cron), a pri prvoj aktivaciji plugina
					dohvaća se backfill od ~2 godine.
				</p>
			</div>
			<div class="gptracker-source">
				<div class="gptracker-source__head">
					<span class="gptracker-source__badge gptracker-source__badge--conv">KONVERZIJA</span>
					<strong>Jedinice</strong>
				</div>
				<p>
					Svi podaci se interno pohranjuju u <strong>EUR/gram</strong>.
					Preračun se vrši u pregledniku: oz = g &times; 31.1035 &nbsp;|&nbsp; kg = g &times; 1000.
				</p>
			</div>
			<div class="gptracker-source">
				<div class="gptracker-source__head">
					<span class="gptracker-source__badge gptracker-source__badge--pred">PREDIKCIJA</span>
					<strong>Procjena buduće cijene</strong>
				</div>
				<p>
					Nema pouzdanog besplatnog vanjskog servisa za prognozu cijene zlata s postotkom
					točnosti, pa koristimo <strong>vlastiti model</strong>: linearni trend na log-cijeni
					(zadnjih ~90 dana) + pojas nesigurnosti iz volatilnosti (80% interval).
					Postotak točnosti je <strong>backtest</strong> (100 &minus; MAPE) na zadržanom
					dijelu povijesti. Vijesti dolaze s <strong>Google News</strong> RSS-a
					(<code>gold price</code>); njihov sentiment blago naginje trend.
					Sve je edukativno i <strong>nije financijski savjet</strong>.
				</p>
			</div>
		</div>

	</div>
	<?php
	return ob_get_clean();
} );
