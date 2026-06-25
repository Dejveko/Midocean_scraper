/**
 * Midocean katalog — jednostavna shopping košarica (klijentski, bez WooCommerce-a).
 *
 *   - u svaki redak/karticu proizvoda ubaci gumb "+ Košarica" (čita data-product),
 *   - sticky traka dolje: broj stavki + "Pregled" + "Checkout",
 *   - "Pregled" otvori panel s popisom stavki (naziv, cijena, ukloni) i ukupnim iznosom,
 *   - "Checkout" isprazni košaricu i prikaže "Kupnja obavljena!".
 *
 * Učitava se ZA catalog.js. Gumbi su <button>, a catalog.js modal otvara samo na
 * klik koji NIJE u "a,input,label,button" — pa klik na košaricu ne otvara modal.
 */
(function () {
  'use strict';

  var KEY = 'mlnCart';

  function load() {
    try { return JSON.parse(sessionStorage.getItem(KEY)) || []; } catch (e) { return []; }
  }
  function save(c) {
    try { sessionStorage.setItem(KEY, JSON.stringify(c)); } catch (e) {}
  }
  function show(el) { if (el) el.classList.remove('mln-is-hidden'); }
  function hide(el) { if (el) el.classList.add('mln-is-hidden'); }

  function productOf(el) {
    try { return JSON.parse(el.getAttribute('data-product')) || {}; } catch (e) { return {}; }
  }
  // Stabilan ključ: šifra ako postoji, inače naziv.
  function keyOf(p) { return (p.code || p.title || '').trim(); }

  // "2.590 Ft" → 2590; "Na upit" → 0 (ne ulazi u zbroj).
  function priceNum(s) {
    var d = (s || '').replace(/[^\d]/g, '');
    return d ? parseInt(d, 10) : 0;
  }
  function fmtFt(n) {
    try { return n.toLocaleString('hr-HR') + ' Ft'; }
    catch (e) { return n + ' Ft'; }
  }

  // ── Sticky traka + panel + poruka (jednom u <body>) ──
  var bar, countEl, msg, panel, backdrop, listEl, totalEl;

  function buildChrome() {
    bar = document.createElement('div');
    bar.className = 'mln-cart mln-is-hidden';
    bar.innerHTML =
      '<button type="button" class="mln-cart-open mln-cart__info">' +
        '🛒 Košarica: <strong class="mln-cart__count">0</strong> stavki' +
      '</button>' +
      '<button type="button" class="mln-cart-open mln-cart__preview">Pregled</button>' +
      '<button type="button" class="mln-checkout">Checkout</button>';
    document.body.appendChild(bar);
    countEl = bar.querySelector('.mln-cart__count');

    backdrop = document.createElement('div');
    backdrop.className = 'mln-cart-backdrop mln-is-hidden';
    document.body.appendChild(backdrop);

    panel = document.createElement('aside');
    panel.className = 'mln-cart-panel mln-is-hidden';
    panel.innerHTML =
      '<div class="mln-cart-panel__head">' +
        '<span>🛒 Vaša košarica</span>' +
        '<button type="button" class="mln-cart-close" aria-label="Zatvori">✕</button>' +
      '</div>' +
      '<ul class="mln-cart-list"></ul>' +
      '<div class="mln-cart-panel__foot">' +
        '<div class="mln-cart-total">Ukupno: <strong>0 Ft</strong></div>' +
        '<div class="mln-cart-panel__btns">' +
          '<button type="button" class="mln-cart-clear">Isprazni</button>' +
          '<button type="button" class="mln-checkout">Checkout</button>' +
        '</div>' +
      '</div>';
    document.body.appendChild(panel);
    listEl  = panel.querySelector('.mln-cart-list');
    totalEl = panel.querySelector('.mln-cart-total strong');

    msg = document.createElement('div');
    msg.className = 'mln-kupnja mln-is-hidden';
    msg.textContent = 'Kupnja obavljena! 🎉';
    document.body.appendChild(msg);
  }

  // ── Ubaci "+ Košarica" gumbe u proizvode ──
  function injectButtons() {
    document.querySelectorAll('.products-list table').forEach(function (table) {
      var headRow = table.querySelector('thead tr');
      if (headRow && !headRow.querySelector('.mln-cart-th')) {
        var th = document.createElement('th');
        th.className = 'mln-cart-th';
        headRow.appendChild(th);
      }
      table.querySelectorAll('tbody tr.prod-row[data-product]').forEach(function (row) {
        if (row.querySelector('.mln-atc')) return;
        var td = document.createElement('td');
        td.className = 'mln-cart-cell';
        td.appendChild(makeBtn(productOf(row)));
        row.appendChild(td);
      });
    });

    document.querySelectorAll('.prod-card[data-product]').forEach(function (card) {
      if (card.querySelector('.mln-atc')) return;
      card.appendChild(makeBtn(productOf(card)));
    });
  }

  function makeBtn(p) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'mln-atc';
    b.dataset.key = keyOf(p);
    b.dataset.naziv = p.title || '';
    b.dataset.cijena = p.price || '';
    b.textContent = '+ Košarica';
    return b;
  }

  // ── Render stanja (traka, gumbi, panel) ──
  function render() {
    var cart = load();
    if (countEl) countEl.textContent = cart.length;
    if (cart.length > 0) { show(bar); } else { hide(bar); }

    // Gumbi proizvoda.
    var inCart = {};
    cart.forEach(function (i) { inCart[i.key] = true; });
    document.querySelectorAll('.mln-atc').forEach(function (b) {
      if (inCart[b.dataset.key]) {
        b.textContent = 'Dodano ✓';
        b.disabled = true;
        b.classList.add('is-added');
      } else {
        b.textContent = '+ Košarica';
        b.disabled = false;
        b.classList.remove('is-added');
      }
    });

    // Popis u panelu.
    if (listEl) {
      listEl.innerHTML = '';
      if (!cart.length) {
        var empty = document.createElement('li');
        empty.className = 'mln-cart-empty';
        empty.textContent = 'Košarica je prazna.';
        listEl.appendChild(empty);
      } else {
        cart.forEach(function (it) {
          var li = document.createElement('li');
          li.className = 'mln-cart-item';
          var info = document.createElement('div');
          info.className = 'mln-cart-item__main';
          var name = document.createElement('div');
          name.className = 'mln-cart-item__name';
          name.textContent = it.naziv || it.key;
          var price = document.createElement('div');
          price.className = 'mln-cart-item__price';
          price.textContent = it.cijena || '—';
          info.appendChild(name);
          info.appendChild(price);
          var rm = document.createElement('button');
          rm.type = 'button';
          rm.className = 'mln-cart-remove';
          rm.dataset.key = it.key;
          rm.setAttribute('aria-label', 'Ukloni');
          rm.textContent = '✕';
          li.appendChild(info);
          li.appendChild(rm);
          listEl.appendChild(li);
        });
      }
    }
    if (totalEl) {
      var total = cart.reduce(function (sum, it) { return sum + priceNum(it.cijena); }, 0);
      totalEl.textContent = fmtFt(total);
    }
  }

  function add(btn) {
    var cart = load();
    var key = btn.dataset.key;
    if (!key || cart.some(function (i) { return i.key === key; })) return;
    cart.push({ key: key, naziv: btn.dataset.naziv, cijena: btn.dataset.cijena });
    save(cart);
    render();
  }

  function remove(key) {
    save(load().filter(function (i) { return i.key !== key; }));
    render();
  }

  function openPanel() { show(panel); show(backdrop); }
  function closePanel() { hide(panel); hide(backdrop); }

  function checkout() {
    save([]);
    render();
    closePanel();
    show(msg);
    clearTimeout(msg._t);
    msg._t = setTimeout(function () { hide(msg); }, 3500);
  }

  document.addEventListener('click', function (e) {
    var a = e.target.closest('.mln-atc');
    if (a) { e.preventDefault(); e.stopPropagation(); add(a); return; }

    if (e.target.closest('.mln-cart-open')) { e.preventDefault(); openPanel(); return; }
    if (e.target.closest('.mln-cart-close') || e.target.classList.contains('mln-cart-backdrop')) {
      e.preventDefault(); closePanel(); return;
    }

    var rm = e.target.closest('.mln-cart-remove');
    if (rm) { e.preventDefault(); remove(rm.dataset.key); return; }

    if (e.target.closest('.mln-cart-clear')) { e.preventDefault(); save([]); render(); return; }
    if (e.target.closest('.mln-checkout')) { e.preventDefault(); checkout(); }
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closePanel();
  });

  function init() {
    buildChrome();
    injectButtons();
    render();
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }

  window.mlnCart = { render: render, load: load, clear: function () { save([]); render(); } };
})();
