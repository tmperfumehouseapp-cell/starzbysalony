/* Search panel (same screen as tmperfumehouse.com). Results come from /store/api.php?a=search. */
(function () {
  'use strict';
  var root = document.getElementById('search'); if (!root) { return; }
  var input = document.getElementById('cmdk-input'), out = root.querySelector('[data-sr]'), nores = root.querySelector('[data-nores]');
  var reset = root.querySelector('.predictive-search__reset-button');
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var money = function (n) { return 'Rs. ' + Number(n).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
  var t = null, seq = 0;
  if (!input || !out) { return; }

  function mark(text, q) {
    var i = text.toLowerCase().indexOf(q.toLowerCase());
    return i < 0 ? esc(text) : esc(text.slice(0, i)) + '<mark>' + esc(text.slice(i, i + q.length)) + '</mark>' + esc(text.slice(i + q.length));
  }
  function render(q, items) {
    if (nores) { nores.hidden = items.length > 0; }
    if (!items.length) {
      out.innerHTML = '';
      if (nores) {
        var tt = nores.querySelector('.tm-nores__title span'); if (tt) { tt.textContent = 'for “' + q + '”'; }
        var btn = nores.querySelector('.tm-nores__btn');
        if (btn) {
          btn.href = 'https://api.whatsapp.com/send?phone=919712359275&text=' + encodeURIComponent('Hi TM Perfume House, I am looking for ' + q + '. Do you have it?');
          var lab = btn.querySelector('span:not(.tm-wa-ico):not(.tm-wa-arrow)'); if (lab) { lab.textContent = 'Ask about “' + q + '”'; }
        }
      }
      return;
    }
    // suggestion chips: the perfume names that match (like Shopify's query suggestions)
    var seen = {}, pills = [];
    items.forEach(function (p) {
      var n = p.title.split(' - ')[0].split(' | ')[0].trim().toLowerCase();
      if (n && !seen[n] && pills.length < 10) { seen[n] = 1; pills.push(n); }
    });
    out.innerHTML = '<div class="predictive-search-results__inner">' +
      '<ul class="tmx-pills">' + [q.toLowerCase()].concat(pills.filter(function (x) { return x !== q.toLowerCase(); })).slice(0, 10).map(function (s) {
        return '<li class="predictive-search-results__card--query"><a class="pills__pill predictive-search-results__pill" href="/search?type=product&q=' + encodeURIComponent(s) + '"><span>' + mark(s, q) + '</span></a></li>';
      }).join('') + '</ul>' +
      '<div class="predictive-search-results__products"><h4 class="predictive-search-results__title">Products</h4><ul class="tmx-grid">' + items.map(function (p) {
        return '<li class="predictive-search-results__card predictive-search-results__card--product"><div class="resource-card" data-resource-type="product">' +
          '<a class="resource-card__link" href="' + esc(p.url) + '"><span class="visually-hidden">' + esc(p.title) + '</span></a>' +
          '<div class="resource-card__media">' + (p.img ? '<img class="resource-card__image" src="' + esc(p.img) + '" alt="" width="500" height="625" loading="lazy">' : '') + '</div>' +
          '<div class="resource-card__content"><p class="resource-card__title paragraph">' + esc(p.name || p.title) + '</p><div><div class="price__regular"><span class="price">' + money(p.price) + '</span></div></div></div>' +
          '</div></li>';
      }).join('') + '</ul></div>' +
      '<div class="tmx-viewall"><a href="/search?type=product&q=' + encodeURIComponent(q) + '">View all</a></div></div>';
  }
  function run() {
    var q = input.value.trim();
    if (reset) { reset.hidden = !q; }
    clearTimeout(t);
    if (q.length < 2) { out.innerHTML = ''; if (nores) { nores.hidden = true; } return; }
    out.classList.add('tmx-loading');
    t = setTimeout(function () {
      var my = ++seq;
      fetch('/store/api.php?a=search&q=' + encodeURIComponent(q), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
        if (my !== seq) { return; }
        out.classList.remove('tmx-loading');
        render(q, (d && d.items) || []);
      }).catch(function () { out.classList.remove('tmx-loading'); });
    }, 220);
  }
  input.addEventListener('input', run);
  if (reset) { reset.hidden = true; reset.addEventListener('click', function () { input.value = ''; run(); input.focus(); }); }
  // when the panel opens: cursor in the search box
  new MutationObserver(function () { if (!root.hidden) { setTimeout(function () { input.focus(); }, 60); } }).observe(root, { attributes: true, attributeFilter: ['hidden'] });
  // the empty search goes nowhere
  var form = input.form;
  if (form) { form.addEventListener('submit', function (e) { if (!input.value.trim()) { e.preventDefault(); } }); }
})();

/* the names that slide up in the empty search box: store/js/search-ticker.js */

