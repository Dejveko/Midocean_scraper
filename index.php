<?php
/**
 * midocean katalog — dinamički preglednik kategorija
 * Korak 1: glavna kategorija → Korak 2: potkategorija → Korak 3: listovi (multi-tag) → filteri → tablica
 */

const ALGOLIA_APP  = 'ZDHL6PW6U1';
const ALGOLIA_KEY  = '2a5a5a9d3411a20c40f842f0b989f59e'; // javni "search" ključ (isti kao na midocean.com)
const ALGOLIA_IDX  = 'midocean-CEE-ProductsNEWISH-prd-en_US';
const PROIZVOD_URL = 'https://www.midocean.com/central-europe/us/huf/';
const MIDOCEAN_BASE = 'https://www.midocean.com/central-europe/us/huf'; // bez završne kose crte

// midocean MTO "product configurator" API — služi kurirane yourChoice kolekcije.
// yourChoice stranice (/content/your…) NISU u Algolia indeksu: definirane su u Contentfulu
// kao skup MTO podkategorija i poslužene ovim API-jem. Token je statički (ugrađen u midocean
// PWA, isti za sve anonimne posjetitelje); ako jednom istekne, treba ga osvježiti iz mrežnog
// poziva stvarne yourChoice stranice (zaglavlje `x-token`).
const MTO_API      = 'https://apim-mid-westeurope.azure-api.net/productconfigurator-api-intershop-webcomponents';
const MTO_TOKEN    = 'PI40KViZLijDi/iTpYdOAewZBsOjTEt1HQQDVP3uIz+xZXupxtBZvXbUV3nDjALd0DWxAmKUz3o4EE9CLmropw==';
const MTO_CUSTOMER = '999';      // generički anonimni kupac
const MTO_REGION   = 'CEE';
const MTO_CURRENCY = 'HUF';
const MTO_LANG     = 'en';

// ── URL state ─────────────────────────────────────────────────────────────────
$c0  = isset($_GET['c0'])  ? trim((string)$_GET['c0'])  : null;
$c1  = isset($_GET['c1'])  ? trim((string)$_GET['c1'])  : null;
$c2  = array_values(array_filter(array_map('trim', (array)($_GET['c2']  ?? []))));
$mat = array_values(array_filter(array_map('trim', (array)($_GET['mat'] ?? []))));
$col = array_values(array_filter(array_map('trim', (array)($_GET['col'] ?? []))));
$typ = array_values(array_filter(array_map('trim', (array)($_GET['typ'] ?? []))));
$q   = isset($_GET['q'])   ? trim((string)$_GET['q'])   : '';   // pre-seed for table filter
$yc  = isset($_GET['yc'])  ? trim((string)$_GET['yc'])  : null; // yourChoice content slug

// ── Algolia helpers ───────────────────────────────────────────────────────────

function algolia_post(string $params): array|string
{
    $ch = curl_init('https://' . ALGOLIA_APP . '-dsn.algolia.net/1/indexes/' . ALGOLIA_IDX . '/query');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode(['params' => $params]),
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'X-Algolia-Application-Id: ' . ALGOLIA_APP,
            'X-Algolia-API-Key: ' . ALGOLIA_KEY,
        ],
        CURLOPT_TIMEOUT => 20,
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($resp === false) return $err ?: 'cURL greška';
    return json_decode($resp, true) ?? 'Neispravan JSON odgovor';
}

/** Build Algolia params string; arrays are JSON-encoded before URL-encoding. */
function algolia_params(array $opts): string
{
    $flat = [];
    foreach ($opts as $k => $v) {
        $flat[$k] = is_array($v) ? json_encode($v) : $v;
    }
    return http_build_query($flat);
}

/**
 * Fetch all values for one facet field, optionally pre-filtered.
 * Returns ['Value' => count, ...] sorted by count desc.
 */
function dohvati_fasete(string $field, array $filters = []): array
{
    $opts = ['hitsPerPage' => 0, 'facets' => [$field], 'maxValuesPerFacet' => 1000];
    if ($filters) $opts['facetFilters'] = $filters;
    $res = algolia_post(algolia_params($opts));
    if (!is_array($res)) return [];
    $vals = $res['facets'][$field] ?? [];
    arsort($vals);
    return $vals;
}

/**
 * Fetch values for multiple facet fields in one request.
 * Returns ['FieldName' => ['Value' => count, ...], ...]
 */
function dohvati_fasete_visestruko(array $fields, array $filters = []): array
{
    $opts = ['hitsPerPage' => 0, 'facets' => $fields];
    if ($filters) $opts['facetFilters'] = $filters;
    $res = algolia_post(algolia_params($opts));
    if (!is_array($res)) return [];
    $result = [];
    foreach ($fields as $f) {
        $vals = $res['facets'][$f] ?? [];
        arsort($vals);
        $result[$f] = $vals;
    }
    return $result;
}

