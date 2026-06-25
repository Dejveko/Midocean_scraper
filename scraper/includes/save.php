<?php
/**
 * Spremanje iz preglednika u CPT + ACF (admin-ajax).
 *
 *  - `mln_save`          : jedan proizvod (gumb u modalu).
 *  - `mln_save_category` : cijela kategorija – kreira CPT kategorije i u nju
 *                          spremi sve trenutno prikazane proizvode (post_parent).
 *
 * Veza na proizvod je Algolia/MTO ključ (object_id); veza na kategoriju je njezin
 * ključ (mln_cat_kljuc). Ponovno spremanje ažurira, ne duplira.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* =========================================================================
 * AJAX endpointi
 * ====================================================================== */

add_action( 'wp_ajax_mln_save', 'mln_ajax_save' );
add_action( 'wp_ajax_nopriv_mln_save', 'mln_ajax_save' );

function mln_ajax_save() {
	check_ajax_referer( 'mln_save', 'nonce' );
	if ( ! current_user_can( 'edit_posts' ) ) {
		wp_send_json_error( array( 'message' => 'Za spremanje se prijavi u WordPress (potrebna ovlast za uređivanje).' ), 403 );
	}

	$data = json_decode( (string) wp_unslash( $_POST['save'] ?? '' ), true );
	if ( ! is_array( $data ) ) {
		wp_send_json_error( array( 'message' => 'Neispravni podaci proizvoda.' ), 400 );
	}

	$res = mln_save_product( $data );
	if ( is_wp_error( $res ) ) {
		wp_send_json_error( array( 'message' => $res->get_error_message() ), 500 );
	}

	wp_send_json_success(
		array(
			'message'  => $res['updated'] ? 'Proizvod ažuriran.' : 'Proizvod spremljen.',
			'updated'  => $res['updated'],
			'image'    => $res['image'],
			'edit_url' => get_edit_post_link( $res['post_id'], 'raw' ),
			'post_id'  => $res['post_id'],
		)
	);
}

add_action( 'wp_ajax_mln_save_category', 'mln_ajax_save_category' );
add_action( 'wp_ajax_nopriv_mln_save_category', 'mln_ajax_save_category' );

function mln_ajax_save_category() {
	check_ajax_referer( 'mln_save', 'nonce' );
	if ( ! current_user_can( 'edit_posts' ) ) {
		wp_send_json_error( array( 'message' => 'Za spremanje se prijavi u WordPress (potrebna ovlast za uređivanje).' ), 403 );
	}

	$cat      = json_decode( (string) wp_unslash( $_POST['cat'] ?? '' ), true );
	$products = json_decode( (string) wp_unslash( $_POST['products'] ?? '' ), true );
	if ( ! is_array( $cat ) || ! is_array( $products ) || ! $products ) {
		wp_send_json_error( array( 'message' => 'Neispravni podaci kategorije.' ), 400 );
	}

	@set_time_limit( 0 ); // phpcs:ignore -- preuzimanje slika za cijelu kategoriju može potrajati.

	$cat_id = mln_upsert_category( $cat, count( $products ) );
	if ( is_wp_error( $cat_id ) ) {
		wp_send_json_error( array( 'message' => $cat_id->get_error_message() ), 500 );
	}

	$created = 0;
	$updated = 0;
	$images  = 0;
	foreach ( $products as $p ) {
		if ( ! is_array( $p ) ) {
			continue;
		}
		$r = mln_save_product( $p, $cat_id );
		if ( is_wp_error( $r ) ) {
			continue;
		}
		$r['updated'] ? $updated++ : $created++;
		if ( $r['image'] ) {
			$images++;
		}
	}

	wp_send_json_success(
		array(
			'message'  => 'Kategorija spremljena.',
			'cat_id'   => $cat_id,
			'created'  => $created,
			'updated'  => $updated,
			'images'   => $images,
			'total'    => count( $products ),
			'edit_url' => get_edit_post_link( $cat_id, 'raw' ),
		)
	);
}

