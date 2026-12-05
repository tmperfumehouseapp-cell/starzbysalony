/* TM Perfume House home page. The section scripts below are copied 1:1 from tmperfumehouse.com;
   this first part only fills in the live numbers from /store/api.php (one cached request). */
(function () {
  'use strict';
  var all = function (s) { return Array.prototype.slice.call(document.querySelectorAll(s)); };
  var esc = window.TM.esc;
  var setAll = function (sel, n) { if (n > 0) { all(sel).forEach(function (el) { el.textContent = n; }); } };
  var medals = ['🥇', '🥈', '🥉'];

  window.TM.json('/store/api.php?a=home').then(function (d) {
    setAll('[data-total]', d.total);
    setAll('[data-new90]', d.new90);
    setAll('[data-new-month]', d.newMonth);

    // total units sold (the counter animates when it comes into view; fix it if it already ran)
    if (d.units > 0) {
      window.TM_UNITS = d.units;
      var u = document.getElementById('tmphTotalNum');
      if (u && u.textContent !== '0') { u.textContent = d.units.toLocaleString('en-IN'); }
    }

    // Top 20 best sellers, same markup as the original
    var list = document.querySelector('[data-best]');
    if (list && d.best && d.best.length) {
      list.innerHTML = d.best.map(function (p, i) {
        return '<a class="tmph-top10-row ' + (i < 3 ? 'tmph-rank-' + (i + 1) : 'tmph-rank-other') + '" href="' + esc(p.url) + '">' +
          (i < 3 ? '<span class="tmph-top10-medal">' + medals[i] + '</span>' : '<span class="tmph-top10-rank-num">' + (i + 1) + '</span>') +
          '<div class="tmph-top10-thumb">' + (p.img ? '<img src="' + esc(p.img) + '" alt="' + esc(p.name) + '" loading="lazy">' : '') + '</div>' +
          '<div class="tmph-top10-info"><p class="tmph-top10-name">' + esc(p.name) + '</p><p class="tmph-top10-sold">' + p.sold + ' sold</p></div></a>';
      }).join('');
    }
  }, function () { /* keep the numbers already on the page */ });

  // footer menus: open on desktop, tap to open on phones (like the original)
  if (window.matchMedia('(min-width: 750px)').matches) { all('[data-desk-open]').forEach(function (d) { d.open = true; }); }
})();

/* ===== offer ===== */

