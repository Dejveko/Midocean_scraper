<?php
/**
 * Plugin Name:       Midocean katalog (scraper)
 * Description:        Dinamički preglednik midocean kataloga (Algolia + MTO yourChoice) na vlastitoj stranici bez teme. Svaki proizvod može se spremiti kao post s ACF poljima.
 * Version:           2.1.0
 * Author:            Custom
 * License:           GPL-2.0-or-later
 * Text Domain:       midocean-katalog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Bez direktnog pristupa.
}

define( 'MLN_VERSION', '2.3.0' );
define( 'MLN_FILE', __FILE__ );
define( 'MLN_URL', plugin_dir_url( __FILE__ ) );

// CPT u koji se spremaju odabrani proizvodi (svaki kao post + ACF polja).
define( 'MLN_CPT', 'mln_proizvod' );

// CPT za spremljenu kategoriju (proizvodi joj se vežu preko post_parent).
define( 'MLN_CAT_CPT', 'mln_kategorija' );

// Pretty URL na kojem se renderira preglednik (bez teme).
define( 'MLN_SLUG', 'midocean-katalog' );

// Algolia indeks koji koristi midocean.com (javni "search" ključ).
define( 'MLN_ALGOLIA_APP', 'ZDHL6PW6U1' );
define( 'MLN_ALGOLIA_KEY', '2a5a5a9d3411a20c40f842f0b989f59e' );
define( 'MLN_ALGOLIA_IDX', 'midocean-CEE-ProductsNEWISH-prd-en_US' );
define( 'MLN_PROIZVOD_URL', 'https://www.midocean.com/central-europe/us/huf/' );
define( 'MLN_MIDOCEAN_BASE', 'https://www.midocean.com/central-europe/us/huf' ); // bez završne kose crte

// midocean MTO "product configurator" API – kurirane yourChoice kolekcije.
define( 'MLN_MTO_API', 'https://apim-mid-westeurope.azure-api.net/productconfigurator-api-intershop-webcomponents' );
define( 'MLN_MTO_CUSTOMER', '999' );
define( 'MLN_MTO_REGION', 'CEE' );
define( 'MLN_MTO_CURRENCY', 'HUF' );
define( 'MLN_MTO_LANG', 'en' );

// x-token za MTO API se generira (kratko traje, ~24h) – plugin ga dohvaća
// anonimno s ICM REST endpointa i kešira do isteka (mln_mto_token()).
define( 'MLN_ICM_BASE', 'https://backend-live.midocean.com/INTERSHOP/rest/WFS' );
define( 'MLN_ICM_CHANNEL', 'midocean-CEE-Site' );
// Zadnja linija obrane ako dohvat tokena padne (može isteći – tad se yourChoice ne učita).
define( 'MLN_MTO_TOKEN_FALLBACK', 'PI40KViZLijDi/iTpYdOAewZBsOjTEt1HQQDVP3uIz+xZXupxtBZvXbUV3nDjALd0DWxAmKUz3o4EE9CLmropw==' );

require_once __DIR__ . '/includes/post-type.php';
require_once __DIR__ . '/includes/fields.php';
require_once __DIR__ . '/includes/catalog.php';
require_once __DIR__ . '/includes/front-controller.php';
require_once __DIR__ . '/includes/single-view.php';
require_once __DIR__ . '/includes/save.php';

/* -------------------------------------------------------------------------
 * Aktivacija / deaktivacija – samo registracija pretty URL-a.
 * ---------------------------------------------------------------------- */

register_activation_hook( __FILE__, 'mln_activate' );
function mln_activate() {
	mln_register_post_type();
	mln_register_rewrite();
	flush_rewrite_rules();
}

register_deactivation_hook( __FILE__, 'mln_deactivate' );
function mln_deactivate() {
	flush_rewrite_rules();
}

/* Bilješka: ACF mora biti aktivan da bi se polja prikazala u administraciji. */
add_action( 'admin_init', function () {
	if ( ! function_exists( 'acf_add_local_field_group' ) && current_user_can( 'activate_plugins' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-warning"><p><strong>Midocean katalog:</strong> za uređivanje spremljenih proizvoda potreban je aktivan plugin <em>Advanced Custom Fields</em>.</p></div>';
		} );
	}
} );
