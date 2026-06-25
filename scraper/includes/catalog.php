<?php
/**
 * Midocean katalog – preglednik (port izvornog samostalnog scrapera).
 *
 * Korak 1: glavna kategorija → Korak 2: potkategorija → Korak 3: listovi
 * (multi-tag) → filteri → tablica. Plus: lijepljenje midocean.com URL-a
 * (resolver) i yourChoice MTO kurirane kolekcije.
 *
 * Sve funkcije su prefiksirane `mln_`. Render (`mln_render_catalog`) ispisuje
 * CIJELU stranicu (vlastiti <head>/<body>) – poziva ga front-controller na
 * vlastitom URL-u, bez WP teme.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* =========================================================================
 * Algolia + MTO helperi
 * ====================================================================== */

function mln_algolia_post( string $params ) {
	$ch = curl_init( 'https://' . MLN_ALGOLIA_APP . '-dsn.algolia.net/1/indexes/' . MLN_ALGOLIA_IDX . '/query' );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => wp_json_encode( array( 'params' => $params ) ),
			CURLOPT_HTTPHEADER     => array(
				'Content-Type: application/json',
				'X-Algolia-Application-Id: ' . MLN_ALGOLIA_APP,
				'X-Algolia-API-Key: ' . MLN_ALGOLIA_KEY,
			),
			CURLOPT_TIMEOUT        => 20,
		)
	);
	$resp = curl_exec( $ch );
	$err  = curl_error( $ch );
	curl_close( $ch );
	if ( false === $resp ) {
		return $err ?: 'cURL greška';
	}
	return json_decode( $resp, true ) ?? 'Neispravan JSON odgovor';
}

/** Sastavi Algolia params string; nizovi se JSON-enkodiraju prije URL-enkodiranja. */
function mln_algolia_params( array $opts ): string {
	$flat = array();
	foreach ( $opts as $k => $v ) {
		$flat[ $k ] = is_array( $v ) ? wp_json_encode( $v ) : $v;
	}
	return http_build_query( $flat );
}

/** Dohvati sve vrijednosti jedne fasete, opcionalno pre-filtrirano. */
function mln_dohvati_fasete( string $field, array $filters = array() ): array {
	$opts = array(
		'hitsPerPage'       => 0,
		'facets'            => array( $field ),
		'maxValuesPerFacet' => 1000,
	);
	if ( $filters ) {
		$opts['facetFilters'] = $filters;
	}
	$res = mln_algolia_post( mln_algolia_params( $opts ) );
	if ( ! is_array( $res ) ) {
		return array();
	}
	$vals = $res['facets'][ $field ] ?? array();
	arsort( $vals );
	return $vals;
}

/** Dohvati vrijednosti više faseta u jednom zahtjevu. */
function mln_dohvati_fasete_visestruko( array $fields, array $filters = array() ): array {
	$opts = array(
		'hitsPerPage' => 0,
		'facets'      => $fields,
	);
	if ( $filters ) {
		$opts['facetFilters'] = $filters;
	}
	$res = mln_algolia_post( mln_algolia_params( $opts ) );
	if ( ! is_array( $res ) ) {
		return array();
	}
	$result = array();
	foreach ( $fields as $f ) {
		$vals = $res['facets'][ $f ] ?? array();
		arsort( $vals );
		$result[ $f ] = $vals;
	}
	return $result;
}

/** Dohvati proizvode za $filters, opcionalno suženo tekstom $query. Vraća [$hits, $error|null]. */
function mln_dohvati_proizvode( array $filters, string $query = '' ): array {
	$opts = array(
		'hitsPerPage'  => 200,
		'facetFilters' => $filters,
	);
	if ( '' !== $query ) {
		$opts['query'] = $query;
	}
	$res = mln_algolia_post( mln_algolia_params( $opts ) );
	if ( ! is_array( $res ) ) {
		return array( array(), is_string( $res ) ? $res : 'Neočekivan odgovor' );
	}
	return array( $res['hits'] ?? array(), null );
}

function mln_h( ?string $s ): string {
	return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
}

function mln_cijena( ?float $huf ): string {
	return $huf ? number_format( $huf, 0, ',', '.' ) . ' Ft' : 'Na upit';
}

/** Zadnji segment putanje "A > B > C". */
function mln_kratko_ime( string $path ): string {
	$parts = explode( ' > ', $path );
	return end( $parts );
}

/** Naziv kategorije → URL slug ("Bags & travel" → "bags-travel"). */
function mln_kategorija_slug( string $name ): string {
	$s = strtolower( $name );
	$s = preg_replace( '/\s*&\s*/', '-', $s );
	$s = preg_replace( '/[^a-z0-9]+/', '-', $s );
	return trim( $s, '-' );
}

