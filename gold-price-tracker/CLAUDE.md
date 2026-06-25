# Gold Price Tracker — pregled

WordPress plugin koji dohvaća živu cijenu zlata i crta interaktivni graf preko
shortcodea `[gold_price_chart]`. Sve cijene se interno čuvaju u **EUR/gram**.

## Struktura

- `gold-price-tracker.php` — bootstrap, konstante, aktivacija + WP-Cron (spot svaki sat, povijest dnevno).
- `includes/data.php` — dohvat podataka i normalizacija u EUR/gram.
- `includes/predict.php` — predviđanje cijene + vijesti/sentiment.
- `includes/rest.php` — REST rute pod `gold-price/v1`.
- `includes/shortcode.php` — `[gold_price_chart]` + učitavanje asseta.
- `assets/gold-price-tracker.js` / `.css` — frontend (Chart.js v4 + adapter).

## Izvori podataka

- **Živa cijena:** goldprice.org (`data-asg.goldprice.org/dbXRates/EUR`, traži `Referer` header). EUR/oz → /31.1034768 = EUR/gram.
- **Povijest (2 god):** Yahoo Finance `GC=F` (USD/oz) + `EURUSD=X` (tečaj). Sprema [ts, EUR/g, USD/g].
- **Tečaj EUR→USD:** Yahoo `EURUSD=X`, keširan 30 min.

## REST rute

- `GET /data?range=` — povijest + spot + tečaj (lazy backfill na prvi poziv).
- `GET /spot` — samo živi spot + tečaj, transient cache 15 s (poziva se svakih 5 s iz JS-a).
- `GET /predict?horizon=` — prognoza + točnost + vijesti, transient cache 30 min.

## Napravljene značajke (kronološki)

1. Osnovni plugin: živa EUR cijena + graf iz goldprice.org / Yahoo.
2. Dark tema `gold-tracker` koja prikazuje plugin.
3. Prebacivanje jedinica **g / oz / kg** + panel „Izvori podataka".
4. **Live polling** svakih 5 s (Page Visibility pauza); popravljen lag tako da `/spot` vuče svježe s 15 s server-side cacheom.
5. **Predviđanje (switch on/off):** projekcija cijene 30 dana + pojas nesigurnosti (80%), backtest točnost (100−MAPE), žive vijesti (Google News RSS) sa sentimentom koji blago naginje trend.
6. **Prebacivanje valute EUR ↔ USD** u prikazu; povijest nosi stvarni dnevni USD (ne plosnati tečaj).
7. **Intraday „1D" prikaz:** Yahoo 5-min serija (`GC=F` + `EURUSD=X`) za zadnji trgovinski dan, x-os u satima, transient cache 5 min. Pokazuje kretanje cijene unutar dana (prošlost, ne prognoza).

## ⚠ Logika predviđanja — može se poboljšati

Trenutni model je namjerno jednostavan i transparentan: **linearni trend na
log-cijeni** (zadnjih ~90 dana) + pojas iz volatilnosti, blago naguran
sentimentom naslova. To je dovoljno za edukativni prikaz, ali nije ozbiljan
forecast. Moguća poboljšanja kad/ako zatreba:

- Bolji model umjesto linearnog: EWMA/Holt linearni trend, ARIMA ili
  GARCH za volatilnost (realniji pojas nego konstantni √h).
- Sentiment iz pravog NLP-a umjesto liste ključnih riječi; više izvora vijesti.
- Uključiti makro signale (USD indeks, realne kamate, ETF tokovi).
- Walk-forward backtest umjesto jednog hold-out splita za stabilniji % točnosti.
- Eventualno vanjski API za prognozu ako se nađe pouzdan/besplatan.

**Važno:** sve je edukativno, **nije financijski savjet** (i tako je označeno u UI-ju).
