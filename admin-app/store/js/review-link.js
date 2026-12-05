/* The personal review link page (/r/CODE, sent on WhatsApp after delivery): "Hi Priya, rate your order".
   One card per perfume of the order: stars, review, photos. No OTP: the link belongs to that one order.
   Needs review-kit.js. */
(function () {
  'use strict';
  var K = window.TMRV;
  var root = document.getElementById('rvl');
  if (!K || !root) { return; }
  var code = (location.pathname.match(/^\/r\/([A-Za-z0-9]{8})$/) || [])[1] || '';
  var cards = [];

  function $(s) { return root.querySelector(s); }
  function err(t) { var e = $('.rvl-err'); e.textContent = t || ''; e.hidden = !t; if (t) { e.scrollIntoView({ block: 'center', behavior: 'smooth' }); } }

  function fail(t) { $('.rvl-body').innerHTML = '<p class="rvl-sub">' + K.esc(t) + '</p><a class="rvf-btn" href="/" style="text-align:center;text-decoration:none">Go to the shop</a>'; }

  if (!code) { fail('This review link is not valid.'); return; }

  K.call('/tm-review/link?c=' + encodeURIComponent(code)).then(function (d) {
    $('h1').textContent = (d.name ? 'Hi ' + d.name + ', ' : '') + 'rate your order';
    $('.rvl-sub').textContent = 'Order ' + d.order + ' · tap the stars for each perfume';
    if (!d.items.length) { fail('The perfumes of this order are not on the website any more. Please WhatsApp us your feedback.'); return; }
    var body = $('.rvl-body');
    body.innerHTML = '';
    d.items.forEach(function (it, i) {
      var el = document.createElement('section');
      el.className = 'rvl-item';
      el.setAttribute('aria-labelledby', 'rvl-t' + i);
      el.innerHTML = '<div class="rvl-head">' + (it.img ? '<img src="' + K.esc(it.img) + '" alt="" width="56" height="56" loading="lazy">' : '<span class="rvl-noimg" aria-hidden="true"></span>') +
        '<div><b id="rvl-t' + i + '">' + K.esc(it.title) + '</b><div data-stars></div></div></div>' +
        '<div class="rvl-more" hidden>' +
        '<label class="rvf-lab" for="rvl-b' + i + '">Your review</label><textarea class="rvf-in" id="rvl-b' + i + '" rows="3" maxlength="2000" placeholder="How is the smell? How long does it last?"></textarea>' +
        '<label class="rvf-lab" for="rvl-h' + i + '">Title <small>(optional)</small></label><input class="rvf-in" id="rvl-h' + i + '" maxlength="120">' +
        '<span class="rvf-lab">Photos <small>(optional, up to 3)</small></span><div data-pics></div></div>';
      body.appendChild(el);
      var more = el.querySelector('.rvl-more');
      var c = { id: it.id, el: el };
      c.stars = K.stars(el.querySelector('[data-stars]'), it.mine ? it.mine.rating : 0, function () { more.hidden = false; });
      c.pics = K.photos(el.querySelector('[data-pics]'), 3, err);
      if (it.mine) { more.hidden = false; el.querySelector('textarea').value = it.mine.body || ''; el.querySelector('input').value = it.mine.title || ''; }
      cards.push(c);
    });
    var send = document.createElement('div');
    send.innerHTML = '<button class="rvf-btn" type="button" style="width:100%">Submit my reviews</button><p class="rvl-badge">✓ Your reviews get the Verified buyer badge</p>';
    body.appendChild(send);
    send.querySelector('button').addEventListener('click', submit);
  }, function (e) { fail(e.message); });

  function submit() {
    err('');
    var list = [], photos = 0, low = false;
    for (var i = 0; i < cards.length; i++) {
      var c = cards[i], r = c.stars.get();
      if (!r) { continue; }
      var body = c.el.querySelector('textarea').value.trim();
      if (body.length < 3) { err('Please write a few words for each perfume you rated.'); c.el.querySelector('textarea').focus(); return; }
      photos += c.pics.count();
      if (r <= 2) { low = true; }
      list.push({ product_id: c.id, rating: r, body: body, title: c.el.querySelector('input').value, photos: c.pics.get() });
    }
    if (!list.length) { err('Please tap the stars for at least one perfume.'); return; }
    if (photos > 6) { err('Up to 6 photos at once, please. Remove a few photos.'); return; }
    var b = this; b.disabled = true; b.textContent = 'Sending…';
    K.call('/tm-review/link', { code: code, reviews: list }).then(function () {
      $('h1').textContent = 'Thank you!';
      $('.rvl-sub').textContent = '';
      $('.rvl-body').innerHTML = '<div class="rvf-done"><div class="rvf-tick" aria-hidden="true">' + (low ? '🙏' : '✓') + '</div><p>' +
        (low ? 'We are sorry something was not right. Our team will call you soon to make it right.' : 'Your review helps other perfume lovers choose. Thank you for your time!') +
        '</p><a class="rvf-btn" href="/collections/all" style="text-decoration:none">Shop more perfumes</a></div>';
      window.scrollTo(0, 0);
    }, function (e) { b.disabled = false; b.textContent = 'Submit my reviews'; err(e.message); });
  }
})();
