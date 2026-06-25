<?php
/**
 * Prediction layer: builds a short-term gold price forecast from our own history
 * (statistical trend + volatility band), backtests it for an honest accuracy %,
 * and pulls live gold news (Google News RSS) whose sentiment nudges the trend.
 *
 * IMPORTANT: this is a transparent in-house estimate, NOT a guarantee and NOT
 * financial advice. No reliable free external forecast-with-accuracy API exists,
 * so everything here is computed server-side from data we already store.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* -------------------------------------------------------------------------
 * Small math helpers
 * ---------------------------------------------------------------------- */

/**
 * Ordinary least-squares linear regression.
 *
 * @return array{0:float,1:float} [ intercept a, slope b ] for y = a + b*x.
 */
function gptracker_linreg( array $xs, array $ys ) {
	$n = count( $xs );
	if ( $n < 2 ) {
		return array( $ys[0] ?? 0.0, 0.0 );
	}
	$mx = array_sum( $xs ) / $n;
	$my = array_sum( $ys ) / $n;
	$num = 0.0;
	$den = 0.0;
	for ( $i = 0; $i < $n; $i++ ) {
		$num += ( $xs[ $i ] - $mx ) * ( $ys[ $i ] - $my );
		$den += ( $xs[ $i ] - $mx ) ** 2;
	}
	$b = $den != 0.0 ? $num / $den : 0.0;
	$a = $my - $b * $mx;
	return array( $a, $b );
}

/**
 * Sample standard deviation.
 */
function gptracker_stddev( array $arr ) {
	$n = count( $arr );
	if ( $n < 2 ) {
		return 0.0;
	}
	$m = array_sum( $arr ) / $n;
	$s = 0.0;
	foreach ( $arr as $v ) {
		$s += ( $v - $m ) ** 2;
	}
	return sqrt( $s / ( $n - 1 ) );
}

/* -------------------------------------------------------------------------
 * News + sentiment
 * ---------------------------------------------------------------------- */

/**
 * Fetch recent gold-related headlines from Google News RSS and score sentiment.
 *
 * @param int $limit Max headlines to return.
 * @return array{ score:float, label:string, items:array }
 */
function gptracker_gold_news( $limit = 6 ) {
	$cached = get_transient( 'gptracker_news' );
	if ( false !== $cached ) {
		return $cached;
	}

	$empty = array( 'score' => 0.0, 'label' => 'neutralno', 'items' => array() );

	$url = 'https://news.google.com/rss/search?q=' . rawurlencode( 'gold price' ) . '&hl=en-US&gl=US&ceid=US:en';
	$response = wp_remote_get(
		$url,
		array(
			'timeout'    => 12,
			'user-agent' => 'Mozilla/5.0 (compatible; GoldPriceTracker/1.1)',
		)
	);

	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		set_transient( 'gptracker_news', $empty, 10 * MINUTE_IN_SECONDS );
		return $empty;
	}

	$body = wp_remote_retrieve_body( $response );
	$prev = libxml_use_internal_errors( true );
	$xml  = simplexml_load_string( $body );
	libxml_use_internal_errors( $prev );

	if ( ! $xml || ! isset( $xml->channel->item ) ) {
		set_transient( 'gptracker_news', $empty, 10 * MINUTE_IN_SECONDS );
		return $empty;
	}

	// Lightweight keyword sentiment.
	$positive = array( 'rally', 'surge', 'gain', 'gains', 'rise', 'rises', 'jump', 'jumps', 'soar', 'soars', 'high', 'record', 'bullish', 'climb', 'climbs', 'boost', 'strong', 'rebound', 'up', 'higher', 'demand', 'safe haven', 'safe-haven' );
	$negative = array( 'fall', 'falls', 'drop', 'drops', 'plunge', 'plunges', 'decline', 'declines', 'slump', 'bearish', 'low', 'lower', 'down', 'weak', 'weaker', 'sink', 'sinks', 'tumble', 'tumbles', 'sell-off', 'selloff', 'crash', 'slip', 'slips', 'retreat', 'pressure' );

	$items = array();
	$sum   = 0;
	$count = 0;

	foreach ( $xml->channel->item as $item ) {
		if ( count( $items ) >= $limit ) {
			break;
		}
		$title = trim( (string) $item->title );
		if ( '' === $title ) {
			continue;
		}
		$lower = ' ' . strtolower( $title ) . ' ';
		$pos   = 0;
		$neg   = 0;
		foreach ( $positive as $w ) {
			if ( false !== strpos( $lower, ' ' . $w . ' ' ) || false !== strpos( $lower, ' ' . $w . ',' ) ) {
				$pos++;
			}
		}
		foreach ( $negative as $w ) {
			if ( false !== strpos( $lower, ' ' . $w . ' ' ) || false !== strpos( $lower, ' ' . $w . ',' ) ) {
				$neg++;
			}
		}
		$tone = 0;
		if ( $pos > $neg ) {
			$tone = 1;
		} elseif ( $neg > $pos ) {
			$tone = -1;
		}

		$sum += $tone;
		$count++;

		$items[] = array(
			'title' => $title,
			'link'  => esc_url_raw( (string) $item->link ),
			'date'  => trim( (string) $item->pubDate ),
			'tone'  => $tone,
		);
	}

	$score = $count > 0 ? $sum / $count : 0.0; // -1 .. 1
	$label = 'neutralno';
	if ( $score > 0.15 ) {
		$label = 'pozitivno';
	} elseif ( $score < -0.15 ) {
		$label = 'negativno';
	}

	$result = array(
		'score' => round( $score, 3 ),
		'label' => $label,
		'items' => $items,
	);

	set_transient( 'gptracker_news', $result, 30 * MINUTE_IN_SECONDS );
	return $result;
}