/* =========================================================================
 * Spremanje – proizvodi i kategorije
 * ====================================================================== */

/**
 * Upsert jednog proizvoda u CPT + ACF (+ preuzimanje slike).
 *
 * @param array $data   Normalizirana polja proizvoda (iz `save` payloada).
 * @param int   $parent Opcionalni post_parent (ID spremljene kategorije).
 * @return array|WP_Error [ post_id, updated(bool), image(bool) ]
 */
function mln_save_product( array $data, $parent = 0 ) {
	$object_id = isset( $data['object_id'] ) ? sanitize_text_field( $data['object_id'] ) : '';
	$title     = isset( $data['post_title'] ) ? sanitize_text_field( $data['post_title'] ) : '';
	if ( '' === $title ) {
		$title = $object_id;
	}
	if ( '' === $title ) {
		return new WP_Error( 'mln_no_title', 'Proizvod nema ni ključ ni naziv.' );
	}

	$existing  = $object_id ? mln_find_post_by_object_id( $object_id ) : 0;
	$is_update = (bool) $existing;

	$postarr = array(
		'ID'          => $existing ?: 0,
		'post_type'   => MLN_CPT,
		'post_status' => 'publish',
		'post_title'  => $title,
	);
	if ( $parent ) {
		$postarr['post_parent'] = (int) $parent;
	}

	$post_id = wp_insert_post( $postarr, true );
	if ( is_wp_error( $post_id ) ) {
		return $post_id;
	}

	mln_set_field( 'field_mln_sifra', sanitize_text_field( $data['sifra'] ?? '' ), $post_id );
	mln_set_field( 'field_mln_opis', sanitize_textarea_field( $data['opis'] ?? '' ), $post_id );
	mln_set_field( 'field_mln_materijal', sanitize_text_field( $data['materijal'] ?? '' ), $post_id );
	mln_set_field( 'field_mln_slika_url', esc_url_raw( $data['slika_url'] ?? '' ), $post_id );
	mln_set_field( 'field_mln_cijena_huf', '' === ( $data['cijena_huf'] ?? '' ) ? '' : (float) $data['cijena_huf'], $post_id );
	mln_set_field( 'field_mln_zaliha', '' === ( $data['zaliha'] ?? '' ) ? '' : (int) $data['zaliha'], $post_id );
	mln_set_field( 'field_mln_proizvod_url', esc_url_raw( $data['proizvod_url'] ?? '' ), $post_id );
	mln_set_field( 'field_mln_object_id', $object_id, $post_id );

	update_post_meta( $post_id, 'mln_object_id', $object_id );

	$image = mln_attach_thumbnail( $post_id, esc_url_raw( $data['slika_url'] ?? '' ) );

	return array(
		'post_id' => $post_id,
		'updated' => $is_update,
		'image'   => $image,
	);
}

/**
 * Upsert spremljene kategorije (po ključu mln_cat_kljuc) + ACF polja.
 *
 * @return int|WP_Error ID kategorije.
 */
function mln_upsert_category( array $cat, $broj = 0 ) {
	$key   = isset( $cat['key'] ) ? sanitize_text_field( $cat['key'] ) : '';
	$naziv = isset( $cat['naziv'] ) ? sanitize_text_field( $cat['naziv'] ) : '';
	if ( '' === $naziv ) {
		$naziv = $key ?: 'Kategorija';
	}

	$existing = $key ? mln_find_category_by_key( $key ) : 0;

	$cat_id = wp_insert_post(
		array(
			'ID'          => $existing ?: 0,
			'post_type'   => MLN_CAT_CPT,
			'post_status' => 'publish',
			'post_title'  => $naziv,
		),
		true
	);
	if ( is_wp_error( $cat_id ) ) {
		return $cat_id;
	}

	mln_set_field( 'field_mln_cat_put', sanitize_text_field( $cat['put'] ?? '' ), $cat_id );
	mln_set_field( 'field_mln_cat_izvor', esc_url_raw( $cat['izvor_url'] ?? '' ), $cat_id );
	mln_set_field( 'field_mln_cat_broj', (int) $broj, $cat_id );
	mln_set_field( 'field_mln_cat_kljuc', $key, $cat_id );

	update_post_meta( $cat_id, 'mln_cat_kljuc', $key );

	return $cat_id;
}