/** Hodaj niz stabla kategorija po imenima iz breadcrumba. */
function mln_resolve_from_names( array $names ): array {
	$c0 = null;
	$c1 = null;
	$c2 = array();

	$all0 = mln_dohvati_fasete( 'Master.CategoryPath.lvl0' );
	foreach ( array_keys( $all0 ) as $cat ) {
		if ( 0 === strcasecmp( $cat, $names[0] ) ) {
			$c0 = $cat;
			break;
		}
	}
	if ( ! $c0 ) {
		return array( 'error' => "Nije pronađena kategorija: {$names[0]}" );
	}
	if ( ! isset( $names[1] ) ) {
		return array( 'c0' => $c0 );
	}

	$all1 = mln_dohvati_fasete( 'Master.CategoryPath.lvl1', array( array( "Master.CategoryPath.lvl0:{$c0}" ) ) );
	foreach ( array_keys( $all1 ) as $cat ) {
		if ( 0 === strcasecmp( mln_kratko_ime( $cat ), $names[1] ) ) {
			$c1 = $cat;
			break;
		}
	}
	if ( ! $c1 ) {
		return array( 'error' => "Nije pronađena potkategorija: {$names[1]}" );
	}
	if ( ! isset( $names[2] ) ) {
		return array(
			'c0' => $c0,
			'c1' => $c1,
		);
	}

	$all2 = mln_dohvati_fasete( 'Master.CategoryPath.lvl2', array( array( "Master.CategoryPath.lvl1:{$c1}" ) ) );
	foreach ( array_keys( $all2 ) as $cat ) {
		if ( 0 === strcasecmp( mln_kratko_ime( $cat ), $names[2] ) ) {
			$c2[] = $cat;
		}
	}
	if ( empty( $c2 ) ) {
		return array( 'error' => "Nije pronađena podkategorija: {$names[2]}" );
	}
	return array(
		'c0' => $c0,
		'c1' => $c1,
		'c2' => $c2,
	);
}

/** Slug-bazirano poklapanje za obične URL-ove kategorija. */
function mln_resolve_via_slugs( array $segments ): array {
	$c0 = null;
	$c1 = null;
	$c2 = array();

	$all0 = mln_dohvati_fasete( 'Master.CategoryPath.lvl0' );
	foreach ( array_keys( $all0 ) as $cat ) {
		if ( mln_kategorija_slug( $cat ) === $segments[0] ) {
			$c0 = $cat;
			break;
		}
	}
	if ( ! $c0 ) {
		return array( 'error' => "Nije pronađen slug kategorije: {$segments[0]}" );
	}
	if ( ! isset( $segments[1] ) ) {
		return array( 'c0' => $c0 );
	}

	$all1 = mln_dohvati_fasete( 'Master.CategoryPath.lvl1', array( array( "Master.CategoryPath.lvl0:{$c0}" ) ) );
	foreach ( array_keys( $all1 ) as $cat ) {
		if ( mln_kategorija_slug( mln_kratko_ime( $cat ) ) === $segments[1] ) {
			$c1 = $cat;
			break;
		}
	}
	if ( ! $c1 ) {
		return array( 'error' => "Nije pronađen slug potkategorije: {$segments[1]}" );
	}
	if ( ! isset( $segments[2] ) ) {
		return array(
			'c0' => $c0,
			'c1' => $c1,
		);
	}

	$all2 = mln_dohvati_fasete( 'Master.CategoryPath.lvl2', array( array( "Master.CategoryPath.lvl1:{$c1}" ) ) );
	foreach ( array_keys( $all2 ) as $cat ) {
		if ( mln_kategorija_slug( mln_kratko_ime( $cat ) ) === $segments[2] ) {
			$c2[] = $cat;
		}
	}
	if ( empty( $c2 ) ) {
		return array( 'error' => "Nije pronađen slug podkategorije: {$segments[2]}" );
	}
	return array(
		'c0' => $c0,
		'c1' => $c1,
		'c2' => $c2,
	);
}

/** Jednostavan cURL GET. Vraća tijelo, ili false. */
function mln_http_get( string $url, array $headers = array() ) {
	$ch = curl_init( $url );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_TIMEOUT        => 30,
			CURLOPT_USERAGENT      => 'Mozilla/5.0',
			CURLOPT_HTTPHEADER     => $headers,
		)
	);
	$resp = curl_exec( $ch );
	curl_close( $ch );
	return $resp;
}

/**
 * Svježi x-token za MTO API. Token se generira anonimno na ICM REST endpointu
 * i traje kratko (~24h), pa ga keširamo u transientu do malo prije isteka.
 * Bez valjanog tokena MTO API vraća 401 i yourChoice stranice ostaju prazne.
 */
function mln_mto_token(): string {
	$cached = get_transient( 'mln_mto_token' );
	if ( is_string( $cached ) && '' !== $cached ) {
		return $cached;
	}

	$url  = MLN_ICM_BASE . '/' . MLN_ICM_CHANNEL . '/-/webtoprint/token?usage=YourChoice';
	$resp = mln_http_get( $url, array( 'Accept: application/json' ) );
	$data = json_decode( (string) $resp, true );

	if ( is_array( $data ) && ! empty( $data['token'] ) ) {
		$token = (string) $data['token'];
		// validTo je u milisekundama; ostavi 5 min sigurnosne margine.
		$ttl = ! empty( $data['validTo'] )
			? (int) ( $data['validTo'] / 1000 ) - time() - 300
			: HOUR_IN_SECONDS;
		if ( $ttl > MINUTE_IN_SECONDS ) {
			set_transient( 'mln_mto_token', $token, $ttl );
		}
		return $token;
	}

	return defined( 'MLN_MTO_TOKEN_FALLBACK' ) ? MLN_MTO_TOKEN_FALLBACK : '';
}

/** Kurirani MTO proizvodi za par (categoryId, subCategoryId) iz midocean MTO API-ja. */
function mln_mto_kategorija( string $category_id, string $sub_id ): array {
	$url  = MLN_MTO_API . "/productCategory/{$category_id}/categorycomponent/"
		. MLN_MTO_REGION . '/' . MLN_MTO_CURRENCY . '/' . MLN_MTO_LANG
		. '?subCategory=' . rawurlencode( $sub_id );
	$resp = mln_http_get(
		$url,
		array(
			'Content-Type: application/json',
			'x-token: ' . mln_mto_token(),
			'x-customerId: ' . MLN_MTO_CUSTOMER,
		)
	);
	$data = json_decode( (string) $resp, true );
	return ( is_array( $data ) && array_is_list( $data ) ) ? $data : array();
}