(function(){
  var root = document.getElementById('tmrk-template--26649895534898__custom_liquid_M48nQh');
  if (!root || root.dataset.ready) return; root.dataset.ready = '1';
  var phone = root.dataset.phone, sale = root.dataset.sale;
  var MOBILE = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent);
  var REDUCED = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var conn = navigator.connection || {};
  var LITE = !!(conn.saveData || (navigator.deviceMemory && navigator.deviceMemory <= 2) || (navigator.hardwareConcurrency && navigator.hardwareConcurrency <= 2));
  var offers = root.querySelectorAll('.tmrk__o'), rk = root.querySelector('.tmrk__rk'), sub = root.querySelector('.tmrk__sub'),
      waBtn = root.querySelector('.tmrk__wa'), waLbl = root.querySelector('.tmrk__wa-l'), busy = false, visible = true, cur = null, timers = [];
  function later(f, ms){ timers.push(setTimeout(f, ms)); }
  var FONT = getComputedStyle(root).fontFamily || 'sans-serif';

  /* ---------- WhatsApp ---------- */
  /* e.g. "Hey TMPerfumehouse, I'd like to build my own 4 × 50ml perfume combo for ₹2350." */
  function msg(o){ return window.TM_OFFER_MSG ? window.TM_OFFER_MSG(o) : root.dataset.hello + ' I\'d like to build my own ' + o.count + ' × ' + o.size + 'ml perfume combo for ₹' + o.price + '.'; }
  function web(o){ return 'https://wa.me/' + phone + '?text=' + encodeURIComponent(msg(o)); }
  function openWA(o, auto){
    var url = web(o);
    if (!MOBILE) { if (!auto) window.open(url, '_blank', 'noopener'); return; }
    var gone = false; function mark(){ if (document.hidden) gone = true; }
    document.addEventListener('visibilitychange', mark);
    window.location.href = 'whatsapp://send?phone=' + phone + '&text=' + encodeURIComponent(msg(o));
    setTimeout(function(){ document.removeEventListener('visibilitychange', mark); if (!gone && !document.hidden) window.location.href = url; }, 1600);
  }
  waBtn.addEventListener('click', function(e){ e.preventDefault(); if (cur) openWA(cur, false); });

  /* ---------- canvas ---------- */
  var c = root.querySelector('.tmrk__fx'), x = c.getContext('2d'), dpr = LITE ? 1 : Math.min(2, window.devicePixelRatio || 1), ps = [], raf = 0, W = 0, H = 0;
  function size(){ var r = c.getBoundingClientRect(); W = r.width; H = r.height; c.width = W * dpr; c.height = H * dpr; x.setTransform(dpr, 0, 0, dpr, 0, 0); }
  size(); window.addEventListener('resize', size);
  function loop(){ x.clearRect(0, 0, W, H); for (var i = ps.length - 1; i >= 0; i--) if (ps[i](x) === false) ps.splice(i, 1); raf = (ps.length && visible) ? requestAnimationFrame(loop) : 0; }
  function add(f){ ps.push(f); if (!raf && visible) raf = requestAnimationFrame(loop); }
  function textPts(str, cx, cy, px){
    var w = Math.round(W), h = Math.round(H), o = document.createElement('canvas'); o.width = w; o.height = h;
    var q = o.getContext('2d'); q.font = px + 'px ' + FONT; q.textAlign = 'center'; q.textBaseline = 'middle'; q.fillText(str, cx, cy);
    var d = q.getImageData(0, 0, w, h).data, p = [], step = LITE ? 4 : 3;
    for (var y = 0; y < h; y += step) for (var X = 0; X < w; X += step) if (d[(y * w + X) * 4 + 3] > 128) p.push([X, y]);
    var max = LITE ? 260 : 520; if (p.length > max) { var s = p.length / max, r = []; for (var i = 0; i < max; i++) r.push(p[Math.floor(i * s)]); p = r; }
    return p;
  }

  /* ---------- launch ---------- */
  function launch(btn, demo){
    if (busy) return; busy = true; timers.forEach(clearTimeout); timers = []; ps.length = 0;
    cur = { size: btn.dataset.size, count: btn.dataset.count, price: btn.dataset.price };
    root.classList.remove('is-show', 'is-wa'); root.classList.add('is-busy');
    sub.querySelector('.tmrk__pk').textContent = cur.count + ' × ' + cur.size + 'ml perfumes';
    waBtn.href = web(cur); waLbl.textContent = 'Claim ₹' + cur.price + ' on WhatsApp';
    offers.forEach(function(o){ o.classList.toggle('is-gone', o === btn); });

    var Rc = c.getBoundingClientRect(), pr = btn.querySelector('.tmrk__pad').getBoundingClientRect();
    var sx = pr.left - Rc.left + pr.width / 2, sy = pr.top - Rc.top + pr.height / 2, ex = W / 2, ey = W >= 750 ? 220 : 200;
    var cx1 = sx + (ex - sx) * .2, cy1 = (sy + ey) / 2;
    if (REDUCED) { burst(ex, ey, demo); return; }
    var t0 = performance.now(), D = demo ? 1250 : 750; rk.style.opacity = 1;
    (function fly(t){
      var u = Math.min(1, (t - t0) / D), e = u * u * (3 - 2 * u), a = 1 - e;
      var px = a * a * sx + 2 * a * e * cx1 + e * e * ex, py = a * a * sy + 2 * a * e * cy1 + e * e * ey;
      var dx = 2 * a * (cx1 - sx) + 2 * e * (ex - cx1), dy = 2 * a * (cy1 - sy) + 2 * e * (ey - cy1);
      rk.style.transform = 'translate(' + px + 'px,' + py + 'px) rotate(' + (Math.atan2(dy, dx) * 57.3 + 90) + 'deg)';
      for (var k = 0; k < (LITE ? 1 : 2); k++) (function(){ var tx = px - dx * .02 + (Math.random() - .5) * 5, ty = py - dy * .02 + 18, vy = .6 + Math.random(), l = 0;
        add(function(x){ l++; ty += vy; if (l > 30) return false; x.globalAlpha = 1 - l / 30; x.fillStyle = l < 8 ? '#FFD25E' : '#E8742F'; x.beginPath(); x.arc(tx, ty, 2.4 * (1 - l / 30) + .5, 0, 7); x.fill(); x.globalAlpha = 1; });
      })();
      if (u < 1) { requestAnimationFrame(fly); return; }
      rk.style.opacity = 0; burst(ex, ey, demo);
    })(t0);
  }

  function burst(cx, cy, demo){
    var COL = ['#E8742F', '#C2561F', '#F6B640', '#C9971F', '#4A140C'];
    /* flash ring */
    if (!REDUCED) { var f = 0; add(function(x){ f++; if (f > 22) return false; x.globalAlpha = (1 - f / 22) * .6; x.strokeStyle = '#F6B640'; x.lineWidth = 3; x.beginPath(); x.arc(cx, cy, f * 7, 0, 7); x.stroke(); x.globalAlpha = 1; }); }
    var size = W >= 750 ? 84 : Math.min(64, W / 5.2), pts = textPts('₹' + cur.price, cx, cy, size);
    pts.forEach(function(p, j){
      var a = Math.random() * 6.283, sp = 2 + Math.random() * 7, px = cx, py = cy, vx = Math.cos(a) * sp, vy = Math.sin(a) * sp, l = 0, D1 = REDUCED ? 0 : (demo ? 28 : 16), D2 = REDUCED ? 1 : (demo ? 46 : 26), sx = cx, sy = cy, col = COL[j % 5];
      add(function(x){ l++;
        if (l <= D1) { vx *= .93; vy *= .93; vy += .05; px += vx; py += vy; sx = px; sy = py; }
        else { var u = Math.min(1, (l - D1) / D2), e = 1 - Math.pow(1 - u, 3); px = sx + (p[0] - sx) * e; py = sy + (p[1] - sy) * e; }
        var tw = l > D1 + D2 ? .8 + Math.random() * .2 : 1;
        x.globalAlpha = tw; x.fillStyle = col; x.beginPath(); x.arc(px, py, LITE ? 1.8 : 1.6, 0, 7); x.fill(); x.globalAlpha = 1;
        if (busy === 'reset') return false;
      });
    });
    /* falling gold sparkle */
    if (!REDUCED) for (var i = 0; i < (LITE ? 20 : 50); i++) (function(){ var a = Math.random() * 6.283, s = 3 + Math.random() * 4, vx = Math.cos(a) * s, vy = Math.sin(a) * s, px = cx, py = cy, l = 0;
      add(function(x){ l++; vx *= .96; vy = vy * .96 + .08; px += vx; py += vy; if (l > 70) return false; x.globalAlpha = 1 - l / 70; x.fillStyle = l % 6 < 3 ? '#F6B640' : '#E8742F'; x.fillRect(px, py, 2, 2); x.globalAlpha = 1; });
    })();
    later(function(){ root.classList.add('is-show'); }, REDUCED ? 0 : (demo ? 1300 : 500));
    later(function(){ root.classList.add('is-wa'); busy = false; root.classList.remove('is-busy');
      offers.forEach(function(o){ o.classList.remove('is-gone'); });
      if (!demo) openWA(cur, true);
    }, REDUCED ? 200 : (demo ? 2300 : 850));
  }

  offers.forEach(function(o){ o.addEventListener('click', function(){ if (busy) return; launch(o, false); }); });

  /* one demo rocket when the banner first comes on screen (does not open WhatsApp) */
  var demoDone = false;
  function onView(v){ visible = v; root.classList.toggle('is-off', !v); if (v && ps.length && !raf) raf = requestAnimationFrame(loop);
    if (v && !demoDone) { demoDone = true; setTimeout(function(){ if (!busy) launch(root.querySelector('.tmrk__o--mid'), true); }, 700); } }
  if ('IntersectionObserver' in window) new IntersectionObserver(function(e){ onView(e[0].isIntersecting); }).observe(root); else onView(true);
})();

