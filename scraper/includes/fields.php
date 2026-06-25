<?php
/**
 * ACF lokalna grupa polja za spremljeni proizvod.
 *
 * Registrira se kodom (acf_add_local_field_group) tako da je dio plugina i radi
 * bez ručnog kreiranja u administraciji. Polja se pune iz preglednika kad
 * korisnik spremi proizvod (vidi save.php) i čitaju preko get_field() bilo gdje.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'acf/init', 'mln_register_fields' );
function mln_register_fields() {
	if ( ! function_exists( 'acf_add_local_field_group' ) ) {
		return;
	}

	acf_add_local_field_group(
		array(
			'key'    => 'group_mln_proizvod',
			'title'  => 'Podaci o proizvodu',
			'fields' => array(
				array(
					'key'   => 'field_mln_sifra',
					'label' => 'Šifra (SKU)',
					'name'  => 'mln_sifra',
					'type'  => 'text',
				),
				array(
					'key'   => 'field_mln_opis',
					'label' => 'Kratki opis',
					'name'  => 'mln_opis',
					'type'  => 'textarea',
					'rows'  => 3,
				),
				array(
					'key'   => 'field_mln_materijal',
					'label' => 'Materijal',
					'name'  => 'mln_materijal',
					'type'  => 'text',
				),
				array(
					'key'          => 'field_mln_slika_url',
					'label'        => 'URL slike',
					'name'         => 'mln_slika_url',
					'type'         => 'url',
					'instructions' => 'Vanjska slika iz midocean kataloga.',
				),
				array(
					'key'          => 'field_mln_cijena_huf',
					'label'        => 'Cijena (HUF)',
					'name'         => 'mln_cijena_huf',
					'type'         => 'number',
					'instructions' => 'Prazno = "Na upit" (proizvod bez fiksne cijene).',
					'min'          => 0,
				),
				array(
					'key'          => 'field_mln_zaliha',
					'label'        => 'Zaliha (kom)',
					'name'         => 'mln_zaliha',
					'type'         => 'number',
					'instructions' => 'Prazno = "Po narudžbi". 0 = "Rasprodano".',
					'min'          => 0,
				),
				array(
					'key'   => 'field_mln_proizvod_url',
					'label' => 'URL proizvoda',
					'name'  => 'mln_proizvod_url',
					'type'  => 'url',
				),
				array(
					'key'          => 'field_mln_object_id',
					'label'        => 'Algolia/MTO ključ',
					'name'         => 'mln_object_id',
					'type'         => 'text',
					'instructions' => 'Interni ključ iz kataloga – ne mijenjati ručno.',
					'readonly'     => 1,
				),
			),
			'location'     => array(
				array(
					array(
						'param'    => 'post_type',
						'operator' => '==',
						'value'    => MLN_CPT,
					),
				),
			),
			'menu_order'   => 0,
			'position'     => 'normal',
			'style'        => 'default',
			'active'       => true,
			'show_in_rest' => 1,
			'description'  => 'Polja se pune iz preglednika midocean kataloga.',
		)
	);

	acf_add_local_field_group(
		array(
			'key'    => 'group_mln_kategorija',
			'title'  => 'Podaci o kategoriji',
			'fields' => array(
				array(
					'key'   => 'field_mln_cat_put',
					'label' => 'Putanja (breadcrumb)',
					'name'  => 'mln_cat_put',
					'type'  => 'text',
				),
				array(
					'key'   => 'field_mln_cat_izvor',
					'label' => 'Izvor (URL preglednika)',
					'name'  => 'mln_cat_izvor',
					'type'  => 'url',
				),
				array(
					'key'          => 'field_mln_cat_broj',
					'label'        => 'Broj proizvoda',
					'name'         => 'mln_cat_broj',
					'type'         => 'number',
					'min'          => 0,
				),
				array(
					'key'          => 'field_mln_cat_kljuc',
					'label'        => 'Ključ kategorije',
					'name'         => 'mln_cat_kljuc',
					'type'         => 'text',
					'instructions' => 'Interni ključ za upsert – ne mijenjati ručno.',
					'readonly'     => 1,
				),
			),
			'location'     => array(
				array(
					array(
						'param'    => 'post_type',
						'operator' => '==',
						'value'    => MLN_CAT_CPT,
					),
				),
			),
			'menu_order'   => 0,
			'position'     => 'normal',
			'style'        => 'default',
			'active'       => true,
			'show_in_rest' => 1,
			'description'  => 'Spremljena kategorija iz midocean kataloga; proizvodi su joj povezani (post_parent).',
		)
	);
}
