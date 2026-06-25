<?php
/**
 * Theme-less prikaz spremljenih CPT-ova (kategorija + proizvod).
 *
 * Problem: `mln_proizvod` i `mln_kategorija` su javni CPT-ovi, pa "Pregledaj"
 * (View) u administraciji otvara njihov permalink koji aktivna tema renderira
 * bez ikakvog znanja o spremljenim proizvodima/ACF poljima → prazna stranica.
 *
 * Rješenje (isto kao preglednik): presretni single permalink i ispiši vlastitu
 * dark-UI stranicu BEZ teme – kategorija prikazuje sve svoje proizvode
 * (hijerarhijski, preko post_parent) sa slikom i podacima, a proizvod svoju
 * detaljnu stranicu. Plus admin meta-box s istim pregledom na ekranu uređivanja.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* =========================================================================
 * Čitanje spremljenih vrijednosti (ACF ako postoji, inače post meta).
 * ====================================================================== */

/** Vrijednost spremljenog polja (ACF -> meta fallback). */
function mln_pv( int $post_id, string $name ) {
	if ( function_exists( 'get_field' ) ) {
		return get_field( $name, $post_id );
	}
	return get_post_meta( $post_id, $name, true );
}

/** Slika proizvoda: istaknuta slika (preuzeta u Media Library), inače spremljeni URL. */
function mln_pimg( int $post_id, string $size = 'medium' ): string {
	$url = get_the_post_thumbnail_url( $post_id, $size );
	if ( $url ) {
		return (string) $url;
	}
	return (string) mln_pv( $post_id, 'mln_slika_url' );
}

/** Zaliha → [tekst, css-klasa] (isto formatiranje kao u pregledniku). */
function mln_zaliha_badge( $raw ): array {
	if ( '' === $raw || null === $raw || false === $raw ) {
		return array( 'Po narudžbi', 'upit' );
	}
	$n = (int) $raw;
	if ( $n > 0 ) {
		return array( number_format( $n, 0, ',', '.' ) . ' kom', 'ima' );
	}
	return array( 'Rasprodano', 'nema' );
}

/** Normaliziraj spremljeni proizvod (post) u stavku za prikaz. */
function mln_view_item( int $pid ): array {
	$cijena_raw = mln_pv( $pid, 'mln_cijena_huf' );
	$zaliha_raw = mln_pv( $pid, 'mln_zaliha' );
	list( $stock_txt, $stock_cls ) = mln_zaliha_badge( $zaliha_raw );

	return array(
		'id'        => $pid,
		'naziv'     => get_the_title( $pid ),
		'opis'      => (string) mln_pv( $pid, 'mln_opis' ),
		'code'      => (string) mln_pv( $pid, 'mln_sifra' ),
		'mat'       => (string) mln_pv( $pid, 'mln_materijal' ),
		'img'       => mln_pimg( $pid ),
		'url'       => (string) mln_pv( $pid, 'mln_proizvod_url' ),
		'permalink' => (string) get_permalink( $pid ),
		'cijena'    => mln_cijena( '' === $cijena_raw || null === $cijena_raw ? null : (float) $cijena_raw ),
		'stockTxt'  => $stock_txt,
		'stockCls'  => $stock_cls,
	);
}

/* =========================================================================
 * Presretanje single permalinka – render bez teme.
 * ====================================================================== */

add_action( 'template_redirect', 'mln_render_single_view' );
function mln_render_single_view() {
	if ( is_singular( MLN_CAT_CPT ) ) {
		nocache_headers();
		mln_render_category_single( (int) get_queried_object_id() );
		exit;
	}
	if ( is_singular( MLN_CPT ) ) {
		nocache_headers();
		mln_render_product_single( (int) get_queried_object_id() );
		exit;
	}
}