/** Fetch products matching $filters, optionally narrowed by a text $query. Returns [$hits, $error|null]. */
function dohvati_proizvode(array $filters, string $query = ''): array
{
    $opts = ['hitsPerPage' => 200, 'facetFilters' => $filters];
    if ($query !== '') $opts['query'] = $query;
    $res = algolia_post(algolia_params($opts));
    if (!is_array($res)) return [[], is_string($res) ? $res : 'Neočekivan odgovor'];
    return [$res['hits'] ?? [], null];
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function cijena(?float $huf): string
{
    return $huf ? number_format($huf, 0, ',', '.') . ' Ft' : 'Na upit';
}

/** Last segment of a "A > B > C" category path. */
function kratko_ime(string $path): string
{
    $parts = explode(' > ', $path);
    return end($parts);
}

/** Convert a category name to its URL slug equivalent ("Bags & travel" → "bags-travel"). */
function kategorija_slug(string $name): string
{
    $s = strtolower($name);
    $s = preg_replace('/\s*&\s*/', '-', $s);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim($s, '-');
}

/**
 * Given a list of category names from a breadcrumb, walk down the Algolia tree
 * and return ['c0' => ..., 'c1' => ..., 'c2' => [...]] or ['error' => ...].
 */
function resolve_from_names(array $names): array
{
    $c0 = $c1 = null;
    $c2 = [];

    $all0 = dohvati_fasete('Master.CategoryPath.lvl0');
    foreach (array_keys($all0) as $cat) {
        if (strcasecmp($cat, $names[0]) === 0) { $c0 = $cat; break; }
    }
    if (!$c0) return ['error' => "Nije pronađena kategorija: {$names[0]}"];
    if (!isset($names[1])) return ['c0' => $c0];

    $all1 = dohvati_fasete('Master.CategoryPath.lvl1', [["Master.CategoryPath.lvl0:{$c0}"]]);
    foreach (array_keys($all1) as $cat) {
        if (strcasecmp(kratko_ime($cat), $names[1]) === 0) { $c1 = $cat; break; }
    }
    if (!$c1) return ['error' => "Nije pronađena potkategorija: {$names[1]}"];
    if (!isset($names[2])) return ['c0' => $c0, 'c1' => $c1];

    $all2 = dohvati_fasete('Master.CategoryPath.lvl2', [["Master.CategoryPath.lvl1:{$c1}"]]);
    foreach (array_keys($all2) as $cat) {
        if (strcasecmp(kratko_ime($cat), $names[2]) === 0) { $c2[] = $cat; }
    }
    if (empty($c2)) return ['error' => "Nije pronađena podkategorija: {$names[2]}"];
    return ['c0' => $c0, 'c1' => $c1, 'c2' => $c2];
}

/**
 * Try slug-based matching for regular category URLs.
 * e.g. path segments ['bags-travel', 'business-bags', 'laptop-bags']
 */
function resolve_via_slugs(array $segments): array
{
    $c0 = $c1 = null;
    $c2 = [];

    $all0 = dohvati_fasete('Master.CategoryPath.lvl0');
    foreach (array_keys($all0) as $cat) {
        if (kategorija_slug($cat) === $segments[0]) { $c0 = $cat; break; }
    }
    if (!$c0) return ['error' => "Nije pronađen slug kategorije: {$segments[0]}"];
    if (!isset($segments[1])) return ['c0' => $c0];

    $all1 = dohvati_fasete('Master.CategoryPath.lvl1', [["Master.CategoryPath.lvl0:{$c0}"]]);
    foreach (array_keys($all1) as $cat) {
        if (kategorija_slug(kratko_ime($cat)) === $segments[1]) { $c1 = $cat; break; }
    }
    if (!$c1) return ['error' => "Nije pronađen slug potkategorije: {$segments[1]}"];
    if (!isset($segments[2])) return ['c0' => $c0, 'c1' => $c1];

    $all2 = dohvati_fasete('Master.CategoryPath.lvl2', [["Master.CategoryPath.lvl1:{$c1}"]]);
    foreach (array_keys($all2) as $cat) {
        if (kategorija_slug(kratko_ime($cat)) === $segments[2]) { $c2[] = $cat; }
    }
    if (empty($c2)) return ['error' => "Nije pronađen slug podkategorije: {$segments[2]}"];
    return ['c0' => $c0, 'c1' => $c1, 'c2' => $c2];
}

/** Simple cURL GET. Returns body string, or false on failure. */
function http_get(string $url, array $headers = []): string|false
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_USERAGENT      => 'Mozilla/5.0',
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);
    return $resp;
}

/**
 * Fetch the curated MTO products for one (categoryId, subCategoryId) pair from
 * midocean's product-configurator API — the exact call the real yourChoice page makes.
 * Returns a list of product arrays (ProductCode, ProductTitle, Image, Price, MOQuantity, …).
 */