/* ===== reasons ===== */

(function(){
if(window.__tm12Init)return;
window.__tm12Init=true;

function boot(){
var scene=document.getElementById('scene');
if(!scene)return;

var T=12,C=[],cur=0;
var tags=[
"First in India. Nobody else has this range.",
"We listen, we launch. Every single week.",
"85–100% match. Obsessively close to the original.",
"Indian weather tested. Built to last all day.",
"Find your perfect scent in seconds.",
"Lakhs of happy noses. Numbers don't lie.",
"Used half the bottle? Still returnable.",
"Your collection, your sizes, your rules.",
"COD everywhere. No trust issues.",
"Why pay \u20B98,500 when \u20B9599 smells the same?",
"Don't take our word for it. Read theirs.",
"Call us. We actually answer."
];
for(var i=0;i<T;i++){
var el=document.getElementById('c'+i);
if(el)C.push(el);
}
if(!C.length)return;

var dotsEl=document.getElementById('dots');
if(dotsEl&&!dotsEl.children.length){
for(var i=0;i<T;i++){
var d=document.createElement('div');
d.className='pip'+(i>=8?' is-new':'');
d.setAttribute('data-i',i);
d.addEventListener('click',function(){goTo(parseInt(this.getAttribute('data-i'),10))});
dotsEl.appendChild(d);
}
}

var mqDesktop=window.matchMedia('(min-width:769px)');
function isDesktop(){return mqDesktop.matches}

var GROUP=3,GROUPS=Math.ceil(T/GROUP),g=0;
var SET_GAP=356,SET_DROP=18,SET_TILT=3,OFFSCREEN=1500,STAGGER=90;
var DESK_DELAY=5000,MOB_DELAY=5000;

var dirDesk=1,dirMob=1;

function splitLayout(animate){
var mid=(GROUP-1)/2;
C.forEach(function(c,i){
c.className=c.className.replace(/\bpos-\S+/g,'').trim();
var grp=Math.floor(i/GROUP),idx=i%GROUP,dist=idx-mid;
var base=dist*SET_GAP;
var inView=grp===g;
var out=grp<g?-OFFSCREEN:OFFSCREEN;
var x=inView?base:base+out;
var y=Math.abs(dist)*SET_DROP;
var rot=dist*SET_TILT;
var sc=inView?1:0.84;
var order=dirDesk>0?idx:(GROUP-1-idx);
c.style.transitionDelay=animate?((inView?order*STAGGER:(GROUP-1-order)*(STAGGER/2))+'ms'):'0ms';
c.style.transform='translate('+x+'px,'+y+'px) rotate('+rot+'deg) scale('+sc+')';
c.style.opacity=inView?1:0;
c.style.zIndex=inView?(10-Math.abs(dist)):1;
c.style.pointerEvents=inView?'auto':'none';
});
}
function fanLayout(){
C.forEach(function(c,i){
c.style.transform='';c.style.opacity='';c.style.zIndex='';
c.style.pointerEvents='';c.style.transitionDelay='';
c.className=c.className.replace(/\bpos-\S+/g,'').trim();
var off=i-cur;
if(off===0)c.classList.add('pos-center');
else if(off===-1)c.classList.add('pos-left');
else if(off===1)c.classList.add('pos-right');
else if(off===-2)c.classList.add('pos-far-left');
else if(off===2)c.classList.add('pos-far-right');
else if(off<-2)c.classList.add('pos-gone-left');
else c.classList.add('pos-gone-right');
});
}
function setTxt(id,val){
var el=document.getElementById(id);
if(el)el.textContent=val;
}
function update(animate){
var desk=isDesktop();
if(desk)splitLayout(animate!==false);else fanLayout();
var pips=document.querySelectorAll('.tm-12reasons .pip');
for(var i=0;i<pips.length;i++){
pips[i].classList.toggle('active',desk?(Math.floor(i/GROUP)===g):(i===cur));
}
setTxt('tagline',desk?'':tags[cur]);
setTxt('counter',desk?'':((cur+1<10?'0':'')+(cur+1)+' / '+T));
setTxt('setLabel',desk?('Reasons '+(g*GROUP+1)+' – '+(g*GROUP+GROUP)):'');
}

function go(d){
if(isDesktop()){
var n=g+d;
if(n<0){n=1;dirDesk=1;}
else if(n>GROUPS-1){n=GROUPS-2;dirDesk=-1;}
else{dirDesk=d>0?1:-1;}
g=n;
}else{
var m=cur+d;
if(m<0){m=1;dirMob=1;}
else if(m>T-1){m=T-2;dirMob=-1;}
else{dirMob=d>0?1:-1;}
cur=m;
}
update();
resetClock();
}
function goTo(i){
if(isDesktop()){g=Math.floor(i/GROUP);}
else{cur=i;}
update();
resetClock();
}
function tick(){
if(isDesktop()){
if(g>=GROUPS-1)dirDesk=-1;
else if(g<=0)dirDesk=1;
g+=dirDesk;
}else{
if(cur>=T-1)dirMob=-1;
else if(cur<=0)dirMob=1;
cur+=dirMob;
}
update();
}

update(false);
if(mqDesktop.addEventListener)mqDesktop.addEventListener('change',function(){update(false)});
else if(mqDesktop.addListener)mqDesktop.addListener(function(){update(false)});

var nl=document.getElementById('navLeft'),nr=document.getElementById('navRight');
if(nl)nl.addEventListener('click',function(){go(-1)});
if(nr)nr.addEventListener('click',function(){go(1)});

/* ---------- autoplay driven by rAF, not setInterval ---------- */
var visible=true,hovering=false,last=0,raf=null;

function resetClock(){last=performance.now()}

function frame(now){
raf=requestAnimationFrame(frame);
if(!visible||hovering||document.hidden){last=now;return;}
var wait=isDesktop()?DESK_DELAY:MOB_DELAY;
if(now-last>=wait){last=now;tick();}
}
function startLoop(){
if(raf)return;
last=performance.now();
raf=requestAnimationFrame(frame);
}
startLoop();

/* only run while the section is actually on screen */
if('IntersectionObserver' in window){
var io=new IntersectionObserver(function(entries){
visible=entries[0].isIntersecting;
if(visible)resetClock();
},{threshold:0.15});
io.observe(scene);
}

document.addEventListener('visibilitychange',function(){
if(!document.hidden)resetClock();
});
window.addEventListener('pageshow',function(){resetClock();startLoop();});

C.forEach(function(c,i){
c.addEventListener('click',function(){if(!isDesktop()&&i!==cur)goTo(i)});
c.addEventListener('mouseenter',function(){hovering=true});
c.addEventListener('mouseleave',function(){hovering=false;resetClock()});
});

var sx=0,mv=false,area=document.getElementById('area');
if(area){
area.addEventListener('touchstart',function(e){sx=e.touches[0].clientX;mv=true},{passive:true});
area.addEventListener('touchmove',function(e){if(!mv)return;if(Math.abs(e.touches[0].clientX-sx)>35){go(e.touches[0].clientX-sx<0?1:-1);mv=false}},{passive:true});
area.addEventListener('touchend',function(){mv=false});
}
}

if(document.readyState==='loading'){
document.addEventListener('DOMContentLoaded',boot);
}else{
boot();
}
document.addEventListener('shopify:section:load',function(){window.__tm12Init=false;boot()});
})();

