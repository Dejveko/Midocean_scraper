<?php
/**
 * REST endpoint that feeds the chart: /wp-json/gold-price/v1/data
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'rest_api_init', function () {

	// Full data endpoint (history + spot) — used on initial page load.
	register_rest_route(
		'gold-price/v1',
		'/data',
		array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'args'                => array(
				'range' => array(
					'default'           => '1y',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
			'callback'            => function ( WP_REST_Request $request ) {
				$range = $request->get_param( 'range' );

				// Lazy init on first ever request: backfill history + spot.
				if ( ! get_option( GPTRACKER_OPT_SPOT, null ) ) {
					gptracker_update_spot();
				}
				$history = get_option( GPTRACKER_OPT_HISTORY, array() );
				// Re-backfill if empty OR still in the old 2-column (no USD) format.
				if ( empty( $history ) || ( isset( $history[0] ) && count( $history[0] ) < 3 ) ) {
					$fresh = gptracker_fetch_history();
					if ( ! empty( $fresh ) ) {
						update_option( GPTRACKER_OPT_HISTORY, $fresh, false );
					}
				}

				$payload  = gptracker_get_payload( $range );
				$response = rest_ensure_response( $payload );
				$response->header( 'Cache-Control', 'public, max-age=60' );
				return $response;
			},
		)
	);

	// Lightweight spot-only endpoint — called every 5 s by the live-polling JS.
	// Fetches directly from goldprice.org with a 15-second server-side transient cache,
	// so every visitor gets fresh data without hammering the external source.
	register_rest_route(
		'gold-price/v1',
		'/spot',
		array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => function () {
				$transient_key = 'gptracker_live_spot';
				$spot = get_transient( $transient_key );

				if ( false === $spot ) {
					// Cache expired — fetch a fresh quote.
					$fresh = gptracker_fetch_spot();
					if ( $fresh ) {
						$spot = $fresh;
						set_transient( $transient_key, $spot, 15 ); // cache 15 seconds
						// Also keep the hourly option up to date.
						update_option( GPTRACKER_OPT_SPOT, $spot, false );
					} else {
						// Fallback to last known value if goldprice.org is unreachable.
						$spot = get_option( GPTRACKER_OPT_SPOT, null );
					}
				}

				$response = rest_ensure_response(
					array(
						'spot' => $spot,
						'rate' => gptracker_eurusd_rate(),
					)
				);
				$response->header( 'Cache-Control', 'no-store' );
				return $response;
			},
		)
	);

	// Prediction endpoint — in-house forecast (trend + volatility) + gold news.
	// Cached server-side for 30 minutes; the model only moves with daily data.
	register_rest_route(
		'gold-price/v1',
		'/predict',
		array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'args'                => array(
				'horizon' => array(
					'default'           => 30,
					'sanitize_callback' => 'absint',
				),
			),
			'callback'            => function ( WP_REST_Request $request ) {
				$horizon = (int) $request->get_param( 'horizon' );
				$horizon = max( 7, min( 90, $horizon ) );

				$cache_key  = 'gptracker_predict_' . $horizon;
				$prediction = get_transient( $cache_key );

				if ( false === $prediction ) {
					// Make sure we actually have history to model on.
					if ( empty( get_option( GPTRACKER_OPT_HISTORY, array() ) ) ) {
						$history = gptracker_fetch_history();
						if ( ! empty( $history ) ) {
							update_option( GPTRACKER_OPT_HISTORY, $history, false );
						}
					}
					if ( ! get_option( GPTRACKER_OPT_SPOT, null ) ) {
						gptracker_update_spot();
					}

					$prediction = gptracker_build_prediction( $horizon );
					if ( $prediction ) {
						set_transient( $cache_key, $prediction, 30 * MINUTE_IN_SECONDS );
					}
				}

				if ( ! $prediction ) {
					return new WP_Error( 'gptracker_no_data', 'Nedovoljno podataka za predviđanje.', array( 'status' => 503 ) );
				}

				$response = rest_ensure_response( $prediction );
				$response->header( 'Cache-Control', 'public, max-age=300' );
				return $response;
			},
		)
	);
} );