function mto_kategorija(string $categoryId, string $subId): array
{
    $url = MTO_API . "/productCategory/{$categoryId}/categorycomponent/"
         . MTO_REGION . '/' . MTO_CURRENCY . '/' . MTO_LANG
         . '?subCategory=' . rawurlencode($subId);
    $resp = http_get($url, [
        'Content-Type: application/json',
        'x-token: ' . MTO_TOKEN,
        'x-customerId: ' . MTO_CUSTOMER,
    ]);
    $data = json_decode((string)$resp, true);
    return (is_array($data) && array_is_list($data)) ? $data : [];
}

/**
 * Resolve a yourChoice "content" page (/content/<slug>) to its EXACT curated set.
 *
 * yourChoice pages are NOT in the Algolia index — they are curated in Contentful as a
 * set of MTO sub-category IDs and served by midocean's product-configurator API. So we
 * reproduce the real site exactly: fetch the page, read its category/subcategory IDs,
 * then call the MTO API (the same call the page's own JS makes).
 *
 * Returns one of:
 *   ['title'=>…, 'products'=>[…]]            product page (MTO products, real price/MOQ)
 *   ['title'=>…, 'links'=>['slug'=>label,…]] hub page (e.g. youroffice → its sub-pages)
 *   ['error'=>…]                             slug not found / not a yourChoice page
 */
function dohvati_yourchoice(string $slug): array
{
    $html = http_get(MIDOCEAN_BASE . '/content/' . rawurlencode($slug));
    if (!is_string($html) || $html === '') {
        return ['error' => "Ne mogu dohvatiti midocean stranicu za «{$slug}»."];
    }

    // Page title (Contentful display name), tidied up: "Category page: YC Techmate USBs" → "Techmate USBs".
    $title = $slug;
    if (preg_match('/"contentfulDisplayname":"([^"]*)"/', $html, $m)) {
        $title = trim(preg_replace(['/^Category page:\s*/i', '/^YC\s+/i', '/\s*\(delete\?\)\s*$/i'], '', $m[1]));
    }

    // (categoryId, subCategoryId) pairs from each YourChoice MTO component on the page.
    // The two attributes are parallel comma-lists (one categoryId per subCategoryId).
    $pairs = [];
    if (preg_match_all('/"subcategoryIDs":"([^"]*)","categoryIDs":"([^"]*)"/', $html, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $set) {
            $subs = array_values(array_filter(explode(',', $set[1])));
            $cats = array_values(array_filter(explode(',', $set[2])));
            foreach ($subs as $i => $sub) {
                $cat = $cats[$i] ?? ($cats[0] ?? null);
                if ($cat) $pairs[] = [$cat, $sub];
            }
        }
    }

    // Product page: gather the curated products from the MTO API (dedupe by code, keep site order).
    if ($pairs) {
        $products = []; $seen = [];
        foreach ($pairs as [$cat, $sub]) {
            foreach (mto_kategorija($cat, $sub) as $p) {
                $code = $p['ProductCode'] ?? null;
                if ($code === null || isset($seen[$code])) continue;
                $seen[$code] = true;
                $products[] = $p;
            }
        }
        usort($products, fn($a, $b) => ((int)($a['Order'] ?? 0)) <=> ((int)($b['Order'] ?? 0)));
        return ['title' => $title, 'products' => $products];
    }

    // Hub page (e.g. youroffice): no product component, but links to child yourChoice pages.
    $links = [];
    if (preg_match_all('#/content/(' . preg_quote($slug, '#') . '-[a-z0-9-]+)#i', $html, $lm)) {
        foreach (array_unique($lm[1]) as $child) {
            $label = trim(preg_replace('/^' . preg_quote($slug, '/') . '-/', '', $child));
            $links[$child] = ucfirst(str_replace('-', ' ', $label));
        }
    }
    if ($links) return ['title' => $title, 'links' => $links];

    return ['error' => "«{$slug}» nije yourChoice stranica s proizvodima."];
}

/**
 * Main entry point: resolve a midocean.com URL to category params.
 * Returns ['c0' => ..., 'c1' => ..., 'c2' => [...]] or ['error' => ...].
 */
function resolve_midocean_url(string $url): array
{
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return ['error' => 'Nije valjani URL.'];
    }
    $host = strtolower(parse_url($url, PHP_URL_HOST) ?? '');
    if (!str_contains($host, 'midocean.com')) {
        return ['error' => 'URL nije s midocean.com.'];
    }

    // Strip path segments: typically /market/lang/currency/ + category path
    $path     = trim(parse_url($url, PHP_URL_PATH) ?? '', '/');
    $all_segs = array_values(array_filter(explode('/', $path)));

    // Drop leading market/lang/currency segments (up to 3 fixed segments)
    // Detect by checking if they look like locale codes or known market slugs
    $cat_segs = $all_segs;
    while (count($cat_segs) > 0 && preg_match('/^(central-europe|us|huf|eur|en|[a-z]{2})$/i', $cat_segs[0])) {
        array_shift($cat_segs);
    }

    if (!$cat_segs) return ['error' => 'URL ne sadrži putanju kategorije.'];

    // Content/yourChoice pages — curated MTO collections served by midocean's MTO API.
    // We don't map them onto the Algolia tree; we render the exact curated set (see ?yc=).
    if ($cat_segs[0] === 'content') {
        return ['yc' => end($cat_segs)];
    }

    // Product page (contains numeric ID or looks like a product detail)
    // PDPPath slugs are long and include product codes; try slug matching first
    return resolve_via_slugs($cat_segs);
}

