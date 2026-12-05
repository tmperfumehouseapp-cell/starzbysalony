/* TM Perfume House: "Perfume Memory Match", our own small game (no libraries). It loads only when someone taps Play.
   window.TMGame.open({
     mode: 'shop'  -> pairs are two pictures of the same perfume, 60 seconds; at the end: "Shop these perfumes"
           'learn' -> pairs are our perfume (picture + name) and the original it is inspired by; no time limit (team training)
     items: [{id, title, url, img, original}]   (6 are picked at random)
     onDone: function (result) {}               (learn mode: {seconds, moves})
   })
   Everything runs on the visitor's phone: no server work while playing. */
(function () {
  'use strict';
  if (window.TMGame) { return; }
  var CSS = [
    '.tmmg{position:fixed;inset:0;z-index:2147483000;background:rgba(20,14,10,.72);display:flex;align-items:center;justify-content:center;padding:12px;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;-webkit-tap-highlight-color:transparent}',
    '.tmmg *{box-sizing:border-box}',
    '.tmmg-box{position:relative;width:100%;max-width:460px;max-height:100%;overflow:auto;background:linear-gradient(180deg,#fff8f1,#ffffff 40%);border-radius:22px;box-shadow:0 30px 80px rgba(0,0,0,.45);padding:16px 14px 14px;color:#2b2622;animation:tmmgIn .3s cubic-bezier(.2,1.2,.4,1)}',
    '@keyframes tmmgIn{from{transform:scale(.9);opacity:0}to{transform:none;opacity:1}}',
    '.tmmg-x{position:absolute;top:10px;right:10px;width:34px;height:34px;border-radius:50%;border:0;background:#f1e9e1;font-size:20px;line-height:1;cursor:pointer;color:#2b2622}',
    '.tmmg h2{margin:2px 40px 2px 4px;font-size:19px;font-weight:800}',
    '.tmmg-sub{margin:0 4px 10px;color:#6b625a;font-size:13px}',
    '.tmmg-bar{display:flex;gap:8px;margin:0 2px 10px}',
    '.tmmg-pill{flex:1;background:#fff;border:1px solid #efe4da;border-radius:12px;padding:6px 8px;text-align:center;font-size:11px;color:#6b625a}',
    '.tmmg-pill b{display:block;font-size:17px;color:#2b2622;font-variant-numeric:tabular-nums}',
    '.tmmg-time{height:5px;border-radius:5px;background:#f1e9e1;margin:0 2px 12px;overflow:hidden}.tmmg-time i{display:block;height:100%;background:linear-gradient(90deg,#16a34a,#e0a400,#e8590c);transition:width 1s linear}',
    '.tmmg-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px;perspective:900px}',
    '.tmmg-c{position:relative;aspect-ratio:3/4;border:0;padding:0;background:none;cursor:pointer;transform-style:preserve-3d;transition:transform .45s cubic-bezier(.2,.8,.2,1)}',
    '.tmmg-c.up,.tmmg-c.ok{transform:rotateY(180deg)}',
    '.tmmg-f{position:absolute;inset:0;border-radius:12px;backface-visibility:hidden;-webkit-backface-visibility:hidden;overflow:hidden;display:flex;align-items:center;justify-content:center}',
    '.tmmg-back{background:radial-gradient(circle at 30% 20%,#ff9a4d,#c94c0a 70%);color:#fff;font-weight:900;font-size:18px;letter-spacing:.5px;box-shadow:inset 0 0 0 3px rgba(255,255,255,.35)}',
    '.tmmg-back span{border:2px solid rgba(255,255,255,.85);border-radius:8px;padding:4px 6px;line-height:1;font-size:13px;text-align:center}',
    '.tmmg-front{transform:rotateY(180deg);background:#fff;border:2px solid #f0e2d5;flex-direction:column;padding:4px}',
    '.tmmg-front img{width:100%;height:100%;object-fit:cover;border-radius:8px;display:block}',
    '.tmmg-front.has-name img{height:72%}',
    '.tmmg-front small{display:block;font-size:9.5px;line-height:1.15;font-weight:700;text-align:center;margin-top:3px;max-height:2.3em;overflow:hidden}',
    '.tmmg-front.txt{background:linear-gradient(160deg,#2b2622,#4a3a2e);color:#fff;border-color:#2b2622;padding:6px;text-align:center;font-size:11px;font-weight:700;line-height:1.2}',
    '.tmmg-front.txt em{display:block;font-style:normal;font-size:9px;opacity:.7;margin-bottom:3px;letter-spacing:.06em;text-transform:uppercase}',
    '.tmmg-c.ok .tmmg-front{border-color:#16a34a;box-shadow:0 0 0 3px rgba(22,163,74,.25)}',
    '.tmmg-c.no .tmmg-front{animation:tmmgNo .35s}',
    '@keyframes tmmgNo{25%{transform:rotateY(180deg) translateX(-4px)}75%{transform:rotateY(180deg) translateX(4px)}}',
    '.tmmg-end{text-align:center;padding:6px 4px 2px}',
    '.tmmg-end .big{font-size:44px;line-height:1;margin:4px 0}',
    '.tmmg-end h3{margin:4px 0 2px;font-size:20px}',
    '.tmmg-end p{margin:0 0 10px;color:#6b625a;font-size:13.5px}',
    '.tmmg-btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;border:0;border-radius:12px;padding:12px 18px;font:inherit;font-weight:800;font-size:15px;cursor:pointer;text-decoration:none}',
    '.tmmg-btn.p{background:#c94c0a;color:#fff}.tmmg-btn.s{background:#f1e9e1;color:#2b2622}',
    '.tmmg-acts{display:flex;gap:8px;justify-content:center;flex-wrap:wrap;margin:6px 0 10px}',
    '.tmmg-shop{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;margin-top:6px;text-align:left}',
    '.tmmg-shop a{display:block;color:#2b2622;text-decoration:none;font-size:11.5px;font-weight:600;line-height:1.25;background:#fff;border:1px solid #efe4da;border-radius:10px;padding:5px}',
    '.tmmg-shop img{width:100%;aspect-ratio:1;object-fit:cover;border-radius:7px;display:block;margin-bottom:4px}',
    '.tmmg-shop span{display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}',
    '.tmmg-learn{text-align:left;margin:8px 0 4px;display:grid;gap:6px}',
    '.tmmg-learn div{display:flex;gap:8px;align-items:center;background:#fff;border:1px solid #efe4da;border-radius:10px;padding:5px 8px;font-size:12.5px}',
    '.tmmg-learn img{width:34px;height:34px;border-radius:6px;object-fit:cover;flex:none}',
    '.tmmg-learn b{font-weight:700}.tmmg-learn span{color:#6b625a}',
    '.tmmg-conf{position:fixed;inset:0;pointer-events:none;z-index:2147483001;overflow:hidden}',
    '.tmmg-conf i{position:absolute;top:-12px;width:8px;height:12px;border-radius:2px;animation:tmmgF linear forwards}',
    '@keyframes tmmgF{to{transform:translateY(105vh) rotate(720deg)}}',
    '@media (prefers-reduced-motion:reduce){.tmmg-box,.tmmg-c,.tmmg-conf i{animation:none!important;transition:none!important}}'
  ].join('');

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function shuffle(a) { for (var i = a.length - 1; i > 0; i--) { var j = Math.floor(Math.random() * (i + 1)), t = a[i]; a[i] = a[j]; a[j] = t; } return a; }
  function mmss(s) { return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2); }
  function store(k, v) { try { if (v === undefined) { return localStorage.getItem(k); } localStorage.setItem(k, v); } catch (e) { /* private mode */ } return null; }

  function confetti() {
    var c = document.createElement('div'); c.className = 'tmmg-conf'; c.setAttribute('aria-hidden', 'true');
    var col = ['#c94c0a', '#f5b301', '#16a34a', '#3b82f6', '#ff5d8f'];
    for (var i = 0; i < 50; i++) { var p = document.createElement('i'); p.style.left = Math.random() * 100 + '%'; p.style.background = col[i % 5]; p.style.animationDuration = (1.4 + Math.random() * 1.6) + 's'; p.style.animationDelay = Math.random() * .4 + 's'; c.appendChild(p); }
    document.body.appendChild(c); setTimeout(function () { c.remove(); }, 3600);
  }

  function open(opt) {
    if (!document.getElementById('tmmg-css')) { var st = document.createElement('style'); st.id = 'tmmg-css'; st.textContent = CSS; document.head.appendChild(st); }
    if (document.querySelector('.tmmg')) { return null; }          // already open: never two games on top of each other
    var learn = opt.mode === 'learn', LIMIT = learn ? 0 : 60, PAIRS = 6;
    var pool = (opt.items || []).filter(function (p) { return p.img && (!learn || p.original); });
    var wrap = document.createElement('div'); wrap.className = 'tmmg'; wrap.setAttribute('role', 'dialog'); wrap.setAttribute('aria-modal', 'true'); wrap.setAttribute('aria-label', 'Perfume memory game');
    wrap.innerHTML = '<div class="tmmg-box"><button type="button" class="tmmg-x" aria-label="Close">×</button><div class="tmmg-in"></div></div>';
    document.body.appendChild(wrap);
    var prevOverflow = document.body.style.overflow; document.body.style.overflow = 'hidden';
    var box = wrap.querySelector('.tmmg-in'), timer = null;
    function close() { clearInterval(timer); wrap.remove(); document.body.style.overflow = prevOverflow; document.removeEventListener('keydown', key); }
    function key(e) { if (e.key === 'Escape') { close(); } }
    document.addEventListener('keydown', key);
    // the × button closes by itself (some store scripts catch taps on the page first); a tap outside the box closes too
    wrap.querySelector('.tmmg-x').addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); close(); });
    wrap.addEventListener('click', function (e) { if (e.target === wrap) { close(); } });

    if (pool.length < PAIRS) { box.innerHTML = '<h2>Perfume Memory Match</h2><p class="tmmg-sub">The game is not ready yet. Please try again later.</p>'; return; }

    function start() {
      clearInterval(timer);
      var picked = shuffle(pool.slice()).slice(0, PAIRS), cards = [];
      picked.forEach(function (p, i) {
        cards.push({ pair: i, html: '<div class="tmmg-f tmmg-front' + (learn ? ' has-name' : '') + '"><img src="' + esc(p.img) + '" alt="" draggable="false">' + (learn ? '<small>' + esc(p.title.replace(/\s*-?\s*inspired perfume\s*$/i, '')) + '</small>' : '') + '</div>', label: p.title });
        cards.push(learn
          ? { pair: i, html: '<div class="tmmg-f tmmg-front txt"><span><em>Inspired by</em>' + esc(p.original.replace(/^original\s+/i, '')) + '</span></div>', label: 'Inspired by ' + p.original }
          : { pair: i, html: '<div class="tmmg-f tmmg-front"><img src="' + esc(p.img) + '" alt="" draggable="false"></div>', label: p.title });
      });
      shuffle(cards);
      box.innerHTML = '<h2>' + (learn ? '🎓 Perfume training' : '🎮 Perfume Memory Match') + '</h2>' +
        '<p class="tmmg-sub">' + (learn ? 'Match each perfume with the original it is inspired by.' : 'Find all 6 pairs of perfumes in 60 seconds!') + '</p>' +
        '<div class="tmmg-bar"><div class="tmmg-pill">Time<b id="tmmg-t">' + (LIMIT ? mmss(LIMIT) : '0:00') + '</b></div><div class="tmmg-pill">Pairs<b id="tmmg-p">0/' + PAIRS + '</b></div><div class="tmmg-pill">Moves<b id="tmmg-m">0</b></div><div class="tmmg-pill">Best<b>' + (store('tmmg_best_' + opt.mode) ? mmss(+store('tmmg_best_' + opt.mode)) : '–') + '</b></div></div>' +
        (LIMIT ? '<div class="tmmg-time"><i id="tmmg-tb" style="width:100%"></i></div>' : '') +
        '<div class="tmmg-grid">' + cards.map(function (c, n) {
          return '<button type="button" class="tmmg-c" data-n="' + n + '" aria-label="Card ' + (n + 1) + ', hidden"><div class="tmmg-f tmmg-back"><span>TM<br>PH</span></div>' + c.html + '</button>';
        }).join('') + '</div>';
      var open1 = null, lock = false, found = 0, moves = 0, sec = 0, started = false;
      function tick() {
        sec++;
        var left = LIMIT ? LIMIT - sec : sec;
        document.getElementById('tmmg-t').textContent = mmss(Math.max(0, left));
        if (LIMIT) { document.getElementById('tmmg-tb').style.width = Math.max(0, left / LIMIT * 100) + '%'; if (left <= 0) { clearInterval(timer); end(false); } }
      }
      box.querySelector('.tmmg-grid').addEventListener('click', function (e) {
        var b = e.target.closest('.tmmg-c'); if (!b || lock || b.classList.contains('up') || b.classList.contains('ok')) { return; }
        if (!started) { started = true; timer = setInterval(tick, 1000); }
        var c = cards[+b.getAttribute('data-n')];
        b.classList.add('up'); b.setAttribute('aria-label', c.label);
        if (!open1) { open1 = b; return; }
        moves++; document.getElementById('tmmg-m').textContent = moves;
        var a = open1, ca = cards[+a.getAttribute('data-n')]; open1 = null;
        if (ca.pair === c.pair) {
          a.classList.add('ok'); b.classList.add('ok'); found++;
          document.getElementById('tmmg-p').textContent = found + '/' + PAIRS;
          if (navigator.vibrate) { try { navigator.vibrate(30); } catch (x) { /* ignore */ } }
          if (found === PAIRS) { clearInterval(timer); setTimeout(function () { end(true); }, 500); }
        } else {
          lock = true; a.classList.add('no'); b.classList.add('no');
          setTimeout(function () { a.classList.remove('up', 'no'); b.classList.remove('up', 'no'); a.setAttribute('aria-label', 'Card, hidden'); b.setAttribute('aria-label', 'Card, hidden'); lock = false; }, 800);
        }
      });
      function end(won) {
        var used = sec, bestKey = 'tmmg_best_' + opt.mode, best = +store(bestKey) || 0, isBest = won && (!best || used < best);
        if (isBest) { store(bestKey, String(used)); }
        if (won) { confetti(); }
        var h = '<div class="tmmg-end"><div class="big">' + (won ? '🏆' : '⏰') + '</div><h3>' + (won ? 'You did it in ' + mmss(used) + '!' : 'Time is up!') + '</h3>' +
          '<p>' + (won ? moves + ' moves' + (isBest ? ' · <b>new best time!</b>' : (best ? ' · best ' + mmss(best) : '')) : 'You found ' + found + ' of ' + PAIRS + ' pairs. One more try?') + '</p>' +
          '<div class="tmmg-acts"><button type="button" class="tmmg-btn p" data-again>↻ Play again</button>' + (learn ? '' : '<button type="button" class="tmmg-btn s" data-close>Close</button>') + '</div>';
        if (learn) {
          h += '<p style="margin:4px 0 0;font-weight:700;color:#2b2622">Remember these:</p><div class="tmmg-learn">' + picked.map(function (p) {
            return '<div><img src="' + esc(p.img) + '" alt=""><span><b>' + esc(p.title.replace(/\s*-?\s*inspired perfume\s*$/i, '')) + '</b><br>inspired by ' + esc(p.original.replace(/^original\s+/i, '')) + '</span></div>';
          }).join('') + '</div>';
        } else {
          h += '<p style="margin:2px 0 0;font-weight:700;color:#2b2622">The perfumes in this game</p><div class="tmmg-shop">' + picked.map(function (p) {
            return '<a href="' + esc(p.url) + '"><img src="' + esc(p.img) + '" alt="" loading="lazy"><span>' + esc(p.title.replace(/\s*-?\s*inspired perfume\s*$/i, '')) + '</span></a>';
          }).join('') + '</div>';
        }
        box.innerHTML = h + '</div>';
        box.querySelector('[data-again]').addEventListener('click', start);
        var cl = box.querySelector('[data-close]'); if (cl) { cl.addEventListener('click', close); }
        if (won && opt.onDone) { try { opt.onDone({ seconds: used, moves: moves }); } catch (x) { /* ignore */ } }
        try { window.dataLayer = window.dataLayer || []; window.dataLayer.push({ event: 'memory_game', won: won, seconds: used, mode: opt.mode }); } catch (x) { /* ignore */ }
      }
    }
    start();
    return { close: close };
  }
  window.TMGame = { open: open };
})();
