/*
 * TM cart drawer: your own slide cart. One script, two uses:
 *   TMCart.init(settings)                       on the website: draws the drawer, opens it when something is added
 *   TMCart.mount(box, settings, cart, extra)    in the admin Cart Builder: draws a preview inside a box (nothing is sent anywhere)
 * The design and the texts come from the settings saved in the admin (Online Store > Cart Builder).
 * It uses the cart your store already has: /cart.js, /cart/add.js, /cart/change.js, /cart/update.js, plus /tm-cart/extra and /tm-cart/coupon.
 */
(function () {
  'use strict';
  if (window.TMCart) { return; }

  var NS = 'tmcw';
  /* Payment marks: PhonePe, Google Pay, Paytm, Visa, Mastercard from Simple Icons (CC0); UPI and bank drawn here. */
  var PAYMARK = {"phonepe":{"c":"#5F259F","d":"M10.206 9.941h2.949v4.692c-.402.201-.938.268-1.34.268-1.072 0-1.609-.536-1.609-1.743V9.941zm13.47 4.816c-1.523 6.449-7.985 10.442-14.433 8.919C2.794 22.154-1.199 15.691.324 9.243 1.847 2.794 8.309-1.199 14.757.324c6.449 1.523 10.442 7.985 8.919 14.433zm-6.231-5.888a.887.887 0 0 0-.871-.871h-1.609l-3.686-4.222c-.335-.402-.871-.536-1.407-.402l-1.274.401c-.201.067-.268.335-.134.469l4.021 3.82H6.386c-.201 0-.335.134-.335.335v.67c0 .469.402.871.871.871h.938v3.217c0 2.413 1.273 3.82 3.418 3.82.67 0 1.206-.067 1.877-.335v2.145c0 .603.469 1.072 1.072 1.072h.938a.432.432 0 0 0 .402-.402V9.874h1.542c.201 0 .335-.134.335-.335v-.67z"},"googlepay":{"c":"#4285F4","d":"M3.963 7.235A3.963 3.963 0 00.422 9.419a3.963 3.963 0 000 3.559 3.963 3.963 0 003.541 2.184c1.07 0 1.97-.352 2.627-.957.748-.69 1.18-1.71 1.18-2.916a4.722 4.722 0 00-.07-.806H3.964v1.526h2.14a1.835 1.835 0 01-.79 1.205c-.356.241-.814.379-1.35.379-1.034 0-1.911-.697-2.225-1.636a2.375 2.375 0 010-1.517c.314-.94 1.191-1.636 2.225-1.636a2.152 2.152 0 011.52.594l1.132-1.13a3.808 3.808 0 00-2.652-1.033zm6.501.55v6.9h.886V11.89h1.465c.603 0 1.11-.196 1.522-.588a1.911 1.911 0 00.635-1.464 1.92 1.92 0 00-.635-1.456 2.125 2.125 0 00-1.522-.598zm2.427.85a1.156 1.156 0 01.823.365 1.176 1.176 0 010 1.686 1.171 1.171 0 01-.877.357H11.35V8.635h1.487a1.156 1.156 0 01.054 0zm4.124 1.175c-.842 0-1.477.308-1.907.925l.781.491c.288-.417.68-.626 1.175-.626a1.255 1.255 0 01.856.323 1.009 1.009 0 01.366.785v.202c-.34-.193-.774-.289-1.3-.289-.617 0-1.11.145-1.479.434-.37.288-.554.677-.554 1.165a1.476 1.476 0 00.525 1.156c.35.308.785.463 1.305.463.61 0 1.098-.27 1.465-.81h.038v.655h.848v-2.909c0-.61-.19-1.09-.568-1.44-.38-.35-.896-.525-1.551-.525zm2.263.154l1.946 4.422-1.098 2.38h.915L24 9.963h-.965l-1.368 3.391h-.02l-1.406-3.39zm-2.146 2.368c.494 0 .88.11 1.156.33 0 .372-.147.696-.44.973a1.413 1.413 0 01-.997.414 1.081 1.081 0 01-.69-.232.708.708 0 01-.293-.578c0-.257.12-.47.363-.647.24-.173.54-.26.9-.26Z"},"paytm":{"c":"#20336B","d":"M15.85 8.167a.204.204 0 0 0-.04.004c-.68.19-.543 1.148-1.781 1.23h-.12a.23.23 0 0 0-.052.005h-.001a.24.24 0 0 0-.184.235v1.09c0 .134.106.241.237.241h.645v4.623c0 .132.104.238.233.238h1.058a.236.236 0 0 0 .233-.238v-4.623h.6c.13 0 .236-.107.236-.241v-1.09a.239.239 0 0 0-.236-.24h-.612V8.386a.218.218 0 0 0-.216-.22zm4.225 1.17c-.398 0-.762.15-1.042.395v-.124a.238.238 0 0 0-.234-.224h-1.07a.24.24 0 0 0-.236.242v5.92a.24.24 0 0 0 .236.242h1.07c.12 0 .217-.091.233-.209v-4.25a.393.393 0 0 1 .371-.408h.196a.41.41 0 0 1 .226.09.405.405 0 0 1 .145.319v4.074l.004.155a.24.24 0 0 0 .237.241h1.07a.239.239 0 0 0 .235-.23l-.001-4.246c0-.14.062-.266.174-.34a.419.419 0 0 1 .196-.068h.198c.23.02.37.2.37.408.005 1.396.004 2.8.004 4.224a.24.24 0 0 0 .237.241h1.07c.13 0 .236-.108.236-.241v-4.543c0-.31-.034-.442-.08-.577a1.601 1.601 0 0 0-1.51-1.09h-.015a1.58 1.58 0 0 0-1.152.5c-.291-.308-.7-.5-1.153-.5zM.232 9.4A.234.234 0 0 0 0 9.636v5.924c0 .132.096.238.216.241h1.09c.13 0 .237-.107.237-.24l.004-1.658H2.57c.857 0 1.453-.605 1.453-1.481v-1.538c0-.877-.596-1.484-1.453-1.484H.232zm9.032 0a.239.239 0 0 0-.237.241v2.47c0 .94.657 1.608 1.579 1.608h.675s.016 0 .037.004a.253.253 0 0 1 .222.253c0 .13-.096.235-.219.251l-.018.004-.303.006H9.739a.239.239 0 0 0-.236.24v1.09a.24.24 0 0 0 .236.242h1.75c.92 0 1.577-.669 1.577-1.608v-4.56a.239.239 0 0 0-.236-.24h-1.07a.239.239 0 0 0-.236.24c-.005.787 0 1.525 0 2.255a.253.253 0 0 1-.25.25h-.449a.253.253 0 0 1-.25-.255c.005-.754-.005-1.5-.005-2.25a.239.239 0 0 0-.236-.24zm-4.004.006a.232.232 0 0 0-.238.226v1.023c0 .132.113.24.252.24h1.413c.112.017.2.1.213.23v.14c-.013.124-.1.214-.207.224h-.7c-.93 0-1.594.63-1.594 1.515v1.269c0 .88.57 1.506 1.495 1.506h1.94c.348 0 .63-.27.63-.6v-4.136c0-1.004-.508-1.637-1.72-1.637zm-3.713 1.572h.678c.139 0 .25.115.25.256v.836a.253.253 0 0 1-.25.256h-.1c-.192.002-.386 0-.578 0zm4.67 1.977h.445c.139 0 .252.108.252.24v.932a.23.23 0 0 1-.014.076.25.25 0 0 1-.238.164h-.445a.247.247 0 0 1-.252-.24v-.933c0-.132.113-.239.252-.239Z"},"visa":{"c":"#1A1F71","d":"M9.112 8.262L5.97 15.758H3.92L2.374 9.775c-.094-.368-.175-.503-.461-.658C1.447 8.864.677 8.627 0 8.479l.046-.217h3.3a.904.904 0 01.894.764l.817 4.338 2.018-5.102zm8.033 5.049c.008-1.979-2.736-2.088-2.717-2.972.006-.269.262-.555.822-.628a3.66 3.66 0 011.913.336l.34-1.59a5.207 5.207 0 00-1.814-.333c-1.917 0-3.266 1.02-3.278 2.479-.012 1.079.963 1.68 1.698 2.04.756.367 1.01.603 1.006.931-.005.504-.602.725-1.16.734-.975.015-1.54-.263-1.992-.473l-.351 1.642c.453.208 1.289.39 2.156.398 2.037 0 3.37-1.006 3.377-2.564m5.061 2.447H24l-1.565-7.496h-1.656a.883.883 0 00-.826.55l-2.909 6.946h2.036l.405-1.12h2.488zm-2.163-2.656l1.02-2.815.588 2.815zm-8.16-4.84l-1.603 7.496H8.34l1.605-7.496z"},"mastercard":{"c":"#EB001B","d":"M11.343 18.031c.058.049.12.098.181.146-1.177.783-2.59 1.238-4.107 1.238C3.32 19.416 0 16.096 0 12c0-4.095 3.32-7.416 7.416-7.416 1.518 0 2.931.456 4.105 1.238-.06.051-.12.098-.165.15C9.6 7.489 8.595 9.688 8.595 12c0 2.311 1.001 4.51 2.748 6.031zm5.241-13.447c-1.52 0-2.931.456-4.105 1.238.06.051.12.098.165.15C14.4 7.489 15.405 9.688 15.405 12c0 2.31-1.001 4.507-2.748 6.031-.058.049-.12.098-.181.146 1.177.783 2.588 1.238 4.107 1.238C20.68 19.416 24 16.096 24 12c0-4.094-3.32-7.416-7.416-7.416zM12 6.174c-.096.075-.189.15-.28.231C10.156 7.764 9.169 9.765 9.169 12c0 2.236.987 4.236 2.551 5.595.09.08.185.158.28.232.096-.074.189-.152.28-.232 1.563-1.359 2.551-3.359 2.551-5.595 0-2.235-.987-4.236-2.551-5.595-.09-.08-.184-.156-.28-.231z"}};
  function payLogo(k, s) {
    s = s || 22;
    if (k === 'upi') { return '<svg viewBox="0 0 44 24" width="' + Math.round(s * 1.8) + '" height="' + s + '" aria-hidden="true"><text x="1" y="18" font-family="Arial,Helvetica,sans-serif" font-weight="900" font-style="italic" font-size="16" fill="#5f6368">UPI</text><path fill="#ed752e" d="M31 4l5 8-5 8z"/><path fill="#097939" d="M36 4l5 8-5 8z"/></svg>'; }
    if (k === 'bank') { return '<svg viewBox="0 0 24 24" width="' + s + '" height="' + s + '" fill="none" stroke="#374151" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><path d="M3 9.5 12 4l9 5.5M5 10v8M9.7 10v8M14.3 10v8M19 10v8M3 20h18"/></svg>'; }
    var m = PAYMARK[k]; if (!m) { return ''; }
    return '<svg viewBox="0 0 24 24" width="' + s + '" height="' + s + '" fill="' + m.c + '" aria-hidden="true"><path d="' + m.d + '"/></svg>';
  }

  var ICONS = {
    close: '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>',
    trash: '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14M10 10v6M14 10v6"/></svg>',
    truck: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 6h13v10H1zM14 10h5l3 3v3h-8"/><circle cx="6" cy="18" r="2"/><circle cx="18" cy="18" r="2"/></svg>',
    gift: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9h18v4H3zM5 13h14v8H5zM12 9v12M12 9c-2 0-4-1-4-3s3-2 4 1c1-3 4-3 4-1s-2 3-4 3z"/></svg>',
    star: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"><path d="M12 3l2.7 5.6 6.1.8-4.5 4.3 1.1 6.1L12 17l-5.4 2.8 1.1-6.1L3.2 9.4l6.1-.8z"/></svg>',
    tag: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12l9-9h8v8l-9 9z"/><circle cx="16" cy="8" r="1.5"/></svg>',
    check: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l5 5 9-10"/></svg>',
    chev: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 15l6-6 6 6"/></svg>',
    right: '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M9 6l6 6-6 6"/></svg>',
    back: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M15 6l-6 6 6 6"/></svg>',
    bag: '<svg viewBox="0 0 24 24" width="44" height="44" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M5 8h14l-1 12H6zM9 8V6a3 3 0 016 0v2"/></svg>',
    offer: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9h18v4H3zM5 13h14v8H5zM12 9v12"/></svg>'
  };

  var CSS = [
    '.tmcw{position:fixed;inset:0;z-index:2147483000;visibility:hidden;pointer-events:none;font-family:var(--tmcw-font);font-size:14px;line-height:1.4;color:var(--tmcw-text)}',
    '.tmcw *{box-sizing:border-box}',
    '.tmcw.is-open{visibility:visible;pointer-events:auto}',
    '.tmcw--prev{position:absolute;visibility:visible;pointer-events:auto;z-index:1}',
    '.tmcw-ov{position:absolute;inset:0;background:rgba(0,0,0,var(--tmcw-ov));opacity:0;transition:opacity .25s}',
    '.tmcw.is-open .tmcw-ov,.tmcw--prev .tmcw-ov{opacity:1}',
    '.tmcw-dr{position:absolute;top:0;bottom:0;width:var(--tmcw-w);max-width:100%;background:var(--tmcw-bg);display:flex;flex-direction:column;box-shadow:0 0 40px rgba(0,0,0,.25);transition:transform .3s cubic-bezier(.2,.8,.2,1);overflow:hidden}',
    '.tmcw--right .tmcw-dr{right:0;transform:translateX(102%)}.tmcw--left .tmcw-dr{left:0;transform:translateX(-102%)}',
    '.tmcw.is-open .tmcw-dr,.tmcw--prev .tmcw-dr{transform:none}',
    ':where(.tmcw) button{font:inherit;color:inherit;cursor:pointer}',
    ':where(.tmcw) a{color:inherit;text-decoration:none}',
    '.tmcw button:focus-visible,.tmcw a:focus-visible,.tmcw input:focus-visible,.tmcw textarea:focus-visible{outline:2px solid var(--tmcw-btn);outline-offset:2px}',
    '.tmcw-hd{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:14px 16px;background:var(--tmcw-hbg);color:var(--tmcw-htx);font-weight:700;font-size:17px;flex:none}',
    '.tmcw-x{background:none;border:0;padding:4px;display:grid;place-items:center;color:inherit}',
    '.tmcw-strip{display:block;text-align:center;font-weight:700;font-size:12px;padding:8px 12px;background:var(--tmcw-sbg);color:var(--tmcw-stx);flex:none}',
    '.tmcw-body{flex:1;min-height:0;overflow-y:auto;overscroll-behavior:contain}',
    '.tmcw-prog{background:var(--tmcw-card);padding:8px 14px 6px;text-align:center;border-bottom:1px solid var(--tmcw-line)}',
    '.tmcw-pmsg{font-weight:700;font-size:13px;margin-bottom:2px}',
    '.tmcw-track{position:relative;height:5px;border-radius:6px;background:var(--tmcw-track);margin:20px 14px 4px}',
    '.tmcw-prog.is-done{display:flex;align-items:center;justify-content:center;gap:7px;padding:7px 14px;font-size:12.5px;font-weight:700;color:#0b6b3a;background:#e9f7ef}',
    '.tmcw-prog.is-done svg{width:16px;height:16px;flex:none}',
    '.tmcw-fill{position:absolute;left:0;top:0;bottom:0;border-radius:6px;background:var(--tmcw-bar);transition:width .5s ease}',
    '.tmcw-mk{position:absolute;top:50%;width:24px;height:24px;margin:-12px 0 0 -12px;border-radius:50%;background:var(--tmcw-card);border:2px solid var(--tmcw-track);display:grid;place-items:center;color:var(--tmcw-muted)}',
    '.tmcw-mk.is-on{border-color:var(--tmcw-bar);background:var(--tmcw-bar);color:var(--tmcw-card)}',
    '.tmcw-mk b{position:absolute;bottom:100%;margin-bottom:3px;font-size:11px;font-weight:700;white-space:nowrap;color:var(--tmcw-text);left:50%;transform:translateX(-50%)}',
    '.tmcw-mk i{position:absolute;top:100%;margin-top:3px;font-style:normal;font-size:11px;line-height:1.15;white-space:nowrap;color:var(--tmcw-muted);left:50%;transform:translateX(-50%)}',
    '.tmcw-mk.is-last b,.tmcw-mk.is-last i{left:auto;right:-14px;transform:none;text-align:right}',
    '.tmcw-sp{height:24px}',
    '.tmcw-prog.is-one{padding:8px 16px 10px}.tmcw-prog.is-one .tmcw-track{margin:6px 0 0}',
    '.tmcw-mk{width:20px!important;height:20px!important;margin:-10px 0 0 -10px!important}.tmcw-mk svg{width:12px;height:12px}',
    '.tmcw-card{background:var(--tmcw-card);border:1px solid var(--tmcw-line);border-radius:var(--tmcw-r);margin:10px 12px;overflow:hidden}',
    '.tmcw-line{display:flex;gap:12px;padding:12px;border-bottom:1px solid var(--tmcw-line)}.tmcw-line:last-child{border-bottom:0}',
    '.tmcw-img{flex:none;width:var(--tmcw-img);height:var(--tmcw-img);border-radius:8px;overflow:hidden;background:#eee;border:1px solid var(--tmcw-line)}',
    '.tmcw-img img{width:100%;height:100%;object-fit:cover;display:block}',
    '.tmcw-info{flex:1;min-width:0;display:flex;flex-direction:column;gap:2px}',
    '.tmcw-top{display:flex;justify-content:space-between;gap:10px}',
    '.tmcw-nm{font-weight:700;font-size:14px;overflow-wrap:anywhere}',
    '.tmcw-pr{font-weight:700;white-space:nowrap}',
    '.tmcw-pr s{display:block;font-weight:500;font-size:12px;color:var(--tmcw-muted);text-align:right}',
    '.tmcw-bt{display:inline-flex;align-items:center;gap:4px;margin-top:3px;background:#e7f7ee;color:#0b6b3a;border-radius:6px;padding:2px 7px;font-size:11px;font-weight:700}',
    '.tmcw-bd{background:var(--tmcw-card);padding:12px 16px;border-bottom:1px solid var(--tmcw-line)}',
    '.tmcw-bd-ok{display:flex;gap:8px;align-items:center;background:#e7f7ee;color:#0b6b3a;border-radius:10px;padding:9px 12px;font-weight:700;font-size:13px;line-height:1.35}',
    '.tmcw-bd-ok svg{flex:none}',
    '.tmcw-bd-go{margin-top:9px}',
    '.tmcw-bd-go .tmcw-bm{font-size:13px;font-weight:700;margin-bottom:7px;line-height:1.35}',
    '.tmcw-bd-go .tmcw-bm b{color:#b4730a}',
    '.tmcw-bd-bar{display:flex;gap:4px}',
    '.tmcw-bd-bar i{flex:1;height:7px;border-radius:5px;background:var(--tmcw-track);transition:background .4s ease}',
    '.tmcw-bd-bar i.on{background:#16a34a}',
    '.tmcw-bd-bar i.nx{background:linear-gradient(90deg,#f5b53d,#e89a0c);animation:tmcwpulse 1.6s ease-in-out infinite}',
    '@keyframes tmcwpulse{50%{opacity:.55}}',
    '.tmcw-bd-add{display:inline-block;margin-top:8px;font-size:12px;font-weight:700;color:var(--tmcw-btn);text-decoration:underline;background:none;border:0;padding:0}',
    '.tmcw-var,.tmcw-pp{color:var(--tmcw-muted);font-size:12px;overflow-wrap:anywhere}',
    '.tmcw-act{display:flex;align-items:center;gap:12px;margin-top:6px}',
    '.tmcw-q{display:inline-flex;align-items:center;border:1px solid var(--tmcw-line);border-radius:999px;background:var(--tmcw-bg);overflow:hidden}',
    '.tmcw-q--box{border-radius:6px}',
    '.tmcw-q button{border:0;background:none;width:30px;height:28px;font-size:16px;line-height:1;display:grid;place-items:center}',
    '.tmcw-q button:disabled{opacity:.4;cursor:not-allowed}',
    '.tmcw-q span{min-width:26px;text-align:center;font-weight:600}',
    '.tmcw-rm{border:0;background:none;color:var(--tmcw-muted);padding:4px;display:inline-flex;align-items:center;gap:4px;font-size:12px}.tmcw-rm:hover{color:var(--tmcw-text)}',
    '.tmcw-gf{display:inline-flex;align-items:center;gap:5px;font-size:12px;font-weight:700;color:#C94C0A;background:#FFF1E6;border-radius:99px;padding:4px 10px}',
    '.tmcw-sec{padding:10px 14px 4px}',
    '.tmcw-sec h4{margin:0 0 8px;font-size:13px;font-weight:700}',
    '.tmcw-ups{display:flex;gap:10px;overflow-x:auto;padding-bottom:10px;scroll-snap-type:x proximity}',
    '.tmcw-u{flex:0 0 118px;width:118px;min-width:0;scroll-snap-align:start;background:var(--tmcw-card);border:1px solid var(--tmcw-line);border-radius:var(--tmcw-r);padding:8px;display:flex;flex-direction:column;gap:4px;text-align:center}',
    '.tmcw-u .tmcw-ui{aspect-ratio:1/1;border-radius:6px;background:#eee;overflow:hidden;display:block}.tmcw-u img{width:100%;height:100%;object-fit:cover;display:block}',
    '.tmcw-u .tmcw-un{font-size:12px;font-weight:600;line-height:1.3;display:block;max-width:100%;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:inherit;text-decoration:none}',
    '.tmcw-u .tmcw-up{font-size:12px;font-weight:700}.tmcw-u .tmcw-up s{color:var(--tmcw-muted);font-weight:400;margin-left:4px}',
    '.tmcw-ub{border:0;border-radius:999px;background:var(--tmcw-abg);color:var(--tmcw-atx);font-size:11px;font-weight:700;letter-spacing:.5px;padding:6px 8px;text-align:center;display:block}',
    '.tmcw-ub:disabled{opacity:.5}',
    '.tmcw-cp{padding:12px 14px}',
    '.tmcw-cph{display:flex;align-items:center;justify-content:space-between;width:100%;background:none;border:0;padding:0;font-weight:700;font-size:13px}',
    '.tmcw-cph svg{transition:transform .2s}.tmcw-cph[aria-expanded="false"] svg{transform:rotate(180deg)}',
    '.tmcw-cpr{display:flex;gap:8px;margin-top:10px}',
    '.tmcw-cpr input{flex:1;min-width:0;border:1px dashed var(--tmcw-muted);border-radius:8px;padding:10px 12px;background:transparent;color:inherit;font:inherit;text-transform:uppercase}',
    '.tmcw-cpr input::placeholder{text-transform:none;color:var(--tmcw-muted)}',
    '.tmcw-cpr button{border:0;border-radius:8px;background:var(--tmcw-btn);color:var(--tmcw-btx);font-weight:700;padding:0 16px}',
    '.tmcw-cpr button:disabled{opacity:.5}',
    '.tmcw-msg{font-size:12px;margin-top:6px}.tmcw-msg.is-bad{color:#c62828}.tmcw-msg.is-ok{color:#2e7d32}',
    '.tmcw-ap{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:10px;background:var(--tmcw-chb);color:var(--tmcw-chx);border-radius:8px;padding:8px 10px;font-weight:600;font-size:13px}',
    '.tmcw-ap button{border:0;background:none;text-decoration:underline;font-size:12px;color:inherit}',
    '.tmcw-of{display:flex;align-items:center;gap:10px;width:100%;background:none;border:0;border-top:1px solid var(--tmcw-line);padding:12px 14px;text-align:left}',
    '.tmcw-of .tmcw-oi{width:34px;height:34px;border-radius:8px;background:var(--tmcw-bg);display:grid;place-items:center;flex:none}',
    '.tmcw-of .tmcw-ot{flex:1;min-width:0}.tmcw-of b{display:block;font-size:13px}.tmcw-of small{color:var(--tmcw-muted);font-size:11px}',
    '.tmcw-of .tmcw-oc{background:var(--tmcw-btn);color:var(--tmcw-btx);border-radius:999px;font-size:11px;font-weight:700;padding:1px 8px}',
    '.tmcw-note{margin:0 12px 10px}.tmcw-note label{display:block;font-size:12px;font-weight:600;margin-bottom:4px}',
    '.tmcw-note textarea{width:100%;min-height:54px;border:1px solid var(--tmcw-line);border-radius:8px;padding:8px 10px;background:var(--tmcw-card);color:inherit;font:inherit;resize:vertical}',
    '.tmcw-ft{flex:none;background:var(--tmcw-card);border-top:1px solid var(--tmcw-line);border-radius:14px 14px 0 0;padding:12px 16px calc(14px + env(safe-area-inset-bottom,0px));box-shadow:0 -6px 18px rgba(0,0,0,.06)}',
    '.tmcw-tot{display:flex;justify-content:space-between;align-items:baseline;font-weight:700;font-size:17px}',
    '.tmcw-tot small{font-size:12px;font-weight:500;color:var(--tmcw-muted);margin-left:6px}',
    '.tmcw-chips{display:flex;flex-wrap:wrap;gap:6px;margin:8px 0 10px}',
    '.tmcw-chip{background:var(--tmcw-chb);color:var(--tmcw-chx);border-radius:6px;padding:3px 8px;font-size:11px;font-weight:600}',
    '.tmcw-co{display:flex;align-items:center;justify-content:center;width:100%;border:0;border-radius:var(--tmcw-br);background:var(--tmcw-btn);color:var(--tmcw-btx);font-weight:700;font-size:15px;padding:14px 16px;min-height:48px}',
    '.tmcw-co::after{content:attr(data-label)}',
    '.tmcw-co:disabled{opacity:.6;cursor:wait}',
    '.tmcw-pay{display:flex;gap:6px;justify-content:center;flex-wrap:wrap;margin-top:8px}',
    '.tmcw-ub.is-adding{opacity:.85}.tmcw-ub.is-added{background:#1f9d55!important;border-color:#1f9d55!important;color:#fff!important;animation:tmcw-pop .45s cubic-bezier(.2,1.6,.4,1)}',
    '.tmcw-ub svg{width:14px;height:14px;vertical-align:-2px;margin-right:3px}',
    '.tmcw-dots{display:inline-flex;gap:3px;align-items:center;height:14px}.tmcw-dots i{width:5px;height:5px;border-radius:50%;background:currentColor;animation:tmcw-dot 0.9s infinite ease-in-out}.tmcw-dots i:nth-child(2){animation-delay:.15s}.tmcw-dots i:nth-child(3){animation-delay:.3s}',
    '@keyframes tmcw-dot{0%,80%,100%{transform:scale(.5);opacity:.4}40%{transform:scale(1);opacity:1}}',
    '@keyframes tmcw-pop{0%{transform:scale(.85)}60%{transform:scale(1.08)}100%{transform:scale(1)}}',
    '.tmcw-spark{position:fixed;z-index:2147483647;width:7px;height:7px;border-radius:2px;pointer-events:none;transform:translate(-50%,-50%);animation:tmcw-spark .85s cubic-bezier(.15,.7,.3,1) forwards}',
    '@keyframes tmcw-spark{0%{transform:translate(-50%,-50%) scale(1);opacity:1}100%{transform:translate(calc(-50% + var(--x)),calc(-50% + var(--y))) rotate(var(--r)) scale(.4);opacity:0}}',
    '.tmcw-fly{position:fixed;z-index:2147483646;border-radius:10px;object-fit:cover;pointer-events:none;box-shadow:0 8px 24px rgba(0,0,0,.25);transition:transform .7s cubic-bezier(.5,-.2,.4,1),opacity .7s ease-in}',
    '.tmcw-bump{display:inline-block;animation:tmcw-pop .5s cubic-bezier(.2,1.6,.4,1)}',
    '.tmcw-pay span{display:inline-grid;place-items:center;height:26px;min-width:38px;padding:0 6px;border:1px solid var(--tmcw-line);border-radius:6px;background:#fff}.tmcw-pay svg{display:block}',
    '.tmcw-foot{text-align:center;font-size:11px;color:var(--tmcw-muted);margin-top:8px}',
    '.tmcw-empty{text-align:center;padding:36px 22px 8px;color:var(--tmcw-muted)}',
    '.tmcw-empty h3{margin:10px 0 4px;color:var(--tmcw-text);font-size:17px}.tmcw-empty p{margin:0 0 16px;font-size:13px}',
    '.tmcw-empty a{display:inline-block;background:var(--tmcw-btn);color:var(--tmcw-btx);border-radius:var(--tmcw-br);padding:12px 22px;font-weight:700}',
    '.tmcw-panel{position:absolute;inset:0;background:var(--tmcw-bg);display:flex;flex-direction:column;z-index:3}',
    '.tmcw-pl{flex:1;overflow-y:auto;padding:4px 12px 16px}',
    '.tmcw-oc2{background:var(--tmcw-card);border:1px solid var(--tmcw-line);border-radius:var(--tmcw-r);padding:12px;margin-top:10px}',
    '.tmcw-oc2 b{display:block;font-size:14px}.tmcw-oc2 p{margin:2px 0 8px;font-size:12px;color:var(--tmcw-muted)}',
    '.tmcw-oc2 .tmcw-oa{display:flex;gap:8px;align-items:center}',
    '.tmcw-code{border:1px dashed var(--tmcw-muted);border-radius:6px;padding:4px 10px;font-weight:700;letter-spacing:.5px;font-size:12px}',
    '.tmcw-oc2 button{border:0;border-radius:6px;background:var(--tmcw-btn);color:var(--tmcw-btx);font-weight:700;font-size:12px;padding:6px 12px}',
    '.tmcw-oc2 button.is-alt{background:transparent;color:var(--tmcw-text);border:1px solid var(--tmcw-line)}',
    '.tmcw-toast{position:absolute;left:12px;right:12px;bottom:92px;background:#222;color:#fff;border-radius:8px;padding:10px 12px;font-size:13px;z-index:5;opacity:0;transform:translateY(8px);transition:.2s;pointer-events:none}',
    '.tmcw-toast.is-on{opacity:1;transform:none}',
    '.tmcw-load{opacity:.55;pointer-events:none}',
    '.tmcw-cv{position:absolute;left:0;top:0;width:100%;height:100%;pointer-events:none;z-index:6}',
    '.tmcw-cb{display:flex;gap:10px;align-items:center;margin:10px 12px;padding:12px;border-radius:var(--tmcw-r);background:linear-gradient(135deg,#fff4e6,#ffe7d1);border:1.5px dashed #f0a35e}',
    '.tmcw-cb.is-on{background:linear-gradient(135deg,#eafbf0,#d7f5e3);border:1.5px solid #8fd8ad}',
    '.tmcw-cb .tmcw-cbi{font-size:24px;line-height:1;flex:none}',
    '.tmcw-cb .tmcw-cbt{flex:1;min-width:0;font-size:13px;line-height:1.35}',
    '.tmcw-cb .tmcw-cbt b{display:block;font-size:13.5px}',
    '.tmcw-cb .tmcw-cbt small{display:block;color:#6b4a2f;margin-top:2px}',
    '.tmcw-cb.is-on strong{color:#0b6b3a;white-space:nowrap}',
    '.tmcw-cb .tmcw-bd-bar{margin-top:7px}',
    '.tmcw-cbb{flex:none;border:0;border-radius:var(--tmcw-br);background:var(--tmcw-btn);color:var(--tmcw-btx);font-weight:700;font-size:12.5px;padding:9px 11px;animation:tmcwbeat 2.2s ease-in-out infinite}',
    '@keyframes tmcwbeat{50%{transform:scale(1.05)}}',
    '.tmcw-flash{animation:tmcwflash 1.2s ease}',
    '@keyframes tmcwflash{30%{box-shadow:0 0 0 3px #f0a35e;border-radius:10px}}',
    '.tmcw-u .tmcw-um{font-size:10.5px;color:var(--tmcw-muted)}',
    '.tmcw-u .tmcw-uv{font-size:10.5px;color:var(--tmcw-muted)}',
    '.tmcw-u .tmcw-ui{position:relative}',
    '.tmcw-off{position:absolute;left:5px;top:5px;background:#0b6b3a;color:#fff;font-size:9.5px;font-weight:800;border-radius:5px;padding:1px 5px}',
    '.tmcw-dl{display:flex;align-items:center;gap:10px;padding:10px 14px;border-top:1px dashed var(--tmcw-line);font-size:13px}',
    '.tmcw-dl:first-of-type{border-top:0}',
    '.tmcw-dl b{flex:1;font-weight:600}',
    '.tmcw-dl em{font-style:normal;font-size:10.5px;font-weight:800;border-radius:99px;padding:2px 8px;background:#fff1e6;color:#a8541c;white-space:nowrap}',
    '.tmcw-dl em.ok{background:#e7f7ee;color:#0b6b3a}',
    '.tmcw-dh{padding:12px 14px 2px}.tmcw-dh b{display:block;font-size:13px}.tmcw-dh small{color:var(--tmcw-muted);font-size:11px}',
    '.tmcw-why{margin:8px 12px 2px;padding:8px 10px;border-radius:10px;background:#fff7e8;color:#7a4a00;font-size:12px;font-weight:600;line-height:1.35}.tmcw-why b{font-weight:800}',
    '.tmcw-dg{display:grid;gap:8px;padding:10px 12px 12px}',
    '.tmcw-dc{position:relative;display:flex;align-items:center;gap:10px;border:1.5px solid var(--tmcw-line);border-radius:12px;padding:9px 10px;background:var(--tmcw-card);text-align:left;width:100%;font:inherit;color:inherit;cursor:pointer}',
    '.tmcw-dc:hover{border-color:var(--tmcw-text)}',
    '.tmcw-dc.is-on{border-color:#16a34a;background:#f1fbf4}',
    '.tmcw-dc.is-best{border-color:#e0a400}',
    '.tmcw-dq{flex:none;width:52px;height:52px;border-radius:10px;background:var(--tmcw-text);color:var(--tmcw-card);display:flex;flex-direction:column;align-items:center;justify-content:center;line-height:1}',
    '.tmcw-dq b{font-size:20px;font-weight:800}.tmcw-dq small{font-size:10px;font-weight:700;margin-top:3px;opacity:.85}',
    '.tmcw-dc.is-on .tmcw-dq{background:#16a34a}',
    '.tmcw-dm{flex:1;min-width:0}',
    '.tmcw-dm .t{display:block;font-size:12.5px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}',
    '.tmcw-dm .p{display:flex;align-items:baseline;gap:6px;margin-top:2px}.tmcw-dm .p b{font-size:16px;font-weight:800}.tmcw-dm .p s{font-size:12px;color:var(--tmcw-muted)}',
    '.tmcw-dm .e{display:block;font-size:11px;color:var(--tmcw-muted);margin-top:1px}',
    '.tmcw-dv{flex:none;text-align:right}',
    '.tmcw-dv span{display:inline-block;font-size:11px;font-weight:800;border-radius:99px;padding:3px 8px;background:#e7f7ee;color:#0b6b3a;white-space:nowrap}',
    '.tmcw-dc .tmcw-tag{position:absolute;top:-8px;right:10px;font-size:9.5px;font-weight:800;letter-spacing:.3px;border-radius:99px;padding:2px 7px;background:#e0a400;color:#fff}',
    '.tmcw-dc.is-on .tmcw-tag{background:#16a34a}',
    '.tmcw-sv{background:#e7f7ee;color:#0b6b3a;border-radius:8px;padding:6px 10px;font-size:12.5px;font-weight:600;text-align:center;margin-bottom:8px}',
    '.tmcw-tr{display:flex;justify-content:space-between;gap:6px;flex-wrap:wrap;margin-top:8px;font-size:11px;color:var(--tmcw-muted)}',
    /* ---- TM look (Nov 2026): rounded Fredoka headings and prices, soft orange shadows, gentle animations.
       Every colour still comes from Online Store > Cart drawer (the --tmcw-* values). */
    '.tmcw{--tmcw-h:"Fredoka",var(--tmcw-font);--tmcw-grad:linear-gradient(135deg,color-mix(in srgb,var(--tmcw-btn) 72%,#ffb070),var(--tmcw-btn));--tmcw-sh:0 1px 2px rgba(120,60,10,.05),0 10px 26px -18px rgba(150,70,10,.45)}',
    '.tmcw-dr{border-radius:22px 0 0 22px;box-shadow:-20px 0 60px rgba(60,30,10,.25)}.tmcw--left .tmcw-dr{border-radius:0 22px 22px 0}',
    '@media(max-width:560px){.tmcw-dr{border-radius:0}}',
    '.tmcw-hd{font:600 19px var(--tmcw-h);padding:14px 14px 14px 16px;border-bottom:1px solid var(--tmcw-line)}',
    '.tmcw-hd .tmcw-hb{display:inline-flex;align-items:center;gap:10px}',
    '.tmcw-hd .tmcw-hi{position:relative;width:38px;height:38px;border-radius:12px;display:grid;place-items:center;background:color-mix(in srgb,var(--tmcw-btn) 12%,var(--tmcw-card));color:var(--tmcw-btn)}',
    '.tmcw-hd .tmcw-hi svg{width:20px;height:20px}',
    '.tmcw-hd .tmcw-hc{position:absolute;top:-6px;right:-7px;min-width:20px;height:20px;border-radius:10px;background:var(--tmcw-grad);color:#fff;font:700 11px/20px var(--tmcw-h);text-align:center;padding:0 5px;border:2px solid var(--tmcw-card);animation:tmcw-pop .45s cubic-bezier(.2,1.6,.4,1)}',
    '.tmcw-x{width:38px;height:38px;border-radius:12px;background:color-mix(in srgb,var(--tmcw-text) 6%,transparent);transition:background .15s,transform .2s}.tmcw-x:hover{background:color-mix(in srgb,var(--tmcw-text) 12%,transparent);transform:rotate(90deg)}',
    '.tmcw-strip{position:relative;overflow:hidden;font-size:12.5px;padding:9px 12px;letter-spacing:.1px}',
    '.tmcw-strip:after{content:"";position:absolute;top:0;bottom:0;width:30%;left:-40%;background:linear-gradient(100deg,transparent,rgba(255,255,255,.28),transparent);animation:tmcw-shine 3.4s ease-in-out infinite}',
    '@keyframes tmcw-shine{0%{left:-45%}60%,100%{left:120%}}',
    '.tmcw-card{border-radius:var(--tmcw-r);box-shadow:var(--tmcw-sh);border-color:var(--tmcw-line)}',
    '.tmcw-body>*{animation:tmcw-rise .4s cubic-bezier(.2,.8,.2,1) both}.tmcw-body>*:nth-child(2){animation-delay:.04s}.tmcw-body>*:nth-child(3){animation-delay:.08s}.tmcw-body>*:nth-child(4){animation-delay:.12s}.tmcw-body>*:nth-child(5){animation-delay:.16s}',
    '@keyframes tmcw-rise{from{opacity:0;transform:translateY(8px)}}',
    '.tmcw-line{padding:13px 12px;border-bottom-style:dashed}',
    '.tmcw-img{border-radius:14px;position:relative;overflow:visible;background:color-mix(in srgb,var(--tmcw-btn) 6%,var(--tmcw-card))}.tmcw-img img{border-radius:13px}',
    '.tmcw-img[data-n]:after{content:attr(data-n);position:absolute;top:-7px;right:-7px;min-width:21px;height:21px;border-radius:11px;background:var(--tmcw-text);color:var(--tmcw-card);font:700 11px/21px var(--tmcw-h);text-align:center;padding:0 5px;border:2px solid var(--tmcw-card)}',
    '.tmcw-nm{font-weight:700;line-height:1.3;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}',
    '.tmcw-pr{font:600 16px var(--tmcw-h)}.tmcw-pr s{font-family:var(--tmcw-font)}',
    '.tmcw-q{border:1.5px solid var(--tmcw-line);background:var(--tmcw-card)}.tmcw-q button{color:var(--tmcw-btn);font-weight:700;transition:background .15s}.tmcw-q button:hover:not(:disabled){background:color-mix(in srgb,var(--tmcw-btn) 10%,transparent)}.tmcw-q span{font:600 14px var(--tmcw-h)}',
    '.tmcw-rm{width:32px;height:32px;justify-content:center;border-radius:10px;transition:background .15s,color .15s}.tmcw-rm:hover{background:#fde8e6;color:#b42318}',
    '.tmcw-bt{background:var(--tmcw-grad);color:#fff;text-transform:uppercase;letter-spacing:.3px;font-size:10px;font-weight:800}',
    '.tmcw-prog{border-bottom:0;background:transparent;padding:12px 16px 4px}',
    '.tmcw-prog.is-one{margin:10px 12px 0;background:var(--tmcw-card);border-radius:var(--tmcw-r);box-shadow:var(--tmcw-sh);padding:11px 14px 12px}',
    '.tmcw-track{height:8px;border-radius:8px}.tmcw-fill{border-radius:8px;background:var(--tmcw-grad);overflow:hidden}',
    '.tmcw-fill:after{content:"";position:absolute;inset:0;background:repeating-linear-gradient(-45deg,rgba(255,255,255,.22) 0 8px,transparent 8px 16px);animation:tmcw-stripe 1s linear infinite}',
    '@keyframes tmcw-stripe{to{background-position:22.6px 0}}',
    '.tmcw-prog.is-done{margin:10px 12px 0;border-radius:12px;background:linear-gradient(90deg,#e5f7ec,#f2fbf5);border:1px solid #c8ebd5;color:#0e8a4a}',
    '.tmcw-prog.is-done svg{animation:tmcw-drive 2.4s ease-in-out infinite}@keyframes tmcw-drive{50%{transform:translateX(4px)}}',
    '.tmcw-cb{border-radius:var(--tmcw-r);box-shadow:var(--tmcw-sh)}',
    '.tmcw-cb .tmcw-cbi{font-size:26px;animation:tmcw-bob 2.4s ease-in-out infinite}@keyframes tmcw-bob{50%{transform:translateY(-3px) rotate(-6deg)}}',
    '.tmcw-cbb{background:var(--tmcw-grad);box-shadow:0 8px 18px -10px var(--tmcw-btn)}',
    '.tmcw-dh{padding:14px 14px 2px}.tmcw-dh b{font:600 16px var(--tmcw-h);display:flex;align-items:center;gap:6px}.tmcw-dh b:before{content:"🎁";font-size:16px}',
    '.tmcw-why{border:1px dashed #f1c27d;border-radius:12px;padding:9px 11px}',
    '.tmcw-dg{gap:10px;padding:12px 12px 14px}',
    '.tmcw-dc{border-radius:16px;padding:11px 12px;transition:transform .15s,border-color .15s,box-shadow .2s}',
    '.tmcw-dc:hover{transform:translateY(-2px);border-color:color-mix(in srgb,var(--tmcw-btn) 45%,var(--tmcw-line));box-shadow:0 12px 24px -16px var(--tmcw-btn)}',
    '.tmcw-dq{width:56px;height:56px;border-radius:14px;background:var(--tmcw-grad);color:#fff;box-shadow:0 8px 16px -10px var(--tmcw-btn)}',
    '.tmcw-dq b{font:700 22px/1 var(--tmcw-h)}',
    '.tmcw-dm .p b{font:700 18px var(--tmcw-h)}',
    '.tmcw-dc.is-best{border-color:#f5b301;background:linear-gradient(180deg,#fffaf0,var(--tmcw-card) 70%);box-shadow:0 0 0 3px rgba(245,179,1,.15)}',
    '.tmcw-dc.is-best .tmcw-dq{background:linear-gradient(135deg,#ffc93c,#e89a0c)}',
    '.tmcw-dc .tmcw-tag{overflow:hidden;font-size:9.5px;padding:3px 9px;box-shadow:0 6px 12px -6px rgba(0,0,0,.4)}',
    '.tmcw-dc .tmcw-tag:after{content:"";position:absolute;top:0;bottom:0;width:30%;left:-40%;background:linear-gradient(100deg,transparent,rgba(255,255,255,.6),transparent);animation:tmcw-shine 2.6s ease-in-out infinite}',
    '.tmcw-dv span{font-size:11.5px;padding:4px 9px}',
    '.tmcw-sec h4{font:600 16px var(--tmcw-h);margin:4px 2px 10px}',
    '.tmcw-u{flex:0 0 132px;width:132px;border-radius:16px;padding:8px;box-shadow:var(--tmcw-sh);transition:transform .2s,box-shadow .2s}',
    '.tmcw-u:hover{transform:translateY(-3px);box-shadow:0 14px 26px -16px var(--tmcw-btn)}',
    '.tmcw-u .tmcw-ui{border-radius:12px}',
    '.tmcw-u .tmcw-up{font:600 14px var(--tmcw-h)}.tmcw-u .tmcw-up s{font-family:var(--tmcw-font)}',
    '.tmcw-ub{background:var(--tmcw-grad);border-radius:11px;padding:8px;font-size:12px;box-shadow:0 8px 16px -10px var(--tmcw-abg);transition:transform .1s,filter .15s}.tmcw-ub:hover{filter:brightness(1.06)}.tmcw-ub:active{transform:scale(.95)}',
    '.tmcw-ups{padding:2px 2px 12px;scrollbar-width:none}.tmcw-ups::-webkit-scrollbar{display:none}',
    '.tmcw-cph{font:600 15px var(--tmcw-h)}.tmcw-cph span:before{content:"🏷️ "}',
    '.tmcw-cpr input{border-radius:12px;border:1.5px dashed var(--tmcw-line);background:color-mix(in srgb,var(--tmcw-btn) 4%,var(--tmcw-card));padding:11px 12px}',
    '.tmcw-cpr input:focus{border-style:solid;border-color:var(--tmcw-btn);box-shadow:0 0 0 4px color-mix(in srgb,var(--tmcw-btn) 15%,transparent);outline:0}',
    '.tmcw-cpr button{border-radius:12px;background:var(--tmcw-text)}',
    '.tmcw-ft{border-radius:22px 22px 0 0;border-top:0;padding:14px 16px calc(14px + env(safe-area-inset-bottom,0px));box-shadow:0 -12px 30px -10px rgba(120,60,10,.18)}',
    '.tmcw-tot span:first-child{font-weight:700;font-size:15px}.tmcw-tot span:last-child{font:700 24px var(--tmcw-h)}',
    '.tmcw-sv{position:relative;overflow:hidden;background:linear-gradient(90deg,#0e8a4a,#18a85c);color:#fff;border-radius:12px;padding:8px 12px;font-weight:700;box-shadow:0 8px 18px -12px rgba(14,138,74,.9)}',
    '.tmcw-sv:after{content:"";position:absolute;top:0;bottom:0;width:35%;left:-45%;background:linear-gradient(90deg,transparent,rgba(255,255,255,.35),transparent);animation:tmcw-shine 3.2s ease-in-out infinite}',
    '.tmcw-chip{border-radius:999px;padding:4px 10px;font-weight:700}',
    '.tmcw-co{position:relative;overflow:hidden;gap:10px;background:var(--tmcw-grad);font:600 18px var(--tmcw-h);letter-spacing:.2px;min-height:54px;box-shadow:0 14px 28px -12px var(--tmcw-btn),inset 0 1px 0 rgba(255,255,255,.25);transition:transform .1s,filter .15s}',
    '.tmcw-co:before{content:"";position:absolute;top:0;bottom:0;width:30%;left:-40%;background:linear-gradient(100deg,transparent,rgba(255,255,255,.45),transparent);animation:tmcw-shine 2.6s ease-in-out infinite}',
    '.tmcw-co:after{content:attr(data-label) "  →"}',
    '.tmcw-co:hover{filter:brightness(1.05)}.tmcw-co:active{transform:scale(.98)}',
    '.tmcw-co .tmcw-lk{display:inline-grid;place-items:center}.tmcw-co .tmcw-lk svg{width:17px;height:17px}',
    '.tmcw-pay span{border-radius:8px;height:28px}',
    '.tmcw-empty svg{width:64px;height:64px;color:var(--tmcw-btn);padding:14px;border-radius:22px;background:color-mix(in srgb,var(--tmcw-btn) 10%,var(--tmcw-card));animation:tmcw-bob 2.4s ease-in-out infinite}',
    '.tmcw-empty h3{font:600 20px var(--tmcw-h)}',
    '.tmcw-empty a{background:var(--tmcw-grad);box-shadow:0 12px 24px -12px var(--tmcw-btn)}',
    '.tmcw-toast{border-radius:12px;background:var(--tmcw-text);box-shadow:0 14px 30px -12px rgba(0,0,0,.5)}',
    /* ---- compact (Nov 2026): smaller and tighter everywhere, combo offers as 3 small tiles in one row */
    '.tmcw-hd{padding:9px 10px 9px 12px;font-size:16px}.tmcw-hd .tmcw-hb{gap:8px}',
    '.tmcw-hd .tmcw-hi{width:32px;height:32px;border-radius:10px}.tmcw-hd .tmcw-hi svg{width:17px;height:17px}',
    '.tmcw-hd .tmcw-hc{min-width:18px;height:18px;line-height:18px;font-size:10px;top:-5px;right:-6px}',
    '.tmcw-x{width:32px;height:32px;border-radius:10px}',
    '.tmcw-strip{font-size:11px;padding:6px 10px}',
    '.tmcw-prog.is-done{margin:8px 10px 0;padding:5px 10px;font-size:11.5px;border-radius:10px}.tmcw-prog.is-done svg{width:14px;height:14px}',
    '.tmcw-prog.is-one{margin:8px 10px 0;padding:8px 12px 9px}.tmcw-pmsg{font-size:12px}',
    '.tmcw-card{margin:8px 10px}',
    '.tmcw-cb{margin:8px 10px;padding:8px 10px;gap:8px}',
    '.tmcw-cb .tmcw-cbi{font-size:19px}',
    '.tmcw-cb .tmcw-cbt{font-size:11.5px;line-height:1.3}.tmcw-cb .tmcw-cbt b{font-size:12px}.tmcw-cb .tmcw-cbt small{font-size:10.5px;margin-top:1px}',
    '.tmcw-cb .tmcw-bd-bar{margin-top:5px}.tmcw-bd-bar i{height:5px}',
    '.tmcw-cbb{font-size:11px;padding:7px 9px;border-radius:10px}',
    '.tmcw-line{padding:9px 10px;gap:10px}',
    '.tmcw-img{width:min(var(--tmcw-img),62px);height:min(var(--tmcw-img),62px);border-radius:11px}.tmcw-img img{border-radius:10px}',
    '.tmcw-img[data-n]:after{min-width:18px;height:18px;line-height:18px;font-size:10px;top:-6px;right:-6px}',
    '.tmcw-nm{font-size:12.5px}.tmcw-pr{font-size:14px}.tmcw-var,.tmcw-pp{font-size:11px}',
    '.tmcw-act{margin-top:4px;gap:8px}.tmcw-q button{width:26px;height:24px;font-size:15px}.tmcw-q span{min-width:22px;font-size:13px}.tmcw-rm{width:28px;height:28px}.tmcw-rm svg{width:15px;height:15px}',
    '.tmcw-dh{padding:9px 12px 0}.tmcw-dh b{font-size:13.5px}.tmcw-dh b:before{font-size:13px}.tmcw-dh small{font-size:10.5px}',
    '.tmcw-why{margin:6px 10px 0;padding:6px 9px;font-size:11px;border-radius:10px}',
    '.tmcw-dg{display:flex;flex-wrap:wrap;gap:6px;padding:12px 10px 10px}',
    '.tmcw-dc{flex:1 1 calc(33.333% - 6px);flex-direction:column;align-items:center;text-align:center;gap:4px;padding:12px 4px 7px;border-radius:13px;min-width:0}',
    '.tmcw-dc:hover{transform:translateY(-1px)}',
    '.tmcw-dq{width:38px;height:38px;border-radius:11px}.tmcw-dq b{font-size:16px}.tmcw-dq small{font-size:8.5px;margin-top:1px}',
    '.tmcw-dm{width:100%}.tmcw-dm .t{display:none}.tmcw-dm .e{font-size:9.5px;margin-top:0}',
    '.tmcw-dm .p{flex-direction:column;align-items:center;gap:0;margin-top:0}.tmcw-dm .p b{font-size:15px;line-height:1.1}.tmcw-dm .p s{font-size:10px}',
    '.tmcw-dv span{font-size:9.5px;padding:2px 6px}',
    '.tmcw-dc .tmcw-tag{top:-8px;right:auto;left:50%;transform:translateX(-50%);font-size:8px;padding:2px 6px;white-space:nowrap}',
    '.tmcw-sec{padding:6px 10px 2px}.tmcw-sec h4{font-size:13.5px;margin:2px 2px 7px}',
    '.tmcw-ups{gap:8px;padding:1px 1px 8px}',
    '.tmcw-u{flex:0 0 104px;width:104px;padding:6px;border-radius:13px;gap:3px}.tmcw-u .tmcw-ui{border-radius:10px}',
    '.tmcw-u .tmcw-un{font-size:11px}.tmcw-u .tmcw-up{font-size:12.5px}.tmcw-u .tmcw-up s{font-size:10px}',
    '.tmcw-ub{padding:6px;font-size:10.5px;border-radius:9px}',
    '.tmcw-cp{padding:8px 12px}.tmcw-cph{font-size:13px}.tmcw-cpr{margin-top:8px}.tmcw-cpr input{padding:8px 10px}',
    '.tmcw-of{padding:9px 12px}.tmcw-of .tmcw-oi{width:28px;height:28px}',
    '.tmcw-ft{padding:9px 14px calc(10px + env(safe-area-inset-bottom,0px));border-radius:18px 18px 0 0}',
    '.tmcw-tot span:first-child{font-size:13px}.tmcw-tot span:last-child{font-size:19px}',
    '.tmcw-chips{margin:4px 0 7px}.tmcw-chip{font-size:10.5px;padding:2px 8px}',
    '.tmcw-sv{padding:5px 10px;font-size:11.5px;margin-bottom:6px;border-radius:10px}',
    '.tmcw-co{min-height:44px;padding:9px 14px;font-size:16px;border-radius:min(var(--tmcw-br),14px)}.tmcw-co .tmcw-lk svg{width:15px;height:15px}',
    '.tmcw-pay{margin-top:6px;gap:5px}.tmcw-pay span{height:22px;min-width:32px;padding:0 4px;border-radius:6px}.tmcw-pay svg{max-height:14px;width:auto}',
    '.tmcw-foot{margin-top:5px;font-size:10.5px}',
    /* ---- extra small offers (Nov 2026): push box and combo tiles take about half the height */
    '.tmcw-cb{margin:6px 10px;padding:6px 8px;gap:7px;border-width:1px}',
    '.tmcw-cb .tmcw-cbi{font-size:15px}',
    '.tmcw-cb .tmcw-cbt b{font-size:11px;line-height:1.25;font-weight:700}.tmcw-cb .tmcw-cbt small{font-size:9.5px;margin-top:0}',
    '.tmcw-cb .tmcw-bd-bar{margin-top:4px}.tmcw-bd-bar i{height:4px}',
    '.tmcw-cbb{font-size:10px;padding:5px 8px;border-radius:8px;line-height:1.2}',
    '.tmcw-dh{padding:7px 10px 0}.tmcw-dh b{font-size:12.5px}.tmcw-dh b:before{font-size:12px}.tmcw-dh small{font-size:9.5px}',
    '.tmcw-dg{gap:5px;padding:10px 8px 8px}',
    '.tmcw-dc{flex:1 1 calc(33.333% - 5px);gap:2px;padding:9px 3px 5px;border-radius:11px;border-width:1px}',
    '.tmcw-dq{width:auto;height:auto;flex-direction:row;align-items:baseline;gap:2px;padding:2px 7px;border-radius:7px;box-shadow:none}',
    '.tmcw-dq b{font-size:12.5px}.tmcw-dq small{font-size:9px;margin-top:0}',
    '.tmcw-dm .p b{font-size:13.5px}.tmcw-dm .p s{font-size:9px}.tmcw-dm .e{display:none}',
    '.tmcw-dv span{font-size:8.5px;padding:1px 5px}',
    '.tmcw-dc .tmcw-tag{top:-7px;font-size:7px;padding:1px 5px}',
    '.tmcw-prog.is-one{margin:6px 10px 0;padding:6px 10px 7px}.tmcw-prog.is-one .tmcw-pmsg{font-size:11px;margin:0}.tmcw-prog.is-one .tmcw-track{height:5px;margin-top:4px}.tmcw-prog.is-one .tmcw-fill{border-radius:5px}',
    '.tmcw-dh{display:flex;align-items:baseline;flex-wrap:wrap;gap:0 6px}.tmcw-dh b:before{margin-right:-2px}',
    /* ---- price ladder design (Nov 2026): one combo card, small pick cards, coupon line, trust row, simple footer */
    '.tmcw-lad{padding:9px 10px 9px}',
    '.tmcw-lh{display:flex;justify-content:space-between;align-items:center;margin-bottom:7px}.tmcw-lh b{font:600 13.5px var(--tmcw-h,inherit)}.tmcw-lh span{color:#0e8a4a;font-size:11px;font-weight:800}',
    '.tmcw-lz{display:flex;gap:4px;margin-bottom:10px}.tmcw-lz button{flex:1;border:1px solid var(--tmcw-line);background:#fff;border-radius:99px;padding:3px 2px;font:700 11px inherit;font-family:inherit;color:var(--tmcw-muted);cursor:pointer;transition:background .2s,color .2s}',
    '.tmcw-lz button.on{background:var(--tmcw-text);color:#fff;border-color:var(--tmcw-text)}',
    '.tmcw-lst{display:flex;justify-content:space-between;position:relative;margin:0 8px}',
    '.tmcw-lst:before,.tmcw-lf{content:"";position:absolute;left:11px;right:11px;top:10px;height:4px;border-radius:4px;background:var(--tmcw-track,#f1e4d8)}',
    '.tmcw-lf{right:auto;background:var(--tmcw-grad);z-index:1;transition:width .7s cubic-bezier(.3,1.2,.5,1)}',
    '.tmcw-ls{position:relative;z-index:2;text-align:center;width:54px;margin:0 -16px}',
    '.tmcw-ls i{display:grid;place-items:center;margin:0 auto;width:24px;height:24px;border-radius:50%;background:#fff;border:2px solid #e9d6c6;font-style:normal;font-weight:700;font-size:11px;color:#a99a8c;transition:all .4s}',
    '.tmcw-ls.on i{background:var(--tmcw-grad);border-color:transparent;color:#fff;transform:scale(1.08)}',
    '.tmcw-ls.nx i{border-color:#ff7a2f;animation:tmcw-ring 1.4s infinite}@keyframes tmcw-ring{50%{box-shadow:0 0 0 5px rgba(255,122,47,.2)}}',
    '.tmcw-ls.goal.on i{background:#0e8a4a}',
    '.tmcw-shp{display:flex;justify-content:space-between;font-size:13px;color:var(--tmcw-muted,#7a6e64);margin:0 0 4px}',
    '.tmcw-ls small{display:block;font-size:9.5px;color:var(--tmcw-muted);margin-top:3px;line-height:1.1}.tmcw-ls small b{display:block;color:var(--tmcw-text);font-size:11px}',
    '.tmcw-ls.goal small b{color:#c94c0a}.tmcw-lad.won .tmcw-ls.goal small b{color:#0e8a4a}',
    '.tmcw-lad.many .tmcw-ls{width:46px;margin:0 -13px}.tmcw-lad.many .tmcw-ls small b{font-size:9.5px}.tmcw-lad.many .tmcw-ls i{width:22px;height:22px;font-size:10px}',
    '.tmcw-lm{display:block;width:100%;margin-top:9px;border:0;font:inherit;font-size:11.5px;font-weight:700;text-align:center;background:#fff1e6;color:var(--tmcw-text);border-radius:9px;padding:6px;cursor:pointer}',
    '.tmcw-lm em{font-style:normal;color:#c94c0a}.tmcw-lad.won .tmcw-lm{background:#e5f7ec;color:#0e8a4a;cursor:default}',
    '.tmcw-pick{background:var(--tmcw-card);border:1px solid var(--tmcw-line);border-radius:var(--tmcw-r);margin:8px 10px;padding:9px 10px}',
    '.tmcw-pick h4{display:flex;justify-content:space-between;align-items:center;font-size:13px;margin:0 0 7px}.tmcw-pick h4 small{font-size:10.5px;color:var(--tmcw-muted);font-weight:600}',
    '.tmcw-pick .tmcw-ups{gap:6px;padding:0 0 2px}',
    '.tmcw-pick .tmcw-u{flex:0 0 84px;width:84px;padding:5px;border-radius:11px;gap:2px;box-shadow:none;background:#fffcf9}',
    '.tmcw-pick .tmcw-ui{border-radius:8px;height:60px;aspect-ratio:auto}.tmcw-pick .tmcw-ui img{height:100%;object-fit:cover}.tmcw-pick .tmcw-off,.tmcw-pick .tmcw-up s{display:none}',
    '.tmcw-pick .tmcw-un{font-size:10.5px;-webkit-line-clamp:1;min-height:0}.tmcw-pick .tmcw-up{font-size:12px;margin:0}',
    '.tmcw-pick .tmcw-ub{padding:5px 4px;font-size:11px;border-radius:8px}',
    '.tmcw-body>.tmcw-card:has(.tmcw-cp){background:transparent;border:0;box-shadow:none;padding:0}',
    '.tmcw-cp{border:1px dashed #e9cdb3;background:var(--tmcw-card);border-radius:11px;padding:0}',
    '.tmcw-cph{padding:8px 11px!important;font-size:12px!important}.tmcw-cph span:before{content:"🏷️ ";}',
    '.tmcw-cp .tmcw-cpr,.tmcw-cp .tmcw-msg,.tmcw-cp .tmcw-ap{margin:0 10px 9px}',
    '.tmcw-of{display:none!important}',
    '.tmcw-trust{display:flex;margin:8px 10px 10px;padding:8px 4px;background:var(--tmcw-card);border:1px solid var(--tmcw-line);border-radius:14px}',
    '.tmcw-trust span{flex:1;text-align:center;font-size:9.5px;font-weight:700;color:var(--tmcw-muted);line-height:1.15}',
    '.tmcw-trust i{display:grid;place-items:center;width:28px;height:28px;margin:0 auto 3px;border-radius:9px;background:#fff1e6;font-style:normal;font-size:14px;animation:tmcw-fl 3s ease-in-out infinite}',
    '.tmcw-trust span:nth-child(2) i{animation-delay:.4s}.tmcw-trust span:nth-child(3) i{animation-delay:.8s}.tmcw-trust span:nth-child(4) i{animation-delay:1.2s}',
    '@keyframes tmcw-fl{50%{transform:translateY(-2px)}}',
    '.tmcw-chips,.tmcw-pay,.tmcw-ft .tmcw-tr,.tmcw-foot,.tmcw-sv{display:none!important}',
    '.tmcw-ft{padding-top:10px}.tmcw-co{margin-top:8px}',
    '.tmcw-was{font-size:12px;font-weight:400;color:var(--tmcw-muted);margin-right:6px;font-family:inherit}',
    '.tmcw--gel .tmcw-trust i{background:#e3f3ff}',
    /* ---- shower gel shop: aqua / navy / sunny yellow, same shapes */
    '.tmcw--gel{--tmcw-bg:#eaf7f5 !important;--tmcw-card:#fff !important;--tmcw-text:#0b3b33 !important;--tmcw-muted:#4f6f69 !important;--tmcw-line:#cfe9e4 !important;--tmcw-hbg:linear-gradient(180deg,#dff3fb,#eaf7f5) !important;--tmcw-htx:#0b3b33 !important;--tmcw-bar:#2f7bf6 !important;--tmcw-track:#d6ecf2 !important;--tmcw-btn:#0b4a3a !important;--tmcw-btx:#fff !important;--tmcw-abg:#0b4a3a !important;--tmcw-atx:#fff !important;--tmcw-chb:#fff3b0 !important;--tmcw-chx:#5a4600 !important;--tmcw-sbg:#0f2f45 !important;--tmcw-stx:#bfefff !important;--tmcw-grad:linear-gradient(135deg,#1f7a62,#0b4a3a) !important}',
    '.tmcw--gel .tmcw-hd{background:var(--tmcw-hbg)}',
    '.tmcw--gel .tmcw-hi{background:#fff3b0!important;color:#0b4a3a!important}',
    '.tmcw--gel .tmcw-hc{background:#2f7bf6!important}',
    '.tmcw--gel .tmcw-card,.tmcw--gel .tmcw-prog.is-one{border:2px solid #0b4a3a;box-shadow:3px 4px 0 #0b4a3a}',
    '.tmcw--gel .tmcw-fill{background:linear-gradient(90deg,#5fb3ff,#2f7bf6)}',
    '.tmcw--gel .tmcw-co{color:#ffe15a;box-shadow:0 14px 28px -12px rgba(11,74,58,.8)}',
    '.tmcw--gel .tmcw-q button{color:#0b4a3a}',
    '.tmcw--gel .tmcw-empty a{background:#0b4a3a}',
    'html.tmcw-lock #tmphBar,html.tmcw-lock .tmph-pill-wrap,html.tmcw-lock .wa-btn,html.tmcw-lock .sticky-add-to-cart__bar{visibility:hidden!important}',
    'html.tmcw-lock,html.tmcw-lock body{overflow:hidden!important}',
    'cart-drawer-component dialog{display:none!important}',
    '@media(max-width:560px){.tmcw-dr{width:100%}}',
    '@media(prefers-reduced-motion:reduce){.tmcw-dr,.tmcw-ov,.tmcw-fill{transition:none}.tmcw *,.tmcw *:before,.tmcw *:after{animation:none!important}}'
  ].join('\n');

  // ------------------------------------------------------------------ small helpers
  function esc(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }
  function money(p) { return '₹' + (Number(p) / 100).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function rupees(p) { return '₹' + Math.ceil(Number(p) / 100).toLocaleString('en-IN'); }
  function tpl(s, v) { return String(s || '').replace(/\{(\w+)\}/g, function (m, k) { return v[k] != null ? v[k] : m; }); }
  function props(it) {
    var o = it.properties, out = [];
    if (o && typeof o === 'object') {
      Object.keys(o).forEach(function (k) { if (k.charAt(0) !== '_' && o[k] !== '' && o[k] != null) { out.push(esc(k) + ': ' + esc(o[k])); } });
    }
    return out;
  }
  function safeLink(u) { return /^(\/(?!\/)|https:\/\/|tel:)/i.test(u || '') ? u : ''; }

  function cssVars(c) {
    var d = c.design, w = { slim: '360px', normal: '410px', wide: '480px' }[d.width] || '410px';
    var v = {
      '--tmcw-font': c.fontCss || 'inherit', '--tmcw-w': w, '--tmcw-ov': (d.overlay / 100).toFixed(2), '--tmcw-r': d.radius + 'px', '--tmcw-br': d.btn_radius + 'px',
      '--tmcw-bg': d.bg, '--tmcw-card': d.card, '--tmcw-text': d.text, '--tmcw-muted': d.muted, '--tmcw-line': d.line,
      '--tmcw-hbg': d.head_bg, '--tmcw-htx': d.head_text, '--tmcw-bar': d.bar, '--tmcw-track': d.bar_track,
      '--tmcw-btn': d.btn_bg, '--tmcw-btx': d.btn_text, '--tmcw-abg': d.add_bg, '--tmcw-atx': d.add_text,
      '--tmcw-chb': d.chip_bg, '--tmcw-chx': d.chip_text, '--tmcw-sbg': c.strip.bg, '--tmcw-stx': c.strip.color,
      '--tmcw-img': c.items.image + 'px'
    };
    return Object.keys(v).map(function (k) { return k + ':' + v[k]; }).join(';');
  }

  function ensureStyle(c) {
    if (!document.getElementById('tmcw-style')) {
      var st = document.createElement('style'); st.id = 'tmcw-style'; st.textContent = CSS; document.head.appendChild(st);
    }
    var cu = document.getElementById('tmcw-custom');
    if (c.custom_css) {
      if (!cu) { cu = document.createElement('style'); cu.id = 'tmcw-custom'; document.head.appendChild(cu); }
      cu.textContent = c.custom_css;
    } else if (cu) { cu.remove(); }
    if (c.fontUrl && !document.querySelector('link[data-tmcw-font]')) {
      var l = document.createElement('link'); l.rel = 'stylesheet'; l.href = c.fontUrl; l.setAttribute('data-tmcw-font', '1'); document.head.appendChild(l);
    }
  }

  // ------------------------------------------------------------------ drawing
  function progress(c, cart) {
    var P = c.progress; if (!P.on || !P.tiers.length) { return { html: '', reached: 0 }; }
    var sub = cart.total_price, tiers = P.tiers, lastAmt = tiers[tiers.length - 1].amount * 100, next = null, reached = 0;
    tiers.forEach(function (t) { if (sub >= t.amount * 100) { reached++; } else if (!next) { next = t; } });
    var msg = next ? tpl(next.before, { left: rupees(next.amount * 100 - sub), amount: rupees(next.amount * 100) }) : tiers[tiers.length - 1].after;
    if (!next && tiers.length > 1) { msg = tiers[tiers.length - 1].after; }
    var pct = Math.min(100, sub / lastAmt * 100);
    if (!next) {   // every reward reached: one small green line instead of the big bar
      var last = tiers[tiers.length - 1];
      return { reached: reached, html: '<div class="tmcw-prog is-done" role="status">' + (ICONS[last.icon] || ICONS.truck) + '<span>' + esc(msg) + '</span></div>' };
    }
    var mk = tiers.map(function (t, i) {
      var pos = t.amount * 100 / lastAmt * 100, last = i === tiers.length - 1;
      return '<span class="tmcw-mk' + (sub >= t.amount * 100 ? ' is-on' : '') + (last ? ' is-last' : '') + '" style="left:' + pos + '%"><b>' + rupees(t.amount * 100) + '</b>' + (ICONS[t.icon] || ICONS.truck) + '<i>' + esc(t.label) + '</i></span>';
    }).join('');
    if (tiers.length === 1) {
      return { reached: reached, html: '<div class="tmcw-prog is-one"><div class="tmcw-pmsg" role="status">' + esc(msg) + '</div><div class="tmcw-track"><div class="tmcw-fill" style="width:' + pct + '%"></div></div></div>' };
    }
    return { reached: reached, html: '<div class="tmcw-prog"><div class="tmcw-pmsg" role="status">' + esc(msg) + '</div><div class="tmcw-track"><div class="tmcw-fill" style="width:' + pct + '%"></div>' + mk + '</div><div class="tmcw-sp"></div></div>' };
  }

  // combo push (bundle deals): "Add 1 more perfume and unlock ..." with a button to the products, or "Combo unlocked!"
  function bundleBlock(c, cart, extra) {
    var B = cart.tm_bundle, M = c.combo || { on: true };
    if (!M.on || !B || (!(B.applied || []).length && !B.hint)) { return { html: '', n: 0 }; }
    var h = '', n = 0;
    if (B.applied.length) {
      B.applied.forEach(function (a) { n += a.times; });
      var names = B.applied.map(function (a) { return a.title + (a.times > 1 ? ' × ' + a.times : ''); }).join(' + ');
      h += '<div class="tmcw-cb is-on"><span class="tmcw-cbi">🎉</span><div class="tmcw-cbt"><b>' + esc(tpl(M.unlocked, { title: names, saving: money(B.saving) })) + '</b></div><strong>−' + money(B.saving) + '</strong></div>';
    }
    if (B.hint) {
      var H = B.hint, segs = '', v = { missing: H.missing, noun: H.noun + (H.missing > 1 && !/s$/i.test(H.noun) ? 's' : ''), title: H.title, saving: rupees(H.saving_est || 0) };
      for (var i = 0; i < H.need; i++) { segs += '<i class="' + (i < H.have ? 'on' : (i === H.have ? 'nx' : '')) + '"></i>'; }
      var btn = M.button && extra.upsell && extra.upsell.length ? '<button type="button" class="tmcw-cbb" data-act="pick">' + esc(tpl(M.button, { noun: H.noun })) + '</button>' : '';
      h += '<div class="tmcw-cb"><span class="tmcw-cbi">🔥</span><div class="tmcw-cbt"><b>' + esc(tpl(M.push, v)) + '</b>' + (H.saving_est ? '<small>Save about ' + esc(v.saving) + '</small>' : '') +
        '<div class="tmcw-bd-bar" role="img" aria-label="' + H.have + ' of ' + H.need + ' added">' + segs + '</div></div>' + btn + '</div>';
    }
    return { html: h, n: n };
  }

  // combo offers as cards: "6 × 20ml  ₹2,170  ₹2,994  just ₹362 each  Save ₹824"; the best saving gets a "BEST DEAL" tag
  function dealsBlock(c, cart, extra) {
    var M = c.combo || {}, D = extra.deals || [];
    if (!M.on || !M.deals_on || !D.length) { return ''; }
    var B = cart.tm_bundle || {}, on = {}, near = B.hint ? B.hint.deal_id : 0, anyOn = (B.applied || []).length > 0;
    (B.applied || []).forEach(function (a) { on[a.id] = true; });
    var R = function (n) { return '₹' + Math.round(n).toLocaleString('en-IN'); };
    var best = 0, bestPct = 0;
    D.forEach(function (d) { var x = d.box; if (x && x.was > x.price) { var pc = (x.was - x.price) / x.was; if (pc > bestPct) { bestPct = pc; best = d.id; } } });
    // nudge for a one-bottle cart: "Just ₹971 more gets you 6 perfumes (₹362 each)"
    var why = '';
    if (!anyOn && !B.hint) {
      var sub = cart.total_price / 100, pick = null;
      D.forEach(function (d) { var x = d.box; if (x && x.price > sub && x.qty > cart.item_count && (!pick || x.price < pick.box.price)) { pick = d; } });
      if (pick) { why = '<div class="tmcw-why">💡 Why buy ' + cart.item_count + '? Just <b>' + R(pick.box.price - sub) + ' more</b> gets you <b>' + pick.box.qty + ' perfumes</b> (' + esc(pick.box.size) + ') at ' + R(pick.box.each) + ' each.</div>'; }
    }
    return '<div class="tmcw-card" data-deals><div class="tmcw-dh"><b>' + esc(M.deals_title) + '</b>' + (M.deals_sub ? '<small>' + esc(M.deals_sub) + '</small>' : '') + '</div>' + why + '<div class="tmcw-dg">' + D.map(function (d) {
      var x = d.box, st = on[d.id] ? 'is-on' : (d.id === best ? 'is-best' : '');
      var tag = on[d.id] ? '<i class="tmcw-tag">APPLIED ✓</i>' : (d.id === near ? '<i class="tmcw-tag" style="background:#a8541c">ALMOST THERE</i>' : (d.id === best ? '<i class="tmcw-tag">BEST DEAL</i>' : ''));
      if (!x) {
        return '<button type="button" class="tmcw-dc ' + st + '" data-act="pick">' + tag + '<span class="tmcw-dq"><b>🎁</b></span><span class="tmcw-dm"><span class="t" style="white-space:normal">' + esc(d.title) + '</span></span></button>';
      }
      var save = x.was > x.price ? x.was - x.price : 0;
      return '<button type="button" class="tmcw-dc ' + st + '" data-act="pick" aria-label="' + esc(d.title) + '">' + tag +
        '<span class="tmcw-dq"><b>' + x.qty + '</b><small>× ' + esc(x.size) + '</small></span>' +
        '<span class="tmcw-dm"><span class="t">Any ' + x.qty + ' perfumes · ' + esc(x.size) + ' each</span><span class="p"><b>' + R(x.price) + '</b>' + (x.was ? '<s>' + R(x.was) + '</s>' : '') + '</span><span class="e">Just ' + R(x.each) + ' per bottle</span></span>' +
        (save ? '<span class="tmcw-dv"><span>Save ' + R(save) + '</span></span>' : '') + '</button>';
    }).join('') + '</div></div>';
  }

  // price ladder (Nov 2026): ONE combo card. Size buttons (6×20ml / 4×50ml / 3×100ml) and steps 1 → 2 → 3 → 🎁 that light up;
  // each step shows what that many bottles cost, the last step the combo price. Replaces the push box and the combo tiles.
  function ladderBlock(c, cart, extra, ui) {
    var M = c.combo || {}, D = (extra.deals || []).filter(function (d) { return d.box && d.box.qty > 1; });
    if (!M.on || !D.length) { return ''; }
    var B = cart.tm_bundle || {}, on = {}, H = B.hint || null;
    (B.applied || []).forEach(function (a) { on[a.id] = true; });
    var R = function (n) { return '₹' + Math.round(n).toLocaleString('en-IN'); };
    var ml = function (s) { var m = String(s || '').match(/(\d+)\s*ml/i); return m ? m[1] : ''; };
    var have = function (d) {
      if (on[d.id]) { return d.box.qty; }
      if (H && H.deal_id === d.id) { return H.have; }
      var want = ml(d.box.size), n = 0;
      cart.items.forEach(function (it) { if (want && ml(it.variant_title || it.title) === want) { n += it.quantity; } });
      return n;
    };
    var sel = null;
    D.forEach(function (d) { if (ui.deal === d.id) { sel = d; } });
    if (!sel) { D.forEach(function (d) { if (!sel && on[d.id]) { sel = d; } }); }
    if (!sel && H) { D.forEach(function (d) { if (!sel && d.id === H.deal_id) { sel = d; } }); }
    if (!sel) { var most = -1; D.forEach(function (d) { var n = have(d); if (n > most) { most = n; sel = d; } }); }
    var x = sel.box, n = Math.min(have(sel), x.qty), won = !!on[sel.id], one = x.was > x.price ? x.was / x.qty : x.each;
    var save = x.was > x.price ? x.was - x.price : 0, left = Math.max(1, x.qty - n);
    var tabs = D.length > 1 ? '<div class="tmcw-lz">' + D.map(function (d) { return '<button type="button" data-act="deal" data-id="' + d.id + '" class="' + (d.id === sel.id ? 'on' : '') + '" aria-pressed="' + (d.id === sel.id) + '">' + d.box.qty + '×' + esc(d.box.size) + '</button>'; }).join('') + '</div>' : '';
    var st = '';
    for (var i = 1; i <= x.qty; i++) {
      var goal = i === x.qty, done = won || i <= n;
      st += '<div class="tmcw-ls' + (done ? ' on' : '') + (!won && i === n + 1 ? ' nx' : '') + (goal ? ' goal' : '') + '"><i>' + (goal ? (won ? '✓' : '🎁') : i) + '</i><small><b>' + R(goal ? x.price : i * one) + '</b>' + (goal ? 'combo' : '') + '</small></div>';
    }
    var w = x.qty > 1 ? Math.max(0, Math.min(1, ((won ? x.qty : n) - 1) / (x.qty - 1))) : 0;
    var msg = won ? '🎉 Combo applied! You saved ' + rupees(B.saving || 0) : 'Add <em>' + left + ' more</em> → pay only <em>' + R(x.price) + '</em> for ' + x.qty;
    return '<div class="tmcw-card tmcw-lad' + (won ? ' won' : '') + (x.qty > 4 ? ' many' : '') + '" data-deals><div class="tmcw-lh"><b>Combo deal</b>' + (save ? '<span>Save ' + R(save) + '</span>' : '') + '</div>' + tabs +
      '<div class="tmcw-lst" role="img" aria-label="' + (won ? x.qty : n) + ' of ' + x.qty + ' added"><span class="tmcw-lf" style="width:calc(' + (w * 100).toFixed(1) + '% - ' + Math.round(w * 22) + 'px)"></span>' + st + '</div>' +
      '<button type="button" class="tmcw-lm" data-act="pick">' + msg + '</button></div>';
  }

  function lines(c, cart, ui) {
    var I = c.items;
    return '<div class="tmcw-card">' + cart.items.map(function (it, n) {
      var ps = I.show_props ? props(it) : [], img = it.image ? '<img src="' + esc(it.image) + '" alt="" loading="lazy">' : '';
      var q = '<div class="tmcw-q' + (I.qty_style === 'box' ? ' tmcw-q--box' : '') + '"><button type="button" data-act="dec" data-key="' + esc(it.key) + '" data-q="' + it.quantity + '" aria-label="Decrease quantity"' + (ui.busy ? ' disabled' : '') + '>−</button><span aria-live="polite">' + it.quantity + '</span><button type="button" data-act="inc" data-key="' + esc(it.key) + '" data-q="' + it.quantity + '" aria-label="Increase quantity"' + (ui.busy ? ' disabled' : '') + '>+</button></div>';
      var rm = '<button type="button" class="tmcw-rm" data-act="rm" data-key="' + esc(it.key) + '" aria-label="Remove ' + esc(it.product_title || it.title) + '">' + (I.remove === 'text' ? 'Remove' : ICONS.trash) + '</button>';
      // the FREE combo item (chain) of a complete box: no remove and no -/+ (it goes with the combo)
      // owner, 28 Nov 2026: the combo chain shows only "Combo item" (no FREE words): no -/+, no remove, it goes with the combo
      var cg = it.combo_gift && it.quantity <= it.combo_gift;
      if (cg) { q = ''; rm = ''; }
      return '<div class="tmcw-line"><a class="tmcw-img"' + (it.quantity > 1 ? ' data-n="' + it.quantity + '"' : '') + ' href="' + esc(it.url || '#') + '" tabindex="-1">' + img + '</a><div class="tmcw-info"><div class="tmcw-top"><a class="tmcw-nm" href="' + esc(it.url || '#') + '">' + esc(String(it.product_title || it.title).replace(/\s*\|\s*TMPerfumehouse\s*$/i, '')) + '</a><span class="tmcw-pr">' + (it.final_line_price === 0 && it.line_price > 0 ? '' : money(it.final_line_price)) + (it.final_line_price < it.line_price ? '<s>' + money(it.line_price) + '</s>' : '') + '</span></div>' +
        (cg || it.total_discount > 0 ? '<div class="tmcw-bt">' + ICONS.check + (cg || it.final_line_price === 0 ? ' Combo item' : ' Bundle price') + '</div>' : '') +
        (I.show_variant && it.variant_title ? '<div class="tmcw-var">' + esc(it.variant_title) + '</div>' : '') +
        (ps.length ? '<div class="tmcw-pp">' + ps.join(' · ') + '</div>' : '') + (q + rm ? '<div class="tmcw-act">' + q + rm + '</div>' : '') + '</div></div>';
    }).join('') + '</div>';
  }

  function upsellCards(c, list, btnText) {
    var U = c.upsell || {};
    return list.map(function (p) {
      var href = '/products/' + esc(p.handle), quick = U.quick_add !== false;
      var btn = p.options && !quick ? '<a class="tmcw-ub" href="' + href + '">VIEW</a>' : '<button type="button" class="tmcw-ub" data-act="add" data-vid="' + p.variant_id + '">' + esc(btnText) + '</button>';
      var off = p.compare && p.compare > p.price ? Math.round((1 - p.price / p.compare) * 100) : 0;
      return '<div class="tmcw-u"><a class="tmcw-ui" href="' + href + '" tabindex="-1">' + (p.image ? '<img src="' + esc(p.image) + '" alt="" loading="lazy">' : '') + (off ? '<span class="tmcw-off">' + off + '% OFF</span>' : '') + '</a><a class="tmcw-un" href="' + href + '">' + esc(String(p.title).replace(/\s*\|\s*TMPerfumehouse\s*$/i, '')) + '</a>' + '<div class="tmcw-up">' + rupees(p.price) + (p.compare && p.compare > p.price ? '<s>' + money(p.compare) + '</s>' : '') + '</div>' + btn + '</div>';
    }).join('');
  }

  // the shower gel shop (its own header, Shopify template "originals"): own colours, no perfume combo offers or perfume suggestions
  function gelShop() { return !!document.querySelector('[class^="header-original"],[class*=" header-original"]'); }

  function build(c, cart, extra, ui) {
    var gel = gelShop();
    if (gel) { c = Object.assign({}, c, { combo: Object.assign({}, c.combo || {}, { on: false }), upsell: Object.assign({}, c.upsell || {}, { on: false }) }); }
    var empty = !cart.items.length, h = '';
    var count = cart.item_count;
    var title = count === 1 ? c.header.title_one : tpl(c.header.title, { count: count });
    h += '<div class="tmcw-hd"><span class="tmcw-hb"><span class="tmcw-hi" aria-hidden="true">' + ICONS.bag + (count ? '<span class="tmcw-hc">' + count + '</span>' : '') + '</span><span id="tmcw-ttl">' + esc(empty ? c.header.title_empty : title) + '</span></span><button type="button" class="tmcw-x" data-act="close" aria-label="Close">' + ICONS.close + '</button></div>';
    if (c.strip.on && c.strip.text) {
      var lk = safeLink(c.strip.link);
      h += lk ? '<a class="tmcw-strip" href="' + esc(lk) + '"' + (lk.indexOf('https://') === 0 ? ' target="_blank" rel="noopener"' : '') + '>' + esc(c.strip.text) + '</a>' : '<div class="tmcw-strip">' + esc(c.strip.text) + '</div>';
    }
    h += '<div class="tmcw-body' + (ui.busy ? ' tmcw-busy' : '') + '">';
    if (empty) {
      h += '<div class="tmcw-empty">' + ICONS.bag + '<h3>' + esc(c.empty.text) + '</h3>' + (c.empty.sub ? '<p>' + esc(c.empty.sub) + '</p>' : '') + '<a href="' + esc(safeLink(c.empty.link) || '/') + '" data-shop>' + esc(c.empty.button) + '</a></div>';
      if (c.empty.show_products && extra.upsell && extra.upsell.length) {
        h += '<div class="tmcw-sec"><h4>' + esc(c.upsell.title) + '</h4><div class="tmcw-ups">' + upsellCards(c, extra.upsell, c.upsell.add) + '</div></div>';
      }
      h += '</div>';
      return { html: h, reached: 0, total: 0 };
    }
    var pg = progress(c, cart);
    var bd = bundleBlock(c, cart, extra);
    h += pg.html + lines(c, cart, ui) + ladderBlock(c, cart, extra, ui);   // one combo card (the push box and tiles are no longer shown)
    if (c.items.note) {
      h += '<div class="tmcw-note"><label for="tmcw-note">' + esc(c.items.note_label) + '</label><textarea id="tmcw-note" data-note maxlength="300">' + esc(ui.note != null ? ui.note : (cart.note || '')) + '</textarea></div>';
    }
    if (c.upsell.on && extra.upsell && extra.upsell.length) {
      var hinted = c.combo && c.combo.on && cart.tm_bundle && cart.tm_bundle.hint;
      var ladOn = c.combo && c.combo.on && (extra.deals || []).length, wonAny = cart.tm_bundle && (cart.tm_bundle.applied || []).length;
      h += '<div class="tmcw-sec tmcw-pick" data-ups><h4>' + esc(ladOn ? (wonAny ? 'Add more perfumes' : 'Pick your next perfume') : (hinted ? c.combo.ups_title : c.upsell.title)) + (ladOn ? '<small>swipe →</small>' : '') + '</h4><div class="tmcw-ups">' + upsellCards(c, extra.upsell, c.upsell.add) + '</div></div>';
    }
    var cpOn = c.coupon.on, ofOn = c.offers.on;
    if (cpOn || ofOn) {
      h += '<div class="tmcw-card">';
      if (cpOn) {
        h += '<div class="tmcw-cp"><button type="button" class="tmcw-cph" data-act="cp" aria-expanded="' + (ui.cp ? 'true' : 'false') + '"><span>' + esc(c.coupon.title) + '</span>' + ICONS.chev + '</button>';
        if (ui.cp) {
          h += '<div class="tmcw-cpr"><input type="text" id="tmcw-code" data-code placeholder="' + esc(c.coupon.placeholder) + '" maxlength="40" autocomplete="off" aria-label="' + esc(c.coupon.placeholder) + '" value="' + esc(ui.code || '') + '"><button type="button" data-act="apply"' + (ui.busy ? ' disabled' : '') + '>' + esc(c.coupon.apply) + '</button></div>';
          if (ui.msg) { h += '<div class="tmcw-msg ' + (ui.msgOk ? 'is-ok' : 'is-bad') + '" role="status">' + esc(ui.msg) + '</div>'; }
        }
        if (extra.coupon) {
          var cc = extra.coupon;
          h += '<div class="tmcw-ap"><span>' + ICONS.check + ' ' + esc(tpl(c.coupon.applied, { code: cc.code })) + (cc.amount ? ' (−' + money(cc.amount) + ')' : '') + (cc.waiting && cc.note ? ' – ' + esc(cc.note) : (cc.note ? ' – ' + esc(cc.note) : '')) + '</span><button type="button" data-act="unapply">Remove</button></div>';
        }
        h += '</div>';
      }
      if (ofOn) {
        h += '<button type="button" class="tmcw-of" data-act="offers"><span class="tmcw-oi">' + ICONS.offer + '</span><span class="tmcw-ot"><b>' + esc(c.offers.title) + '</b>' + (c.offers.sub ? '<small>' + esc(c.offers.sub) + '</small>' : '') + '</span><span class="tmcw-oc">' + c.offers.list.length + '</span>' + ICONS.right + '</button>';
      }
      h += '</div>';
    }
    var SH = c.ship || { fee: 0, from: 0 };
    h += '<div class="tmcw-trust"><span><i>🚚</i>' + (SH.fee > 0 ? 'Free delivery ' + rupees(SH.from * 100) + '+' : 'Free delivery') + '</span><span><i>💵</i>Cash on delivery</span><span><i>🔄</i>Easy exchange</span><span><i>⭐</i>4.5 rating</span></div>';
    h += '</div>';

    // footer
    var B = c.bottom, off = extra.coupon ? Math.min(cart.total_price, extra.coupon.amount || 0) : 0, total = Math.max(0, cart.total_price - off);
    // below "free shipping above" the checkout adds the shipping charge: show it here too (and in the total)
    var shipFee = SH.fee > 0 && total > 0 && total < SH.from * 100 && !(extra.coupon && extra.coupon.free_shipping) ? SH.fee * 100 : 0;
    var shipLine = shipFee ? '<div class="tmcw-shp"><span>Shipping</span><span>' + money(shipFee) + '</span></div>' : '';
    total += shipFee;
    var truckOn = c.progress.on && c.progress.tiers.some(function (t) { return t.icon === 'truck' && cart.total_price >= t.amount * 100; });
    var savedAmt = (cart.total_discount || 0) + off;
    var saved = '', savingLine = '';
    if (B.saving_on !== false && savedAmt > 0) { savingLine = '<div class="tmcw-sv">🎉 ' + esc(tpl(B.saving || 'You are saving {amount} on this order', { amount: money(savedAmt) })) + '</div>'; }
    else if (cart.total_discount > 0) { saved = '<span class="tmcw-chip" style="background:#e7f7ee;color:#0b6b3a">You saved ' + money(cart.total_discount) + '</span>'; }
    var chips = saved + B.chips.map(function (x) {
      if (x.type === 'free_shipping') { return (truckOn || (extra.coupon && extra.coupon.free_shipping)) ? '<span class="tmcw-chip">' + esc(x.text) + '</span>' : ''; }
      if (x.type === 'prepaid') { if (!(x.pct > 0)) { return ''; } return '<span class="tmcw-chip">' + esc(tpl(x.text, { amount: money(Math.round(total * x.pct / 100)) })) + '</span>'; }
      return '<span class="tmcw-chip">' + esc(x.text) + '</span>';
    }).join('');
    h += '<div class="tmcw-ft">' + savingLine + shipLine + '<div class="tmcw-tot"><span>' + esc(B.total_label) + '</span><span>' + (savedAmt > 0 ? '<s class="tmcw-was">' + money(total + savedAmt) + '</s>' : '') + money(total) + '</span></div>' + (chips ? '<div class="tmcw-chips">' + chips + '</div>' : '<div style="height:10px"></div>') +
      '<button type="button" class="tmcw-co" data-act="checkout" data-label="' + esc(B.checkout_text) + '"' + (ui.busy ? ' disabled' : '') + '><span class="tmcw-lk" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg></span></button>' +
      (B.pay_on ? '<div class="tmcw-pay" aria-label="Pay with PhonePe, Google Pay, Paytm, UPI or card">' + ['phonepe', 'googlepay', 'paytm', 'upi', 'visa', 'mastercard'].map(function (k) { return '<span>' + payLogo(k, k === 'upi' ? 14 : 18) + '</span>'; }).join('') + '</div>' : '') +
      (B.trust && B.trust.length ? '<div class="tmcw-tr">' + B.trust.map(function (t) { return '<span>' + esc(t) + '</span>'; }).join('') + '</div>' : '') +
      (B.foot ? '<div class="tmcw-foot">' + esc(B.foot) + '</div>' : '') + '</div>';

    // offers panel
    if (ui.offers) {
      h += '<div class="tmcw-panel"><div class="tmcw-hd"><button type="button" class="tmcw-x" data-act="offers-close" aria-label="Back">' + ICONS.back + '</button><span style="flex:1;margin-left:4px">' + esc(c.offers.title) + '</span><button type="button" class="tmcw-x" data-act="close" aria-label="Close">' + ICONS.close + '</button></div><div class="tmcw-pl">' +
        c.offers.list.map(function (o) {
          return '<div class="tmcw-oc2"><b>' + esc(o.title) + '</b>' + (o.text ? '<p>' + esc(o.text) + '</p>' : '') + (o.code ? '<div class="tmcw-oa"><span class="tmcw-code">' + esc(o.code) + '</span>' + (c.coupon.on ? '<button type="button" data-act="offer-apply" data-code="' + esc(o.code) + '">' + esc(c.coupon.apply) + '</button>' : '') + '<button type="button" class="is-alt" data-act="offer-copy" data-code="' + esc(o.code) + '">Copy</button></div>' : '') + '</div>';
        }).join('') + '</div></div>';
    }
    h += '<div class="tmcw-toast" id="tmcw-toast" role="status"></div>';
    return { html: h, reached: pg.reached + bd.n, total: total };
  }

  // ------------------------------------------------------------------ the widget
  function Widget(cfg, opts) {
    this.c = cfg; this.preview = !!opts.preview; this.cart = opts.cart || { items: [], item_count: 0, total_price: 0, note: null };
    this.extra = opts.extra || { upsell: [], coupon: null }; this.ui = { cp: false, offers: false, busy: false, code: '', msg: '', msgOk: false, note: null };
    this.seq = 0; this.root = null; this.dr = null; this.reached = null; this.opened = this.preview;
  }
  var W = Widget.prototype;

  W.mountTo = function (host) {
    ensureStyle(this.c);
    var r = document.createElement('div');
    r.className = NS + ' ' + NS + '--' + this.c.design.position + (this.preview ? ' ' + NS + '--prev' : '');
    r.setAttribute('style', cssVars(this.c));
    r.innerHTML = '<div class="tmcw-ov" data-act="close"></div><aside class="tmcw-dr" role="dialog" aria-modal="true" aria-labelledby="tmcw-ttl"></aside>';
    host.appendChild(r);
    this.root = r; this.dr = r.querySelector('.tmcw-dr');
    var self = this;
    r.addEventListener('click', function (e) { self.onClick(e); });
    r.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target && e.target.hasAttribute('data-code')) { e.preventDefault(); self.applyCode(e.target.value); } });
    r.addEventListener('focusout', function (e) { if (e.target && e.target.hasAttribute && e.target.hasAttribute('data-note')) { self.saveNote(e.target.value); } });
    r.addEventListener('input', function (e) { if (e.target && e.target.hasAttribute) { if (e.target.hasAttribute('data-code')) { self.ui.code = e.target.value; } if (e.target.hasAttribute('data-note')) { self.ui.note = e.target.value; } } });
    this.render();
  };

  W.render = function () {
    if (!this.dr) { return; }
    var body = this.dr.querySelector('.tmcw-body'), top = body ? body.scrollTop : 0, ups = this.dr.querySelector('.tmcw-ups'), left = ups ? ups.scrollLeft : 0;
    var focusCode = document.activeElement && document.activeElement.hasAttribute && document.activeElement.hasAttribute('data-code');
    var b = build(this.c, this.cart, this.extra, this.ui);
    if (this.root) { this.root.classList.toggle('tmcw--gel', gelShop()); }
    this.dr.innerHTML = b.html;
    var nb = this.dr.querySelector('.tmcw-body'); if (nb) { nb.scrollTop = top; }
    var nu = this.dr.querySelector('.tmcw-ups'); if (nu) { nu.scrollLeft = left; }
    if (focusCode) { var inp = this.dr.querySelector('[data-code]'); if (inp) { inp.focus(); var l = inp.value.length; try { inp.setSelectionRange(l, l); } catch (e) { /* ignore */ } } }
    if (!this.preview && this.reached !== null && b.reached > this.reached && this.c.progress.confetti) { this.confetti(); }
    var sv = (this.cart.tm_bundle && this.cart.tm_bundle.saving) || 0;
    if (!this.preview && this.combo != null && sv > this.combo && this.cart.tm_bundle.applied.length) { this.toast('🎉 Combo unlocked! You save ' + money(sv)); }
    this.combo = sv;
    this.reached = b.reached;
  };

  W.setCfg = function (cfg) {   // preview: new draft settings
    this.c = cfg; ensureStyle(cfg);
    this.root.className = NS + ' ' + NS + '--' + cfg.design.position + ' ' + NS + '--prev';
    this.root.setAttribute('style', cssVars(cfg)); this.render();
  };

  W.toast = function (msg) {
    var t = this.dr && this.dr.querySelector('#tmcw-toast'); if (!t) { return; }
    t.textContent = msg; t.classList.add('is-on'); clearTimeout(this.tt);
    this.tt = setTimeout(function () { t.classList.remove('is-on'); }, 3200);
  };

  W.confetti = function () {
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) { return; }
    var cv = document.createElement('canvas'), box = this.dr.getBoundingClientRect(); cv.className = 'tmcw-cv'; cv.width = box.width; cv.height = box.height;
    this.dr.appendChild(cv);
    var g = cv.getContext('2d'), cols = ['#f44336', '#ffc107', '#4caf50', '#2196f3', '#e91e63', '#9c27b0'], P = [], i;
    for (i = 0; i < 90; i++) { P.push({ x: box.width / 2, y: box.height * 0.28, vx: (Math.random() - 0.5) * 11, vy: -Math.random() * 9 - 2, s: 4 + Math.random() * 5, c: cols[i % cols.length], r: Math.random() * 6 }); }
    var t0 = performance.now();
    (function frame(t) {
      var k = t - t0; g.clearRect(0, 0, cv.width, cv.height);
      P.forEach(function (p) { p.vy += 0.28; p.x += p.vx; p.y += p.vy; p.r += 0.2; g.save(); g.translate(p.x, p.y); g.rotate(p.r); g.fillStyle = p.c; g.fillRect(-p.s / 2, -p.s / 4, p.s, p.s / 2); g.restore(); });
      if (k < 2200) { requestAnimationFrame(frame); } else { cv.remove(); }
    })(t0);
  };

  // ---- opening and closing (website only)
  W.open = function () {
    if (this.preview || !this.root) { return; }
    this.opened = true; this.openedAt = Date.now(); this.root.classList.add('is-open'); document.documentElement.classList.add('tmcw-lock');
    var x = this.dr.querySelector('[data-act="close"]'); if (x) { try { x.focus({ preventScroll: true }); } catch (e) { /* ignore */ } }
  };
  W.close = function () {
    if (this.preview || !this.root) { return; }
    this.opened = false; this.ui.offers = false; this.root.classList.remove('is-open'); document.documentElement.classList.remove('tmcw-lock'); this.render();
  };

  // ---- talking to the store (website only)
  W.get = function (url) { return window.__tmcFetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(function (r) { return r.json(); }); };
  W.post = function (url, body) {
    return window.__tmcFetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, credentials: 'same-origin', body: JSON.stringify(body) })
      .then(function (r) { return r.json().then(function (j) { j.__ok = r.ok; return j; }); });
  };

  W.refresh = function (quiet) {
    var self = this, n = ++this.seq;
    return Promise.all([this.get('/cart.js'), this.get('/tm-cart/extra').catch(function () { return { upsell: [], coupon: null }; })]).then(function (r) {
      if (n !== self.seq) { return; }
      self.cart = r[0]; self.extra = r[1] || { upsell: [], coupon: null }; self.ui.busy = false; self.render();
      if (!quiet) { self.announce(); }
    }).catch(function () { self.ui.busy = false; self.render(); self.toast('Could not load your cart. Please try again.'); });
  };

  W.announce = function () {   // tells the header cart icon the new count (the theme listens for this)
    try {
      document.dispatchEvent(new CustomEvent('cart:update', { bubbles: true, detail: { resource: this.cart, sourceId: 'tm-cart', data: { source: 'tm-cart', itemCount: this.cart.item_count } } }));
    } catch (e) { /* ignore */ }
  };

  W.change = function (key, qty) {
    var self = this; if (this.ui.busy) { return; }
    this.ui.busy = true; this.render();
    this.post('/cart/change.js', { id: key, quantity: qty }).then(function (j) {
      if (j && j.status && j.status >= 400) { self.toast(j.description || j.message || 'Could not change this item.'); }
      return self.refresh();
    }).catch(function () { self.ui.busy = false; self.render(); self.toast('Could not change this item. Please try again.'); });
  };

  W.addVariant = function (vid, tapped) {
    var self = this, btn = tapped || this.dr.querySelector('[data-vid="' + vid + '"]');
    if (btn) { btn.disabled = true; btn.classList.add('is-adding'); btn.innerHTML = '<span class="tmcw-dots"><i></i><i></i><i></i></span>'; }
    var card = btn && btn.closest('.tmcw-u'), img = card && card.querySelector('img');
    this.post('/cart/add.js', { id: vid, quantity: 1 }).then(function (j) {
      if (j && j.status && j.status >= 400) { self.toast(j.description || j.message || 'Could not add this item.'); return self.refresh(); }
      self.celebrate(btn, img);
      return new Promise(function (ok) { setTimeout(ok, 650); }).then(function () { return self.refresh(); }).then(function () {
        var t = self.dr.querySelector('#tmcw-ttl'); if (t) { t.classList.remove('tmcw-bump'); void t.offsetWidth; t.classList.add('tmcw-bump'); }
        self.toast('Added to your cart 🎉');
      });
    }).catch(function () { self.toast('Could not add this item. Please try again.'); self.render(); });
  };

  /* the "added" moment: the button turns green with a tick, a small burst of colour, the picture flies up into the cart */
  W.celebrate = function (btn, img) {
    var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (btn) { btn.classList.remove('is-adding'); btn.classList.add('is-added'); btn.innerHTML = ICONS.check + ' ADDED'; }
    if (still || !btn) { return; }
    var r = btn.getBoundingClientRect(), cx = r.left + r.width / 2, cy = r.top + r.height / 2;
    var COL = ['#ff7a2f', '#ffc83d', '#25a35a', '#4285f4', '#e84393', '#8e44ad'];
    for (var i = 0; i < 18; i++) {
      var d = document.createElement('i'), a = (Math.PI * 2 * i) / 18 + Math.random() * 0.3, dist = 38 + Math.random() * 34;
      d.className = 'tmcw-spark';
      d.style.cssText = 'left:' + cx + 'px;top:' + cy + 'px;background:' + COL[i % COL.length] + ';--x:' + Math.round(Math.cos(a) * dist) + 'px;--y:' + Math.round(Math.sin(a) * dist - 14) + 'px;--r:' + Math.round(Math.random() * 360) + 'deg';
      document.body.appendChild(d);
      setTimeout(function (el) { return function () { el.remove(); }; }(d), 900);
    }
    var ttl = this.dr.querySelector('#tmcw-ttl');
    if (img && ttl) {
      var a0 = img.getBoundingClientRect(), b0 = ttl.getBoundingClientRect(), f = img.cloneNode();
      f.className = 'tmcw-fly';
      f.style.cssText = 'left:' + a0.left + 'px;top:' + a0.top + 'px;width:' + a0.width + 'px;height:' + a0.height + 'px';
      document.body.appendChild(f);
      requestAnimationFrame(function () { requestAnimationFrame(function () {
        f.style.transform = 'translate(' + Math.round(b0.left + 20 - a0.left) + 'px,' + Math.round(b0.top - a0.top - 6) + 'px) scale(.18) rotate(-12deg)';
        f.style.opacity = '.2';
      }); });
      setTimeout(function () { f.remove(); }, 800);
    }
  };

  W.applyCode = function (raw) {
    var self = this, code = String(raw || '').trim(); if (!code || this.ui.busy) { return; }
    this.ui.busy = true; this.ui.code = code; this.ui.msg = ''; this.render();
    this.post('/tm-cart/coupon', { code: code }).then(function (j) {
      self.ui.busy = false;
      if (j && j.ok) { self.ui.code = ''; self.ui.msg = ''; self.ui.cp = true; self.ui.offers = false; return self.refresh(true); }
      self.ui.msg = (j && (j.message || j.error)) || 'This code could not be applied.'; self.ui.msgOk = false; self.render();
    }).catch(function () { self.ui.busy = false; self.ui.msg = 'Could not check the code. Please try again.'; self.ui.msgOk = false; self.render(); });
  };

  W.saveNote = function (v) {
    if (this.preview || (v || '') === (this.cart.note || '')) { return; }
    var self = this; this.post('/cart/update.js', { note: v }).then(function (j) { if (j && j.items) { self.cart.note = v; } });
  };

  W.checkout = function () {
    var B = this.c.bottom, url = safeLink(B.checkout_url) || '/checkout', self = this;
    if (B.checkout_mode === 'gokwik' && window.gokwikSdk && typeof window.gokwikSdk.initCheckout === 'function' && window.merchantInfo) {
      this.close();
      setTimeout(function () { try { window.gokwikSdk.initCheckout(window.merchantInfo); } catch (e) { window.location.href = url; } }, 160);
      return;
    }
    self.ui.busy = true; self.render(); window.location.href = url;
  };

  W.onClick = function (e) {
    // "Continue shopping" on the page it points to: just close the cart (opening the same page again looks like nothing happened)
    var shop = e.target.closest ? e.target.closest('[data-shop]') : null;
    if (shop && this.root.contains(shop) && !this.preview) {
      var to = shop.getAttribute('href') || '/';
      if (to.split('?')[0].replace(/\/$/, '') === location.pathname.replace(/\/$/, '')) { e.preventDefault(); this.close(); }
      return;
    }
    var el = e.target.closest ? e.target.closest('[data-act]') : null; if (!el || !this.root.contains(el)) { return; }
    var act = el.getAttribute('data-act'), u = this.ui;
    if (act === 'close') { if (e.isTrusted === false && Date.now() - (this.openedAt || 0) < 1500) { return; } this.close(); return; }
    if (act === 'cp') { u.cp = !u.cp; u.msg = ''; this.render(); if (u.cp) { var i = this.dr.querySelector('[data-code]'); if (i && !this.preview) { i.focus(); } } return; }
    if (act === 'offers') { u.offers = true; this.render(); return; }
    if (act === 'offers-close') { u.offers = false; this.render(); return; }
    if (act === 'deal') { u.deal = parseInt(el.getAttribute('data-id'), 10); this.render(); return; }
    if (act === 'pick') { var sec = this.dr.querySelector('[data-ups]'); if (sec) { sec.scrollIntoView({ behavior: 'smooth', block: 'center' }); sec.classList.remove('tmcw-flash'); void sec.offsetWidth; sec.classList.add('tmcw-flash'); } return; }
    if (this.preview) { return; }               // the preview only shows; nothing is sent
    e.preventDefault();
    if (act === 'inc') { this.change(el.getAttribute('data-key'), parseInt(el.getAttribute('data-q'), 10) + 1); }
    else if (act === 'dec') { this.change(el.getAttribute('data-key'), Math.max(0, parseInt(el.getAttribute('data-q'), 10) - 1)); }
    else if (act === 'rm') { this.change(el.getAttribute('data-key'), 0); }
    else if (act === 'add') { this.addVariant(parseInt(el.getAttribute('data-vid'), 10), el); }
    else if (act === 'apply') { var inp = this.dr.querySelector('[data-code]'); this.applyCode(inp ? inp.value : u.code); }
    else if (act === 'unapply') { var self = this; this.post('/tm-cart/coupon', { code: '' }).then(function () { self.ui.msg = ''; return self.refresh(true); }); }
    else if (act === 'offer-apply') { this.applyCode(el.getAttribute('data-code')); }
    else if (act === 'offer-copy') {
      var code = el.getAttribute('data-code'), s = this;
      try { navigator.clipboard.writeText(code).then(function () { s.toast('Code ' + code + ' copied'); }, function () { s.toast('Code: ' + code); }); } catch (x) { s.toast('Code: ' + code); }
    }
    else if (act === 'checkout') { this.checkout(); }
  };

  // ------------------------------------------------------------------ public API
  var live = null;

  function init(cfg) {
    if (live || !cfg) { return; }
    window.__tmcFetch = window.__tmcFetch || window.fetch.bind(window);
    var go = function () {
      ensureStyle(cfg);
      live = new Widget(cfg, { preview: false });
      live.mountTo(document.body);
      hook(live);
      // speed: the cart and its suggestion photos load after the page itself (adding to the cart refreshes it at once anyway)
      var later = function () { if (!live.seq) { live.refresh(true); } };
      var idle = function () { setTimeout(function () { (window.requestIdleCallback || function (f) { f(); })(later, { timeout: 2000 }); }, 300); };
      if (document.readyState === 'complete') { idle(); } else { window.addEventListener('load', idle); }
    };
    if (document.body) { go(); } else { document.addEventListener('DOMContentLoaded', go); }
  }

  function hook(w) {
    // the theme's own drawer never opens
    var sm = HTMLDialogElement.prototype.showModal, sh = HTMLDialogElement.prototype.show;
    HTMLDialogElement.prototype.showModal = function () { if (this.closest && this.closest('cart-drawer-component')) { return; } return sm.apply(this, arguments); };
    HTMLDialogElement.prototype.show = function () { if (this.closest && this.closest('cart-drawer-component')) { return; } return sh.apply(this, arguments); };

    // something added to the cart (product page, quick add, bundle builder...): open and refresh
    var orig = window.__tmcFetch;
    window.fetch = function (input, init) {
      var p = orig.apply(this, arguments), url = typeof input === 'string' ? input : (input && input.url) || '', method = String((init && init.method) || (input && input.method) || 'GET').toUpperCase();
      if (method === 'POST' && /\/cart\/(add|change|update|clear)(\.js)?(\?|$)/.test(url) && !(init && init.headers && init.headers['X-TMC'])) {
        var isAdd = /\/cart\/add/.test(url);
        p.then(function (r) { if (r && r.ok) { if (isAdd) { w.open(); } w.refresh(!isAdd); } }, function () { /* ignore */ });
      }
      return p;
    };
    // the cart icon / any link to /cart opens the drawer
    document.addEventListener('click', function (e) {
      var t = e.target; if (!t || !t.closest || t.closest('.tmcw')) { return; }
      var el = t.closest('a[href="/cart"],a[href^="/cart?"],cart-icon,[data-testid="cart-drawer-trigger"],[aria-controls*="cart-drawer"],.cart-drawer__trigger');
      if (!el) { return; }
      e.preventDefault(); e.stopPropagation(); e.stopImmediatePropagation(); w.open(); w.refresh(true);
    }, true);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && w.opened) { w.close(); } });
    window.addEventListener('pageshow', function (e) { if (e.persisted) { w.refresh(true); } });
    document.addEventListener('cart:update', function (e) {
      if (e && e.detail && e.detail.sourceId === 'tm-cart') { return; }
      w.refresh(true);
    });
  }

  function mount(box, cfg, cart, extra) {
    var w = new Widget(cfg, { preview: true, cart: cart, extra: extra });
    box.innerHTML = ''; w.mountTo(box); return w;
  }

  window.TMCart = {
    init: init, mount: mount,
    open: function () { if (live) { live.open(); live.refresh(true); } },
    close: function () { if (live) { live.close(); } },
    _build: build
  };
})();