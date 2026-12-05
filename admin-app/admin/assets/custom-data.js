/* Settings > Custom data.
   Views (by address):  custom-data.html                 types + product fields + "Copy from Shopify"
                        custom-data.html?type=perfume_note   entries of a type
                        custom-data.html?entry=12           one entry (edit)   ?type=x&entry=new   add an entry */
document.addEventListener('tm:ready', function () {
  'use strict';
  var api = window.api;
  var $ = function (id) { return document.getElementById(id); }, flashT = null;
  var P = new URLSearchParams(location.search);
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function mk(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
  function flash(msg, bad) {
    $('err').style.display = bad ? 'block' : 'none'; $('ok').style.display = bad ? 'none' : 'block';
    (bad ? $('err') : $('ok')).textContent = msg;
    clearTimeout(flashT); if (!bad) { flashT = setTimeout(function () { $('ok').style.display = 'none'; }, 4000); }
  }
  function fail(e) { flash(e.message || 'Something went wrong.', true); }
  function thumb(src, name) {
    if (src) { var i = mk('img'); i.src = api.asset(src); i.alt = ''; i.loading = 'lazy'; return i; }
    return mk('span', 'cd-ph', (name || '?').charAt(0).toUpperCase());
  }
  function go(q) { location.href = 'custom-data.html' + (q ? '?' + q : ''); }

  if (P.get('entry')) { entryView(); } else if (P.get('type')) { typeView(); } else { homeView(); }

  // ================= home: types, product fields, copy from Shopify =================
  function homeView() {
    api.get('custom.overview').then(function (d) {
      var app = $('app'); app.textContent = '';
      if (d.shopify) { app.appendChild(syncCard(d.sync)); }

      var c = mk('div', 'cd-card');
      c.appendChild(mk('h2', null, 'Metaobjects'));
      c.appendChild(mk('p', 'adm-muted', 'Your own data types, like perfume notes. Products link to these entries (Products → open a product → Metafields).'));
      var rows = mk('div', 'cd-rows');
      if (!d.types.length) { rows.appendChild(mk('p', 'adm-muted', 'No metaobjects yet. Press "Copy custom data from Shopify" above to bring them in.')); }
      d.types.forEach(function (t) {
        var a = mk('a', 'cd-row'); a.href = 'custom-data.html?type=' + encodeURIComponent(t.type);
        a.appendChild(mk('span', 'cd-ph', (t.name || '?').charAt(0).toUpperCase()));
        var n = mk('span', 'cd-nm'); n.appendChild(mk('b', null, t.name)); n.appendChild(mk('code', null, t.type)); a.appendChild(n);
        a.appendChild(mk('span', 'cd-n', t.entries + (t.entries === 1 ? ' entry' : ' entries')));
        rows.appendChild(a);
      });
      c.appendChild(rows); app.appendChild(c);

      var f = mk('div', 'cd-card');
      f.appendChild(mk('h2', null, 'Product metafields'));
      f.appendChild(mk('p', 'adm-muted', 'Every custom field your products have, and how many products fill it. Edit them on each product.'));
      var w = mk('div', 'cd-wrap'), tb = mk('table', 'cd-table');
      tb.innerHTML = '<thead><tr><th>Field</th><th class="cd-hide">Type</th><th>Products</th></tr></thead>';
      var body = mk('tbody');
      d.fields.forEach(function (x) {
        var tr = mk('tr');
        tr.innerHTML = '<td><b>' + esc(x.name) + '</b><br><span class="cd-code">' + esc(x.key) + '</span></td><td class="cd-hide cd-code">' + esc(x.type) + '</td><td>' + x.products + '</td>';
        body.appendChild(tr);
      });
      if (!d.fields.length) { body.innerHTML = '<tr><td colspan="3" class="adm-muted">No product fields yet.</td></tr>'; }
      tb.appendChild(body); w.appendChild(tb); f.appendChild(w); app.appendChild(f);
    }, fail);
  }

  function syncCard(s) {
    var c = mk('div', 'cd-card');
    c.appendChild(mk('h2', null, 'Copy from Shopify'));
    c.appendChild(mk('p', 'adm-muted', 'Brings every metaobject (perfume notes ...), every product metafield and the files they use (pictures, voice notes) from Shopify. ' +
      'Products, prices, stock, collections and orders are NOT changed. Custom fields you changed here are replaced by Shopify\'s values.'));
    var row = mk('div', 'cd-sync');
    var b = mk('button', 'adm-btn primary', 'Copy custom data from Shopify'); b.type = 'button';
    var now = mk('span', 'cd-now adm-muted');
    var log = mk('pre', 'cd-log'); log.hidden = true;
    row.appendChild(b); row.appendChild(now); c.appendChild(row); c.appendChild(log);
    var running = false;
    function show(r) {
      now.textContent = r.finished ? (r.mode === 'custom' ? 'Finished.' : '') : (r.label + (r.detail ? ': ' + r.detail : ''));
      if (r.log && r.log.length) { log.hidden = false; log.textContent = r.log.slice(-12).join('\n'); log.scrollTop = log.scrollHeight; }
    }
    function step() {
      api.post('import.run', {}).then(function (r) {
        show(r);
        if (r.error) { running = false; b.disabled = false; flash(r.error, true); return; }
        if (r.finished) { running = false; b.disabled = false; flash('Custom data copied from Shopify.'); setTimeout(function () { location.reload(); }, 1200); return; }
        setTimeout(step, r.busy ? 2500 : 300);
      }, function (e) { running = false; b.disabled = false; fail(e); });
    }
    var cont = s && s.mode === 'custom' && !s.finished;      // a copy was running: show it and let the owner continue
    b.addEventListener('click', function () {
      if (running) { return; }
      if (cont) { running = true; b.disabled = true; step(); return; }
      if (!confirm('Copy all custom data from Shopify now? Custom fields you changed here will be replaced with Shopify\'s values. Products, prices and orders are not changed.')) { return; }
      running = true; b.disabled = true; now.textContent = 'Starting…';
      api.post('custom.sync_start', {}).then(function (r) { show(r); step(); }, function (e) { running = false; b.disabled = false; fail(e); });
    });
    if (cont) { show(s); b.textContent = 'Continue copying'; } else if (s && s.mode === 'custom' && s.log) { show(s); }
    return c;
  }

  // ================= entries of one type =================
  function typeView() {
    var type = P.get('type'), page = 1, q = '';
    var app = $('app'); app.textContent = '';
    var back = mk('a', 'cd-back', '← Custom data'); back.href = 'custom-data.html'; app.appendChild(back);
    var c = mk('div', 'cd-card'); app.appendChild(c);
    var tools = mk('div', 'cd-tools');
    var s = mk('input', 'adm-inp'); s.type = 'search'; s.placeholder = 'Search entries'; s.setAttribute('aria-label', 'Search entries');
    var add = mk('a', 'adm-btn primary', '+ Add entry'); add.href = 'custom-data.html?type=' + encodeURIComponent(type) + '&entry=new';
    tools.appendChild(s); tools.appendChild(add); c.appendChild(tools);
    if (type === 'perfume_note') { app.insertBefore(notePhotos(function () { load(); }), c); }
    var rows = mk('div', 'cd-rows'), pages = mk('div', 'cd-pages'); c.appendChild(rows); c.appendChild(pages);
    var t = null; s.addEventListener('input', function () { clearTimeout(t); t = setTimeout(function () { q = s.value.trim(); page = 1; load(); }, 250); });
    function load() {
      api.get('custom.entries', { type: type, q: q, page: page }).then(function (d) {
        $('h1').textContent = d.name; document.title = d.name + ' - Starz Admin';
        rows.textContent = '';
        if (!d.items.length) { rows.appendChild(mk('p', 'adm-muted', q ? 'No entry matches.' : 'No entries yet.')); }
        d.items.forEach(function (it) {
          var a = mk('a', 'cd-row'); a.href = 'custom-data.html?entry=' + it.id;
          a.appendChild(thumb(it.thumb, it.name));
          var n = mk('span', 'cd-nm'); n.appendChild(mk('b', null, it.name)); n.appendChild(mk('code', null, it.handle)); a.appendChild(n);
          rows.appendChild(a);
        });
        pages.textContent = '';
        if (d.pages > 1) {
          var pv = mk('button', 'adm-btn sm', '‹ Previous'); pv.type = 'button'; pv.disabled = d.page <= 1; pv.onclick = function () { page--; load(); };
          var nx = mk('button', 'adm-btn sm', 'Next ›'); nx.type = 'button'; nx.disabled = d.page >= d.pages; nx.onclick = function () { page++; load(); };
          pages.appendChild(pv); pages.appendChild(mk('span', 'adm-muted', 'Page ' + d.page + ' of ' + d.pages + ' · ' + d.total + ' entries')); pages.appendChild(nx);
        }
      }, fail);
    }
    load();
  }

  // ================= notes library: many note pictures at once (file name = note name) =================
  function notePhotos(done) {
    var c = mk('div', 'cd-card cd-np');
    c.appendChild(mk('h2', null, 'Upload note pictures'));
    c.appendChild(mk('p', 'adm-muted', 'Choose many pictures at once. The file name is the note name: lavender.jpg = Lavender, pink-pepper.png = Pink Pepper. ' +
      'A note that is already here gets the new picture; a new name becomes a new note. Products show the picture by the note name (also in the product import: Top / Middle / Base Notes).'));
    var stat = mk('p', 'cd-np-stat adm-muted', '');
    var lab = mk('label', 'adm-btn primary cd-np-btn', 'Choose pictures');
    var inp = mk('input'); inp.type = 'file'; inp.multiple = true; inp.accept = 'image/jpeg,image/png,image/webp,image/gif'; inp.hidden = true;
    lab.appendChild(inp);
    var bar = mk('div', 'tm-progress cd-np-bar'); bar.appendChild(mk('i')); bar.hidden = true;
    var res = mk('ul', 'cd-np-res');
    c.appendChild(lab); c.appendChild(stat); c.appendChild(bar); c.appendChild(res);
    function counts(n) { if (n) { stat.textContent = n.all + ' notes · ' + n.no_photo + ' still without a picture'; } }
    api.get('custom.note_counts').then(counts, function () {});
    var WORD = { 'new': 'new note', added: 'picture added', replaced: 'picture changed' };
    inp.addEventListener('change', function () {
      var files = Array.prototype.slice.call(inp.files || []); inp.value = '';
      if (!files.length) { return; }
      res.textContent = ''; bar.hidden = false; lab.classList.add('disabled');
      var ok = 0, i = 0;
      (function next() {
        bar.firstChild.style.width = Math.round(i / files.length * 100) + '%';
        if (i >= files.length) {
          bar.hidden = true; lab.classList.remove('disabled');
          flash(ok + ' of ' + files.length + ' pictures saved.', ok < files.length);
          done(); return;
        }
        var f = files[i++];
        api.upload('custom.note_photo', {}, f).then(function (r) {
          ok++; counts(r.counts);
          var li = mk('li'); li.appendChild(thumb(r.thumb, r.name)); li.appendChild(mk('b', null, r.name)); li.appendChild(mk('span', 'adm-muted', WORD[r.action] || r.action));
          res.appendChild(li); next();
        }, function (e) {
          var li = mk('li', 'bad'); li.appendChild(mk('span', 'cd-ph', '!')); li.appendChild(mk('b', null, f.name)); li.appendChild(mk('span', null, e.message || 'not saved'));
          res.appendChild(li); next();
        });
      })();
    });
    return c;
  }

  // ================= one entry =================
  function entryView() {
    var id = P.get('entry') === 'new' ? 0 : parseInt(P.get('entry'), 10) || 0;
    api.get('custom.entry', id ? { id: id } : { type: P.get('type') || '' }).then(function (E) {
      var app = $('app'); app.textContent = '';
      var back = mk('a', 'cd-back', '← ' + E.type_name); back.href = 'custom-data.html?type=' + encodeURIComponent(E.type); app.appendChild(back);
      $('h1').textContent = id ? E.name : 'New ' + E.type_name;
      document.title = $('h1').textContent + ' - Starz Admin';
      var vals = {}, changed = {};
      E.fields.forEach(function (f) { vals[f.key] = f.value; });

      var c = mk('div', 'cd-card'); app.appendChild(c);
      E.fields.forEach(function (f) {
        var row = mk('div', 'cd-f');
        var l = mk('div', 'l'); l.appendChild(mk('b', null, f.name)); l.appendChild(mk('span', 'cd-code', f.key + ' · ' + f.type));
        var v = mk('div', 'v');
        v.appendChild(control(f, function (val) { vals[f.key] = val; changed[f.key] = true; window.TMAdmin.setDirty && window.TMAdmin.setDirty(true); }));
        row.appendChild(l); row.appendChild(v); c.appendChild(row);
      });
      if (id) {
        var u = mk('p', 'cd-used adm-muted', E.used_by ? 'Used by ' + E.used_by + ' product' + (E.used_by === 1 ? '' : 's') + '.' : 'No product uses this entry yet.');
        c.appendChild(u);
      }

      var acts = $('headacts'); acts.textContent = '';
      if (id) {
        var del = mk('button', 'adm-btn', 'Delete'); del.type = 'button'; del.style.marginRight = '8px';
        del.onclick = function () {
          if (!confirm('Delete "' + E.name + '"? This cannot be undone.')) { return; }
          api.post('custom.delete', { id: id }).then(function () { go('type=' + encodeURIComponent(E.type)); }, fail);
        };
        acts.appendChild(del);
      }
      var save = mk('button', 'adm-btn primary', 'Save'); save.type = 'button';
      save.onclick = function () {
        var send = {};
        Object.keys(id ? changed : vals).forEach(function (k) { send[k] = vals[k]; });
        if (!Object.keys(send).length) { flash('Nothing changed.'); return; }
        save.disabled = true;
        api.post('custom.save', { id: id, type: E.type, values: send }).then(function (r) {
          window.TMAdmin.setDirty && window.TMAdmin.setDirty(false);
          if (!id) { go('entry=' + r.id); return; }
          save.disabled = false; changed = {}; flash('Saved.'); $('h1').textContent = r.name;
        }, function (e) { save.disabled = false; fail(e); });
      };
      acts.appendChild(save);
    }, fail);
  }

  /** The input for one field, by its kind. */
  function control(f, set) {
    var c;
    if (f.kind === 'file' || f.kind === 'object' || f.kind === 'product') {
      var ff = { kind: f.kind, multi: f.multi, value: f.value, refs: f.refs || [], otype: '' };
      (ff.refs || []).some(function (r) { if (r.type) { ff.otype = r.type; return true; } return false; });
      return window.TMRef.control(ff, function (ids) { set(ids); });
    }
    if (f.kind === 'bool') {
      c = mk('select', 'adm-inp');
      [['true', 'Yes'], ['false', 'No']].forEach(function (o) { var e = mk('option', null, o[1]); e.value = o[0]; c.appendChild(e); });
      c.value = f.value ? 'true' : 'false';
      c.addEventListener('change', function () { set(c.value === 'true'); });
      return c;
    }
    if (f.kind === 'list') {
      var list = f.value.slice();
      c = mk('div', 'cd-chips');
      var inp = mk('input'); inp.placeholder = 'Type and press Enter'; inp.maxLength = 255; inp.setAttribute('aria-label', f.name);
      var draw = function () {
        Array.prototype.slice.call(c.querySelectorAll('.adm-chip')).forEach(function (n) { n.remove(); });
        list.forEach(function (t, i) {
          var chip = mk('span', 'adm-chip', t), x = mk('b', null, '×'); x.setAttribute('role', 'button'); x.setAttribute('aria-label', 'Remove ' + t);
          x.addEventListener('click', function () { list.splice(i, 1); draw(); set(list.slice()); });
          chip.appendChild(x); c.insertBefore(chip, inp);
        });
      };
      var addT = function () { inp.value.split(/[,\n]/).forEach(function (t) { t = t.trim(); if (t && list.indexOf(t) === -1) { list.push(t); } }); inp.value = ''; draw(); set(list.slice()); };
      inp.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ',') { e.preventDefault(); addT(); } });
      inp.addEventListener('blur', function () { if (inp.value.trim()) { addT(); } });
      c.appendChild(inp); draw();
      return c;
    }
    if (f.kind === 'textarea' || f.kind === 'json') {
      c = mk('textarea', 'adm-inp' + (f.kind === 'json' ? ' js' : '')); c.value = f.value; c.rows = 4;
    } else {
      c = mk('input', 'adm-inp'); c.value = f.value; c.autocomplete = 'off';
      if (f.kind === 'number') { c.inputMode = 'decimal'; }
      if (f.type === 'color') { c.placeholder = '#1a2b3c'; } else if (f.type === 'url') { c.placeholder = 'https://'; } else if (f.type === 'date') { c.placeholder = 'YYYY-MM-DD'; }
    }
    c.setAttribute('aria-label', f.name);
    c.addEventListener('input', function () { set(c.value); });
    return c;
  }
});