/* -------------------------------------------------------------------------
 * Forecast
 * ---------------------------------------------------------------------- */

/**
 * Backtest the trend model: fit on the older slice, predict the held-out tail,
 * return accuracy as 100 - MAPE (clamped 0..100). Null if not enough data.
 */
function gptracker_forecast_accuracy( array $recent ) {
	$n = count( $recent );
	if ( $n < 20 ) {
		return null;
	}
	$test  = max( 7, (int) floor( $n * 0.2 ) );
	$train = $n - $test;

	$xs = array();
	$ys = array();
	for ( $i = 0; $i < $train; $i++ ) {
		$xs[] = $i;
		$ys[] = log( max( 0.01, (float) $recent[ $i ][1] ) );
	}
	list( $a, $b ) = gptracker_linreg( $xs, $ys );

	$ape = array();
	for ( $i = $train; $i < $n; $i++ ) {
		$pred   = exp( $a + $b * $i );
		$actual = (float) $recent[ $i ][1];
		if ( $actual > 0 ) {
			$ape[] = abs( $pred - $actual ) / $actual;
		}
	}
	if ( empty( $ape ) ) {
		return null;
	}
	$mape = array_sum( $ape ) / count( $ape );
	return round( max( 0.0, min( 100.0, 100.0 * ( 1 - $mape ) ) ), 1 );
}

/**
 * Build the full prediction payload (forecast band + accuracy + news).
 *
 * @param int $horizon_days How many days ahead to project.
 * @param int $lookback     How many recent daily points to fit the trend on.
 * @return array|null
 */
function gptracker_build_prediction( $horizon_days = 30, $lookback = 90 ) {
	$history = get_option( GPTRACKER_OPT_HISTORY, array() );
	$spot    = get_option( GPTRACKER_OPT_SPOT, null );

	if ( count( $history ) < 15 ) {
		return null;
	}

	$recent = array_slice( $history, -$lookback );
	$n      = count( $recent );

	// Fit the log-price trend on the recent window.
	$xs = array();
	$ys = array();
	foreach ( $recent as $i => $p ) {
		$xs[] = $i;
		$ys[] = log( max( 0.01, (float) $p[1] ) );
	}
	list( $a, $b ) = gptracker_linreg( $xs, $ys );

	// Residual spread of the fit -> width of the confidence band.
	$resid = array();
	foreach ( $xs as $i => $x ) {
		$resid[] = $ys[ $i ] - ( $a + $b * $x );
	}
	$sd = gptracker_stddev( $resid );

	// News sentiment gives the daily slope a small tilt (max ~0.08%/day each way).
	$news      = gptracker_gold_news();
	$sentiment = (float) $news['score'];
	$b_adj     = $b + $sentiment * 0.0008;

	// Anchor the projection on the latest known price for a clean visual join.
	$last_hist     = end( $recent );
	$last_hist_ts  = (int) $last_hist[0];
	$latest_price  = ( $spot && isset( $spot['price'] ) ) ? (float) $spot['price'] : (float) $last_hist[1];
	$spot_ts       = ( $spot && isset( $spot['ts'] ) ) ? (int) $spot['ts'] : 0;
	$base_ts       = max( $last_hist_ts, $spot_ts );
	$day_ms        = DAY_IN_SECONDS * 1000;

	$z        = 1.2816; // ~80% two-sided interval.
	$forecast = array();
	for ( $h = 1; $h <= $horizon_days; $h++ ) {
		$mid  = $latest_price * exp( $b_adj * $h );
		$half = $z * $sd * sqrt( $h );
		$low  = $mid * exp( -$half );
		$high = $mid * exp( $half );
		$forecast[] = array(
			$base_ts + $h * $day_ms,
			round( $mid, 2 ),
			round( $low, 2 ),
			round( $high, 2 ),
		);
	}

	$target   = end( $forecast );
	$net      = $latest_price > 0 ? ( $target[1] - $latest_price ) / $latest_price : 0.0;
	$trend    = 'flat';
	if ( $net > 0.005 ) {
		$trend = 'up';
	} elseif ( $net < -0.005 ) {
		$trend = 'down';
	}

	return array(
		'currency'     => 'EUR',
		'unit'         => 'gram',
		'horizon_days' => $horizon_days,
		'rate'         => gptracker_eurusd_rate(),
		'from_price'   => round( $latest_price, 2 ),
		'forecast'     => $forecast,
		'target'       => array(
			'ts'   => $target[0],
			'mid'  => $target[1],
			'low'  => $target[2],
			'high' => $target[3],
		),
		'change_pct'   => round( $net * 100, 2 ),
		'daily_pct'    => round( ( exp( $b_adj ) - 1 ) * 100, 4 ),
		'trend'        => $trend,
		'accuracy'     => gptracker_forecast_accuracy( $recent ),
		'sentiment'    => array(
			'score' => $news['score'],
			'label' => $news['label'],
		),
		'news'         => $news['items'],
		'generated'    => time() * 1000,
	);
}