// ── URL resolver (redirect before any output) ─────────────────────────────────

$url_error = null;
if (!empty($_GET['url'])) {
    $resolved = resolve_midocean_url(trim((string)$_GET['url']));
    if (isset($resolved['error'])) {
        $url_error = $resolved['error'];
    } elseif (!empty($resolved['yc'])) {
        header('Location: ?' . http_build_query(['yc' => $resolved['yc']]));
        exit;
    } else {
        $rp = [];
        if (!empty($resolved['c0'])) $rp['c0'] = $resolved['c0'];
        if (!empty($resolved['c1'])) $rp['c1'] = $resolved['c1'];
        if (!empty($resolved['c2'])) $rp['c2'] = $resolved['c2'];
        if (!empty($resolved['mto'])) $rp['typ'] = ['MTO'];
        if (!empty($resolved['q']))   $rp['q']   = $resolved['q'];
        header('Location: ?' . http_build_query($rp));
        exit;
    }
}

// ── Data fetching ─────────────────────────────────────────────────────────────

$kategorije_lvl0 = [];
$kategorije_lvl1 = [];
$kategorije_lvl2 = [];
$dodatne_fasete   = [];
$proizvodi        = [];
$greska           = null;
$c1_je_list       = false; // c1 has no lvl2 children → c1 is itself the leaf
$yc_data          = null;  // yourChoice page result (['title','products'|'links'] or ['error'])

