<?php
/**
 * Front-controller: registrira pretty URL (MLN_SLUG) i na njemu renderira
 * preglednik kataloga BEZ WP teme (vlastiti <head>/<body>), pa odmah izlazi.
 *
 * Interni linkovi scrapera su oblika "?c0=…": kako put ostaje /MLN_SLUG/,
 * rewrite pravilo se i dalje poklapa, a parametri se čitaju iz $_GET.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'init', 'mln_register_rewrite' );
function mln_register_rewrite() {
	add_rewrite_rule( '^' . MLN_SLUG . '/?$', 'index.php?mln_catalog=1', 'top' );
}

add_filter( 'query_vars', function ( $vars ) {
	$vars[] = 'mln_catalog';
	return $vars;
} );

add_action( 'template_redirect', function () {
	if ( ! get_query_var( 'mln_catalog' ) ) {
		return;
	}
	nocache_headers();
	mln_render_catalog();
	exit;
} );
