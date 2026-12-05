/* Orders list (orders/index.html): tick boxes + "Send to Shiprocket" for many orders at once.
 * Shows only on "All orders" while Shiprocket is connected. The list page fires "tm:orders-loaded" {data, query}
 * after each load; this file adds a tick box to every row and a bar above the table.
 * Orders are sent in groups of 5; the result window says which were sent, already there, or could not go (and why).
 */
(function () {
  'use strict';
  var sel = {}, D = null, Q = null, bar = null;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function count() { return Object.keys(sel).length; }
  function rows() { return Array.prototype.slice.call(document.querySelectorAll('#rows tr[data-id]')); }
  var SR = { sent: 'In Shiprocket', awb: 'In Shiprocket · AWB', sending: 'Sending…', failed: 'Shiprocket: not sent', cancelled: 'Shiprocket: cancelled' };

  function makeBar() {
    bar = document.createElement('div');
    bar.className = 'ob-bar'; bar.id = 'obbar';
    var card = document.querySelector('.ol-card');
    card.parentNode.insertBefore(bar, card);
    bar.addEventListener('change', function (e) {
      if (e.target.id === 'ob-page') { rows().forEach(function (tr) { var id = +tr.getAttribute('data-id'); if (e.target.checked) { sel[id] = 1; } else { delete sel[id]; } }); sync(); }
    });
    bar.addEventListener('click', function (e) {
      var b = e.target.closest('[data-ob]'); if (!b) { return; }
      var a = b.getAttribute('data-ob');
      if (a === 'clear') { sel = {}; sync(); }
      if (a === 'all') {
        b.disabled = true;
        var q = {}; Object.keys(Q).forEach(function (k) { if (k !== 'page') { q[k] = Q[k]; } });
        api.get('orders.ids', q).then(function (r) { r.ids.forEach(function (id) { sel[id] = 1; }); sync(); }, function (x) { b.disabled = false; alert(x.message); });
      }
      if (a === 'send') { send(); }
    });
  }

  function sync() {
    if (!bar) { return; }
    var n = count(), rs = rows(), onPage = rs.filter(function (tr) { return sel[+tr.getAttribute('data-id')]; }).length;
    rs.forEach(function (tr) { var c = tr.querySelector('.ol-ck input'); if (c) { c.checked = !!sel[+tr.getAttribute('data-id')]; } tr.classList.toggle('ob-on', !!sel[+tr.getAttribute('data-id')]); });
    var all = D && D.total > rs.length && onPage === rs.length && rs.length && n < Math.min(D.total, 500);
    bar.innerHTML = '<label class="ob-ck"><input type="checkbox" id="ob-page"' + (rs.length && onPage === rs.length ? ' checked' : '') + '> ' +
      (n ? '<b>' + n.toLocaleString('en-IN') + ' selected</b>' : 'Select all on this page') + '</label>' +
      (all ? '<button type="button" class="ob-link" data-ob="all">Select all ' + Math.min(D.total, 500).toLocaleString('en-IN') + ' orders</button>' : '') +
      (n ? '<button type="button" class="ob-link" data-ob="clear">Clear</button>' : '') +
      '<span class="ob-sp"></span><button type="button" class="od-btn primary" data-ob="send"' + (n ? '' : ' disabled') + '>Send to Shiprocket' + (n ? ' (' + n + ')' : '') + '</button>';
    var pg = bar.querySelector('#ob-page'); if (pg) { pg.indeterminate = onPage > 0 && onPage < rs.length; }
  }

  function paintRows() {
    rows().forEach(function (tr) {
      var td = tr.querySelector('.c-no'); if (!td || td.querySelector('.ol-ck')) { return; }
      var id = +tr.getAttribute('data-id'), r = (D.rows || []).filter(function (x) { return x.id === id; })[0] || {};
      var l = document.createElement('label'); l.className = 'ol-ck'; l.innerHTML = '<input type="checkbox" aria-label="Select order ' + esc(r.number) + '">';
      td.insertBefore(l, td.firstChild);
      if (r.sr && SR[r.sr]) { var s = document.createElement('small'); s.className = 'ol-sr ' + (r.sr === 'failed' ? 'bad' : (r.sr === 'cancelled' ? 'mute' : '')); s.textContent = SR[r.sr]; td.appendChild(s); }
    });
  }

  document.addEventListener('change', function (e) {
    var c = e.target.closest('.ol-ck input'); if (!c) { return; }
    var id = +c.closest('tr').getAttribute('data-id');
    if (c.checked) { sel[id] = 1; } else { delete sel[id]; }
    sync();
  });

  document.addEventListener('tm:orders-loaded', function (ev) {
    D = ev.detail.data; Q = ev.detail.query;
    if (!D || !D.shiprocket) { if (bar) { bar.hidden = true; } return; }
    if (!bar) { makeBar(); }
    bar.hidden = false;
    document.body.classList.add('ob-has');
    paintRows(); sync();
  });

  function send() {
    var ids = Object.keys(sel).map(Number), n = ids.length;
    var m = tmModal('Send ' + n + ' order' + (n === 1 ? '' : 's') + ' to Shiprocket',
      '<p style="margin:0 0 10px">Each order is created in Shiprocket with its address, products and COD / prepaid amount. Orders already in Shiprocket are skipped.</p>' +
      '<div class="tm-choice"><label><input type="checkbox" id="ob-awb"> Also assign the courier (AWB) by my Shiprocket setting</label></div>' +
      '<div class="tm-progress" hidden><i></i></div><div class="ob-res" hidden></div>');
    m.foot.innerHTML = '<button type="button" class="od-btn" data-close>Cancel</button><button type="button" class="od-btn primary" id="ob-go">Send ' + n + ' order' + (n === 1 ? '' : 's') + '</button>';
    m.foot.querySelector('#ob-go').addEventListener('click', function () {
      if (this.hasAttribute('data-close')) { return; }   // "Done": the window closes itself
      var btn = this, awb = m.body.querySelector('#ob-awb').checked, bar2 = m.body.querySelector('.tm-progress'), res = m.body.querySelector('.ob-res');
      var out = { sent: [], skipped: [], failed: [] }, i = 0;
      btn.disabled = true; btn.textContent = 'Sending…'; bar2.hidden = false; m.busy(true);
      m.body.querySelector('.tm-choice').classList.add('off');
      function show(done) {
        bar2.firstChild.style.width = Math.round(i / n * 100) + '%';
        res.hidden = false;
        res.innerHTML = '<div class="ob-sum"><span class="g">Sent <b>' + out.sent.length + '</b></span><span>Already in Shiprocket <b>' + out.skipped.length + '</b></span><span class="r">Not sent <b>' + out.failed.length + '</b></span>' +
          (done ? '' : '<span>Done <b>' + i + ' / ' + n + '</b></span>') + '</div>' +
          (out.failed.length ? '<h4>Not sent: please fix these</h4><ul>' + out.failed.map(function (x) { return '<li><a href="view.html?id=' + x.id + '" target="_blank" rel="noopener">' + esc(x.number) + '</a> ' + esc(x.msg) + '</li>'; }).join('') + '</ul>' : '') +
          (awb && out.sent.concat(out.skipped).some(function (x) { return /not assigned/.test(x.msg); }) ? '<h4>Courier not assigned</h4><ul>' + out.sent.concat(out.skipped).filter(function (x) { return /not assigned/.test(x.msg); }).map(function (x) { return '<li>' + esc(x.number) + ' ' + esc(x.msg) + '</li>'; }).join('') + '</ul>' : '');
      }
      (function next() {
        if (i >= n) {
          show(true); m.busy(false);
          out.sent.concat(out.skipped).forEach(function (x) { delete sel[x.id]; });
          btn.textContent = 'Done'; btn.disabled = false; btn.setAttribute('data-close', '');
          var cx = m.foot.querySelector('.od-btn:not(#ob-go)'); if (cx) { cx.hidden = true; }
          document.dispatchEvent(new CustomEvent('tm:orders-reload'));
          return;
        }
        var part = ids.slice(i, i + 5);
        api.post('shiprocket.bulk_push', { ids: part, awb: awb }).then(function (r) {
          r.results.forEach(function (x) { out[x.result].push(x); });
          i += part.length; show(false); next();
        }, function (x) {
          part.forEach(function (id) { var tr = document.querySelector('#rows tr[data-id="' + id + '"] a.no'); out.failed.push({ id: id, number: tr ? tr.textContent : '#' + id, msg: x.message || 'Could not reach the server.' }); });
          i += part.length; show(false); next();
        });
      })();
    });
  }
})();
