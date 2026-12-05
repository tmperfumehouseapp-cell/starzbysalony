/* Shiprocket box on the order page (orders/view.html).
 * Shows whether the order is in Shiprocket and lets staff: send it, choose a courier (AWB), request the pickup,
 * get the label / invoice, see tracking, cancel it in Shiprocket. Hidden while Shiprocket is not connected.
 * After a change it fires "tm:order-changed" so the page reloads the order (status, AWB, timeline).
 */
document.addEventListener('tm:ready', function () {
  'use strict';
  var id = +(new URLSearchParams(location.search).get('id') || 0);
  var anchor = document.getElementById('statuscard');
  if (!id || !anchor) { return; }
  var box = document.createElement('section');
  box.className = 'od-card sr-box'; box.id = 'srcard'; box.hidden = true;
  anchor.parentNode.insertBefore(box, anchor.nextSibling);
  var D = null, couriers = null, scans = null, msg = '', links = {};

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function kv(pairs) { return '<dl class="od-kv">' + pairs.filter(function (p) { return p[1]; }).map(function (p) { return '<dt>' + esc(p[0]) + '</dt><dd>' + p[1] + '</dd>'; }).join('') + '</dl>'; }
  function btn(act, label, primary) { return '<button type="button" class="od-btn' + (primary ? ' primary' : '') + '" data-sr="' + act + '">' + label + '</button>'; }

  function paint() {
    if (!D || !D.connected) { box.hidden = true; return; }
    box.hidden = false;
    var r = D.row, h = '<h3>Shiprocket' + (r ? ' <span class="sr-pill sr-' + esc(r.state) + '">' + esc(r.state === 'sent' ? (r.status || 'Sent') : r.state === 'failed' ? 'Not sent' : r.state) + '</span>' : '') + '</h3>';
    if (msg) { h += '<div class="sr-msg">' + esc(msg) + '</div>'; }
    if (!r || r.state === 'cancelled' || r.state === 'failed') {
      if (r && r.state === 'failed') { h += '<div class="sr-err">' + esc(r.error) + '</div>'; }
      if (D.not_ready) { h += '<div class="od-help" style="margin:0 0 8px">Cannot send yet: ' + esc(D.not_ready) + '</div>'; }
      else if (!r) { h += '<div class="od-help" style="margin:0 0 8px">Not in Shiprocket yet.</div>'; }
      h += '<div class="od-acts">' + (D.not_ready ? '' : btn('push', r ? 'Send again' : 'Send to Shiprocket', true)) + '</div>';
    } else {
      h += kv([['Shiprocket order', r.sr_order_id ? '#' + r.sr_order_id : ''], ['Courier', esc(r.courier)], ['AWB', r.awb ? '<a href="' + esc(r.track_url) + '" target="_blank" rel="noopener">' + esc(r.awb) + '</a>' : ''],
        ['Pickup', esc(r.pickup_at)], ['Expected delivery', esc(r.etd)]]);
      if (r.error) { h += '<div class="sr-err">' + esc(r.error) + '</div>'; }
      if (!r.awb) {
        if (couriers) {
          h += couriers.list.length ? '<div class="sr-cour">' + couriers.list.map(function (c, i) {
            return '<label><input type="radio" name="src" value="' + c.id + '"' + ((couriers.recommended ? c.id === couriers.recommended : i === 0) ? ' checked' : '') + '> <b>' + esc(c.name) + '</b>' + (c.id === couriers.recommended ? ' <small>recommended</small>' : '') + '<span>₹' + c.rate + (c.days ? ' · ' + esc(c.days) + ' days' : '') + '</span></label>';
          }).join('') + '</div><div class="od-acts">' + btn('awb', 'Assign this courier', true) + btn('hidecour', 'Back') + '</div>'
            : '<div class="sr-err">No courier delivers to this pincode.</div>';
        } else {
          h += '<div class="od-acts">' + btn('couriers', 'Choose courier', true) + btn('awbauto', 'Assign automatically') + btn('cancel', 'Cancel in Shiprocket') + '</div>';
        }
      } else {
        h += '<div class="od-acts">' + (r.pickup_at ? '' : btn('pickup', 'Request pickup', true)) +
          (r.label_url || links.label ? '<a class="od-btn" target="_blank" rel="noopener" href="' + esc(links.label || r.label_url) + '">Open label</a>' : btn('label', 'Label')) +
          (r.invoice_url || links.invoice ? '<a class="od-btn" target="_blank" rel="noopener" href="' + esc(links.invoice || r.invoice_url) + '">Open invoice</a>' : btn('invoice', 'Invoice')) +
          btn('track', 'Tracking') + (/PICKED|TRANSIT|DELIVER|RTO|SHIPPED/.test(r.status || '') ? '' : btn('cancel', 'Cancel in Shiprocket')) + '</div>';
      }
      if (scans) {
        h += scans.length ? '<ol class="sr-scans">' + scans.map(function (s) { return '<li><b>' + esc(s.status) + '</b><small>' + esc(s.at) + (s.place ? ' · ' + esc(s.place) : '') + '</small></li>'; }).join('') + '</ol>' : '<div class="od-help">No scans yet.</div>';
      }
    }
    box.innerHTML = h;
  }

  function set(r, note) { D = r; msg = note || ''; paint(); document.dispatchEvent(new CustomEvent('tm:order-changed')); }
  function fail(e, b) { msg = ''; paint(); var d = document.createElement('div'); d.className = 'sr-err'; d.textContent = e && e.message ? e.message : 'Something went wrong.'; box.insertBefore(d, box.children[1] || null); if (b) { b.disabled = false; } }

  box.addEventListener('click', function (e) {
    var b = e.target.closest('[data-sr]'); if (!b) { return; }
    var act = b.getAttribute('data-sr'); b.disabled = true;
    if (act === 'push') { api.post('shiprocket.order_push', { id: id }).then(function (r) { set(r, 'Sent to Shiprocket.'); }, function (x) { load(); fail(x, b); }); }
    if (act === 'couriers') { api.get('shiprocket.order_couriers', { id: id }).then(function (r) { couriers = r; paint(); }, function (x) { fail(x, b); }); }
    if (act === 'hidecour') { couriers = null; paint(); }
    if (act === 'awb' || act === 'awbauto') {
      var c = act === 'awb' ? box.querySelector('input[name=src]:checked') : null;
      api.post('shiprocket.order_awb', { id: id, courier_id: c ? +c.value : 0 }).then(function (r) { couriers = null; set(r, 'Courier assigned.'); }, function (x) { fail(x, b); });
    }
    if (act === 'pickup') { api.post('shiprocket.order_pickup', { id: id }).then(function (r) { set(r, 'Pickup requested.'); }, function (x) { fail(x, b); }); }
    if (act === 'label' || act === 'invoice') {
      api.post('shiprocket.order_' + act, { id: id }).then(function (r) { links[act] = r.url; msg = (act === 'label' ? 'Label' : 'Invoice') + ' ready. Press Open.'; paint(); }, function (x) { fail(x, b); });
    }
    if (act === 'track') { api.post('shiprocket.order_track', { id: id }).then(function (r) { scans = r.scans; set(r); }, function (x) { fail(x, b); }); }
    if (act === 'cancel') {
      if (!confirm('Cancel this shipment in Shiprocket? (The order here stays as it is.)')) { b.disabled = false; return; }
      api.post('shiprocket.order_cancel', { id: id }).then(function (r) { set(r, 'Cancelled in Shiprocket.'); }, function (x) { fail(x, b); });
    }
  });

  function load() { return api.get('shiprocket.order', { id: id }).then(function (r) { D = r; paint(); }, function () { box.hidden = true; }); }
  load();
});
