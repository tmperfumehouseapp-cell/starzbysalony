/* Collection page. The story circles come from Admin > Online Store > Menu circles (one list for the menu, this page and the offer pages). */

/* TM Perfume House: collection page (plain JavaScript).
   Address: /collections/tmperfumehouse-full-collection?filter.p.m.custom.gender=Male&sort_by=price-ascending
   (the preview address /store/collection.html?handle=... works too)
   Products, filters and counts come from /store/api.php?a=collection (cached, uses the same filter settings as the admin). */
(function () {
  'use strict';

  var esc = window.TM.esc;
  var grid = document.querySelector('[data-col-grid]');
  var moreBox = document.querySelector('[data-col-more]');
  var drawer = document.getElementById('filters');
  var scrim = document.querySelector('[data-fd-scrim]');
  var WA = '919712359275';
  var state = { handle: '', params: new URLSearchParams(), page: 0, pages: 1, loading: false, data: null, req: 0 };

  /* ---------- address <-> state ---------- */
  function readUrl() {
    var q = new URLSearchParams(location.search);
    var pm = location.pathname.match(/^\/collections\/([^\/?#]+)/);
    state.handle = ((pm && decodeURIComponent(pm[1])) || q.get('handle') || 'tmperfumehouse-full-collection').toLowerCase();
    state.shelves = q.get('shelves'); q.delete('shelves');
    q.delete('handle'); q.delete('page');
    // ad / Instagram tracking bits are not filters: without them the first products come inside the page (fast)
    ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'fbclid', 'gclid', 'gbraid', 'wbraid', 'msclkid', 'ttclid', 'ref', 'srsltid', '_ga', '_gl', 'igshid', 'gad_source', 'gad_campaignid', 'dclid', 'twclid', 'li_fat_id'].forEach(function (k) { q.delete(k); });
    state.params = q;
  }
  function pageUrl(handle, params) {
    var q = new URLSearchParams(params);
    q.delete('handle'); q.delete('page');
    var s = q.toString();
    return '/collections/' + encodeURIComponent(handle) + (s ? '?' + s : '');
  }
  /* "/collections/x?filter..." (links of the theme / stories) -> this page */
  function toLocal(href) {
    try {
      var u = new URL(href, location.origin);
      var host = u.hostname.replace(/^www\./, '');
      if (host !== location.hostname.replace(/^www\./, '') && host !== 'tmperfumehouse.com') { return null; }
      var m = u.pathname.match(/^\/collections\/([^/]+)\/?$/);
      if (!m) { return null; }
      var p = new URLSearchParams(u.search);
      var sorts = p.getAll('sort_by'); p.delete('sort_by');
      if (sorts.length && sorts[0] !== 'manual') { p.set('sort_by', sorts[0]); }
      p.delete('page');
      return { handle: decodeURIComponent(m[1]), params: p };
    } catch (e) { return null; }
  }

  /* ---------- money, sold badge ---------- */
  function rs(n) { return 'Rs. ' + Math.round(n).toLocaleString('en-IN'); }
  function soldIcon(n) {
    if (n < 300) { return '<span class="sold-icon" style="color:#86efac;">↗</span>'; }
    if (n < 600) { return '<span class="sold-icon" style="color:#22c55e;">→</span>'; }
    return '<span class="sold-icon" style="color:#16a34a;">↗</span>';
  }
  var TICK = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6.5L9.2 17.3L4 12" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg>';
  // "or ₹588 50ml" under each card: price per bottle in the 50ml combo (Admin > Discounts > Offer cards)
  var COMBO = window.TM_COMBO || {}, COMBO_SIZE = COMBO['50'] ? 50 : (Object.keys(COMBO)[0] || 50), COMBO_EACH = (COMBO[COMBO_SIZE] || { each: 588 }).each;
  var STAR = '<svg class="combo-star" viewBox="0 0 24 24" aria-hidden="true"><path fill="#ffbe0aff" d="M12 2l2.9 6.6 7.1.6-5.4 4.7 1.6 7-6.2-3.8-6.2 3.8 1.6-7L2 9.2l7.1-.6L12 2z"/></svg>';
  var TROPHY = '<span class="award-icon-circle"><svg class="award-trophy-svg" viewBox="0 0 24 24" aria-hidden="true"><path fill="#fff" d="M6 4h12v2c0 3.3-1.9 6-4.6 6.9v2.1h2.6v1.6H8v-1.6h2.6v-2.1C7.9 12 6 9.3 6 6V4z"/><path fill="#fff" d="M6 5H3v1c0 1.8 1.1 3.1 3 3.4V5zM18 5h3v1c0 1.8-1.1 3.1-3 3.4V5z"/></svg></span>';

  /* ---------- shower gel collections: the gel deals instead of the perfume combo offers ----------
     Numbers from Admin > Online Store > Facts & numbers (gel_deal_count, gel_deal_price, gel_combo_price). */
  function gelDeals(d) {
    var gel = /shower/i.test(String(d.handle || '') + ' ' + String(d.title || ''));
    document.documentElement.classList.toggle('tm-gel', gel);
    if (gel && !document.getElementById('tm-gel-css')) {   // the "or Rs.588 50ml" perfume price makes no sense under a shower gel
      var st = document.createElement('style'); st.id = 'tm-gel-css'; st.textContent = 'html.tm-gel .tm-wa-price{visibility:hidden}'; document.head.appendChild(st);
    }
    var g = document.getElementById('offer-grid'); if (!g) { return; }
    var old = g.querySelector('[data-gel]'); if (old) { old.remove(); }
    Array.prototype.forEach.call(g.querySelectorAll('a.offer-btn'), function (a) { if (/×\s*\d+\s*ml/i.test(a.textContent)) { a.hidden = gel; } });
    if (!gel) { return; }
    var F = (window.TM_SITE && window.TM_SITE.facts) || {}, n = F.gel_deal_count || '3', p1 = F.gel_deal_price || '999', p2 = F.gel_combo_price || '2,099';
    var w = document.createElement('span'); w.setAttribute('data-gel', '1'); w.style.display = 'contents';
    w.innerHTML = '<a class="offer-btn" href="/pages/shower_gel-perfume?offer=1" data-track="Offer button: shower gels"><span>Any ' + esc(n) + ' Shower Gels</span><b class="offer-p">₹' + esc(p1) + '</b></a>' +
      '<a class="offer-btn" href="/pages/shower_gel-perfume?offer=2" data-track="Offer button: shower gel + perfume"><span>Shower gel + Perfume</span><b class="offer-p">₹' + esc(p2) + '</b></a>';
    g.insertBefore(w, g.firstChild);
  }

  /* ---------- one product card (same look as the original) ---------- */
  function card(p, i) {
    var imgs = p.imgs.length ? p.imgs : [''];
    var eager = state.page === 1 && i < 5;
    var slides = imgs.map(function (src, k) {
      return '<a href="' + esc(p.url) + '" tabindex="' + (k ? -1 : 0) + '">' + (src ? '<img src="' + esc(src) + '" alt="' + esc(p.title) + '" width="500" height="750" loading="' + (eager && !k ? 'eager' : 'lazy') + '" decoding="async">' : '<img alt="">') + '</a>';
    }).join('');
    var badge = '';
    if (p.sold > 0 || p.match) {
      badge = '<div class="combo-badge">' +
        (p.sold > 0 ? '<div class="combo-half combo-sold">' + soldIcon(p.sold) + '<span class="combo-label">' + p.sold + '+ sold</span></div>' : '') +
        (p.match ? '<div class="combo-half combo-match match-' + esc(String(p.match).replace('_green', '')) + '">' + TICK + '<span class="combo-label">99% matched</span>' + (p.star ? STAR : '') + '</div>' : '') +
        '</div>';
    }
    var award = p.awards.length ? '<div class="award-pill" data-awards="' + esc(p.awards.join('|')) + '" title="' + esc(p.awards.join(', ')) + '">' + TROPHY + '<span class="award-text">' + esc(p.awards[0]) + '</span></div>' : '';
    var wa = 'https://wa.me/' + WA + '?text=' + encodeURIComponent('Hey TM Perfumes House! I want to buy ' + p.title);
    return '<li class="pc">' +
      '<div class="pc__gal"><div class="pc__slides" data-slides>' + slides + '</div>' +
      (imgs.length > 1 ? '<button class="pc__arrow pc__arrow--prev" type="button" aria-label="Previous picture" data-go="-1">‹</button><button class="pc__arrow pc__arrow--next" type="button" aria-label="Next picture" data-go="1">›</button>' +
        '<div class="pc__dots" aria-hidden="true">' + imgs.map(function (s, k) { return '<i' + (k ? '' : ' class="on"') + '></i>'; }).join('') + '</div>' : '') +
      '</div>' +
      ((badge || award) ? '<div class="combo-wrap">' + badge + award + '</div>' : '') +
      '<a class="pc__title" href="' + esc(p.url) + '"><p role="heading" aria-level="3">' + esc(p.title) + '</p></a>' +
      '<div class="mor-rating"><span class="mor-label">' + rs(p.price) + '</span>' +
      (p.reviews > 0 ? '<div class="mor-right"><span class="mor-star">★</span><span class="mor-avg">' + p.rating.toFixed(1) + '</span><span class="mor-count">(' + p.reviews + ')</span></div>' : '') + '</div>' +
      '<div class="tm-wa-wrap"><div class="tm-wa-price">or <span class="tm-price">₹' + COMBO_EACH + '</span> ' + COMBO_SIZE + 'ml</div>' +
      '<a class="tm-wa-btn" href="' + esc(wa) + '" target="_blank" rel="noopener">WhatsApp <span class="tm-wa-live"></span></a></div>' +
      '</li>';
  }

  /* ---------- picture slider on each card: dots + arrows ---------- */
  function wireSlides(scope) {
    scope.querySelectorAll('[data-slides]:not([data-wired])').forEach(function (sl) {
      sl.setAttribute('data-wired', '');
      var dots = sl.parentNode.querySelectorAll('.pc__dots i');
      if (!dots.length) { return; }
      sl.addEventListener('scroll', function () {
        var k = Math.round(sl.scrollLeft / sl.clientWidth);
        dots.forEach(function (d, j) { d.classList.toggle('on', j === k); });
      }, { passive: true });
    });
  }
  grid.addEventListener('click', function (e) {
    var b = e.target.closest('[data-go]');
    if (!b) { return; }
    e.preventDefault();
    var sl = b.parentNode.querySelector('[data-slides]');
    var n = sl.children.length, k = Math.round(sl.scrollLeft / sl.clientWidth) + (+b.getAttribute('data-go'));
    sl.scrollTo({ left: ((k + n) % n) * sl.clientWidth, behavior: 'smooth' });
  });

  /* ---------- award pill: shows each award in turn (from the original) ---------- */
  function awards(scope) {
    scope.querySelectorAll('.award-pill[data-awards]:not([data-seq-init])').forEach(function (pill) {
      pill.setAttribute('data-seq-init', 'true');
      var words = pill.getAttribute('data-awards').split('|').filter(Boolean);
      if (words.length < 2) { return; }
      var t = pill.querySelector('.award-text'), i = 0;
      setInterval(function () { i = (i + 1) % words.length; t.textContent = words[i]; }, 2000);
    });
  }

  /* ---------- load products ---------- */
  function apiUrl(page) {
    var q = new URLSearchParams(state.params);
    q.set('a', 'collection'); q.set('handle', state.handle); q.set('page', page);
    return '/store/api.php?' + q.toString();
  }
  function load(page) {
    var id = ++state.req;
    state.loading = true;
    if (page === 1) { grid.setAttribute('aria-busy', 'true'); }
    // first view: the server already put these perfumes inside the page (used once, only for the plain address)
    var inl = window.__TM_COLL; window.__TM_COLL = null;
    var got = inl && page === 1 && inl.handle === state.handle && !state.params.toString() && inl.data && inl.data.products ? Promise.resolve(inl.data) : window.TM.json(apiUrl(page));
    return got.then(function (d) {
      if (id !== state.req) { return; }
      if (!d || !d.products) { throw new Error('not found'); }
      state.loading = false; state.data = d; state.page = d.page; state.pages = d.pages;
      grid.removeAttribute('aria-busy');
      var html = d.products.map(card).join('');
      if (page === 1) {
        grid.innerHTML = html || '<li class="col-msg">No perfumes match these filters. <a href="#" data-fd-clear>Clear filters</a></li>';
        document.title = d.title + ' | TMPerfumehouse';
        var h = document.querySelector('[data-col-title]'); if (h) { h.textContent = d.title; }
        gelDeals(d);
        // chain collection: no "or ₹550 50ml" + WhatsApp row under the cards, that row is for perfumes (owner, 30 Nov 2026)
        document.documentElement.classList.toggle('tm-chain', /(^|-)chain(s)?($|-)/i.test(String(d.handle || '')));
      } else {
        grid.insertAdjacentHTML('beforeend', html);
      }
      wireSlides(grid); awards(grid);
      moreBox.hidden = state.page >= state.pages;
      renderFilters(d);
    }).catch(function (err) {
      if (id !== state.req) { return; }
      state.loading = false;
      if (page === 1) { grid.innerHTML = '<li class="col-msg">' + 'This collection could not be loaded. ' + '<a href="/collections/all">See all perfumes</a></li>'; }
    });
  }
  /* ---------- Brand shelves (owner, 5 Dec 2026) ----------
     All Perfume, no filter: "Our Most Sold" (top 10) first, then one swipe row per brand, best selling brand first and
     best selling perfume first (/store/api.php?a=brand_shelves). Any problem = the normal grid stays.
     Off for customers by default; ON by itself on the sales team phones (html.tm-staff). Anyone: open /collections/inspired-perfume-collection-copy?shelves=1 (or tmperfumehouse-full-collection) to see it (?shelves=0 = off). */
  var SHELF_PAGES = ['tmperfumehouse-full-collection', 'inspired-perfume-collection-copy'];   // the two All Perfume addresses
  var SHELVES_DEFAULT = false, shelfData = null, shelfReq = null;
  var shelfBox = document.querySelector('[data-bs]');
  var ROW = 8;                                    // most perfumes in one swipe row
  /* more than 8 = two rows of equal size (9 = 5 + 4, 12 = 6 + 6, 16 = 8 + 8): never 8 and one lonely perfume */
  function rowSize(n) { return n <= ROW ? n : Math.ceil(n / Math.ceil(n / ROW)); }
  /* under each photo: an offer instead of the price (Admin > Discounts > Offer cards). Shows the 50 ml one first and then
     keeps changing to the 20 ml and 100 ml ones, e.g. "Any 5 @ ₹550" -> "Any 10 @ ₹220" -> "Any 3 @ ₹1067". */
  var OFFER_SIZES = ['50', '20', '100'], offerIdx = 0, offerTimer = null;
  function offerText(k) {
    var c = (window.TM_COMBO || {})[OFFER_SIZES[k]];
    return c && c.count ? 'Any ' + c.count + ' @ ₹' + Math.round(c.each) : '';
  }
  function offerLine() {
    var t = offerText(0);
    return t ? '<span class="bs-o" data-bs-o>' + t + '</span>' : '';
  }
  function rotateOffers() {
    if (offerTimer || !('setInterval' in window)) { return; }
    offerTimer = setInterval(function () {
      if (document.hidden || shelfBox.hidden) { return; }
      var list = shelfBox.querySelectorAll('[data-bs-o]');
      if (!list.length) { return; }
      var k = offerIdx, tries = 0;
      do { k = (k + 1) % OFFER_SIZES.length; tries++; } while (!offerText(k) && tries < OFFER_SIZES.length);
      offerIdx = k;
      shelfBox.classList.add('bs-fade');
      setTimeout(function () {
        var t = offerText(offerIdx);
        list.forEach(function (n) { n.textContent = t; });
        shelfBox.classList.remove('bs-fade');
      }, 220);
    }, 3200);
  }
  function shelfCard(p, i, kind) {
    var tag = kind === 'new' ? '<span class="bs-r bs-r--new">NEW</span>' : '<span class="bs-r' + (i === 0 ? ' bs-r--1' : '') + '">' + (i === 0 ? '🔥 #1' : '#' + (i + 1)) + '</span>';
    return '<a class="bs-c" href="' + esc(p.url) + '"><span class="bs-i">' +
      (p.img ? '<img src="' + esc(p.img) + '" alt="' + esc(p.title) + '" width="160" height="240" loading="lazy" decoding="async">' : '') +
      tag + (p.sold > 0 ? '<span class="bs-s">🔥 ' + p.sold + '+ sold</span>' : '') + '</span>' +
      '<span class="bs-n">' + esc(p.title) + '</span>' +
      offerLine() + '</a>';
  }
  function shelfRow(items, from, more, kind) {
    return '<div class="bs-w"><button class="bs-a bs-a--l" type="button" aria-label="Back" data-bs-go="-1">‹</button><div class="bs-t">' +
      items.map(function (p, k) { return shelfCard(p, from + k, kind); }).join('') +
      (more ? '<a class="bs-m" href="' + esc(more) + '"><i>›</i>View all</a>' : '') +
      '</div><button class="bs-a bs-a--r" type="button" aria-label="Next" data-bs-go="1">›</button></div>';
  }
  function shelf(id, title, sub, more, items, kind) {
    var rows = '', per = rowSize(items.length);
    for (var i = 0; i < items.length; i += per) {
      rows += shelfRow(items.slice(i, i + per), i, i + per >= items.length ? more : '', kind);
    }
    return '<section class="bs-sec" id="' + id + '"><div class="bs-h"><div><b>' + esc(title) + '</b><small>' + esc(sub) + '</small></div>' +
      (more ? '<a href="' + esc(more) + '">View all ›</a>' : '') + '</div>' + rows + '</section>';
  }
  var BRAND_CHUNK = 6, shelfMore = null, shelfRest = [];
  function drawMore(upTo) {                       // brands come in groups while the visitor scrolls (there can be 50+)
    var box = shelfBox.querySelector('[data-bs-brands]');
    while (shelfRest.length && (upTo === undefined ? BRAND_CHUNK-- > 0 : box.children.length <= upTo)) {
      box.insertAdjacentHTML('beforeend', shelfRest.shift());
    }
    if (!shelfRest.length && shelfMore) { shelfMore.disconnect(); shelfMore = null; var m = shelfBox.querySelector('[data-bs-sentinel]'); if (m) { m.remove(); } }
  }
  function drawShelves(d) {
    var brands = d.brands.filter(function (b) { return b.items && b.items.length; });
    var fresh = d.new && d.new.length ? d.new : [];
    var chips = '<a class="bs-chip is-on" href="#bs-top">Most sold</a>' + (fresh.length ? '<a class="bs-chip" href="#bs-new">New</a>' : '') + brands.map(function (b, k) {
      return '<a class="bs-chip" href="#bs-b' + k + '" data-bs-k="' + k + '">' + esc(b.name) + '</a>';
    }).join('');
    shelfRest = brands.map(function (b, k) { return shelf('bs-b' + k, b.name, 'Best sellers first', b.count > b.items.length ? b.url : '', b.items, 'rank'); });
    BRAND_CHUNK = 6;
    shelfBox.innerHTML = '<nav class="bs-chips" aria-label="Brands">' + chips + '</nav>' +
      shelf('bs-top', 'Our Most Sold', 'Top ' + d.top.length + ' perfumes people buy', '', d.top, 'rank') +
      (fresh.length ? shelf('bs-new', 'New Arrivals', 'Just landed', '', fresh, 'new') : '') +
      '<div class="bs-all"><b>Shop by brand</b><small>' + brands.length + ' brands, best selling first</small></div>' +
      '<div data-bs-brands></div><div data-bs-sentinel style="height:1px"></div>';
    drawMore();
    var sent = shelfBox.querySelector('[data-bs-sentinel]');
    if (sent && 'IntersectionObserver' in window) {
      shelfMore = new IntersectionObserver(function (e) { if (e[0].isIntersecting) { BRAND_CHUNK = 6; drawMore(); } }, { rootMargin: '1500px 0px' });
      shelfMore.observe(sent);
    } else { BRAND_CHUNK = 9999; drawMore(); }
  }
  function showShelves() {
    if (!shelfBox) { return; }
    var staff = document.documentElement.classList.contains('tm-staff');          // sales team phones see it by themselves (owner, 5 Dec 2026)
    var want = state.shelves !== '0' && (state.shelves === '1' || SHELVES_DEFAULT || staff) &&
      SHELF_PAGES.indexOf(state.handle) > -1 && !state.params.toString();
    if (!want) { shelfBox.hidden = true; document.documentElement.classList.remove('bs-on'); return; }
    var apply = function (d) {
      if (!d || !d.top || !d.top.length || !d.brands || !d.brands.length) { return; }   // nothing to show: normal grid stays
      if (!shelfBox.firstChild) { drawShelves(d); }
      shelfBox.hidden = false; document.documentElement.classList.add('bs-on'); rotateOffers();
    };
    if (shelfData) { apply(shelfData); return; }
    shelfReq = shelfReq || window.TM.json('/store/api.php?a=brand_shelves').then(function (d) { shelfData = d; return d; });
    shelfReq.then(function (d) {
      // the visitor may have picked a filter while this was loading
      if (SHELF_PAGES.indexOf(state.handle) > -1 && !state.params.toString()) { apply(d); }
    }).catch(function () { shelfReq = null; });
  }
  if (shelfBox) {
    shelfBox.addEventListener('click', function (e) {
      var g = e.target.closest('[data-bs-go]');                       // PC: arrows move a row
      if (g) { var t0 = g.parentNode.querySelector('.bs-t'); t0.scrollBy({ left: (+g.getAttribute('data-bs-go')) * t0.clientWidth * 0.85, behavior: 'smooth' }); return; }
      var c = e.target.closest('.bs-chip');
      if (!c) { return; }
      e.preventDefault();
      shelfBox.querySelectorAll('.bs-chip').forEach(function (x) { x.classList.toggle('is-on', x === c); });
      var k = c.getAttribute('data-bs-k');
      if (k !== null) { drawMore(+k); }                                // that brand may not be drawn yet
      var t = document.getElementById(c.getAttribute('href').slice(1));
      if (t) { t.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
    });
  }

  function reload(push) {
    if (push) { history.pushState(null, '', pageUrl(state.handle, state.params)); }
    state.page = 0;
    markStories();
    showShelves();
    return load(1);
  }

  // more products when the visitor gets near the end (and a button as a fallback)
  moreBox.querySelector('button').addEventListener('click', function () { if (!state.loading) { load(state.page + 1); } });
  if ('IntersectionObserver' in window) {
    new IntersectionObserver(function (e) {
      if (e[0].isIntersecting && !state.loading && state.page && state.page < state.pages) { load(state.page + 1); }
    }, { rootMargin: '900px 0px' }).observe(moreBox);
  }

  /* ---------- filter drawer ---------- */
  var CARET = '<svg viewBox="0 0 14 14" fill="none" aria-hidden="true"><path d="M11 5.5L7 9.5L3 5.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
  var openGroups = {};
  function renderFilters(d) {
    var body = drawer.querySelector('[data-fd-body]');
    var html = d.filters.map(function (f, gi) {
      var on = f.values.filter(function (v) { return v.active; }).length;
      var isOpen = openGroups[f.param] !== undefined ? openGroups[f.param] : gi < 2 || on > 0;
      var inner;
      if (f.type === 'price_range') {
        var lo = state.params.get(f.param + '.gte') || '', hi = state.params.get(f.param + '.lte') || '';
        inner = '<div class="fd__price"><input type="number" inputmode="numeric" min="0" placeholder="From ₹0" value="' + esc(lo) + '" data-price="' + esc(f.param) + '.gte"><span>–</span><input type="number" inputmode="numeric" min="0" placeholder="To ₹' + Math.round(f.range_max / 100) + '" value="' + esc(hi) + '" data-price="' + esc(f.param) + '.lte"></div>';
      } else {
        inner = '<div class="fd__list' + (f.values.length > 10 ? ' is-clip' : '') + '">' + f.values.map(function (v) {
          return '<label class="fd__opt' + (v.active ? ' is-on' : '') + (v.count ? '' : ' is-zero') + '"><input type="checkbox" data-param="' + esc(f.param) + '" value="' + esc(v.value) + '"' + (v.active ? ' checked' : '') + '>' + esc(v.label) + ' [' + v.count + ']</label>';
        }).join('') + '</div>' + (f.values.length > 10 ? '<button class="fd__showmore" type="button" data-more>Show more</button>' : '');
      }
      return '<details class="fd__grp" data-grp="' + esc(f.param) + '"' + (isOpen ? ' open' : '') + '><summary><span>' + esc(f.label) + '</span>' + (on ? '<b>' + on + '</b>' : '') + CARET + '</summary>' + inner + '</details>';
    }).join('');
    var cur = state.params.get('sort_by') || 'manual';
    html += '<details class="fd__grp fd__sort"' + (openGroups.sort ? ' open' : '') + ' data-grp="sort"><summary><span>Sort</span>' + CARET + '</summary><select data-sort aria-label="Sort">' +
      d.sort.map(function (o) { return '<option value="' + esc(o.value) + '"' + (o.value === cur ? ' selected' : '') + '>' + esc(o.name) + '</option>'; }).join('') + '</select></details>';
    body.innerHTML = html;
    drawer.querySelector('[data-fd-see]').textContent = 'See ' + d.count + ' items';

    // chosen filters shown above the grid, tap to remove
    var chips = [];
    d.filters.forEach(function (f) { f.values.forEach(function (v) { if (v.active) { chips.push('<button type="button" data-rm="' + esc(f.param) + '" data-v="' + esc(v.value) + '">' + esc(v.label) + '</button>'); } }); });
    document.querySelector('[data-col-active]').innerHTML = chips.join('');
  }
  drawer.addEventListener('toggle', function (e) {
    var g = e.target.closest && e.target.closest('[data-grp]');
    if (g) { openGroups[g.getAttribute('data-grp')] = g.open; }
  }, true);
  drawer.addEventListener('change', function (e) {
    var t = e.target;
    if (t.matches('[data-param]')) {
      var name = t.getAttribute('data-param'), vals = state.params.getAll(name).filter(function (v) { return v !== t.value; });
      if (t.checked) { vals.push(t.value); }
      state.params.delete(name); vals.forEach(function (v) { state.params.append(name, v); });
    } else if (t.matches('[data-price]')) {
      var n = t.getAttribute('data-price');
      if (t.value) { state.params.set(n, t.value); } else { state.params.delete(n); }
    } else if (t.matches('[data-sort]')) {
      if (t.value && t.value !== 'manual') { state.params.set('sort_by', t.value); } else { state.params.delete('sort_by'); }
    } else { return; }
    reload(true);
  });
  drawer.addEventListener('click', function (e) {
    var m = e.target.closest('[data-more]');
    if (m) { var l = m.previousElementSibling; l.classList.toggle('is-clip'); m.textContent = l.classList.contains('is-clip') ? 'Show more' : 'Show less'; }
  });
  function clearAll() {
    Array.from(state.params.keys()).forEach(function (k) { if (k.indexOf('filter.') === 0) { state.params.delete(k); } });
    reload(true);
  }
  document.addEventListener('click', function (e) {
    var t = e.target.closest('[data-open-filter],[data-fd-close],[data-fd-see],[data-fd-scrim],[data-fd-clear],[data-rm]');
    if (!t) { return; }
    e.preventDefault();
    if (t.hasAttribute('data-open-filter')) { openDrawer(); }
    else if (t.hasAttribute('data-fd-clear')) { clearAll(); }
    else if (t.hasAttribute('data-rm')) {
      var n = t.getAttribute('data-rm'), keep = state.params.getAll(n).filter(function (v) { return v !== t.getAttribute('data-v'); });
      state.params.delete(n); keep.forEach(function (v) { state.params.append(n, v); });
      reload(true);
    } else { closeDrawer(); }
  });
  function openDrawer() { drawer.hidden = false; scrim.hidden = false; document.body.classList.add('is-locked'); requestAnimationFrame(function () { drawer.classList.add('is-open'); drawer.querySelector('[data-fd-close]').focus(); }); }
  function closeDrawer() { drawer.classList.remove('is-open'); scrim.hidden = true; document.body.classList.remove('is-locked'); setTimeout(function () { if (!drawer.classList.contains('is-open')) { drawer.hidden = true; } }, 320); }
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && drawer.classList.contains('is-open')) { closeDrawer(); } });

  /* ---------- story circles (same list, look and order as tmperfumehouse.com) ---------- */
  var storyBtns = [];
  function markStories() {
    var cur = new URLSearchParams(state.params); cur.delete('sort_by');
    storyBtns.forEach(function (b) {
      var t = b._target, ok = false;
      if (t && t.handle === state.handle) {
        var p = new URLSearchParams(t.params); p.delete('sort_by');
        var a = Array.from(p.entries()).map(String).sort().join('&'), c = Array.from(cur.entries()).map(String).sort().join('&');
        ok = a === c;
      }
      b.classList.toggle('active-story', ok);
      b.querySelector('.tmph-story-ring').classList.toggle('active', ok);
      b.setAttribute('aria-pressed', ok ? 'true' : 'false');
    });
  }
  function buildStories(STORIES) {
    var box = document.querySelector('#main [data-tmph-stories]');   // the bar on top of the page (not the menu)
    if (!box) { return; }
    var tick = '<div class="tmph-story-tick" aria-hidden="true"><svg viewBox="0 0 12 12" fill="none" xmlns="http://www.w3.org/2000/svg"><polyline points="2,6 5,9 10,3" stroke="#ffffff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg></div>';
    box.className = 'tmph-stories-outer';
    box.innerHTML = '<div class="tmph-stories-track">' + STORIES.map(function (s, i) {
      var ring = s.ring && s.ring.length ? ' style="--ring:' + esc(s.ring[0]) + '"' : '';
      return '<button class="tmph-story" type="button" aria-pressed="false" aria-label="' + esc(s.label) + '" data-i="' + i + '"' + ring + '>' +
        '<div class="tmph-story-ring"><div class="tmph-story-inner"><img src="' + esc(s.img) + '" alt="' + esc(s.label) + '" width="70" height="70" loading="' + (i < 5 ? 'eager' : 'lazy') + '" decoding="async"></div>' + tick + '</div>' +
        '<span class="tmph-story-label">' + esc(s.label) + '</span></button>';
    }).join('') + '</div>';
    storyBtns = Array.prototype.slice.call(box.querySelectorAll('.tmph-story'));
    storyBtns.forEach(function (b) { b._target = toLocal(STORIES[+b.getAttribute('data-i')].url); });
    box.addEventListener('click', function (e) {
      var b = e.target.closest('.tmph-story');
      if (!b) { return; }
      var s = STORIES[+b.getAttribute('data-i')];
      if (b._target) {
        state.handle = b._target.handle; state.params = new URLSearchParams(b._target.params);
        reload(true);
        document.querySelector('.col-top').scrollIntoView({ behavior: 'smooth', block: 'start' });
      } else { location.href = s.url; }
    });
    markStories();
    var act = box.querySelector('.active-story');
    if (act) { box.scrollLeft = Math.max(0, act.offsetLeft - 8); }
  }

  /* ---------- links to other collections stay on this fast page ---------- */
  document.addEventListener('click', function (e) {
    var a = e.target.closest('a[href]');
    if (!a || a.target === '_blank' || e.metaKey || e.ctrlKey || e.shiftKey) { return; }
    var t = toLocal(a.getAttribute('href'));
    if (!t || a.closest('.tmph-stories-outer')) { return; }
    e.preventDefault();
    window.TM.close && window.TM.close();
    state.handle = t.handle; state.params = t.params;
    reload(true); window.scrollTo(0, 0);
  });
  window.addEventListener('popstate', function () { readUrl(); reload(false); });

  readUrl();
  showShelves();
  // circles = the list from Admin > Menu circles (the only list)
  (window.TM_CIRCLES || Promise.resolve([])).then(function (list) {
    buildStories(list.map(function (c) { return { label: c.label, img: c.img, url: c.url, ring: c.ring ? [c.ring] : [] }; }));
  });
  load(1);
})();

