<?php
/**
 * Custom post type "Laptop torbe" – svaki proizvod je jedan post,
 * a njegova svojstva žive u ACF poljima (vidi fields.php).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'init', 'mlt_register_post_type' );
function mlt_register_post_type() {
	register_post_type(
		MLT_CPT,
		array(
			'labels'        => array(
				'name'               => 'Laptop torbe',
				'singular_name'      => 'Laptop torba',
				'menu_name'          => 'Laptop torbe',
				'all_items'          => 'Sve torbe',
				'add_new'            => 'Dodaj torbu',
				'add_new_item'       => 'Dodaj novu torbu',
				'edit_item'          => 'Uredi torbu',
				'view_item'          => 'Pregledaj torbu',
				'search_items'       => 'Pretraži torbe',
				'not_found'          => 'Nema torbi.',
				'not_found_in_trash' => 'Nema torbi u smeću.',
			),
			'public'        => true,
			'show_in_rest'  => true, // Gutenberg + REST pristup ACF poljima.
			'menu_icon'     => 'dashicons-portfolio',
			'menu_position' => 26,
			'has_archive'   => 'katalog-torbe',
			'rewrite'       => array( 'slug' => 'katalog-torbe' ),
			'supports'      => array( 'title', 'thumbnail' ),
		)
	);
}
