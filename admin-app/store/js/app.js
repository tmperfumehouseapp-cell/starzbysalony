/* TM Perfume House: shared behaviour for every store page.
 * Menu + search + cart drawer + add to cart + toasts. Plain JavaScript, no libraries.
 *
 * Other scripts can use:   TM.addToCart(variantId, quantity, buttonOrNull)   TM.toast('Saved')   TM.money(129900)
 * The cart talks to the shop's own cart: /cart.js, /cart/add.js, /cart/change.js (prices in paise).
 */
(function () {
  'use strict';

  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var money = function (paise) { var r = Math.round(paise) / 100; return '₹' + r.toLocaleString('en-IN', { minimumFractionDigits: r % 1 ? 2 : 0, maximumFractionDigits: 2 }); };
  var cleanTitle = function (t) { return String(t || '').replace(/\s*\|\s*TMPerfumehouse\s*$/i, ''); };

  function json(url, body) {
    var init = { credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (body) { init.method = 'POST'; init.headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(body); }
    return fetch(url, init).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) {
        if (!r.ok) { throw new Error(d.description || d.message || 'Something went wrong. Please try again.'); }
        return d;
      });
    });
  }

  /* ---------------- toast ---------------- */
  var toastEl, toastT;
  function toast(msg) {
    if (!toastEl) { toastEl = document.createElement('div'); toastEl.className = 'toast'; toastEl.setAttribute('role', 'status'); document.body.appendChild(toastEl); }
    toastEl.textContent = msg; toastEl.classList.add('is-on');
    clearTimeout(toastT); toastT = setTimeout(function () { toastEl.classList.remove('is-on'); }, 2600);
  }

  /* ---------------- panels: menu, search, cart, popups ---------------- */
  var scrim = $('[data-scrim]'), openEl = null, lastFocus = null;
  function open(id) {
    // the cart designed in the admin (Online Store > Cart drawer) takes over when it is switched on
    if (id === 'cart' && window.TMCart && window.TMCart.open) { if (openEl) { close(); } window.TMCart.open(); return; }
    var el = document.getElementById(id);
    if (!el) { return; }
    if (openEl) { close(); }
    lastFocus = document.activeElement;
    el.hidden = false; openEl = el;
    if (el.classList.contains('panel')) {
      scrim.hidden = false;
      requestAnimationFrame(function () { el.classList.add('is-open'); scrim.classList.add('is-on'); });
      document.body.classList.add('is-locked');
    }
    if (id === 'cart') { loadCart(); }
    var f = el.querySelector('input[type=search], [data-close]');
    if (f) { setTimeout(function () { f.focus(); }, 60); }
  }
  function close() {
    if (!openEl) { return; }
    var el = openEl; openEl = null;
    if (el.classList.contains('panel')) {
      el.classList.remove('is-open'); scrim.classList.remove('is-on');
      document.body.classList.remove('is-locked');
      setTimeout(function () { if (!el.classList.contains('is-open')) { el.hidden = true; scrim.hidden = true; } }, 320);
    } else { el.hidden = true; }
    if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
  }
  document.addEventListener('click', function (e) {
    var o = e.target.closest('[data-open]');
    if (o) { e.preventDefault(); open(o.getAttribute('data-open')); return; }
    if (e.target.closest('[data-close]') || e.target === scrim || (openEl && e.target === openEl && openEl.classList.contains('modal'))) { close(); }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { close(); }
    if (e.key === '/' && !/INPUT|TEXTAREA/.test(document.activeElement.tagName)) { e.preventDefault(); open('search'); }
  });

  /* header shadow once the page scrolls */
  var hdr = $('#hdr');
  if (hdr) { window.addEventListener('scroll', function () { hdr.classList.toggle('is-scrolled', window.scrollY > 4); }, { passive: true }); }

  /* ---------------- search suggestions ---------------- */
  var sIn = $('[data-search-input]'), sOut = $('[data-search-results]'), sBrands = $('[data-search-brands]'), sT = null, sSeq = 0;
  if (sIn) {
    sIn.addEventListener('input', function () {
      clearTimeout(sT);
      var q = sIn.value.trim();
      if (q.length < 2) { sOut.innerHTML = ''; sBrands.hidden = false; return; }
      sT = setTimeout(function () {
        var my = ++sSeq;
        json('/store/api.php?a=search&q=' + encodeURIComponent(q)).then(function (d) {
          if (my !== sSeq) { return; }
          sBrands.hidden = true;
          sOut.innerHTML = d.items.length ? d.items.map(function (p) {
            return '<a class="sr" href="' + esc(p.url) + '">' + (p.img ? '<img src="' + esc(p.img) + '" alt="" loading="lazy" width="52" height="52">' : '<img alt="">') +
              '<span><b>' + esc(p.title) + '</b><small>from ' + money(p.price * 100) + '</small></span></a>';
          }).join('') + '<a class="sr" href="/search?type=product&q=' + encodeURIComponent(q) + '"><span><b>See all results for “' + esc(q) + '” →</b></span></a>'
            : '<p class="search__none">No fragrance found for “' + esc(q) + '”. Try the original brand name, or <a href="https://api.whatsapp.com/send?phone=919712359275&text=' + encodeURIComponent('I can\'t find ' + q + ' on your website') + '" target="_blank" rel="noopener"><b>ask us on WhatsApp</b></a>.</p>';
        }, function () { /* a failed suggestion is not worth an error: Enter still searches */ });
      }, 220);
    });
  }

  /* ---------------- cart ---------------- */
  var cartBody = $('[data-cart-body]'), cartFoot = $('[data-cart-foot]');
  function setCount(n, bump) {
    $$('[data-cart-count]').forEach(function (b) {
      b.textContent = n; b.hidden = !n;
      if (bump) { b.classList.remove('bump'); void b.offsetWidth; b.classList.add('bump'); }
    });
    $$('[data-cart-count-text]').forEach(function (s) { s.textContent = n ? '(' + n + ')' : ''; });
  }
  /* The cart drawer: reward bar (free delivery ...), combo push (bundle deals), the lines, a row of perfumes to add
     with one tap, the combo offers, and a footer with the savings. Offers come from /tm-cart/extra?store=1
     (admin: Online Store > Cart drawer for the reward steps, Discounts > Bundle deals for the combos). */
  var X = { upsell: [], tiers: [], deals: [] }, lastCart = null, lastSaving = -1, xTimer = null;
  function loadExtra() {
    return json('/tm-cart/extra?store=1').then(function (d) { X = { upsell: d.upsell || [], tiers: d.tiers || [], deals: d.deals || [] }; if (lastCart) { paintCart(lastCart); } }, function () {});
  }
  function fill(t, left) { return esc(String(t || '').replace('{left}', money(left))); }
  function progressHtml(total) {
    if (!X.tiers.length) { return ''; }
    var top = X.tiers[X.tiers.length - 1].amount, next = null;
    for (var i = 0; i < X.tiers.length; i++) { if (total < X.tiers[i].amount) { next = X.tiers[i]; break; } }
    var pct = Math.min(100, Math.round(total / top * 100));
    var msg = next ? '<span class="cb-ic">🚚</span> ' + fill(next.before || ('Add {left} more for ' + next.label), next.amount - total).replace(/(₹[\d,]+)/, '<b>$1</b>')
                   : '<span class="cb-ic">🎉</span> <b>' + esc(X.tiers[X.tiers.length - 1].after || 'Unlocked!') + '</b>';
    return '<div class="cb-prog' + (next ? '' : ' is-done') + '"><p>' + msg + '</p><div class="cb-bar"><i style="width:' + pct + '%"></i>' +
      X.tiers.map(function (t) { return '<em class="' + (total >= t.amount ? 'on' : '') + '" style="left:' + Math.min(100, t.amount / top * 100) + '%" title="' + esc(t.label) + '"></em>'; }).join('') + '</div></div>';
  }
  function bundleHtml(c) {
    var b = c.tm_bundle || {}, h = b.hint, out = '';
    if (b.applied && b.applied.length) {
      out += '<div class="cb-combo is-on"><span class="cb-big">🎉</span><div><b>Combo unlocked!</b><small>' + b.applied.map(function (a) { return esc(a.title) + (a.times > 1 ? ' ×' + a.times : ''); }).join(' + ') + '</small></div><strong>−' + money(b.saving) + '</strong></div>';
    }
    if (h && h.missing > 0) {
      var dots = ''; for (var i = 0; i < h.need; i++) { dots += '<i class="' + (i < h.have ? 'on' : '') + '"></i>'; }
      out += '<div class="cb-combo"><span class="cb-big">🔥</span><div><b>' + esc(h.title) + '</b><small>Add <b>' + h.missing + ' more ' + esc(h.noun + (h.missing > 1 ? 's' : '')) + '</b>' + (h.saving_est > 0 ? ' and save about <b>' + money(h.saving_est) + '</b>' : '') + '</small><span class="cb-dots">' + dots + '<em>' + h.have + '/' + h.need + '</em></span></div>' +
        (X.upsell.length ? '<button type="button" class="cb-pick" data-pick>+ Add ' + esc(h.noun) + '</button>' : '') + '</div>';
    }
    return out;
  }
  function upsellHtml(c, empty) {
    var inCart = {}; (c.items || []).forEach(function (it) { inCart[it.product_id] = true; });
    var list = X.upsell.filter(function (p) { return !inCart[p.id]; });
    if (!list.length) { return ''; }
    var h = (c.tm_bundle || {}).hint;
    return '<div class="cb-ups" data-ups><div class="cb-h"><b>' + (empty ? 'Best sellers' : h && h.missing > 0 ? 'Complete your combo' : 'Customers also bought') + '</b>' + (empty ? '' : '<small>Tap ADD, no need to leave the cart</small>') + '</div><div class="cb-row">' +
      list.map(function (p) {
        var off = p.compare && p.compare > p.price ? Math.round((1 - p.price / p.compare) * 100) : 0;
        return '<div class="cb-card"><a href="/products/' + esc(p.handle) + '" class="cb-img">' + (p.image ? '<img src="' + esc(p.image) + '" alt="" loading="lazy" width="120" height="120">' : '') + (off ? '<span class="cb-off">' + off + '% OFF</span>' : '') + '</a>' +
          '<a class="cb-t" href="/products/' + esc(p.handle) + '">' + esc(cleanTitle(p.title)) + '</a>' +
          (p.rating || p.sold ? '<span class="cb-meta">' + (p.rating ? '★ ' + p.rating : '') + (p.rating && p.sold ? ' · ' : '') + (p.sold ? p.sold.toLocaleString('en-IN') + '+ sold' : '') + '</span>' : '') +
          '<span class="cb-p">' + money(p.price) + (p.compare && p.compare > p.price ? ' <s>' + money(p.compare) + '</s>' : '') + '</span>' +
          '<button type="button" class="cb-add" data-add="' + p.variant_id + '">ADD</button></div>';
      }).join('') + '</div></div>';
  }
  function dealsHtml(c) {
    if (!X.deals.length) { return ''; }
    var b = c.tm_bundle || {}, on = {}, near = b.hint ? b.hint.deal_id : 0;
    (b.applied || []).forEach(function (a) { on[a.deal_id || a.id] = true; });
    return '<div class="cb-deals"><div class="cb-h"><b>Combo offers</b><small>Mix any perfumes, the price drops by itself</small></div>' + X.deals.map(function (d) {
      var tag = on[d.id] ? '<em class="ok">Applied ✓</em>' : d.id === near ? '<em>Almost there</em>' : '';
      return '<a class="cb-deal" href="/collections/tmperfumehouse-full-collection"><span>🎁</span><b>' + esc(d.title) + '</b>' + tag + '</a>';
    }).join('') + '</div>';
  }
  function paintCart(c) {
    lastCart = c;
    if (!cartBody) { return; }
    if (!c.items.length) {
      cartBody.innerHTML = '<div class="cart__empty"><div class="cb-emptyic">🛍️</div><p><b>Your cart is empty</b></p><p>Find a fragrance you will love.</p><p style="margin-top:14px"><a class="btn btn--primary" href="/collections/tmperfumehouse-full-collection">Explore fragrances</a></p></div>' + upsellHtml(c, true);
      cartFoot.hidden = true; return;
    }
    var items = c.items.map(function (it) {
      var img = it.image ? String(it.image).replace(/^https?:/, '') : '';
      var was = it.original_line_price > it.final_line_price ? '<s>' + money(it.original_line_price) + '</s>' : '';
      return '<div class="ci" data-key="' + esc(it.key) + '">' +
        '<a href="' + esc(it.url || '#') + '">' + (img ? '<img src="' + esc(img) + '" alt="" width="72" height="72" loading="lazy">' : '<img alt="">') + '</a>' +
        '<div><a class="ci__t" href="' + esc(it.url || '#') + '">' + esc(cleanTitle(it.product_title)) + '</a>' +
        (it.variant_title && it.variant_title !== 'Default Title' ? '<div class="ci__v">' + esc(it.variant_title) + '</div>' : '') +
        (it.combo_gift && it.quantity <= it.combo_gift ? '<div class="ci__gift" style="display:inline-block;margin-top:6px;font-size:12px;font-weight:700;color:#fff;background:#E8742F;border-radius:6px;padding:3px 10px">✓ Combo item</div></div>' :
        '<div class="qty"><button type="button" data-q="-1" aria-label="One less">−</button><span>' + it.quantity + '</span><button type="button" data-q="1" aria-label="One more">+</button></div></div>') +
        '<div class="ci__price">' + was + (it.combo_gift && it.quantity <= it.combo_gift && it.final_line_price === 0 ? '' : money(it.final_line_price)) + '</div></div>';
    }).join('');
    cartBody.innerHTML = progressHtml(c.total_price) + bundleHtml(c) + '<div class="cb-items">' + items + '</div>' + upsellHtml(c, false) + dealsHtml(c);
    var saved = (c.original_total_price || 0) - c.total_price;
    var sv = $('[data-cart-save]');
    if (sv) { sv.hidden = saved <= 0; sv.innerHTML = saved > 0 ? '🎉 You are saving <b>' + money(saved) + '</b> on this order' : ''; }
    $('[data-cart-total]').textContent = money(c.total_price);
    var go = $('[data-cart-go]'); if (go) { go.firstChild.nodeValue = 'Checkout · ' + money(c.total_price) + ' '; }
    cartFoot.hidden = false;
  }
  function renderCart(c) {
    setCount(c.item_count);
    var sav = (c.tm_bundle && c.tm_bundle.saving) || 0;
    if (lastSaving >= 0 && sav > lastSaving && c.tm_bundle.applied && c.tm_bundle.applied.length) { toast('🎉 Combo unlocked! You save ' + money(sav)); }
    lastSaving = sav;
    paintCart(c);
    clearTimeout(xTimer); xTimer = setTimeout(loadExtra, 150);       // new suggestions for what is in the cart now
  }
  function loadCart() { return json('/cart.js').then(renderCart, function () { if (cartBody) { cartBody.innerHTML = '<p class="cart__empty">Could not load your cart. Please check your internet.</p>'; } }); }
  if (cartBody) {
    cartBody.addEventListener('click', function (e) {
      var add = e.target.closest('[data-add]');
      if (add) { addToCart(add.getAttribute('data-add'), 1, add); return; }
      if (e.target.closest('[data-pick]')) { var u = cartBody.querySelector('[data-ups]'); if (u) { u.scrollIntoView({ behavior: 'smooth', block: 'center' }); u.classList.remove('flash'); void u.offsetWidth; u.classList.add('flash'); } return; }
      var b = e.target.closest('[data-q]');
      if (!b) { return; }
      var row = b.closest('.ci'), n = Number(row.querySelector('.qty span').textContent) + Number(b.getAttribute('data-q'));
      row.classList.add('is-busy');
      json('/cart/change.js', { id: row.getAttribute('data-key'), quantity: Math.max(0, n) }).then(renderCart, function (er) { row.classList.remove('is-busy'); toast(er.message); });
    });
  }

  /** Adds a product to the cart, then opens the cart drawer. */
  function addToCart(variantId, qty, btn) {
    // keep the button's own content (icons too) and put it back afterwards
    var keep = btn ? btn.innerHTML : '';
    if (btn) { btn.disabled = true; btn.textContent = 'Adding…'; }
    return json('/cart/add.js', { id: Number(variantId), quantity: qty || 1 }).then(function () {
      return json('/cart.js');
    }).then(function (c) {
      setCount(c.item_count, true);
      if (window.TMCart && window.TMCart.open) { return; }      // the admin-designed cart opens by itself after an add
      renderCart(c); open('cart');
    }, function (er) { toast(er.message); }).then(function () {
      if (btn) { btn.disabled = false; btn.innerHTML = keep || 'Add'; }
    });
  }

  /* small things */
  $$('[data-year]').forEach(function (y) { y.textContent = new Date().getFullYear(); });
  json('/cart.js').then(function (c) { setCount(c.item_count); }, function () {});
  document.addEventListener('cart:update', function (e) { var d = e.detail && e.detail.data; if (d && typeof d.itemCount === 'number') { setCount(d.itemCount); } });

  window.TM = { addToCart: addToCart, toast: toast, money: money, esc: esc, json: json, open: open, close: close };
})();