/* footer menus open on desktop */
if (window.matchMedia('(min-width: 750px)').matches) { document.querySelectorAll('[data-desk-open]').forEach(function (d) { d.open = true; }); }

/* ===== floating WhatsApp button (from tmperfumehouse.com) ===== */

    (function () {
      var offers = [
        '🎁 Free 10ml with your First Order!',
        '🔥 5% OFF + Extra 10ml Free'
      ];

      var OPEN_MS   = 520;
      var CLOSE_MS  = 520;
      var TYPE_SPD  = 44;
      var DEL_SPD   = 28;
      var PAUSE_MS  = 3000;
      var PRE_TYPE  = 400;
      var CYCLE_GAP = 1000;

      var textEl   = document.getElementById('tmphPillText');
      var typedEl  = document.getElementById('tmphPillTyped');
      var cursorEl = document.getElementById('tmphPillCursor');

      var idx = 0, ci = 0, tmr;

      function openPanel(cb) {
        textEl.classList.add('tmph-open');
        tmr = setTimeout(cb, OPEN_MS);
      }

      function closePanel(cb) {
        cursorEl.style.display = 'none';
        textEl.classList.remove('tmph-open');
        tmr = setTimeout(cb, CLOSE_MS);
      }

      function typeOffer(offer, cb) {
        cursorEl.style.display = 'inline-block';
        ci = 0;
        (function tick() {
          if (ci <= offer.length) {
            typedEl.textContent = offer.slice(0, ci++);
            tmr = setTimeout(tick, TYPE_SPD);
          } else { cb(); }
        })();
      }

      function deleteOffer(offer, cb) {
        (function tick() {
          if (ci > 0) {
            typedEl.textContent = offer.slice(0, --ci);
            tmr = setTimeout(tick, DEL_SPD);
          } else { cb(); }
        })();
      }

      function runCycle() {
        var offer = offers[idx];
        idx = (idx + 1) % offers.length;
        typedEl.textContent = '';

        openPanel(function () {
          tmr = setTimeout(function () {
            typeOffer(offer, function () {
              tmr = setTimeout(function () {
                deleteOffer(offer, function () {
                  closePanel(function () {
                    tmr = setTimeout(runCycle, CYCLE_GAP);
                  });
                });
              }, PAUSE_MS);
            });
          }, PRE_TYPE);
        });
      }

      tmr = setTimeout(runCycle, 1500);
    })();

    // ── Hide pill when menu / drawer opens ──
    // SPEED: the check now runs at most once per frame instead of on every single class change.
    (function() {
      var pill = document.getElementById('tmphPill');
      if (!pill) return;

      function checkDrawer() {
        var drawerOpen =
          document.body.classList.contains('menu-open') ||
          document.body.classList.contains('overflow-hidden') ||
          !!document.querySelector('menu-drawer[open]') ||
          !!document.querySelector('.drawer--active') ||
          !!document.querySelector('.modal--active') ||
          !!document.querySelector('details[open] > .header__submenu');
        pill.style.display = drawerOpen ? 'none' : '';
      }

      var queued = false;
      function queueCheck() {
        if (queued) return;
        queued = true;
        requestAnimationFrame(function () { queued = false; checkDrawer(); });
      }

      var observer = new MutationObserver(queueCheck);
      observer.observe(document.body, { attributes: true, attributeFilter: ['class'] });
      observer.observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['open', 'class'] });
      checkDrawer();
    })();
    