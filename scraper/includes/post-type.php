<?php
/**
 * Custom post type "Spremljeni proizvodi" – svaki proizvod kojeg korisnik
 * spremi iz preglednika postaje jedan post, a svojstva žive u ACF poljima
 * (vidi fields.php).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'init', 'mln_register_post_type' );
function mln_register_post_type() {
	register_post_type(
		MLN_CPT,
		array(
			'labels'        => array(
				'name'               => 'Spremljeni proizvodi',
				'singular_name'      => 'Proizvod',
				'menu_name'          => 'Midocean proizvodi',
				'all_items'          => 'Svi proizvodi',
				'add_new'            => 'Dodaj proizvod',
				'add_new_item'       => 'Dodaj novi proizvod',
				'edit_item'          => 'Uredi proizvod',
				'view_item'          => 'Pregledaj proizvod',
				'search_items'       => 'Pretraži proizvode',
				'not_found'          => 'Nema spremljenih proizvoda.',
				'not_found_in_trash' => 'Nema proizvoda u smeću.',
			),
			'public'        => true,
			'show_in_rest'  => true, // Gutenberg + REST pristup ACF poljima.
			'menu_icon'     => 'dashicons-archive',
			'menu_position' => 27,
			'has_archive'   => 'spremljeni-proizvodi',
			'rewrite'       => array( 'slug' => 'proizvod' ),
			'supports'      => array( 'title', 'thumbnail' ),
		)
	);

	register_post_type(
		MLN_CAT_CPT,
		array(
			'labels'        => array(
				'name'               => 'Spremljene kategorije',
				'singular_name'      => 'Kategorija',
				'menu_name'          => 'Midocean kategorije',
				'all_items'          => 'Sve kategorije',
				'add_new'            => 'Dodaj kategoriju',
				'add_new_item'       => 'Dodaj novu kategoriju',
				'edit_item'          => 'Uredi kategoriju',
				'view_item'          => 'Pregledaj kategoriju',
				'search_items'       => 'Pretraži kategorije',
				'not_found'          => 'Nema spremljenih kategorija.',
				'not_found_in_trash' => 'Nema kategorija u smeću.',
			),
			'public'        => true,
			'show_in_rest'  => true,
			'menu_icon'     => 'dashicons-category',
			'menu_position' => 26,
			'has_archive'   => 'spremljene-kategorije',
			'rewrite'       => array( 'slug' => 'kategorija' ),
			'supports'      => array( 'title' ),
		)
	);
}
