/* Review kit: the small parts shared by "Write a review" (product page) and the personal review link page (/r/CODE).
   window.TMRV.call(path, body)   JSON to /tm-review/... or /tm-account/... (POST when body is given)
   window.TMRV.stars(el, value, onChange)   5 tappable stars (keyboard: arrows)
   window.TMRV.photos(el, max)    photo picker: shrinks each photo in the browser, .get() gives data: URLs
   window.TMRV.esc(text) */
(function () {
  'use strict';
  var WORDS = ['', 'Bad', 'Not good', 'OK', 'Very good', 'Loved it'];

  function esc(t) { return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }

  function call(path, body) {
    var opt = { credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (body) { opt.method = 'POST'; opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(body); }
    return fetch(path, opt).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: r.status === 413 ? 'The photos are too big. Please send fewer photos.' : 'Something went wrong. Please try again.' }; }).then(function (j) {
        if (!j.ok) { var e = new Error(j.error || 'Something went wrong.'); e.status = r.status; throw e; }
        return j.data;
      });
    }, function () { throw new Error('No internet connection. Please try again.'); });
  }

  function stars(el, value, onChange) {
    var cur = value || 0;
    el.className = 'rvk-stars';
    el.setAttribute('role', 'radiogroup');
    el.innerHTML = [1, 2, 3, 4, 5].map(function (n) {
      return '<button type="button" role="radio" data-n="' + n + '" aria-label="' + n + ' star' + (n > 1 ? 's' : '') + ' – ' + WORDS[n] + '">★</button>';
    }).join('') + '<span class="rvk-word" aria-hidden="true"></span>';
    var btns = el.querySelectorAll('button'), word = el.querySelector('.rvk-word');
    function paint() {
      btns.forEach(function (b, i) {
        b.classList.toggle('on', i < cur);
        b.setAttribute('aria-checked', i + 1 === cur ? 'true' : 'false');
        b.tabIndex = (cur ? i + 1 === cur : i === 0) ? 0 : -1;
      });
      word.textContent = cur ? WORDS[cur] : 'Tap to rate';
    }
    function set(n) { cur = n; paint(); if (onChange) { onChange(cur); } }
    btns.forEach(function (b) {
      b.addEventListener('click', function () { set(+b.getAttribute('data-n')); });
      b.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowRight' || e.key === 'ArrowUp') { e.preventDefault(); set(Math.min(5, cur + 1)); btns[cur - 1].focus(); }
        if (e.key === 'ArrowLeft' || e.key === 'ArrowDown') { e.preventDefault(); set(Math.max(1, cur - 1)); btns[cur - 1].focus(); }
      });
    });
    paint();
    return { get: function () { return cur; }, set: function (n) { cur = n; paint(); } };
  }

  /* A photo made small (longest side 1280 px, JPEG) so the upload is fast on mobile data. */
  function shrink(file) {
    return new Promise(function (ok, bad) {
      if (!/^image\//.test(file.type)) { bad(new Error('Please choose a photo.')); return; }
      var url = URL.createObjectURL(file), img = new Image();
      img.onload = function () {
        var max = 1280, w = img.naturalWidth, h = img.naturalHeight, k = Math.min(1, max / Math.max(w, h));
        var c = document.createElement('canvas'); c.width = Math.round(w * k); c.height = Math.round(h * k);
        var x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.drawImage(img, 0, 0, c.width, c.height);
        URL.revokeObjectURL(url);
        ok(c.toDataURL('image/jpeg', 0.82));
      };
      img.onerror = function () { URL.revokeObjectURL(url); bad(new Error('This photo could not be opened. Please choose another one.')); };
      img.src = url;
    });
  }

  function photos(el, max, onError) {
    var list = [], id = 'rvk-f' + Math.random().toString(36).slice(2, 8);
    el.className = 'rvk-photos';
    function paint() {
      el.innerHTML = list.map(function (d, i) {
        return '<span class="rvk-ph"><img src="' + d + '" alt="Your photo ' + (i + 1) + '"><button type="button" data-rm="' + i + '" aria-label="Remove photo ' + (i + 1) + '">✕</button></span>';
      }).join('') + (list.length < max ? '<label class="rvk-add" for="' + id + '"><span aria-hidden="true">+</span><small>Photo</small></label><input id="' + id + '" type="file" accept="image/*" multiple hidden>' : '');
      var inp = el.querySelector('input');
      if (inp) {
        inp.addEventListener('change', function () {
          var files = Array.prototype.slice.call(inp.files || [], 0, max - list.length);
          Promise.all(files.map(shrink)).then(function (out) { list = list.concat(out).slice(0, max); paint(); }, function (e) { if (onError) { onError(e.message); } paint(); });
        });
      }
      el.querySelectorAll('[data-rm]').forEach(function (b) { b.addEventListener('click', function () { list.splice(+b.getAttribute('data-rm'), 1); paint(); }); });
    }
    paint();
    return { get: function () { return list.slice(); }, count: function () { return list.length; } };
  }

  window.TMRV = { call: call, stars: stars, photos: photos, esc: esc, words: WORDS };
})();
