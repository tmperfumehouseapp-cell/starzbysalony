/* "Write a review" on the product page: a panel with the OTP step (same login as My account, 30 days) and the
   review form (stars, review, up to 3 photos). Name and mobile come from our orders, never typed.
   Opens from any button with data-rv-write="<product handle>". Needs review-kit.js. */
(function () {
  'use strict';
  var K = window.TMRV;
  if (!K) { return; }
  var box, handle = '', title = '', st = null, stars = null, pics = null, phone = '', timer = 0, lastFocus = null;

  function $(s) { return box.querySelector(s); }
  function err(t) { var e = $('.rvf-err'); e.textContent = t || ''; e.hidden = !t; }
  function busy(b, on, txt) { b.disabled = on; if (txt) { b.textContent = txt; } }

  function build() {
    box = document.createElement('div');
    box.className = 'rvf';
    box.hidden = true;
    box.innerHTML = '<div class="rvf-scrim" data-close></div>' +
      '<div class="rvf-sheet" role="dialog" aria-modal="true" aria-labelledby="rvf-h">' +
      '<div class="rvf-top"><h2 id="rvf-h">Write a review</h2><button type="button" class="rvf-x" data-close aria-label="Close">✕</button></div>' +
      '<p class="rvf-prod"></p><div class="rvf-err" role="alert" hidden></div><div class="rvf-body"></div></div>';
    document.body.appendChild(box);
    box.addEventListener('click', function (e) { if (e.target.closest('[data-close]')) { close(); } });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !box.hidden) { close(); } });
  }

  function open(h, t) {
    if (!box) { build(); }
    handle = h; title = t || '';
    lastFocus = document.activeElement;
    $('.rvf-prod').textContent = title;
    err('');
    $('.rvf-body').innerHTML = '<p class="rvf-wait">Loading…</p>';
    box.hidden = false;
    document.documentElement.classList.add('rvf-open');
    $('.rvf-x').focus();
    K.call('/tm-review/state?handle=' + encodeURIComponent(handle)).then(function (s) { st = s; route(); }, function (e) { err(e.message); $('.rvf-body').innerHTML = ''; });
  }

  function close() {
    box.hidden = true;
    document.documentElement.classList.remove('rvf-open');
    clearInterval(timer);
    if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
  }

  function route() {
    if (!st.on) { $('.rvf-body').innerHTML = '<p class="rvf-note">Reviews are closed right now. Please WhatsApp us your feedback.</p>'; return; }
    if (st.logged_in) { form(); return; }
    if (!st.otp) { $('.rvf-body').innerHTML = '<p class="rvf-note">Writing reviews opens soon. Please WhatsApp us your feedback until then.</p>'; return; }
    askPhone();
  }

  /* ---------- step 1: mobile + OTP (only when not verified in the last 30 days) ---------- */
  function askPhone() {
    $('.rvf-body').innerHTML = '<form class="rvf-form" novalidate>' +
      '<p class="rvf-note">First, verify your mobile number. We use it to find your order so your review gets the <b>✓ Verified buyer</b> badge. It is never shown on the website.</p>' +
      '<label class="rvf-lab" for="rvf-phone">Mobile number</label>' +
      '<div class="rvf-phone"><span>+91</span><input id="rvf-phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" placeholder="10 digit mobile number" required></div>' +
      '<button class="rvf-btn" type="submit">Send OTP</button></form>';
    var f = $('form'), inp = $('#rvf-phone');
    inp.value = phone;
    inp.focus();
    f.addEventListener('submit', function (e) {
      e.preventDefault(); err('');
      var p = inp.value.replace(/\D/g, '').slice(-10);
      if (!/^[6-9]\d{9}$/.test(p)) { err('Enter your 10 digit mobile number.'); return; }
      var b = f.querySelector('button'); busy(b, true, 'Sending…');
      K.call('/tm-account/otp', { phone: p }).then(function (r) { phone = p; askCode(r.wait || 30); }, function (e2) { err(e2.message); busy(b, false, 'Send OTP'); });
    });
  }

  function askCode(wait) {
    $('.rvf-body').innerHTML = '<form class="rvf-form" novalidate>' +
      '<label class="rvf-lab" for="rvf-code">Enter the 6 digit OTP sent to <b>+91 ' + K.esc(phone) + '</b> <button type="button" class="rvf-link" data-change>Change</button></label>' +
      '<input class="rvf-code" id="rvf-code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="••••••" required>' +
      '<button class="rvf-btn" type="submit">Verify</button>' +
      '<p class="rvf-resend"><span data-timer></span> <button type="button" class="rvf-link" data-resend hidden>Resend OTP</button></p></form>';
    var f = $('form'), inp = $('#rvf-code'), t = $('[data-timer]'), rs = $('[data-resend]'), left = wait;
    inp.focus();
    clearInterval(timer);
    function tick() { if (left > 0) { t.textContent = 'Resend in ' + left + 's'; rs.hidden = true; left--; } else { t.textContent = ''; rs.hidden = false; clearInterval(timer); } }
    tick(); timer = setInterval(tick, 1000);
    $('[data-change]').addEventListener('click', function () { clearInterval(timer); askPhone(); });
    rs.addEventListener('click', function () {
      err(''); rs.disabled = true;
      K.call('/tm-account/otp', { phone: phone }).then(function (r) { rs.disabled = false; left = r.wait || 30; tick(); clearInterval(timer); timer = setInterval(tick, 1000); }, function (e) { rs.disabled = false; err(e.message); });
    });
    f.addEventListener('submit', function (e) {
      e.preventDefault(); err('');
      var c = inp.value.replace(/\D/g, '');
      if (c.length !== 6) { err('Enter the 6 digit OTP.'); return; }
      var b = f.querySelector('button[type=submit]'); busy(b, true, 'Checking…');
      K.call('/tm-account/verify', { phone: phone, code: c }).then(function () {
        clearInterval(timer);
        return K.call('/tm-review/state?handle=' + encodeURIComponent(handle)).then(function (s) { st = s; route(); });
      }, function (e2) { err(e2.message); busy(b, false, 'Verify'); });
    });
  }

  /* ---------- step 2: the review ---------- */
  function form() {
    var mine = st.mine;
    $('.rvf-body').innerHTML = '<form class="rvf-form" novalidate>' +
      '<p class="rvf-me">' + (st.name && st.name !== 'Customer' ? '✓ Verified as <b>' + K.esc(st.name) + '</b> · ' : '✓ Mobile verified · ') + K.esc(st.phone) +
      (st.bought ? '<br><span>Order ' + K.esc(st.order) + ' found: your review gets the <b>Verified buyer</b> badge.</span>' : '<br><span class="rvf-me-no">We did not find this perfume in your orders, so the review shows without the Verified buyer badge.</span>') + '</p>' +
      (mine ? '<p class="rvf-note">You reviewed this perfume before. Sending again replaces your old review.</p>' : '') +
      '<span class="rvf-lab" id="rvf-sl">Your rating</span><div data-stars aria-labelledby="rvf-sl"></div>' +
      '<label class="rvf-lab" for="rvf-body">Your review</label>' +
      '<textarea class="rvf-in" id="rvf-body" rows="4" maxlength="2000" placeholder="How is the smell? How long does it last? Did you get compliments?"></textarea>' +
      '<label class="rvf-lab" for="rvf-title">Title <small>(optional)</small></label>' +
      '<input class="rvf-in" id="rvf-title" maxlength="120" placeholder="e.g. Lasts the whole day">' +
      '<span class="rvf-lab">Photos <small>(optional, up to 3)</small></span><div data-pics></div>' +
      '<button class="rvf-btn" type="submit">Submit review</button></form>';
    stars = K.stars($('[data-stars]'), mine ? mine.rating : 0);
    pics = K.photos($('[data-pics]'), 3, err);
    if (mine) { $('#rvf-body').value = mine.body || ''; $('#rvf-title').value = mine.title || ''; }
    var f = $('form');
    f.addEventListener('submit', function (e) {
      e.preventDefault(); err('');
      var r = stars.get(), body = $('#rvf-body').value.trim();
      if (!r) { err('Please tap the stars to give a rating.'); return; }
      if (body.length < 3) { err('Please write a few words about the perfume.'); $('#rvf-body').focus(); return; }
      var b = f.querySelector('button[type=submit]'); busy(b, true, 'Sending…');
      K.call('/tm-review/submit', { handle: handle, rating: r, title: $('#rvf-title').value, body: body, photos: pics.get() })
        .then(done, function (e2) {
          if (e2.status === 401) { st.logged_in = false; route(); }
          err(e2.message); busy(b, false, 'Submit review');
        });
    });
  }

  function done(r) {
    var low = stars.get() <= 2;
    $('.rvf-body').innerHTML = '<div class="rvf-done"><div class="rvf-tick" aria-hidden="true">' + (low ? '🙏' : '✓') + '</div>' +
      '<h3>Thank you, ' + K.esc(String(r.name || '').split(' ')[0] || 'friend') + '!</h3>' +
      '<p>' + (low ? 'We are sorry the perfume did not make you happy. Our team will call you soon to make it right.'
        : r.status === 'published' ? 'Your review is now on the website.' : 'Your review will show on the website after a quick check.') + '</p>' +
      '<button type="button" class="rvf-btn rvf-btn--ghost" data-close>Close</button></div>';
    $('.rvf-done [data-close]').focus();
  }

  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-rv-write]');
    if (b) { e.preventDefault(); open(b.getAttribute('data-rv-write'), b.getAttribute('data-rv-title')); }
  });
})();
