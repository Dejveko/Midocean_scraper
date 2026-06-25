<?php
/**
 * Plugin Name:       Gold Price Tracker
 * Description:        Pulls the live gold price (EUR per gram) from goldprice.org and renders an interactive history chart via the [gold_price_chart] shortcode.
 * Version:           1.0.0
 * Author:            Custom
 * License:           GPL-2.0-or-later
 * Text Domain:       gold-price-tracker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

define( 'GPTRACKER_VERSION', '1.3.0' );
define( 'GPTRACKER_FILE', __FILE__ );
define( 'GPTRACKER_URL', plugin_dir_url( __FILE__ ) );

// Troy ounce in grams – used everywhere to convert ounce quotes to grams.
define( 'GPTRACKER_GRAMS_PER_OZ', 31.1034768 );

// Option keys.
define( 'GPTRACKER_OPT_HISTORY', 'gptracker_history' ); // Daily EUR/gram series.
define( 'GPTRACKER_OPT_SPOT', 'gptracker_spot' );       // Latest live spot.

require_once __DIR__ . '/includes/data.php';
require_once __DIR__ . '/includes/predict.php';
require_once __DIR__ . '/includes/rest.php';
require_once __DIR__ . '/includes/shortcode.php';

/* -------------------------------------------------------------------------
 * Activation / deactivation
 * ---------------------------------------------------------------------- */

register_activation_hook( __FILE__, 'gptracker_activate' );
function gptracker_activate() {
	// Backfill the historical series straight away so the chart has data on day one.
	$history = gptracker_fetch_history();
	if ( ! empty( $history ) ) {
		update_option( GPTRACKER_OPT_HISTORY, $history, false );
	}

	// Grab the current spot price once.
	gptracker_update_spot();

	// Schedule recurring refreshes.
	if ( ! wp_next_scheduled( 'gptracker_refresh_spot' ) ) {
		wp_schedule_event( time() + 300, 'hourly', 'gptracker_refresh_spot' );
	}
	if ( ! wp_next_scheduled( 'gptracker_refresh_history' ) ) {
		wp_schedule_event( time() + 600, 'daily', 'gptracker_refresh_history' );
	}
}

register_deactivation_hook( __FILE__, 'gptracker_deactivate' );
function gptracker_deactivate() {
	wp_clear_scheduled_hook( 'gptracker_refresh_spot' );
	wp_clear_scheduled_hook( 'gptracker_refresh_history' );
}

/* -------------------------------------------------------------------------
 * Cron callbacks
 * ---------------------------------------------------------------------- */

add_action( 'gptracker_refresh_spot', 'gptracker_update_spot' );

add_action( 'gptracker_refresh_history', function () {
	$history = gptracker_fetch_history();
	if ( ! empty( $history ) ) {
		update_option( GPTRACKER_OPT_HISTORY, $history, false );
	}
} );
