/* "Login to check" (Admin > Online Store > Offer login lock): on chosen product pages the secret 20 ml offer stays
   locked until the visitor logs in with mobile + OTP (same login as My account and the checkout).
   Locked: the dark strip under Add to Cart shows a teaser + "Login to check"; the green "1 will cost you just ₹…" line
   and the popup "1 bottle costs just ₹…" lines are blurred. Price, sizes, combo cards and Add to Cart stay open.
   Server: GET /tm-offer/state, POST /tm-offer/event | otp | verify (backend/app/Theme/OfferLockFront.php). */
(function () {
  'use strict';
  var m = /^\/products\/([^/?#]+)/.exec(location.pathname);
  if (!m || !window.fetch) { return; }
  var H = decodeURIComponent(m[1]).toLowerCase(), S = null, strip = null, keep = '', busy = false, until = 0, timer = null, sentTo = '';
  function $(s, r) { return (r || document).querySelector(s); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function post(url, body) {
    if (/verify$/.test(url)) { try { body.vid = localStorage.getItem('tm_vid') || ''; } catch (e) { /* private mode */ } }   // shop visitor id, for Customers > Segments
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-TM-Offer': '1' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Please try again.' }; }); });
  }
  function ev(e) { post('/tm-offer/event', { e: e, h: H }).catch(function () { /* never matters */ }); }

  var CSS = '.tm-offerline.tmol-on{display:block!important;cursor:pointer;text-align:left}' +
    '.tm-offerline.tmol-on .tmol-row{display:flex;gap:10px;align-items:center;width:100%}' +
    '.tm-offerline.tmol-on .tmol-ic{font-size:24px;line-height:1;flex:none}' +
    '.tm-offerline.tmol-on .tmol-t{flex:1;min-width:0}' +
    '.tm-offerline.tmol-on .tmol-k{display:block;font-size:10.5px;letter-spacing:.16em;font-weight:800;color:#f5c96b}' +
    '.tm-offerline.tmol-on .tmol-b{display:block;font-size:15px;font-weight:800;color:#fff;margin-top:3px;line-height:1.3}' +
    '.tm-offerline.tmol-on .tmol-go{display:block;width:100%;position:static;transform:none;margin-top:10px;text-align:center;border-radius:999px;padding:10px;font-weight:800;font-size:14px;color:#3a1a08;background:linear-gradient(135deg,#ffd27a,#f5a524);box-shadow:0 6px 14px -8px rgba(0,0,0,.6)}' +
    'body.tmol-locked [data-b="offermsg"],body.tmol-locked .tmph-pm-r1 em,body.tmol-locked .tmph-pm-r2 em,body.tmol-locked .tmph-pm-r3 em{filter:blur(5px);user-select:none;cursor:pointer}' +
    '.tmol-done{font-size:12px;font-weight:700;color:#0e8a4a;text-align:center;margin:6px 0 0}' +
    '.tmol-bg{position:fixed;inset:0;background:rgba(20,10,5,.5);z-index:2147483000;opacity:0;transition:opacity .2s}' +
    '.tmol-bg.on{opacity:1}' +
    '.tmol-sh{position:fixed;left:0;right:0;bottom:0;z-index:2147483001;background:#fff;border-radius:22px 22px 0 0;padding:16px 16px calc(18px + env(safe-area-inset-bottom));max-width:520px;margin:0 auto;transform:translateY(100%);transition:transform .25s ease;font-family:inherit;color:#2b2622;box-shadow:0 -10px 30px rgba(0,0,0,.2)}' +
    '.tmol-sh.on{transform:none}' +
    '.tmol-grab{width:40px;height:4px;border-radius:4px;background:#ddd;margin:0 auto 12px}' +
    '.tmol-x{position:absolute;right:12px;top:10px;border:0;background:#f5efe9;border-radius:50%;width:32px;height:32px;font-size:18px;cursor:pointer;color:#7a6e64}' +
    '.tmol-sh h3{margin:0 0 4px;font-size:19px;font-weight:800;text-transform:none;letter-spacing:0;font-family:inherit;color:#2b2622;padding-right:36px}' +
    '.tmol-sh p{margin:0 0 12px;color:#7a6e64;font-size:13px;line-height:1.45}' +
    '.tmol-in{display:flex;align-items:center;gap:8px;border:1.5px solid #ff7a2f;border-radius:12px;padding:0 12px;box-shadow:0 0 0 4px #ffe3cc}' +
    '.tmol-in span{font-weight:700;color:#7a6e64;border-right:1px solid #e6d5c5;padding-right:8px}' +
    '.tmol-in input{flex:1;min-width:0;border:0;outline:0;font:inherit;font-size:17px;padding:12px 0;background:none;color:#2b2622}' +
    '.tmol-cons{display:flex;gap:7px;font-size:12px;color:#7a6e64;margin:10px 0 0;line-height:1.4}' +
    '.tmol-btn{display:block;width:100%;border:0;border-radius:12px;padding:13px;margin-top:12px;font:inherit;font-size:15px;font-weight:800;color:#fff;background:linear-gradient(135deg,#ff8f45,#ff6a1f 55%,#e8590c);cursor:pointer}' +
    '.tmol-btn[disabled]{opacity:.55;cursor:not-allowed}' +
    '.tmol-err{color:#b42318;font-size:12.5px;font-weight:600;margin-top:8px}' +
    '.tmol-otp{position:relative;display:block;margin:4px 0}' +
    '.tmol-otp input{position:absolute;inset:0;width:100%;height:100%;opacity:0;font-size:16px;border:0;color:transparent;background:transparent}' +
    '.tmol-cells{display:flex;gap:8px;justify-content:space-between;pointer-events:none}' +
    '.tmol-cells i{flex:1;max-width:52px;height:54px;border-radius:12px;border:1.5px solid #e6d5c5;display:grid;place-items:center;font-style:normal;font-size:23px;font-weight:800;color:#2b2622}' +
    '.tmol-cells i.f{border-color:#ff7a2f}.tmol-cells i.c{border-color:#ff7a2f;box-shadow:0 0 0 4px #ffe3cc}' +
    '.tmol-small{font-size:12.5px;color:#7a6e64;margin-top:8px;text-align:center}' +
    '.tmol-small button{border:0;background:none;color:#c94c0a;font:inherit;font-weight:800;text-decoration:underline;cursor:pointer;padding:0}';

  function lock() {
    strip = $('.tm-offerline');
    var st = document.createElement('style'); st.textContent = CSS; document.head.appendChild(st);
    document.body.classList.add('tmol-locked');
    if (strip) {
      keep = strip.innerHTML;
      strip.classList.add('tmol-on');
      strip.innerHTML = '<span class="tmol-row"><span class="tmol-ic" aria-hidden="true">🔒</span><span class="tmol-t"><span class="tmol-k">SECRET 20 ML OFFER</span>' +
        '<span class="tmol-b">20 ml in crazy price' + (S.pct ? ' · up to ' + S.pct + '% OFF' : '') + '</span></span></span><span class="tmol-go">🔓 Login to check</span>';
    }
    try { if (!sessionStorage.getItem('tmol_saw_' + H)) { sessionStorage.setItem('tmol_saw_' + H, '1'); ev('saw'); } } catch (e) { ev('saw'); }
    // tapping the strip, the blurred line or the blurred popup lines opens the login (and never the WhatsApp link)
    document.addEventListener('click', function (e) {
      if (!document.body.classList.contains('tmol-locked')) { return; }
      var t = e.target.closest && e.target.closest('.tm-offerline, [data-b="offermsg"], .tmph-pm-r1, .tmph-pm-r2, .tmph-pm-r3');
      if (!t) { return; }
      e.preventDefault(); e.stopPropagation(); if (e.stopImmediatePropagation) { e.stopImmediatePropagation(); }
      open();
    }, true);
  }
  function unlock(phone) {
    document.body.classList.remove('tmol-locked');
    if (strip) {
      strip.classList.remove('tmol-on'); strip.innerHTML = keep;
      var d = document.createElement('div'); d.className = 'tmol-done'; d.textContent = '✓ Offer unlocked for ' + phone;
      strip.parentNode.insertBefore(d, strip.nextSibling);
    }
  }

  // ---------------------------------------------------------------- the login sheet
  var bg = null, sh = null;
  function open() {
    ev('tap');
    if (!sh) {
      bg = document.createElement('div'); bg.className = 'tmol-bg';
      sh = document.createElement('div'); sh.className = 'tmol-sh'; sh.setAttribute('role', 'dialog'); sh.setAttribute('aria-modal', 'true'); sh.setAttribute('aria-label', 'Unlock the offer');
      document.body.appendChild(bg); document.body.appendChild(sh);
      bg.addEventListener('click', close);
    }
    phoneStep();
    requestAnimationFrame(function () { bg.classList.add('on'); sh.classList.add('on'); });
  }
  function close() { if (!sh) { return; } bg.classList.remove('on'); sh.classList.remove('on'); clearInterval(timer); }
  function head(t, p) { return '<div class="tmol-grab"></div><button type="button" class="tmol-x" data-x aria-label="Close">×</button><h3>' + t + '</h3><p>' + p + '</p>'; }
  function phoneStep(err) {
    var last = ''; try { last = localStorage.getItem('tm_ac_phone') || ''; } catch (e) { last = ''; }
    sh.innerHTML = head('🔓 Unlock today\'s offer price', 'Log in with your mobile number. It takes 10 seconds.') +
      '<label class="tmol-in"><span>+91</span><input id="tmolPh" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" placeholder="10 digit mobile number" value="' + esc(sentTo || last) + '" aria-label="Mobile number"></label>' +
      '<div class="tmol-cons"><span aria-hidden="true">✅</span><span>' + esc(S.consent) + '</span></div>' +
      '<button type="button" class="tmol-btn" id="tmolGo">Get OTP</button>' + (err ? '<div class="tmol-err" role="alert">' + esc(err) + '</div>' : '');
    var ph = $('#tmolPh', sh), go = $('#tmolGo', sh);
    var tidy = function () { var d = ph.value.replace(/\D/g, ''); if (d.length > 10) { ph.value = d.slice(-10); } go.disabled = !/^[6-9]\d{9}$/.test(ph.value.replace(/\D/g, '').slice(-10)); };
    ph.addEventListener('input', tidy); tidy();
    ph.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !go.disabled) { go.click(); } });
    go.addEventListener('click', function () { send(ph.value.replace(/\D/g, '').slice(-10)); });
    setTimeout(function () { try { ph.focus({ preventScroll: true }); } catch (e) { ph.focus(); } }, 260);
  }
  function send(n) {
    if (busy) { return; } busy = true;
    var go = $('#tmolGo', sh); if (go) { go.disabled = true; go.textContent = 'Sending…'; }
    post('/tm-offer/otp', { phone: n, h: H }).then(function (r) {
      busy = false;
      if (!r.ok) { phoneStep(r.error || 'Could not send the OTP. Please try again.'); return; }
      sentTo = n; until = Date.now() + (r.wait || 30) * 1000; codeStep();
    }, function () { busy = false; phoneStep('Network problem. Please try again.'); });
  }
  function codeStep(err) {
    sh.innerHTML = head('Enter the OTP', 'Sent to <b style="color:#2b2622">+91 ' + esc(sentTo) + '</b> · <span class="tmol-small"><button type="button" data-chg>Change</button></span>') +
      '<label class="tmol-otp"><input id="tmolCode" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" aria-label="6-digit OTP code"><span class="tmol-cells" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span></label>' +
      '<div class="tmol-small" id="tmolR"></div>' + (err ? '<div class="tmol-err" role="alert" style="text-align:center">' + esc(err) + '</div>' : '');
    var ci = $('#tmolCode', sh);
    var paint = function () {
      var cells = sh.querySelectorAll('.tmol-cells i'), v = ci.value, at = Math.min(v.length, 5);
      for (var j = 0; j < 6; j++) { cells[j].textContent = v.charAt(j); cells[j].className = (v.charAt(j) ? 'f' : '') + (document.activeElement === ci && j === at ? ' c' : ''); }
    };
    ci.addEventListener('input', function () { ci.value = ci.value.replace(/\D/g, '').slice(0, 6); paint(); if (ci.value.length === 6) { verify(ci.value); } });
    ci.addEventListener('focus', paint); ci.addEventListener('blur', paint);
    setTimeout(function () { try { ci.focus({ preventScroll: true }); } catch (e) { ci.focus(); } paint(); }, 60);
    tick();
    if ('OTPCredential' in window && window.AbortController) {      // Android fills the code from the SMS
      try { navigator.credentials.get({ otp: { transport: ['sms'] } }).then(function (c) { if (c && c.code && !ci.value) { ci.value = c.code; ci.dispatchEvent(new Event('input')); } }).catch(function () { /* typed by hand */ }); } catch (e) { /* ignore */ }
    }
  }
  function tick() {
    clearInterval(timer);
    var f = function () {
      var r = $('#tmolR', sh); if (!r) { clearInterval(timer); return; }
      var left = Math.max(0, Math.ceil((until - Date.now()) / 1000));
      if (left > 0) { r.textContent = 'Resend OTP in ' + left + 's'; } else { clearInterval(timer); r.innerHTML = '<button type="button" data-resend>Resend OTP</button>'; }
    };
    f(); timer = setInterval(f, 1000);
  }
  function verify(code) {
    if (busy) { return; } busy = true;
    post('/tm-offer/verify', { phone: sentTo, code: code, h: H }).then(function (r) {
      busy = false;
      if (!r.ok) { codeStep(r.error || 'Wrong OTP. Please try again.'); return; }
      try { localStorage.setItem('tm_ac_phone', sentTo); } catch (e) { /* private mode */ }
      close(); unlock(r.phone || sentTo);
    }, function () { busy = false; codeStep('Network problem. Please try again.'); });
  }
  document.addEventListener('click', function (e) {
    if (!sh || !e.target.closest || !sh.contains(e.target)) { return; }
    if (e.target.closest('[data-x]')) { close(); }
    else if (e.target.closest('[data-chg]')) { phoneStep(); }
    else if (e.target.closest('[data-resend]')) { send(sentTo); }
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });

  fetch('/tm-offer/state?h=' + encodeURIComponent(H), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
    .then(function (r) { return r.json(); })
    .then(function (s) { S = s; if (s && s.lock) { lock(); } })
    .catch(function () { /* the offer simply stays as it is */ });
})();