/* ===== trending today (from tmperfumehouse.com) ===== */

  (function () {
    var root = document.getElementById('search-modal');
    if (!root) return;
    var box = root.querySelector('[data-tm-trend]');
    var chips = root.querySelector('[data-tm-trend-chips]');
    var input = document.getElementById('cmdk-input');
    var form = root.querySelector('form');
    if (!box || !chips || !input || !form) return;

    var EP = box.getAttribute('data-endpoint') || '';
    /* add ?tmdebug=1 to any store page URL to see why Trending does / does not load */
    var DBG = /[?&]tmdebug=1/.test(location.search);
    function dbg(m) { if (!DBG) return; box.hidden = false; chips.textContent = m; }
    var SURL = box.getAttribute('data-search-url') || '/search';
    var KEY = 'tmTrend1', TTL = 30 * 60 * 1000;

    function render(list) {
      chips.textContent = '';
      list.slice(0, 6).forEach(function (t, i) {
        var a = document.createElement('a');
        a.className = 'tm-trend__chip' + (i < 3 ? ' is-hot' : '');
        a.href = SURL + '?type=product&q=' + encodeURIComponent(t);
        a.setAttribute('data-track', 'Trending search ' + (i + 1) + ': ' + t);
        if (i < 3) { var b = document.createElement('b'); b.textContent = i + 1; a.appendChild(b); }
        a.appendChild(document.createTextNode(t));
        chips.appendChild(a);
      });
      box.hidden = list.length < 3;
      fillTry(list);
    }

    /* no-result card: "Popular right now" chips from the trending list */
    var tryBox = root.querySelector('[data-tm-try]');
    var tryChips = root.querySelector('[data-tm-try-chips]');
    function fillTry(list) {
      if (!tryBox || !tryChips || list.length < 3) return;
      tryChips.textContent = '';
      list.slice(0, 3).forEach(function (t) {
        var a = document.createElement('a');
        a.className = 'tm-pop-chip';
        a.href = SURL + '?type=product&q=' + encodeURIComponent(t);
        a.textContent = t;
        tryChips.appendChild(a);
      });
      tryBox.hidden = false;
    }

    function clean(list) {
      if (!Array.isArray(list)) return [];
      return list.filter(function (t) { return typeof t === 'string' && t.length >= 3 && t.length <= 40; });
    }

    function load() {
      if (!EP) { dbg('Trending: no endpoint set'); return; }
      if (!DBG) {
        try {
          var c = JSON.parse(localStorage.getItem(KEY) || 'null');
          if (c && Date.now() - c.at < TTL) { render(clean(c.terms)); return; }
        } catch (e) {}
      }
      dbg('Trending: loading ' + EP);
      fetch(EP + '?a=top' + (DBG ? '&x=' + Date.now() : ''), { credentials: 'omit' })
        .then(function (r) {
          if (!r.ok) { dbg('Trending: server answered HTTP ' + r.status); return null; }
          return r.json();
        })
        .then(function (d) {
          if (!d) return;
          var terms = clean(d.terms);
          if (terms.length) {
            try { localStorage.setItem(KEY, JSON.stringify({ at: Date.now(), terms: terms })); } catch (e) {}
            render(terms);
          }
          if (terms.length < 3) dbg('Trending: server sent ' + terms.length + ' keywords (needs 3 or more)');
        })
        .catch(function (e) { dbg('Trending: request blocked or failed - ' + (e && e.message)); });
    }
    (window.requestIdleCallback || function (f) { setTimeout(f, 1500); })(load);

    /* log real searches (only when the search found something) */
    var last = '', lastAt = 0;
    function noResults() { return !!form.querySelector('.predictive-search-results__no-results'); }
    function logTerm() {
      var t = (input.value || '').trim();
      if (!EP || t.length < 3 || noResults()) return;
      if (t === last && Date.now() - lastAt < 5000) return;
      last = t; lastAt = Date.now();
      var body = new URLSearchParams({ a: 'log', q: t });
      try {
        if (!(navigator.sendBeacon && navigator.sendBeacon(EP, body))) {
          fetch(EP, { method: 'POST', body: body, keepalive: true, mode: 'no-cors' });
        }
      } catch (e) {}
    }
    form.addEventListener('submit', logTerm);
    input.addEventListener('keydown', function (e) { if (e.key === 'Enter') logTerm(); });
    root.addEventListener('click', function (e) {
      if (e.target.closest && e.target.closest('.predictive-search-form__content a')) logTerm();
    });

    /* no-result card: show what was searched */
    var termEl = root.querySelector('[data-tm-term]');
    var askEl = root.querySelector('[data-tm-ask]');
    function showTerm() {
      var t = (input.value || '').trim();
      if (t.length > 24) t = t.slice(0, 24) + '\u2026';
      if (termEl) termEl.textContent = t ? ' for \u201c' + t + '\u201d' : '';
      if (askEl) askEl.textContent = t ? 'Ask about \u201c' + t + '\u201d' : 'Ask on WhatsApp';
    }
    input.addEventListener('input', showTerm);

    /* WhatsApp: add what the visitor typed to the message */
    root.addEventListener('click', function (e) {
      var a = e.target.closest && e.target.closest('[data-tm-wa]');
      if (!a) return;
      var t = (input.value || '').trim();
      var msg = t.length >= 2
        ? "Hi TMPerfumehouse, I'm looking for " + t + ". Can you help me?"
        : a.getAttribute('data-msg');
      a.href = a.getAttribute('data-base') + encodeURIComponent(msg);
    });
  })();
