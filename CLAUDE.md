# midocean Laptop Navlake — Scraper

Jedna PHP datoteka koja pri svakom učitavanju dohvaća aktualne **printabilne laptop navlake** (linija „dizajniraj svoje") s midocean.com i prikazuje ih u tablici.

## Pokretanje

```bash
"/Applications/Local.app/Contents/Resources/extraResources/lightning-services/php-8.2.29+0/bin/darwin-arm64/bin/php" -S localhost:8000 -t ~/Desktop/scraper
```

Otvori: **http://localhost:8000**  
Zaustavi: `Ctrl+C`

## Kako radi

midocean.com je PWA — proizvodi nisu u HTML-u nego u **Algolia** indeksu. Scraper direktno pita taj indeks pri svakom učitavanju.

| Varijabla | Vrijednost |
|---|---|
| Algolia App ID | `ZDHL6PW6U1` |
| Search API key | `2a5a5a9d3411a20c40f842f0b989f59e` (javni, read-only) |
| Indeks | `midocean-CEE-ProductsNEWISH-prd-en_US` |
| Kategorije | `… > Laptop bags` **+** `… > Laptop sleeves` (navlake su raspršene u obje) |
| Filter | `ProductType:MTO` + opis sadrži „neoprene" — printabilne neoprenske navlake, **7 kom** (MB5006–5012) |

**Važno — torbe vs. navlake:** kategorija „Laptop bags" miješa skladišne torbe/ruksake (`MTS`, imaju cijenu i zalihu) i printabilne navlake (`MTO`, MB50xx). Navlake MB5006/5009/5010 su čak u zasebnoj kategoriji „Laptop sleeves". Zato filtriramo po **OR-grupi obje kategorije + `ProductType:MTO`**.

MTO filter vrati 8 (MB5006–5012 **+ MB5106**); MB5106 je „recycled EVA", nije dio neoprenske linije i nije online → izbacuje se PHP-om jer nema fasete za materijal (`MainMaterial` je `null`), pa filtriramo po opisu („neoprene"). Tako ostaje točno 7, kao online.

## Proširenje

- Vratiti **skladišne torbe** umjesto navlaka: filter `ProductType:MTS` (tad ispada 7 kom, ali 2 su ruksaci: AKRAOS, LAPTOSA)
- Dodati **Laptop ruksake**: dodaj kategoriju `Bags & travel > Backpacks > Laptop backpacks` u OR-grupu (32 extra)

## Napomene

- PHP nema na sustavu — koristi **Local by Flywheel** bundlani PHP 8.2
- `file_get_contents` pada na HTTPS u Local-ovom PHP-u → koristi se **cURL**
- MTO navlake u Algoliji **nemaju** cijenu/zalihu/materijal (te brojke „X Ft / min 50 kom" dolaze iz zasebnog konfiguratora za tisak) → prikaz „Na upit" / „Po narudžbi" / „—"
