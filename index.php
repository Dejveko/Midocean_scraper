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
<script>document.documentElement.className=(function(){try{return localStorage.getItem('viewMode')||'view-list';}catch(e){return'view-list';}})();</script>
<style>
  :root {
    --bg:         #04101d;
    --bg2:        #071a2e;
    --card:       rgba(13,33,56,.72);
    --card-solid: #0b1e33;
    --card2:      #102a48;
    --line:       rgba(70,130,180,.22);
    --line-2:     #1a3555;
    --ink:        #e2f3ff;
    --muted:      #6ea7c9;
    --brand:      #00d8ef;
    --brand-dk:   #0099b0;
    --brand-glow: rgba(0,216,239,.16);
    --brand-deep: #002d3d;
    --th-bg:      #071525;
    --grad:       linear-gradient(120deg,#00e5ff 0%,#2b6cff 100%);
    --grad-soft:  linear-gradient(120deg,rgba(0,229,255,.16),rgba(43,108,255,.16));
    --shadow:     0 18px 50px rgba(0,0,0,.5);
  }
  * { box-sizing:border-box; }
  html { scroll-behavior:smooth; }
  body { margin:0; font-family:system-ui,"Segoe UI",Roboto,Arial,sans-serif;
         background:var(--bg); color:var(--ink); min-height:100vh; overflow-x:hidden; position:relative; }

  /* ── Animated background ───────────────────────────────────────── */
  .bg-aurora { position:fixed; inset:-25vmax; z-index:-2; pointer-events:none; filter:blur(90px); opacity:.5; }
  .bg-aurora::before, .bg-aurora::after { content:""; position:absolute; width:62vmax; height:62vmax; border-radius:50%; will-change:transform; }
  .bg-aurora::before { background:radial-gradient(circle,#00e5ff,transparent 60%); top:-12vmax; left:-8vmax; animation:drift1 24s ease-in-out infinite; }
  .bg-aurora::after  { background:radial-gradient(circle,#2b6cff,transparent 60%); bottom:-16vmax; right:-10vmax; animation:drift2 28s ease-in-out infinite; }
  .bg-grid { position:fixed; inset:0; z-index:-1; pointer-events:none;
    background-image:linear-gradient(rgba(70,130,180,.06) 1px,transparent 1px),linear-gradient(90deg,rgba(70,130,180,.06) 1px,transparent 1px);
    background-size:46px 46px; -webkit-mask-image:radial-gradient(ellipse at 50% -10%,#000 35%,transparent 80%); mask-image:radial-gradient(ellipse at 50% -10%,#000 35%,transparent 80%); }

  @keyframes drift1 { 0%,100%{transform:translate(0,0) scale(1);} 50%{transform:translate(13vmax,9vmax) scale(1.18);} }
  @keyframes drift2 { 0%,100%{transform:translate(0,0) scale(1);} 50%{transform:translate(-11vmax,-7vmax) scale(1.12);} }
  @keyframes fadeUp { from{opacity:0;transform:translateY(16px);} to{opacity:1;transform:none;} }
  @keyframes popIn  { 0%{opacity:0;transform:translateY(22px) scale(.96);} 100%{opacity:1;transform:none;} }
  @keyframes overlayIn { from{opacity:0;} to{opacity:1;} }
  @keyframes shimmer { 0%{background-position:200% center;} 100%{background-position:-200% center;} }
  @keyframes glowPulse { 0%,100%{box-shadow:0 0 0 rgba(0,216,239,0);} 50%{box-shadow:0 0 22px var(--brand-glow);} }
  @keyframes sweep { 0%{transform:translateX(-130%);} 60%,100%{transform:translateX(130%);} }

  .reveal { animation:fadeUp .5s cubic-bezier(.2,.7,.3,1) both; animation-delay:calc(var(--i,0) * 42ms); }

  /* ── Header ────────────────────────────────────────────────────── */
  header { position:sticky; top:0; z-index:30; padding:13px 28px; display:flex; align-items:center; gap:20px; flex-wrap:wrap;
    background:rgba(4,14,27,.72); backdrop-filter:blur(14px) saturate(140%); -webkit-backdrop-filter:blur(14px) saturate(140%);
    border-bottom:1px solid var(--line); }
  header::after { content:""; position:absolute; left:0; right:0; bottom:-1px; height:1px; background:var(--grad); opacity:.7; }
  .brand-mark { display:flex; align-items:center; gap:11px; }
  .brand-logo { width:34px; height:34px; border-radius:10px; background:var(--grad); display:grid; place-items:center;
    font-weight:900; color:#04101d; font-size:17px; box-shadow:0 0 18px var(--brand-glow); animation:glowPulse 4s ease-in-out infinite; }
  header h1 { margin:0; font-size:19px; font-weight:800; white-space:nowrap; letter-spacing:-.3px;
    background:linear-gradient(90deg,#00e5ff,#7fd5ff,#2b6cff,#00e5ff); background-size:200% auto;
    -webkit-background-clip:text; background-clip:text; color:transparent; animation:shimmer 7s linear infinite; }
  .url-form { display:flex; flex:1; min-width:240px; gap:6px; }
  .url-form input { flex:1; padding:9px 14px; border:1px solid var(--line); border-radius:10px; font-size:14px; outline:none; min-width:0; background:rgba(9,24,40,.8); color:var(--ink); transition:border-color .16s,box-shadow .16s; }
  .url-form input::placeholder { color:var(--muted); }
  .url-form input:focus { border-color:var(--brand); box-shadow:0 0 0 3px var(--brand-glow); }
  .url-form button { position:relative; overflow:hidden; padding:9px 20px; background:var(--grad); color:#04101d; border:none; border-radius:10px; font-size:14px; font-weight:700; cursor:pointer; white-space:nowrap; letter-spacing:.02em; transition:transform .12s,box-shadow .16s; }
  .url-form button:hover { transform:translateY(-1px); box-shadow:0 6px 20px var(--brand-glow); }
  .url-form button:active { transform:translateY(0); }
  .url-form button::after { content:""; position:absolute; top:0; bottom:0; width:40%; background:linear-gradient(90deg,transparent,rgba(255,255,255,.45),transparent); transform:translateX(-130%); }
  .url-form button:hover::after { animation:sweep .8s ease; }
  .url-error { margin:0; padding:7px 14px; background:rgba(185,28,28,.2); color:#f87171; border:1px solid rgba(185,28,28,.35); border-radius:10px; font-size:13px; width:100%; animation:fadeUp .4s both; }

  .wrap { max-width:1120px; margin:30px auto; padding:0 24px; animation:fadeUp .5s both; }

  /* ── Breadcrumb ────────────────────────────────────────────────── */
  .breadcrumb { display:flex; align-items:center; gap:7px; font-size:13px; margin-bottom:22px; flex-wrap:wrap; }
  .breadcrumb a { color:var(--brand); text-decoration:none; font-weight:500; transition:color .14s; }
  .breadcrumb a:hover { color:#fff; }
  .breadcrumb .sep { color:var(--muted); }
  .breadcrumb .current { color:var(--ink); font-weight:600; }

  /* ── Section label ─────────────────────────────────────────────── */
  .section-title { font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.1em; color:var(--muted); margin:0 0 14px; }

  /* ── Active text-query chip ────────────────────────────────────── */
  .qfilter { display:inline-flex; align-items:center; gap:8px; padding:5px 13px; border-radius:999px; background:var(--brand-deep); color:var(--brand); font-size:13px; font-weight:600; border:1px solid rgba(0,216,239,.28); }
  .qfilter a { color:inherit; text-decoration:none; font-weight:700; opacity:.65; transition:opacity .14s; }
  .qfilter a:hover { opacity:1; }

  /* ── Category grid ─────────────────────────────────────────────── */
  .cat-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(178px,1fr)); gap:13px; }
  .cat-card { position:relative; overflow:hidden; background:var(--card); border:1px solid var(--line); border-radius:16px; padding:19px 17px; text-decoration:none; color:var(--ink); transition:border-color .18s,box-shadow .18s,transform .18s; display:block; backdrop-filter:blur(6px); }
  .cat-card::before { content:""; position:absolute; inset:0; background:var(--grad-soft); opacity:0; transition:opacity .18s; }
  .cat-card:hover { border-color:var(--brand); box-shadow:0 12px 30px rgba(0,0,0,.4),0 0 26px var(--brand-glow); transform:translateY(-4px); }
  .cat-card:hover::before { opacity:1; }
  .cat-card .name { position:relative; font-weight:600; font-size:14px; line-height:1.35; }
  .cat-card .count { position:relative; font-size:12px; color:var(--muted); margin-top:6px; }

  /* ── Tag search ────────────────────────────────────────────────── */
  .tag-search { width:100%; max-width:300px; padding:8px 13px; border:1px solid var(--line); border-radius:10px; font-size:14px; margin-bottom:10px; outline:none; background:var(--card); color:var(--ink); transition:border-color .16s,box-shadow .16s; }
  .tag-search::placeholder { color:var(--muted); }
  .tag-search:focus { border-color:var(--brand); box-shadow:0 0 0 3px var(--brand-glow); }

  /* ── Tag cloud ─────────────────────────────────────────────────── */
  .tag-cloud { display:flex; flex-wrap:wrap; gap:8px; }
  .tag-chip { cursor:pointer; }
  .tag-chip input[type=checkbox] { display:none; }
  .tag-chip span { display:inline-flex; align-items:center; gap:5px; padding:6px 15px; border-radius:999px; font-size:13px; border:1px solid var(--line); background:var(--card); color:var(--ink); transition:border-color .14s,background .14s,color .14s,transform .12s; user-select:none; white-space:nowrap; }
  .tag-chip:hover span { border-color:var(--brand); color:var(--brand); transform:translateY(-1px); }
  .tag-chip input[type=checkbox]:checked ~ span { background:var(--grad); border-color:transparent; color:#04101d; font-weight:700; box-shadow:0 4px 14px var(--brand-glow); }
  .tag-chip.tag-hidden { display:none; }
  .tag-chip span small { opacity:.55; font-size:11px; }

  /* ── Additional facet groups ───────────────────────────────────── */
  .facet-groups { display:grid; grid-template-columns:repeat(auto-fill,minmax(270px,1fr)); gap:16px; margin-top:30px; }
  .facet-group { background:var(--card); border:1px solid var(--line); border-radius:16px; padding:18px; backdrop-filter:blur(6px); }

  /* ── Divider ───────────────────────────────────────────────────── */
  .divider { border:none; border-top:1px solid var(--line); margin:28px 0; }

  /* ── View toggle ───────────────────────────────────────────────── */
  .view-toggle { display:inline-flex; border:1px solid var(--line); border-radius:10px; overflow:hidden; background:var(--card); }
  .view-toggle button { background:transparent; color:var(--muted); border:none; padding:8px 14px; cursor:pointer; font-size:13px; font-weight:600; display:inline-flex; align-items:center; gap:6px; transition:color .14s,background .14s; }
  .view-toggle button + button { border-left:1px solid var(--line); }
  .view-toggle button:hover { color:var(--brand); }
  .view-toggle button.active { background:var(--grad); color:#04101d; }

  /* ── Products: list + grid view switching ──────────────────────── */
  html.view-list .products-grid { display:none; }
  html.view-grid .products-list { display:none; }

  /* ── Products table (list) ─────────────────────────────────────── */
  table { width:100%; border-collapse:collapse; background:var(--card); border:1px solid var(--line); border-radius:16px; overflow:hidden; backdrop-filter:blur(6px); }
  th, td { padding:12px 14px; text-align:left; border-bottom:1px solid var(--line); vertical-align:middle; }
  th { background:var(--th-bg); font-size:11px; text-transform:uppercase; letter-spacing:.07em; color:var(--muted); font-weight:700; }
  tr:last-child td { border-bottom:0; }
  tbody tr { transition:background .14s; }
  tbody tr.prod-row { cursor:pointer; }
  tbody tr:hover td { background:var(--card2); }
  img.thumb { width:54px; height:54px; object-fit:contain; border-radius:8px; background:#081a2e; border:1px solid var(--line); }
  .naziv { font-weight:600; }
  .opis  { color:var(--muted); font-size:13px; margin-top:3px; }
  .sifra { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:13px; color:var(--muted); }
  .cijena { font-weight:700; white-space:nowrap; color:var(--brand); }
  .badge { display:inline-block; padding:3px 10px; border-radius:999px; font-size:12px; white-space:nowrap; font-weight:600; }
  .ima   { background:rgba(0,216,239,.14); color:var(--brand); border:1px solid rgba(0,216,239,.3); }
  .nema  { background:rgba(185,28,28,.2);  color:#f87171;      border:1px solid rgba(185,28,28,.35); }
  .upit  { background:rgba(99,102,241,.18);color:#a5b4fc;      border:1px solid rgba(99,102,241,.35); }
  a.btn  { color:var(--brand); text-decoration:none; font-weight:600; font-size:14px; white-space:nowrap; }
  a.btn:hover { color:#fff; }

  /* ── Products grid (blocks) ────────────────────────────────────── */
  .products-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(196px,1fr)); gap:15px; }
  .prod-card { position:relative; overflow:hidden; display:flex; flex-direction:column; gap:9px; cursor:pointer;
    background:var(--card); border:1px solid var(--line); border-radius:16px; padding:15px; backdrop-filter:blur(6px);
    transition:border-color .18s,box-shadow .18s,transform .18s; }
  .prod-card::before { content:""; position:absolute; inset:0; background:var(--grad-soft); opacity:0; transition:opacity .18s; }
  .prod-card:hover { border-color:var(--brand); box-shadow:0 14px 34px rgba(0,0,0,.45),0 0 26px var(--brand-glow); transform:translateY(-4px); }
  .prod-card:hover::before { opacity:1; }
  .prod-card > * { position:relative; }
  .prod-card .pc-img { width:100%; aspect-ratio:1/1; object-fit:contain; background:#081a2e; border:1px solid var(--line); border-radius:12px; }
  .prod-card .pc-img-empty { width:100%; aspect-ratio:1/1; background:#081a2e; border:1px solid var(--line); border-radius:12px; }
  .prod-card .pc-title { font-weight:600; font-size:14px; line-height:1.3; }
  .prod-card .pc-code { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:12px; color:var(--muted); }
  .prod-card .pc-price { font-weight:800; color:var(--brand); font-size:15px; margin-top:auto; }

  /* ── Product detail modal ──────────────────────────────────────── */
  .modal-overlay { position:fixed; inset:0; z-index:60; display:none; align-items:center; justify-content:center; padding:22px;
    background:rgba(2,9,18,.72); backdrop-filter:blur(5px); }
  .modal-overlay.open { display:flex; animation:overlayIn .2s ease; }
  .modal { position:relative; width:100%; max-width:460px; max-height:90vh; overflow:auto; padding:26px;
    background:linear-gradient(180deg,var(--card-solid),#081627); border:1px solid var(--line); border-radius:20px;
    box-shadow:var(--shadow),0 0 50px var(--brand-glow); animation:popIn .28s cubic-bezier(.2,.8,.3,1.05); }
  .modal-close { position:absolute; top:13px; right:15px; width:32px; height:32px; border-radius:50%; background:rgba(255,255,255,.06);
    border:1px solid var(--line); color:var(--muted); font-size:18px; line-height:1; cursor:pointer; transition:color .14s,background .14s; }
  .modal-close:hover { color:var(--brand); background:rgba(0,216,239,.12); }
  #m-img-wrap { margin-bottom:18px; }
  #m-img-wrap img { width:100%; max-height:250px; object-fit:contain; background:#081a2e; border:1px solid var(--line); border-radius:14px; }
  .modal h2 { margin:0 0 5px; font-size:19px; color:var(--ink); padding-right:30px; }
  .modal .m-code { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:13px; color:var(--muted); margin-bottom:12px; }
  .modal .m-price { font-size:22px; font-weight:800; background:var(--grad); -webkit-background-clip:text; background-clip:text; color:transparent; margin-bottom:16px; }
  .modal .m-rows { list-style:none; padding:0; margin:0 0 16px; }
  .modal .m-rows li { display:flex; justify-content:space-between; gap:14px; padding:9px 0; border-bottom:1px solid var(--line); font-size:14px; }
  .modal .m-rows li:last-child { border-bottom:0; }
  .modal .m-rows li b { color:var(--muted); font-weight:500; }
  .modal .m-desc { font-size:14px; color:var(--ink); line-height:1.55; margin:0 0 20px; opacity:.82; }
  .modal .m-link { position:relative; overflow:hidden; display:block; text-align:center; background:var(--grad); color:#04101d; font-weight:700; padding:12px; border-radius:12px; text-decoration:none; transition:transform .12s,box-shadow .16s; }
  .modal .m-link:hover { transform:translateY(-1px); box-shadow:0 8px 22px var(--brand-glow); }
  .modal .m-link::after { content:""; position:absolute; top:0; bottom:0; width:40%; background:linear-gradient(90deg,transparent,rgba(255,255,255,.45),transparent); transform:translateX(-130%); }
  .modal .m-link:hover::after { animation:sweep .8s ease; }

  .greska { background:rgba(185,28,28,.2); color:#f87171; padding:14px 18px; border-radius:14px; border:1px solid rgba(185,28,28,.35); }
  .hint   { color:var(--muted); font-size:14px; padding:40px 0; text-align:center; }

  footer { text-align:center; color:var(--muted); font-size:13px; padding:30px; }

  @media (prefers-reduced-motion: reduce) {
    *, *::before, *::after { animation-duration:.001ms !important; animation-iteration-count:1 !important; transition-duration:.001ms !important; scroll-behavior:auto !important; }
  }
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
    <?php $gi = 0; foreach ($yc_data['links'] as $childSlug => $childLabel): ?>
    <a class="cat-card reveal" style="--i:<?= $gi++ ?>" href="?<?= h(http_build_query(['yc' => $childSlug])) ?>">
      <div class="name"><?= h($childLabel) ?></div>
    </a>
    <?php endforeach; ?>
  </div>

  <?php else:
      $yc_products = $yc_data['products'] ?? [];
      // Normalize once so list, grid and modal all share the same values.
      $items = [];
      foreach ($yc_products as $p) {
          $code   = (string)($p['ProductCode'] ?? '');
          $markup = (float)($p['Markup'] ?? 0);
          $unit   = isset($p['Price']) ? (float)$p['Price'] * (1 + $markup) : null;
          $moq    = $p['MOQuantity'] ?? null;
          $disp   = $p['DispatchDays'] ?? null;
          $isBest = !empty($p['BestSellerHighlight']);
          $isNew  = !empty($p['NewHighlight']);
          $items[] = [
              'code'   => $code,
              'naziv'  => (string)($p['ProductTitle'] ?? $code),
              'img'    => (string)($p['Image'] ?? ''),
              'url'    => PROIZVOD_URL . strtolower($code) . '-zid1mto_' . $code,
              'cijena' => $unit !== null ? number_format($unit, 0, ',', '.') . ' Ft' : 'Na upit',
              'moq'    => $moq  !== null ? number_format((int)$moq, 0, ',', '.') . ' kom' : '—',
              'disp'   => $disp !== null ? $disp . ' dana' : '—',
              'flag'   => $isBest ? '★ Najprodavaniji' : ($isNew ? '● Novo' : ''),
          ];
      }
      // JSON payload for the detail modal (escaped for an HTML attribute).
      $mkmodal = fn(array $it) => h(json_encode([
          'img' => $it['img'], 'title' => $it['naziv'], 'code' => $it['code'], 'price' => $it['cijena'],
          'rows' => [['Min. količina', $it['moq']], ['Isporuka', $it['disp']]],
          'desc' => $it['flag'], 'url' => $it['url'],
      ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  ?>
  <div style="display:flex;align-items:center;gap:16px;margin-bottom:14px;flex-wrap:wrap;">
    <p class="section-title" style="margin:0;" id="tableCount"><?= count($items) ?> proizvoda</p>
    <?php if ($items): ?>
    <input type="search" id="tableSearch" placeholder="Filtriraj po nazivu, šifri…" autocomplete="off"
           style="padding:8px 13px;border:1px solid var(--line);border-radius:10px;font-size:14px;outline:none;background:var(--card);color:var(--ink);min-width:220px;">
    <div class="view-toggle" style="margin-left:auto;" role="group" aria-label="Prikaz">
      <button type="button" data-view="view-list">☰ Lista</button>
      <button type="button" data-view="view-grid">▦ Blokovi</button>
    </div>
    <?php endif; ?>
  </div>

  <?php if ($items): ?>
  <div class="products-list">
  <table>
    <thead>
      <tr><th>Slika</th><th>Proizvod</th><th>Šifra</th><th>Cijena/kom</th><th>Min. količina</th><th>Isporuka</th></tr>
    </thead>
    <tbody>
    <?php $gi = 0; foreach ($items as $it): ?>
    <tr class="prod-row reveal" style="--i:<?= $gi++ ?>" data-product="<?= $mkmodal($it) ?>">
      <td><?php if ($it['img']): ?><img class="thumb" src="<?= h($it['img']) ?>" alt="<?= h($it['naziv']) ?>" loading="lazy"><?php endif; ?></td>
      <td>
        <div class="naziv"><?= h($it['naziv']) ?></div>
        <?php if ($it['flag']): ?><div class="opis"><?= h($it['flag']) ?></div><?php endif; ?>
      </td>
      <td class="sifra"><?= h($it['code']) ?></td>
      <td class="cijena"><?= h($it['cijena']) ?></td>
      <td><?= h($it['moq']) ?></td>
      <td><?= h($it['disp']) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <div class="products-grid">
    <?php $gi = 0; foreach ($items as $it): ?>
    <div class="prod-card reveal" style="--i:<?= $gi++ ?>" data-product="<?= $mkmodal($it) ?>">
      <?php if ($it['img']): ?><img class="pc-img" src="<?= h($it['img']) ?>" alt="<?= h($it['naziv']) ?>" loading="lazy"><?php else: ?><div class="pc-img-empty"></div><?php endif; ?>
      <div class="pc-title"><?= h($it['naziv']) ?></div>
      <div class="pc-code"><?= h($it['code']) ?></div>
      <?php if ($it['flag']): ?><div class="opis"><?= h($it['flag']) ?></div><?php endif; ?>
      <div class="pc-price"><?= h($it['cijena']) ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php else: ?>
  <p class="hint">Ova yourChoice stranica trenutno nema proizvoda.</p>
  <?php endif; ?>

  <?php endif; ?>

<?php elseif (!$c0): ?>
<?php // ── Step 1: lvl0 grid ─────────────────────────────────────────────────── ?>
<p class="section-title">Odaberi kategoriju</p>
<div class="cat-grid">
  <?php $gi = 0; foreach ($kategorije_lvl0 as $naziv => $broj): ?>
  <a class="cat-card reveal" style="--i:<?= $gi++ ?>" href="?<?= h(http_build_query(['c0' => $naziv])) ?>">
    <div class="name"><?= h($naziv) ?></div>
    <div class="count"><?= number_format($broj, 0, ',', '.') ?> proizvoda</div>
  </a>
  <?php endforeach; ?>
</div>

<?php elseif (!$c1): ?>
<?php // ── Step 2: lvl1 grid ─────────────────────────────────────────────────── ?>
<p class="section-title">Odaberi potkategoriju</p>
<div class="cat-grid">
  <?php $gi = 0; foreach ($kategorije_lvl1 as $naziv => $broj): ?>
  <a class="cat-card reveal" style="--i:<?= $gi++ ?>" href="?<?= h(http_build_query(['c0' => $c0, 'c1' => $naziv])) ?>">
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
  <?php
    // Normalize once so list, grid and modal all share the same values.
    $items = [];
    foreach ($proizvodi as $t) {
        $zaliha = $t['Stock'] ?? null;
        if ($zaliha === null)      { $stockTxt = 'Po narudžbi'; $stockCls = 'upit'; }
        elseif ($zaliha > 0)       { $stockTxt = number_format($zaliha, 0, ',', '.') . ' kom'; $stockCls = 'ima'; }
        else                       { $stockTxt = 'Rasprodano'; $stockCls = 'nema'; }
        $items[] = [
            'naziv'    => (string)($t['ProductName'] ?? $t['ShortDescription'] ?? $t['Name'] ?? '—'),
            'opis'     => ($t['ProductName'] ?? null) ? (string)($t['ShortDescription'] ?? '') : '',
            'code'     => (string)($t['Name'] ?? $t['SKU'] ?? ''),
            'mat'      => implode(', ', (array)($t['MainMaterial'] ?? [])),
            'img'      => (string)($t['ImageURL'] ?? ''),
            'url'      => PROIZVOD_URL . ($t['PDPPath'] ?? ''),
            'cijena'   => cijena($t['SalePrice']['HUF'] ?? null),
            'stockTxt' => $stockTxt,
            'stockCls' => $stockCls,
        ];
    }
    $mkmodal = fn(array $it) => h(json_encode([
        'img' => $it['img'], 'title' => $it['naziv'], 'code' => $it['code'], 'price' => $it['cijena'],
        'rows' => [['Materijal', $it['mat'] ?: '—'], ['Zaliha', $it['stockTxt']]],
        'desc' => $it['opis'], 'url' => $it['url'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  ?>
  <div style="display:flex;align-items:center;gap:16px;margin-bottom:14px;flex-wrap:wrap;">
    <p class="section-title" style="margin:0;" id="tableCount"><?= count($items) ?> proizvoda</p>
    <?php if ($q !== ''):
        $bez_q = $_GET; unset($bez_q['q']); ?>
    <span class="qfilter">filtrirano: „<?= h($q) ?>"
      <a href="?<?= h(http_build_query($bez_q)) ?>" title="Prikaži cijelu kategoriju">✕</a>
    </span>
    <?php endif; ?>
    <?php if ($items): ?>
    <input type="search" id="tableSearch" placeholder="Filtriraj po opisu, šifri…" autocomplete="off"
           style="padding:8px 13px;border:1px solid var(--line);border-radius:10px;font-size:14px;outline:none;background:var(--card);color:var(--ink);min-width:220px;">
    <div class="view-toggle" style="margin-left:auto;" role="group" aria-label="Prikaz">
      <button type="button" data-view="view-list">☰ Lista</button>
      <button type="button" data-view="view-grid">▦ Blokovi</button>
    </div>
    <?php endif; ?>
  </div>

  <?php if ($items): ?>
  <div class="products-list">
  <table>
    <thead>
      <tr><th>Slika</th><th>Proizvod</th><th>Šifra</th><th>Materijal</th><th>Cijena</th><th>Zaliha</th></tr>
    </thead>
    <tbody>
    <?php $gi = 0; foreach ($items as $it): ?>
    <tr class="prod-row reveal" style="--i:<?= $gi++ ?>" data-product="<?= $mkmodal($it) ?>">
      <td><?php if ($it['img']): ?><img class="thumb" src="<?= h($it['img']) ?>" alt="<?= h($it['naziv']) ?>" loading="lazy"><?php endif; ?></td>
      <td>
        <div class="naziv"><?= h($it['naziv']) ?></div>
        <?php if ($it['opis']): ?><div class="opis"><?= h($it['opis']) ?></div><?php endif; ?>
      </td>
      <td class="sifra"><?= h($it['code']) ?></td>
      <td><?= h($it['mat']) ?: '—' ?></td>
      <td class="cijena"><?= h($it['cijena']) ?></td>
      <td><span class="badge <?= h($it['stockCls']) ?>"><?= h($it['stockTxt']) ?></span></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <div class="products-grid">
    <?php $gi = 0; foreach ($items as $it): ?>
    <div class="prod-card reveal" style="--i:<?= $gi++ ?>" data-product="<?= $mkmodal($it) ?>">
      <?php if ($it['img']): ?><img class="pc-img" src="<?= h($it['img']) ?>" alt="<?= h($it['naziv']) ?>" loading="lazy"><?php else: ?><div class="pc-img-empty"></div><?php endif; ?>
      <div class="pc-title"><?= h($it['naziv']) ?></div>
      <div class="pc-code"><?= h($it['code']) ?></div>
      <div class="pc-price"><?= h($it['cijena']) ?></div>
      <div><span class="badge <?= h($it['stockCls']) ?>"><?= h($it['stockTxt']) ?></span></div>
    </div>
    <?php endforeach; ?>
  </div>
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

<?php // ── Product detail modal (filled client-side from data-product) ───────────── ?>
<div class="modal-overlay" id="modal" aria-hidden="true">
  <div class="modal" role="dialog" aria-modal="true" aria-labelledby="m-title">
    <button class="modal-close" type="button" aria-label="Zatvori">✕</button>
    <div id="m-img-wrap"></div>
    <h2 id="m-title"></h2>
    <div class="m-code" id="m-code"></div>
    <div class="m-price" id="m-price"></div>
    <ul class="m-rows" id="m-rows"></ul>
    <p class="m-desc" id="m-desc"></p>
    <a class="m-link" id="m-link" target="_blank" rel="noopener">Otvori na midocean.com →</a>
  </div>
</div>

<script>
(function () {
  // ── Tag cloud search ─────────────────────────────────────────────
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

  // ── Product search (filters both list rows and grid cards) ───────
  var tableSearch = document.getElementById('tableSearch');
  var tableCount  = document.getElementById('tableCount');
  if (tableSearch) {
    var searchEls = [].slice.call(document.querySelectorAll('.prod-row, .prod-card'));
    tableSearch.addEventListener('input', function () {
      var q = this.value.toLowerCase().trim();
      var vis = 0;
      searchEls.forEach(function (el) {
        var match = !q || el.textContent.toLowerCase().includes(q);
        el.style.display = match ? '' : 'none';
        if (match && el.classList.contains('prod-row')) vis++;
      });
      if (tableCount) tableCount.textContent = vis + ' proizvoda';
    });
  }

  // ── View toggle (list ↔ grid), remembered in localStorage ────────
  function setView(v) {
    document.documentElement.className = v;
    try { localStorage.setItem('viewMode', v); } catch (e) {}
    document.querySelectorAll('.view-toggle button').forEach(function (b) {
      b.classList.toggle('active', b.dataset.view === v);
    });
  }
  document.querySelectorAll('.view-toggle button').forEach(function (b) {
    b.addEventListener('click', function () { setView(b.dataset.view); });
  });
  setView(document.documentElement.className || 'view-list');

  // ── Product detail modal ─────────────────────────────────────────
  var overlay = document.getElementById('modal');
  function openModal(d) {
    var wrap = overlay.querySelector('#m-img-wrap');
    wrap.innerHTML = '';
    if (d.img) { var im = document.createElement('img'); im.src = d.img; im.alt = d.title || ''; wrap.appendChild(im); }
    overlay.querySelector('#m-title').textContent = d.title || '';
    overlay.querySelector('#m-code').textContent  = d.code  || '';
    overlay.querySelector('#m-price').textContent = d.price || '';
    var rowsEl = overlay.querySelector('#m-rows');
    rowsEl.innerHTML = '';
    (d.rows || []).forEach(function (r) {
      if (r[1] == null || r[1] === '') return;
      var li = document.createElement('li');
      var b = document.createElement('b'); b.textContent = r[0];
      var s = document.createElement('span'); s.textContent = r[1];
      li.appendChild(b); li.appendChild(s);
      rowsEl.appendChild(li);
    });
    var desc = overlay.querySelector('#m-desc');
    desc.textContent = d.desc || '';
    desc.style.display = d.desc ? '' : 'none';
    var link = overlay.querySelector('#m-link');
    if (d.url) { link.href = d.url; link.style.display = ''; } else { link.style.display = 'none'; }
    overlay.classList.add('open');
    overlay.setAttribute('aria-hidden', 'false');
  }
  function closeModal() {
    overlay.classList.remove('open');
    overlay.setAttribute('aria-hidden', 'true');
  }
  document.addEventListener('click', function (e) {
    var t = e.target.closest('[data-product]');
    if (t && !e.target.closest('a,input,label,button')) {
      try { openModal(JSON.parse(t.getAttribute('data-product'))); } catch (err) {}
      return;
    }
    if (e.target === overlay || e.target.closest('.modal-close')) closeModal();
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeModal();
  });
}());
</script>
</body>
</html>
