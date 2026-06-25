(function () {
  // ── Tag cloud search ──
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

  // ── Product search (filters both list rows and grid cards) ──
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

  // ── View toggle (list ↔ grid), remembered in localStorage ──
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

  // ── Product detail modal ──
  var overlay  = document.getElementById('modal');
  var saveBtn  = document.getElementById('m-save');
  var currentSave = null;

  function resetSave() {
    if (!saveBtn) return;
    saveBtn.className = 'm-save';
    saveBtn.disabled = false;
    saveBtn.textContent = '★ Spremi u WordPress';
  }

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
    currentSave = d.save || null;
    if (saveBtn) { saveBtn.style.display = currentSave ? '' : 'none'; resetSave(); }
    overlay.classList.add('open');
    overlay.setAttribute('aria-hidden', 'false');
  }
  function closeModal() {
    overlay.classList.remove('open');
    overlay.setAttribute('aria-hidden', 'true');
  }

  // ── Save to WordPress (CPT + ACF via admin-ajax) ──
  if (saveBtn) {
    saveBtn.addEventListener('click', function () {
      if (!currentSave || !window.MLN_SAVE) return;
      saveBtn.disabled = true;
      saveBtn.className = 'm-save';
      saveBtn.textContent = 'Spremam…';
      var body = new URLSearchParams();
      body.set('action', 'mln_save');
      body.set('nonce', window.MLN_SAVE.nonce);
      body.set('save', JSON.stringify(currentSave));
      fetch(window.MLN_SAVE.url, { method: 'POST', credentials: 'same-origin', body: body })
        .then(function (r) { return r.json().catch(function () { return { success: false, data: { message: 'Greška poslužitelja.' } }; }); })
        .then(function (res) {
          if (res && res.success) {
            saveBtn.className = 'm-save ok';
            var msg = res.data && res.data.message ? res.data.message : 'Spremljeno';
            if (res.data && res.data.image) msg += ' (+ slika)';
            saveBtn.textContent = '✓ ' + msg;
          } else {
            saveBtn.className = 'm-save err';
            saveBtn.disabled = false;
            saveBtn.textContent = '✕ ' + (res && res.data && res.data.message ? res.data.message : 'Nije spremljeno');
          }
        })
        .catch(function () {
          saveBtn.className = 'm-save err';
          saveBtn.disabled = false;
          saveBtn.textContent = '✕ Greška mreže';
        });
    });
  }

  // ── Save whole category (category CPT + all products) ──
  var saveCat = document.getElementById('saveCat');
  if (saveCat && window.MLN_SAVE) {
    saveCat.addEventListener('click', function () {
      var catEl = document.getElementById('mln-cat-data');
      if (!catEl) return;
      var cat;
      try { cat = JSON.parse(catEl.textContent); } catch (e) { return; }
      // Skupi SVE proizvode iz liste (i one skrivene trenutnim filterom).
      var products = [];
      document.querySelectorAll('.products-list .prod-row[data-product]').forEach(function (r) {
        try { var d = JSON.parse(r.getAttribute('data-product')); if (d && d.save) products.push(d.save); } catch (e) {}
      });
      if (!products.length) return;
      saveCat.disabled = true;
      saveCat.classList.remove('ok', 'err');
      saveCat.textContent = 'Spremam ' + products.length + ' proizvoda…';
      var body = new URLSearchParams();
      body.set('action', 'mln_save_category');
      body.set('nonce', window.MLN_SAVE.nonce);
      body.set('cat', JSON.stringify(cat));
      body.set('products', JSON.stringify(products));
      fetch(window.MLN_SAVE.url, { method: 'POST', credentials: 'same-origin', body: body })
        .then(function (r) { return r.json().catch(function () { return { success: false, data: { message: 'Greška poslužitelja.' } }; }); })
        .then(function (res) {
          if (res && res.success) {
            var d = res.data || {};
            saveCat.classList.add('ok');
            saveCat.textContent = '✓ ' + (d.created || 0) + ' novih, ' + (d.updated || 0) + ' ažur., ' + (d.images || 0) + ' slika';
          } else {
            saveCat.classList.add('err');
            saveCat.disabled = false;
            saveCat.textContent = '✕ ' + (res && res.data && res.data.message ? res.data.message : 'Nije spremljeno');
          }
        })
        .catch(function () {
          saveCat.classList.add('err');
          saveCat.disabled = false;
          saveCat.textContent = '✕ Greška mreže';
        });
    });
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