/** Razriješi yourChoice "content" stranicu (/content/<slug>) u njezin točan kurirani set. */
function mln_dohvati_yourchoice( string $slug ): array {
	$html = mln_http_get( MLN_MIDOCEAN_BASE . '/content/' . rawurlencode( $slug ) );
	if ( ! is_string( $html ) || '' === $html ) {
		return array( 'error' => "Ne mogu dohvatiti midocean stranicu za «{$slug}»." );
	}

	$title = $slug;
	if ( preg_match( '/"contentfulDisplayname":"([^"]*)"/', $html, $m ) ) {
		$title = trim( preg_replace( array( '/^Category page:\s*/i', '/^YC\s+/i', '/\s*\(delete\?\)\s*$/i' ), '', $m[1] ) );
	}

	$pairs = array();
	if ( preg_match_all( '/"subcategoryIDs":"([^"]*)","categoryIDs":"([^"]*)"/', $html, $mm, PREG_SET_ORDER ) ) {
		foreach ( $mm as $set ) {
			$subs = array_values( array_filter( explode( ',', $set[1] ) ) );
			$cats = array_values( array_filter( explode( ',', $set[2] ) ) );
			foreach ( $subs as $i => $sub ) {
				$cat = $cats[ $i ] ?? ( $cats[0] ?? null );
				if ( $cat ) {
					$pairs[] = array( $cat, $sub );
				}
			}
		}
	}

	if ( $pairs ) {
		$products = array();
		$seen     = array();
		foreach ( $pairs as $pair ) {
			list( $cat, $sub ) = $pair;
			foreach ( mln_mto_kategorija( $cat, $sub ) as $p ) {
				$code = $p['ProductCode'] ?? null;
				if ( null === $code || isset( $seen[ $code ] ) ) {
					continue;
				}
				$seen[ $code ] = true;
				$products[]    = $p;
			}
		}
		usort( $products, fn( $a, $b ) => ( (int) ( $a['Order'] ?? 0 ) ) <=> ( (int) ( $b['Order'] ?? 0 ) ) );
		return array(
			'title'    => $title,
			'products' => $products,
		);
	}

	$links = array();
	if ( preg_match_all( '#/content/(' . preg_quote( $slug, '#' ) . '-[a-z0-9-]+)#i', $html, $lm ) ) {
		foreach ( array_unique( $lm[1] ) as $child ) {
			$label            = trim( preg_replace( '/^' . preg_quote( $slug, '/' ) . '-/', '', $child ) );
			$links[ $child ]  = ucfirst( str_replace( '-', ' ', $label ) );
		}
	}
	if ( $links ) {
		return array(
			'title' => $title,
			'links' => $links,
		);
	}

	return array( 'error' => "«{$slug}» nije yourChoice stranica s proizvodima." );
}

/** Razriješi midocean.com URL u parametre kategorije. */
function mln_resolve_midocean_url( string $url ): array {
	if ( ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
		return array( 'error' => 'Nije valjani URL.' );
	}
	$host = strtolower( parse_url( $url, PHP_URL_HOST ) ?? '' );
	if ( ! str_contains( $host, 'midocean.com' ) ) {
		return array( 'error' => 'URL nije s midocean.com.' );
	}

	$path     = trim( parse_url( $url, PHP_URL_PATH ) ?? '', '/' );
	$all_segs = array_values( array_filter( explode( '/', $path ) ) );

	$cat_segs = $all_segs;
	while ( count( $cat_segs ) > 0 && preg_match( '/^(central-europe|us|huf|eur|en|[a-z]{2})$/i', $cat_segs[0] ) ) {
		array_shift( $cat_segs );
	}

	if ( ! $cat_segs ) {
		return array( 'error' => 'URL ne sadrži putanju kategorije.' );
	}

	if ( 'content' === $cat_segs[0] ) {
		return array( 'yc' => end( $cat_segs ) );
	}

	return mln_resolve_via_slugs( $cat_segs );
}

/* =========================================================================
 * Render – ispisuje cijelu stranicu (poziva front-controller, bez teme).
 * ====================================================================== */

/** Gumb "Spremi cijelu kategoriju" + JSON meta (renderira se u toolbaru). */
function mln_render_save_category( $cat_meta, $count ) {
	if ( empty( $cat_meta ) ) {
		return;
	}
	?>
    <button type="button" class="save-cat" id="saveCat">★ Spremi cijelu kategoriju (<?php echo (int) $count; ?>)</button>
    <script type="application/json" id="mln-cat-data"><?php echo wp_json_encode( $cat_meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); ?></script>
	<?php
}

