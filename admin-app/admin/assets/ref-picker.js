/* TM Perfume House admin: editor for "linked item" fields (Shopify-style references).
   window.TMRef.control(field, onChange) -> element
     field = { kind: 'file' | 'object' | 'product', multi: bool, value: [ids], refs: [{gid, name, thumb, url, mime}], otype: 'perfume_note' }
     onChange(newIds, newRefs) is called after every change.
   Files: upload a picture / voice note / video / PDF (custom.upload). Entries and products: search and pick (custom.pick). */
(function () {
  'use strict';
  var api = window.api;

  function mk(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
  function isAudio(r) { return /^audio\//.test(r.mime || '') || /\.(mp3|m4a|aac|wav|ogg)$/i.test(r.url || r.name || ''); }
  function isVideo(r) { return /^video\//.test(r.mime || '') || /\.(mp4|webm|mov)$/i.test(r.url || r.name || ''); }

  // ---------- search dialog (one for the page) ----------
  var dlg = null, dlgState = null;
  function dialog() {
    if (dlg) { return dlg; }
    dlg = mk('dialog', 'rp-dlg');
    dlg.innerHTML = '<form method="dialog" class="rp-dlg-in"><div class="rp-dlg-h"><b class="rp-dlg-t"></b><button class="rp-x" value="cancel" aria-label="Close">×</button></div>' +
      '<input class="adm-inp rp-q" type="search" placeholder="Search by name" autocomplete="off" aria-label="Search">' +
      '<div class="rp-list" role="listbox"></div><div class="rp-dlg-f"><span class="adm-muted rp-n"></span><button class="adm-btn primary rp-done" value="done">Done</button></div></form>';
    document.body.appendChild(dlg);
    var t = null;
    dlg.querySelector('.rp-q').addEventListener('input', function () { clearTimeout(t); t = setTimeout(search, 250); });
    dlg.addEventListener('close', function () { if (dlgState) { dlgState.done(); dlgState = null; } });
    return dlg;
  }
  function search() {
    var d = dialog(), s = dlgState; if (!s) { return; }
    var box = d.querySelector('.rp-list'); box.textContent = ''; box.appendChild(mk('div', 'adm-muted rp-wait', 'Searching...'));
    var q = { kind: s.kind === 'product' ? 'product' : 'object', q: d.querySelector('.rp-q').value.trim() };
    if (s.kind !== 'product' && s.otype) { q.type = s.otype; }
    api.get('custom.pick', q).then(function (r) {
      if (s !== dlgState) { return; }
      box.textContent = '';
      if (!r.items.length) { box.appendChild(mk('div', 'adm-muted rp-wait', 'Nothing found.')); return; }
      r.items.forEach(function (it) {
        var on = s.ids.indexOf(it.gid) !== -1;
        var b = mk('button', 'rp-item' + (on ? ' on' : '')); b.type = 'button'; b.setAttribute('aria-pressed', on ? 'true' : 'false');
        if (it.thumb) { var im = mk('img'); im.src = api.asset(it.thumb); im.alt = ''; im.loading = 'lazy'; b.appendChild(im); } else { b.appendChild(mk('span', 'rp-ph', (it.name || '?').charAt(0).toUpperCase())); }
        b.appendChild(mk('span', 'rp-nm', it.name));
        if (!s.otype && it.type) { b.appendChild(mk('small', 'adm-muted', it.type)); }
        b.addEventListener('click', function () {
          var i = s.ids.indexOf(it.gid);
          if (i !== -1) { s.ids.splice(i, 1); s.refs.splice(i, 1); }
          else {
            if (!s.multi) { s.ids.length = 0; s.refs.length = 0; }
            s.ids.push(it.gid); s.refs.push({ gid: it.gid, name: it.name, thumb: it.thumb, kind: s.kind, type: it.type });
          }
          if (!s.multi) { dialog().close('done'); return; }
          search(); count();
        });
        box.appendChild(b);
      });
    }, function (e) { box.textContent = ''; box.appendChild(mk('div', 'adm-flash error', e.message)); });
  }
  function count() { var s = dlgState; if (s) { dialog().querySelector('.rp-n').textContent = s.ids.length + ' chosen'; } }
  function openPicker(f, done) {
    var d = dialog();
    var s = { kind: f.kind, otype: f.otype || '', multi: !!f.multi, ids: f.value.slice(), refs: f.refs.slice() };
    s.done = function () { done(s.ids, s.refs); };
    dlgState = s;
    d.querySelector('.rp-dlg-t').textContent = f.kind === 'product' ? 'Choose products' : 'Choose ' + (f.otypeName || f.otype || 'entries').replace(/[_-]+/g, ' ');
    d.querySelector('.rp-q').value = '';
    count(); d.showModal(); search();
    d.querySelector('.rp-q').focus();
  }

  // ---------- the field ----------
  function control(f, onChange) {
    f.value = Array.isArray(f.value) ? f.value.slice() : (f.value ? [f.value] : []);
    f.refs = (f.refs || []).slice();
    var box = mk('div', 'rp');
    function changed() { onChange(f.value.slice(), f.refs.slice()); draw(); }
    function draw() {
      box.textContent = '';
      var list = mk('div', 'rp-chips');
      f.refs.forEach(function (r, i) {
        var c = mk('div', 'rp-chip' + (f.kind === 'file' ? ' file' : ''));
        if (f.kind === 'file' && isAudio(r) && r.url) {
          var au = mk('audio'); au.controls = true; au.preload = 'none'; au.src = api.asset(r.url); c.appendChild(au);
        } else if (f.kind === 'file' && isVideo(r) && r.url) {
          var v = mk('video'); v.controls = true; v.preload = 'none'; v.src = api.asset(r.url); v.className = 'rp-vid'; c.appendChild(v);
        } else if (r.thumb) {
          var im = mk('img'); im.src = api.asset(r.thumb); im.alt = ''; im.loading = 'lazy'; c.appendChild(im);
        }
        c.appendChild(mk('span', 'rp-nm', r.name || r.gid));
        var x = mk('button', 'rp-rm', '×'); x.type = 'button'; x.setAttribute('aria-label', 'Remove ' + (r.name || 'item'));
        x.addEventListener('click', function () { f.value.splice(i, 1); f.refs.splice(i, 1); changed(); });
        c.appendChild(x); list.appendChild(c);
      });
      if (!f.refs.length) { list.appendChild(mk('span', 'adm-muted rp-empty', 'Nothing linked')); }
      box.appendChild(list);
      if (f.multi || !f.refs.length || f.kind !== 'file') {
        var row = mk('div', 'rp-acts');
        if (f.kind === 'file') {
          var lab = mk('label', 'adm-btn sm rp-up'); lab.textContent = f.refs.length && !f.multi ? 'Replace file' : 'Upload file';
          var inp = mk('input'); inp.type = 'file'; inp.accept = 'image/*,audio/*,video/mp4,video/webm,application/pdf'; inp.hidden = true;
          inp.addEventListener('change', function () {
            var file = inp.files && inp.files[0]; if (!file) { return; }
            lab.classList.add('busy'); lab.firstChild.textContent = 'Uploading...';
            api.upload('custom.upload', {}, file).then(function (r) {
              if (!f.multi) { f.value.length = 0; f.refs.length = 0; }
              f.value.push(r.gid); f.refs.push(r); changed();
            }, function (e) { lab.classList.remove('busy'); draw(); (window.TMAdmin && window.TMAdmin.toast ? window.TMAdmin.toast : alert)(e.message); });
          });
          lab.appendChild(inp); row.appendChild(lab);
        } else {
          var b = mk('button', 'adm-btn sm', f.refs.length ? (f.multi ? '+ Add more' : 'Change') : (f.multi ? '+ Add' : 'Choose')); b.type = 'button';
          b.addEventListener('click', function () { openPicker(f, function (ids, refs) { f.value = ids; f.refs = refs; changed(); }); });
          row.appendChild(b);
        }
        box.appendChild(row);
      }
    }
    draw();
    return box;
  }

  window.TMRef = { control: control };
})();
