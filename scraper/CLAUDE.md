# Midocean katalog (scraper) — pregled

WordPress plugin koji u WordPress portira **dinamički preglednik cijelog
midocean kataloga** (izvorno samostalna PHP skripta `index.php`, pokretana
preko `php -S`). Renderira se na **vlastitom URL-u bez WP teme**, a svaki
proizvod može se spremiti kao post tipa `mln_proizvod` s **ACF poljima**.

URL preglednika: **`/midocean-katalog/`** (pretty permalink).

## Što radi (živo, bez spremanja u bazu)

- **Navigacija kategorija**: lvl0 → lvl1 → lvl2 (Algolia faseti `Master.CategoryPath.*`).
- **Listovi + filteri**: multi-select vrste (lvl2) + faseti `MainMaterial`,
  `ColourGroup`, `ProductType` kao tag-cloud; tekstualni `q`.
- **URL resolver**: zalijepi midocean.com link → razriješi u `c0/c1/c2` (slugovi)
  ili u yourChoice (`?yc=`).
- **yourChoice (MTO)**: kurirane kolekcije nisu u Algoliji — dohvaćaju se iz
  midocean MTO product-configurator API-ja (`mln_dohvati_yourchoice` →
  `mln_mto_kategorija`). Hub stranice prikazuju podkolekcije.
- **UI**: dark tema, modal s detaljima, list/grid toggle (localStorage),
  pretraga unutar tag-cloudova i tablice — sve klijentski (`assets/catalog.js`).

## Struktura

- `scraper.php` — bootstrap: konstante (Algolia + MTO), aktivacija (CPT + rewrite + flush).
- `includes/catalog.php` — port scraper engine-a (`mln_*` helperi) + `mln_render_catalog()`.
- `includes/front-controller.php` — rewrite `^midocean-katalog/?$` → `template_redirect` → render + `exit` (bez teme).
- `includes/single-view.php` — presreće single permalink CPT-ova → vlastiti dark-UI prikaz bez teme (kategorija + njezini proizvodi, proizvod detaljno) + admin meta-box „Proizvodi u ovoj kategoriji".
- `includes/save.php` — `wp_ajax_mln_save`: upsert proizvoda u CPT + ACF.
- `includes/post-type.php` — CPT `mln_proizvod` ("Spremljeni proizvodi").
- `includes/fields.php` — ACF grupa `group_mln_proizvod` (8 polja).
- `assets/catalog.css`, `assets/catalog.js` — UI (izvučeni iz originala) + logika spremanja.
- `assets/cart.js` — klijentska shopping košarica: ubaci "+ Košarica" gumb u svaki
  `.prod-row`/`.prod-card` (čita `data-product`), sticky traka (broj stavki +
  "Pregled" + "Checkout"), **pregled (drawer)** s popisom stavki, micanjem stavke,
  ukupnim iznosom i "Isprazni", te poruka "Kupnja obavljena!" (sessionStorage
  `mlnCart`, bez WooCommerce-a). Učitava se za catalog.js; gumbi su `<button>` pa
  ne otvaraju modal proizvoda.
- `index.php` — samo WP zaštita.

## Spremanje u ACF

Spremanje vide samo prijavljeni korisnici s ovlasti `edit_posts` (anonimnima se
gumbi i `MLN_SAVE` ne renderiraju). Sve ide na `admin-ajax.php`, nonce `mln_save`.

**Jedan proizvod** — gumb „Spremi u WordPress" u modalu (`action=mln_save`):
- upsert po `object_id` (Algolia objectID / `1mto_<code>`) — ponovni klik
  **ažurira**, ne duplira,
- puni ACF polja `update_field()` (fallback `update_post_meta`),
- **preuzme sliku** u Media Library i postavi je kao istaknutu sliku
  (`mln_attach_thumbnail`, izvor pamti `_mln_thumb_src` → bez dvostrukog downloada).

**Cijela kategorija** — gumb „Spremi cijelu kategoriju (N)" u toolbaru
(`action=mln_save_category`): pojavljuje se kad je prikazana kategorija (i kad
si došao preko zalijepljenog linka). Kreira post tipa `mln_kategorija` (ACF:
`mln_cat_put`, `mln_cat_izvor`, `mln_cat_broj`, `mln_cat_kljuc`; upsert po ključu)
i u nju spremi **sve** prikazane proizvode (`mln_save_product`), svaki s
`post_parent` = ID kategorije. Spremaju se i proizvodi skriveni trenutnim
tekstualnim filterom (skupljaju se iz DOM-a `.products-list .prod-row`).

ACF polja proizvoda (name): `mln_sifra`, `mln_opis`, `mln_materijal`,
`mln_slika_url`, `mln_cijena_huf`, `mln_zaliha`, `mln_proizvod_url`,
`mln_object_id`. Čitljiva preko `get_field()`. Naziv → `post_title`, slika →
istaknuta slika. Proizvodi kategorije: `get_posts(post_parent => $cat_id)`.

## Prikaz spremljenog (View bez teme)

CPT-ovi `mln_proizvod`/`mln_kategorija` su javni, pa bi „Pregledaj" (View) iz
administracije inače otvorio njihov permalink koji **aktivna tema** renderira bez
znanja o spremljenim podacima → prazna stranica. `includes/single-view.php` zato
presreće single (`template_redirect` + `is_singular`) i ispiše vlastiti dark-UI
prikaz (dijeli `assets/catalog.css`/`.js`, isti modal/list-grid toggle):

- **Kategorija** (`/kategorija/<slug>/`): naslov + putanja + „Otvori u pregledniku",
  pa tablica/blokovi **svih svojih proizvoda** (`post_parent`) sa slikom, šifrom,
  materijalom, cijenom i zalihom; svaki red ima „Detalji →" na proizvod.
- **Proizvod** (`/proizvod/<slug>/`): detaljna stranica (velika slika, cijena,
  zaliha, materijal, opis, link na midocean.com, natrag na kategoriju).
- **Admin meta-box** „Proizvodi u ovoj kategoriji" na ekranu uređivanja kategorije
  prikaže iste proizvode (sličica + naziv + šifra + cijena + „Uredi").

> Napomena: spremanje kategorije s puno proizvoda preuzima sliku po proizvodu
> (`set_time_limit(0)`), pa za velike kategorije može potrajati par sekundi.

## Napomene

- **cURL** (ne `file_get_contents`) — radi i u Local-ovom PHP-u; Algolia ključ je
  javni search ključ (isti kao na midocean.com).
- **MTO `x-token` se generira, ne hardkodira.** Token traje ~24 h, pa bez svježeg
  tokena MTO API vrati 401 i sve yourChoice (`/content/…`) stranice ostanu prazne.
  `mln_mto_token()` ga dohvaća anonimno s ICM REST-a
  (`backend-live.midocean.com/INTERSHOP/rest/WFS/midocean-CEE-Site/-/webtoprint/token?usage=YourChoice`)
  i kešira u transientu `mln_mto_token` do malo prije `validTo`. `MLN_MTO_TOKEN_FALLBACK`
  je zadnja linija obrane ako dohvat padne.
- Preglednik traži **pretty permalinks** (rewrite po putu, da interni `?c0=…`
  linkovi zadrže `/midocean-katalog/`). Nakon promjene rewrite-a: reaktiviraj
  plugin ili spremi Permalinks.
- MTO/yourChoice proizvodi nemaju zalihu/materijal u istom obliku kao Algolia
  proizvodi → ta ACF polja ostaju prazna pri spremanju.
