/* Customers > Segments page (customers/segments.html).
 * Filters -> the list updates (count, buyers, orders, spent + 50 people per page). Ready-made segments and the owner's
 * saved ones are chips on top. Export makes a .csv: full sheet, WhatsApp list, Meta Ads audience or SMS numbers.
 * Server: segments.* in backend/app/Api/SegmentsApi.php (owner only).
 */
document.addEventListener('tm:ready', function () {
  'use strict';
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function rs(n) { return '₹' + Math.round(Number(n) || 0).toLocaleString('en-IN'); }
  function n(x) { return Number(x || 0).toLocaleString('en-IN'); }
  function flash(t, bad) { var f = $('msg'); f.textContent = t; f.className = 'adm-flash' + (bad ? ' err' : ''); f.style.display = 'block'; clearTimeout(flash.t); flash.t = setTimeout(function () { f.style.display = 'none'; }, bad ? 8000 : 3500); }

  var NUMS = ['orders_min', 'orders_max', 'spent_min', 'spent_max', 'last_days'];
  var SELS = ['last', 'pay', 'rto', 'size', 'viewed_days', 'abandoned', 'abandoned_days'];
  var TEXTS = ['city', 'state'];
  var READY = [
    { name: 'Everyone', f: {} },
    { name: 'Repeat buyers (2+ orders)', f: { orders_min: 2 } },
    { name: 'Loyal (3+ orders)', f: { orders_min: 3 } },
    { name: 'One-time buyers', f: { orders_min: 1, orders_max: 1 } },
    { name: 'VIP (₹5,000+ spent)', f: { spent_min: 5000 } },
    { name: 'Not ordered in 60 days', f: { orders_min: 1, last: 'not_within', last_days: 60 } },
    { name: 'Abandoned, last 7 days', f: { abandoned: 'any', abandoned_days: 7 } },
    { name: 'Payment failed, last 30 days', f: { abandoned: 'failed', abandoned_days: 30 } },
    { name: 'COD buyers, no RTO', f: { orders_min: 1, pay: 'cod', rto: 'exclude' } }
  ];
  var SAVED = [], current = { kind: 'ready', i: 0 }, page = 1, seq = 0, timer = null, last = null;

  /* ---- product pickers ("bought" and "looked at") */
  function picker(box) {
    var sel = [], drop = null, t = null;
    box.innerHTML = '<input type="search" placeholder="Search a perfume to add…" aria-label="Search a perfume">';
    var inp = box.querySelector('input');
    function paint() {
      Array.prototype.slice.call(box.querySelectorAll('.sg-tag')).forEach(function (x) { x.remove(); });
      sel.forEach(function (p) {
        var s = document.createElement('span'); s.className = 'sg-tag';
        s.innerHTML = '<span>' + esc(p.title) + '</span><button type="button" aria-label="Remove ' + esc(p.title) + '">×</button>';
        s.querySelector('button').addEventListener('click', function () { sel = sel.filter(function (x) { return x.id !== p.id; }); paint(); changed(); });
        box.insertBefore(s, inp);
      });
    }
    function close() { if (drop) { drop.remove(); drop = null; } }
    function search() {
      api.get('segments.products', { q: inp.value.trim() }).then(function (r) {
        close();
        var list = r.products.filter(function (p) { return !sel.some(function (x) { return x.id === p.id; }); });
        if (!list.length || document.activeElement !== inp) { return; }
        drop = document.createElement('div'); drop.className = 'sg-drop';
        drop.innerHTML = list.map(function (p) { return '<button type="button" data-id="' + p.id + '">' + (p.image ? '<img src="' + esc(p.image) + '" alt="" loading="lazy">' : '<img alt="">') + '<span>' + esc(p.title) + '</span></button>'; }).join('');
        drop.addEventListener('mousedown', function (e) { e.preventDefault(); });
        drop.addEventListener('click', function (e) {
          var b = e.target.closest('button[data-id]'); if (!b) { return; }
          var p = list.filter(function (x) { return x.id === +b.getAttribute('data-id'); })[0];
          sel.push({ id: p.id, title: p.title }); inp.value = ''; close(); paint(); changed(); inp.focus();
        });
        box.appendChild(drop);
      });
    }
    inp.addEventListener('focus', search);
    inp.addEventListener('input', function () { clearTimeout(t); t = setTimeout(search, 250); });
    inp.addEventListener('blur', function () { setTimeout(close, 150); });
    inp.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });
    return {
      ids: function () { return sel.map(function (x) { return x.id; }); },
      set: function (ids) {
        sel = []; paint();
        if (!ids || !ids.length) { return; }
        api.get('segments.names', { ids: ids.join(',') }).then(function (r) { sel = r.products; paint(); });
      }
    };
  }
  var BOUGHT = picker($('bought')), VIEWED = picker($('viewed'));

  /* ---- read / write the filter form */
  function read() {
    var f = {};
    NUMS.forEach(function (k) { var v = $(k).value.trim(); if (v !== '') { f[k] = +v; } });
    SELS.forEach(function (k) { if ($(k).value !== '') { f[k] = $(k).value; } });
    TEXTS.forEach(function (k) { var v = $(k).value.trim(); if (v) { f[k] = v; } });
    if (BOUGHT.ids().length) { f.bought = BOUGHT.ids(); }
    if (VIEWED.ids().length) { f.viewed = VIEWED.ids(); if ($('viewed_not_bought').checked) { f.viewed_not_bought = true; } }
    var ch = Array.prototype.slice.call(document.querySelectorAll('#channel input:checked')).map(function (x) { return x.value; });
    if (ch.length) { f.channel = ch; }
    if (f.last && !f.last_days) { delete f.last; }
    if (!f.last) { delete f.last_days; }
    if (!f.viewed) { delete f.viewed_days; }
    if (!f.abandoned) { delete f.abandoned_days; }
    return f;
  }
  function write(f) {
    f = f || {};
    NUMS.concat(TEXTS).forEach(function (k) { $(k).value = f[k] != null ? f[k] : ''; });
    SELS.forEach(function (k) { $(k).value = f[k] != null ? String(f[k]) : (k === 'viewed_days' || k === 'abandoned_days' ? '30' : ''); });
    $('viewed_not_bought').checked = !!f.viewed_not_bought;
    Array.prototype.forEach.call(document.querySelectorAll('#channel input'), function (x) { x.checked = (f.channel || []).indexOf(x.value) !== -1; });
    BOUGHT.set(f.bought); VIEWED.set(f.viewed);
  }

  /* ---- chips */
  function chips() {
    var h = READY.map(function (r, i) { return '<button type="button" class="sg-chip' + (current.kind === 'ready' && current.i === i ? ' on' : '') + '" data-ready="' + i + '">' + esc(r.name) + '</button>'; }).join('');
    if (SAVED.length) {
      h += '<span class="sg-chip-l">Saved</span>' + SAVED.map(function (s) {
        return '<button type="button" class="sg-chip mine' + (current.kind === 'saved' && current.id === s.id ? ' on' : '') + '" data-saved="' + s.id + '">' + esc(s.name) + '<span class="x" data-del="' + s.id + '" role="button" aria-label="Delete ' + esc(s.name) + '">×</span></button>';
      }).join('');
    }
    $('chips').innerHTML = h;
  }
  $('chips').addEventListener('click', function (e) {
    var d = e.target.closest('[data-del]');
    if (d) {
      var s = SAVED.filter(function (x) { return x.id === +d.getAttribute('data-del'); })[0];
      if (!s || !confirm('Delete the segment “' + s.name + '”? (No customer is deleted.)')) { return; }
      api.post('segments.delete', { id: s.id }).then(function (r) { SAVED = r.segments; if (current.id === s.id) { current = { kind: 'custom' }; } chips(); flash('Segment deleted.'); }, function (x) { flash(x.message, true); });
      return;
    }
    var b = e.target.closest('[data-ready],[data-saved]'); if (!b) { return; }
    if (b.hasAttribute('data-ready')) { current = { kind: 'ready', i: +b.getAttribute('data-ready') }; write(READY[current.i].f); }
    else { var sv = SAVED.filter(function (x) { return x.id === +b.getAttribute('data-saved'); })[0]; current = { kind: 'saved', id: sv.id }; write(sv.filters); }
    chips(); page = 1; load();
  });

  /* ---- results */
  function changed() { current = current.kind === 'saved' ? { kind: 'saved', id: current.id, dirty: true } : { kind: 'custom' }; chips(); clearTimeout(timer); timer = setTimeout(function () { page = 1; load(); }, 350); }
  function tags(r) {
    var t = [];
    if (r.orders >= 3) { t.push(['Loyal', 'g']); } else if (r.orders === 2) { t.push(['Repeat', 'g']); }
    if (r.cod) { t.push(['COD ' + r.cod]); }
    if (r.prepaid) { t.push(['Prepaid ' + r.prepaid]); }
    if (r.rto) { t.push(['RTO ' + r.rto, 'r']); }
    if (r.abandoned) { t.push([r.abandoned + (r.abandoned_total ? ' · ' + rs(r.abandoned_total) : ''), 'w']); }
    if (r.viewed) { t.push(['Looked at: ' + r.viewed]); }
    if (r.channels) { t.push([r.channels]); }
    return t.map(function (x) { return '<span class="sg-tagp ' + (x[1] || '') + '">' + esc(x[0]) + '</span>'; }).join('');
  }
  function load() {
    var my = ++seq;
    api.get('segments.preview', { filters: JSON.stringify(read()), page: page }).then(function (d) {
      if (my !== seq) { return; }
      last = d;
      $('kpis').innerHTML = [['People', n(d.total)], ['Have ordered', n(d.buyers)], ['Orders', n(d.orders)], ['Spent', rs(d.spent)]]
        .map(function (k) { return '<div class="sg-k"><span>' + k[0] + '</span><b>' + k[1] + '</b></div>'; }).join('');
      $('rows').innerHTML = d.rows.length ? d.rows.map(function (r) {
        return '<tr><td class="c-who"><b>' + esc(r.name || 'No name') + '</b><small>+91 ' + esc(r.phone) + (r.city ? ' · ' + esc(r.city) : '') + '</small></td>' +
          '<td class="c-city">' + esc(r.city) + (r.state ? '<small><br>' + esc(r.state) + '</small>' : '') + '</td>' +
          '<td class="num c-ord">' + r.orders + '</td>' +
          '<td class="num c-sp"><b>' + rs(r.spent) + '</b><small>' + r.orders + ' order' + (r.orders === 1 ? '' : 's') + (r.last ? ' · last ' + esc(r.last) : '') + '</small></td>' +
          '<td class="c-last">' + esc(r.last || '—') + '</td>' +
          '<td class="c-note">' + tags(r) + '</td></tr>';
      }).join('') : '<tr><td colspan="6" class="sg-empty">Nobody matches these filters.' + (read().viewed && !d.linked ? '<br>“Looked at” starts working from today: it only knows people after they verify their mobile with an OTP.' : '') + '</td></tr>';
      var from = d.total ? (d.page - 1) * d.per_page + 1 : 0, to = Math.min(d.total, d.page * d.per_page);
      $('pinfo').textContent = d.total ? from + '–' + to + ' of ' + n(d.total) : '';
      $('prev').disabled = d.page <= 1; $('next').disabled = to >= d.total;
    }, function (e) { if (my === seq) { flash(e.message, true); } });
  }
  $('prev').addEventListener('click', function () { page = Math.max(1, page - 1); load(); });
  $('next').addEventListener('click', function () { page += 1; load(); });
  document.querySelector('.sg-grid').addEventListener('input', function (e) { if (!e.target.closest('.sg-pick')) { changed(); } });
  document.querySelector('.sg-grid').addEventListener('change', function (e) { if (!e.target.closest('.sg-pick')) { changed(); } });
  $('reset').addEventListener('click', function () { current = { kind: 'ready', i: 0 }; write({}); chips(); page = 1; load(); });

  /* ---- save */
  $('save').addEventListener('click', function () {
    var cur = current.kind === 'saved' ? SAVED.filter(function (x) { return x.id === current.id; })[0] : null;
    var m = tmModal(cur ? 'Save segment' : 'Save as a new segment',
      '<label class="tm-note" for="sg-name" style="display:block;margin-bottom:6px">Name</label><input class="adm-inp" id="sg-name" maxlength="120" style="width:100%" placeholder="e.g. Dior lovers, Surat" value="' + esc(cur ? cur.name : '') + '">' +
      (cur ? '<div class="tm-choice" style="margin-top:12px"><label><input type="radio" name="sg-how" value="update" checked> Update “' + esc(cur.name) + '”</label><label><input type="radio" name="sg-how" value="new"> Save as a new segment</label></div>' : '') +
      '<p class="tm-note" style="margin-top:10px">Only the filters are saved. The list updates by itself with new orders.</p><div class="tm-err" hidden></div>');
    m.foot.innerHTML = '<button type="button" class="adm-btn" data-close>Cancel</button><button type="button" class="adm-btn primary" id="sg-go">Save</button>';
    m.foot.querySelector('#sg-go').addEventListener('click', function () {
      var how = (m.body.querySelector('input[name=sg-how]:checked') || {}).value, id = cur && how === 'update' ? cur.id : 0, b = this;
      b.disabled = true;
      api.post('segments.save', { id: id, name: m.body.querySelector('#sg-name').value, filters: JSON.stringify(read()) }).then(function (r) {
        SAVED = r.segments; current = { kind: 'saved', id: r.id }; chips(); m.close(); flash('Segment saved.');
      }, function (x) { b.disabled = false; var er = m.body.querySelector('.tm-err'); er.textContent = x.message; er.hidden = false; });
    });
  });

  /* ---- export */
  var FORMATS = {
    sheet: { label: 'Full sheet (Excel / Google Sheets)', note: 'Name, mobile, email, city, orders, spent, first / last order, COD, prepaid, RTO, abandoned, looked at.',
      head: ['Name', 'Mobile', 'Email', 'City', 'State', 'Pincode', 'Orders', 'Total spent', 'First order', 'Last order', 'COD orders', 'Prepaid orders', 'RTO', 'Channels', 'Abandoned', 'Abandoned at', 'Cart value', 'Looked at'],
      row: function (r) { return [r.name, r.phone, r.email, r.city, r.state, r.pin, r.orders, r.spent, r.first, r.last, r.cod, r.prepaid, r.rto, r.channels, r.abandoned, r.abandoned_at, r.abandoned_total || '', r.viewed]; } },
    whatsapp: { label: 'WhatsApp broadcast', note: 'Name + mobile with 91 in front (91XXXXXXXXXX).',
      head: ['Name', 'Phone'], row: function (r) { return [r.name, '91' + r.phone]; } },
    meta: { label: 'Meta Ads audience', note: 'Meta’s Custom Audience file: upload in Ads Manager > Audiences > Custom audience > Customer list.',
      head: ['phone', 'email', 'fn', 'ln', 'ct', 'st', 'zip', 'country'],
      row: function (r) { var nm = String(r.name || '').trim().split(/\s+/); return ['+91' + r.phone, r.email, nm[0] || '', nm.slice(1).join(' '), r.city, r.state, r.pin, 'IN']; } },
    metavalue: { label: 'Meta Ads audience with value (value-based lookalike)', note: 'Same as above plus each buyer’s total spend in a “value” column. Only people who bought. In Meta choose “Include customer value”.',
      head: ['phone', 'email', 'fn', 'ln', 'ct', 'st', 'zip', 'country', 'value'],
      row: function (r) { var v = Math.round(Number(r.spent) || 0); if (!(r.orders > 0) || v <= 0) return null; var nm = String(r.name || '').trim().split(/\s+/); return ['+91' + r.phone, r.email, nm[0] || '', nm.slice(1).join(' '), r.city, r.state, r.pin, 'IN', v]; } },
    sms: { label: 'SMS numbers', note: 'Only the 10-digit mobile numbers, one per line.', head: ['Mobile'], row: function (r) { return [r.phone]; } }
  };
  $('export').addEventListener('click', function () {
    var total = last ? last.total : 0;
    var m = tmModal('Export ' + n(total) + ' people',
      '<h4>File type</h4><div class="tm-choice">' + Object.keys(FORMATS).map(function (k, i) {
        return '<label><input type="radio" name="sg-fmt" value="' + k + '"' + (i ? '' : ' checked') + '><span><b>' + esc(FORMATS[k].label) + '</b><br><small class="tm-note">' + esc(FORMATS[k].note) + '</small></span></label>';
      }).join('') + '</div><div class="tm-progress" hidden><i></i></div><div class="tm-err" hidden></div>');
    m.foot.innerHTML = '<button type="button" class="adm-btn" data-close>Cancel</button><button type="button" class="adm-btn primary" id="sg-ex"' + (total ? '' : ' disabled') + '>Download</button>';
    m.foot.querySelector('#sg-ex').addEventListener('click', function () {
      var b = this, k = m.body.querySelector('input[name=sg-fmt]:checked').value, F = FORMATS[k], rows = [], bar = m.body.querySelector('.tm-progress'), er = m.body.querySelector('.tm-err');
      var filters = JSON.stringify(read());
      b.disabled = true; b.textContent = 'Making the file…'; bar.hidden = false; m.busy(true);
      (function part(off) {
        api.get('segments.export', { filters: filters, offset: off }).then(function (d) {
          rows = rows.concat(d.rows.map(F.row).filter(Boolean));
          bar.firstChild.style.width = (d.next === null ? 100 : Math.round(d.next / Math.max(1, d.total) * 100)) + '%';
          if (d.next !== null) { part(d.next); return; }
          var name = (current.kind === 'saved' ? (SAVED.filter(function (x) { return x.id === current.id; })[0] || {}).name : current.kind === 'ready' ? READY[current.i].name : 'customers') || 'customers';
          tmCsv.download(String(name).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') + '_' + k + '_' + tmCsv.today() + '.csv', tmCsv.build(F.head, rows));
          m.busy(false); m.close();
        }, function (x) { m.busy(false); er.textContent = x.message; er.hidden = false; b.disabled = false; b.textContent = 'Try again'; });
      })(0);
    });
  });

  /* ---- old Shopify customers: copy (read-only) in steps, then the lists include them */
  var shopBusy = false;
  function shop(st) {
    var box = $('shop'), run = ['new', 'wait', 'download', 'import'].indexOf(st.phase) !== -1;
    if (!st.configured) { box.hidden = true; return; }
    box.hidden = false;
    var txt = st.orders ? '<b>Old Shopify customers: ' + n(st.people) + ' people, ' + n(st.orders) + ' orders</b><small>' + esc(st.first) + ' to ' + esc(st.last) + (st.finished ? ' · copied ' + esc(st.finished) : '') + '. Counted in every list below (channel “Shopify”). Not shown in Orders.</small>'
      : '<b>Old Shopify customers are not in the lists yet</b><small>Copy your old Shopify orders once (read-only, nothing in Shopify changes). They are used only here, not in Orders.</small>';
    if (run) {
      var label = { new: 'Asking Shopify…', wait: 'Shopify is preparing ' + (st.objects ? n(st.objects) + ' records' : 'the file') + '…', download: 'Downloading…', import: 'Copying… ' + n(st.done) + ' orders' }[st.phase];
      txt = '<b>' + label + '</b><small>You can keep working; keep this page open until it finishes.</small>';
    }
    box.innerHTML = '<div class="t">' + txt + '</div>' + (run ? '' : '<button type="button" class="adm-btn' + (st.orders ? '' : ' primary') + '" id="shopgo">' + (st.orders ? 'Update from Shopify' : 'Copy old Shopify customers') + '</button>') +
      (run ? '<div class="bar"><i style="width:' + ({ new: 5, wait: 15, download: 30 }[st.phase] || Math.min(98, 30 + Math.round(st.done / Math.max(1, st.objects / 3) * 68))) + '%"></i></div>' : '') +
      (st.phase === 'error' ? '<div class="err">' + esc(st.error) + '</div>' : '');
    if (run && !shopBusy) { shopBusy = true; setTimeout(function () { api.post('segments.shopify_step', {}).then(function (r) { shopBusy = false; shop(r); if (r.phase === 'done') { flash('Old Shopify customers copied.'); load(); } }, function (e) { shopBusy = false; flash(e.message, true); }); }, 1500); }
  }
  $('shop').addEventListener('click', function (e) {
    var b = e.target.closest('#shopgo'); if (!b) { return; }
    b.disabled = true;
    api.post('segments.shopify_start', {}).then(shop, function (x) { b.disabled = false; flash(x.message, true); });
  });
  api.get('segments.shopify_status').then(shop, function () { /* not important */ });

  /* ---- start */
  api.get('segments.list').then(function (d) {
    SAVED = d.segments;
    $('size').innerHTML = '<option value="">Any size</option>' + d.sizes.map(function (s) { return '<option value="' + esc(s) + '">' + esc(s) + '</option>'; }).join('');
    $('channel').innerHTML = Object.keys(d.channels).map(function (k) { return '<label><input type="checkbox" value="' + esc(k) + '"> ' + esc(d.channels[k]) + '</label>'; }).join('');
    chips(); load();
  }, function (e) { flash(e.message, true); });
});
