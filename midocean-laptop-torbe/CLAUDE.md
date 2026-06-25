# Midocean Laptop torbe — pregled

WordPress plugin koji dohvaća laptop torbe iz **midocean kataloga** (Algolia
indeks koji koristi i midocean.com) i sprema svaki proizvod kao post tipa
`mlt_torba`, a sva svojstva u **ACF polja** — pa su dostupna preko `get_field()`
bilo gdje u projektu. Prikaz preko shortcodea `[laptop_torbe]`.

## Struktura

- `midocean-laptop-torbe.php` — bootstrap, konstante, aktivacija + WP-Cron (dnevno).
- `includes/post-type.php` — CPT `mlt_torba` ("Laptop torbe").
- `includes/fields.php` — ACF lokalna grupa polja (registrirana kodom).
- `includes/scraper.php` — dohvat iz Algolije + upsert u postove/ACF polja.
- `includes/admin.php` — gumb "Osvježi katalog" pod izbornikom CPT-a.
- `includes/shortcode.php` — `[laptop_torbe]` + učitavanje CSS-a.
- `assets/midocean-laptop-torbe.css` — stil tablice.

## ACF polja (ime → izvor iz Algolije)

| Polje | ACF name | Izvor |
|---|---|---|
| Šifra (SKU) | `mlt_sifra` | `Name` / `SKU` |
| Kratki opis | `mlt_opis` | `ShortDescription` |
| Materijal | `mlt_materijal` | `MainMaterial` (spojeno) |
| URL slike | `mlt_slika_url` | `ImageURL` |
| Cijena (HUF) | `mlt_cijena_huf` | `SalePrice.HUF` (prazno = "Na upit") |
| Zaliha | `mlt_zaliha` | `Stock` (prazno = "Po narudžbi", 0 = "Rasprodano") |
| URL proizvoda | `mlt_proizvod_url` | `PROIZVOD_URL + PDPPath` |
| Algolia objectID | `mlt_object_id` | `objectID` (ključ za upsert, readonly) |

Naziv proizvoda (`ProductName`) ide u `post_title`.

## Sinkronizacija

- **Izvor:** `POST https://{APP}-dsn.algolia.net/1/indexes/{IDX}/query`, filter
  `Master.CategoryPath.lvl2:Bags & travel > Business bags > Laptop bags`,
  javni search ključ (vidi konstante u glavnoj datoteci).
- **Upsert** po `objectID`: postojeći se ažurira, novi kreira. Proizvodi kojih
  više nema u katalogu prebacuju se u smeće (samo ako je dohvat uspio).
- **Kada:** na aktivaciji, dnevno (WP-Cron `mlt_refresh`) i ručno preko gumba
  *Laptop torbe → Osvježi katalog*.

## Korištenje

`[laptop_torbe]` — svi proizvodi. Atributi: `limit` (default -1), `orderby`
(`naziv` | `cijena` | `zaliha`).

## Napomene

- Polja se popunjavaju preko ACF `update_field()`; ako ACF nije aktivan, postoji
  fallback na izravni `update_post_meta` (uz `_field` referencu), pa shortcode
  radi i bez ACF-a — ali za uređivanje u administraciji ACF mora biti aktivan.
- Algolia ključ je **javni search ključ** (isti kao na midocean.com), nije tajna.
