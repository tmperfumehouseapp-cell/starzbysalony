/* Store menu: the round collection pictures (edited in Admin > Online Store > Menu circles).
   window.TM_CIRCLES = a promise with the list, also used by the collection page. */
(function () {
  'use strict';
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var TICK = '<div class="tmph-story-tick" aria-hidden="true"><svg viewBox="0 0 12 12" fill="none"><polyline points="2,6 5,9 10,3" stroke="#ffffff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg></div>';

  /* "/collections/x?filter..." -> this store's collection page */
  function local(url) {
    var m = String(url || '').match(/^\/collections\/([^/?#]+)\/?(\?[^#]*)?/);
    if (!m) { return url; }
    var q = new URLSearchParams(m[2] || '');
    q.delete('sort_by'); q.delete('page');
    var s = q.toString();
    return '/collections/' + encodeURIComponent(decodeURIComponent(m[1])) + (s ? '?' + s : '');
  }
  window.TM_CIRCLE_LINK = local;

  // the server may put the circles inside the page (faster); otherwise ask for them
  window.TM_CIRCLES = Array.isArray(window.__TM_CIRCLES) ? Promise.resolve(window.__TM_CIRCLES) : fetch('/store/api.php?a=circles', { credentials: 'same-origin' })
    .then(function (r) { return r.ok ? r.json() : { circles: [] }; })
    .then(function (d) { return d.circles || []; })
    .catch(function () { return []; });

  window.TM_CIRCLES.then(function (list) {
    var box = document.querySelector('[data-menu-circles]');
    if (!box) { return; }
    var here = location.pathname + location.search;
    box.innerHTML = '<div class="tmph-stories-track">' + list.map(function (c, i) {
      var href = local(c.url), on = href === here || (i === 0 && /^\/collections\/tmperfumehouse-full-collection$/.test(here) && href === here);
      return '<a class="tmph-story' + (on ? ' active-story' : '') + '" href="' + esc(href) + '" aria-label="' + esc(c.label) + '"' + (c.ring ? ' style="--ring:' + esc(c.ring) + '"' : '') + '>' +
        '<div class="tmph-story-ring' + (on ? ' active' : '') + '"><div class="tmph-story-inner">' + (c.img ? '<img src="' + esc(c.img) + '" alt="' + esc(c.label) + '" width="70" height="70" loading="lazy" decoding="async">' : '') + '</div>' + TICK + '</div>' +
        '<span class="tmph-story-label">' + esc(c.label) + '</span></a>';
    }).join('') + '</div>';
    // arrows: show the right one when there is more to see
    var wrap = box.closest('.tmd-mood--inline'), prev = wrap && wrap.querySelector('.tmd-mood__nav--prev'), next = wrap && wrap.querySelector('.tmd-mood__nav--next');
    if (!prev || !next) { return; }
    var upd = function () { prev.disabled = box.scrollLeft <= 4; next.disabled = box.scrollLeft + box.clientWidth >= box.scrollWidth - 4; };
    prev.addEventListener('click', function () { box.scrollBy({ left: -box.clientWidth * 0.8, behavior: 'smooth' }); });
    next.addEventListener('click', function () { box.scrollBy({ left: box.clientWidth * 0.8, behavior: 'smooth' }); });
    box.addEventListener('scroll', upd, { passive: true });
    window.addEventListener('resize', upd);
    document.addEventListener('click', function (e) { if (e.target.closest('[data-open="menu"]')) { setTimeout(upd, 400); } });
    upd();
  });
})();

/* ===== customer care hours + menu extras (from tmperfumehouse.com) ===== */

(function () {
  /* ═══════════════════════════════════════════════════════════
     CUSTOMER CARE HOURS  —  EDIT HERE
     Times are 24-hour, India time (IST). null = closed that day.
     A closing time earlier than the opening time means it closes
     after midnight (e.g. ['09:00', '02:00'] = 9 AM to 2 AM next day).
     ═══════════════════════════════════════════════════════════ */
  var CARE_WEEK = {
    1: ['9:00', '2:00'],    // Monday    (9 AM to 2 AM)
    2: ['9:00', '2:00'],    // Tuesday
    3: ['9:00', '2:00'],    // Wednesday
    4: ['9:00', '2:00'],    // Thursday
    5: ['9:00', '2:00'],    // Friday
    6: ['9:00', '2:00'],    // Saturday
    0: ['9:00', '19:00']    // Sunday  (use null if closed)
  };

  /* TODAY ONLY — change when hours differ today. It stops applying
     by itself after that date, so you never have to clear it.
       date:  'YYYY-MM-DD'   (e.g. '2026-10-07')
       hours: '10:00-16:00'  or  'closed'  or  '' (no override)      */
  var CARE_OVERRIDE = { date: '', hours: '' };
  /* ═════════════════════ end of edit area ═════════════════════ */

  var CARE_DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
  function careMin(t) { var p = t.split(':'); return (+p[0]) * 60 + (+p[1] || 0); }
  function careFmt(t) {
    var m = careMin(t), h = Math.floor(m / 60), mi = m % 60;
    var ap = h >= 12 ? 'PM' : 'AM';
    h = h % 12 || 12;
    return h + (mi ? ':' + (mi < 10 ? '0' : '') + mi : '') + ' ' + ap;
  }
  function careSpan(h) {                                 /* minutes; close may pass 1440 */
    var s = careMin(h[0]), e = careMin(h[1]);
    if (e <= s) e += 1440;
    return [s, e];
  }
  function careHours(day, dateStr) {
    var o = String(CARE_OVERRIDE.hours || '').replace(/\s/g, '').toLowerCase();
    if (o && CARE_OVERRIDE.date === dateStr) return o === 'closed' ? null : o.split('-');
    return CARE_WEEK[day] || null;
  }
  function careLeft(m) {                                 /* minutes -> "3 h 20 m" / "45 min" */
    m = Math.max(1, Math.round(m));
    if (m < 60) return m + ' min';
    var h = Math.floor(m / 60), r = m % 60;
    return h + ' h' + (r ? ' ' + r + ' m' : '');
  }
  function updateCare() {
    var card = document.querySelector('.tmd-care');
    var elState = card && card.querySelector('.tmd-care__state');
    if (!elState) return;
    var elDetail = card.querySelector('.tmd-care__detail');
    var elEta = card.querySelector('.tmd-care__eta');
    var ist = new Date(Date.now() + 19800000);            /* UTC + 5:30 */
    var day = ist.getUTCDay();
    var now = ist.getUTCHours() * 60 + ist.getUTCMinutes();
    var h = careHours(day, ist.toISOString().slice(0, 10));
    var prev = new Date(ist.getTime() - 86400000);
    var ph = careHours(prev.getUTCDay(), prev.toISOString().slice(0, 10));
    var state = 'closed', soon = false, main, detail, eta = '', pct = 0;
    var span = null, off = 0, closeAt = '';
    if (ph && careSpan(ph)[1] > 1440 && now < careSpan(ph)[1] - 1440) {
      span = careSpan(ph); off = -1440; closeAt = ph[1];     /* still inside yesterday's after-midnight hours */
    } else if (h && now >= careSpan(h)[0] && now < careSpan(h)[1]) {
      span = careSpan(h); closeAt = h[1];
    }
    if (span) {
      var s = span[0] + off, e = span[1] + off, left = e - now;
      state = 'open';
      soon = left <= 60;
      main = soon ? 'Closing soon' : 'Open now';
      detail = 'till ' + careFmt(closeAt);
      eta = careLeft(left) + ' left';
      pct = Math.min(100, Math.max(0, (now - s) / (e - s) * 100));
    } else if (h && now < careSpan(h)[0]) {
      main = 'Closed';
      detail = 'opens today at ' + careFmt(h[0]);
      eta = 'in ' + careLeft(careSpan(h)[0] - now);
    } else {
      main = h ? 'Closed' : 'Closed today';
      detail = '';
      for (var i = 1; i <= 7; i++) {
        var nd = new Date(ist.getTime() + i * 86400000);
        var nh = careHours(nd.getUTCDay(), nd.toISOString().slice(0, 10));
        if (nh) {
          detail = 'opens ' + (i === 1 ? 'tomorrow' : CARE_DAYS[nd.getUTCDay()]) + ' at ' + careFmt(nh[0]);
          var mins = i * 1440 - now + careSpan(nh)[0];
          if (mins < 1440) eta = 'in ' + careLeft(mins);
          break;
        }
      }
    }
    elState.textContent = main;
    if (elDetail) elDetail.textContent = detail ? '· ' + detail : '';
    if (elEta) elEta.textContent = eta;
    card.style.setProperty('--tmd-care-p', pct.toFixed(1) + '%');
    card.setAttribute('data-state', state);
    if (soon) card.setAttribute('data-soon', '1'); else card.removeAttribute('data-soon');
    card.setAttribute('aria-label', 'Call customer care on 1800 889 1071. ' + main + (detail ? ', ' + detail : '') + '.');
  }

  /* ── Font Awesome: load once, after the page has settled (skipped if the theme already has it) ── */
  var FA_URL = 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css';
  function loadFA() {
    if (document.getElementById('tmd-fa-css')) return;
    if (document.querySelector('link[href*="font-awesome"],link[href*="fontawesome"],link[href*="fortawesome"],script[src*="fontawesome"]')) return;
    var l = document.createElement('link');
    l.id = 'tmd-fa-css';
    l.rel = 'stylesheet';
    l.href = FA_URL;
    l.crossOrigin = 'anonymous';
    l.referrerPolicy = 'no-referrer';
    document.head.appendChild(l);
  }
  function loadFAWhenIdle() {
    if ('requestIdleCallback' in window) requestIdleCallback(loadFA, { timeout: 2500 });
    else setTimeout(loadFA, 1500);
  }

  /* ── Keep "Full Fragrance Collection" open every time the drawer opens ── */
  function openFragranceAccordion() {
    var d = document.getElementById('Details-menu-drawer-full-fragrance-collection');
    if (d && !d.open) d.open = true;
  }
  function bindDrawerOpen() {
    var drawer = document.getElementById('Details-menu-drawer-container');
    if (!drawer || drawer.dataset.fragranceBound === '1') return;
    drawer.dataset.fragranceBound = '1';
    drawer.addEventListener('toggle', function () {
      if (drawer.open) {
        loadFA();
        openFragranceAccordion();
        updateCare();
        setTimeout(refreshMoodNav, 350);
      } else {
        setTimeout(openFragranceAccordion, 600);
      }
    });
    openFragranceAccordion();
  }

  /* ── Desktop arrows for the category row ── */
  var moodUpdaters = [];
  function refreshMoodNav() { moodUpdaters.forEach(function (f) { f(); }); }
  function bindMoodNav() {
    document.querySelectorAll('.tmd-mood--inline').forEach(function (w) {
      if (w.dataset.navBound === '1') return;
      var sc = w.querySelector('[data-tmph-stories]');
      var prev = w.querySelector('.tmd-mood__nav--prev');
      var next = w.querySelector('.tmd-mood__nav--next');
      if (!sc || !prev || !next) return;
      w.dataset.navBound = '1';
      function upd() {
        prev.disabled = sc.scrollLeft <= 4;
        next.disabled = sc.scrollLeft + sc.clientWidth >= sc.scrollWidth - 4;
      }
      prev.addEventListener('click', function () { sc.scrollBy({ left: -sc.clientWidth * 0.8, behavior: 'smooth' }); });
      next.addEventListener('click', function () { sc.scrollBy({ left: sc.clientWidth * 0.8, behavior: 'smooth' }); });
      sc.addEventListener('scroll', upd, { passive: true });
      window.addEventListener('resize', upd);
      moodUpdaters.push(upd);
      upd();
    });
  }

  function initDrawerExtras() {
    if (document.readyState === 'complete') loadFAWhenIdle();
    else window.addEventListener('load', loadFAWhenIdle);
    setInterval(updateCare, 60000);
    bindDrawerOpen();
    bindMoodNav();
    setTimeout(refreshMoodNav, 700);
    updateCare();
  }
  /* run now if the page is already loaded (section re-render / late script) */
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initDrawerExtras);
  } else {
    initDrawerExtras();
  }
  document.addEventListener('shopify:section:load', function () {
    bindDrawerOpen();
    bindMoodNav();
    updateCare();
  });
})();
