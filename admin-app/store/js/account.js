/* My account (/account): log in with mobile number + OTP, then see orders, tracking and details.
 * Talks to /tm-account/* (backend/app/Theme/AccountFront.php). The login cookie is HTTP-only: this script never sees it. */
(function () {
  'use strict';
  var $ = function (id) { return document.getElementById(id); };
  var phone = '', timer = null, data = null;
  var WA = '919712359275';
  var STATUS = { unfulfilled: 'Order placed', packed: 'Packed', shipped: 'Shipped', delivered: 'Delivered', rto: 'Returned', cancelled: 'Cancelled' };
  var STEP = { unfulfilled: 0, packed: 1, shipped: 2, delivered: 3 };

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function rs(n) { n = Number(n) || 0; return '₹' + n.toLocaleString('en-IN', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 }); }
  function day(s) { var d = new Date(String(s).replace(' ', 'T') + '+05:30'); return isNaN(d) ? s : d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }); }
  function safeUrl(u) { return /^(https:\/\/|\/(?!\/))/.test(String(u || '')) ? u : ''; }

  function call(path, body) {
    var opt = { credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (body && path === 'verify') { try { body.vid = localStorage.getItem('tm_vid') || ''; } catch (e) { /* private mode */ } }   // shop visitor id, for Customers > Segments
    if (body) { opt.method = 'POST'; opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(body); }
    return fetch('/tm-account/' + path, opt).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Please try again.' }; }).then(function (j) {
        if (!j.ok) { var e = new Error(j.error || 'Something went wrong.'); e.status = r.status; e.open = j.login_open; throw e; }
        return j.data;
      });
    }, function () { throw new Error('No internet connection. Please try again.'); });
  }

  function show(which) {
    $('acLoading').hidden = true; $('acLogin').hidden = which !== 'login'; $('acHome').hidden = which !== 'home';
  }
  function err(id, msg) { var e = $(id); e.textContent = msg || ''; e.hidden = !msg; }

  /* ---------- login ---------- */
  function countdown(sec) {
    clearInterval(timer); $('acResend').hidden = true;
    var left = sec;
    var tick = function () {
      if (left <= 0) { clearInterval(timer); $('acTimer').textContent = ''; $('acResend').hidden = false; return; }
      $('acTimer').textContent = 'Resend OTP in ' + left + 's'; left--;
    };
    tick(); timer = setInterval(tick, 1000);
  }
  function sendOtp(btn) {
    err('acErr', '');
    var p = $('acPhone').value.replace(/\D/g, '').slice(-10);
    if (!/^[6-9]\d{9}$/.test(p)) { err('acErr', 'Enter your 10 digit mobile number.'); $('acPhone').focus(); return; }
    btn.disabled = true;
    call('otp', { phone: p }).then(function (r) {
      phone = p; try { localStorage.setItem('tm_ac_phone', p); } catch (x) { /* private mode */ }
      $('acTo').textContent = '+91 ' + r.phone;
      $('acPhoneForm').hidden = true; $('acCodeForm').hidden = false; $('acSub').textContent = 'We sent you a one-time code by SMS.';
      $('acCode').value = ''; $('acCode').focus(); countdown(r.wait || 30);
    }, function (e) { err('acErr', e.message); }).then(function () { btn.disabled = false; });
  }
  // autofill / paste: "+91 98765 43210", "098765 43210" or "9876543210" all become the 10 digits
  function tidy() {
    var el = $('acPhone'), d = el.value.replace(/\D/g, '');
    if (d.length > 10) { d = d.slice(-10); }
    if (d !== el.value) { el.value = d; }
  }
  $('acPhone').addEventListener('input', tidy);
  $('acPhone').addEventListener('change', tidy);
  // the number used last time on this phone is filled in (only the number, saved in this browser)
  try {
    var last = localStorage.getItem('tm_ac_phone');
    if (!last) { var ck = JSON.parse(localStorage.getItem('tmck_f') || '{}'); last = String(ck.phone || '').replace(/\D/g, '').slice(-10); }   // or the number typed at checkout
    if (last && /^[6-9]\d{9}$/.test(last) && !$('acPhone').value) { $('acPhone').value = last; }
  } catch (x) { /* private mode */ }
  $('acPhoneForm').addEventListener('submit', function (e) { e.preventDefault(); sendOtp($('acSend')); });
  $('acResend').addEventListener('click', function () { $('acPhone').value = phone; sendOtp(this); });
  $('acChange').addEventListener('click', function () {
    clearInterval(timer); $('acCodeForm').hidden = true; $('acPhoneForm').hidden = false; err('acErr', '');
    $('acSub').textContent = 'Log in with your mobile number to see your orders and track them.'; $('acPhone').focus();
  });
  $('acCode').addEventListener('input', function () {
    this.value = this.value.replace(/\D/g, '').slice(0, 6);
    if (this.value.length === 6) { $('acCodeForm').requestSubmit ? $('acCodeForm').requestSubmit() : verify(); }
  });
  function verify() {
    var b = $('acVerify'); if (b.disabled) { return; }
    err('acErr', '');
    var c = $('acCode').value;
    if (c.length !== 6) { err('acErr', 'Enter the 6 digit OTP.'); return; }
    b.disabled = true;
    call('verify', { phone: phone, code: c }).then(function (r) { clearInterval(timer); data = r; home(); }, function (e) { err('acErr', e.message); $('acCode').select(); }).then(function () { b.disabled = false; });
  }
  $('acCodeForm').addEventListener('submit', function (e) { e.preventDefault(); verify(); });

  /* ---------- account ---------- */
  function niceDate(d) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(d || ''));
    if (!m) { return d; }
    var t = new Date(+m[1], +m[2] - 1, +m[3]);
    return t.toLocaleDateString('en-IN', { weekday: 'short', day: 'numeric', month: 'short' });
  }
  var STEPS = ['Placed', 'Packed', 'Shipped', 'Delivered'];
  function orderHtml(o) {
    var st = o.status, cut = st === 'cancelled' || st === 'rto', at = STEP[st] || 0;
    var count = o.items.reduce(function (n, i) { return n + i.qty; }, 0);
    var first = o.items[0] || { title: '' }, img = safeUrl(first.img);
    var more = o.items.length > 1 ? ' + ' + (o.items.length - 1) + ' more' : '';
    var line = st === 'delivered' ? 'Delivered' : st === 'shipped' ? (o.etd ? 'Arriving ' + niceDate(o.etd) : 'On the way')
      : st === 'packed' ? (o.etd ? 'Packed · arriving ' + niceDate(o.etd) : 'Packed, ships soon') : cut ? (STATUS[st] || st) : 'Order placed';
    var track = cut ? '' : safeUrl(o.track_url);
    var help = 'https://wa.me/' + WA + '?text=' + encodeURIComponent('Hi TMPH, I need help with my order ' + o.number);
    var bar = cut ? '' : '<div class="ac-bar" aria-label="' + esc(line) + '">' + STEPS.map(function (t, i) { return '<i class="' + (i <= at ? 'on' : '') + '"></i>'; }).join('') + '</div>' +
      '<div class="ac-barl">' + STEPS.map(function (t, i) { return '<span class="' + (i === at ? 'now' : '') + '">' + t + '</span>'; }).join('') + '</div>';
    var items = o.items.map(function (i) {
      var url = safeUrl(i.url), im = safeUrl(i.img);
      return '<' + (url ? 'a href="' + esc(url) + '"' : 'div') + ' class="ac-item">' + (im ? '<img src="' + esc(im) + '" alt="" loading="lazy" width="48" height="48">' : '<span class="ac-noimg"></span>') +
        '<div><b>' + esc(i.title) + '</b><small>' + (i.variant ? esc(i.variant) + ' · ' : '') + 'Qty ' + i.qty + '</small></div><em>' + rs(i.price * i.qty) + '</em></' + (url ? 'a' : 'div') + '>';
    }).join('');
    var rows = [['Items', rs(o.subtotal)]];
    if (o.discount > 0) { rows.push(['Discount', '− ' + rs(o.discount)]); }
    if (o.shipping > 0) { rows.push(['Shipping', rs(o.shipping)]); }
    if (o.cod_fee > 0) { rows.push(['COD charge', rs(o.cod_fee)]); }
    if (o.tax_added && o.tax > 0) { rows.push(['GST', rs(o.tax)]); }
    rows.push(['Total', '<b>' + rs(o.total) + '</b>']);
    if (o.paid > 0 && o.paid < o.total) { rows.push(['Paid', rs(o.paid)], ['To pay on delivery', rs(o.total - o.paid)]); }
    return '<article class="ac-order s-' + esc(st) + '"><details><summary>' +
      (img ? '<img class="ac-oimg" src="' + esc(img) + '" alt="" loading="lazy" width="64" height="64">' : '<span class="ac-oimg"></span>') +
      '<div class="ac-oinfo"><span class="ac-badge s-' + esc(st) + '">' + esc(line) + '</span><b>' + esc(first.title) + esc(more) + '</b>' +
      '<small>' + rs(o.total) + ' · ' + esc(day(o.date)) + ' · #' + esc(o.number) + '</small></div><i class="ac-chev" aria-hidden="true"></i></summary>' +
      '<div class="ac-od">' + bar + '<div class="ac-items">' + items + '</div><dl>' + rows.map(function (r) { return '<dt>' + r[0] + '</dt><dd>' + r[1] + '</dd>'; }).join('') + '</dl>' +
        '<p class="ac-meta">' + esc(o.payment) + ' · ' + count + ' item' + (count === 1 ? '' : 's') + (o.courier || o.awb ? '<br>' + esc(o.courier) + (o.awb ? ' · AWB ' + esc(o.awb) : '') : '') + '</p>' +
        (o.address.length ? '<p class="ac-meta">' + o.address.map(esc).join(', ') + '</p>' : '') +
        '<a class="ac-help" href="' + esc(help) + '" target="_blank" rel="noopener">Need help with this order?</a></div></details>' +
      (track ? '<a class="ac-track" href="' + esc(track) + '" target="_blank" rel="noopener">Track</a>' : '') + '</article>';
  }

  function home() {
    var c = data.customer, name = (c.first_name || '').trim();
    $('acHello').textContent = 'Hi' + (name ? ', ' + name.charAt(0).toUpperCase() + name.slice(1) : '');
    $('acMeta').textContent = '+91 ' + c.phone.slice(0, 5) + ' ' + c.phone.slice(5);
    $('acCount').textContent = data.orders.length ? '(' + data.orders.length + ')' : '';
    $('acQWa').href = 'https://wa.me/' + WA + '?text=' + encodeURIComponent('Hi TMPH, I need help. My mobile number is ' + c.phone);
    $('acOrders').innerHTML = data.orders.length ? data.orders.map(orderHtml).join('') :
      '<div class="ac-empty"><b>No orders yet</b><p>Orders placed with this mobile number will show here.</p><a class="ac-btn ac-btn--sm" href="/collections/all">Start shopping</a></div>';
    $('acFirst').value = c.first_name; $('acLast').value = c.last_name; $('acEmail').value = c.email; $('acMob').value = '+91 ' + c.phone;
    show('home');
  }

  document.querySelectorAll('.ac-tab').forEach(function (t) {
    t.addEventListener('click', function () {
      document.querySelectorAll('.ac-tab').forEach(function (x) { var on = x === t; x.classList.toggle('is-on', on); x.setAttribute('aria-selected', on ? 'true' : 'false'); });
      $('acOrders').hidden = t.getAttribute('data-tab') !== 'orders'; $('acProfile').hidden = t.getAttribute('data-tab') !== 'profile';
    });
  });
  $('acProfileForm').addEventListener('submit', function (e) {
    e.preventDefault(); err('acPErr', ''); $('acPOk').hidden = true;
    var b = this.querySelector('button[type=submit]'); b.disabled = true;
    call('profile', { first_name: $('acFirst').value.trim(), last_name: $('acLast').value.trim(), email: $('acEmail').value.trim() })
      .then(function (r) { data = r; home(); $('acPOk').hidden = false; }, function (x) { if (x.status === 401) { show('login'); } err('acPErr', x.message); })
      .then(function () { b.disabled = false; });
  });
  function logout(all) {
    call('logout', { everywhere: !!all }).then(function () {}, function () {}).then(function () {
      data = null; $('acPhone').value = ''; $('acCodeForm').hidden = true; $('acPhoneForm').hidden = false; show('login');
    });
  }
  $('acLogout').addEventListener('click', function () { logout(false); });
  $('acAll').addEventListener('click', function () { if (confirm('Log out of every phone and computer?')) { logout(true); } });

  function soon() {
    // login by OTP not switched on yet (no SMS company in Settings > Customer login): offer tracking on WhatsApp
    $('acSoon').hidden = false; $('acPhoneForm').hidden = true; $('acCodeForm').hidden = true;
    $('acSub').textContent = 'See your orders and track them here.';
    $('acWa').href = 'https://wa.me/' + WA + '?text=' + encodeURIComponent('Hi TMPH, please share the tracking of my order. My order number / mobile number is: ');
  }
  call('me').then(function (r) { data = r; home(); }, function (e) {
    show('login');
    if (e.open === false) { soon(); return; }
    if (e.status && e.status !== 401) { err('acErr', e.message); }
  });
})();

/* footer menus open on desktop + floating WhatsApp button */
if (window.matchMedia('(min-width: 750px)').matches) { document.querySelectorAll('[data-desk-open]').forEach(function (d) { d.open = true; }); }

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
    