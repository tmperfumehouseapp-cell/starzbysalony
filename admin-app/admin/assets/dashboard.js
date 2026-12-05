/* Home (dashboard): a short summary of the day, 4 money tiles with a period switch (today / yesterday / 7 / 30 days),
   latest orders with product photos, to-do list, 14-day chart, website traffic with real logos, server health.
   Data from dashboard.stats (refreshed every minute) and dashboard.search. */
document.addEventListener('tm:ready', function (ev) {
  'use strict';
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function rs(n) { return '₹' + Math.round(Number(n) || 0).toLocaleString('en-IN'); }
  function num(n) { return Number(n || 0).toLocaleString('en-IN'); }
  function day(d) { var x = new Date(d + 'T00:00:00'); return x.toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }); }
  function ic(id) { return '<svg class="ic"><use href="#' + id + '"/></svg>'; }
  var CALM = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  var h = new Date().getHours();
  var name = ev.detail.demo ? '' : String((ev.detail.user && ev.detail.user.name) || '').split(' ')[0];
  $('hello').textContent = (h < 12 ? 'Good morning' : (h < 17 ? 'Good afternoon' : 'Good evening')) + (name ? ', ' + name : '');
  $('today').textContent = new Date().toLocaleDateString('en-IN', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
  if (ev.detail.demo) { return; }

  // count-up for a number (keeps the final text exact)
  function count(el, to, fmt) {
    el.classList.remove('db-skel');
    var from = Number(el.getAttribute('data-v') || 0);
    el.setAttribute('data-v', to);
    if (CALM || from === to) { el.textContent = fmt(to); return; }
    var t0 = null, dur = 700;
    function step(t) {
      if (t0 === null) { t0 = t; }
      var p = Math.min(1, (t - t0) / dur), e = 1 - Math.pow(1 - p, 3);
      el.textContent = fmt(from + (to - from) * e);
      if (p < 1) { requestAnimationFrame(step); } else { el.textContent = fmt(to); }
    }
    requestAnimationFrame(step);
  }
  var LABEL = { today: 'all of yesterday', yesterday: 'the day before', '7d': 'the 7 days before', '30d': 'the 30 days before' };
  function diff(now, before, money) {
    if (!before && !now) { return 'Nothing yet'; }
    if (!before) { return '<span class="up">▲ new</span> vs 0 ' + LABEL[P]; }
    var p = Math.round((now - before) / before * 100);
    return '<span class="' + (p >= 0 ? 'up' : 'down') + '">' + (p >= 0 ? '▲ ' : '▼ ') + Math.abs(p) + '%</span> vs ' + (money ? rs(before) : num(before)) + ' ' + LABEL[P];
  }
  function spark(svg, vals) {
    if (!vals.length) { svg.innerHTML = ''; return; }
    var max = Math.max.apply(null, vals.concat([1])), n = vals.length - 1 || 1;
    var pts = vals.map(function (v, i) { return (i / n * 120).toFixed(1) + ',' + (32 - v / max * 28).toFixed(1); });
    svg.innerHTML = '<path class="ar" d="M0,34 L' + pts.join(' L') + ' L120,34 Z"/><path class="ln" pathLength="400" d="M' + pts.join(' L') + '"/>';
  }

  // ------------------------------------------------------------------ numbers
  var S = null, CH = 'sales', P = 'today', drawn = false;
  var HREF_DATE = { today: 'today', yesterday: 'yesterday', '7d': '7d', '30d': '30d' };

  function kpis() {
    var s = S.sales;
    if (!s || !s.periods) { ['k-sales', 'k-orders', 'k-paid', 'k-collect'].forEach(function (k) { $(k).classList.remove('db-skel'); $(k).textContent = '–'; }); return; }
    var pr = s.periods[P], now = pr.now, be = pr.before;
    count($('k-sales'), now.sales, rs); $('k-sales-d').innerHTML = diff(now.sales, be.sales, true);
    count($('k-orders'), now.orders, function (v) { return num(Math.round(v)); }); $('k-orders-d').innerHTML = diff(now.orders, be.orders, false);
    count($('k-paid'), now.paid, rs); $('k-paid-d').innerHTML = now.sales ? Math.round(now.paid / now.sales * 100) + '% of sales is in your account' : 'Nothing received yet';
    count($('k-collect'), now.collect, rs); $('k-collect-d').innerHTML = now.collect ? 'The courier collects this on delivery' : 'Nothing to collect';
    var d = HREF_DATE[P];
    $('kl-sales').href = $('kl-orders').href = 'orders/index.html?date=' + d;
    $('kl-paid').href = 'orders/index.html?date=' + d + '&payment=paid';
    $('kl-collect').href = 'orders/index.html?date=' + d + '&payment=pending,partially_paid';
    var series = (P === '30d' ? s.days30 : s.days) || [];
    spark($('sp-sales'), series.map(function (x) { return x.sales; }));
    spark($('sp-orders'), series.map(function (x) { return x.orders; }));
    spark($('sp-paid'), series.map(function (x) { return x.paid; }));
    spark($('sp-collect'), series.map(function (x) { return x.collect; }));
  }

  // a few plain sentences about the chosen period + buttons for what to do next
  function summary() {
    var s = S.sales, A = S.attention || [], t = S.traffic;
    var nm = { today: 'Today', yesterday: 'Yesterday', '7d': 'In the last 7 days', '30d': 'In the last 30 days' }[P];
    $('ai-title').textContent = { today: 'Your day in short', yesterday: 'Yesterday in short', '7d': 'Your week in short', '30d': 'Your month in short' }[P];
    var txt = '';
    if (s && s.periods) {
      var now = s.periods[P].now, be = s.periods[P].before;
      if (!now.orders) { txt = nm + ' there are <b>no orders yet</b>.'; }
      else {
        txt = nm + ' you got <b>' + num(now.orders) + ' order' + (now.orders === 1 ? '' : 's') + '</b> worth <b>' + rs(now.sales) + '</b>';
        if (be.sales) { var p = Math.round((now.sales - be.sales) / be.sales * 100); txt += ' (' + (p >= 0 ? p + '% more' : Math.abs(p) + '% less') + ' than ' + LABEL[P] + ')'; }
        txt += '. <b>' + rs(now.paid) + '</b> is already received' + (now.collect ? ' and <b>' + rs(now.collect) + '</b> is still to collect (COD)' : '') + '.';
        txt += ' Average order: <b>' + rs(now.sales / now.orders) + '</b>.';
      }
    }
    if (t && P === 'today') { txt += ' <b>' + num(t.today.visitors) + '</b> people visited the website today.'; }
    var todo = A.filter(function (a) { return a.n > 0; });
    txt += todo.length ? ' You have <b>' + todo.length + ' thing' + (todo.length === 1 ? '' : 's') + '</b> to look at.' : ' Nothing is waiting for you. 👏';
    var el = $('ai-text'); el.classList.remove('db-skel'); el.innerHTML = txt;
    var CI = { unfulfilled: 'i-box', unpaid: 'i-wallet', links: 'i-link', out: 'i-empty', low: 'i-empty', rto: 'i-back', devices: 'i-shield', drafts: 'i-page', shipped: 'i-truck' };
    $('ai-chips').innerHTML = todo.slice(0, 3).map(function (a) {
      return '<a class="chip" href="' + esc(a.href) + '">' + ic(CI[a.key] || 'i-clock') + esc(a.label) + ' · ' + num(a.n) + '</a>';
    }).join('') + '<a class="chip" href="orders/create.html">' + ic('i-plus') + 'Create order</a>';
  }

  var ATT = {
    unfulfilled: ['i-box', 't-or', 'Pack them and send to Shiprocket'], unpaid: ['i-wallet', 't-am', 'COD or part paid, money still to come'],
    links: ['i-link', 't-bl', 'Customer has not paid the link yet'], shipped: ['i-truck', 't-bk', 'With the courier now'],
    rto: ['i-back', 't-rd', 'Last 30 days'], drafts: ['i-page', 't-pu', 'Finish or delete them'],
    out: ['i-empty', 't-rd', 'Customers cannot buy these'], low: ['i-empty', 't-am', 'Order more soon'], devices: ['i-shield', 't-rd', 'Someone wants to log in'],
    paywatch: ['i-shield', 't-rd', 'Paid but not confirmed by the page: the order was made automatically (last 7 days)']
  };
  function todo() {
    var A = (S.attention || []).slice().sort(function (a, b) { return (b.n > 0) - (a.n > 0); });
    $('att').innerHTML = A.length ? A.map(function (a) {
      var m = ATT[a.key] || ['i-clock', 't-bk', ''];
      return '<a class="db-a' + (a.n ? '' : ' zero') + '" href="' + esc(a.href) + '"><span class="tile ' + (a.n ? m[1] : 't-gr') + '">' + ic(m[0]) + '</span><span>' +
        esc(a.n ? a.label : a.label.replace(/^Orders/, 'No orders')) + '<small>' + esc(a.n ? (a.note || m[2]) : 'All done') + '</small></span><b class="n">' + (a.n ? num(a.n) : '✓') + '</b></a>';
    }).join('') : '<div class="db-na">All clear.</div>';
  }

  var PAY = { paid: ['Paid', 'p-g'], partially_paid: ['Part paid', 'p-y'], pending: ['To collect', 'p-y'], refunded: ['Refunded', 'p-n'], partially_refunded: ['Part refunded', 'p-n'], voided: ['Voided', 'p-n'] };
  var SHIP = { unfulfilled: ['To ship', 'p-b'], shipped: ['Shipped', 'p-b'], delivered: ['Delivered', 'p-g'], cancelled: ['Cancelled', 'p-r'], rto: ['RTO', 'p-r'] };
  function recent() {
    var R = S.recent || [];
    $('recent').innerHTML = R.length ? R.map(function (o) {
      var when = o.at ? new Date(o.at.replace(' ', 'T')) : null;
      var pay = PAY[o.payment] || [o.payment, 'p-n'], sh = SHIP[o.fulfillment] || [o.fulfillment, 'p-n'];
      var pill = o.fulfillment === 'cancelled' || o.fulfillment === 'rto' || o.fulfillment === 'delivered' ? sh : (o.payment === 'paid' ? sh : pay);
      return '<a class="db-o" href="orders/view.html?id=' + o.id + '">' + (o.img ? '<img src="' + esc(api.asset(o.img)) + '" alt="" loading="lazy">' : '<span class="ph">' + ic('i-bag') + '</span>') +
        '<span class="t"><b>' + esc(o.number) + ' · ' + esc(o.name || 'Customer') + '</b><span>' + (o.items ? num(o.items) + ' item' + (o.items === 1 ? '' : 's') + ' · ' : '') +
        (when ? when.toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }) + ', ' + when.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' }) : '') +
        (o.source ? ' · ' + esc(o.source) : '') + '</span></span><span class="pill ' + pill[1] + '">' + esc(pill[0]) + '</span><span class="amt">' + rs(o.total) + '</span></a>';
    }).join('') : '<div class="db-na">No orders yet.</div>';
  }

  // traffic sources with the real brand logos
  var BRAND = [
    [/whats|wa\b/i, 'b-wa', '#25D366', 'WhatsApp'], [/insta|\big\b/i, 'b-ig', 'linear-gradient(45deg,#f9a825,#e1306c 45%,#833ab4)', 'Instagram'],
    [/face|fb|meta/i, 'b-fb', '#0866FF', 'Facebook'], [/google/i, 'b-gg', '#fff', 'Google']
  ];
  function logo(src) {
    for (var i = 0; i < BRAND.length; i++) {
      if (BRAND[i][0].test(src)) {
        var b = BRAND[i];
        return '<span class="logo" style="background:' + b[2] + (b[1] === 'b-gg' ? ';border:1px solid var(--line)' : '') + '"><svg class="ic" style="width:18px;height:18px"><use href="#' + b[1] + '"/></svg></span>';
      }
    }
    return '<span class="logo t-bk">' + ic(/direct|none|^$/i.test(src) ? 'i-globe' : 'i-eye') + '</span>';
  }
  function traffic() {
    var t = S.traffic;
    if (!t) { $('sources').innerHTML = '<div class="db-na">Traffic is not available.</div>'; $('live').lastChild.textContent = 'Live visitors not available'; return; }
    $('live').lastChild.textContent = num(t.live) + (t.live === 1 ? ' person' : ' people') + ' on the website now';
    var src = (t.sources || []).slice(0, 6), max = Math.max.apply(null, [1].concat(src.map(function (x) { return x.sessions; })));
    var tot = src.reduce(function (a, x) { return a + x.sessions; }, 0) || 1;
    $('sources').innerHTML = src.length ? src.map(function (x) {
      var w = Math.round(x.sessions / max * 100);
      return '<div class="src">' + logo(x.source || 'Direct') + '<div class="t"><b>' + esc(x.source || 'Direct') + '</b><div class="bar"><i style="width:' + (drawn || CALM ? w : 0) + '%" data-w="' + w + '"></i></div></div>' +
        '<div class="n">' + num(x.sessions) + '<small>' + Math.round(x.sessions / tot * 100) + '%</small></div></div>';
    }).join('') : '<div class="db-na">No visits recorded yet.</div>';
    if (!drawn) { requestAnimationFrame(function () { requestAnimationFrame(function () { Array.prototype.forEach.call($('sources').querySelectorAll('.bar i'), function (i) { i.style.width = i.getAttribute('data-w') + '%'; }); }); }); }
    var dv = t.devices || [], dt = dv.reduce(function (a, x) { return a + x.visitors; }, 0) || 1;
    $('devices').innerHTML = dv.map(function (x) {
      var n = x.device === 'mobile' ? 'Phone' : x.device === 'desktop' ? 'Computer' : x.device === 'tablet' ? 'Tablet' : (x.device || 'Other');
      return '<span>' + ic(x.device === 'desktop' ? 'i-globe' : 'i-phone') + esc(n) + ' <b>' + Math.round(x.visitors / dt * 100) + '%</b></span>';
    }).join('') + ((t.pages || [])[0] ? '<span>Most viewed <b style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;display:inline-block;vertical-align:bottom">' + esc(t.pages[0].path) + '</b></span>' : '');
  }

  function glance() {
    var d = S, s = d.sales;
    ['products', 'collections', 'orders', 'customers'].forEach(function (k) { $('s-' + k).textContent = num(d[k]); });
    $('month').innerHTML = s ? '<span>Last 7 days<b>' + rs(s.week.sales) + '</b></span><span>Last 30 days<b>' + rs(s.month.sales) + '</b></span><span>Average order (7 days)<b>' + rs(s.week.orders ? s.week.sales / s.week.orders : 0) + '</b></span>' : '';
  }

  function draw() { summary(); kpis(); recent(); todo(); traffic(); chart(); glance(); server(S.server); drawn = true; }

  function chart() {
    var s = S.sales, t = S.traffic, rows;
    if (CH === 'visitors') {
      var by = {}; ((t && t.days) || []).forEach(function (x) { by[x.day] = x.visitors; });
      rows = ((s && s.days) || []).map(function (x) { return { day: x.day, v: by[x.day] || 0 }; });
    } else {
      rows = ((s && s.days) || []).map(function (x) { return { day: x.day, v: CH === 'sales' ? x.sales : x.orders }; });
    }
    $('ch-title').textContent = { sales: 'Sales', orders: 'Orders', visitors: 'Visitors' }[CH];
    if (!rows.length) { $('chart').innerHTML = '<div class="db-na">Not available.</div>'; return; }
    var max = Math.max.apply(null, rows.map(function (r) { return r.v; }).concat([1])), last = rows.length - 1;
    $('chart').innerHTML = rows.map(function (r, i) {
      var label = CH === 'sales' ? rs(r.v) : num(r.v);
      return '<div class="db-bar' + (i === last ? ' today' : '') + '" title="' + esc(day(r.day) + ': ' + label) + '"><b>' + esc(label) + '</b><i style="height:' + Math.max(1.5, r.v / max * 100) + '%;animation-delay:' + (i * 35) + 'ms"></i><em>' + (i === last ? 'Today' : (i % 2 === last % 2 ? esc(day(r.day)) : '')) + '</em></div>';
    }).join('');
    var tot = rows.reduce(function (a, r) { return a + r.v; }, 0), wk = rows.slice(-7).reduce(function (a, r) { return a + r.v; }, 0), prev = rows.slice(0, 7).reduce(function (a, r) { return a + r.v; }, 0);
    var f = CH === 'sales' ? rs : num, p = prev ? Math.round((wk - prev) / prev * 100) : null;
    $('sum').innerHTML = '<span>14 days<b>' + f(tot) + '</b></span><span>This week<b>' + f(wk) + '</b></span><span>Week before<b>' + f(prev) + '</b></span>' +
      (p !== null ? '<span>Change<b class="' + (p >= 0 ? 'up' : 'down') + '">' + (p >= 0 ? '▲ ' : '▼ ') + Math.abs(p) + '%</b></span>' : '');
  }
  document.querySelector('.db-tabs').addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b || !S) { return; }
    CH = b.getAttribute('data-ch');
    Array.prototype.forEach.call(this.children, function (x) { x.classList.toggle('on', x === b); });
    chart();
  });
  $('per').addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b) { return; }
    P = b.getAttribute('data-p');
    Array.prototype.forEach.call(this.children, function (x) { x.classList.toggle('on', x === b); x.setAttribute('aria-selected', x === b ? 'true' : 'false'); });
    if (S) { summary(); kpis(); }
  });

  function meter(label, val, pct, note) {
    var c = pct == null ? '' : (pct >= 85 ? 'hi' : pct >= 65 ? 'mid' : '');
    return '<div class="db-m"><div class="l">' + label + '</div><div class="n">' + val + '</div>' + (pct == null ? '' : '<div class="g"><i class="' + c + '" style="width:' + Math.min(100, Math.max(2, pct)) + '%"></i></div>') + (note ? '<small>' + note + '</small>' : '') + '</div>';
  }
  function server(v) {
    if (!v) { $('srv').innerHTML = '<div class="db-na">Server details are not available.</div>'; return; }
    var h = '';
    if (v.load) {
      var cpus = v.cpus || 1, pct = Math.round(v.load[0] / cpus * 100);
      h += meter('Processor (CPU)', pct + '%', pct, (v.cpus || '?') + ' CPU' + (cpus > 1 ? 's' : '') + ' · ' + (pct < 65 ? 'relaxed' : pct < 85 ? 'busy' : 'very busy'));
    } else { h += meter('Processor (CPU)', 'n/a', null, 'The host does not share it'); }
    if (v.memory) { var mp = Math.round(v.memory.used / v.memory.total * 100); h += meter('Memory', mp + '%', mp, v.memory.used + ' of ' + v.memory.total + ' GB used'); }
    else { h += meter('Memory', 'n/a', null, 'The host does not share it'); }
    if (v.disk) { var dp = Math.round(v.disk.used / v.disk.total * 100); h += meter('Disk', dp + '%', dp, v.disk.used + ' of ' + v.disk.total + ' GB used'); }
    else { h += meter('Disk', 'n/a', null, ''); }
    var dbp = Math.min(100, Math.round(v.dbMs / 50 * 100));
    h += meter('Database speed', v.dbMs + ' ms', dbp, v.dbMs < 5 ? 'Very fast' : (v.dbMs < 20 ? 'Good' : 'Slow right now'));
    $('srv').innerHTML = h;
    $('srv-foot').innerHTML = (v.dbMb != null ? '<span>Database size <b>' + v.dbMb + ' MB</b></span>' : '') + (v.uptimeDays != null ? '<span>Server running for <b>' + v.uptimeDays + ' days</b></span>' : '') +
      '<span>Problems logged today <b class="' + (v.errorsToday ? 'down' : 'up') + '">' + num(v.errorsToday) + '</b></span>';
    $('srv-time').textContent = 'updated ' + new Date().toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' });
  }

  function load() { return api.get('dashboard.stats').then(function (d) { S = d; draw(); }, function () { if (!S) { var e = $('ai-text'); e.classList.remove('db-skel'); e.textContent = 'Could not load the numbers. Please refresh the page.'; } }); }
  load();
  setInterval(function () { if (!document.hidden) { load(); } }, 60000);

  // ------------------------------------------------------------------ search
  var q = $('q'), res = $('res'), timer = null, seq = 0, sel = -1;
  var ICON = { go: 'i-link', orders: 'i-bag', products: 'i-box', collections: 'i-circle', customers: 'i-eye' };
  function links() { return Array.prototype.slice.call(res.querySelectorAll('.db-r')); }
  function mark(i) { var L = links(); sel = Math.max(-1, Math.min(L.length - 1, i)); L.forEach(function (a, n) { a.classList.toggle('on', n === sel); if (n === sel) { a.scrollIntoView({ block: 'nearest' }); } }); }
  function show(d) {
    if (!d.groups.length) { res.innerHTML = '<div class="db-none">Nothing found for “' + esc(d.q) + '”. Try a perfume name, SKU, order number or phone.</div>'; }
    else {
      res.innerHTML = d.groups.map(function (g) {
        return '<div class="db-g">' + esc(g.label) + '</div>' + g.items.map(function (it) {
          return '<a class="db-r" role="option" href="' + esc(it.href) + '">' + (it.img ? '<img src="' + esc(api.asset(it.img)) + '" alt="" loading="lazy">' : '<span class="ph">' + ic(ICON[g.type] || 'i-link') + '</span>') +
            '<span><b>' + esc(it.title) + '</b><small>' + esc(it.sub || '') + '</small></span></a>';
        }).join('');
      }).join('');
    }
    res.hidden = false; sel = -1;
  }
  function run() {
    var v = q.value.trim(), my = ++seq;
    if (!v) { res.hidden = true; return; }
    api.get('dashboard.search', { q: v }).then(function (d) { if (my === seq) { show(d); } }, function () { if (my === seq) { res.innerHTML = '<div class="db-none">Search is not available right now.</div>'; res.hidden = false; } });
  }
  q.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 200); });
  q.addEventListener('focus', function () { if (q.value.trim() && res.innerHTML) { res.hidden = false; } });
  q.addEventListener('keydown', function (e) {
    if (e.key === 'ArrowDown') { e.preventDefault(); mark(sel + 1); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); mark(sel - 1); }
    else if (e.key === 'Enter') { var L = links(); var a = L[sel >= 0 ? sel : 0]; if (a) { e.preventDefault(); location.href = a.href; } }
    else if (e.key === 'Escape') { res.hidden = true; q.blur(); }
  });
  document.addEventListener('click', function (e) { if (!e.target.closest('.db-search')) { res.hidden = true; } });
  document.addEventListener('keydown', function (e) {
    if (e.key === '/' && document.activeElement && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName)) { e.preventDefault(); q.focus(); }
  });
  $('chips').addEventListener('click', function (e) { var b = e.target.closest('button'); if (!b) { return; } q.value = b.textContent; q.focus(); run(); });
});
