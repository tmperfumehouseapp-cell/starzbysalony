/* SEO Center > Google tab: Google Search Console numbers (seo.gsc) and, for the owner, the connection (seo.gsc_save).
   Loads when the tab is first opened (event "seo:tab" from seo.js). Plain JS, no libraries; the chart is a small SVG. */
document.addEventListener('tm:ready', function (ev) {
  'use strict';
  var $ = function (id) { return document.getElementById(id); };
  var user = (ev.detail && ev.detail.user) || {}, OWNER = !!(ev.detail && ev.detail.demo) || user.role === 'owner';
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function n(x) { return Math.round(Number(x || 0)).toLocaleString('en-IN'); }
  function toast(m) { var t = $('toast'); if (!t) { return; } t.textContent = m; t.hidden = false; clearTimeout(toast.t); toast.t = setTimeout(function () { t.hidden = true; }, 2600); }
  function copy(text, msg) {
    function old() { var a = document.createElement('textarea'); a.value = text; a.style.position = 'fixed'; a.style.opacity = '0'; document.body.appendChild(a); a.select(); try { document.execCommand('copy'); } catch (e) { /* ignore */ } a.remove(); }
    if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(text).then(null, old); } else { old(); }
    toast(msg || 'Copied');
  }
  var body = $('g-body'), RANGE = '28d', G = null, Q = '', SHOWQ = 25, loaded = false;
  var SHOP = 'Shop: TM Perfume House (https://tmperfumehouse.com), India. Long-lasting recreated (inspired) perfumes and attars, cash on delivery, free shipping above Rs 999.\n' +
    'Rules: simple English; never write an original designer brand name in clear text (keep it the way our own text writes it); no fake claims.';

  // ------------------------------------------------------------------ not connected yet
  function setup(d) {
    var steps = '<ol class="g-steps">' +
      '<li>Open <a href="https://console.cloud.google.com/projectcreate" target="_blank" rel="noopener">Google Cloud ↗</a> with the shop\'s Google account and make a project (name: <b>TM SEO</b>).</li>' +
      '<li>In that project switch on <a href="https://console.cloud.google.com/apis/library/searchconsole.googleapis.com" target="_blank" rel="noopener">Google Search Console API ↗</a> (button <b>Enable</b>).</li>' +
      '<li>Open <a href="https://console.cloud.google.com/iam-admin/serviceaccounts/create" target="_blank" rel="noopener">Service accounts ↗</a> → name <b>tm-seo</b> → <b>Done</b>. Open it → <b>Keys</b> → <b>Add key</b> → <b>JSON</b>. A file downloads.</li>' +
      '<li>Upload that file below. The admin shows a robot e-mail: add it in <a href="https://search.google.com/search-console/users" target="_blank" rel="noopener">Search Console → Settings → Users and permissions ↗</a> → <b>Add user</b> → permission <b>Restricted</b>.</li></ol>';
    var form = OWNER
      ? '<div class="g-up"><label class="seo-btn primary"><input type="file" id="g-file" accept=".json,application/json" hidden>⬆️ Upload the JSON key file</label><span class="seo-help" style="margin:0">The key is saved locked (encrypted). It can only read Google numbers, never change anything.</span></div>'
      : '<p class="seo-help">Only the owner can connect Google. Ask the owner to do these steps.</p>';
    body.innerHTML = '<div class="card"><h3 class="g-h">Connect Google Search Console</h3><p class="seo-help" style="margin-top:0">See the words people type in Google before they reach the shop, how often the shop shows up, and its place in Google. One time, about 5 minutes.</p>' +
      (d && d.problem ? '<div class="adm-flash err" style="display:block;margin:10px 0">' + esc(d.problem) + '</div>' : '') + steps + form + '</div>';
  }

  // ------------------------------------------------------------------ connected, choose the property / fix access
  function connection(d, open) {
    var sites = d.sites || [];
    var pick = sites.length ? '<select class="adm-inp" id="g-site">' + (d.site ? '' : '<option value="">Choose…</option>') + sites.map(function (s) { return '<option' + (s.url === d.site ? ' selected' : '') + ' value="' + esc(s.url) + '">' + esc(s.url.replace(/^sc-domain:/, '') + (s.url.indexOf('sc-domain:') === 0 ? ' (whole domain)' : '')) + '</option>'; }).join('') + '</select>' +
      (OWNER ? ' <button type="button" class="seo-btn primary" id="g-site-save">Save</button>' : '') : '';
    return '<details class="card g-conn"' + (open ? ' open' : '') + '><summary><b>Google connection</b> <span class="g-ok">' + (d.site && !d.problem ? '✅ ' + esc(d.site.replace(/^sc-domain:/, '')) : '⚠️ needs a step') + '</span></summary>' +
      (d.problem || d.error ? '<div class="adm-flash err" style="display:block;margin:10px 0">' + esc(d.problem || d.error) + '</div>' : '') +
      '<div class="g-robot"><span>Robot e-mail (add it in Search Console → Settings → Users and permissions):</span><code>' + esc(d.email) + '</code><button type="button" class="seo-btn" id="g-copy-mail">Copy</button></div>' +
      (sites.length ? '<div class="g-robot"><span>Property:</span>' + pick + '</div>' : '<p class="seo-help">The robot sees no property yet. Add the e-mail above in <a href="https://search.google.com/search-console/users" target="_blank" rel="noopener">Search Console ↗</a>, wait 1 minute, then <a href="#google" id="g-retry">check again</a>.</p>') +
      (OWNER ? '<div class="g-robot"><label class="seo-btn"><input type="file" id="g-file" accept=".json,application/json" hidden>Upload a new key file</label><button type="button" class="seo-btn" id="g-remove">Disconnect</button></div>' : '') + '</details>';
  }

  // ------------------------------------------------------------------ report
  function change(now, before, lowerIsBetter, unit) {
    if (!before) { return ''; }
    var diff = now - before, pct = Math.round(diff / before * 100);
    if (unit === 'place') { diff = Math.round(diff * 10) / 10; if (!diff) { return '<small class="g-ch">same as before</small>'; } }
    else if (!pct) { return '<small class="g-ch">same as before</small>'; }
    var good = lowerIsBetter ? diff < 0 : diff > 0;
    return '<small class="g-ch ' + (good ? 'up' : 'down') + '">' + (diff > 0 ? '▲ ' : '▼ ') + (unit === 'place' ? Math.abs(diff) : Math.abs(pct) + '%') + ' vs before</small>';
  }
  function chart(daily) {
    if (!daily.length) { return '<div class="seo-empty">No days with data yet.</div>'; }
    var W = 700, H = 150, max = Math.max.apply(null, daily.map(function (x) { return x.clicks; }).concat([1])), bw = W / daily.length, w = Math.min(bw * 0.7, 26);
    var bars = daily.map(function (x, i) {
      var h = Math.max(1, x.clicks / max * (H - 18));
      return '<rect x="' + (i * bw + (bw - w) / 2).toFixed(1) + '" y="' + (H - h).toFixed(1) + '" width="' + w.toFixed(1) + '" height="' + h.toFixed(1) + '" rx="2"><title>' + esc(x.date) + ': ' + n(x.clicks) + ' clicks, shown ' + n(x.impressions) + ' times</title></rect>';
    }).join('');
    return '<svg class="g-chart" viewBox="0 0 ' + W + ' ' + H + '" preserveAspectRatio="none" role="img" aria-label="Clicks from Google per day">' + bars + '</svg>' +
      '<div class="g-axis"><span>' + esc(daily[0].date) + '</span><span>most: ' + n(max) + ' clicks a day</span><span>' + esc(daily[daily.length - 1].date) + '</span></div>';
  }
  function place(p) { return '<span class="g-pl ' + (p <= 3 ? 'top' : (p <= 10 ? 'p1' : 'far')) + '">' + p + '</span>'; }
  function moved(x) {
    if (x.before == null) { return '<small class="g-ch">new</small>'; }
    var d = Math.round((x.before - x.position) * 10) / 10;
    return d ? '<small class="g-ch ' + (d > 0 ? 'up' : 'down') + '">' + (d > 0 ? '▲' : '▼') + Math.abs(d) + '</small>' : '';
  }
  function table(list, kind) {
    if (!list.length) { return '<div class="seo-empty">' + (kind === 'almost' ? 'No words between place 8 and 20 yet.' : (kind === 'low' ? 'Every word on page 1 gets its fair share of clicks. 👍' : 'No data yet.')) + '</div>'; }
    return '<div class="g-t"><div class="g-tr g-th"><span class="g-k">' + (kind === 'pages' ? 'Page' : 'Search words') + '</span><span>Clicks</span><span>Shown</span><span>Place</span>' + (kind === 'almost' || kind === 'low' ? '<span></span>' : '') + '</div>' +
      list.map(function (x, i) {
        var name = kind === 'pages' ? '<a href="' + esc(x.path) + '" target="_blank" rel="noopener">' + esc(x.path) + ' ↗</a>' : esc(x.key) + (kind === 'queries' ? ' ' + moved(x) : '');
        return '<div class="g-tr"><span class="g-k">' + name + '</span><span>' + n(x.clicks) + '</span><span>' + n(x.impressions) + '</span><span>' + place(x.position) + '</span>' +
          (kind === 'almost' || kind === 'low' ? '<span><button type="button" class="seo-btn g-pr" data-p="' + kind + '" data-i="' + i + '" title="Copy prompt for Claude">📋</button></span>' : '') + '</div>';
      }).join('') + '</div>';
  }
  function prompt(kind, x) {
    var head = kind === 'almost'
      ? 'Google shows my shop for the search "' + x.key + '" at place ' + x.position + ' (page 2), ' + x.impressions + ' times in the last ' + G.days + ' days, with ' + x.clicks + ' clicks.\nFind my page that should rank for this search on https://tmperfumehouse.com and tell me exactly what to change to reach page 1: SEO title (max 60 characters), SEO description (max 155), the words to add in the text, 2-3 questions and answers for the page, and which of my other pages should link to it.'
      : 'Google shows my shop on page 1 (place ' + x.position + ') for the search "' + x.key + '", ' + x.impressions + ' times in the last ' + G.days + ' days, but only ' + x.clicks + ' people clicked (' + x.ctr + '%).\nFind my page that shows for this search on https://tmperfumehouse.com and write a better SEO title (max 60 characters) and SEO description (max 155) that make people click: the search words early, a clear benefit, price or offer if true.';
    return head + '\n\n' + SHOP;
  }
  function report(d) {
    G = d;
    var t = d.totals, b = d.before, nb = d.other_clicks;
    var q = d.queries.filter(function (x) { return !Q || x.key.toLowerCase().indexOf(Q) > -1; });
    var dev = (d.devices || []).map(function (x) { return '<div class="seo-row"><span>' + ({ MOBILE: '📱 Phone', DESKTOP: '💻 Computer', TABLET: '📟 Tablet' }[x.key] || esc(x.key)) + '</span><b>' + n(x.clicks) + ' clicks · place ' + x.position + '</b></div>'; }).join('');
    body.innerHTML = connection(d, false) +
      '<div class="g-bar"><div class="seo-seg" id="g-range">' + [['7d', '7 days'], ['28d', '28 days'], ['90d', '3 months']].map(function (r) { return '<button type="button" data-r="' + r[0] + '"' + (r[0] === RANGE ? ' class="on"' : '') + '>' + r[1] + '</button>'; }).join('') + '</div>' +
      '<span class="seo-help g-dates">' + esc(d.from) + ' → ' + esc(d.to) + ' · Google\'s numbers come 2 days late</span><span class="seo-sp"></span><button type="button" class="seo-btn" id="g-fresh">↻ Refresh</button></div>' +
      '<div class="seo-kpis g-kpis">' +
        '<div><span>Clicks from Google</span><b>' + n(t.clicks) + '</b>' + change(t.clicks, b.clicks) + '</div>' +
        '<div><span>Shown in Google</span><b>' + n(t.impressions) + '</b>' + change(t.impressions, b.impressions) + '</div>' +
        '<div><span>Click rate</span><b>' + t.ctr + '%</b>' + change(t.ctr, b.ctr) + '</div>' +
        '<div><span>Average place</span><b>' + t.position + '</b>' + change(t.position, b.position, true, 'place') + '</div></div>' +
      '<div class="card"><h3 class="g-h">Clicks from Google, day by day</h3>' + chart(d.daily) +
        '<p class="seo-help">People who searched the shop\'s name: <b>' + n(d.brand_clicks) + '</b> clicks · new people (other words): <b>' + n(nb) + '</b> clicks. More "new people" = SEO is working.</p></div>' +
      '<div class="seo-grid g-grid">' +
        '<section class="card g-wide"><div class="g-hrow"><h3 class="g-h">What people searched <small>(' + n(d.query_count) + ' searches)</small></h3><input class="adm-inp" id="g-q" placeholder="Search a word" value="' + esc(Q) + '"></div>' +
          '<p class="seo-help" style="margin:0 0 8px">Place = position in Google (1 = first result, 1-10 = page 1). ▲ = moved up since the period before.</p>' +
          table(q.slice(0, SHOWQ), 'queries') + (q.length > SHOWQ ? '<button type="button" class="seo-btn" id="g-more" style="margin-top:8px">Show more</button>' : '') + '</section>' +
        '<section class="card"><h3 class="g-h">🚀 Almost on page 1</h3><p class="seo-help" style="margin:0 0 8px">Shown often at place 8-20. A better title and text can move these to page 1. Tap 📋 to copy a prompt for Claude.</p>' + table(d.almost, 'almost') + '</section>' +
        '<section class="card"><h3 class="g-h">👀 Seen but not clicked</h3><p class="seo-help" style="margin:0 0 8px">On page 1 but few people click: the Google title / description needs to invite the click. Tap 📋.</p>' + table(d.low_ctr, 'low') + '</section>' +
        '<section class="card"><h3 class="g-h">Pages that get Google visitors</h3>' + table(d.pages.slice(0, 20), 'pages') + '</section>' +
        '<section class="card"><h3 class="g-h">Phone or computer</h3>' + (dev || '<div class="seo-empty">No data yet.</div>') + '<p class="seo-help">Checked ' + esc(d.at) + ' (kept 6 hours; ↻ Refresh asks Google again).</p></section>' +
      '</div>';
  }

  // ------------------------------------------------------------------ load + actions
  function draw(d) {
    if (d.ready) { report(d); return; }
    if (!d.connected) { setup(d); return; }
    body.innerHTML = connection(d, true);
  }
  function load(fresh) {
    if (!G) { body.innerHTML = '<div class="card seo-empty">Asking Google…</div>'; }
    var q = { range: RANGE }; if (fresh) { q.fresh = 1; }
    return api.get('seo.gsc', q).then(draw, function (e) { body.innerHTML = '<div class="adm-flash err" style="display:block">' + esc(e && e.message ? e.message : 'Could not load the Google numbers.') + '</div>'; });
  }
  function save(data, msg) {
    return api.post('seo.gsc_save', data).then(function (d) { toast(msg); G = null; return load(); }, function (e) { alert(e && e.message ? e.message : 'Could not save.'); });
  }
  body.addEventListener('change', function (e) {
    if (e.target.id !== 'g-file' || !e.target.files[0]) { return; }
    var f = e.target.files[0];
    if (f.size > 20000) { alert('This file is too big for a Google key file. Choose the JSON file you downloaded from Google Cloud.'); return; }
    var r = new FileReader();
    r.onload = function () { save({ key: String(r.result) }, 'Key saved ✓'); };
    r.readAsText(f);
  });
  body.addEventListener('click', function (e) {
    var t = e.target.closest('button, a, [data-r]'); if (!t) { return; }
    if (t.matches('#g-range [data-r]')) { RANGE = t.getAttribute('data-r'); G = null; load(); return; }
    if (t.id === 'g-fresh') { t.disabled = true; t.textContent = '↻ Asking Google…'; load(true); return; }
    if (t.id === 'g-more') { SHOWQ += 50; report(G); return; }
    if (t.id === 'g-copy-mail') { copy(t.parentNode.querySelector('code').textContent, 'E-mail copied'); return; }
    if (t.id === 'g-retry') { e.preventDefault(); G = null; load(); return; }
    if (t.id === 'g-site-save') { save({ site: $('g-site').value }, 'Saved ✓'); return; }
    if (t.id === 'g-remove') { if (confirm('Disconnect Google Search Console? The saved key is deleted.')) { save({ remove: 1 }, 'Disconnected'); } return; }
    if (t.classList.contains('g-pr')) { var list = t.getAttribute('data-p') === 'almost' ? G.almost : G.low_ctr; copy(prompt(t.getAttribute('data-p'), list[+t.getAttribute('data-i')]), 'Copied. Paste it in the Claude chat.'); }
  });
  body.addEventListener('input', function (e) {
    if (e.target.id !== 'g-q') { return; }
    var v = e.target.value, pos = e.target.selectionStart;
    clearTimeout(body.t); body.t = setTimeout(function () { Q = v.trim().toLowerCase(); SHOWQ = 25; report(G); var i = $('g-q'); i.focus(); try { i.setSelectionRange(pos, pos); } catch (x) { /* ignore */ } }, 250);
  });
  document.addEventListener('seo:tab', function (e) { if (e.detail === 'google' && !loaded) { loaded = true; load(); } });
});