/** Zajednički <head> + zaglavlje (dark UI, dijeli catalog.css/.js). */
function mln_view_head( string $title ) {
	header( 'Content-Type: text/html; charset=UTF-8' );
	?>
<!doctype html>
<html lang="hr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo mln_h( $title ); ?> · midocean katalog</title>
<script>document.documentElement.className=(function(){try{return localStorage.getItem('viewMode')||'view-list';}catch(e){return'view-list';}})();</script>
<link rel="stylesheet" href="<?php echo mln_h( MLN_URL ); ?>assets/catalog.css?ver=<?php echo mln_h( MLN_VERSION ); ?>">
<style>
.pv-back { margin-left:auto; display:inline-flex; align-items:center; gap:6px; padding:8px 16px; border-radius:10px; background:var(--card); border:1px solid var(--line); color:var(--brand); text-decoration:none; font-weight:600; font-size:13px; transition:border-color .14s,color .14s; }
.pv-back:hover { border-color:var(--brand); color:#fff; }
.pv-title { font-size:26px; font-weight:800; margin:0 0 6px; letter-spacing:-.3px; line-height:1.2; }
.pv-meta { display:flex; gap:7px 16px; flex-wrap:wrap; align-items:center; color:var(--muted); font-size:13px; margin-bottom:24px; }
.pv-meta a { color:var(--brand); text-decoration:none; font-weight:600; }
.pv-meta a:hover { color:#fff; }
.pv-detail { display:grid; grid-template-columns:minmax(0,360px) 1fr; gap:30px; align-items:start; }
@media (max-width:680px){ .pv-detail{ grid-template-columns:1fr; } }
.pv-media img, .pv-media .pv-empty { width:100%; aspect-ratio:1/1; object-fit:contain; background:#081a2e; border:1px solid var(--line); border-radius:18px; display:block; }
.pv-code { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:13px; color:var(--muted); margin-bottom:8px; }
.pv-price { font-size:26px; font-weight:800; color:var(--brand); margin-bottom:16px; }
.pv-rows { list-style:none; padding:0; margin:0 0 18px; }
.pv-rows li { display:flex; justify-content:space-between; gap:14px; padding:10px 0; border-bottom:1px solid var(--line); font-size:14px; }
.pv-rows li:last-child { border-bottom:0; }
.pv-rows li b { color:var(--muted); font-weight:500; }
.pv-desc { font-size:14px; line-height:1.6; opacity:.85; margin:0 0 22px; }
.pv-actions { display:flex; gap:12px; flex-wrap:wrap; align-items:center; }
.pv-link { display:inline-flex; align-items:center; padding:11px 20px; border-radius:12px; background:var(--grad); color:#04101d; font-weight:700; text-decoration:none; transition:transform .12s,box-shadow .16s; }
.pv-link:hover { transform:translateY(-1px); box-shadow:0 8px 22px var(--brand-glow); }
td.acts { white-space:nowrap; text-align:right; }
.pc-acts { margin-top:auto; }
.pc-acts a.btn { font-size:13px; }
</style>
</head>
<body>
<div class="bg-aurora"></div>
<div class="bg-grid"></div>
<header>
  <div class="brand-mark">
    <div class="brand-logo">m</div>
    <h1>midocean katalog</h1>
  </div>
  <a class="pv-back" href="<?php echo esc_url( home_url( '/' . MLN_SLUG . '/' ) ); ?>">← Preglednik kataloga</a>
</header>
<div class="wrap">
	<?php
}

function mln_view_foot() {
	?>
</div>
<footer>Spremljeno u WordPress · midocean katalog</footer>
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
      <a class="m-link" id="m-link" target="_blank" rel="noopener">Otvori na midocean.com →</a>
    </div>
  </div>
</div>
<script src="<?php echo mln_h( MLN_URL ); ?>assets/catalog.js?ver=<?php echo mln_h( MLN_VERSION ); ?>"></script>
</body>
</html>
	<?php
}

/** data-product JSON za modal (escaped za HTML atribut); bez `save` ključa. */
function mln_view_modal_json( array $it ): string {
	return mln_h(
		wp_json_encode(
			array(
				'img'   => $it['img'],
				'title' => $it['naziv'],
				'code'  => $it['code'],
				'price' => $it['cijena'],
				'rows'  => array(
					array( 'Materijal', $it['mat'] ?: '—' ),
					array( 'Zaliha', $it['stockTxt'] ),
				),
				'desc'  => $it['opis'],
				'url'   => $it['url'],
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		)
	);
}

/* =========================================================================
 * Render: spremljena KATEGORIJA (+ njezini proizvodi, hijerarhijski).
 * ====================================================================== */

function mln_render_category_single( int $cat_id ) {
	$naziv = get_the_title( $cat_id );
	$put   = (string) mln_pv( $cat_id, 'mln_cat_put' );
	$izvor = (string) mln_pv( $cat_id, 'mln_cat_izvor' );

	$children = get_posts(
		array(
			'post_type'      => MLN_CPT,
			'post_parent'    => $cat_id,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		)
	);
	$items = array_map( fn( $p ) => mln_view_item( (int) $p->ID ), $children );

	mln_view_head( $naziv );
	?>
<nav class="breadcrumb">
  <a href="<?php echo esc_url( home_url( '/' . MLN_SLUG . '/' ) ); ?>">Preglednik</a>
  <span class="sep">›</span>
  <span class="current">Spremljene kategorije</span>
  <span class="sep">›</span>
  <span class="current"><?php echo mln_h( $naziv ); ?></span>
</nav>

<h2 class="pv-title"><?php echo mln_h( $naziv ); ?></h2>
<div class="pv-meta">
  <?php if ( $put ) : ?><span><?php echo mln_h( $put ); ?></span><?php endif; ?>
  <span><?php echo count( $items ); ?> proizvoda</span>
  <?php if ( $izvor ) : ?><a href="<?php echo esc_url( $izvor ); ?>">Otvori u pregledniku →</a><?php endif; ?>
</div>

<?php if ( ! $items ) : ?>
<p class="hint">U ovoj kategoriji još nema spremljenih proizvoda.</p>
<?php else : ?>
<div class="toolbar">
  <p class="section-title" style="margin:0;" id="tableCount"><?php echo count( $items ); ?> proizvoda</p>
  <input type="search" id="tableSearch" placeholder="Filtriraj po nazivu, šifri…" autocomplete="off" class="table-search">
  <div class="view-toggle" role="group" aria-label="Prikaz">
    <button type="button" data-view="view-list">☰ Lista</button>
    <button type="button" data-view="view-grid">▦ Blokovi</button>
  </div>
</div>

<div class="products-list">
<table>
  <thead>
    <tr><th>Slika</th><th>Proizvod</th><th>Šifra</th><th>Materijal</th><th>Cijena</th><th>Zaliha</th><th></th></tr>
  </thead>
  <tbody>
  <?php $gi = 0; foreach ( $items as $it ) : ?>
  <tr class="prod-row reveal" style="--i:<?php echo (int) $gi++; ?>" data-product="<?php echo mln_view_modal_json( $it ); ?>">
    <td><?php if ( $it['img'] ) : ?><img class="thumb" src="<?php echo mln_h( $it['img'] ); ?>" alt="<?php echo mln_h( $it['naziv'] ); ?>" loading="lazy"><?php endif; ?></td>
    <td>
      <div class="naziv"><?php echo mln_h( $it['naziv'] ); ?></div>
      <?php if ( $it['opis'] ) : ?><div class="opis"><?php echo mln_h( $it['opis'] ); ?></div><?php endif; ?>
    </td>
    <td class="sifra"><?php echo mln_h( $it['code'] ); ?></td>
    <td><?php echo $it['mat'] ? mln_h( $it['mat'] ) : '—'; ?></td>
    <td class="cijena"><?php echo mln_h( $it['cijena'] ); ?></td>
    <td><span class="badge <?php echo mln_h( $it['stockCls'] ); ?>"><?php echo mln_h( $it['stockTxt'] ); ?></span></td>
    <td class="acts"><a class="btn" href="<?php echo esc_url( $it['permalink'] ); ?>">Detalji →</a></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<div class="products-grid">
  <?php $gi = 0; foreach ( $items as $it ) : ?>
  <div class="prod-card reveal" style="--i:<?php echo (int) $gi++; ?>" data-product="<?php echo mln_view_modal_json( $it ); ?>">
    <?php if ( $it['img'] ) : ?><img class="pc-img" src="<?php echo mln_h( $it['img'] ); ?>" alt="<?php echo mln_h( $it['naziv'] ); ?>" loading="lazy"><?php else : ?><div class="pc-img-empty"></div><?php endif; ?>
    <div class="pc-title"><?php echo mln_h( $it['naziv'] ); ?></div>
    <div class="pc-code"><?php echo mln_h( $it['code'] ); ?></div>
    <div class="pc-price"><?php echo mln_h( $it['cijena'] ); ?></div>
    <div class="pc-acts"><a class="btn" href="<?php echo esc_url( $it['permalink'] ); ?>">Detalji →</a></div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>
	<?php
	mln_view_foot();
}

/* =========================================================================
 * Render: spremljeni PROIZVOD (detaljna stranica).
 * ====================================================================== */

function mln_render_product_single( int $pid ) {
	$it        = mln_view_item( $pid );
	$parent_id = (int) wp_get_post_parent_id( $pid );
	$mat       = $it['mat'];

	mln_view_head( $it['naziv'] );
	?>
<nav class="breadcrumb">
  <a href="<?php echo esc_url( home_url( '/' . MLN_SLUG . '/' ) ); ?>">Preglednik</a>
  <span class="sep">›</span>
  <?php if ( $parent_id ) : ?>
  <a href="<?php echo esc_url( get_permalink( $parent_id ) ); ?>"><?php echo mln_h( get_the_title( $parent_id ) ); ?></a>
  <span class="sep">›</span>
  <?php else : ?>
  <span class="current">Spremljeni proizvodi</span>
  <span class="sep">›</span>
  <?php endif; ?>
  <span class="current"><?php echo mln_h( $it['naziv'] ); ?></span>
</nav>

<div class="pv-detail">
  <div class="pv-media">
    <?php if ( $it['img'] ) : ?>
    <img src="<?php echo mln_h( $it['img'] ); ?>" alt="<?php echo mln_h( $it['naziv'] ); ?>">
    <?php else : ?>
    <div class="pv-empty"></div>
    <?php endif; ?>
  </div>
  <div class="pv-info">
    <h2 class="pv-title"><?php echo mln_h( $it['naziv'] ); ?></h2>
    <?php if ( $it['code'] ) : ?><div class="pv-code"><?php echo mln_h( $it['code'] ); ?></div><?php endif; ?>
    <div class="pv-price"><?php echo mln_h( $it['cijena'] ); ?></div>
    <ul class="pv-rows">
      <li><b>Zaliha</b><span class="badge <?php echo mln_h( $it['stockCls'] ); ?>"><?php echo mln_h( $it['stockTxt'] ); ?></span></li>
      <?php if ( $mat ) : ?><li><b>Materijal</b><span><?php echo mln_h( $mat ); ?></span></li><?php endif; ?>
      <?php if ( $it['code'] ) : ?><li><b>Šifra (SKU)</b><span class="sifra"><?php echo mln_h( $it['code'] ); ?></span></li><?php endif; ?>
    </ul>
    <?php if ( $it['opis'] ) : ?><p class="pv-desc"><?php echo mln_h( $it['opis'] ); ?></p><?php endif; ?>
    <div class="pv-actions">
      <?php if ( $it['url'] ) : ?><a class="pv-link" href="<?php echo esc_url( $it['url'] ); ?>" target="_blank" rel="noopener">Otvori na midocean.com →</a><?php endif; ?>
      <?php if ( $parent_id ) : ?><a class="pv-back" style="margin-left:0;" href="<?php echo esc_url( get_permalink( $parent_id ) ); ?>">← Natrag na kategoriju</a><?php endif; ?>
    </div>
  </div>
</div>
	<?php
	mln_view_foot();
}

/* =========================================================================
 * Admin meta-box: proizvodi u spremljenoj kategoriji (slika + podaci),
 * vidljivo odmah na ekranu uređivanja kategorije.
 * ====================================================================== */

add_action( 'add_meta_boxes', function () {
	add_meta_box(
		'mln_cat_products',
		'Proizvodi u ovoj kategoriji',
		'mln_cat_products_metabox',
		MLN_CAT_CPT,
		'normal',
		'high'
	);
} );

function mln_cat_products_metabox( $post ) {
	$children = get_posts(
		array(
			'post_type'      => MLN_CPT,
			'post_parent'    => $post->ID,
			'post_status'    => array( 'publish', 'draft', 'pending' ),
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		)
	);

	if ( ! $children ) {
		echo '<p style="color:#646970;margin:6px 0;">Ova kategorija još nema povezanih proizvoda. Spremi je iz preglednika kataloga gumbom „Spremi cijelu kategoriju".</p>';
		return;
	}

	$view = get_permalink( $post->ID );
	echo '<p style="margin:4px 0 12px;">' . count( $children ) . ' proizvoda · <a href="' . esc_url( $view ) . '" target="_blank" rel="noopener">Otvori javni prikaz kategorije ↗</a></p>';
	echo '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px;">';

	foreach ( $children as $child ) {
		$pid    = (int) $child->ID;
		$img    = mln_pimg( $pid, 'thumbnail' );
		$code   = (string) mln_pv( $pid, 'mln_sifra' );
		$cijena = mln_pv( $pid, 'mln_cijena_huf' );
		$cijena = mln_cijena( '' === $cijena || null === $cijena ? null : (float) $cijena );
		$edit   = get_edit_post_link( $pid );

		echo '<div style="border:1px solid #dcdcde;border-radius:8px;padding:10px;background:#fff;">';
		if ( $img ) {
			echo '<img src="' . esc_url( $img ) . '" alt="" style="width:100%;aspect-ratio:1/1;object-fit:contain;background:#f6f7f7;border-radius:6px;border:1px solid #f0f0f1;">';
		} else {
			echo '<div style="width:100%;aspect-ratio:1/1;background:#f6f7f7;border-radius:6px;border:1px solid #f0f0f1;"></div>';
		}
		echo '<div style="font-weight:600;font-size:13px;margin-top:8px;line-height:1.3;">' . esc_html( get_the_title( $pid ) ) . '</div>';
		if ( $code ) {
			echo '<div style="font-family:monospace;font-size:12px;color:#646970;margin-top:2px;">' . esc_html( $code ) . '</div>';
		}
		echo '<div style="font-weight:700;color:#135e96;margin-top:4px;font-size:13px;">' . esc_html( $cijena ) . '</div>';
		if ( $edit ) {
			echo '<a href="' . esc_url( $edit ) . '" style="display:inline-block;margin-top:6px;font-size:12px;">Uredi →</a>';
		}
		echo '</div>';
	}

	echo '</div>';
}
