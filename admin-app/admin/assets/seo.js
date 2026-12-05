/* SEO Center: today's tasks (with "Copy prompt for Claude"), dashboard (numbers of Analytics) and Diagnose.
   Data: seo.tasks, seo.task_save, seo.dashboard (range), seo.diagnose. No paid API: the prompt is copied and pasted
   into the Claude chat, and Claude's answer is put in the place "Open to fix" opens. */
document.addEventListener('tm:ready', function () {
  'use strict';
  var $ = function (id) { return document.getElementById(id); };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function n(x) { return Math.round(Number(x || 0)).toLocaleString('en-IN'); }
  var toastT = null;
  function toast(m) { var t = $('toast'); t.textContent = m; t.hidden = false; clearTimeout(toastT); toastT = setTimeout(function () { t.hidden = true; }, 2600); }
  function fail(e) { var f = $('err'); f.textContent = e && e.message ? e.message : 'Something went wrong.'; f.className = 'adm-flash err'; f.style.display = 'block'; }
  function copy(text) {
    function old() { var a = document.createElement('textarea'); a.value = text; a.style.position = 'fixed'; a.style.opacity = '0'; document.body.appendChild(a); a.select(); try { document.execCommand('copy'); } catch (e) { /* ignore */ } a.remove(); }
    if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(text).then(function () { toast('Copied. Paste it in the Claude chat.'); }, function () { old(); toast('Copied. Paste it in the Claude chat.'); }); } else { old(); toast('Copied. Paste it in the Claude chat.'); }
  }

  // ------------------------------------------------------------------ prompts for Claude
  var SHOP = 'Shop: TM Perfume House (https://tmperfumehouse.com), India. Long-lasting recreated (inspired) perfumes and attars, 22-25% perfume oil, cash on delivery, free shipping above Rs 999, 30-day returns.\n' +
    'Rules: simple English; never write an original designer brand name in clear text (keep it the way our own text writes it, e.g. "YS| B|@ck 0p!um"); every product gets its own sentences (no copy-paste between products); no fake claims.';
  function facts(f) { return Object.keys(f || {}).map(function (k) { return '- ' + k.replace(/_/g, ' ') + ': ' + (f[k] === '' ? '(empty)' : f[k]); }).join('\n'); }
  function prompt(t) {
    var F = t.facts || {}, ask = {
      p_title: 'Write the Google title and Google line for this product page.\nGive me exactly:\nSEO title: (max 60 characters: perfume name + who it is for + main benefit, ends with "| TM Perfume House")\nSEO description: (max 155 characters, complete sentence: smell, how long it lasts, one shop benefit)',
      p_desc: 'Write a better product description for this product page. Keep anything true from the current text.\nGive me exactly, ready to paste:\n1) 2 short paragraphs (what it smells like, who it is for, when to wear it)\n2) Smells like: ... | Top notes: ... | Heart notes: ... | Base notes: ...\n3) Lasts: ... | Best for: ... | Season: ... | For: men / women / everyone\n4) 3 questions and answers customers ask (long lasting? like the original? COD?)',
      p_alt: 'Write a short description (alt text) for each photo of this product, ' + (F.photos_without_alt || 'each') + ' photos. Each one under 120 characters, different for each photo, describing what is in the photo (bottle, box, notes, model) with the perfume name once. Give me a numbered list.',
      c_desc: 'Write the intro for this collection page.\nGive me exactly:\n1) Intro: 2-3 lines with the words people search for this group of perfumes\n2) 3 questions and answers (short) about this collection\n3) SEO title (max 60 characters) and SEO description (max 155 characters)',
      redirect: 'Visitors land on this broken address of my shop. Find the best matching live page on https://tmperfumehouse.com (check the sitemap) and add a 301 redirect from the old address to it. If nothing matches, send it to the closest collection.',
      nores: 'Customers search my shop for this word but find nothing. Tell me: is there a product of mine they mean (then add this word to that product so search finds it), or is it a product I should add? Give me the exact change.',
      slow: 'This page of my shop is slow for real customers. Find out why (photos, banners, scripts) and fix it on the website, then tell me the before/after.',
      jserr: 'This script error happens for several customers on this page of my shop. Find the cause in the website code and fix it, then tell me what was broken.'
    }[t.kind] || t.todo;
    return 'SEO Center task: ' + t.kind_label + ' - ' + t.title + '\n\n' + ask + '\n\nFacts from my shop:\n' + facts(F) + '\n\n' + SHOP;
  }

  // ------------------------------------------------------------------ tasks
  var T = null, KIND = '', SHOW = 20;
  var SHOWN = { product: 'Product', address: 'Page', views_30d: 'Visits (30 days)', sold: 'Sold', price: 'Price', photos_without_alt: 'Photos without text', length_now: 'Description letters now',
    products: 'Products', broken_address: 'Address', visits_30d: 'Visits (30 days)', came_from: 'Came from', searched_for: 'Searched', times_30d: 'Times (30 days)', people: 'People',
    opens_14d: 'Opens (14 days)', slow_share: 'Slow', shows_in_ms: 'Shows in (ms)', error: 'Error', times_7d: 'Times (7 days)' };
  function card(t, small) {
    var f = t.facts || {}, chips = Object.keys(SHOWN).filter(function (k) { return f[k] !== undefined && f[k] !== '' && f[k] !== 0; }).slice(0, 5)
      .map(function (k) { return '<span>' + esc(SHOWN[k]) + ': <b>' + esc(k === 'price' ? '₹' + n(f[k]) : f[k]) + '</b></span>'; }).join('');
    var done = t.status !== 'open';
    return '<div class="seo-task' + (done ? ' is-done' : '') + '" data-id="' + t.id + '"><span class="k">' + esc(t.kind_label) + '</span><h4>' + esc(t.title) + '</h4>' +
      (small ? '' : '<p class="todo">' + esc(t.todo) + '</p><p class="why">Why: ' + esc(t.why) + '</p>') +
      (chips ? '<div class="facts">' + chips + '</div>' : '') +
      (done ? '<p class="why" style="margin-top:6px">' + (t.auto ? '✅ Fixed (checked by the shop)' : (t.status === 'skipped' ? '⏭️ Skipped' : '✅ Done')) + (t.done_by && !t.auto ? ' by ' + esc(t.done_by) : '') + (t.done_at ? ' · ' + esc(t.done_at.slice(0, 16)) : '') + ' <button type="button" class="seo-btn" data-act="open" style="padding:3px 8px;margin-left:6px">Undo</button></p>' :
        '<div class="acts"><button type="button" class="seo-btn primary" data-act="prompt">📋 Copy prompt for Claude</button>' +
        (t.link ? '<a class="seo-btn" href="../' + esc(t.link) + '" target="_blank" rel="noopener">Open to fix ↗</a>' : '') +
        '<button type="button" class="seo-btn ok" data-act="done">✓ Done</button><button type="button" class="seo-btn" data-act="skipped">Skip</button></div>') + '</div>';
  }
  function drawTasks() {
    var open = T.open.length, today = T.today.length;
    $('t-count').textContent = today;
    $('t-done-today').textContent = T.done_today; $('t-done-week').textContent = T.done_week; $('t-open').textContent = n(Object.keys(T.counts).reduce(function (a, k) { return a + (T.counts[k].open || 0); }, 0));
    $('t-bar').style.width = Math.min(100, Math.round(T.done_today / Math.max(1, T.daily) * 100)) + '%';
    $('today').innerHTML = today ? T.today.map(function (t) { return card(t, false); }).join('') : '<div class="card seo-empty">Nothing to do today. 🎉 Run <b>Diagnose</b> for a full check.</div>';
    var kinds = Object.keys(T.kinds).filter(function (k) { return T.counts[k] && T.counts[k].open; });
    $('kinds').innerHTML = '<button type="button" data-k=""' + (KIND ? '' : ' class="on"') + '>All</button>' + kinds.map(function (k) { return '<button type="button" data-k="' + k + '"' + (KIND === k ? ' class="on"' : '') + '>' + esc(T.kinds[k].label) + ' (' + T.counts[k].open + ')</button>'; }).join('');
    var list = T.open.filter(function (t) { return !KIND || t.kind === KIND; });
    $('open-n').textContent = '(' + n(list.length) + ')';
    $('open').innerHTML = list.slice(0, SHOW).map(function (t) { return card(t, true); }).join('') || '<div class="card seo-empty">No open tasks here.</div>';
    $('more').hidden = list.length <= SHOW;
    $('done').innerHTML = T.done.length ? T.done.slice(0, 15).map(function (t) { return card(t, true); }).join('') : '<div class="card seo-empty">Nothing done yet.</div>';
  }
  function loadTasks() { return api.get('seo.tasks').then(function (d) { T = d; drawTasks(); }, fail); }
  function find(id) { return [].concat(T.today, T.open, T.done).filter(function (t) { return t.id === id; })[0]; }
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-act]'); if (!b) { return; }
    var box = b.closest('[data-id]'), t = box && find(+box.getAttribute('data-id')), act = b.getAttribute('data-act');
    if (!t) { return; }
    if (act === 'prompt') { copy(prompt(t)); return; }
    b.disabled = true;
    api.post('seo.task_save', { id: t.id, status: act }).then(function (d) { T = d; drawTasks(); toast(act === 'done' ? 'Done ✓' : (act === 'skipped' ? 'Skipped' : 'Opened again')); }, function (er) { b.disabled = false; fail(er); });
  });
  $('kinds').addEventListener('click', function (e) { var b = e.target.closest('[data-k]'); if (!b) { return; } KIND = b.getAttribute('data-k'); SHOW = 20; drawTasks(); });
  $('more').addEventListener('click', function () { SHOW += 30; drawTasks(); });

  // ------------------------------------------------------------------ dashboard
  var RANGE = '30d', D = null;
  function rows(list, name, val, empty) { return list && list.length ? list.map(function (r) { return '<div class="seo-row"><span>' + name(r) + '</span><b>' + val(r) + '</b></div>'; }).join('') : '<div class="seo-empty">' + (empty || 'No data yet.') + '</div>'; }
  function drawDash() {
    var t = D.totals, f = D.funnel, I = D.issues || {}, r = D.reach || {};
    $('kpis').innerHTML = [['Visitors', n(t.visitors)], ['Product clicks', n(r.clicks)], ['WhatsApp taps', n(t.wa)], ['Website orders', n(f.ordered)]]
      .map(function (k) { return '<div><span>' + k[0] + '</span><b>' + k[1] + '</b></div>'; }).join('');
    $('d-products').innerHTML = rows((D.products || []).slice().sort(function (a, b) { return b.clicks - a.clicks; }).slice(0, 8), function (p) { return esc(String(p.title).replace(/\s*\|\s*TM ?Perfume ?house\s*$/i, '')); }, function (p) { return n(p.clicks) + ' clicks · ' + n(p.atc) + ' to cart'; });
    var steps = [['Visit', f.visits], ['Opened a product', f.product], ['Added to cart', f.cart], ['Started checkout', f.checkout], ['Ordered', f.ordered]];
    $('d-funnel').innerHTML = f.visits ? steps.map(function (s, i) { var prev = i ? steps[i - 1][1] : s[1], drop = i && prev ? Math.round((prev - s[1]) / prev * 100) : 0; return '<div class="seo-row"><span>' + s[0] + (drop > 0 ? ' <small style="color:#d92d20">−' + drop + '% stop here</small>' : '') + '</span><b>' + n(s[1]) + '</b></div>'; }).join('') : '<div class="seo-empty">No visits yet.</div>';
    $('d-search').innerHTML = rows((I.searches || []).slice(0, 8), function (x) { return esc(x.term); }, function (x) { return n(x.times) + '×'; }, 'No searches yet.');
    $('d-nores').innerHTML = rows((I.noResults || []).slice(0, 8), function (x) { return esc(x.term); }, function (x) { return n(x.times) + '×'; }, 'Every search found something. 👍');
    $('d-wa').innerHTML = rows((D.buttons || []).slice(0, 8), function (x) { return esc(x.button || 'WhatsApp') + ' <small style="color:var(--text-3)">' + esc(x.page) + '</small>'; }, function (x) { return n(x.clicks); }, 'No taps yet.');
    $('d-banners').innerHTML = rows((D.banners || []).slice(0, 8), function (x) { return esc(x.path); }, function (x) { return n(x.clicks) + ' / ' + n(x.reach) + ' saw'; }, 'No banner data yet.');
    $('d-sources').innerHTML = rows((D.sources || []).slice(0, 8), function (x) { return esc(x.source); }, function (x) { return n(x.sessions) + ' visits'; });
    // every address can be opened to test it; broken links show if they are fixed now and where they go
    function st(x) {
      return x.status === 'fixed' ? '<small style="display:block;color:#0f9a4c">✅ Fixed → <a href="' + esc(x.to) + '" target="_blank" rel="noopener">' + esc(x.to) + '</a></small>'
        : (x.status === 'shopify' ? '<small style="display:block;color:#0f9a4c">✅ Fixed → sent to Shopify</small>' : '<small style="display:block;color:#d92d20">❌ Still broken: fix it in the Redirects tab</small>');
    }
    var probs = (I.broken || []).slice(0, 8).map(function (x) { return { a: '🔗 <a href="' + esc(x.path) + '" target="_blank" rel="noopener">' + esc(x.path) + ' ↗</a>' + st(x), b: n(x.times) + '×' }; })
      .concat((I.speedPages || []).filter(function (x) { return x.slow; }).slice(0, 5).map(function (x) { return { a: '🐢 <a href="' + esc(x.path) + '" target="_blank" rel="noopener">' + esc(x.path) + ' ↗</a>', b: (x.lcp / 1000).toFixed(1) + ' s' }; }));
    $('d-problems').innerHTML = rows(probs, function (x) { return x.a; }, function (x) { return x.b; }, 'No broken links or slow pages. 👍');
    var open = (I.brokenOpen || 0);
    $('d-problems').insertAdjacentHTML('afterbegin', '<p class="seo-help" style="margin:0 0 6px">' + (open ? '<b style="color:#d92d20">' + open + ' still broken</b>' : '<b style="color:#0f9a4c">All broken links are fixed ✅</b>') + ' · tap any address to test it.</p>');
  }
  function loadDash() {
    Array.prototype.forEach.call($('range').children, function (b) { b.classList.toggle('on', b.getAttribute('data-r') === RANGE); });
    return api.get('seo.dashboard', { range: RANGE }).then(function (d) { D = d; drawDash(); }, fail);
  }
  $('range').addEventListener('click', function (e) { var b = e.target.closest('[data-r]'); if (!b) { return; } RANGE = b.getAttribute('data-r'); loadDash(); });

  // ------------------------------------------------------------------ diagnose
  var G = null;
  function cls(v) { return v >= 90 ? 'seo-g' : (v >= 50 ? 'seo-o' : 'seo-r'); }
  function col(v) { return v >= 90 ? '#0f9a4c' : (v >= 50 ? '#e89b0c' : '#d92d20'); }
  function report() {
    var tr = G.traffic || {};
    return 'SEO Center - Diagnose of my shop (' + G.at + ')\n\nOverall SEO score: ' + G.score + '/100\n' +
      G.parts.map(function (p) { return '- ' + p.label + ': ' + p.score + '/100 (' + p.detail + ')'; }).join('\n') +
      (G.speed ? '\n\nPhone speed (Google score): ' + G.speed.pages.map(function (p) { return p.page + ' ' + p.score; }).join(', ') : '') +
      '\n\nLast 30 days: ' + (tr.visitors_30d || 0) + ' visitors. Sources: ' + (tr.sources || []).map(function (s) { return s.source + ' ' + s.sessions; }).join(', ') +
      '\nFunnel: ' + JSON.stringify(tr.funnel || {}) +
      '\nTop products (seen / clicks / to cart): ' + (tr.top_products || []).map(function (p) { return p.title + ' ' + p.seen_by + '/' + p.clicks + '/' + p.to_cart; }).join('; ') +
      '\nTop searches: ' + (tr.top_searches || []).map(function (s) { return s.term + ' ' + s.times; }).join(', ') +
      '\nSearches with no result: ' + (tr.no_results || []).map(function (s) { return s.term + ' ' + s.times; }).join(', ') +
      '\nWhatsApp buttons: ' + (tr.whatsapp_buttons || []).map(function (s) { return (s.button || 'WhatsApp') + ' (' + s.page + ') ' + s.clicks; }).join('; ') +
      '\nOpen SEO tasks: ' + G.counts.open_tasks + '\n\nTell me: the 5 most important things to do this week for Google SEO, AEO (AI answers) and GEO, in order, with what exactly to change.\n\n' + SHOP;
  }
  function drawDiag() {
    $('diag').innerHTML = '<div class="card"><div class="seo-score"><span class="seo-ring ' + cls(G.score) + '">' + G.score + '</span><div><b style="font-size:16px">Overall SEO score</b><p class="seo-help" style="margin-top:4px">Checked ' + esc(G.at) + ' · ' + n(G.counts.products) + ' products, ' + n(G.counts.collections) + ' collections, ' + n(G.counts.photos) + ' photos · ' + n(G.counts.open_tasks) + ' open tasks</p>' +
      '<div class="acts" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px"><button type="button" class="seo-btn primary" id="diag-copy">📋 Copy full report for Claude</button></div></div></div></div>' +
      '<div class="card">' + G.parts.map(function (p) { return '<div class="seo-part"><span>' + esc(p.label) + '<small>' + esc(p.detail) + '</small></span><span class="pb"><i style="width:' + p.score + '%;background:' + col(p.score) + '"></i></span><b class="' + cls(p.score) + '">' + p.score + '</b></div>'; }).join('') + '</div>';
    $('diag-copy').addEventListener('click', function () { copy(report()); });
  }
  $('diag-run').addEventListener('click', function () {
    var b = this; b.disabled = true; b.textContent = '🩺 Checking...'; tab('diag');
    $('diag').innerHTML = '<div class="card seo-empty">Checking the whole shop...</div>';
    api.get('seo.diagnose').then(function (d) { G = d; drawDiag(); loadTasks(); }, fail).then(function () { b.disabled = false; b.textContent = '🩺 Diagnose'; });
  });

  // ------------------------------------------------------------------ redirects
  var R = null, rq = '', rT = null;
  function drawRedirects() {
    $('r-count').textContent = R.broken.length || '';
    $('r-sub').textContent = R.broken.length ? '(' + R.broken.length + ' without a redirect)' : '';
    $('r-broken').innerHTML = R.broken.length ? R.broken.map(function (b, i) {
      return '<div class="seo-rd" data-i="' + i + '"><span class="from">' + esc(b.from) + '<small>came from: ' + esc(b.came_from || 'typed / bookmark / app') + '</small></span><span class="v">' + n(b.visits) + '×</span>' +
        '<span class="to"><input class="adm-inp" value="' + esc(b.to) + '"><small>' + esc(b.why) + (b.code === 302 ? ' · temporary' : '') + '</small></span>' +
        '<button type="button" class="seo-btn ok" data-rsave="' + i + '">Save</button></div>';
    }).join('') : '<div class="seo-empty">No broken links without a redirect. 👍</div>';
    $('r-auto').hidden = !R.broken.some(function (b) { return b.sure; });
    $('r-n').textContent = '(' + n(R.list.length) + (R.list.length >= 500 ? '+' : '') + ')';
    $('r-list').innerHTML = R.list.length ? R.list.map(function (r) {
      return '<div class="seo-rd"><span class="from">' + esc(r.from) + '</span><span class="v">' + r.code + '</span><span class="to" style="overflow-wrap:anywhere">→ ' + esc(r.to) + '</span><button type="button" class="seo-btn" data-rdel="' + r.id + '">Delete</button></div>';
    }).join('') : '<div class="seo-empty">No redirects yet.</div>';
  }
  function loadRedirects() { return api.get('seo.redirects', { q: rq }).then(function (d) { R = d; drawRedirects(); }, fail); }
  $('r-broken').addEventListener('click', function (e) {
    var b = e.target.closest('[data-rsave]'); if (!b) { return; }
    var it = R.broken[+b.getAttribute('data-rsave')], to = b.parentNode.querySelector('input').value.trim();
    b.disabled = true;
    api.post('seo.redirect_save', { from: it.from, to: to, code: to === it.to ? it.code : 301 }).then(function (d) { R = d; drawRedirects(); toast('Saved: ' + it.from + ' → ' + to); }, function (er) { b.disabled = false; fail(er); });
  });
  $('r-list').addEventListener('click', function (e) {
    var b = e.target.closest('[data-rdel]'); if (!b || !confirm('Delete this redirect? Visitors on the old address will see "page not found" again.')) { return; }
    api.post('seo.redirect_delete', { id: +b.getAttribute('data-rdel') }).then(function (d) { R = d; drawRedirects(); toast('Deleted'); }, fail);
  });
  $('r-auto').addEventListener('click', function () {
    var b = this; b.disabled = true;
    api.post('seo.redirect_auto', {}).then(function (d) { R = d; drawRedirects(); toast(d.saved + ' redirects saved'); }, fail).then(function () { b.disabled = false; });
  });
  $('r-add').addEventListener('click', function () {
    var b = this; b.disabled = true;
    api.post('seo.redirect_save', { from: $('r-from').value, to: $('r-to').value, code: +$('r-code').value }).then(function (d) { R = d; drawRedirects(); $('r-from').value = ''; $('r-to').value = ''; toast('Saved'); }, fail).then(function () { b.disabled = false; });
  });
  $('r-q').addEventListener('input', function () { var v = this.value; clearTimeout(rT); rT = setTimeout(function () { rq = v; loadRedirects(); }, 300); });

  // ------------------------------------------------------------------ tabs
  var dashLoaded = false;
  function tab(k) {
    Array.prototype.forEach.call(document.querySelectorAll('.adm-tab'), function (b) { b.classList.toggle('on', b.getAttribute('data-tab') === k); });
    Array.prototype.forEach.call(document.querySelectorAll('.adm-pane'), function (p) { p.classList.toggle('on', p.getAttribute('data-pane') === k); });
    if (k === 'dash' && !dashLoaded) { dashLoaded = true; loadDash(); }
    if (k === 'redirects') { loadRedirects(); }
    document.dispatchEvent(new CustomEvent('seo:tab', { detail: k }));      // the Google tab (seo-google.js) loads itself
    try { history.replaceState(null, '', location.pathname + '#' + k); } catch (e) { /* ignore */ }
  }
  document.querySelector('.adm-tabs').addEventListener('click', function (e) { var b = e.target.closest('[data-tab]'); if (b) { tab(b.getAttribute('data-tab')); } });
  var start = (location.hash || '').slice(1);
  tab(['tasks', 'google', 'dash', 'diag', 'redirects'].indexOf(start) > -1 ? start : 'tasks');
  loadTasks();
});
