<?php
/**
 * ACF lokalna grupa polja za proizvod (laptop torbu).
 *
 * Registrira se kodom (acf_add_local_field_group) tako da je dio plugina i
 * radi bez ručnog kreiranja u administraciji. Svako svojstvo proizvoda iz
 * midocean kataloga ima vlastito polje – "sve po poljima".
 *
 * Ključevi polja (field_mlt_*) koriste se i pri spremanju iz scrapera
 * (vidi scraper.php) i pri čitanju u shortcodeu (vidi shortcode.php).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'acf/init', 'mlt_register_fields' );
function mlt_register_fields() {
	if ( ! function_exists( 'acf_add_local_field_group' ) ) {
		return;
	}

	acf_add_local_field_group(
		array(
			'key'                   => 'group_mlt_torba',
			'title'                 => 'Podaci o torbi',
			'fields'                => array(
				array(
					'key'   => 'field_mlt_sifra',
					'label' => 'Šifra (SKU)',
					'name'  => 'mlt_sifra',
					'type'  => 'text',
				),
				array(
					'key'   => 'field_mlt_opis',
					'label' => 'Kratki opis',
					'name'  => 'mlt_opis',
					'type'  => 'textarea',
					'rows'  => 3,
				),
				array(
					'key'   => 'field_mlt_materijal',
					'label' => 'Materijal',
					'name'  => 'mlt_materijal',
					'type'  => 'text',
				),
				array(
					'key'           => 'field_mlt_slika_url',
					'label'         => 'URL slike',
					'name'          => 'mlt_slika_url',
					'type'          => 'url',
					'instructions'  => 'Vanjska slika iz midocean kataloga.',
				),
				array(
					'key'           => 'field_mlt_cijena_huf',
					'label'         => 'Cijena (HUF)',
					'name'          => 'mlt_cijena_huf',
					'type'          => 'number',
					'instructions'  => 'Prazno = "Na upit" (proizvod bez fiksne cijene).',
					'min'           => 0,
				),
				array(
					'key'           => 'field_mlt_zaliha',
					'label'         => 'Zaliha (kom)',
					'name'          => 'mlt_zaliha',
					'type'          => 'number',
					'instructions'  => 'Prazno = "Po narudžbi". 0 = "Rasprodano".',
					'min'           => 0,
				),
				array(
					'key'   => 'field_mlt_proizvod_url',
					'label' => 'URL proizvoda',
					'name'  => 'mlt_proizvod_url',
					'type'  => 'url',
				),
				array(
					'key'           => 'field_mlt_object_id',
					'label'         => 'Algolia objectID',
					'name'          => 'mlt_object_id',
					'type'          => 'text',
					'instructions'  => 'Interni ključ iz kataloga – ne mijenjati ručno.',
					'readonly'      => 1,
				),
			),
			'location'              => array(
				array(
					array(
						'param'    => 'post_type',
						'operator' => '==',
						'value'    => MLT_CPT,
					),
				),
			),
			'menu_order'            => 0,
			'position'              => 'normal',
			'style'                 => 'default',
			'active'                => true,
			'show_in_rest'          => 1,
			'description'           => 'Polja se automatski pune iz midocean kataloga (scraper).',
		)
	);
}
