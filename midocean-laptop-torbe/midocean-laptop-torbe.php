<?php
/**
 * Plugin Name:       Midocean Laptop torbe
 * Description:        Dohvaća laptop torbe iz midocean kataloga (Algolia) i sprema ih kao proizvode s ACF poljima. Prikaz preko shortcodea [laptop_torbe].
 * Version:           1.0.0
 * Author:            Custom
 * License:           GPL-2.0-or-later
 * Text Domain:       midocean-laptop-torbe
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Bez direktnog pristupa.
}

define( 'MLT_VERSION', '1.0.0' );
define( 'MLT_FILE', __FILE__ );
define( 'MLT_URL', plugin_dir_url( __FILE__ ) );

// Custom post type za jedan proizvod (laptop torbu).
define( 'MLT_CPT', 'mlt_torba' );

// Algolia indeks koji koristi midocean.com (javni "search" ključ).
define( 'MLT_ALGOLIA_APP', 'ZDHL6PW6U1' );
define( 'MLT_ALGOLIA_KEY', '2a5a5a9d3411a20c40f842f0b989f59e' );
define( 'MLT_ALGOLIA_IDX', 'midocean-CEE-ProductsNEWISH-prd-en_US' );
define( 'MLT_KATEGORIJA', 'Bags & travel > Business bags > Laptop bags' );
define( 'MLT_PROIZVOD_URL', 'https://www.midocean.com/central-europe/us/huf/' );

require_once __DIR__ . '/includes/post-type.php';
require_once __DIR__ . '/includes/fields.php';
require_once __DIR__ . '/includes/scraper.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/shortcode.php';

/* -------------------------------------------------------------------------
 * Aktivacija / deaktivacija
 * ---------------------------------------------------------------------- */

register_activation_hook( __FILE__, 'mlt_activate' );
function mlt_activate() {
	mlt_register_post_type();
	flush_rewrite_rules();

	// Prvi dohvat odmah da stranica ima podatke od prvog dana.
	mlt_sync_torbe();

	// Dnevno osvježavanje kataloga.
	if ( ! wp_next_scheduled( 'mlt_refresh' ) ) {
		wp_schedule_event( time() + 600, 'daily', 'mlt_refresh' );
	}
}

register_deactivation_hook( __FILE__, 'mlt_deactivate' );
function mlt_deactivate() {
	wp_clear_scheduled_hook( 'mlt_refresh' );
	flush_rewrite_rules();
}

/* -------------------------------------------------------------------------
 * Cron callback
 * ---------------------------------------------------------------------- */

add_action( 'mlt_refresh', 'mlt_sync_torbe' );

/* Bilješka: ACF mora biti aktivan da bi se polja prikazala u administraciji. */
add_action( 'admin_init', function () {
	if ( ! function_exists( 'acf_add_local_field_group' ) && current_user_can( 'activate_plugins' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-warning"><p><strong>Midocean Laptop torbe:</strong> za uređivanje polja potreban je aktivan plugin <em>Advanced Custom Fields</em>.</p></div>';
		} );
	}
} );
