<?php
/**
 * Scraper: dohvat laptop torbi iz midocean kataloga (Algolia) i upsert u
 * CPT "Laptop torbe" + popunjavanje ACF polja.
 *
 * Algolia indeks je isti onaj koji koristi midocean.com, a ključ je javni
 * "search" ključ. Proizvodi se vežu uz post preko Algolia objectID-a.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dohvati torbe iz kataloga.
 *
 * @return array [ hits[], error|null ]
 */
function mlt_fetch_torbe() {
	$params = http_build_query(
		array(
			'hitsPerPage'  => 100,
			'facetFilters' => wp_json_encode( array( array( 'Master.CategoryPath.lvl2:' . MLT_KATEGORIJA ) ) ),
		)
	);

	$url = 'https://' . MLT_ALGOLIA_APP . '-dsn.algolia.net/1/indexes/' . MLT_ALGOLIA_IDX . '/query';

	$response = wp_remote_post(
		$url,
		array(
			'timeout' => 20,
			'headers' => array(
				'Content-Type'             => 'application/json',
				'X-Algolia-Application-Id' => MLT_ALGOLIA_APP,
				'X-Algolia-API-Key'        => MLT_ALGOLIA_KEY,
			),
			'body'    => wp_json_encode( array( 'params' => $params ) ),
		)
	);

	if ( is_wp_error( $response ) ) {
		return array( array(), 'Ne mogu se spojiti na midocean katalog (' . $response->get_error_message() . ').' );
	}
	if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		return array( array(), 'Neočekivan odgovor poslužitelja (HTTP ' . wp_remote_retrieve_response_code( $response ) . ').' );
	}

	$hits = json_decode( wp_remote_retrieve_body( $response ), true )['hits'] ?? null;
	if ( null === $hits ) {
		return array( array(), 'Neočekivan odgovor poslužitelja.' );
	}

	return array( $hits, null );
}

/**
 * Dohvati katalog i sinkroniziraj ga u postove + ACF polja.
 *
 * Postojeći proizvodi se ažuriraju, novi kreiraju, a oni kojih više nema u
 * katalogu prebacuju se u smeće (samo ako je dohvat uspio).
 *
 * @return array [ created, updated, error|null ]
 */
function mlt_sync_torbe() {
	list( $hits, $error ) = mlt_fetch_torbe();

	if ( $error ) {
		return array( 0, 0, $error );
	}

	$created   = 0;
	$updated   = 0;
	$seen_ids  = array();

	foreach ( $hits as $hit ) {
		$object_id = (string) ( $hit['objectID'] ?? ( $hit['Name'] ?? '' ) );
		if ( '' === $object_id ) {
			continue;
		}
		$seen_ids[] = $object_id;

		$naziv     = $hit['ProductName'] ?? $hit['Name'] ?? 'Bez naziva';
		$post_id   = mlt_find_post_by_object_id( $object_id );
		$is_update = (bool) $post_id;

		$post_id = wp_insert_post(
			array(
				'ID'          => $post_id ?: 0,
				'post_type'   => MLT_CPT,
				'post_status' => 'publish',
				'post_title'  => wp_strip_all_tags( $naziv ),
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			continue;
		}

		$materijal = implode( ', ', (array) ( $hit['MainMaterial'] ?? array() ) );
		$huf       = $hit['SalePrice']['HUF'] ?? null;
		$zaliha    = $hit['Stock'] ?? null;

		mlt_set_field( 'field_mlt_sifra', $hit['Name'] ?? ( $hit['SKU'] ?? '' ), $post_id );
		mlt_set_field( 'field_mlt_opis', $hit['ShortDescription'] ?? '', $post_id );
		mlt_set_field( 'field_mlt_materijal', $materijal, $post_id );
		mlt_set_field( 'field_mlt_slika_url', $hit['ImageURL'] ?? '', $post_id );
		mlt_set_field( 'field_mlt_cijena_huf', null === $huf ? '' : $huf, $post_id );
		mlt_set_field( 'field_mlt_zaliha', null === $zaliha ? '' : $zaliha, $post_id );
		mlt_set_field( 'field_mlt_proizvod_url', MLT_PROIZVOD_URL . ( $hit['PDPPath'] ?? '' ), $post_id );
		mlt_set_field( 'field_mlt_object_id', $object_id, $post_id );

		// Brzi lookup ključ (i kad ACF nije aktivan).
		update_post_meta( $post_id, 'mlt_object_id', $object_id );

		$is_update ? $updated++ : $created++;
	}

	mlt_trash_missing( $seen_ids );

	return array( $created, $updated, null );
}

/**
 * Postavi ACF polje ako je ACF aktivan, inače piši izravno u post meta uz
 * referencu na field key (isti format koji ACF koristi).
 */
function mlt_set_field( $field_key, $value, $post_id ) {
	if ( function_exists( 'update_field' ) ) {
		update_field( $field_key, $value, $post_id );
		return;
	}
	// Fallback bez ACF-a: ime polja izvedemo iz mape ključ → ime.
	static $map = array(
		'field_mlt_sifra'        => 'mlt_sifra',
		'field_mlt_opis'         => 'mlt_opis',
		'field_mlt_materijal'    => 'mlt_materijal',
		'field_mlt_slika_url'    => 'mlt_slika_url',
		'field_mlt_cijena_huf'   => 'mlt_cijena_huf',
		'field_mlt_zaliha'       => 'mlt_zaliha',
		'field_mlt_proizvod_url' => 'mlt_proizvod_url',
		'field_mlt_object_id'    => 'mlt_object_id',
	);
	if ( isset( $map[ $field_key ] ) ) {
		update_post_meta( $post_id, $map[ $field_key ], $value );
		update_post_meta( $post_id, '_' . $map[ $field_key ], $field_key );
	}
}

/** Nađi postojeći post po Algolia objectID-u. */
function mlt_find_post_by_object_id( $object_id ) {
	$found = get_posts(
		array(
			'post_type'        => MLT_CPT,
			'post_status'      => array( 'publish', 'draft', 'pending', 'trash' ),
			'meta_key'         => 'mlt_object_id',
			'meta_value'       => $object_id,
			'posts_per_page'   => 1,
			'fields'           => 'ids',
			'suppress_filters' => true,
		)
	);
	return $found ? (int) $found[0] : 0;
}

/** Prebaci u smeće torbe kojih više nema u katalogu. */
function mlt_trash_missing( array $seen_ids ) {
	$all = get_posts(
		array(
			'post_type'      => MLT_CPT,
			'post_status'    => array( 'publish', 'draft', 'pending' ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);

	foreach ( $all as $pid ) {
		$oid = get_post_meta( $pid, 'mlt_object_id', true );
		if ( '' === $oid || ! in_array( (string) $oid, $seen_ids, true ) ) {
			wp_trash_post( $pid );
		}
	}
}
