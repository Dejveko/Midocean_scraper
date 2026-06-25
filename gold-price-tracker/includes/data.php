<?php
/**
 * Data layer: fetch live spot price (goldprice.org) and historical series (Yahoo Finance).
 * All prices are normalised to EUR per gram.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetch the current gold spot price from goldprice.org.
 *
 * The data-asg.goldprice.org endpoint requires a Referer header or it returns 403.
 * Quote is EUR per troy ounce; we convert to EUR per gram.
 *
 * @return array|null { price, change, ts } on success, null on failure.
 */
function gptracker_fetch_spot() {
	$response = wp_remote_get(
		'https://data-asg.goldprice.org/dbXRates/EUR',
		array(
			'timeout'     => 12,
			'user-agent'  => 'Mozilla/5.0 (compatible; GoldPriceTracker/1.0)',
			'headers'     => array(
				'Referer' => 'https://goldprice.org/',
				'Origin'  => 'https://goldprice.org',
				'Accept'  => 'application/json',
			),
		)
	);

	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		return null;
	}

	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( empty( $data['items'][0]['xauPrice'] ) ) {
		return null;
	}

	$item        = $data['items'][0];
	$price_oz    = (float) $item['xauPrice'];
	$change_oz   = isset( $item['chgXau'] ) ? (float) $item['chgXau'] : 0.0;

	return array(
		'price'  => round( $price_oz / GPTRACKER_GRAMS_PER_OZ, 2 ),
		'change' => round( $change_oz / GPTRACKER_GRAMS_PER_OZ, 2 ),
		'ts'     => isset( $data['ts'] ) ? (int) $data['ts'] : ( time() * 1000 ),
	);
}

/**
 * Fetch the latest spot price and persist it.
 *
 * @return array|null The stored spot, or null on failure.
 */
function gptracker_update_spot() {
	$spot = gptracker_fetch_spot();
	if ( $spot ) {
		update_option( GPTRACKER_OPT_SPOT, $spot, false );
	}
	return $spot;
}

/**
 * Helper: fetch a Yahoo Finance daily chart series.
 *
 * @param string $symbol Yahoo symbol, e.g. "GC=F" or "EURUSD=X".
 * @param string $range  Yahoo range, e.g. "2y".
 * @return array Map of "Y-m-d" => close value (floats), oldest first.
 */
function gptracker_yahoo_series( $symbol, $range = '2y' ) {
	$url = add_query_arg(
		array(
			'range'    => $range,
			'interval' => '1d',
		),
		'https://query1.finance.yahoo.com/v8/finance/chart/' . rawurlencode( $symbol )
	);

	$response = wp_remote_get(
		$url,
		array(
			'timeout'    => 15,
			'user-agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15) AppleWebKit/605.1.15',
		)
	);

	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		return array();
	}

	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	$result = $data['chart']['result'][0] ?? null;
	if ( empty( $result['timestamp'] ) || empty( $result['indicators']['quote'][0]['close'] ) ) {
		return array();
	}

	$timestamps = $result['timestamp'];
	$closes     = $result['indicators']['quote'][0]['close'];

	$series = array();
	foreach ( $timestamps as $i => $ts ) {
		$close = $closes[ $i ] ?? null;
		if ( null === $close ) {
			continue; // Market holidays / gaps.
		}
		$series[ gmdate( 'Y-m-d', (int) $ts ) ] = (float) $close;
	}

	return $series;
}

/**
 * Build the historical EUR-per-gram series.
 *
 * Gold (GC=F) is priced in USD per ounce. We convert each day using that day's
 * EUR/USD rate (EURUSD=X = USD per 1 EUR), carrying the last known rate forward
 * across gaps, then divide by grams-per-ounce.
 *
 * @param string $range Yahoo range to pull.
 * @return array List of [ timestamp_ms, eur_per_gram ] pairs, oldest first.
 */
function gptracker_fetch_history( $range = '2y' ) {
	$gold   = gptracker_yahoo_series( 'GC=F', $range );      // USD per oz, by date.
	$eurusd = gptracker_yahoo_series( 'EURUSD=X', $range );  // USD per 1 EUR, by date.

	if ( empty( $gold ) ) {
		return array();
	}

	ksort( $gold );
	ksort( $eurusd );

	$out       = array();
	$last_rate = null;

	foreach ( $gold as $date => $usd_per_oz ) {
		if ( isset( $eurusd[ $date ] ) && $eurusd[ $date ] > 0 ) {
			$last_rate = $eurusd[ $date ];
		}
		if ( null === $last_rate ) {
			// Seed from the earliest available rate if we haven't hit one yet.
			$first = reset( $eurusd );
			if ( ! $first ) {
				continue;
			}
			$last_rate = $first;
		}

		$eur_per_oz   = $usd_per_oz / $last_rate;
		$eur_per_gram = $eur_per_oz / GPTRACKER_GRAMS_PER_OZ;
		$usd_per_gram = $usd_per_oz / GPTRACKER_GRAMS_PER_OZ;

		$ts_ms = strtotime( $date . ' 00:00:00 UTC' ) * 1000;
		// [ timestamp, EUR/gram, USD/gram ] — USD comes straight from GC=F so it
		// uses each day's real FX rate, not today's flat rate.
		$out[] = array( $ts_ms, round( $eur_per_gram, 2 ), round( $usd_per_gram, 2 ) );
	}

	return $out;
}

/**
 * Current EUR -> USD rate (USD per 1 EUR), cached for 30 minutes.
 *
 * Used to convert the live spot price and the forecast (which are stored in EUR)
 * into USD on demand. Historical points carry their own USD column instead.
 *
 * @return float
 */
