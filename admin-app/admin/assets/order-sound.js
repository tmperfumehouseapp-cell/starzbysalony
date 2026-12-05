/* New-order sound + voice while the admin is open (Settings > Order notifications).
 * The service worker (sw.js) tells every open admin page about a new order; shell.js loads this file and calls fire().
 * Choices are kept on this phone only (localStorage 'tm_order_sound'): which sound, voice on/off, voice language.
 * Several admin tabs open: only the first one rings (a short lock in localStorage).
 */
(function () {
  'use strict';
  var KEY = 'tm_order_sound';
  var SOUNDS = { cash: 'Cha-ching (default)', coins: 'Coins, 1 second' };
  var DEF = { on: true, sound: 'cash', voice: false, lang: 'gu', v: 2 };

  function prefs() {
    try {
      var p = JSON.parse(localStorage.getItem(KEY) || 'null');
      if (p && typeof p === 'object') {
        if (!p.v) { p.v = 2; if (p.sound === 'coins') { p.sound = 'cash'; } }      // the owner's cha-ching became the default (Nov 2026)
        p = Object.assign({}, DEF, p);
        if (p.sound !== 'none' && !SOUNDS[p.sound] && !(p.sound === 'custom' && p.custom)) { p.sound = 'cash'; }      // the old bell / ka-ching / ta-da sounds are gone
        return p;
      }
    } catch (e) { /* private mode */ }
    return Object.assign({}, DEF);
  }
  function save(p) { try { localStorage.setItem(KEY, JSON.stringify(p)); } catch (e) { /* private mode */ } }
  function url(name) { return '/admin/assets/sounds/order-' + name + '.mp3?v=2'; }

  function play(name) {
    var src = name === 'custom' ? prefs().custom : (SOUNDS[name] ? url(name) : '');      // 'custom' = the owner's own uploaded sound
    if (!src) { return Promise.resolve(); }
    var a = new Audio(src);
    return new Promise(function (done) {
      a.addEventListener('ended', done); a.addEventListener('error', done);
      var p = a.play(); if (p && p.catch) { p.catch(done); }
      setTimeout(done, 4000);
    });
  }

  function words(say, lang) {
    var t = Number(say && say.total || 0), city = String(say && say.city || '').trim(), pay = say && say.pay;
    if (lang === 'hi') { return 'नया ऑर्डर आया! ' + t + ' रुपये' + (city ? ', ' + city + ' से' : '') + '. ' + (pay === 'cod' ? 'कैश ऑन डिलीवरी.' : 'पेमेंट हो गया.'); }
    if (lang === 'en') { return 'New order! ' + t + ' rupees' + (city ? ', from ' + city : '') + '. ' + (pay === 'cod' ? 'Cash on delivery.' : 'Paid online.'); }
    return 'નવો ઓર્ડર આવ્યો! ' + t + ' રૂપિયા' + (city ? ', ' + city + 'થી' : '') + '. ' + (pay === 'cod' ? 'કેશ ઓન ડિલિવરી.' : 'પેમેન્ટ થઈ ગયું.');
  }
  /* the phone's own voice for that language; Gujarati falls back to Hindi, then English */
  function speak(say, lang) {
    if (!('speechSynthesis' in window)) { return; }
    var all = speechSynthesis.getVoices(), want = { gu: ['gu', 'hi', 'en'], hi: ['hi', 'en'], en: ['en'] }[lang] || ['en'], voice = null, use = 'en';
    for (var i = 0; i < want.length && !voice; i++) {
      var pick = all.filter(function (v) { return String(v.lang).toLowerCase().indexOf(want[i]) === 0; });
      if (want[i] === 'en') { pick.sort(function (a, b) { return (/en-us/i.test(b.lang) ? 1 : 0) - (/en-us/i.test(a.lang) ? 1 : 0); }); }   // English: the American voice first
      if (pick.length) { voice = pick[0]; use = want[i]; }
    }
    if (!voice && all.length) { use = lang === 'gu' && !all.some(function (v) { return /^gu/i.test(v.lang); }) ? 'hi' : lang; }
    var u = new SpeechSynthesisUtterance(words(say, use));
    u.lang = { gu: 'gu-IN', hi: 'hi-IN', en: 'en-US' }[use] || 'en-US';
    if (voice) { u.voice = voice; }
    u.rate = 0.95;
    speechSynthesis.cancel(); speechSynthesis.speak(u);
  }

  function ring(say, p) {
    p = p || prefs();
    return play(p.sound).then(function () { if (p.voice) { speak(say, p.lang); } });
  }

  /* called for every new order while an admin page is open */
  function fire(msg) {
    var p = prefs();
    if (!p.on) { return; }
    try {
      var k = 'tm_order_rang', last = JSON.parse(localStorage.getItem(k) || '{}');
      if (last.tag === msg.tag && Date.now() - last.at < 15000) { return; }      // another open tab already rang
      localStorage.setItem(k, JSON.stringify({ tag: msg.tag, at: Date.now() }));
    } catch (e) { /* ring anyway */ }
    ring(msg.say || {}, p);
  }

  if ('speechSynthesis' in window) { speechSynthesis.getVoices(); }      // the list loads late on some phones
  window.tmOrderSound = { SOUNDS: SOUNDS, prefs: prefs, save: save, play: play, speak: speak, ring: ring, fire: fire, url: url, words: words };
})();
