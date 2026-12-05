/* Products > Export and Import (Shopify product CSV).
   tmProductCsv({exportBtn, importBtn, current() -> {last, query, any, selected[]}, reload()}) */
(function () {
  'use strict';
  var COLS = ['Handle', 'Title', 'Body (HTML)', 'Vendor', 'Type', 'Tags', 'Published', 'Option1 Name', 'Option1 Value', 'Option2 Name', 'Option2 Value',
    'Option3 Name', 'Option3 Value', 'Variant SKU', 'Variant Grams', 'Variant Inventory Tracker', 'Variant Inventory Qty', 'Variant Inventory Policy',
    'Variant Price', 'Variant Compare At Price', 'Variant Requires Shipping', 'Variant Taxable', 'Variant Barcode', 'Image Src', 'Image Alt Text',
    'SEO Title', 'SEO Description', 'Cost per item', 'Status', 'Top Notes', 'Middle Notes', 'Base Notes'];
  var MAX_BATCH = 50, MAX_BYTES = 1200000;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function n(x) { return Number(x || 0).toLocaleString('en-IN'); }

  window.tmProductCsv = function (o) {
    o.exportBtn.addEventListener('click', function () { exportWin(o); });
    o.importBtn.addEventListener('click', function () { importWin(o); });
  };

  // ------------------------------------------------------------------ export
  function exportWin(o) {
    var c = o.current(), d = c.last || { items: [], total: 0, counts: { all: 0 } }, sel = c.selected.length;
    var m = tmModal('Export products',
      '<h4>Which products?</h4><div class="tm-choice">' +
      '<label' + (d.items.length ? '' : ' class="off"') + '><input type="radio" name="ex" value="page"' + (sel || c.any ? '' : ' checked') + '> Current page (' + n(d.items.length) + ')</label>' +
      '<label' + (d.counts.all ? '' : ' class="off"') + '><input type="radio" name="ex" value="all"> All products (' + n(d.counts.all) + ')</label>' +
      '<label' + (sel ? '' : ' class="off"') + '><input type="radio" name="ex" value="sel"' + (sel ? ' checked' : '') + '> Selected (' + n(sel) + ')</label>' +
      '<label' + (c.any && d.total ? '' : ' class="off"') + '><input type="radio" name="ex" value="match"' + (!sel && c.any ? ' checked' : '') + '> Products matching your search and filters (' + n(d.total) + ')</label></div>' +
      '<p class="tm-note">A CSV file in Shopify\'s format: opens in Excel or Google Sheets, and you can change prices or stock in it and import it back here (or into Shopify).</p>' +
      '<div class="tm-progress" hidden><i></i></div><div class="tm-err" hidden></div>');
    m.foot.innerHTML = '<button type="button" class="adm-btn" data-close>Cancel</button><button type="button" class="adm-btn primary" id="ex-go">Export products</button>';
    m.foot.querySelector('#ex-go').addEventListener('click', function () {
      var btn = this, how = (m.body.querySelector('input[name=ex]:checked') || {}).value;
      if (!how) { return; }
      var q = { sort: c.query.sort };
      if (how === 'page') { q.ids = d.items.map(function (p) { return p.id; }).join(','); }
      if (how === 'sel') { q.ids = c.selected.join(','); }
      if (how === 'match') { Object.keys(c.query).forEach(function (k) { if (k !== 'page') { q[k] = c.query[k]; } }); }
      var rows = [], header = null, bar = m.body.querySelector('.tm-progress'), err = m.body.querySelector('.tm-err');
      btn.disabled = true; btn.textContent = 'Making the file…'; bar.hidden = false; err.hidden = true; m.busy(true);
      (function part(offset) {
        q.offset = offset;
        api.get('products.export', q).then(function (r) {
          header = r.header; rows = rows.concat(r.rows);
          bar.firstChild.style.width = (r.next === null ? 100 : Math.round(r.next / Math.max(1, r.total) * 100)) + '%';
          if (r.next !== null) { part(r.next); return; }
          tmCsv.download('products_export_' + tmCsv.today() + '.csv', tmCsv.build(header, rows));
          m.busy(false); m.close();
        }, function (e) { m.busy(false); err.textContent = e.message; err.hidden = false; btn.disabled = false; btn.textContent = 'Try again'; });
      })(0);
    });
  }

  // ------------------------------------------------------------------ import
  // the demo file: 2 perfumes, each in 3 sizes. Row 1 of a perfume has the name, text and picture; the next rows are only its other sizes.
  var DEMO_PIC = 'https://tmperfumehouse.com/admin/assets/import-demo.jpg';
  function sample() {
    var h = ['Handle', 'Title', 'Body (HTML)', 'Vendor', 'Type', 'Tags', 'Status', 'Option1 Name', 'Option1 Value', 'Variant SKU', 'Variant Price', 'Variant Compare At Price', 'Variant Inventory Qty', 'Image Src', 'Image Alt Text', 'Top Notes', 'Middle Notes', 'Base Notes'];
    return tmCsv.build(h, [
      ['royal-oud-demo', 'Royal Oud (demo)', '<p>Warm oud with amber and vanilla.</p>', 'TM Perfume House', 'Perfume', 'oud, men, bestseller', 'draft', 'Size', '20ml', 'ROUD-20', '549', '799', '50', DEMO_PIC, 'Royal Oud perfume bottle', 'Saffron, Bergamot', 'Oud, Rose', 'Amber, Vanilla, Musk'],
      ['royal-oud-demo', '', '', '', '', '', '', '', '50ml', 'ROUD-50', '1199', '1499', '30', '', '', '', '', ''],
      ['royal-oud-demo', '', '', '', '', '', '', '', '100ml', 'ROUD-100', '1699', '2199', '20', '', '', '', '', ''],
      ['', 'Rose Musk (demo)', '<p>Soft rose with white musk.</p>', 'TM Perfume House', 'Perfume', 'rose, women', 'draft', 'Size', '20ml', 'RMUSK-20', '549', '799', '50', DEMO_PIC, 'Rose Musk perfume bottle', 'Pink Pepper, Pear', 'Rose, Jasmine', 'White Musk, Sandalwood'],
      ['', '', '', '', '', '', '', '', '50ml', 'RMUSK-50', '1199', '1499', '30', '', '', '', '', ''],
      ['', '', '', '', '', '', '', '', '100ml', 'RMUSK-100', '1699', '2199', '20', '', '', '', '', '']
    ]);
  }

  // shown in the Import window: what to fill
  var HELP = '<details class="tm-help"><summary>What to fill in the file (see the demo file)</summary><table>' +
    '<tr><th>Column</th><th>Needed?</th><th>What to write</th></tr>' +
    '<tr><td>Title</td><td><b>Required</b></td><td>The perfume name, on the first row of each perfume.</td></tr>' +
    '<tr><td>Variant Price</td><td><b>Required</b></td><td>Selling price in ₹, on every row (one row per size).</td></tr>' +
    '<tr><td>Option1 Name / Value</td><td>For sizes</td><td>Name "Size" on the first row; value 20ml, 50ml, 100ml… one row per size.</td></tr>' +
    '<tr><td>Image Src</td><td>Optional</td><td>A picture link starting with https:// (your website, Google Drive "Anyone with the link", etc.). More pictures: more rows with only the Handle and Image Src.</td></tr>' +
    '<tr><td>Handle</td><td>Optional</td><td>The web address name (royal-oud). Empty: made from the Title. Same Handle = same product: it is updated, not copied.</td></tr>' +
    '<tr><td>Variant Compare At Price</td><td>Optional</td><td>The crossed-out price (MRP).</td></tr>' +
    '<tr><td>Variant SKU / Inventory Qty</td><td>Optional</td><td>Your code and the stock for that size.</td></tr>' +
    '<tr><td>Status</td><td>Optional</td><td>active = on the website, draft = hidden (new products are draft when empty).</td></tr>' +
    '<tr><td>Top Notes / Middle Notes / Base Notes</td><td>Optional</td><td>Note names with a comma between: Lavender, Mint. The picture of each note comes from the notes library (Settings &gt; Custom data &gt; Perfume note) by its name.</td></tr>' +
    '<tr><td>Body (HTML), Tags, Vendor, Type, SEO Title, SEO Description</td><td>Optional</td><td>Description, tags (comma between), brand, type, Google title and text.</td></tr>' +
    '</table><p class="tm-note">Tip: Export your products once: that file has every column filled the right way.</p></details>';

  function slug(t) { return String(t || '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 200); }

  /** CSV text -> [{handle, rows: [{column: value, _line}]}] grouped by Handle, in file order. */
  function group(text) {
    var rows = tmCsv.parse(text);
    if (!rows.length) { throw new Error('The file is empty.'); }
    var head = rows[0].map(function (h) { return h.trim(); });
    var hi = head.indexOf('Handle'), ti = head.indexOf('Title');
    if (hi === -1 && ti === -1) { throw new Error('This is not a product file: the first row needs a "Title" column (download the demo file to see the format).'); }
    var use = COLS.filter(function (c) { return head.indexOf(c) !== -1; });
    var by = {}, list = [], last = '';
    for (var i = 1; i < rows.length; i++) {
      if (!rows[i].some(function (v) { return String(v || '').trim() !== ''; })) { continue; }
      var h = hi === -1 ? '' : (rows[i][hi] || '').trim();
      var t = ti === -1 ? '' : (rows[i][ti] || '').trim();
      if (!h && t) { h = slug(t); }          // no Handle: made from the Title
      if (!h) { h = last; }                   // no Handle and no Title: another size (or picture) of the perfume above
      if (!h) { continue; }
      last = h;
      var r = { _line: i + 1 };
      use.forEach(function (c) { var v = rows[i][head.indexOf(c)]; if (v != null && v !== '') { r[c] = v; } });
      if (!by[h]) { by[h] = { handle: h, rows: [] }; list.push(by[h]); }
      by[h].rows.push(r);
    }
    if (!list.length) { throw new Error('No product rows found (the first row of each product needs a Title).'); }
    return { list: list, cols: use };
  }

  function batches(list) {
    var out = [], cur = [], size = 0;
    list.forEach(function (p) {
      var s = JSON.stringify(p).length;
      if (cur.length && (cur.length >= MAX_BATCH || size + s > MAX_BYTES)) { out.push(cur); cur = []; size = 0; }
      cur.push(p); size += s;
    });
    if (cur.length) { out.push(cur); }
    return out;
  }

  var TAG = { create: 'New', update: 'Changes', same: 'No change', skip: 'Skipped', error: 'Problem' };

  function results(list, done) {
    var c = { create: 0, update: 0, same: 0, skip: 0, error: 0 };
    list.forEach(function (r) { c[r.action] = (c[r.action] || 0) + 1; });
    var sum = '<div class="tm-sum">' +
      (c.create ? '<span class="new">' + n(c.create) + (done ? ' created' : ' new') + '</span>' : '') +
      (c.update ? '<span class="upd">' + n(c.update) + (done ? ' updated' : ' with changes') + '</span>' : '') +
      (c.same ? '<span>' + n(c.same) + ' no change</span>' : '') +
      (c.skip ? '<span>' + n(c.skip) + ' skipped</span>' : '') +
      (c.error ? '<span class="err">' + n(c.error) + ' with problems</span>' : '') + '</div>';
    // problems first, then changes; products with no change are not listed one by one
    var order = { error: 0, create: 1, update: 2, skip: 3, same: 4 };
    var show = list.filter(function (r) { return r.action !== 'same'; }).sort(function (a, b) { return order[a.action] - order[b.action]; }).slice(0, 300);
    var items = show.map(function (r) {
      var lines = (r.errors || []).map(function (x) { return '<li class="e">' + esc(x) + '</li>'; })
        .concat((r.changes || []).slice(0, 40).map(function (x) { return '<li>' + esc(x) + '</li>'; }))
        .concat((r.notes || []).map(function (x) { return '<li>' + esc(x) + '</li>'; }));
      if ((r.changes || []).length > 40) { lines.push('<li>…and ' + (r.changes.length - 40) + ' more</li>'); }
      return '<details' + (r.action === 'error' ? ' open' : '') + '><summary><span class="tm-tag ' + r.action + '">' + TAG[r.action] + '</span><b>' + esc(r.title || r.handle) + '</b></summary>' +
        (lines.length ? '<ul>' + lines.join('') + '</ul>' : '') + '</details>';
    }).join('');
    return { html: sum + (items ? '<div class="tm-res">' + items + '</div>' : '') + (list.length - c.same > 300 ? '<p class="tm-note">Showing the first 300.</p>' : ''), counts: c };
  }

  function importWin(o) {
    var data = null, fileName = '';
    var m = tmModal('Import products', '', function () { if (changedAny) { o.reload(); } });
    var changedAny = false;
    function step1(error) {
      m.body.innerHTML = (error ? '<div class="tm-err">' + esc(error) + '</div>' : '') +
        '<label class="tm-drop" id="im-drop"><input type="file" accept=".csv,text/csv" id="im-file"><b>' + (fileName ? esc(fileName) : 'Choose a CSV file') + '</b>' +
        '<span>' + (data ? n(data.list.length) + ' products found' : 'or drop it here') + '</span></label>' +
        '<label class="tm-check"><input type="checkbox" id="im-over" checked><span>Update products that already exist (same handle)<small>Empty cells are left as they are, nothing is deleted.</small></span></label>' +
        '<p class="tm-note"><a href="#" id="im-sample"><b>Download the demo file</b></a> (2 perfumes in 3 sizes, with a picture): fill it in Excel or Google Sheets, save as CSV and choose it here. Shopify CSV files work too. You will see every change before anything is saved.</p>' + HELP;
      m.foot.innerHTML = '<button type="button" class="adm-btn" data-close>Cancel</button><button type="button" class="adm-btn primary" id="im-check"' + (data ? '' : ' disabled') + '>Check file</button>';
      var drop = m.body.querySelector('#im-drop'), file = m.body.querySelector('#im-file');
      function take(f) {
        if (!f) { return; }
        if (f.size > 20 * 1024 * 1024) { data = null; fileName = ''; step1('The file is bigger than 20 MB. Split it into smaller files.'); return; }
        var rd = new FileReader();
        rd.onload = function () {
          fileName = f.name;
          try { data = group(String(rd.result)); step1(); }
          catch (e) { data = null; step1(e.message); }
        };
        rd.onerror = function () { step1('Could not read this file.'); };
        rd.readAsText(f);
      }
      file.addEventListener('change', function () { take(file.files[0]); });
      ['dragenter', 'dragover'].forEach(function (t) { drop.addEventListener(t, function (e) { e.preventDefault(); drop.classList.add('over'); }); });
      ['dragleave', 'drop'].forEach(function (t) { drop.addEventListener(t, function (e) { e.preventDefault(); drop.classList.remove('over'); }); });
      drop.addEventListener('drop', function (e) { take(e.dataTransfer.files[0]); });
      m.body.querySelector('#im-sample').addEventListener('click', function (e) { e.preventDefault(); tmCsv.download('product_import_demo.csv', sample()); });
      m.foot.querySelector('#im-check').addEventListener('click', function () { run(false, m.body.querySelector('#im-over').checked); });
    }

    function run(apply, overwrite, only) {
      var list = only || data.list, parts = batches(list), all = [], i = 0;
      m.body.innerHTML = '<p>' + (apply ? 'Saving' : 'Checking') + ' ' + n(list.length) + ' products…</p><div class="tm-progress"><i></i></div>';
      m.foot.innerHTML = '';
      m.busy(true);
      (function next() {
        if (i >= parts.length) { m.busy(false); (apply ? finished : preview)(all, overwrite); return; }
        api.post('products.import', { products: parts[i], apply: apply, overwrite: overwrite }).then(function (r) {
          all = all.concat(r.results); i++;
          if (apply) { changedAny = true; }
          m.body.querySelector('.tm-progress i').style.width = Math.round(i / parts.length * 100) + '%';
          next();
        }, function (e) {
          m.busy(false);
          if (apply && all.length) { finished(all, overwrite, e.message); return; }
          step1(e.message);
        });
      })();
    }

    function preview(list, overwrite) {
      var r = results(list, false), todo = r.counts.create + r.counts.update;
      m.body.innerHTML = '<p>Nothing is saved yet. Check the changes, then press Import.</p>' + r.html;
      m.foot.innerHTML = '<button type="button" class="adm-btn" id="im-back">Back</button>' +
        '<button type="button" class="adm-btn primary" id="im-go"' + (todo ? '' : ' disabled') + '>' + (todo ? 'Import ' + n(todo) + ' product' + (todo > 1 ? 's' : '') : 'Nothing to import') + '</button>';
      m.foot.querySelector('#im-back').addEventListener('click', function () { step1(); });
      m.foot.querySelector('#im-go').addEventListener('click', function () {
        var want = {};
        list.forEach(function (x) { if (x.action === 'create' || x.action === 'update') { want[x.handle] = true; } });
        run(true, overwrite, data.list.filter(function (p) { return want[String(p.handle).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '')]; }));
      });
    }

    function finished(list, overwrite, error) {
      var r = results(list, true);
      m.body.innerHTML = (error ? '<div class="tm-err">Stopped: ' + esc(error) + ' The products listed below were saved.</div>' : '<p>Done. Your products are updated on the website.</p>') + r.html;
      m.foot.innerHTML = '<button type="button" class="adm-btn primary" data-close>Close</button>';
    }

    step1();
  }
})();