function gptracker_eurusd_rate() {
	$cached = get_transient( 'gptracker_eurusd' );
	if ( false !== $cached ) {
		return $cached;
	}

	$series = gptracker_yahoo_series( 'EURUSD=X', '5d' );
	$rate   = ! empty( $series ) ? (float) end( $series ) : 0.0;

	if ( $rate > 0 ) {
		update_option( 'gptracker_eurusd_last', $rate, false );
	} else {
		// Fall back to the last good value, or a sane default.
		$rate = (float) get_option( 'gptracker_eurusd_last', 1.08 );
	}

	$rate = round( $rate, 5 );
	set_transient( 'gptracker_eurusd', $rate, 30 * MINUTE_IN_SECONDS );
	return $rate;
}

/**
 * Fetch a Yahoo intraday series, keeping individual timestamps.
 *
 * @param string $symbol   Yahoo symbol.
 * @param string $range    e.g. "1d".
 * @param string $interval e.g. "5m".
 * @return array List of [ ts_seconds, close ] pairs, oldest first.
 */
function gptracker_yahoo_intraday( $symbol, $range = '1d', $interval = '5m' ) {
	$url = add_query_arg(
		array(
			'range'    => $range,
			'interval' => $interval,
		),
		'https://query1.finance.yahoo.com/v8/finance/chart/' . rawurlencode( $symbol )
	);

	$response = wp_remote_get(
		$url,
		array(
			'timeout'    => 15,
			'user-agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15) AppleWebKit/605.1.15',
		)
	);

	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		return array();
	}

	$data   = json_decode( wp_remote_retrieve_body( $response ), true );
	$result = $data['chart']['result'][0] ?? null;
	if ( empty( $result['timestamp'] ) || empty( $result['indicators']['quote'][0]['close'] ) ) {
		return array();
	}

	$out = array();
	foreach ( $result['timestamp'] as $i => $t ) {
		$close = $result['indicators']['quote'][0]['close'][ $i ] ?? null;
		if ( null === $close ) {
			continue;
		}
		$out[] = array( (int) $t, (float) $close );
	}
	return $out;
}

/**
 * Build the intraday (last trading day) EUR/gram + USD/gram series.
 *
 * Uses 5-minute gold (GC=F) and EUR/USD points so the chart shows how the price
 * actually moved through the day. FX is matched per timestamp (carry-forward),
 * falling back to the current rate. Cached for 5 minutes.
 *
 * @return array List of [ ts_ms, EUR/gram, USD/gram ].
 */
function gptracker_fetch_intraday() {
	$cached = get_transient( 'gptracker_intraday' );
	if ( false !== $cached ) {
		return $cached;
	}

	$gold = gptracker_yahoo_intraday( 'GC=F' ); // USD/oz, with timestamps.
	if ( empty( $gold ) ) {
		set_transient( 'gptracker_intraday', array(), 5 * MINUTE_IN_SECONDS );
		return array();
	}

	$fx       = gptracker_yahoo_intraday( 'EURUSD=X' ); // USD per 1 EUR.
	$fallback = gptracker_eurusd_rate();

	$out       = array();
	$j         = 0;
	$fx_count  = count( $fx );
	$last_rate = null;

	foreach ( $gold as $g ) {
		$ts     = $g[0];
		$usd_oz = $g[1];

		// Advance the FX pointer to the latest rate at or before this timestamp.
		while ( $j < $fx_count && $fx[ $j ][0] <= $ts ) {
			if ( $fx[ $j ][1] > 0 ) {
				$last_rate = $fx[ $j ][1];
			}
			$j++;
		}
		$rate = $last_rate ?: $fallback;

		$eur_oz       = $usd_oz / $rate;
		$out[] = array(
			$ts * 1000,
			round( $eur_oz / GPTRACKER_GRAMS_PER_OZ, 2 ),
			round( $usd_oz / GPTRACKER_GRAMS_PER_OZ, 2 ),
		);
	}

	set_transient( 'gptracker_intraday', $out, 5 * MINUTE_IN_SECONDS );
	return $out;
}

/**
 * Assemble the payload served to the front end.
 *
 * @param string $range One of: 1d, 1m, 3m, 6m, 1y, all.
 * @return array
 */
function gptracker_get_payload( $range = '1y' ) {
	$spot = get_option( GPTRACKER_OPT_SPOT, null );

	if ( '1d' === $range ) {
		// Intraday: a fresh fine-grained series for the last trading day.
		$history = gptracker_fetch_intraday();
	} else {
		$history = get_option( GPTRACKER_OPT_HISTORY, array() );

		// Filter daily history by the requested window.
		$windows = array(
			'1m' => 31,
			'3m' => 92,
			'6m' => 183,
			'1y' => 366,
			'all' => 0,
		);
		$days = $windows[ $range ] ?? 366;

		if ( $days > 0 && ! empty( $history ) ) {
			$cutoff  = ( time() - $days * DAY_IN_SECONDS ) * 1000;
			$history = array_values(
				array_filter(
					$history,
					function ( $point ) use ( $cutoff ) {
						return $point[0] >= $cutoff;
					}
				)
			);
		}
	}

	return array(
		'currency' => 'EUR',
		'unit'     => 'gram',
		'rate'     => gptracker_eurusd_rate(), // USD per 1 EUR.
		'spot'     => $spot,
		'history'  => $history,
		'range'    => $range,
		'updated'  => $spot['ts'] ?? null,
	);
}