/* ===== sold ===== */

(function(){
  var UNITS_SOLD = 56534;
  var el = document.getElementById('tmphTotalNum');
  var observer = new IntersectionObserver(function(entries){
    entries.forEach(function(entry){
      if (entry.isIntersecting) {
        el.textContent = '0';
        animateCount(el, window.TM_UNITS || UNITS_SOLD, 1200);
      }
    });
  }, { threshold: 0.4 });
  observer.observe(el);
  function animateCount(node, target, duration){
    var startTime = null;
    function step(timestamp){
      if (!startTime) startTime = timestamp;
      var progress = Math.min((timestamp - startTime) / duration, 1);
      var value = Math.floor(progress * target);
      node.textContent = value.toLocaleString('en-IN');
      if (progress < 1) requestAnimationFrame(step);
      else node.textContent = target.toLocaleString('en-IN');
    }
    requestAnimationFrame(step);
  }

  var WEEK_HEIGHTS = [45, 55, 50, 70];
  var bars = document.querySelectorAll('#tmphTrendBars .tmph-trend-bar:not(.tmph-trend-now)');
  bars.forEach(function(bar, i){
    if (WEEK_HEIGHTS[i] !== undefined) {
      bar.style.height = WEEK_HEIGHTS[i] + '%';
    }
  });
})();

