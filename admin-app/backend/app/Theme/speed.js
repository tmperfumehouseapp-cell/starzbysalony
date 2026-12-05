/* TM Speed pack: two small jobs on every page. No libraries.
   1) Pages are saved and shared, so the cart count in the header is filled in here for visitors who have a cart.
   2) "Show all N" under long filter lists (the page only sends the first values; this brings the rest). */
(function () {
  'use strict';

  // ------------------------------------------------------------------ 1) cart count
  function hasCart() { return /(?:^|;\s*)cart=[a-f0-9]{20,}/.test(document.cookie || ''); }

  function paint(n) {
    // the theme's own cart icon (header)
    var icons = document.querySelectorAll('cart-icon');
    for (var i = 0; i < icons.length; i++) {
      var el = icons[i];
      if (typeof el.renderCartBubble !== 'function' || !el.refs || !el.refs.cartBubbleCount) { continue; }
      var shown = parseInt(el.refs.cartBubbleCount.textContent || '0', 10) || 0;
      if (shown !== n) { el.renderCartBubble(n, false, n > 0); }
    }
    // the "originals" header has its own little counter
    var a = document.querySelector('.header-original__cart');
    if (a) {
      var c = a.querySelector('.header-original__cart-count');
      if (n > 0) {
        if (!c) { c = document.createElement('span'); c.className = 'header-original__cart-count'; a.appendChild(c); }
        c.textContent = String(n);
      } else if (c) { c.remove(); }
    }
  }

  function syncCart() {
    if (!hasCart()) { return; }
    fetch('/cart.js', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (c) {
        if (!c || typeof c.item_count !== 'number') { return; }
        var go = function () { paint(c.item_count); };
        if (window.customElements && customElements.whenDefined) { customElements.whenDefined('cart-icon').then(go, go); } else { go(); }
      })
      .catch(function () { /* the count stays as the page showed it */ });
  }

  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', syncCart); } else { syncCart(); }
  window.addEventListener('pageshow', function (e) { if (e.persisted) { syncCart(); } });
  document.addEventListener('prerenderingchange', syncCart);   // a page Chrome opened in the background was just shown

  // ------------------------------------------------------------------ 2) "Show all" for long filter lists
  function showAll(btn) {
    if (btn.getAttribute('data-busy')) { return; }
    btn.setAttribute('data-busy', '1');
    var label = btn.textContent;
    btn.textContent = 'Loading...';
    var comp = btn.closest('facet-inputs-component');
    var id = comp && comp.id;
    var url = new URL(location.href);
    url.searchParams.set('tm_full_filters', '1');
    var sec = btn.closest('.shopify-section');
    if (sec && sec.id && sec.id.indexOf('shopify-section-') === 0) { url.searchParams.set('section_id', sec.id.slice(16)); }
    fetch(url.toString(), { credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) { throw new Error('x'); } return r.text(); })
      .then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var sel = 'facet-inputs-component[id="' + String(id).replace(/"/g, '') + '"]';
        var cur = document.querySelectorAll(sel), nxt = doc.querySelectorAll(sel);
        if (!id || !nxt.length) { throw new Error('x'); }
        for (var i = 0; i < cur.length; i++) {
          var src = nxt[Math.min(i, nxt.length - 1)];
          var n = document.importNode(src, true);
          cur[i].replaceWith(n);
          var more = n.querySelector('.show-more__button');       // the theme's own "show more": open it right away
          if (more) { more.click(); }
        }
      })
      .catch(function () { btn.textContent = label; btn.removeAttribute('data-busy'); });
  }

  document.addEventListener('click', function (e) {
    var b = e.target && e.target.closest ? e.target.closest('[data-tm-showall]') : null;
    if (!b) { return; }
    e.preventDefault();
    showAll(b);
  });
})();