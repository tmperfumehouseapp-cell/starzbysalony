/* Discounts > Offer pages: list (offer-pages.html) and one page (offer-pages.html?id=5, ?id=new).
   A page: name, address /pages/<address>, on/off, top part (HTML + CSS pasted by the owner), box sizes (each priced by a
   bundle deal), the collection with its perfumes, story circles (collections shown as filters). */
document.addEventListener('tm:ready', function () {
  'use strict';
  var api = window.api;
  var $ = function (id) { return document.getElementById(id); }, flashT = null;
  var P = new URLSearchParams(location.search);
  function mk(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
  function flash(msg, bad) {
    $('err').style.display = bad ? 'block' : 'none'; $('ok').style.display = bad ? 'none' : 'block';
    (bad ? $('err') : $('ok')).textContent = msg; window.scrollTo({ top: 0, behavior: 'smooth' });
    clearTimeout(flashT); if (!bad) { flashT = setTimeout(function () { $('ok').style.display = 'none'; }, 4000); }
  }
  function fail(e) { flash(e.message || 'Something went wrong.', true); }
  function dirty() { if (window.TMAdmin && window.TMAdmin.setDirty) { window.TMAdmin.setDirty(true); } }
  function rs(n) { return '₹' + Number(n).toLocaleString('en-IN'); }
  function opt(sel, v, t) { var o = mk('option', null, t); o.value = v; sel.appendChild(o); return o; }

  if (P.get('id')) { editView(P.get('id') === 'new' ? 0 : parseInt(P.get('id'), 10) || 0); } else { listView(); }

  // ================= list =================
  function listView() {
    var add = mk('a', 'adm-btn primary', '+ New offer page'); add.href = 'offer-pages.html?id=new'; $('headacts').appendChild(add);
    api.get('offerpages.list').then(function (d) {
      var app = $('app'); app.textContent = '';
      var c = mk('div', 'op-card op-list');
      c.appendChild(mk('p', 'op-help', 'Pages like "Build your gift box" for a festival, stock clearance or new arrivals. Customers pick their bottles and the cart gives the box price from Discounts > Bundle deals. Change them any time.'));
      if (!d.items.length) { c.appendChild(mk('p', 'adm-muted', 'No offer page yet. Press "+ New offer page".')); }
      d.items.forEach(function (it) {
        var a = mk('a', 'op-item'); a.href = 'offer-pages.html?id=' + it.id;
        var t = mk('div'); t.style.flex = '1'; t.style.minWidth = '0';
        t.appendChild(mk('b', null, it.title)); t.appendChild(mk('div', 'adm-muted', it.url + ' · ' + it.sizes + ' box size' + (it.sizes === 1 ? '' : 's')));
        a.appendChild(t); a.appendChild(mk('span', 'op-pill' + (it.on ? ' on' : ''), it.on ? 'Live' : 'Off'));
        var dup = mk('button', 'adm-btn sm', 'Duplicate'); dup.type = 'button'; dup.style.marginLeft = '8px';
        dup.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); location.href = 'offer-pages.html?id=new&from=' + it.id; });
        a.appendChild(dup);
        c.appendChild(a);
      });
      app.appendChild(c);
    }, fail);
  }

  // ================= one page =================
  function editView(id) {
    var from = id ? 0 : (parseInt(P.get('from'), 10) || 0);     // "Duplicate": open a copy of that page as a new one
    api.get('offerpages.get', { id: from || id }).then(function (r) {
      var D = r.page, M = r.meta, app = $('app'); app.textContent = '';
      if (from) { D.title = D.title + ' (copy)'; D.handle = (D.handle || 'offer') + '_copy'; D.on = false; }
      $('h1').textContent = id ? D.title : (from ? 'Duplicate offer page' : 'New offer page');
      if (from) { setTimeout(function () { flash('Copy opened. Change the name, page address and boxes, then press Save. It stays off until you switch it on.'); dirty(); }, 50); }
      var back = mk('a', null, '← All offer pages'); back.href = 'offer-pages.html'; back.style.display = 'inline-block'; back.style.marginBottom = '10px'; app.appendChild(back);

      // --- basics
      var c1 = mk('div', 'op-card'), g = mk('div', 'op-two');
      var w1 = mk('div'); w1.appendChild(mk('label', 'op-l', 'Name (for you)')); var title = mk('input', 'adm-inp'); title.id = 'op-title'; title.maxLength = 200; title.value = D.title; title.placeholder = 'Navratri combo'; w1.appendChild(title);
      var w2 = mk('div'); w2.appendChild(mk('label', 'op-l', 'Page address')); var ad = mk('div', 'op-addr'); ad.appendChild(mk('span', null, '/pages/')); var handle = mk('input'); handle.id = 'op-handle'; handle.value = D.handle; handle.placeholder = 'navratri_combo'; handle.setAttribute('aria-label', 'Page address'); ad.appendChild(handle); w2.appendChild(ad);
      g.appendChild(w1); g.appendChild(w2); c1.appendChild(g);
      var sw = mk('label', 'op-sw'), on = mk('input'); on.type = 'checkbox'; on.id = 'op-on'; on.checked = D.on; sw.appendChild(on); sw.appendChild(mk('span', null, 'Live: customers can open this page')); c1.appendChild(sw);
      var link = mk('p', 'op-help'); link.style.margin = '8px 0 0'; c1.appendChild(link);
      function showLink() { link.textContent = ''; if (!handle.value.trim()) { return; } var a = mk('a', null, 'Open /pages/' + handle.value.trim() + (on.checked ? '' : ' (preview, only you can see it)')); a.href = api.asset('/pages/' + handle.value.trim()); a.target = '_blank'; a.rel = 'noopener'; link.appendChild(a); }
      showLink();
      title.addEventListener('input', function () { dirty(); if (!id && !handle.dataset.touched) { handle.value = title.value.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, ''); showLink(); } });
      handle.addEventListener('input', function () { handle.dataset.touched = '1'; dirty(); showLink(); });
      on.addEventListener('change', function () { dirty(); showLink(); });
      app.appendChild(c1);

      // --- top part (paste code)
      var c2 = mk('div', 'op-card');
      c2.appendChild(mk('h2', null, 'Top of the page (paste your code)'));
      c2.appendChild(mk('p', 'op-help', 'HTML for the banner / heading at the top. Paste new code any time (festival, clearance, new arrivals). The box wheel, sizes, stories and perfume list come after it automatically.'));
      var hero = mk('textarea', 'op-code'); hero.id = 'op-hero'; hero.spellcheck = false; hero.value = D.hero_html; hero.setAttribute('aria-label', 'Top of the page HTML'); c2.appendChild(hero);
      var rst = mk('button', 'adm-btn sm', 'Use the default heading'); rst.type = 'button'; rst.style.marginTop = '8px';
      rst.addEventListener('click', function () { hero.value = '<div class="nvc-hero">\n  <div class="nvc-kick">Special Discount</div>\n  <h1>Build your gift box</h1>\n  <p id="nvc-heroSub">Pick your fragrances · one box · special price</p>\n</div>'; dirty(); });
      c2.appendChild(rst);
      c2.appendChild(mk('label', 'op-l', 'Extra style (CSS, optional)')).style.marginTop = '14px';
      var css = mk('textarea', 'op-code css'); css.id = 'op-css'; css.spellcheck = false; css.value = D.custom_css; css.placeholder = '.nvc-hero h1 { color: #8a1c2b; }'; css.setAttribute('aria-label', 'Extra style CSS'); c2.appendChild(css);
      [hero, css].forEach(function (t) { t.addEventListener('input', dirty); t.addEventListener('keydown', function (e) { if (e.key === 'Tab') { e.preventDefault(); var s = t.selectionStart; t.setRangeText('  ', s, t.selectionEnd, 'end'); } }); });
      app.appendChild(c2);

      // --- bundles on this page: every bundle deal that can be a box, grouped by bottle size; one tap adds / removes it
      var c3 = mk('div', 'op-card');
      c3.appendChild(mk('h2', null, 'Bundles on this page'));
      c3.appendChild(mk('p', 'op-help', 'Your bundle deals, by bottle size. Tap "Add" to put one on this page (the price comes from the deal). Make or change deals in Discounts > Bundle deals.'));
      var picked = (D.tiers || []).map(function (t) { return t.bundle_id; });
      var boxes = M.deals.filter(function (d) { return d.box; });
      var onBox = mk('div', 'op-on-list'), grp = mk('div');
      c3.appendChild(mk('div', 'op-l', 'On this page (customers see them in this order)'));
      c3.appendChild(onBox); c3.appendChild(grp);
      function dealById(id) { return M.deals.filter(function (d) { return d.id === id; })[0]; }
      function label(d) { return d.box.qty + ' × ' + d.box.size + ' · ' + rs(d.box.price) + (d.on ? '' : ' (deal is off)'); }
      function drawBoxes() {
        onBox.textContent = '';
        if (!picked.length) { onBox.appendChild(mk('p', 'adm-muted', 'Nothing added yet. Tap "Add" on a bundle below.')); }
        picked.forEach(function (id, i) {
          var d = dealById(id); if (!d || !d.box) { return; }
          var r = mk('div', 'op-pick');
          r.appendChild(mk('b', null, label(d)));
          r.appendChild(mk('span', 'adm-muted op-dn', d.name));
          var acts = mk('div', 'op-acts');
          var u = mk('button', 'op-mv', '↑'); u.type = 'button'; u.setAttribute('aria-label', 'Move up'); u.disabled = i === 0;
          var dn = mk('button', 'op-mv', '↓'); dn.type = 'button'; dn.setAttribute('aria-label', 'Move down'); dn.disabled = i === picked.length - 1;
          var x = mk('button', 'op-x', 'Remove'); x.type = 'button';
          u.addEventListener('click', function () { picked.splice(i - 1, 0, picked.splice(i, 1)[0]); drawBoxes(); dirty(); });
          dn.addEventListener('click', function () { picked.splice(i + 1, 0, picked.splice(i, 1)[0]); drawBoxes(); dirty(); });
          x.addEventListener('click', function () { picked.splice(i, 1); drawBoxes(); dirty(); });
          acts.appendChild(u); acts.appendChild(dn); acts.appendChild(x); r.appendChild(acts);
          onBox.appendChild(r);
        });
        grp.textContent = '';
        var sizes = {};
        boxes.forEach(function (d) { (sizes[d.box.size] = sizes[d.box.size] || []).push(d); });
        var keys = Object.keys(sizes).sort(function (a, b) { return parseInt(a, 10) - parseInt(b, 10); });
        if (!keys.length) { grp.appendChild(mk('p', 'op-note bad', 'No bundle deal can be a box yet. In Discounts > Bundle deals make one that applies automatically, with a fixed price, for one bottle size (like 6 × 20ml for ₹1,799).')); }
        keys.forEach(function (k) {
          var sec = mk('div', 'op-size'); sec.appendChild(mk('div', 'op-size-h', k));
          var row = mk('div', 'op-chips');
          sizes[k].sort(function (a, b) { return a.box.qty - b.box.qty; }).forEach(function (d) {
            var on = picked.indexOf(d.id) !== -1;
            var chip = mk('button', 'op-chip' + (on ? ' on' : '')); chip.type = 'button'; chip.setAttribute('aria-pressed', on ? 'true' : 'false');
            chip.appendChild(mk('b', null, d.box.qty + ' × ' + d.box.size)); chip.appendChild(mk('span', null, rs(d.box.price) + (d.on ? '' : ' · off')));
            chip.appendChild(mk('i', null, on ? 'Added ✓' : '+ Add'));
            chip.title = d.name;
            chip.addEventListener('click', function () { var j = picked.indexOf(d.id); if (j === -1) { picked.push(d.id); } else { picked.splice(j, 1); } drawBoxes(); dirty(); });
            row.appendChild(chip);
          });
          sec.appendChild(row); grp.appendChild(sec);
        });
      }
      drawBoxes();
      app.appendChild(c3);

      // --- perfumes + stories
      var c4 = mk('div', 'op-card');
      c4.appendChild(mk('h2', null, 'Perfumes in this offer'));
      c4.appendChild(mk('p', 'op-help', 'The collection with every perfume customers can pick (e.g. a "Navratri offer" or "Clearance stock" collection). Only perfumes with a bottle of the box size show.'));
      var col = mk('select', 'adm-inp'); col.id = 'op-col'; opt(col, '', 'Choose a collection');
      M.collections.forEach(function (x) { opt(col, x.id, x.title + ' (' + x.count + ')'); });
      col.value = D.collection_id ? String(D.collection_id) : ''; col.addEventListener('change', dirty);
      c4.appendChild(col);
      app.appendChild(c4);

      var c5 = mk('div', 'op-card');
      c5.appendChild(mk('h2', null, 'Story circles'));
      c5.appendChild(mk('p', 'op-help', 'Round filters at the top of the list ("All" comes first by itself). Each one shows the perfumes of its collection that are in this offer.'));
      // one place for every page: the circles of Online Store > Menu circles (same names, pictures and collections), or this page's own list
      var src = D.stories_source === 'own' ? 'own' : 'menu';
      var srcBox = mk('div', 'op-src');
      [['menu', 'Same as Menu circles (recommended)', 'Uses the circles from Online Store > Menu circles: change them there once and the menu, collection page and every offer page follow.'],
       ['own', 'Different circles for this page', 'Pick collections, names and pictures only for this page.']].forEach(function (o) {
        var l = mk('label', 'op-srcopt'), r = mk('input'); r.type = 'radio'; r.name = 'op-src'; r.value = o[0]; r.checked = src === o[0];
        var t = mk('span'); t.appendChild(mk('b', null, o[1])); t.appendChild(mk('small', null, o[2]));
        l.appendChild(r); l.appendChild(t); srcBox.appendChild(l);
        r.addEventListener('change', function () { src = o[0]; showSrc(); dirty(); });
      });
      c5.appendChild(srcBox);
      var menuBox = mk('div', 'op-menuc'); c5.appendChild(menuBox);
      var sbox = mk('div', 'op-stories'); c5.appendChild(sbox);
      var addS = mk('button', 'adm-btn', '+ Add story'); addS.type = 'button'; addS.style.marginTop = '10px'; c5.appendChild(addS);
      var stories = (D.stories || []).map(function (s) { return { collection_id: s.collection_id, label: s.label || '', img: s.img || '' }; });
      function drawStories() {
        sbox.textContent = '';
        stories.forEach(function (s, i) {
          var r = mk('div', 'op-srow');
          var pic = s.img ? mk('img') : mk('span', 'op-ph'); if (s.img) { pic.src = api.asset(s.img); pic.alt = ''; } r.appendChild(pic);
          var cs = mk('select', 'adm-inp op-hm'); opt(cs, '', 'Choose a collection'); M.collections.forEach(function (x) { opt(cs, x.id, x.title + ' (' + x.count + ')'); }); cs.value = s.collection_id ? String(s.collection_id) : ''; cs.setAttribute('aria-label', 'Story collection');
          var lb = mk('input', 'adm-inp op-hm'); lb.placeholder = 'Name (optional)'; lb.maxLength = 40; lb.value = s.label; lb.setAttribute('aria-label', 'Story name');
          var up = mk('label', 'adm-btn sm op-hm', s.img ? 'Change picture' : 'Picture (optional)'); var f = mk('input'); f.type = 'file'; f.accept = 'image/*'; f.hidden = true; up.appendChild(f);
          var acts = mk('div', 'op-acts');
          var u = mk('button', 'op-mv', '↑'); u.type = 'button'; u.setAttribute('aria-label', 'Move up'); u.disabled = i === 0;
          var dn = mk('button', 'op-mv', '↓'); dn.type = 'button'; dn.setAttribute('aria-label', 'Move down'); dn.disabled = i === stories.length - 1;
          var x = mk('button', 'op-x', 'Remove'); x.type = 'button';
          cs.addEventListener('change', function () { s.collection_id = parseInt(cs.value, 10) || 0; dirty(); });
          lb.addEventListener('input', function () { s.label = lb.value; dirty(); });
          f.addEventListener('change', function () {
            var file = f.files && f.files[0]; if (!file) { return; }
            up.firstChild.textContent = 'Uploading...';
            api.upload('custom.upload', {}, file).then(function (res) { s.img = res.url; drawStories(); dirty(); }, function (e) { fail(e); drawStories(); });
          });
          u.addEventListener('click', function () { stories.splice(i - 1, 0, stories.splice(i, 1)[0]); drawStories(); dirty(); });
          dn.addEventListener('click', function () { stories.splice(i + 1, 0, stories.splice(i, 1)[0]); drawStories(); dirty(); });
          x.addEventListener('click', function () { stories.splice(i, 1); drawStories(); dirty(); });
          acts.appendChild(u); acts.appendChild(dn); acts.appendChild(x);
          [cs, lb, up, acts].forEach(function (n) { r.appendChild(n); });
          sbox.appendChild(r);
        });
        addS.disabled = stories.length >= 30;
      }
      addS.addEventListener('click', function () { stories.push({ collection_id: 0, label: '', img: '' }); drawStories(); dirty(); });
      var menuLoaded = false;
      function showSrc() {
        var own = src === 'own';
        sbox.style.display = own ? '' : 'none'; addS.style.display = own ? '' : 'none'; menuBox.style.display = own ? 'none' : '';
        if (own || menuLoaded) { return; }
        menuLoaded = true; menuBox.textContent = 'Loading menu circles…';
        api.get('menu.get').then(function (m) {
          menuBox.textContent = '';
          var row = mk('div', 'op-mcrow');
          (m.circles || []).forEach(function (c) {
            var it = mk('div', 'op-mc'); var im = c.img ? mk('img') : mk('span', 'op-ph'); if (c.img) { im.src = api.asset(c.img); im.alt = ''; im.loading = 'lazy'; }
            it.appendChild(im); it.appendChild(mk('span', null, c.label)); row.appendChild(it);
          });
          menuBox.appendChild(row);
          var a = mk('a', null, 'Edit menu circles →'); a.href = '../online-store/menu-circles.html'; a.className = 'op-mclink'; menuBox.appendChild(a);
          menuBox.appendChild(mk('p', 'op-help', 'Circles whose collection has none of this offer\'s perfumes are left out on this page.'));
        }, function () { menuBox.textContent = 'Could not load the menu circles.'; });
      }
      showSrc();
      drawStories();
      app.appendChild(c5);

      // --- actions
      var acts = $('headacts'); acts.textContent = '';
      if (id) {
        var del = mk('button', 'adm-btn', 'Delete'); del.type = 'button'; del.style.marginRight = '8px';
        del.addEventListener('click', function () {
          if (!confirm('Delete the offer page "' + D.title + '"? Its address will stop working.')) { return; }
          api.post('offerpages.delete', { id: id }).then(function () { if (window.TMAdmin && window.TMAdmin.setDirty) { window.TMAdmin.setDirty(false); } location.href = 'offer-pages.html'; }, fail);
        });
        acts.appendChild(del);
      }
      var save = mk('button', 'adm-btn primary', 'Save'); save.type = 'button'; save.id = 'op-save'; acts.appendChild(save);
      save.addEventListener('click', function () {
        save.disabled = true;
        api.post('offerpages.save', {
          id: id, title: title.value, handle: handle.value, on: on.checked, hero_html: hero.value, custom_css: css.value,
          tiers: picked.map(function (id) { return { bundle_id: id }; }), collection_id: parseInt(col.value, 10) || 0, stories: stories.filter(function (s) { return s.collection_id; }), stories_source: src
        }).then(function (res) {
          if (window.TMAdmin && window.TMAdmin.setDirty) { window.TMAdmin.setDirty(false); }
          if (!id) { location.href = 'offer-pages.html?id=' + res.page.id + '&saved=1'; return; }
          save.disabled = false; $('h1').textContent = res.page.title; flash('Saved. ' + (res.page.on ? 'The page is live.' : 'The page is switched off (only you can preview it).'));
        }, function (e) { save.disabled = false; fail(e); });
      });
      if (P.get('saved')) { flash('Saved.'); }
    }, fail);
  }
});
