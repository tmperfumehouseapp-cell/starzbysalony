/* Analytics page: visitors, reach (people who saw your products), product clicks, website orders, day-by-day chart,
   visit-to-order steps, products / banners reach and clicks, sources with real logos, WhatsApp taps,
   page speed, searches (and searches with no result), broken links, failed payments, checkout problems, script errors.
   Data from analytics.report (range today|yesterday|7d|30d|90d). */
document.addEventListener('tm:ready', function () {
  'use strict';
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function n(x) { return Math.round(Number(x || 0)).toLocaleString('en-IN'); }
  function pc(a, b) { return b ? Math.round(a / b * 1000) / 10 : 0; }
  function ic(id) { return '<svg class="ic"><use href="#' + id + '"/></svg>'; }
  function day(d) { return new Date(d + 'T00:00:00').toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }); }
  var CALM = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var NAMES = { home: 'Home', collection: 'Collection', product: 'Product', offer: 'Offer', about: 'About us', help: 'Help desk', account: 'My account', checkout: 'Checkout', thanks: 'Order placed', other: 'Other' };
  var BEFORE = { today: 'yesterday', yesterday: 'the day before', '7d': 'the 7 days before', '30d': 'the 30 days before', '90d': 'the 90 days before' };
  var range = new URLSearchParams(location.search).get('range') || '7d', seq = 0, D = null, CH = 'visitors';
  if (!BEFORE[range]) { range = '7d'; }

  function count(el, to, fmt) {
    el.classList.remove('db-skel');
    if (CALM) { el.textContent = fmt(to); return; }
    var t0 = null;
    (function step(t) {
      if (t0 === null) { t0 = t; }
      var p = Math.min(1, (t - t0) / 700);
      el.textContent = fmt(to * (1 - Math.pow(1 - p, 3)));
      if (p < 1) { requestAnimationFrame(step); } else { el.textContent = fmt(to); }
    })(performance.now());
  }
  function vs(now, before) {
    if (!before && !now) { return ''; }
    if (!before) { return '<span class="up">▲ new</span> vs 0 ' + BEFORE[range]; }
    var p = Math.round((now - before) / before * 100);
    return '<span class="' + (p >= 0 ? 'up' : 'down') + '">' + (p >= 0 ? '▲ ' : '▼ ') + Math.abs(p) + '%</span> vs ' + BEFORE[range];
  }
  function spark(svg, vals) {
    if (vals.length < 2) { svg.innerHTML = ''; return; }
    var max = Math.max.apply(null, vals.concat([1])), k = vals.length - 1;
    var pts = vals.map(function (v, i) { return (i / k * 120).toFixed(1) + ',' + (32 - v / max * 28).toFixed(1); });
    svg.innerHTML = '<path class="ar" d="M0,34 L' + pts.join(' L') + ' L120,34 Z"/><path class="ln" pathLength="400" d="M' + pts.join(' L') + '"/>';
  }
  function grow(root) {   // bars start at 0 and slide to their width
    requestAnimationFrame(function () { requestAnimationFrame(function () {
      Array.prototype.forEach.call(root.querySelectorAll('i[data-w]'), function (i) { i.style.width = i.getAttribute('data-w') + '%'; });
    }); });
  }

  // ------------------------------------------------------------------ tiles
  function tiles() {
    var t = D.totals, r = D.reach, f = D.funnel, p = D.prev, days = D.daily;
    count($('k-vis'), t.visitors, n); $('k-vis-d').innerHTML = vs(t.visitors, p.visitors) || n(t.sessions) + ' visits';
    count($('k-reach'), r.reach, n); $('k-reach-d').innerHTML = r.imps ? 'saw your products · ' + n(r.imps) + ' times shown' : 'Counting starts now';
    count($('k-clk'), r.clicks, n); $('k-clk-d').innerHTML = r.imps ? '<b>' + r.ctr + '%</b> click rate · ' + (vs(r.clicks, p.clicks) || 'first days') : 'No clicks yet';
    count($('k-ord'), f.ordered, n); $('k-ord-d').innerHTML = f.visits ? '<b>' + pc(f.ordered, f.visits) + '%</b> of visits ordered' : 'No visits yet';
    spark($('sp-vis'), days.map(function (x) { return x.visitors; }));
    spark($('sp-reach'), days.map(function (x) { return x.reach; }));
    spark($('sp-clk'), days.map(function (x) { return x.clicks; }));
    spark($('sp-ord'), days.map(function (x) { return x.ordered; }));
  }

  // ------------------------------------------------------------------ day-by-day chart (line + area, hover shows the day)
  var CHN = { visitors: 'Visitors', reach: 'Reach (people who saw products)', clicks: 'Product clicks', wa: 'WhatsApp taps' };
  function chart() {
    var days = D.daily, el = $('chart');
    $('ch-title').textContent = CHN[CH];
    if (!days.length) { el.innerHTML = '<div class="an-empty">No data yet.</div>'; return; }
    var vals = days.map(function (x) { return x[CH] || 0; }), max = Math.max.apply(null, vals.concat([1]));
    var top = Math.pow(10, Math.floor(Math.log10(max))); top = Math.ceil(max / top) * top || 1;
    var W = 600, H = 200, L = 30, k = Math.max(1, days.length - 1);
    var X = function (i) { return days.length === 1 ? (L + W) / 2 : L + i / k * (W - L - 6); }, Y = function (v) { return 8 + (1 - v / top) * (H - 18); };
    var pts = vals.map(function (v, i) { return X(i).toFixed(1) + ',' + Y(v).toFixed(1); });
    var g = '';
    [0, 0.5, 1].forEach(function (f) { var y = Y(top * f); g += '<line x1="' + L + '" x2="' + W + '" y1="' + y + '" y2="' + y + '"/><text x="0" y="' + (y + 4) + '">' + n(top * f) + '</text>'; });
    el.innerHTML = '<svg viewBox="0 0 ' + W + ' ' + H + '" preserveAspectRatio="none"><defs><linearGradient id="an-grad" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="var(--brand)" stop-opacity=".28"/><stop offset="1" stop-color="var(--brand)" stop-opacity="0"/></linearGradient></defs>' +
      '<g class="grid">' + g + '</g>' + (days.length > 1 ? '<path class="area" d="M' + X(0) + ',' + Y(0) + ' L' + pts.join(' L') + ' L' + X(days.length - 1) + ',' + Y(0) + ' Z"/><path class="line" d="M' + pts.join(' L') + '"/>' : '') +
      '<line class="hl" id="hl" y1="8" y2="' + Y(0) + '" x1="-9" x2="-9"/><circle class="dot" id="dot" r="4.5" cx="' + X(days.length - 1) + '" cy="' + Y(vals[vals.length - 1]) + '"/></svg><div class="an-tip" id="tip"></div>';
    var step = Math.max(1, Math.round(days.length / 6));
    $('axis').innerHTML = days.filter(function (x, i) { return i % step === 0 || i === days.length - 1; }).slice(-7).map(function (x) { return '<span>' + esc(day(x.day)) + '</span>'; }).join('');
    var svg = el.querySelector('svg'), tip = $('tip'), dot = $('dot'), hl = $('hl');
    function at(ev) {
      var b = svg.getBoundingClientRect(), x = (ev.clientX - b.left) / b.width * W;
      var i = Math.max(0, Math.min(days.length - 1, Math.round((x - L) / (W - L - 6) * k)));
      dot.setAttribute('cx', X(i)); dot.setAttribute('cy', Y(vals[i])); hl.setAttribute('x1', X(i)); hl.setAttribute('x2', X(i));
      tip.textContent = day(days[i].day) + ': ' + n(vals[i]) + ' ' + CHN[CH].split(' (')[0].toLowerCase();
      tip.style.left = (X(i) / W * 100) + '%'; tip.classList.add('on');
    }
    svg.addEventListener('pointermove', at); svg.addEventListener('pointerdown', at);
    svg.addEventListener('pointerleave', function () { tip.classList.remove('on'); });
  }

  // ------------------------------------------------------------------ visit → order steps
  function funnel() {
    var f = D.funnel, steps = [['Visits', f.visits, '#0E0E10'], ['Opened a product', f.product, '#3a3a42'], ['Added to cart', f.cart, '#e89b0c'], ['Started checkout', f.checkout, '#8D0B0B'], ['Placed an order', f.ordered, '#0f9a4c']];
    if (!f.visits) { $('funnel').innerHTML = '<div class="an-empty">No visits yet for these dates.</div>'; return; }
    $('funnel').innerHTML = '<div class="fn">' + steps.map(function (s, i) {
      var prev = i ? steps[i - 1][1] : s[1], drop = i && prev ? Math.round((prev - s[1]) / prev * 100) : 0;
      return '<div class="fn-row"><b>' + esc(s[0]) + '</b><span class="v">' + n(s[1]) + '</span><div class="fn-bar"><i data-w="' + Math.max(1, pc(s[1], f.visits)) + '" style="background:' + (s[2] === '#0E0E10' ? 'var(--text)' : s[2]) + '"></i></div>' +
        '<small>' + (i ? pc(s[1], f.visits) + '% of visits' + (drop > 0 ? ' · <span class="fn-drop">' + drop + '% stopped before this step</span>' : '') : 'Every visit to the website') + '</small></div>';
    }).join('') + '</div>';
    grow($('funnel'));
  }

  // ------------------------------------------------------------------ lists
  function list(rows, o) {
    if (!rows.length) { return '<div class="an-empty">' + (o.empty || 'No data yet for these dates.') + '</div>'; }
    var max = Math.max.apply(null, rows.map(function (r) { return r[o.bar] || 0; }).concat([1]));
    return '<div class="' + (o.cls || '') + '" style="--c:' + o.head.length + ';--cm:' + o.head.filter(function (h) { return h[2] !== 'x'; }).length + '"><div class="ls-h"><span>' + esc(o.first) + '</span>' + o.head.map(function (h) { return '<span' + (h[2] ? ' class="' + h[2] + '"' : '') + '>' + esc(h[0]) + '</span>'; }).join('') + '</div>' +
      rows.map(function (r) {
        return '<div class="ls-r">' + '<div class="nm">' + (o.pic ? o.pic(r) : '') + '<span><b title="' + esc(o.title(r)) + '">' + o.name(r) + '</b><div class="bar' + (o.green ? ' g' : '') + '"><i data-w="' + Math.round((r[o.bar] || 0) / max * 100) + '"></i></div></span></div>' +
          o.head.map(function (h) { return '<span class="n' + (h[2] ? ' ' + h[2] : '') + '" data-l="' + esc(h[0]) + '">' + h[1](r) + '</span>'; }).join('') + '</div>';
      }).join('') + '</div>';
  }
  function fill(id, html) { $(id).innerHTML = html; grow($(id)); }
  function clean(t) { return String(t || '').replace(/\s*\|\s*TM ?Perfume ?house\s*$/i, ''); }
  function pt(t) { return '<span class="pt">' + esc(NAMES[t] || t) + '</span>'; }
  function products() {
    var best = Math.max.apply(null, D.products.filter(function (p) { return p.imps >= 20; }).map(function (p) { return p.ctr; }).concat([999]));
    fill('products', list(D.products, {
      cls: 'ls-p', first: 'Product', bar: 'reach', empty: 'No product was shown yet for these dates. Reach and clicks are counted from 24 Nov 2026.',
      pic: function (r) { return r.img ? '<img src="' + esc(api.asset(r.img)) + '" alt="" loading="lazy">' : '<span class="ph">' + ic('i-box') + '</span>'; },
      name: function (r) { return r.id ? '<a href="../products/edit.html?id=' + r.id + '">' + esc(clean(r.title)) + '</a>' : esc(clean(r.title)); }, title: function (r) { return clean(r.title); },
      head: [['Seen by', function (r) { return n(r.reach); }], ['Shown', function (r) { return n(r.imps); }, 'x'], ['Clicks', function (r) { return n(r.clicks); }],
        ['Click rate', function (r) { return '<span class="' + (r.ctr === best ? 'hot' : '') + '">' + r.ctr + '%</span>'; }], ['To cart', function (r) { return n(r.atc); }]]
    }));
  }
  function bannerName(p) {
    var m = /^\/(collections|pages|offers?|blogs)\/([^/]+)/.exec(p);
    return m ? m[2].replace(/[-_]+/g, ' ').replace(/\b\w/g, function (c) { return c.toUpperCase(); }) : p;
  }
  var BRAND = [[/whats|^wa$/i, 'b-wa', '#25D366'], [/insta/i, 'b-ig', 'linear-gradient(45deg,#f9a825,#e1306c 45%,#833ab4)'], [/face|^fb$|meta/i, 'b-fb', '#0866FF'], [/google/i, 'b-gg', '#fff']];
  function logo(s) {
    for (var i = 0; i < BRAND.length; i++) {
      if (BRAND[i][0].test(s)) { return '<span class="logo" style="background:' + BRAND[i][2] + (BRAND[i][1] === 'b-gg' ? ';border:1px solid var(--line)' : '') + '"><svg class="ic" style="width:18px;height:18px"><use href="#' + BRAND[i][1] + '"/></svg></span>'; }
    }
    return '<span class="logo t-bk">' + ic(/direct/i.test(s) ? 'i-globe' : 'i-link') + '</span>';
  }
  function sources() {
    var S = D.sources, tot = S.reduce(function (a, x) { return a + x.sessions; }, 0) || 1, max = Math.max.apply(null, S.map(function (x) { return x.sessions; }).concat([1]));
    fill('sources', S.length ? S.slice(0, 8).map(function (x) {
      return '<div class="src">' + logo(x.source) + '<div class="t"><b>' + esc(x.source) + '</b>' + (x.wa ? ' <small style="color:var(--text-3)">· ' + n(x.wa) + ' WhatsApp taps</small>' : '') + '<div class="bar"><i data-w="' + Math.round(x.sessions / max * 100) + '"></i></div></div><div class="n">' + n(x.sessions) + '<small>' + Math.round(x.sessions / tot * 100) + '%</small></div></div>';
    }).join('') : '<div class="an-empty">No visits yet for these dates.</div>');
  }
  function engagement() {
    var e = D.engagement, m = Math.floor(e.secs / 60), s = e.secs % 60;
    $('eng').innerHTML = '<div><span class="tile t-bk">' + ic('i-layers') + '</span><b>' + e.pages + '</b><span>pages per visit</span></div>' +
      '<div><span class="tile t-or">' + ic('i-timer') + '</span><b>' + (e.secs ? (m ? m + 'm ' : '') + s + 's' : '–') + '</b><span>time per visit (2+ pages)</span></div>' +
      '<div><span class="tile t-pu">' + ic('i-exit') + '</span><b>' + e.bounce + '%</b><span>left after 1 page</span></div>';
    var dv = D.devices, tot = dv.reduce(function (a, x) { return a + x.visitors; }, 0) || 1;
    fill('devices', dv.map(function (x) {
      var nm = x.device === 'mobile' ? 'Phone' : x.device === 'desktop' ? 'Computer' : x.device === 'tablet' ? 'Tablet' : 'Other', p = Math.round(x.visitors / tot * 100);
      return '<div class="row"><span>' + nm + '</span><div class="bar"><i data-w="' + p + '"></i></div><b>' + p + '%</b></div>';
    }).join(''));
  }
  function whatsapp() {
    var by = {}; D.pages.forEach(function (p) { by[p.type] = p; });
    $('pagebig').innerHTML = ['home', 'collection', 'product'].map(function (k) {
      var p = by[k] || { wa: 0, views: 0, rate: 0 };
      return '<div><span>' + esc(NAMES[k]) + ' pages</span><b>' + n(p.wa) + ' taps</b><span>' + n(p.views) + ' views · ' + p.rate + '% of visitors tapped</span></div>';
    }).join('');
    fill('pages', list(D.pages.filter(function (p) { return p.views || p.wa; }), { first: 'Page', bar: 'wa', green: true, name: function (r) { return esc(NAMES[r.type] || r.type); }, title: function (r) { return NAMES[r.type] || r.type; },
      head: [['Views', function (r) { return n(r.views); }], ['Taps', function (r) { return n(r.wa); }], ['Rate', function (r) { return r.rate + '%'; }]] }));
    fill('buttons', list(D.buttons, { first: 'Button', bar: 'clicks', green: true, empty: 'No WhatsApp taps yet.', name: function (r) { return pt(r.page) + esc(r.button || 'WhatsApp'); }, title: function (r) { return r.button; }, head: [['Taps', function (r) { return n(r.clicks); }]] }));
    fill('wapaths', list(D.waPaths, { first: 'Page', bar: 'clicks', green: true, empty: 'No WhatsApp taps yet.', name: function (r) { return pt(r.page) + esc(r.path); }, title: function (r) { return r.path; }, head: [['Taps', function (r) { return n(r.clicks); }]] }));
    fill('numbers', list(D.numbers, { first: 'Number', bar: 'clicks', green: true, empty: 'No WhatsApp taps yet.', name: function (r) { return esc(/^\d+$/.test(r.number) ? '+' + r.number : (r.number || 'Unknown')); }, title: function (r) { return r.number; }, head: [['Taps', function (r) { return n(r.clicks); }]] }));
  }

  // ------------------------------------------------------------------ speed, search, problems
  function secs(ms) { return ms ? (ms / 1000).toFixed(1) + ' s' : '–'; }
  function when(at) { var d = new Date(String(at).replace(' ', 'T')); return isNaN(d) ? '' : d.toLocaleString('en-IN', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }); }
  function big(items) { return items.map(function (x) { return '<div><span>' + esc(x[0]) + '</span><b' + (x[3] ? ' style="color:' + x[3] + '"' : '') + '>' + x[1] + '</b><span>' + x[2] + '</span></div>'; }).join(''); }
  function lab() {
    var L = D.issues && D.lab ? D.lab : (D.lab || {}), T = L.latest, el = $('labspeed');
    if (!T || !T.results || !T.results.length) { el.innerHTML = '<div class="an-empty">The first daily test runs tonight. Scores show here from tomorrow.</div>'; $('labwhen').textContent = "tested by Google's PageSpeed engine every day"; return; }
    $('labwhen').textContent = 'last test ' + when(String(T.at).replace('T', ' ').slice(0, 19) + 'Z') + ' · 0-100, higher is faster';
    function cls(v) { return v >= 90 ? 'g' : (v >= 50 ? 'o' : 'r'); }
    function word(v) { return v >= 90 ? 'Fast' : (v >= 50 ? 'Needs work' : 'Slow'); }
    var pages = ['Home', 'Collection', 'Product'];
    el.innerHTML = '<div class="lab">' + pages.map(function (pg) {
      var ph = T.results.filter(function (r) { return r.page === pg && r.ff === 'mobile'; })[0], pc = T.results.filter(function (r) { return r.page === pg && r.ff === 'desktop'; })[0];
      if (!ph && !pc) { return ''; }
      function ring(r, lab) { return r ? '<div><span class="ring ' + cls(r.score) + '">' + r.score + '</span><small>' + lab + ' · ' + word(r.score) + '</small></div>' : ''; }
      var m = ph || pc;
      return '<div><b class="t">' + esc(pg) + '</b><div class="sc">' + ring(ph, 'Phone') + ring(pc, 'Computer') + '</div>' +
        '<small style="margin-top:8px">On a phone: shows in <b>' + secs(m.lcp) + '</b> · first thing ' + secs(m.fcp) + ' · server ' + secs(m.ttfb) + ' · ' + (m.kb ? Math.round(m.kb) + ' KB' : '') + '</small>' +
        (m.tips && m.tips.length ? '<ul>' + m.tips.map(function (t) { return '<li>' + esc(t.t) + ' (save ~' + secs(t.ms) + ')</li>'; }).join('') + '</ul>' : '') + '</div>';
    }).join('') + '</div>' +
    (L.days && L.days.length > 1 ? '<div class="lab-trend">Phone score, day by day: ' + L.days.slice(-14).map(function (d) { return '<b class="' + cls(d.phone || 0) + '" style="font-weight:700">' + (d.phone == null ? '–' : d.phone) + '</b>'; }).join(' → ') + '</div>' : '');
  }

  // ✅ fixed (where it goes now) / 🔁 Shopify link / ❌ still broken
  function linkState(r) {
    if (r.status === 'fixed') { return '<b style="color:#0f9a4c">✅ Fixed</b> → <a href="' + esc(r.to) + '" target="_blank" rel="noopener">' + esc(r.to) + '</a>'; }
    if (r.status === 'shopify') { return '<b style="color:#0f9a4c">✅ Fixed</b> → sent to Shopify, which forwards to the right page'; }
    return '<b style="color:#d92d20">❌ Still broken</b> (fix it in SEO Center → Redirects)';
  }
  function issues() {
    var I = D.issues || {}, S = I.speed || { pages: 0 }, pf = I.payFail || { count: 0, amount: 0, cod: 0 };
    $('speedbig').innerHTML = S.pages ? big([
      ['Fast', pc(S.fast, S.pages) + '%', n(S.fast) + ' page opens', '#0f9a4c'],
      ['Average', pc(S.average, S.pages) + '%', n(S.average) + ' page opens', '#e89b0c'],
      ['Slow', pc(S.slow, S.pages) + '%', n(S.slow) + ' page opens', '#d92d20']]) : '<div class="an-empty">No speed data yet for these dates.</div>';
    fill('speedpages', list(I.speedPages || [], { first: 'Page', bar: 'lcp', empty: 'No speed data yet.', name: function (r) { return pt(r.page) + esc(r.path); }, title: function (r) { return r.path; },
      head: [['Opens', function (r) { return n(r.opens); }], ['Shows in', function (r) { return '<span class="' + (r.lcp > 4000 ? 'bad' : '') + '">' + secs(r.lcp) + '</span>'; }], ['Slow', function (r) { return '<span class="' + (r.slow ? 'bad' : '') + '">' + pc(r.slow, r.opens) + '%</span>'; }]] }));
    $('speedtot').textContent = S.pages ? 'real visitors · pages show in ' + secs(S.lcp) + ' on average' : 'real visitors';
    $('searchtot').textContent = I.searchTotal ? n(I.searchTotal) + ' searches' : '';
    fill('searches', list(I.searches || [], { first: 'Searched for', bar: 'times', empty: 'No searches yet for these dates.', name: function (r) { return esc(r.term); }, title: function (r) { return r.term; },
      head: [['Times', function (r) { return n(r.times); }], ['People', function (r) { return n(r.people); }, 'x'], ['Results', function (r) { return '<span class="' + (r.results ? '' : 'bad') + '">' + n(r.results) + '</span>'; }]] }));
    fill('nores', list(I.noResults || [], { first: 'Searched for', bar: 'times', empty: 'Every search found something. 👍', name: function (r) { return esc(r.term); }, title: function (r) { return r.term; },
      head: [['Times', function (r) { return n(r.times); }], ['People', function (r) { return n(r.people); }]] }));
    var js = (I.jsErrors || []).reduce(function (a, x) { return a + x.times; }, 0);
    $('probbig').innerHTML = big([
      ['Broken links', n(I.brokenOpen || 0) + ' still broken', n(I.brokenTotal || 0) + ' times a visitor got "page not found" (most are fixed now)', I.brokenOpen ? '#d92d20' : '#0f9a4c'],
      ['Failed payments', n(pf.count), pf.count ? '₹' + n(pf.amount) + ' not paid · ' + n(pf.count - pf.cod) + ' online, ' + n(pf.cod) + ' COD' : 'none', pf.count ? '#d92d20' : ''],
      ['Checkout problems', n(I.ckTotal || 0), n(js) + ' script errors', (I.ckTotal || js) ? '#e89b0c' : '']]);
    fill('broken', list(I.broken || [], { first: 'Broken address (tap to test)', bar: 'times', empty: 'No broken links. 👍', name: function (r) {
      return '<a href="' + esc(r.path) + '" target="_blank" rel="noopener">' + esc(r.path) + ' ↗</a>' + '<small class="an-sub">' + linkState(r) + ' · came from: ' + r.from.map(function (f) { return esc(f.from || 'typed / bookmark / app') + ' (' + n(f.times) + ')'; }).join(', ') + '</small>'; }, title: function (r) { return r.path; },
      head: [['Times', function (r) { return n(r.times); }], ['Last', function (r) { return esc(when(r.last)); }, 'x']] }));
    fill('payfail', list(I.payList || [], { first: 'When', bar: 'amount', empty: 'No failed payments. 👍', name: function (r) { return esc(when(r.at)) + ' · ' + (r.method === 'cod' ? 'COD advance' : 'Online'); }, title: function (r) { return r.at; },
      head: [['Amount', function (r) { return '₹' + n(r.amount); }]] }));
    fill('ckerr', list(I.ckErrors || [], { first: 'Message', bar: 'times', empty: 'No checkout problems. 👍', name: function (r) { return esc(r.error); }, title: function (r) { return r.error; },
      head: [['Times', function (r) { return n(r.times); }], ['Last', function (r) { return esc(when(r.last)); }, 'x']] }));
    fill('jserr', list(I.jsErrors || [], { first: 'Error · page', bar: 'times', empty: 'No script errors. 👍', name: function (r) { return esc(r.error) + '<small class="an-sub">' + esc(r.path) + (r.src ? ' · ' + esc(r.src) : '') + '</small>'; }, title: function (r) { return r.error; },
      head: [['Times', function (r) { return n(r.times); }], ['People', function (r) { return n(r.people); }, 'x']] }));
  }

  function draw() {
    $('sub').textContent = D.label + ' · how people find and use your website';
    tiles(); chart(); funnel(); products();
    fill('banners', list(D.banners, { first: 'Goes to', bar: 'reach', empty: 'No picture links seen yet for these dates.', pic: function () { return '<span class="ph">' + ic('i-image') + '</span>'; },
      name: function (r) { return pt(r.page) + esc(bannerName(r.path)); }, title: function (r) { return r.path; },
      head: [['Seen by', function (r) { return n(r.reach); }], ['Clicks', function (r) { return n(r.clicks); }], ['Rate', function (r) { return r.ctr + '%'; }]] }));
    engagement(); sources();
    fill('landing', list(D.landing, { first: 'Page', bar: 'sessions', name: function (r) { return pt(r.page) + esc(r.path); }, title: function (r) { return r.path; }, head: [['Visits', function (r) { return n(r.sessions); }]] }));
    whatsapp();
    fill('toppages', list(D.topPages, { first: 'Page', bar: 'views', name: function (r) { return pt(r.page) + esc(r.path); }, title: function (r) { return r.path; }, head: [['Views', function (r) { return n(r.views); }]] }));
    issues(); lab();
  }

  /* All Perfume top 30 (owner, 1 Dec 2026): status line + button that copies this list's order to the collection */
  function top30(st) {
    var el = $('top30-st'); if (!el || !st) { return; }
    el.innerHTML = st.count ? 'All Perfume starts with these <b>' + st.count + '</b> products. Last set ' + esc(st.at) + ' (' + esc(st.by) + ').' +
      (st.auto ? ' It updates by itself every day from the last 7 days.' : '') + ' <a href="' + esc(st.collection) + '" target="_blank" rel="noopener">Open All Perfume ↗</a>'
      : 'Not set yet. Press the button to put this list first in All Perfume.';
  }
  (function () {
    var b = $('top30-btn'); if (!b) { return; }
    b.addEventListener('click', function () {
      b.disabled = true; b.textContent = 'Saving…';
      api.post('analytics.toplist', { range: range }).then(function (st) { top30(st); b.textContent = 'Done ✓'; setTimeout(function () { b.textContent = 'Put this top 30 first in All Perfume'; b.disabled = false; }, 2500); },
        function (e) { $('err').textContent = e.message; $('err').style.display = 'block'; b.textContent = 'Put this top 30 first in All Perfume'; b.disabled = false; });
    });
  })();

  function load() {
    var my = ++seq;
    Array.prototype.forEach.call($('range').children, function (b) { b.classList.toggle('on', b.getAttribute('data-r') === range); });
    api.get('analytics.report', { range: range }).then(function (d) { if (my === seq) { D = d; $('err').style.display = 'none'; draw(); top30(d.top30); } },
      function (e) { var f = $('err'); f.textContent = e.message; f.className = 'adm-flash err'; f.style.display = 'block'; });
  }
  $('range').addEventListener('click', function (e) {
    var b = e.target.closest('button[data-r]'); if (!b) { return; }
    range = b.getAttribute('data-r');
    history.replaceState(null, '', location.pathname + '?range=' + range);
    load();
  });
  $('tabs').addEventListener('click', function (e) {
    var b = e.target.closest('button[data-c]'); if (!b || !D) { return; }
    CH = b.getAttribute('data-c');
    Array.prototype.forEach.call(this.children, function (x) { x.classList.toggle('on', x === b); });
    chart();
  });
  load();
});