function mln_render_catalog() {
	$can_save = is_user_logged_in() && current_user_can( 'edit_posts' );

	// ── URL state ──────────────────────────────────────────────────────────
	$c0  = isset( $_GET['c0'] ) ? trim( (string) $_GET['c0'] ) : null;
	$c1  = isset( $_GET['c1'] ) ? trim( (string) $_GET['c1'] ) : null;
	$c2  = array_values( array_filter( array_map( 'trim', (array) ( $_GET['c2'] ?? array() ) ) ) );
	$mat = array_values( array_filter( array_map( 'trim', (array) ( $_GET['mat'] ?? array() ) ) ) );
	$col = array_values( array_filter( array_map( 'trim', (array) ( $_GET['col'] ?? array() ) ) ) );
	$typ = array_values( array_filter( array_map( 'trim', (array) ( $_GET['typ'] ?? array() ) ) ) );
	$q   = isset( $_GET['q'] ) ? trim( (string) $_GET['q'] ) : '';
	$yc  = isset( $_GET['yc'] ) ? trim( (string) $_GET['yc'] ) : null;

	// ── URL resolver (redirect prije ikakvog outputa) ──────────────────────
	$url_error = null;
	if ( ! empty( $_GET['url'] ) ) {
		$resolved = mln_resolve_midocean_url( trim( (string) $_GET['url'] ) );
		if ( isset( $resolved['error'] ) ) {
			$url_error = $resolved['error'];
		} elseif ( ! empty( $resolved['yc'] ) ) {
			wp_redirect( '?' . http_build_query( array( 'yc' => $resolved['yc'] ) ) );
			exit;
		} else {
			$rp = array();
			if ( ! empty( $resolved['c0'] ) ) {
				$rp['c0'] = $resolved['c0'];
			}
			if ( ! empty( $resolved['c1'] ) ) {
				$rp['c1'] = $resolved['c1'];
			}
			if ( ! empty( $resolved['c2'] ) ) {
				$rp['c2'] = $resolved['c2'];
			}
			wp_redirect( '?' . http_build_query( $rp ) );
			exit;
		}
	}

	// ── Dohvat podataka ────────────────────────────────────────────────────
	$kategorije_lvl0 = array();
	$kategorije_lvl1 = array();
	$kategorije_lvl2 = array();
	$dodatne_fasete  = array();
	$proizvodi       = array();
	$greska          = null;
	$c1_je_list      = false;
	$yc_data         = null;

	if ( null !== $yc ) {
		$yc_data = mln_dohvati_yourchoice( $yc );
		if ( isset( $yc_data['error'] ) ) {
			$greska = $yc_data['error'];
		}
	} elseif ( ! $c0 ) {
		$kategorije_lvl0 = mln_dohvati_fasete( 'Master.CategoryPath.lvl0' );
	} elseif ( ! $c1 ) {
		$kategorije_lvl1 = mln_dohvati_fasete( 'Master.CategoryPath.lvl1', array( array( "Master.CategoryPath.lvl0:{$c0}" ) ) );
	} else {
		$kategorije_lvl2 = mln_dohvati_fasete( 'Master.CategoryPath.lvl2', array( array( "Master.CategoryPath.lvl1:{$c1}" ) ) );
		if ( ! $kategorije_lvl2 ) {
			$c1_je_list     = true;
			$base_filter    = array( array( "Master.CategoryPath.lvl1:{$c1}" ) );
			$dodatne_fasete = mln_dohvati_fasete_visestruko( array( 'MainMaterial', 'ColourGroup', 'ProductType' ), $base_filter );
			$p_filters      = $base_filter;
			if ( $mat ) {
				$p_filters[] = array_map( fn( $v ) => "MainMaterial:{$v}", $mat );
			}
			if ( $col ) {
				$p_filters[] = array_map( fn( $v ) => "ColourGroup:{$v}", $col );
			}
			if ( $typ ) {
				$p_filters[] = array_map( fn( $v ) => "ProductType:{$v}", $typ );
			}
			list( $proizvodi, $greska ) = mln_dohvati_proizvode( $p_filters, $q );
		} elseif ( $c2 ) {
			$lvl2_filter    = array( array_map( fn( $v ) => "Master.CategoryPath.lvl2:{$v}", $c2 ) );
			$dodatne_fasete = mln_dohvati_fasete_visestruko( array( 'MainMaterial', 'ColourGroup', 'ProductType' ), $lvl2_filter );
			$p_filters      = $lvl2_filter;
			if ( $mat ) {
				$p_filters[] = array_map( fn( $v ) => "MainMaterial:{$v}", $mat );
			}
			if ( $col ) {
				$p_filters[] = array_map( fn( $v ) => "ColourGroup:{$v}", $col );
			}
			if ( $typ ) {
				$p_filters[] = array_map( fn( $v ) => "ProductType:{$v}", $typ );
			}
			list( $proizvodi, $greska ) = mln_dohvati_proizvode( $p_filters, $q );
		}
	}

	// JSON payload za modal + spremanje (escaped za HTML atribut).
	$mkmodal = function ( array $it ) {
		return mln_h(
			wp_json_encode(
				array(
					'img'   => $it['img'],
					'title' => $it['naziv'],
					'code'  => $it['code'],
					'price' => $it['cijena'],
					'rows'  => $it['rows'],
					'desc'  => $it['desc'],
					'url'   => $it['url'],
					'save'  => $it['save'],
				),
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			)
		);
	};

	header( 'Content-Type: text/html; charset=UTF-8' );
	?>
<!doctype html>
<html lang="hr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>midocean katalog</title>
<script>document.documentElement.className=(function(){try{return localStorage.getItem('viewMode')||'view-list';}catch(e){return'view-list';}})();</script>
<link rel="stylesheet" href="<?php echo mln_h( MLN_URL ); ?>assets/catalog.css?ver=<?php echo mln_h( MLN_VERSION ); ?>">
</head>
<body>
<div class="bg-aurora"></div>
<div class="bg-grid"></div>
<header>
  <div class="brand-mark">
    <div class="brand-logo">m</div>
    <h1>midocean katalog</h1>
  </div>
  <form class="url-form" method="get" action="">
    <input type="url" name="url" placeholder="Zalijepi midocean.com link…"
           value="<?php echo mln_h( $_GET['url'] ?? '' ); ?>" autocomplete="off" spellcheck="false">
    <button type="submit">Idi →</button>
  </form>
  <?php if ( $url_error ) : ?>
  <p class="url-error"><?php echo mln_h( $url_error ); ?></p>
  <?php endif; ?>
</header>
<div class="wrap">

<nav class="breadcrumb">
  <?php if ( $c0 || $c1 || null !== $yc ) : ?>
    <a href="?">Sve kategorije</a>
  <?php else : ?>
    <span class="current">Sve kategorije</span>
  <?php endif; ?>

  <?php if ( null !== $yc ) : ?>
    <span class="sep">›</span>
    <span class="current">yourChoice<?php if ( ! empty( $yc_data['title'] ) ) : ?>: <?php echo mln_h( $yc_data['title'] ); ?><?php endif; ?></span>
  <?php elseif ( $c0 && $c1 ) : ?>
    <span class="sep">›</span>
    <a href="?<?php echo mln_h( http_build_query( array( 'c0' => $c0 ) ) ); ?>"><?php echo mln_h( mln_kratko_ime( $c0 ) ); ?></a>
    <span class="sep">›</span>
    <span class="current"><?php echo mln_h( mln_kratko_ime( $c1 ) ); ?></span>
  <?php elseif ( $c0 ) : ?>
    <span class="sep">›</span>
    <span class="current"><?php echo mln_h( mln_kratko_ime( $c0 ) ); ?></span>
  <?php endif; ?>
</nav>

<?php if ( null !== $yc ) : ?>
<?php // ── yourChoice content stranica: točan kurirani MTO set ── ?>
  <?php if ( $greska ) : ?>
  <p class="greska"><?php echo mln_h( $greska ); ?></p>

  <?php elseif ( ! empty( $yc_data['links'] ) ) : ?>
  <p class="section-title">yourChoice kolekcije</p>
  <div class="cat-grid">
    <?php $gi = 0; foreach ( $yc_data['links'] as $child_slug => $child_label ) : ?>
    <a class="cat-card reveal" style="--i:<?php echo (int) $gi++; ?>" href="?<?php echo mln_h( http_build_query( array( 'yc' => $child_slug ) ) ); ?>">
      <div class="name"><?php echo mln_h( $child_label ); ?></div>
    </a>
    <?php endforeach; ?>
  </div>

  <?php
	else :
		$yc_products = $yc_data['products'] ?? array();
		$items       = array();
		foreach ( $yc_products as $p ) {
			$code   = (string) ( $p['ProductCode'] ?? '' );
			$markup = (float) ( $p['Markup'] ?? 0 );
			$unit   = isset( $p['Price'] ) ? (float) $p['Price'] * ( 1 + $markup ) : null;
			$moq    = $p['MOQuantity'] ?? null;
			$disp   = $p['DispatchDays'] ?? null;
			$is_best = ! empty( $p['BestSellerHighlight'] );
			$is_new  = ! empty( $p['NewHighlight'] );
			$naziv  = (string) ( $p['ProductTitle'] ?? $code );
			$img    = (string) ( $p['Image'] ?? '' );
			$url    = MLN_PROIZVOD_URL . strtolower( $code ) . '-zid1mto_' . $code;
			$flag   = $is_best ? '★ Najprodavaniji' : ( $is_new ? '✦ Novo' : '' );
			$items[] = array(
				'code'   => $code,
				'naziv'  => $naziv,
				'img'    => $img,
				'url'    => $url,
				'cijena' => null !== $unit ? number_format( $unit, 0, ',', '.' ) . ' Ft' : 'Na upit',
				'moq'    => null !== $moq ? number_format( (int) $moq, 0, ',', '.' ) . ' kom' : '—',
				'disp'   => null !== $disp ? $disp . ' dana' : '—',
				'flag'   => $flag,
				'rows'   => array( array( 'Min. količina', null !== $moq ? number_format( (int) $moq, 0, ',', '.' ) . ' kom' : '—' ), array( 'Isporuka', null !== $disp ? $disp . ' dana' : '—' ) ),
				'desc'   => $flag,
				'save'   => array(
					'post_title'   => $naziv,
					'sifra'        => $code,
					'opis'         => $flag,
					'materijal'    => '',
					'slika_url'    => $img,
					'cijena_huf'   => null !== $unit ? (string) round( $unit ) : '',
					'zaliha'       => '',
					'proizvod_url' => $url,
					'object_id'    => '1mto_' . $code,
				),
			);
		}
		$cat_meta = $can_save && $items ? array(
			'key'       => 'yc_' . $yc,
			'naziv'     => $yc_data['title'] ?? $yc,
			'put'       => 'yourChoice › ' . ( $yc_data['title'] ?? $yc ),
			'izvor_url' => home_url( '/' . MLN_SLUG . '/' ) . '?' . http_build_query( array( 'yc' => $yc ) ),
		) : null;
	?>
  <div class="toolbar">
    <p class="section-title" style="margin:0;" id="tableCount"><?php echo count( $items ); ?> proizvoda</p>
    <?php if ( $items ) : ?>
    <input type="search" id="tableSearch" placeholder="Filtriraj po nazivu, šifri…" autocomplete="off" class="table-search">
    <div class="view-toggle" role="group" aria-label="Prikaz">
      <button type="button" data-view="view-list">☰ Lista</button>
      <button type="button" data-view="view-grid">▦ Blokovi</button>
    </div>
    <?php mln_render_save_category( $cat_meta, count( $items ) ); ?>
    <?php endif; ?>
  </div>

  <?php if ( $items ) : ?>
  <div class="products-list">
  <table>
    <thead>
      <tr><th>Slika</th><th>Proizvod</th><th>Šifra</th><th>Cijena/kom</th><th>Min. količina</th><th>Isporuka</th></tr>
    </thead>
    <tbody>
    <?php $gi = 0; foreach ( $items as $it ) : ?>
    <tr class="prod-row reveal" style="--i:<?php echo (int) $gi++; ?>" data-product="<?php echo $mkmodal( $it ); ?>">
      <td><?php if ( $it['img'] ) : ?><img class="thumb" src="<?php echo mln_h( $it['img'] ); ?>" alt="<?php echo mln_h( $it['naziv'] ); ?>" loading="lazy"><?php endif; ?></td>
      <td>
        <div class="naziv"><?php echo mln_h( $it['naziv'] ); ?></div>
        <?php if ( $it['flag'] ) : ?><div class="opis"><?php echo mln_h( $it['flag'] ); ?></div><?php endif; ?>
      </td>
      <td class="sifra"><?php echo mln_h( $it['code'] ); ?></td>
      <td class="cijena"><?php echo mln_h( $it['cijena'] ); ?></td>
      <td><?php echo mln_h( $it['moq'] ); ?></td>
      <td><?php echo mln_h( $it['disp'] ); ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <div class="products-grid">
    <?php $gi = 0; foreach ( $items as $it ) : ?>
    <div class="prod-card reveal" style="--i:<?php echo (int) $gi++; ?>" data-product="<?php echo $mkmodal( $it ); ?>">
      <?php if ( $it['img'] ) : ?><img class="pc-img" src="<?php echo mln_h( $it['img'] ); ?>" alt="<?php echo mln_h( $it['naziv'] ); ?>" loading="lazy"><?php else : ?><div class="pc-img-empty"></div><?php endif; ?>
      <div class="pc-title"><?php echo mln_h( $it['naziv'] ); ?></div>
      <div class="pc-code"><?php echo mln_h( $it['code'] ); ?></div>
      <?php if ( $it['flag'] ) : ?><div class="opis"><?php echo mln_h( $it['flag'] ); ?></div><?php endif; ?>
      <div class="pc-price"><?php echo mln_h( $it['cijena'] ); ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php else : ?>
  <p class="hint">Ova yourChoice stranica trenutno nema proizvoda.</p>
  <?php endif; ?>

  <?php endif; ?>

<?php elseif ( ! $c0 ) : ?>
<?php // ── Korak 1: lvl0 grid ── ?>
<p class="section-title">Odaberi kategoriju</p>
<div class="cat-grid">
  <?php $gi = 0; foreach ( $kategorije_lvl0 as $naziv => $broj ) : ?>
  <a class="cat-card reveal" style="--i:<?php echo (int) $gi++; ?>" href="?<?php echo mln_h( http_build_query( array( 'c0' => $naziv ) ) ); ?>">
    <div class="name"><?php echo mln_h( $naziv ); ?></div>
    <div class="count"><?php echo number_format( $broj, 0, ',', '.' ); ?> proizvoda</div>
  </a>
  <?php endforeach; ?>
</div>

<?php elseif ( ! $c1 ) : ?>
<?php // ── Korak 2: lvl1 grid ── ?>
<p class="section-title">Odaberi potkategoriju</p>
<div class="cat-grid">
  <?php $gi = 0; foreach ( $kategorije_lvl1 as $naziv => $broj ) : ?>
  <a class="cat-card reveal" style="--i:<?php echo (int) $gi++; ?>" href="?<?php echo mln_h( http_build_query( array( 'c0' => $c0, 'c1' => $naziv ) ) ); ?>">
    <div class="name"><?php echo mln_h( mln_kratko_ime( $naziv ) ); ?></div>
    <div class="count"><?php echo number_format( $broj, 0, ',', '.' ); ?> proizvoda</div>
  </a>
  <?php endforeach; ?>
</div>

<?php else : ?>
<?php // ── Korak 3+4: lvl2 tagovi + dodatni filteri + proizvodi ── ?>
<form method="get" id="mainForm" action="">
  <input type="hidden" name="c0" value="<?php echo mln_h( $c0 ); ?>">
  <input type="hidden" name="c1" value="<?php echo mln_h( $c1 ); ?>">

  <?php if ( ! $c1_je_list ) : ?>
  <p class="section-title">Odaberi vrste (može više)</p>
  <input type="search" class="tag-search" placeholder="Pretraži vrste…" data-cloud="lvl2Cloud" autocomplete="off">
  <div class="tag-cloud" id="lvl2Cloud" style="margin-bottom:20px;">
    <?php foreach ( $kategorije_lvl2 as $naziv => $broj ) : ?>
    <label class="tag-chip">
      <input type="checkbox" name="c2[]" value="<?php echo mln_h( $naziv ); ?>"
             <?php echo in_array( $naziv, $c2, true ) ? 'checked' : ''; ?>
             onchange="document.getElementById('mainForm').submit()">
      <span><?php echo mln_h( mln_kratko_ime( $naziv ) ); ?> <small>(<?php echo number_format( $broj, 0, ',', '.' ); ?>)</small></span>
    </label>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if ( ! $c1_je_list && ! $c2 ) : ?>
  <p class="hint">Odaberi jednu ili više vrsta iznad za prikaz proizvoda.</p>
  <?php else : ?>

  <?php if ( $greska ) : ?>
  <p class="greska"><?php echo mln_h( $greska ); ?></p>
  <?php else : ?>

  <hr class="divider">
  <?php
		$items = array();
		foreach ( $proizvodi as $t ) {
			$zaliha = $t['Stock'] ?? null;
			if ( null === $zaliha ) {
				$stock_txt = 'Po narudžbi';
				$stock_cls = 'upit';
			} elseif ( $zaliha > 0 ) {
				$stock_txt = number_format( $zaliha, 0, ',', '.' ) . ' kom';
				$stock_cls = 'ima';
			} else {
				$stock_txt = 'Rasprodano';
				$stock_cls = 'nema';
			}
			$naziv = (string) ( $t['ProductName'] ?? $t['ShortDescription'] ?? $t['Name'] ?? '—' );
			$opis  = ( $t['ProductName'] ?? null ) ? (string) ( $t['ShortDescription'] ?? '' ) : '';
			$code  = (string) ( $t['Name'] ?? $t['SKU'] ?? '' );
			$mat_s = implode( ', ', (array) ( $t['MainMaterial'] ?? array() ) );
			$img   = (string) ( $t['ImageURL'] ?? '' );
			$url   = MLN_PROIZVOD_URL . ( $t['PDPPath'] ?? '' );
			$huf   = $t['SalePrice']['HUF'] ?? null;
			$oid   = (string) ( $t['objectID'] ?? ( $t['Name'] ?? '' ) );
			$items[] = array(
				'naziv'    => $naziv,
				'opis'     => $opis,
				'code'     => $code,
				'mat'      => $mat_s,
				'img'      => $img,
				'url'      => $url,
				'cijena'   => mln_cijena( $huf ),
				'stockTxt' => $stock_txt,
				'stockCls' => $stock_cls,
				'rows'     => array( array( 'Materijal', $mat_s ?: '—' ), array( 'Zaliha', $stock_txt ) ),
				'desc'     => $opis,
				'save'     => array(
					'post_title'   => $naziv,
					'sifra'        => $code,
					'opis'         => $opis,
					'materijal'    => $mat_s,
					'slika_url'    => $img,
					'cijena_huf'   => null !== $huf ? (string) $huf : '',
					'zaliha'       => null !== $zaliha ? (string) $zaliha : '',
					'proizvod_url' => $url,
					'object_id'    => $oid,
				),
			);
		}
		$cat_meta = null;
		if ( $can_save && $items ) {
			if ( $c1_je_list ) {
				$cat_naziv = mln_kratko_ime( $c1 );
				$cat_put   = mln_kratko_ime( $c0 ) . ' › ' . mln_kratko_ime( $c1 );
				$cat_key   = 'cat_' . mln_kategorija_slug( mln_kratko_ime( $c0 ) ) . '__' . mln_kategorija_slug( mln_kratko_ime( $c1 ) );
			} else {
				$c2_names  = array_map( 'mln_kratko_ime', $c2 );
				$cat_naziv = 1 === count( $c2_names ) ? $c2_names[0] : ( mln_kratko_ime( $c1 ) . ' (' . count( $c2_names ) . ' vrste)' );
				$cat_put   = mln_kratko_ime( $c0 ) . ' › ' . mln_kratko_ime( $c1 ) . ' › ' . implode( ', ', $c2_names );
				$cat_key   = 'cat_' . mln_kategorija_slug( mln_kratko_ime( $c1 ) ) . '__' . implode( '_', array_map( 'mln_kategorija_slug', $c2_names ) );
			}
			$cat_meta = array(
				'key'       => $cat_key,
				'naziv'     => $cat_naziv,
				'put'       => $cat_put,
				'izvor_url' => home_url( '/' . MLN_SLUG . '/' ) . '?' . http_build_query( $_GET ),
			);
		}
	?>
  <div class="toolbar">
    <p class="section-title" style="margin:0;" id="tableCount"><?php echo count( $items ); ?> proizvoda</p>
    <?php
	if ( '' !== $q ) :
		$bez_q = $_GET;
		unset( $bez_q['q'] );
		?>
    <span class="qfilter">filtrirano: „<?php echo mln_h( $q ); ?>"
      <a href="?<?php echo mln_h( http_build_query( $bez_q ) ); ?>" title="Prikaži cijelu kategoriju">✕</a>
    </span>
    <?php endif; ?>
    <?php if ( $items ) : ?>
    <input type="search" id="tableSearch" placeholder="Filtriraj po opisu, šifri…" autocomplete="off" class="table-search">
    <div class="view-toggle" role="group" aria-label="Prikaz">
      <button type="button" data-view="view-list">☰ Lista</button>
      <button type="button" data-view="view-grid">▦ Blokovi</button>
    </div>
    <?php mln_render_save_category( $cat_meta, count( $items ) ); ?>
    <?php endif; ?>
  </div>

  <?php if ( $items ) : ?>
  <div class="products-list">
  <table>
    <thead>
      <tr><th>Slika</th><th>Proizvod</th><th>Šifra</th><th>Materijal</th><th>Cijena</th><th>Zaliha</th></tr>
    </thead>
    <tbody>
    <?php $gi = 0; foreach ( $items as $it ) : ?>
    <tr class="prod-row reveal" style="--i:<?php echo (int) $gi++; ?>" data-product="<?php echo $mkmodal( $it ); ?>">
      <td><?php if ( $it['img'] ) : ?><img class="thumb" src="<?php echo mln_h( $it['img'] ); ?>" alt="<?php echo mln_h( $it['naziv'] ); ?>" loading="lazy"><?php endif; ?></td>
      <td>
        <div class="naziv"><?php echo mln_h( $it['naziv'] ); ?></div>
        <?php if ( $it['opis'] ) : ?><div class="opis"><?php echo mln_h( $it['opis'] ); ?></div><?php endif; ?>
      </td>
      <td class="sifra"><?php echo mln_h( $it['code'] ); ?></td>
      <td><?php echo $it['mat'] ? mln_h( $it['mat'] ) : '—'; ?></td>
      <td class="cijena"><?php echo mln_h( $it['cijena'] ); ?></td>
      <td><span class="badge <?php echo mln_h( $it['stockCls'] ); ?>"><?php echo mln_h( $it['stockTxt'] ); ?></span></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <div class="products-grid">
    <?php $gi = 0; foreach ( $items as $it ) : ?>
    <div class="prod-card reveal" style="--i:<?php echo (int) $gi++; ?>" data-product="<?php echo $mkmodal( $it ); ?>">
      <?php if ( $it['img'] ) : ?><img class="pc-img" src="<?php echo mln_h( $it['img'] ); ?>" alt="<?php echo mln_h( $it['naziv'] ); ?>" loading="lazy"><?php else : ?><div class="pc-img-empty"></div><?php endif; ?>
      <div class="pc-title"><?php echo mln_h( $it['naziv'] ); ?></div>
      <div class="pc-code"><?php echo mln_h( $it['code'] ); ?></div>
      <div class="pc-price"><?php echo mln_h( $it['cijena'] ); ?></div>
      <div><span class="badge <?php echo mln_h( $it['stockCls'] ); ?>"><?php echo mln_h( $it['stockTxt'] ); ?></span></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php else : ?>
  <p class="hint">Nema proizvoda za odabrane filtre.</p>
  <?php endif; ?>

  <?php endif; // greska ?>

  <?php if ( $dodatne_fasete ) : ?>
  <div class="facet-groups">
    <?php
		$facet_meta = array(
			'MainMaterial' => array(
				'label'  => 'Materijal',
				'key'    => 'mat',
				'active' => $mat,
			),
			'ColourGroup'  => array(
				'label'  => 'Boja',
				'key'    => 'col',
				'active' => $col,
			),
			'ProductType'  => array(
				'label'  => 'Tip proizvoda',
				'key'    => 'typ',
				'active' => $typ,
			),
		);
		foreach ( $dodatne_fasete as $facet_key => $values ) :
			if ( ! $values ) {
				continue;
			}
			$meta     = $facet_meta[ $facet_key ] ?? array(
				'label'  => $facet_key,
				'key'    => $facet_key,
				'active' => array(),
			);
			$cloud_id = 'cloud_' . preg_replace( '/\W+/', '_', $facet_key );
		?>
    <div class="facet-group">
      <p class="section-title"><?php echo mln_h( $meta['label'] ); ?></p>
      <input type="search" class="tag-search" placeholder="Pretraži…" data-cloud="<?php echo mln_h( $cloud_id ); ?>" autocomplete="off">
      <div class="tag-cloud" id="<?php echo mln_h( $cloud_id ); ?>">
        <?php foreach ( $values as $val => $cnt ) : ?>
        <label class="tag-chip">
          <input type="checkbox" name="<?php echo mln_h( $meta['key'] ); ?>[]" value="<?php echo mln_h( $val ); ?>"
                 <?php echo in_array( $val, $meta['active'], true ) ? 'checked' : ''; ?>
                 onchange="document.getElementById('mainForm').submit()">
          <span><?php echo mln_h( $val ); ?> <small>(<?php echo number_format( $cnt, 0, ',', '.' ); ?>)</small></span>
        </label>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php endif; // c2 ?>
</form>
<?php endif; ?>

</div>
<footer>Izvor: midocean.com · dohvaćeno <?php echo mln_h( wp_date( 'd.m.Y. H:i' ) ); ?> h</footer>

<?php // ── Modal proizvoda (puni se klijentski iz data-product) ── ?>
<div class="modal-overlay" id="modal" aria-hidden="true">
  <div class="modal" role="dialog" aria-modal="true" aria-labelledby="m-title">
    <button class="modal-close" type="button" aria-label="Zatvori">✕</button>
    <div id="m-img-wrap"></div>
    <h2 id="m-title"></h2>
    <div class="m-code" id="m-code"></div>
    <div class="m-price" id="m-price"></div>
    <ul class="m-rows" id="m-rows"></ul>
    <p class="m-desc" id="m-desc"></p>
    <div class="m-actions">
      <?php if ( $can_save ) : ?>
      <button class="m-save" id="m-save" type="button">★ Spremi u WordPress</button>
      <?php endif; ?>
      <a class="m-link" id="m-link" target="_blank" rel="noopener">Otvori na midocean.com →</a>
    </div>
  </div>
</div>

<?php if ( $can_save ) : ?>
<script>window.MLN_SAVE = { url: <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, nonce: <?php echo wp_json_encode( wp_create_nonce( 'mln_save' ) ); ?> };</script>
<?php endif; ?>
<script src="<?php echo mln_h( MLN_URL ); ?>assets/catalog.js?ver=<?php echo mln_h( MLN_VERSION ); ?>"></script>
<script src="<?php echo mln_h( MLN_URL ); ?>assets/cart.js?ver=<?php echo mln_h( MLN_VERSION ); ?>"></script>
</body>
</html>
	<?php
}