if ($yc !== null) {
    $yc_data = dohvati_yourchoice($yc);
    if (isset($yc_data['error'])) $greska = $yc_data['error'];
} elseif (!$c0) {
    $kategorije_lvl0 = dohvati_fasete('Master.CategoryPath.lvl0');
} elseif (!$c1) {
    $kategorije_lvl1 = dohvati_fasete(
        'Master.CategoryPath.lvl1',
        [["Master.CategoryPath.lvl0:{$c0}"]]
    );
} else {
    $kategorije_lvl2 = dohvati_fasete(
        'Master.CategoryPath.lvl2',
        [["Master.CategoryPath.lvl1:{$c1}"]]
    );
    if (!$kategorije_lvl2) {
        // lvl1 with no lvl2 children — c1 is itself the leaf; fetch products by lvl1.
        $c1_je_list = true;
        $baseFilter = [["Master.CategoryPath.lvl1:{$c1}"]];
        $dodatne_fasete = dohvati_fasete_visestruko(
            ['MainMaterial', 'ColourGroup', 'ProductType'],
            $baseFilter
        );
        $pFilters = $baseFilter;
        if ($mat) $pFilters[] = array_map(fn($v) => "MainMaterial:{$v}", $mat);
        if ($col) $pFilters[] = array_map(fn($v) => "ColourGroup:{$v}", $col);
        if ($typ) $pFilters[] = array_map(fn($v) => "ProductType:{$v}", $typ);
        [$proizvodi, $greska] = dohvati_proizvode($pFilters, $q);
    } elseif ($c2) {
        $lvl2Filter = [array_map(fn($v) => "Master.CategoryPath.lvl2:{$v}", $c2)];
        // Additional facets filtered only by lvl2 so user sees all available options
        $dodatne_fasete = dohvati_fasete_visestruko(
            ['MainMaterial', 'ColourGroup', 'ProductType'],
            $lvl2Filter
        );
        // Products filtered by all active selections
        $pFilters = $lvl2Filter;
        if ($mat) $pFilters[] = array_map(fn($v) => "MainMaterial:{$v}", $mat);
        if ($col) $pFilters[] = array_map(fn($v) => "ColourGroup:{$v}", $col);
        if ($typ) $pFilters[] = array_map(fn($v) => "ProductType:{$v}", $typ);
        [$proizvodi, $greska] = dohvati_proizvode($pFilters, $q);
    }
}
?>
<!doctype html>
<html lang="hr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>midocean katalog</title>
<style>
  :root {
    --bg:#f4f5f7; --card:#fff; --line:#e5e7eb; --ink:#1f2937;
    --muted:#6b7280; --brand:#0a7d3c; --brand-light:#e7f6ec;
  }
  * { box-sizing:border-box; }
  body { margin:0; font-family:system-ui,"Segoe UI",Roboto,Arial,sans-serif; background:var(--bg); color:var(--ink); }

  header { background:var(--card); border-bottom:1px solid var(--line); padding:16px 24px; display:flex; align-items:center; gap:20px; flex-wrap:wrap; }
  header h1 { margin:0; font-size:20px; font-weight:700; white-space:nowrap; }
  .url-form { display:flex; flex:1; min-width:240px; gap:6px; }
  .url-form input { flex:1; padding:7px 12px; border:1px solid var(--line); border-radius:8px; font-size:14px; outline:none; min-width:0; }
  .url-form input:focus { border-color:var(--brand); }
  .url-form button { padding:7px 14px; background:var(--brand); color:#fff; border:none; border-radius:8px; font-size:14px; cursor:pointer; white-space:nowrap; }
  .url-form button:hover { opacity:.88; }
  .url-error { margin:0; padding:6px 12px; background:#fde8e8; color:#b91c1c; border-radius:8px; font-size:13px; width:100%; }

  .wrap { max-width:1100px; margin:24px auto; padding:0 20px; }

  /* Breadcrumb */
  .breadcrumb { display:flex; align-items:center; gap:6px; font-size:13px; margin-bottom:20px; flex-wrap:wrap; }
  .breadcrumb a { color:var(--brand); text-decoration:none; font-weight:500; }
  .breadcrumb a:hover { text-decoration:underline; }
  .breadcrumb .sep { color:var(--muted); }
  .breadcrumb .current { color:var(--ink); font-weight:600; }

  /* Section label */
  .section-title { font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--muted); margin:0 0 12px; }

  /* Active text-query chip */
  .qfilter { display:inline-flex; align-items:center; gap:8px; padding:4px 10px; border-radius:999px;
             background:var(--brand-light); color:var(--brand); font-size:13px; font-weight:600; }
  .qfilter a { color:inherit; text-decoration:none; font-weight:700; opacity:.7; }
  .qfilter a:hover { opacity:1; }

  /* Category grid */
  .cat-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(170px,1fr)); gap:10px; }
  .cat-card { background:var(--card); border:1.5px solid var(--line); border-radius:12px; padding:16px 14px; text-decoration:none; color:var(--ink); transition:border-color .14s,box-shadow .14s; display:block; }
  .cat-card:hover { border-color:var(--brand); box-shadow:0 2px 10px rgba(10,125,60,.1); }
  .cat-card .name { font-weight:600; font-size:14px; line-height:1.3; }
  .cat-card .count { font-size:12px; color:var(--muted); margin-top:5px; }

  /* Tag search */
  .tag-search { width:100%; max-width:300px; padding:7px 12px; border:1px solid var(--line); border-radius:8px; font-size:14px; margin-bottom:10px; outline:none; background:var(--card); }
  .tag-search:focus { border-color:var(--brand); }

  /* Tag cloud */
  .tag-cloud { display:flex; flex-wrap:wrap; gap:8px; }
  .tag-chip { cursor:pointer; }
  .tag-chip input[type=checkbox] { display:none; }
  .tag-chip span {
    display:inline-flex; align-items:center; gap:5px;
    padding:5px 13px; border-radius:999px; font-size:13px;
    border:1.5px solid var(--line); background:var(--card); color:var(--ink);
    transition:border-color .12s, background .12s, color .12s;
    user-select:none; white-space:nowrap;
  }
  .tag-chip:hover span { border-color:var(--brand); color:var(--brand); }
  .tag-chip input[type=checkbox]:checked ~ span { background:var(--brand); border-color:var(--brand); color:#fff; }
  .tag-chip.tag-hidden { display:none; }
  .tag-chip span small { opacity:.65; font-size:11px; }

  /* Additional facet groups */
  .facet-groups { display:grid; grid-template-columns:repeat(auto-fill,minmax(260px,1fr)); gap:16px; margin-top:28px; }
  .facet-group { background:var(--card); border:1px solid var(--line); border-radius:12px; padding:16px; }

  /* Divider */
  .divider { border:none; border-top:1px solid var(--line); margin:28px 0; }

  /* Products table */
  table { width:100%; border-collapse:collapse; background:var(--card); border:1px solid var(--line); border-radius:12px; overflow:hidden; }
  th, td { padding:11px 13px; text-align:left; border-bottom:1px solid var(--line); vertical-align:middle; }
  th { background:#fafafa; font-size:12px; text-transform:uppercase; letter-spacing:.04em; color:var(--muted); }
  tr:last-child td { border-bottom:0; }
  tr:hover td { background:#fafcfb; }
  img.thumb { width:52px; height:52px; object-fit:contain; border-radius:8px; background:#fff; border:1px solid var(--line); }
  .naziv { font-weight:600; }
  .opis  { color:var(--muted); font-size:13px; margin-top:2px; }
  .sifra { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:13px; color:var(--muted); }
  .cijena { font-weight:600; white-space:nowrap; }
  .badge { display:inline-block; padding:2px 9px; border-radius:999px; font-size:12px; white-space:nowrap; }
  .ima   { background:#e7f6ec; color:var(--brand); }
  .nema  { background:#fde8e8; color:#b91c1c; }
  .upit  { background:#eef2ff; color:#3730a3; }
  a.btn  { color:var(--brand); text-decoration:none; font-weight:600; font-size:14px; white-space:nowrap; }
  a.btn:hover { text-decoration:underline; }

  .greska { background:#fde8e8; color:#b91c1c; padding:14px 16px; border-radius:10px; }
  .hint   { color:var(--muted); font-size:14px; padding:32px 0; text-align:center; }

  footer { text-align:center; color:var(--muted); font-size:13px; padding:24px; }
</style>
</head>
<body>
<header>
  <h1>midocean katalog</h1>
  <form class="url-form" method="get" action="">
    <input type="url" name="url" placeholder="Zalijepi midocean.com link…"
           value="<?= h($_GET['url'] ?? '') ?>" autocomplete="off" spellcheck="false">
    <button type="submit">Idi →</button>
  </form>
  <?php if ($url_error): ?>
  <p class="url-error"><?= h($url_error) ?></p>
  <?php endif; ?>
</header>
<div class="wrap">

<?php // ── Breadcrumb ──────────────────────────────────────────────────────────── ?>
<nav class="breadcrumb">
  <?php if ($c0 || $c1 || $yc !== null): ?>
    <a href="?">Sve kategorije</a>
  <?php else: ?>
    <span class="current">Sve kategorije</span>
  <?php endif; ?>

  <?php if ($yc !== null): ?>
    <span class="sep">›</span>
    <span class="current">yourChoice<?php if (!empty($yc_data['title'])): ?>: <?= h($yc_data['title']) ?><?php endif; ?></span>
  <?php elseif ($c0 && $c1): ?>
    <span class="sep">›</span>
    <a href="?<?= h(http_build_query(['c0' => $c0])) ?>"><?= h(kratko_ime($c0)) ?></a>
    <span class="sep">›</span>
    <span class="current"><?= h(kratko_ime($c1)) ?></span>
  <?php elseif ($c0): ?>
    <span class="sep">›</span>
    <span class="current"><?= h(kratko_ime($c0)) ?></span>
  <?php endif; ?>
</nav>

<?php if ($yc !== null): ?>
<?php // ── yourChoice content page: exact curated MTO set from midocean's MTO API ── ?>
  <?php if ($greska): ?>
  <p class="greska"><?= h($greska) ?></p>

  <?php elseif (!empty($yc_data['links'])): ?>
  <?php // Hub page (e.g. youroffice) — links to child yourChoice collections. ?>
  <p class="section-title">yourChoice kolekcije</p>
  <div class="cat-grid">
    <?php foreach ($yc_data['links'] as $childSlug => $childLabel): ?>
    <a class="cat-card" href="?<?= h(http_build_query(['yc' => $childSlug])) ?>">
      <div class="name"><?= h($childLabel) ?></div>
    </a>
    <?php endforeach; ?>
  </div>

  <?php else:
      $yc_products = $yc_data['products'] ?? []; ?>
  <div style="display:flex;align-items:center;gap:16px;margin-bottom:12px;flex-wrap:wrap;">
    <p class="section-title" style="margin:0;" id="tableCount"><?= count($yc_products) ?> proizvoda</p>
    <?php if ($yc_products): ?>
    <input type="search" id="tableSearch" placeholder="Filtriraj po nazivu, šifri…" autocomplete="off"
           style="padding:7px 12px;border:1px solid var(--line);border-radius:8px;font-size:14px;outline:none;background:var(--card);min-width:220px;">
    <?php endif; ?>
  </div>

  <?php if ($yc_products): ?>
  <table>
    <thead>
      <tr>
        <th>Slika</th>
        <th>Proizvod</th>
        <th>Šifra</th>
        <th>Cijena/kom</th>
        <th>Min. količina</th>
        <th>Isporuka</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($yc_products as $p):
        $code   = (string)($p['ProductCode'] ?? '');
        $naziv  = h($p['ProductTitle'] ?? $code);
        $img    = h($p['Image'] ?? '');
        // Anonymous list price = net price × (1 + markup), as the real site renders it.
        $markup = (float)($p['Markup'] ?? 0);
        $unit   = isset($p['Price']) ? (float)$p['Price'] * (1 + $markup) : null;
        $moq    = $p['MOQuantity'] ?? null;
        $disp   = $p['DispatchDays'] ?? null;
        $isBest = !empty($p['BestSellerHighlight']);
        $isNew  = !empty($p['NewHighlight']);
        // PDP link uses the …-zid1mto_<CODE> suffix midocean resolves products by.
        $url    = h(PROIZVOD_URL . strtolower($code) . '-zid1mto_' . $code);
    ?>
    <tr>
      <td><?php if ($img): ?><img class="thumb" src="<?= $img ?>" alt="<?= $naziv ?>" loading="lazy"><?php endif; ?></td>
      <td>
        <div class="naziv"><?= $naziv ?></div>
        <?php if ($isBest): ?><div class="opis">★ Najprodavaniji</div><?php elseif ($isNew): ?><div class="opis">● Novo</div><?php endif; ?>
      </td>
      <td class="sifra"><?= h($code) ?></td>
      <td class="cijena"><?= $unit !== null ? number_format($unit, 0, ',', '.') . ' Ft' : 'Na upit' ?></td>
      <td><?= $moq !== null ? number_format((int)$moq, 0, ',', '.') . ' kom' : '—' ?></td>
      <td><?= $disp !== null ? h($disp) . ' dana' : '—' ?></td>
      <td><a class="btn" href="<?= $url ?>" target="_blank" rel="noopener">Otvori →</a></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php else: ?>
  <p class="hint">Ova yourChoice stranica trenutno nema proizvoda.</p>
  <?php endif; ?>

  <?php endif; ?>

<?php elseif (!$c0): ?>
<?php // ── Step 1: lvl0 grid ─────────────────────────────────────────────────── ?>
<p class="section-title">Odaberi kategoriju</p>
<div class="cat-grid">
  <?php foreach ($kategorije_lvl0 as $naziv => $broj): ?>
  <a class="cat-card" href="?<?= h(http_build_query(['c0' => $naziv])) ?>">
    <div class="name"><?= h($naziv) ?></div>
    <div class="count"><?= number_format($broj, 0, ',', '.') ?> proizvoda</div>
  </a>
  <?php endforeach; ?>
</div>

<?php elseif (!$c1): ?>
<?php // ── Step 2: lvl1 grid ─────────────────────────────────────────────────── ?>
<p class="section-title">Odaberi potkategoriju</p>
<div class="cat-grid">
  <?php foreach ($kategorije_lvl1 as $naziv => $broj): ?>
  <a class="cat-card" href="?<?= h(http_build_query(['c0' => $c0, 'c1' => $naziv])) ?>">
    <div class="name"><?= h(kratko_ime($naziv)) ?></div>
    <div class="count"><?= number_format($broj, 0, ',', '.') ?> proizvoda</div>
  </a>
  <?php endforeach; ?>
</div>

<?php else: ?>
<?php // ── Step 3+4: lvl2 tags + additional filters + products ──────────────── ?>
<form method="get" id="mainForm" action="">
  <input type="hidden" name="c0" value="<?= h($c0) ?>">
  <input type="hidden" name="c1" value="<?= h($c1) ?>">

  <?php if (!$c1_je_list): ?>
  <p class="section-title">Odaberi vrste (može više)</p>
  <input type="search" class="tag-search" placeholder="Pretraži vrste…" data-cloud="lvl2Cloud" autocomplete="off">
  <div class="tag-cloud" id="lvl2Cloud" style="margin-bottom:20px;">
    <?php foreach ($kategorije_lvl2 as $naziv => $broj): ?>
    <label class="tag-chip">
      <input type="checkbox" name="c2[]" value="<?= h($naziv) ?>"
             <?= in_array($naziv, $c2) ? 'checked' : '' ?>
             onchange="document.getElementById('mainForm').submit()">
      <span><?= h(kratko_ime($naziv)) ?> <small>(<?= number_format($broj, 0, ',', '.') ?>)</small></span>
    </label>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if (!$c1_je_list && !$c2): ?>
  <p class="hint">Odaberi jednu ili više vrsta iznad za prikaz proizvoda.</p>
  <?php else: ?>

  <?php if ($greska): ?>
  <p class="greska"><?= h($greska) ?></p>
  <?php else: ?>

  <hr class="divider">
  <div style="display:flex;align-items:center;gap:16px;margin-bottom:12px;flex-wrap:wrap;">
    <p class="section-title" style="margin:0;" id="tableCount"><?= count($proizvodi) ?> proizvoda</p>
    <?php if ($q !== ''):
        $bez_q = $_GET; unset($bez_q['q']); ?>
    <span class="qfilter">filtrirano: „<?= h($q) ?>"
      <a href="?<?= h(http_build_query($bez_q)) ?>" title="Prikaži cijelu kategoriju">✕</a>
    </span>
    <?php endif; ?>
    <?php if ($proizvodi): ?>
    <input type="search" id="tableSearch" placeholder="Filtriraj po opisu, šifri…" autocomplete="off"
           style="padding:7px 12px;border:1px solid var(--line);border-radius:8px;font-size:14px;outline:none;background:var(--card);min-width:220px;">
    <?php endif; ?>
  </div>

  <?php if ($proizvodi): ?>
  <table>
    <thead>
      <tr>
        <th>Slika</th>
        <th>Proizvod</th>
        <th>Šifra</th>
        <th>Materijal</th>
        <th>Cijena</th>
        <th>Zaliha</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($proizvodi as $t):
        $naziv  = h($t['ProductName'] ?? $t['ShortDescription'] ?? $t['Name'] ?? '—');
        $opis   = ($t['ProductName'] ?? null) ? h($t['ShortDescription'] ?? '') : '';
        $sifra  = h($t['Name'] ?? $t['SKU'] ?? '');
        $mat_v  = h(implode(', ', (array)($t['MainMaterial'] ?? [])));
        $img    = h($t['ImageURL'] ?? '');
        $url    = h(PROIZVOD_URL . ($t['PDPPath'] ?? ''));
        $huf    = $t['SalePrice']['HUF'] ?? null;
        $zaliha = $t['Stock'] ?? null;
    ?>
    <tr>
      <td><?php if ($img): ?><img class="thumb" src="<?= $img ?>" alt="<?= $naziv ?>" loading="lazy"><?php endif; ?></td>
      <td>
        <div class="naziv"><?= $naziv ?></div>
        <?php if ($opis): ?><div class="opis"><?= $opis ?></div><?php endif; ?>
      </td>
      <td class="sifra"><?= $sifra ?></td>
      <td><?= $mat_v ?: '—' ?></td>
      <td class="cijena"><?= cijena($huf) ?></td>
      <td>
        <?php if ($zaliha === null): ?>
          <span class="badge upit">Po narudžbi</span>
        <?php elseif ($zaliha > 0): ?>
          <span class="badge ima"><?= number_format($zaliha, 0, ',', '.') ?> kom</span>
        <?php else: ?>
          <span class="badge nema">Rasprodano</span>
        <?php endif; ?>
      </td>
      <td><a class="btn" href="<?= $url ?>" target="_blank" rel="noopener">Otvori →</a></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php else: ?>
  <p class="hint">Nema proizvoda za odabrane filtre.</p>
  <?php endif; ?>

  <?php endif; // end $greska check ?>

  <?php if ($dodatne_fasete): ?>
  <div class="facet-groups">
    <?php
    $facetMeta = [
        'MainMaterial' => ['label' => 'Materijal',      'key' => 'mat', 'active' => $mat],
        'ColourGroup'  => ['label' => 'Boja',            'key' => 'col', 'active' => $col],
        'ProductType'  => ['label' => 'Tip proizvoda',   'key' => 'typ', 'active' => $typ],
    ];
    foreach ($dodatne_fasete as $facetKey => $values):
        if (!$values) continue;
        $meta    = $facetMeta[$facetKey] ?? ['label' => $facetKey, 'key' => $facetKey, 'active' => []];
        $cloudId = 'cloud_' . preg_replace('/\W+/', '_', $facetKey);
    ?>
    <div class="facet-group">
      <p class="section-title"><?= h($meta['label']) ?></p>
      <input type="search" class="tag-search" placeholder="Pretraži…" data-cloud="<?= $cloudId ?>" autocomplete="off">
      <div class="tag-cloud" id="<?= $cloudId ?>">
        <?php foreach ($values as $val => $cnt): ?>
        <label class="tag-chip">
          <input type="checkbox" name="<?= h($meta['key']) ?>[]" value="<?= h($val) ?>"
                 <?= in_array($val, $meta['active']) ? 'checked' : '' ?>
                 onchange="document.getElementById('mainForm').submit()">
          <span><?= h($val) ?> <small>(<?= number_format($cnt, 0, ',', '.') ?>)</small></span>
        </label>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php endif; // end $c2 check ?>
</form>
<?php endif; ?>

</div>
<footer>Izvor: midocean.com · dohvaćeno <?= date('d.m.Y. H:i') ?> h</footer>

<script>
(function () {
  // Tag cloud search
  document.querySelectorAll('.tag-search').forEach(function (input) {
    var cloud = document.getElementById(input.dataset.cloud);
    if (!cloud) return;
    input.addEventListener('input', function () {
      var q = this.value.toLowerCase().trim();
      cloud.querySelectorAll('.tag-chip').forEach(function (chip) {
        chip.classList.toggle('tag-hidden', !!q && !chip.textContent.toLowerCase().includes(q));
      });
    });
  });

  // Product table search
  var tableSearch = document.getElementById('tableSearch');
  var tableCount  = document.getElementById('tableCount');
  if (tableSearch) {
    tableSearch.addEventListener('input', function () {
      var q    = this.value.toLowerCase().trim();
      var rows = document.querySelectorAll('table tbody tr');
      var vis  = 0;
      rows.forEach(function (row) {
        var match = !q || row.textContent.toLowerCase().includes(q);
        row.style.display = match ? '' : 'none';
        if (match) vis++;
      });
      if (tableCount) tableCount.textContent = vis + ' proizvoda';
    });
  }
}());
</script>
</body>
</html>
