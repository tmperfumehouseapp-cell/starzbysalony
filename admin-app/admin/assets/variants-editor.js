/* Variants box of the product page, like Shopify: options (Size, Pack ...) with values, one variant per combination,
   price / compare-at / SKU / stock / picture per variant. Adding a value adds its variants, removing one removes them.
   window.TMVariants.mount(box, {optionList, variants}, {images: fn() -> [{id, thumb}], asset: fn(url), onChange: fn})
   .payload() -> null when nothing changed, else {options:[{name, values}], variants:[{id, options, price, compareAt, sku, stock, imageId}]}
   .load(data) after a save. */
(function () {
  'use strict';
  var MAX = 250, SEP = '\u0001';

  function mk(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
  function clean(s) { return String(s == null ? '' : s).replace(/\s+/g, ' ').trim(); }
  function num(s) { return String(s == null ? '' : s).replace(/[₹,\s]/g, ''); }
  // "10 ml" -> 10, "100ML" -> 100, anything else -> null
  function ml(v) { var m = /(\d+(?:\.\d+)?)\s*ml\b/i.exec(String(v)); return m ? +m[1] : null; }

  function mount(box, data, cfg) {
    var st = { opts: [], rows: [], skipped: {}, open: {}, orig: '', nextId: 1 };

    function load(d) {
      st.opts = (d.optionList || []).map(function (o) { return { id: st.nextId++, name: o.name, values: o.values.slice() }; });
      st.rows = (d.variants || []).map(function (v) {
        var vals = {};
        st.opts.forEach(function (o, i) { if (v.options[i] != null) { vals[o.id] = v.options[i]; } });
        return { id: v.id, vals: vals, price: v.price == null ? '' : String(v.price), compareAt: v.compareAt == null ? '' : String(v.compareAt), sku: v.sku || '', stock: v.stock == null ? '' : String(v.stock), imageId: v.imageId == null ? null : v.imageId, channel: v.channel === 'admin' ? 'admin' : 'all' };
      });
      st.skipped = {};
      sortSizes();
      st.orig = JSON.stringify(build());
      draw();
    }

    /* the Size option: the first one whose values are like "50 ml" */
    function sizeOpt() { return st.opts.filter(function (o) { return o.values.length && o.values.every(function (v) { return ml(v) !== null; }); })[0] || null; }
    /* small to big: 10 ml, 20 ml, 50 ml, 100 ml; the variant rows follow the value order of every option */
    function sortSizes() {
      var so = sizeOpt();
      if (so) { so.values.sort(function (a, b) { return ml(a) - ml(b); }); }
      var pos = function (r) { return st.opts.map(function (o) { return o.values.indexOf(r.vals[o.id]); }); };
      st.rows.sort(function (a, b) {
        var x = pos(a), y = pos(b);
        for (var i = 0; i < x.length; i++) { if (x[i] !== y[i]) { return x[i] - y[i]; } }
        return 0;
      });
    }
    /* with 2+ options the rows are grouped by Size (or the first option): one line per size, opens to show its variants */
    function groupOpt() { return st.opts.length > 1 ? (sizeOpt() || st.opts[0]) : null; }

    function key(row) { return st.opts.map(function (o) { return row.vals[o.id]; }).join(SEP); }
    function combos() {
      var out = [[]];
      st.opts.forEach(function (o) {
        var next = [];
        out.forEach(function (c) { o.values.forEach(function (v) { next.push(c.concat([v])); }); });
        out = next;
      });
      return out;
    }
    function countCombos(opts) { return opts.reduce(function (n, o) { return n * Math.max(1, o.values.length); }, 1); }

    /* after options or values change: keep matching variants, add new combinations, drop ones whose value is gone */
    function regen() {
      st.rows.forEach(function (r) {
        st.opts.forEach(function (o) { if (r.vals[o.id] === undefined && o.values.length) { r.vals[o.id] = o.values[0]; } });
      });
      var byKey = {}, tmpl = st.rows[0] || { price: '', compareAt: '', stock: '' };
      st.rows.forEach(function (r) {
        var ok = st.opts.every(function (o) { return o.values.indexOf(r.vals[o.id]) > -1; });
        if (!ok) { return; }
        var k = key(r);
        if (!byKey[k] || (!byKey[k].id && r.id)) { byKey[k] = r; }
      });
      var rows = [];
      combos().forEach(function (c) {
        var vals = {}; st.opts.forEach(function (o, i) { vals[o.id] = c[i]; });
        var k = c.join(SEP);
        if (byKey[k]) { rows.push(byKey[k]); }
        else if (!st.skipped[k]) {
          // a new variant copies price and picture from a variant of the same size (so 50 ml gets the 50 ml price)
          var so = sizeOpt(), like = so ? st.rows.filter(function (r) { return r.vals[so.id] === vals[so.id]; })[0] : null, t = like || tmpl;
          rows.push({ id: null, vals: vals, price: t.price, compareAt: t.compareAt, sku: '', stock: t.stock === '' ? '' : '0', imageId: like ? like.imageId : null, channel: like ? like.channel : 'all' });
        }
      });
      st.rows = rows;
      sortSizes();
    }

    function build() {
      return {
        options: st.opts.map(function (o) { return { name: clean(o.name), values: o.values.slice() }; }),
        variants: st.rows.map(function (r) {
          return { id: r.id, options: st.opts.map(function (o) { return r.vals[o.id]; }), price: num(r.price), compareAt: num(r.compareAt), sku: clean(r.sku), stock: num(r.stock), imageId: r.imageId, channel: r.channel === 'admin' ? 'admin' : 'all' };
        })
      };
    }
    function changed() { cfg.onChange(); box.classList.toggle('vx-chg', JSON.stringify(build()) !== st.orig); }

    // ---------- drawing ----------
    function draw() {
      box.textContent = '';
      box.appendChild(drawOptions());
      box.appendChild(drawTable());
      var skippedKeys = Object.keys(st.skipped);
      if (skippedKeys.length) {
        var n = mk('div', 'vx-skip', 'Removed combinations (not sold): ');
        skippedKeys.forEach(function (k) {
          var b = mk('button', 'vx-link', k.split(SEP).join(' / ') + ' — add back'); b.type = 'button';
          b.addEventListener('click', function () { delete st.skipped[k]; regen(); draw(); changed(); });
          n.appendChild(b);
        });
        box.appendChild(n);
      }
    }

    function drawOptions() {
      var wrap = mk('div', 'vx-opts');
      if (!st.opts.length) { wrap.appendChild(mk('p', 'adm-muted vx-none', 'This product has one variant. Add an option (like Size: 20 ml, 50 ml, 100 ml) to sell more variants.')); }
      st.opts.forEach(function (o, oi) {
        var row = mk('div', 'vx-opt');
        var name = mk('input', 'adm-inp vx-oname'); name.value = o.name; name.maxLength = 255; name.placeholder = 'Option name, like Size'; name.setAttribute('aria-label', 'Option ' + (oi + 1) + ' name');
        name.addEventListener('input', function () { o.name = name.value; heads(); changed(); });
        var vals = mk('div', 'mf-chips vx-vals');
        o.values.forEach(function (v, vi) {
          var chip = mk('span', 'adm-chip'), t = mk('button', 'vx-cv', v); t.type = 'button'; t.title = 'Click to rename';
          t.addEventListener('click', function () {
            var nv = window.prompt('Rename "' + v + '" to:', v); nv = clean(nv);
            if (!nv || nv === v) { return; }
            if (o.values.indexOf(nv) > -1) { window.TMAdmin.toast('That value is already there.'); return; }
            o.values[vi] = nv;
            st.rows.forEach(function (r) { if (r.vals[o.id] === v) { r.vals[o.id] = nv; } });
            draw(); changed();
          });
          var x = mk('button', null, '×'); x.type = 'button'; x.setAttribute('aria-label', 'Remove ' + v);
          x.addEventListener('click', function () {
            if (o.values.length === 1) { window.TMAdmin.toast('An option needs at least one value. Delete the option instead.'); return; }
            o.values.splice(vi, 1); regen(); draw(); changed();
          });
          chip.appendChild(t); chip.appendChild(x); vals.appendChild(chip);
        });
        var inp = mk('input'); inp.placeholder = 'Add value, press Enter'; inp.maxLength = 255; inp.setAttribute('aria-label', 'Add a value to ' + (o.name || 'this option'));
        function addVals() {
          var added = false;
          inp.value.split(',').forEach(function (t) {
            t = clean(t);
            if (!t || o.values.some(function (x) { return x.toLowerCase() === t.toLowerCase(); })) { return; }
            var test = st.opts.map(function (q) { return q === o ? { values: q.values.concat([t]) } : q; });
            if (countCombos(test) > MAX) { window.TMAdmin.toast('Too many variants (max ' + MAX + ').'); return; }
            o.values.push(t); added = true;
          });
          inp.value = '';
          if (added) { regen(); draw(); changed(); box.querySelectorAll('.vx-vals input')[oi].focus(); }
        }
        inp.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ',') { e.preventDefault(); addVals(); } });
        inp.addEventListener('blur', function () { if (clean(inp.value)) { addVals(); } });
        vals.appendChild(inp);
        var del = mk('button', 'vx-link vx-del', 'Delete option'); del.type = 'button';
        del.addEventListener('click', function () {
          if (!window.confirm('Delete the option "' + (o.name || 'option') + '"? Variants that only differ by it are merged into one.')) { return; }
          st.opts.splice(oi, 1); st.skipped = {}; regen(); draw(); changed();
        });
        row.appendChild(name); row.appendChild(vals); row.appendChild(del); wrap.appendChild(row);
      });
      if (st.opts.length < 3) {
        var add = mk('button', 'adm-btn sm', '+ Add ' + (st.opts.length ? 'another option' : 'an option (like Size)')); add.type = 'button';
        add.addEventListener('click', function () {
          st.opts.push({ id: st.nextId++, name: st.opts.length ? '' : 'Size', values: [] });
          draw(); var ins = box.querySelectorAll('.vx-oname'); ins[ins.length - 1].focus(); ins[ins.length - 1].select();
        });
        wrap.appendChild(add);
      }
      return wrap;
    }

    var headRow = null;
    function heads() {
      if (!headRow) { return; }
      st.opts.forEach(function (o, i) { headRow.children[1 + i].textContent = clean(o.name) || 'Option ' + (i + 1); });
    }

    function drawTable() {
      var wrap = mk('div', 'vx-tw'), t = mk('table', 'adm-table vx-t'), th = mk('thead'), tb = mk('tbody');
      headRow = mk('tr');
      headRow.appendChild(mk('th', null, 'Picture'));
      if (st.opts.length) { st.opts.forEach(function (o, i) { headRow.appendChild(mk('th', null, clean(o.name) || 'Option ' + (i + 1))); }); }
      else { headRow.appendChild(mk('th', null, 'Variant')); }
      ['Price', 'Compare at', 'SKU', 'Stock', 'Shown on', ''].forEach(function (h) { headRow.appendChild(mk('th', null, h)); });
      th.appendChild(headRow);
      var visible = st.opts.filter(function (o) { return o.values.length; }).length === st.opts.length;
      var g = groupOpt();
      if (visible && g) {
        g.values.forEach(function (v) {
          var rows = st.rows.filter(function (r) { return r.vals[g.id] === v; });
          if (!rows.length) { return; }
          tb.appendChild(drawGroup(g, v, rows));
          if (st.open[v]) { rows.forEach(function (r) { var tr = drawRow(r); tr.classList.add('vx-sub'); tr.vxG = v; tb.appendChild(tr); }); }
        });
      } else if (visible) {
        st.rows.forEach(function (r) { tb.appendChild(drawRow(r)); });
      }
      if (!visible || !st.rows.length) {
        var tr = mk('tr'), td = mk('td', 'adm-muted', 'Add values to every option to see the variants.'); td.colSpan = 8; tr.appendChild(td); tb.appendChild(tr);
      }
      t.appendChild(th); t.appendChild(tb); wrap.appendChild(t);
      if (st.rows.length > 1) {
        var bulk = mk('div', 'vx-bulk'), bi = mk('input', 'adm-inp'), bb = mk('button', 'adm-btn sm', 'Set price for all');
        bi.inputMode = 'decimal'; bi.placeholder = 'Price'; bi.setAttribute('aria-label', 'Price for all variants'); bb.type = 'button';
        bb.addEventListener('click', function () { var v = num(bi.value); if (v === '' || isNaN(+v)) { bi.focus(); return; } st.rows.forEach(function (r) { r.price = v; }); draw(); changed(); });
        bulk.appendChild(bi); bulk.appendChild(bb); wrap.appendChild(bulk);
      }
      return wrap;
    }

    var LABEL = { price: 'Price', compareAt: 'Compare at', sku: 'SKU', stock: 'Stock' };   // shown above each box when the table turns into cards (phone)
    function cell(r, k, label, mode, ph) {
      var td = mk('td'); td.setAttribute('data-l', LABEL[k]);
      var i = mk('input', 'pv-v' + (k === 'sku' ? ' sku' : '')); i.type = 'text'; i.inputMode = mode; i.value = r[k]; i.setAttribute('data-k', k); i.placeholder = ph || '';
      i.setAttribute('aria-label', label);
      i.addEventListener('input', function () { r[k] = i.value; changed(); });
      td.appendChild(i); return td;
    }

    function drawRow(r) {
      var tr = mk('tr' + ''), name = st.opts.map(function (o) { return r.vals[o.id]; }).join(' / ') || 'Default';
      if (!r.id) { tr.className = 'vx-new'; }
      tr.appendChild(picCell(r, name));
      if (st.opts.length) { st.opts.forEach(function (o) { tr.appendChild(mk('td', 'vx-ov', r.vals[o.id])); }); }
      else { tr.appendChild(mk('td', 'vx-ov', 'Default')); }
      tr.appendChild(cell(r, 'price', 'Price - ' + name, 'decimal', '0'));
      tr.appendChild(cell(r, 'compareAt', 'Compare-at price - ' + name, 'decimal', 'none'));
      tr.appendChild(cell(r, 'sku', 'SKU - ' + name, 'text', ''));
      tr.appendChild(cell(r, 'stock', 'Stock - ' + name + ' (empty = not tracked)', 'numeric', 'not tracked'));
      tr.appendChild(whereCell([r], name));
      var td = mk('td', 'vx-xc');
      if (st.rows.length > 1) {
        var x = mk('button', 'vx-x', '×'); x.type = 'button'; x.title = 'Remove this variant'; x.setAttribute('aria-label', 'Remove variant ' + name);
        x.addEventListener('click', function () { st.skipped[key(r)] = true; st.rows.splice(st.rows.indexOf(r), 1); draw(); changed(); });
        td.appendChild(x);
      }
      tr.appendChild(td);
      return tr;
    }

    /* one line for a whole size: picture, price and compare-at set here go to every variant of that size */
    function drawGroup(g, v, rows) {
      var tr = mk('tr', 'vx-grp' + (st.open[v] ? ' open' : '')), n = rows.length;
      var ids = rows.map(function (r) { return r.imageId; }), same = ids.every(function (x) { return x === ids[0]; });
      var td = mk('td'), b = mk('button', 'vx-pic'); b.type = 'button'; b.setAttribute('aria-label', 'Picture for all ' + v + ' variants');
      var im = same ? (cfg.images() || []).filter(function (x) { return x.id === ids[0]; })[0] : null;
      if (im) { var img = mk('img'); img.src = cfg.asset(im.thumb); img.alt = ''; b.appendChild(img); } else { b.textContent = same ? '+' : '…'; b.title = same ? 'Add a picture for ' + v : 'Different pictures: pick one for all ' + v; }
      b.addEventListener('click', function (e) { e.stopPropagation(); pickPicture(b, same ? ids[0] : undefined, function (id) { rows.forEach(function (r) { r.imageId = id; }); }); });
      td.appendChild(b); tr.appendChild(td);
      var nm = mk('td', 'vx-ov'), tg = mk('button', 'vx-tg'); tg.type = 'button'; tg.setAttribute('aria-expanded', st.open[v] ? 'true' : 'false');
      tg.appendChild(mk('span', 'vx-ar', st.open[v] ? '▾' : '▸')); tg.appendChild(document.createTextNode(' ' + v + ' '));
      tg.appendChild(mk('small', null, n + (n === 1 ? ' variant' : ' variants')));
      tg.addEventListener('click', function () { st.open[v] = !st.open[v]; draw(); });
      nm.appendChild(tg); nm.colSpan = st.opts.length; tr.appendChild(nm);
      ['price', 'compareAt'].forEach(function (k) {
        var c = mk('td'), i = mk('input', 'pv-v'), vals = rows.map(function (r) { return r[k]; });
        var lo = Math.min.apply(null, vals.map(Number)), hi = Math.max.apply(null, vals.map(Number));
        i.type = 'text'; i.inputMode = 'decimal';
        if (vals.every(function (x) { return x === vals[0]; })) { i.value = vals[0]; i.placeholder = k === 'price' ? '0' : 'none'; } else { i.value = ''; i.placeholder = lo + ' – ' + hi; }
        i.setAttribute('aria-label', (k === 'price' ? 'Price' : 'Compare-at price') + ' for all ' + v);
        i.addEventListener('input', function () {
          rows.forEach(function (r) { r[k] = i.value; });
          Array.prototype.forEach.call(box.querySelectorAll('tr.vx-sub'), function (s) { if (s.vxG === v) { s.querySelector('[data-k="' + k + '"]').value = i.value; } });
          changed();
        });
        c.setAttribute('data-l', LABEL[k] + ' (all ' + v + ')');
        c.appendChild(i); tr.appendChild(c);
      });
      var stock = rows.map(function (r) { return r.stock; }).filter(function (x) { return x !== ''; });
      tr.appendChild(mk('td', 'vx-e'));
      var tot = mk('td', 'adm-muted vx-tot' + (stock.length ? '' : ' vx-e'), stock.length ? String(stock.reduce(function (a, x) { return a + (+x || 0); }, 0)) : '');
      tot.setAttribute('data-l', 'Stock (all ' + v + ')'); tr.appendChild(tot);
      tr.appendChild(whereCell(rows, 'all ' + v));
      tr.appendChild(mk('td', 'vx-e'));
      return tr;
    }

    /* where the variant is sold (owner, 30 Nov 2026): Website + Admin (default) or Admin only (Create order by the sales team).
       Two buttons: "Website" turns on/off; "Admin" is always on. On a size line it sets every variant of that size. */
    function whereCell(rows, name) {
      var td = mk('td', 'vx-where'); td.setAttribute('data-l', 'Shown on');
      var web = rows.every(function (r) { return r.channel !== 'admin'; }), mixed = !web && rows.some(function (r) { return r.channel !== 'admin'; });
      var w = mk('button', 'vx-ch' + (web ? ' on' : (mixed ? ' mix' : ''))); w.type = 'button'; w.textContent = 'Website';
      w.title = web ? 'Shown on the website. Tap: admin only (only the sales team can sell it)' : 'Not on the website (admin only). Tap: show it on the website too';
      w.setAttribute('aria-pressed', web ? 'true' : 'false'); w.setAttribute('aria-label', 'Show ' + name + ' on the website');
      w.addEventListener('click', function (e) { e.stopPropagation(); var to = web ? 'admin' : 'all'; rows.forEach(function (r) { r.channel = to; }); draw(); changed(); });
      var a = mk('span', 'vx-ch on fixed', 'Admin'); a.title = 'Always in Admin > Create order';
      td.appendChild(w); td.appendChild(a); return td;
    }

    function picCell(r, name) {
      var td = mk('td'), b = mk('button', 'vx-pic'); b.type = 'button'; b.setAttribute('aria-label', 'Picture of ' + name);
      var im = (cfg.images() || []).filter(function (x) { return x.id === r.imageId; })[0];
      if (im) { var img = mk('img'); img.src = cfg.asset(im.thumb); img.alt = ''; b.appendChild(img); } else { b.textContent = '+'; }
      b.addEventListener('click', function (e) { e.stopPropagation(); pickPicture(b, r.imageId, function (id) { r.imageId = id; }); });
      td.appendChild(b); return td;
    }

    function pickPicture(anchor, cur, set) {
      var old = document.querySelector('.vx-pop'); if (old) { old.remove(); }
      var list = cfg.images() || [], pop = mk('div', 'vx-pop');
      if (!list.length) { pop.appendChild(mk('p', 'adm-muted', 'Add pictures to the product first (Media, above).')); }
      list.forEach(function (im) {
        var b = mk('button', im.id === cur ? 'on' : ''); b.type = 'button'; var img = mk('img'); img.src = cfg.asset(im.thumb); img.alt = ''; b.appendChild(img);
        b.addEventListener('click', function () { set(im.id); pop.remove(); draw(); changed(); });
        pop.appendChild(b);
      });
      var none = mk('button', 'vx-link', 'No picture'); none.type = 'button';
      none.addEventListener('click', function () { set(null); pop.remove(); draw(); changed(); });
      pop.appendChild(none);
      anchor.parentNode.appendChild(pop);
      setTimeout(function () { document.addEventListener('click', function off(e) { if (!pop.contains(e.target)) { pop.remove(); document.removeEventListener('click', off); } }); }, 0);
    }

    load(data);
    return {
      payload: function () { var b = build(); return JSON.stringify(b) === st.orig ? null : b; },
      load: load
    };
  }

  window.TMVariants = { mount: mount };
})();