/* =========================================================================
 * Helperi
 * ====================================================================== */

/**
 * Preuzmi vanjsku sliku u Media Library i postavi je kao istaknutu sliku posta.
 * Izvor se pamti u meta `_mln_thumb_src` da se isti file ne preuzima dvaput.
 * Vraća true ako post na kraju ima istaknutu sliku.
 */
function mln_attach_thumbnail( $post_id, $url ) {
	if ( '' === $url ) {
		return has_post_thumbnail( $post_id );
	}
	if ( get_post_meta( $post_id, '_mln_thumb_src', true ) === $url && has_post_thumbnail( $post_id ) ) {
		return true;
	}

	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$attachment_id = media_sideload_image( $url, $post_id, null, 'id' );
	if ( is_wp_error( $attachment_id ) ) {
		return has_post_thumbnail( $post_id );
	}

	set_post_thumbnail( $post_id, $attachment_id );
	update_post_meta( $post_id, '_mln_thumb_src', $url );
	return true;
}

/**
 * Postavi ACF polje ako je ACF aktivan, inače piši izravno u post meta uz
 * referencu na field key (isti format koji ACF koristi).
 */
function mln_set_field( $field_key, $value, $post_id ) {
	if ( function_exists( 'update_field' ) ) {
		update_field( $field_key, $value, $post_id );
		return;
	}
	static $map = array(
		'field_mln_sifra'        => 'mln_sifra',
		'field_mln_opis'         => 'mln_opis',
		'field_mln_materijal'    => 'mln_materijal',
		'field_mln_slika_url'    => 'mln_slika_url',
		'field_mln_cijena_huf'   => 'mln_cijena_huf',
		'field_mln_zaliha'       => 'mln_zaliha',
		'field_mln_proizvod_url' => 'mln_proizvod_url',
		'field_mln_object_id'    => 'mln_object_id',
		'field_mln_cat_put'      => 'mln_cat_put',
		'field_mln_cat_izvor'    => 'mln_cat_izvor',
		'field_mln_cat_broj'     => 'mln_cat_broj',
		'field_mln_cat_kljuc'    => 'mln_cat_kljuc',
	);
	if ( isset( $map[ $field_key ] ) ) {
		update_post_meta( $post_id, $map[ $field_key ], $value );
		update_post_meta( $post_id, '_' . $map[ $field_key ], $field_key );
	}
}

/** Nađi postojeći proizvod po Algolia/MTO ključu. */
function mln_find_post_by_object_id( $object_id ) {
	return mln_find_by_meta( MLN_CPT, 'mln_object_id', $object_id );
}

/** Nađi postojeću spremljenu kategoriju po ključu. */
function mln_find_category_by_key( $key ) {
	return mln_find_by_meta( MLN_CAT_CPT, 'mln_cat_kljuc', $key );
}

function mln_find_by_meta( $post_type, $meta_key, $meta_value ) {
	if ( '' === $meta_value ) {
		return 0;
	}
	$found = get_posts(
		array(
			'post_type'        => $post_type,
			'post_status'      => array( 'publish', 'draft', 'pending', 'trash' ),
			'meta_key'         => $meta_key,
			'meta_value'       => $meta_value,
			'posts_per_page'   => 1,
			'fields'           => 'ids',
			'suppress_filters' => true,
		)
	);
	return $found ? (int) $found[0] : 0;
}
