/* TM Perfume House: combo offers everywhere on the website, from Admin > Discounts > Offer cards.
   The server puts the list inside the page: window.TM_OFFERS = {title, featured, items: [{size, count, price, each, was}]}.
   This script writes those numbers into every place that shows an offer (the page files still hold the old numbers,
   so a page without the list simply keeps showing them). Lists (cards, chips, buttons) are rebuilt from their first item. */
(function () {
  'use strict';
  var D = window.TM_OFFERS;
  if (!D || !D.items) { return; }
  var L = D.items;                                         // smallest bottle first
  var by = {}; L.forEach(function (o) { by[o.size] = o; });
  var F = by[D.featured] || L[0] || null;
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var rs = function (n) { return '₹' + n; };

  /* The WhatsApp message of every offer button comes from Admin > Discounts > Bundle deals > Offer cards
     ("Hey TMPerfumehouse, I need the {offer}: {count} x {size}ml for ₹{price}"). Without it, only the numbers change. */
  var MSG = typeof D.msg === 'string' ? D.msg : '', MSGS = D.msgs || {};
  function fill(o) {
    var m = (MSGS[o.size] && String(MSGS[o.size]).trim()) ? String(MSGS[o.size]) : MSG;   // the 20ml / 50ml / 100ml message, or the common one
    return m.replace(/\{offer\}/g, D.title || 'special offer').replace(/\{count\}/g, o.count).replace(/\{size\}/g, o.size)
      .replace(/\{price\}/g, o.price).replace(/\{each\}/g, o.each != null ? o.each : Math.round(o.price / o.count));
  }
  window.TM_OFFER_MSG = MSG ? fill : null;            // home rocket buttons build their message with this
  function offerOf(t) {                               // which offer a message is about: "6 x 20ml", "4 × 50ml" ...
    var m = /(\d+)\s*[x×]\s*(\d+)\s*ml/i.exec(t || '');
    return m ? (by[+m[2]] || null) : null;
  }
  function newText(t, o) {
    if (MSG) { return fill(o); }
    return t.replace(/(\d+)(\s*[x×]\s*)(\d+)(\s*ml)/i, o.count + '$2' + o.size + '$4')
      .replace(/(for\s*₹?\s*)(\d[\d,]*)/i, '$1' + o.price)
      .replace(/(I need the\s+)([^:]+)(:)/i, '$1' + D.title + '$3');
  }
  function wa(a, o) {
    if (!a || !a.getAttribute || !a.getAttribute('href') || a.hasAttribute('data-tm-own')) { return; }   // data-tm-own: a message written by its own script (ice hero)
    try {
      var u = new URL(a.getAttribute('href'), location.href), t = u.searchParams.get('text');
      if (t === null) { return; }
      // a link remembers its offer the first time (data-tm-offer), so a message or offer name that itself says
      // "8 × 20ml" can never move a 50ml / 100ml button to the 20ml offer later
      if (!o && a.getAttribute('data-tm-offer')) { o = by[+a.getAttribute('data-tm-offer')] || null; }
      o = o || offerOf(t); if (!o) { return; }
      a.setAttribute('data-tm-offer', o.size);
      var n = newText(t, o); if (n === t) { return; }
      u.searchParams.set('text', n);
      a.setAttribute('href', u.toString());
    } catch (e) { /* leave the link as it is */ }
  }
  // every other offer link on the page (popups, special offer card pills ...): now, when new ones appear, and at the tap
  function sweep() { $$('a[href*="wa.me"], a[href*="whatsapp.com"]').forEach(function (a) { wa(a, null); }); }
  document.addEventListener('click', function (e) { var a = e.target && e.target.closest ? e.target.closest('a[href]') : null; if (a && /wa\.me|whatsapp\.com/i.test(a.getAttribute('href'))) { wa(a, null); } }, true);
  var wo = window.open;
  window.open = function (u) {
    if (typeof u === 'string' && /wa\.me|whatsapp\.com/i.test(u)) {
      try { var x = new URL(u, location.href), t = x.searchParams.get('text'), o = offerOf(t); if (o) { x.searchParams.set('text', newText(t, o)); arguments[0] = x.toString(); } } catch (e) { /* as it is */ }
    }
    return wo.apply(window, arguments);
  };
  // "SPECIAL OFFER" labels show the offer name of the week (e.g. "Diwali special offer")
  if (D.title) { $$('.tm-ol-kick, .ntc-kicker').forEach(function (k) { k.textContent = D.title.toUpperCase(); }); }
  function txt(el, s) { if (el) { el.textContent = s; } }
  /* rebuild a list: keep the first item as the pattern, one copy per offer */
  function list(box, item, items, fill) {
    if (!box) { return; }
    var all = $$(item, box); if (!all.length) { return; }
    var tpl = all[0].cloneNode(true), mark = all[0];
    var anchor = document.createComment('offers');
    box.insertBefore(anchor, mark);
    all.forEach(function (n) { n.parentNode.removeChild(n); });
    items.forEach(function (o, i) { var n = tpl.cloneNode(true); fill(n, o, i); anchor.parentNode.insertBefore(n, anchor); });
  }

  /* ---- product page: "Special offers" cards ---- */
  $$('.tmo2-scroll').forEach(function (box) {
    list(box, '.tmo2-card', L, function (n, o) {
      txt(n.querySelector('.tmo2-line1'), 'Any ' + o.count + ' x ' + o.size + 'ml');
      txt(n.querySelector('.tmo2-price'), rs(o.price));
      var m = n.querySelector('.tmo2-mrp'); if (m) { m.textContent = o.was ? rs(o.was) : ''; m.hidden = !o.was; }
      txt(n.querySelector('.tmo2-sub'), rs(o.each) + ' each');
      var a = n.querySelector('.tmo2-btn'); if (a) { a.setAttribute('data-track', 'Offer card: ' + o.count + ' x ' + o.size + 'ml'); wa(a, o); }
    });
  });

  /* ---- product page: SPECIAL OFFER strip under Add to cart (the featured offer) ---- */
  $$('.tm-offerline').forEach(function (a) {
    if (!F) { a.hidden = true; return; }
    var t = a.querySelector('.tm-ol-txt'); if (t) { t.innerHTML = 'Buy any <b></b>'; t.querySelector('b').textContent = F.count + ' × ' + F.size + 'ml for ' + rs(F.price); }
    wa(a, F);
  });

  /* ---- gift box chips (product page + home) ---- */
  $$('.ntc-chips').forEach(function (box) {
    list(box, '.ntc-chip', L.slice(0, 4), function (n, o, i) {
      n.classList.toggle('is-on', i === 0);
      txt(n.querySelector('b'), o.count + ' × ' + o.size + 'ml'); txt(n.querySelector('i'), rs(o.price));
    });
  });

  /* ---- product popup: "1 bottle costs just ₹X in a combo of N × Sml" ---- */
  $$('.tmph-pm-r1').forEach(function (first) {
    var box = first.parentNode, rows = [first].concat($$('.tmph-pm-r2, .tmph-pm-r3', box));
    var tpl = first.cloneNode(true), after = rows[rows.length - 1].nextSibling;
    rows.forEach(function (r) { r.parentNode.removeChild(r); });
    L.slice(0, 3).forEach(function (o, i) {
      var n = tpl.cloneNode(true); n.className = 'tmph-pm-r' + (i + 1);
      var em = n.querySelector('em'); if (em) { em.innerHTML = '1 bottle costs just <b></b> in a combo of '; em.querySelector('b').textContent = rs(o.each); em.appendChild(document.createTextNode(o.count + ' × ' + o.size + 'ml')); }
      box.insertBefore(n, after);
    });
  });

  /* ---- product popup 2: "Get 6 perfumes for ₹1799" + two offer rows + the WhatsApp button ---- */
  (function () {
    var first = L[0]; if (!first) { return; }
    var t = document.querySelector('.tmph-p2-title');
    if (t) { t.innerHTML = 'Get <b></b> for '; t.querySelector('b').textContent = first.count + ' perfumes'; t.appendChild(document.createTextNode(rs(first.price))); }
    txt(document.querySelector('.tmph-p2-sub'), first.size + 'ml each. You choose the other ' + (first.count - 1) + '.');
    var rows = $$('.tmph-p2-row');
    rows.forEach(function (a, i) {
      var o = L[i]; if (!o) { a.hidden = true; return; }
      var l = a.querySelector('.tmph-p2-row-l'); if (l) { txt(l.querySelector('b'), o.count + ' × ' + o.size + 'ml'); txt(l.querySelector('small'), 'about ' + rs(o.each) + ' per bottle'); }
      var r = a.querySelector('.tmph-p2-row-r em'); txt(r, rs(o.price));
      a.setAttribute('data-track', 'Product offer ' + o.count + 'x' + o.size + 'ml'); wa(a, o);
    });
    wa(document.getElementById('tmphPP2Cta'), first);
  })();

  /* ---- help popup "Special offer" card (3 pills: price + size, each opens WhatsApp) ---- */
  $$('.tmph-nv-pills').forEach(function (box) {
    $$('.tmph-nv-pill', box).forEach(function (a) {
      var m = /(\d+)\s*ml/i.exec((a.querySelector('span') || a).textContent), o = m ? by[+m[1]] : null;
      if (!o) { a.hidden = true; return; }
      txt(a.querySelector('b'), rs(o.price)); txt(a.querySelector('span'), o.count + ' × ' + o.size + 'ml');
      a.setAttribute('data-tm-offer', o.size); wa(a, o);
    });
  });

  /* ---- help popup heading: "Your gift box starts at ₹X" (the cheapest box) ---- */
  (function () {
    var low = L.reduce(function (m, o) { return !m || o.price < m.price ? o : m; }, null); if (!low) { return; }
    $$('.tmph-card-title').forEach(function (h) { var b = h.querySelector('b'); if (b && /starts at/i.test(h.textContent)) { b.textContent = rs(low.price); } });
  })();

  /* ---- product cards (search, theme pages): "or ₹X 50ml" = one bottle's price in that size's combo ---- */
  function cardPrices() {
    $$('.tm-wa-price').forEach(function (w) {
      var m = /(\d+)\s*ml/i.exec(w.textContent), o = m ? by[+m[1]] : null, p = w.querySelector('.tm-price');
      if (o && p && o.each && p.textContent !== rs(o.each)) { p.textContent = rs(o.each); }
    });
  }
  cardPrices();

  /* ---- home hero: "Box offer · N × 20ml ₹X" (the smallest-bottle offer) ---- */
  $$('.tmnb__offer').forEach(function (box) {
    var o = L[0]; if (!o) { box.hidden = true; return; }
    txt(box.querySelector('span'), 'Box offer · ' + o.count + ' × ' + o.size + 'ml');
    txt(box.querySelector('b'), '₹' + Number(o.price).toLocaleString('en-IN'));
  });

  /* ---- home: rocket offer buttons (same buttons; their data is read when tapped) ---- */
  $$('.tmrk__o').forEach(function (b) {
    var o = by[+b.getAttribute('data-size')];
    if (!o) { b.hidden = true; return; }
    b.setAttribute('data-count', o.count); b.setAttribute('data-price', o.price);
    txt(b.querySelector('b'), o.count + ' × ' + o.size + 'ml'); txt(b.querySelector('i'), rs(o.price));
  });

  /* ---- collection page: "Get any 6×20ml ₹1799" buttons ---- */
  (function () {
    // only the combo buttons change; the last button ("Crazy Discount" on WhatsApp) always stays. A size that the offer
    // list does not have keeps the page's own button, so the phone always shows 20ml, 50ml, 100ml + Crazy Discount.
    var btns = $$('a.offer-btn'); if (!btns.length) { return; }
    var sizeOf = function (a) { var m = /×\s*(\d+)\s*ml/i.exec(a.textContent); return m ? +m[1] : 0; };
    var combos = btns.filter(sizeOf), tpl = combos[0]; if (!tpl) { return; }
    var after = btns.filter(function (a) { return !sizeOf(a); })[0] || null, box = tpl.parentNode;
    var put = function (a, o) {
      txt(a.querySelector('span'), 'Get any ' + o.count + '×' + o.size + 'ml'); txt(a.querySelector('.offer-p'), rs(o.price));
      a.setAttribute('data-track', 'Offer button: ' + o.count + '×' + o.size + 'ml'); wa(a, o);
    };
    L.forEach(function (o) {
      var a = combos.filter(function (b) { return sizeOf(b) === o.size; })[0];
      if (!a) { a = tpl.cloneNode(true); box.insertBefore(a, after); combos.push(a); }
      put(a, o);
    });
    combos.sort(function (x, y) { return sizeOf(x) - sizeOf(y); }).forEach(function (a) { box.insertBefore(a, after); });
  })();

  sweep();
  var sq = false;
  new MutationObserver(function () { if (sq) { return; } sq = true; setTimeout(function () { sq = false; sweep(); cardPrices(); }, 300); })
    .observe(document.body || document.documentElement, { childList: true, subtree: true });

  /* for other scripts: price per bottle in a combo, by size ("50" -> {count, each}) */
  window.TM_COMBO = {}; L.forEach(function (o) { window.TM_COMBO[o.size] = { count: o.count, each: o.each, price: o.price }; });
})();