/* ===== promo ===== */

(function(){
  var ov=document.getElementById('hd-ov'),ob=document.getElementById('hd-open'),cb=document.getElementById('hd-close');
  function sh(o){ov.classList.toggle('is-open',o);document.documentElement.style.overflow=o?'hidden':'';if(o)cb.focus();}
  if(ob)ob.addEventListener('click',function(){sh(true)});
  if(cb)cb.addEventListener('click',function(){sh(false)});
  if(ov)ov.addEventListener('click',function(e){if(e.target===ov)sh(false)});
  document.addEventListener('keydown',function(e){if(e.key==='Escape'&&ov.classList.contains('is-open'))sh(false)});
  /* desktop (>=750px): all promise sections stay open; mobile: normal one-at-a-time dropdowns */
  var mq=window.matchMedia('(min-width:750px)'),accs=[].slice.call(document.querySelectorAll('.hd-acc'));
  accs.forEach(function(a){a.setAttribute('data-n',a.getAttribute('name')||'');
    a.firstElementChild.addEventListener('click',function(e){if(mq.matches)e.preventDefault();});});
  function lay(){accs.forEach(function(a){
    if(mq.matches){a.removeAttribute('name');a.open=true;}
    else{a.setAttribute('name',a.getAttribute('data-n'));a.open=false;}
  });}
  if(mq.addEventListener)mq.addEventListener('change',lay);else if(mq.addListener)mq.addListener(lay);
  lay();
})();

/* ===== pill ===== */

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
    