/* TM Admin - builds the top bar + side menu around each page and checks the login and the person's access.
 *
 * A page only needs:
 *   <body class="adm pending" data-nav="products.all">
 *     <main class="adm-main"> ...page content... </main>
 *     <script src="assets/api.js"></script><script src="assets/shell.js"></script>
 *
 * When the page content is ready (login confirmed) the event "tm:ready" fires on document.
 * Opened by double-click (file://) the pages show in demo mode without any login.
 *
 * Access: every menu entry has a "need" (a permission like "orders.view", "a|b" = either, or "owner").
 * The owner sees everything. Other people see only what they may use; opening a page they may not use by its address
 * sends them to the first page they may use. (The server checks every action again, this is only the friendly part.)
 */
(function () {
  'use strict';

  // Never inside another website's frame (stops "click-jacking": a hidden admin page under a fake button)
  if (window.top !== window.self) {
    try { if (window.top.location.origin === location.origin) { throw 0; } } catch (e) { if (e === 0) { /* same site: fine */ } else { document.documentElement.style.display = 'none'; window.top.location = location.href; return; } }
  }

  var ROOT = window.TM_ROOT || '';

  /* Light / dark mode: remembered on this device (the page head sets it before showing, so no white flash) */
  var THEME_KEY = 'tm_admin_theme';
  function theme() { return document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light'; }
  function setTheme(t) {
    if (t === 'dark') { document.documentElement.setAttribute('data-theme', 'dark'); } else { document.documentElement.removeAttribute('data-theme'); }
    try { localStorage.setItem(THEME_KEY, t); } catch (e) { /* private mode: just this page */ }
    var m = document.querySelector('meta[name="theme-color"]'); if (m) { m.setAttribute('content', t === 'dark' ? '#1E1B18' : '#FF7A2F'); }
    var b = document.getElementById('adm-theme');
    if (b) { b.textContent = ''; b.appendChild(icon(t === 'dark' ? 'sun' : 'moon')); b.title = t === 'dark' ? 'Light mode' : 'Dark mode'; b.setAttribute('aria-label', b.title); }
  }
  try { if (localStorage.getItem(THEME_KEY) === 'dark') { setTheme('dark'); } } catch (e) { /* no storage */ }

  /* The side menu: a few parents, each with its pages inside. Only the open parent shows its pages (like Shopify),
     so the menu stays short. Settings has its own home page with every setting as a card (settings/index.html). */
  var MENU = [
    // order (owner, 3 Dec 2026: "too many topics, make it easy"): daily work first, store look and marketing after
    { key: 'home',      label: 'Home',         href: 'dashboard.html', need: 'dashboard.view' },
    { key: 'orders',    label: 'Orders',       href: 'orders/index.html', need: 'orders.view|orders.create|orders.edit', children: [
      { key: 'orders.all',      label: 'All orders',     href: 'orders/index.html', need: 'orders.view' },
      { key: 'orders.create',   label: 'Create order',   href: 'orders/create.html', need: 'orders.create' },
      { key: 'orders.drafts',   label: 'Drafts',         href: 'orders/index.html?tab=drafts', need: 'orders.view' },
      { key: 'orders.abandoned', label: 'Abandoned checkouts', href: 'orders/abandoned.html', need: 'orders.view' },
      { key: 'orders.rto',      label: 'RTO re-ship',    href: 'orders/rto.html', need: 'orders.view' },
      { key: 'orders.phone',    label: 'Order alerts on phone', href: 'settings/notifications.html', need: 'orders.view' }
    ] },
    { key: 'products',  label: 'Products',     href: 'products/index.html', need: 'products.view|collections.view', children: [
      { key: 'products.all',         label: 'All products',        href: 'products/index.html', need: 'products.view' },
      { key: 'products.collections', label: 'Collections',         href: 'collections/index.html', need: 'collections.view' },
      { key: 'products.import',      label: 'Import from Shopify', href: 'import/index.html', need: 'import.view' }
    ] },
    { key: 'customers', label: 'Customers',    href: 'customers/segments.html', need: 'customers.view', children: [
      { key: 'customers.segments', label: 'Segments', href: 'customers/segments.html', need: 'customers.view' }
    ] },
    { key: 'reviews',   label: 'Reviews',      href: 'reviews/index.html', need: 'feedback.view' },
    { key: 'discounts', label: 'Offers & bundles', href: 'discounts/bundles.html', need: 'discounts.view', children: [
      { key: 'discounts.bundles', label: 'Bundle deals', href: 'discounts/bundles.html', need: 'discounts.view' },
      { key: 'discounts.offerpages', label: 'Offer pages', href: 'discounts/offer-pages.html', need: 'discounts.view' }
    ] },
    { key: 'analytics', label: 'Analytics',    href: 'analytics/index.html', need: 'analytics.view' },
    { key: 'marketing', label: 'Marketing',    href: 'seo/index.html', need: 'seo.view|marketing.view', children: [
      { key: 'marketing.seo',     label: 'SEO Center',         href: 'seo/index.html', need: 'seo.view' },
      { key: 'marketing.pixel',   label: 'Meta Pixel',         href: 'online-store/pixel.html', need: 'marketing.view' },
      { key: 'marketing.ga',      label: 'Google Analytics',   href: 'online-store/google-analytics.html', need: 'marketing.view' }
    ] },
    // Online Store in 3 small groups (owner, 3 Dec 2026); `group` shows a small heading in the menu
    { key: 'store',     label: 'Online Store', href: 'online-store/themes.html', need: 'store.view', children: [
      { key: 'store.themes',      label: 'Themes',             href: 'online-store/themes.html', need: 'store.view', group: 'Look' },
      { key: 'store.page',        label: 'Store page',         href: 'online-store/store-page.html', need: 'store.view', group: 'Look' },
      { key: 'store.menu',        label: 'Menu circles',       href: 'online-store/menu-circles.html', need: 'store.view', group: 'Look' },
      { key: 'store.favicon',     label: 'Favicon',            href: 'online-store/favicon.html', need: 'store.view', group: 'Look' },
      { key: 'store.icehero',     label: 'Hero bottles',       href: 'online-store/hero-bottles.html', need: 'store.view', group: 'Look' },
      { key: 'store.search',      label: 'Search & filters',   href: 'online-store/search-discovery.html', need: 'store.view', group: 'Shopping' },
      { key: 'store.cart',        label: 'Cart drawer',        href: 'online-store/cart-builder.html', need: 'store.view', group: 'Shopping' },
      { key: 'store.offerlock',   label: 'Offer login lock',   href: 'online-store/offer-lock.html', need: 'store.view', group: 'Shopping' },
      { key: 'store.popups',      label: 'Popup timing',       href: 'online-store/popup-timing.html', need: 'owner', group: 'Shopping' },
      { key: 'store.controls',    label: 'Facts & numbers',    href: 'online-store/controls.html', need: 'store.view', group: 'Numbers & speed' },
      { key: 'store.speed',       label: 'Speed',              href: 'online-store/speed.html', need: 'store.view', group: 'Numbers & speed' }
    ] },
    { key: 'training',  label: 'Perfume training', href: 'training.html', need: '' },
    { key: 'settings',  label: 'Settings',     href: 'settings/index.html', need: 'settings.view', cards: true, children: [
      // sorted in groups (owner, 28 Nov 2026: "too many things, all mixed up"); `group` shows a small heading in the menu
      { key: 'settings.checkout',     label: 'Payments & checkout',   href: 'orders/checkout-settings.html', need: 'settings.view', group: 'Orders & money' },
      { key: 'settings.orders',       label: 'Order numbers & staff', href: 'orders/settings.html', need: 'settings.view', group: 'Orders & money' },
      { key: 'settings.taxes',        label: 'Taxes (GST)',           href: 'settings/taxes.html', need: 'settings.view', group: 'Orders & money' },
      { key: 'settings.invoices',     label: 'Invoices',              href: 'settings/invoices.html', need: 'settings.view', group: 'Orders & money' },
      { key: 'settings.shiprocket',   label: 'Shipping (Shiprocket)', href: 'settings/shiprocket.html', need: 'settings.view', group: 'Shipping & messages' },
      { key: 'settings.whatsapp',     label: 'WhatsApp order message', href: 'settings/whatsapp.html', need: 'settings.view', group: 'Shipping & messages' },
      { key: 'settings.login',        label: 'Customer login (OTP)',  href: 'settings/customer-login.html', need: 'settings.view', group: 'Customers' },
      { key: 'settings.reviews',      label: 'Reviews (Judge.me)',    href: 'settings/reviews.html',  need: 'settings.view', group: 'Customers' },
      { key: 'settings.team',         label: 'Team & access',         href: 'team/index.html', need: 'owner', group: 'Team & safety' },
      { key: 'settings.devices',      label: 'Devices',               href: 'settings/devices.html', need: 'owner', group: 'Team & safety' },
      { key: 'settings.activity',     label: 'Activity log',          href: 'settings/activity.html', need: 'settings.view', group: 'Team & safety' },
      { key: 'settings.important',    label: 'Important changes',     href: 'settings/activity.html?kind=important', need: 'settings.view', group: 'Team & safety' },
      { key: 'settings.integrations', label: 'Apps & integrations',   href: 'settings/integrations.html', need: 'settings.view', group: 'Apps & data' },
      { key: 'settings.api',          label: 'API keys',              href: 'settings/api-keys.html', need: 'owner', group: 'Apps & data' },
      { key: 'settings.custom',       label: 'Custom data',           href: 'settings/custom-data.html', need: 'settings.view', group: 'Apps & data' }
    ] }
  ];


  /* Simple line icons (20x20) for the side menu. */
  /* Two-tone icons (20x20): a soft filled shape + the outline. The page you are on shows the shape solid (like iPhone tabs). */
  var ICONS = {
    analytics: '<rect class="f" x="4" y="9" width="2.6" height="5" rx=".8"/><rect class="f" x="8" y="5" width="2.6" height="9" rx=".8"/><rect class="f" x="12" y="11" width="2.6" height="3" rx=".8"/><rect class="f" x="16" y="7" width="2.6" height="7" rx=".8"/><path d="M3 17h14"/><path d="M5 14V9M9 14V5M13 14v-3M17 14V7"/>',
    training: '<rect class="f" x="3" y="5" width="14" height="10" rx="3"/><rect x="3" y="5" width="14" height="10" rx="3"/><path d="M7 8.5v3M5.5 10h3"/><circle cx="12.5" cy="9" r=".6"/><circle cx="14" cy="11" r=".6"/>',
    home: '<path class="f" d="M3 9.5 10 4l7 5.5V16a1 1 0 0 1-1 1h-3.5v-4.5h-5V17H4a1 1 0 0 1-1-1z"/><path d="M3 9.5 10 4l7 5.5V16a1 1 0 0 1-1 1h-3.5v-4.5h-5V17H4a1 1 0 0 1-1-1z"/>',
    reviews: '<path class="f" d="M10 2.8l2.2 4.5 5 .7-3.6 3.5.9 4.9L10 14.1l-4.5 2.3.9-4.9L2.8 8l5-.7z"/><path d="M10 2.8l2.2 4.5 5 .7-3.6 3.5.9 4.9L10 14.1l-4.5 2.3.9-4.9L2.8 8l5-.7z"/>',
    customers: '<circle class="f" cx="8" cy="7" r="3"/><circle cx="8" cy="7" r="3"/><path class="f" d="M2.5 16a5.5 5.5 0 0 1 11 0z"/><path d="M2.5 16a5.5 5.5 0 0 1 11 0zM13 4.3a3 3 0 0 1 0 5.4M15 11.2a5.5 5.5 0 0 1 2.5 4.8"/>',
    orders: '<path class="f" d="M4 4h12l-1 9H5z"/><path d="M4 4h12l-1 9H5zM5 13l-.5 3h11l-.5-3"/><path d="M8 7h4"/>',
    products: '<path class="f" d="M10 3 3 6.5v7L10 17l7-3.5v-7z"/><path d="M10 3 3 6.5v7L10 17l7-3.5v-7z"/><path d="m3 6.5 7 3.5 7-3.5M10 10v7"/>',
    discounts: '<path class="f" d="M3 10.5V4a1 1 0 0 1 1-1h6.5L17 9.5 10.5 16z"/><path d="M3 10.5V4a1 1 0 0 1 1-1h6.5L17 9.5 10.5 16z"/><circle cx="7" cy="7" r="1.2"/>',
    store: '<path class="f" d="M3 8h14v8H3z"/><path d="M3 8 4.5 3h11L17 8M3 8h14M3 8v8h14V8"/><path d="M8 16v-4h4v4"/>',
    settings: '<circle class="f" cx="10" cy="10" r="5.2"/><circle cx="10" cy="10" r="2.6"/><path d="M10 2.5v2.2M10 15.3v2.2M2.5 10h2.2M15.3 10h2.2M4.7 4.7l1.6 1.6M13.7 13.7l1.6 1.6M4.7 15.3l1.6-1.6M13.7 6.3l1.6-1.6"/>',
    marketing: '<path class="f" d="M3 8.5v3l9 4V4.5z"/><path d="M3 8.5v3l9 4V4.5z"/><path d="M12 7.5h2.5a2.5 2.5 0 0 1 0 5H12M5.5 12.5 7 17h2l-1-4"/>',
    'orders.create': '<circle class="f" cx="10" cy="10" r="7"/><circle cx="10" cy="10" r="7"/><path d="M10 6.5v7M6.5 10h7"/>',
    'orders.abandoned': '<path class="f" d="M3 4h2l2 9h9l2-6H6"/><path d="M3 4h2l2 9h9l2-6H6"/><circle cx="8" cy="16.5" r="1.3"/><circle cx="15" cy="16.5" r="1.3"/>',
    'orders.drafts': '<path class="f" d="M5 3h7l3 3v11H5z"/><path d="M5 3h7l3 3v11H5z"/><path d="M12 3v3h3M7.5 10h5M7.5 13h3"/>',
    more: '<circle cx="4.5" cy="10" r="1.4"/><circle cx="10" cy="10" r="1.4"/><circle cx="15.5" cy="10" r="1.4"/>',
    install: '<path d="M10 3v9M6.5 8.5 10 12l3.5-3.5"/><path d="M4 14v2.5h12V14"/>',
    team: '<circle class="f" cx="8" cy="7" r="3"/><path class="f" d="M2.5 17c.6-3 2.8-4.5 5.5-4.5s4.9 1.5 5.5 4.5z"/><circle cx="8" cy="7" r="3"/><path d="M2.5 17c.6-3 2.8-4.5 5.5-4.5s4.9 1.5 5.5 4.5"/><path d="M13 4.2a3 3 0 0 1 0 5.6M15 12.8c1.4.6 2.2 2 2.5 4.2"/>',
    moon: '<path class="f" d="M16 12.5A6.5 6.5 0 0 1 7.5 4a6.5 6.5 0 1 0 8.5 8.5z"/><path d="M16 12.5A6.5 6.5 0 0 1 7.5 4a6.5 6.5 0 1 0 8.5 8.5z"/>',
    sun: '<circle class="f" cx="10" cy="10" r="3.4"/><circle cx="10" cy="10" r="3.4"/><path d="M10 2.5v1.8M10 15.7v1.8M2.5 10h1.8M15.7 10h1.8M4.7 4.7 6 6M14 14l1.3 1.3M4.7 15.3 6 14M14 6l1.3-1.3"/>'
  };
  function icon(key) {
    var s = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    s.setAttribute('viewBox', '0 0 20 20'); s.setAttribute('class', 'adm-ico'); s.setAttribute('aria-hidden', 'true');
    s.innerHTML = ICONS[key] || '<circle cx="10" cy="10" r="3"/>';
    return s;
  }

  /* Cached login (this browser tab only) so pages show at once; the server still confirms it on every page. */
  var CACHE = 'tm.me';
  function cachedUser() { try { return JSON.parse(sessionStorage.getItem(CACHE) || 'null'); } catch (e) { return null; } }
  function saveUser(u) { try { if (u) { sessionStorage.setItem(CACHE, JSON.stringify(u)); } else { sessionStorage.removeItem(CACHE); } } catch (e) { /* private mode */ } }
  function sig(u) { return u ? JSON.stringify([u.id, u.name, u.role, u.preset, (u.permissions || []).slice().sort()]) : ''; }
  function goLogin() {
    saveUser(null);
    location.replace(ROOT + 'login.html?next=' + encodeURIComponent(location.href.indexOf(ROOT) === 0 ? location.href.slice(ROOT.length) : 'dashboard.html'));
  }
  function logout() {
    saveUser(null);
    if (location.protocol === 'file:') { return; }
    window.api.post('auth.logout', {}).then(function () { location.replace(ROOT + 'login.html'); }, function () { location.replace(ROOT + 'login.html'); });
  }

  /* Load the next page in the background when the mouse rests on a menu link: clicking then feels instant. */
  var prefetched = {};
  function prefetch(href) {
    if (prefetched[href] || location.protocol === 'file:') { return; }
    prefetched[href] = true;
    var l = document.createElement('link'); l.rel = 'prefetch'; l.href = href; document.head.appendChild(l);
  }

  var SVGNS = 'http://www.w3.org/2000/svg';
  function svg(markup, cls, box) {
    var n = document.createElementNS(SVGNS, 'svg');
    n.setAttribute('viewBox', box || '0 0 64 64'); n.setAttribute('class', cls); n.setAttribute('aria-hidden', 'true');
    n.innerHTML = markup;
    return n;
  }

  /** The TM PH logo tile: white TM, orange PH on black. */
  function logoTile() {
    return svg('<rect width="64" height="64" rx="16" fill="#0E0E10"/>' +
      '<text x="32" y="30" text-anchor="middle" font-family="Arial Black,Arial,sans-serif" font-weight="900" font-size="21" fill="#FFFFFF">TM</text>' +
      '<text x="32" y="51" text-anchor="middle" font-family="Arial Black,Arial,sans-serif" font-weight="900" font-size="21" fill="#FF7A2F">PH</text>', 'adm-logo-tile');
  }

  /** A friendly cartoon face for the logged-in person. Each name gets its own colour; it waves when pointed at. */
  var FACES = [['#FF914A', '#FF7A2F'], ['#FFB27A', '#F26B1D'], ['#7CC6B4', '#3E9C86'], ['#F4A6B8', '#E07A93'], ['#9DB7F5', '#6C8EE6'], ['#C9A7F2', '#9B74DE']];
  function cartoon(name) {
    var h = 0; String(name || '?').split('').forEach(function (c) { h = (h * 31 + c.charCodeAt(0)) >>> 0; });
    var c = FACES[h % FACES.length];
    return svg(
      '<g class="face">' +
        '<circle cx="32" cy="34" r="25" fill="' + c[0] + '"/>' +
        '<path d="M10 30c2-14 13-22 24-22 12 0 20 9 21 19-6-6-14-8-22-6-8 2-15 6-23 9z" fill="' + c[1] + '"/>' +   // hair
        '<g class="eyes"><ellipse cx="24" cy="35" rx="3.2" ry="4" fill="#2B2622"/><ellipse cx="40" cy="35" rx="3.2" ry="4" fill="#2B2622"/>' +
        '<circle cx="25" cy="33.6" r="1.1" fill="#fff"/><circle cx="41" cy="33.6" r="1.1" fill="#fff"/></g>' +
        '<circle cx="18" cy="43" r="3.4" fill="#fff" opacity=".35"/><circle cx="46" cy="43" r="3.4" fill="#fff" opacity=".35"/>' +   // cheeks
        '<path d="M25 45c3 4 11 4 14 0" stroke="#2B2622" stroke-width="2.6" fill="none" stroke-linecap="round"/>' +              // smile
      '</g>' +
      '<g class="hand"><text x="40" y="66" font-size="24">👋</text></g>', 'adm-avatar');
  }

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) { n.className = cls; }
    if (text !== undefined) { n.textContent = text; }
    return n;
  }

  function isOn(nav, key) { return nav === key || nav.indexOf(key + '.') === 0; }

  /** May this person use a menu entry? user === null means the demo preview (everything shown). */
  function allowed(user, need) {
    if (!user || user.role === 'owner' || !need) { return true; }
    if (need === 'owner') { return false; }
    var have = user.permissions || [];
    return need.split('|').some(function (p) { return have.indexOf(p) !== -1; });
  }

  /** The menu this person sees: only entries they may use that open a real page (unbuilt ones are left out until they exist). */
  function visibleMenu(user) {
    var out = [];
    MENU.forEach(function (it) {
      if (!allowed(user, it.need)) { return; }
      var kids = (it.children || []).filter(function (c) { return c.href && allowed(user, c.need); });
      if (!it.href && !kids.length) { return; }
      var copy = { key: it.key, label: it.label, href: it.href, children: kids, cards: !!it.cards };
      var own = kids.filter(function (c) { return c.href === it.href; })[0];
      if (it.children && !own) {                    // the parent's own page is not allowed: link to the first page that is
        copy.href = kids.length ? kids[0].href : null;
      }
      if (copy.href) { out.push(copy); }
    });
    return out;
  }

  /** Where this person should land (first page they may use), or null when they may use nothing. */
  function landing(user) {
    var menu = visibleMenu(user);
    for (var i = 0; i < menu.length; i++) { if (menu[i].href) { return menu[i].href; } }
    return null;
  }

  /** The permission the current page needs, found from data-nav (exact entry, else the closest parent). */
  function pageNeed(nav) {
    var best = null, bestLen = -1;
    MENU.forEach(function (it) {
      [it].concat(it.children || []).forEach(function (e) {
        if ((nav === e.key || nav.indexOf(e.key + '.') === 0) && e.key.length > bestLen) { best = e; bestLen = e.key.length; }
      });
    });
    return best ? best.need : 'owner';
  }

  function build(user, nav) {
    var main = document.querySelector('main.adm-main');
    var menu = visibleMenu(user.demo ? null : user);
    var owner = user.demo || user.role === 'owner';

    var top = el('header', 'adm-top');
    var burger = el('button', 'adm-burger'); burger.type = 'button'; burger.setAttribute('aria-label', 'Open menu'); burger.setAttribute('aria-expanded', 'false');
    burger.appendChild(el('span')); burger.appendChild(el('span')); burger.appendChild(el('span'));
    var logo = el('a', 'adm-logo'); logo.href = ROOT + landing(user.demo ? null : user); logo.setAttribute('aria-label', 'TM Admin home');
    logo.appendChild(logoTile());
    var lt = el('span'); lt.appendChild(document.createTextNode('TM ')); lt.appendChild(el('b', null, 'ADMIN')); logo.appendChild(lt);
    var sp = el('span', 'adm-sp');
    var view = el('a', 'adm-toplink adm-viewlink', 'View store'); view.href = '/'; view.target = '_blank'; view.rel = 'noopener';
    var who = el('span', 'adm-user');
    who.appendChild(cartoon(user.name));
    who.title = user.name || '';
    who.appendChild(el('span', 'adm-username', user.name || ''));
    if (!owner) { who.appendChild(el('span', 'adm-role', (user.preset === 'sales' ? 'Salesperson' : user.preset === 'content' ? 'Content team' : user.preset === 'seo' ? 'SEO team' : 'Team'))); }
    var out = el('button', 'adm-toplink', 'Log out'); out.type = 'button';
    out.onclick = logout;
    var jump = el('button', 'adm-jump'); jump.type = 'button'; jump.setAttribute('aria-label', 'Go to a page (Ctrl+K)');
    jump.appendChild(el('span', 'adm-jump-t', 'Go to…'));
    jump.appendChild(el('kbd', null, /Mac|iPhone|iPad/.test(navigator.platform) ? '⌘K' : 'Ctrl K'));
    jump.onclick = function () { openJump(menu); };
    var tb = el('button', 'adm-theme'); tb.type = 'button'; tb.id = 'adm-theme';
    tb.appendChild(icon(theme() === 'dark' ? 'sun' : 'moon')); tb.title = theme() === 'dark' ? 'Light mode' : 'Dark mode'; tb.setAttribute('aria-label', tb.title);
    tb.onclick = function () { setTheme(theme() === 'dark' ? 'light' : 'dark'); };
    [burger, logo, jump, sp, view, tb, who, out].forEach(function (n) { top.appendChild(n); });

    var side = el('nav', 'adm-side'); side.id = 'adm-side'; side.setAttribute('aria-label', 'Admin menu');
    menu.forEach(function (it) {
      var on = isOn(nav, it.key);
      var a = el('a', 'adm-item' + (on ? ' on' : ''));
      a.href = ROOT + it.href;
      if (on) { a.setAttribute('aria-current', 'true'); }
      a.appendChild(icon(it.key));
      a.appendChild(el('span', null, it.label));
      side.appendChild(a);
      // only the open parent shows its pages (one page only = no list: the parent is the page).
      // Settings has its own page of cards, so no list here (owner, 28 Nov 2026: the same things twice looked complicated)
      if (it.children.length < 2 || it.cards) { return; }
      a.classList.add('has-kids');
      if (!on) { return; }
      var group = el('div', 'adm-subs'), lastGroup = '';
      it.children.forEach(function (c) {
        if (c.group && c.group !== lastGroup) { lastGroup = c.group; group.appendChild(el('div', 'adm-subhead', c.group)); }
        var cur = nav === c.key;
        var s = el('a', 'adm-sub' + (cur ? ' on' : ''), c.label);
        if (cur) { s.setAttribute('aria-current', 'page'); }
        s.href = ROOT + c.href;
        group.appendChild(s);
      });
      side.appendChild(group);
    });
    side.addEventListener('mouseover', function (e) { var a = e.target.closest('a'); if (a) { prefetch(a.href); } });
    side.addEventListener('touchstart', function (e) { var a = e.target.closest('a'); if (a) { prefetch(a.href); } }, { passive: true });

    // a settings page: "← All settings" above the page title, back to the cards
    if (nav.indexOf('settings.') === 0) {
      var back = el('a', 'adm-allset', '← All settings'); back.href = ROOT + 'settings/index.html';
      main.insertBefore(back, main.firstChild);
    }

    var backdrop = el('div', 'adm-backdrop');
    var wrap = el('div', 'adm-wrap');
    main.parentNode.insertBefore(top, main);
    main.parentNode.insertBefore(wrap, main);
    wrap.appendChild(side);
    wrap.appendChild(main);
    document.body.appendChild(backdrop);

    /* phone: the menu slides in from the left */
    function setOpen(on) {
      document.body.classList.toggle('adm-menu-open', on);
      burger.setAttribute('aria-expanded', on ? 'true' : 'false');
    }
    burger.addEventListener('click', function () { setOpen(!document.body.classList.contains('adm-menu-open')); });
    backdrop.addEventListener('click', function () { setOpen(false); });
    side.addEventListener('click', function (e) { if (e.target.closest('a')) { setOpen(false); } });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { setOpen(false); } });
    bottomBar(menu, nav, function () { setOpen(true); });
    installItem(side);
    loadingBar();
    offlineBanner();
    shortcuts(menu);
    clickableRows();
    window.addEventListener('resize', function () { if (window.innerWidth > 900) { setOpen(false); } });
  }

  /* ---------------- phone: bottom bar + install as an app ---------------- */

  /** Up to 4 thumb buttons + "More" (opens the full menu). Each person sees only their own pages (a salesperson: orders). */
  function bottomBar(menu, nav, openMenu) {
    var SHORT = { 'orders.all': 'Orders', 'orders.create': 'New order', 'orders.drafts': 'Drafts', 'products.all': 'Products', 'online-store': 'Store' };
    var pick = [];
    ['home', 'orders', 'products', 'analytics'].forEach(function (k) { var m = menu.filter(function (x) { return x.key === k; })[0]; if (m) { pick.push({ key: m.key, label: m.label, href: m.href }); } });
    if (pick.length < 4) {        // fewer pages (team members): add their order pages, then whatever else they may use
      menu.forEach(function (it) {
        (it.children || []).forEach(function (c) {
          if (pick.length < 4 && !pick.some(function (p) { return p.href === c.href; })) { pick.push({ key: c.key, label: SHORT[c.key] || c.label, href: c.href }); }
        });
        if (pick.length < 4 && !pick.some(function (p) { return p.href === it.href; })) { pick.push({ key: it.key, label: it.label, href: it.href }); }
      });
    }
    pick = pick.slice(0, 4);
    if (!pick.length) { return; }
    var exact = pick.some(function (p) { return p.key === nav; });
    var bar = el('nav', 'adm-bnav'); bar.setAttribute('aria-label', 'Quick menu');
    pick.forEach(function (p) {
      var on = exact ? p.key === nav : isOn(nav, p.key);
      var a = el('a', on ? 'on' : null); a.href = ROOT + p.href;
      if (on) { a.setAttribute('aria-current', 'page'); }
      a.appendChild(icon(ICONS[p.key] ? p.key : p.key.split('.')[0]));
      a.appendChild(el('span', null, p.label));
      bar.appendChild(a);
    });
    var more = el('button'); more.type = 'button'; more.setAttribute('aria-label', 'All pages');
    more.appendChild(icon('more')); more.appendChild(el('span', null, 'More'));
    more.onclick = openMenu;
    bar.appendChild(more);
    document.body.appendChild(bar);
    document.body.classList.add('has-bnav');
  }

  /** "Install TM Admin app" at the end of the menu: Android / Chrome ask the browser, iPhone shows the 3 taps. */
  var installEvt = null;
  window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); installEvt = e; var b = document.getElementById('adm-install'); if (b) { b.hidden = false; } });
  function installItem(side) {
    var standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
    if (standalone) { return; }
    var ua = navigator.userAgent, ios = /iPhone|iPad|iPod/.test(ua);
    // Only Chrome on Android makes a Google-signed app. Other browsers (Samsung Internet, Opera, Edge...) make an old-style
    // app file that Google Play Protect blocks as "unsafe", so there we send the person to Chrome instead.
    var chrome = /Chrome\/\d/.test(ua) && !/SamsungBrowser|OPR\/|EdgA|YaBrowser|MiuiBrowser|HeyTapBrowser|UCBrowser|Vivaldi|DuckDuckGo|; wv\)/.test(ua) && !navigator.brave;
    var otherAndroid = /Android/.test(ua) && !chrome;
    var b = el('button', 'adm-item adm-install'); b.type = 'button'; b.id = 'adm-install';
    b.appendChild(icon('install')); b.appendChild(el('span', null, 'Install TM Admin app'));
    b.hidden = !ios && !otherAndroid && !installEvt;
    b.onclick = function () {
      if (otherAndroid) {
        var o = el('div', 'adm-ios');
        var go = 'intent://' + location.host + new URL(ROOT + 'dashboard.html', location.href).pathname + '?app=1#Intent;scheme=https;package=com.android.chrome;end';
        o.innerHTML = '<div class="adm-ios-box" role="dialog" aria-label="Install from Chrome"><b>Install from Google Chrome</b>' +
          '<p>This browser cannot install TM Admin safely (Google may block it). Open it in Chrome, log in, then tap <b>Install TM Admin app</b> again.</p>' +
          '<a class="adm-btn primary" href="' + go + '">Open in Chrome</a> <button type="button" class="adm-btn">Close</button></div>';
        o.onclick = function (e) { if (e.target === o || e.target.closest('button')) { o.remove(); } };
        document.body.appendChild(o);
        return;
      }
      if (installEvt) {
        installEvt.prompt();
        installEvt.userChoice.then(function () { installEvt = null; b.hidden = true; });
        return;
      }
      var m = el('div', 'adm-ios');
      m.innerHTML = '<div class="adm-ios-box" role="dialog" aria-label="Install on iPhone"><b>Add TM Admin to your iPhone</b>' +
        '<ol><li>Tap the <b>Share</b> button <span aria-hidden="true">⬆︎</span> at the bottom of Safari</li><li>Choose <b>Add to Home Screen</b></li><li>Tap <b>Add</b></li></ol>' +
        '<button type="button" class="adm-btn primary">OK</button></div>';
      m.onclick = function (e) { if (e.target === m || e.target.closest('button')) { m.remove(); } };
      document.body.appendChild(m);
    };
    side.appendChild(b);
  }

  if ('serviceWorker' in navigator && location.protocol === 'https:') {
    window.addEventListener('load', function () { navigator.serviceWorker.register(ROOT + 'sw.js', { scope: ROOT }).catch(function () { /* the admin works without it */ }); });
  }
  /* a new order while this page is open: sound + voice (assets/order-sound.js, chosen in Settings > Order notifications) */
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.addEventListener('message', function (e) {
      var m = e.data; if (!m || m.type !== 'tm-order') { return; }
      if (window.tmOrderSound) { window.tmOrderSound.fire(m); return; }
      var sc = document.createElement('script'); sc.src = ROOT + 'assets/order-sound.js?v=20261222';
      sc.onload = function () { if (window.tmOrderSound) { window.tmOrderSound.fire(m); } };
      document.head.appendChild(sc);
    });
    try { navigator.serviceWorker.startMessages(); } catch (x) { /* older browsers start by themselves */ }
  }

  /* ---------------- comfort + reliability helpers (every page) ---------------- */

  /** Thin bar at the very top while the page is talking to the server (shown only if it takes over 0.15 s). */
  function loadingBar() {
    var bar = el('div', 'adm-loadbar'); bar.setAttribute('aria-hidden', 'true');
    document.body.appendChild(bar);
    var t = null;
    document.addEventListener('tm:busy', function (e) {
      clearTimeout(t);
      if (e.detail > 0) { t = setTimeout(function () { bar.classList.add('on'); }, 150); } else { bar.classList.remove('on'); }
    });
  }

  /** Clear warning when the internet drops, so a failed save is not a mystery. */
  function offlineBanner() {
    var b = el('div', 'adm-offline', 'You are offline. Changes cannot be saved until the internet is back.');
    b.setAttribute('role', 'status');
    document.body.appendChild(b);
    function upd() { b.classList.toggle('on', navigator.onLine === false); }
    window.addEventListener('online', upd); window.addEventListener('offline', upd); upd();
  }

  /** Ctrl+K / the "Go to…" button: type a few letters of a page name and press Enter. */
  var jumpBox = null;
  function openJump(menu) {
    if (jumpBox) { jumpBox.remove(); jumpBox = null; return; }
    var items = [];
    menu.forEach(function (it) {
      items.push({ label: it.label, href: it.href });
      it.children.forEach(function (c) { if (c.href !== it.href || c.label !== it.label) { items.push({ label: c.label, hint: it.label, href: c.href }); } });
    });
    var wrap = el('div', 'adm-jumpbox'); wrap.setAttribute('role', 'dialog'); wrap.setAttribute('aria-label', 'Go to a page');
    var card = el('div', 'adm-jumpcard');
    var inp = el('input', 'adm-inp'); inp.type = 'search'; inp.placeholder = 'Go to… (orders, products, bundle…)'; inp.setAttribute('aria-label', 'Page name');
    var list = el('div', 'adm-jumplist'); list.setAttribute('role', 'listbox');
    card.appendChild(inp); card.appendChild(list); wrap.appendChild(card); document.body.appendChild(wrap);
    jumpBox = wrap;
    var sel = 0, shown = [];
    function draw() {
      var q = inp.value.trim().toLowerCase();
      shown = items.filter(function (x) { return !q || (x.label + ' ' + (x.hint || '')).toLowerCase().indexOf(q) !== -1; });
      if (sel >= shown.length) { sel = 0; }
      list.textContent = '';
      shown.forEach(function (x, i) {
        var a = el('a', 'adm-jumpitem' + (i === sel ? ' on' : ''));
        a.href = ROOT + x.href; a.setAttribute('role', 'option');
        a.appendChild(el('span', null, x.label));
        if (x.hint) { a.appendChild(el('small', null, x.hint)); }
        list.appendChild(a);
      });
      if (!shown.length) { list.appendChild(el('div', 'adm-jumpnone', 'No page with that name.')); }
    }
    function close() { if (jumpBox) { jumpBox.remove(); jumpBox = null; } }
    inp.addEventListener('input', function () { sel = 0; draw(); });
    inp.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') { sel = Math.min(shown.length - 1, sel + 1); draw(); e.preventDefault(); }
      else if (e.key === 'ArrowUp') { sel = Math.max(0, sel - 1); draw(); e.preventDefault(); }
      else if (e.key === 'Enter' && shown[sel]) { location.href = ROOT + shown[sel].href; }
      else if (e.key === 'Escape') { close(); }
    });
    wrap.addEventListener('click', function (e) { if (e.target === wrap) { close(); } });
    draw(); inp.focus();
  }

  function typing(t) {
    return t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName));
  }
  function visible(n) { return !!(n && (n.offsetWidth || n.offsetHeight || n.getClientRects().length)); }

  /** Keyboard: Ctrl+K go to a page, "/" search this page, Ctrl+S save. */
  function shortcuts(menu) {
    document.addEventListener('keydown', function (e) {
      var mod = e.ctrlKey || e.metaKey;
      if (mod && (e.key === 'k' || e.key === 'K')) { e.preventDefault(); openJump(menu); return; }
      if (mod && (e.key === 's' || e.key === 'S')) {
        var btns = document.querySelectorAll('.adm-savebar.on [data-save], .adm-savebar.on .primary, #save, #save-top, [data-save]');
        for (var i = 0; i < btns.length; i++) {
          if (visible(btns[i]) && !btns[i].disabled) { e.preventDefault(); btns[i].click(); return; }
        }
        return;
      }
      if (e.key === '/' && !mod && !typing(e.target) && !jumpBox) {
        var f = document.querySelector('main input[type=search], main #tfilter, main #q');
        if (visible(f)) { e.preventDefault(); f.focus(); f.select && f.select(); }
      }
    });
  }

  /** Lists: a click anywhere on a row opens it (not only on the small name link). Ctrl/middle click = new tab. */
  function clickableRows() {
    var main = document.querySelector('main.adm-main');
    if (!main) { return; }
    main.addEventListener('click', function (e) {
      if (e.defaultPrevented || e.button !== 0) { return; }
      var t = e.target;
      if (t.closest('a,button,input,select,textarea,label,[contenteditable],[draggable=true],.adm-vgrip')) { return; }
      if (window.getSelection && String(window.getSelection()).length) { return; }   // the person is selecting text to copy
      var tr = t.closest('.adm-table tbody tr, .od-table tbody tr');
      if (!tr) { return; }
      var links = tr.querySelectorAll('a[href]:not([target])');
      if (links.length < 1) { return; }
      if (e.ctrlKey || e.metaKey) { window.open(links[0].href, '_blank', 'noopener'); } else { links[0].click(); }
    });
  }

  /** Owner: someone is waiting to log in on a new device. */
  function devicesBanner(n) {
    function put() {
      var main = document.querySelector('main.adm-main');
      if (!main || document.getElementById('dv-banner')) { return; }
      var a = el('a', 'adm-flash info', '🔐 ' + n + (n > 1 ? ' people are' : ' person is') + ' waiting to log in on a new device. Tap to approve or block.');
      a.id = 'dv-banner'; a.href = ROOT + 'settings/devices.html'; a.style.display = 'block'; a.style.marginBottom = '14px'; a.style.fontWeight = '600';
      main.insertBefore(a, main.firstChild);
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', put); } else { put(); }
  }

  function ready(detail) {
    document.body.classList.remove('pending');
    document.dispatchEvent(new CustomEvent('tm:ready', { detail: detail }));
  }

  function noAccess(user) {
    document.body.classList.remove('pending');
    document.body.innerHTML = '<div style="max-width:420px;margin:12vh auto;padding:0 20px;font:15px/1.5 system-ui;text-align:center"><h1 style="font-size:20px;margin-bottom:8px">No access yet</h1><p style="color:var(--text-2)">Hi ' + (user.name || '').replace(/[<>&"']/g, '') + ', your account is switched on but has no pages yet. Ask the owner to give you access.</p><p style="margin-top:18px"><button id="lo" style="padding:9px 16px;border-radius:8px;border:1px solid var(--line-2);background:var(--surface);font:inherit;font-weight:600;cursor:pointer">Log out</button></p></div>';
    document.getElementById('lo').onclick = logout;
  }

  document.addEventListener('DOMContentLoaded', function () {
    var nav = document.body.getAttribute('data-nav') || '';

    if (location.protocol === 'file:') {            // design preview on your computer
      build({ name: 'Jaimin (demo)', demo: true }, nav);
      ready({ demo: true });
      return;
    }

    var shown = false;
    function show(user) {
      var go = landing(user);
      if (go === null) { noAccess(user); return false; }
      if (!allowed(user, pageNeed(nav))) { location.replace(ROOT + go); return false; }   // not for this person: send them to their own page
      build(user, nav);
      ready({ user: user });
      return true;
    }

    var check = window.api.me();                    // started first, so the page's own requests share its security token
    var cached = cachedUser();
    if (cached) { shown = show(cached); }           // seen before in this tab: show the page right away

    check.then(function (me) {
      if (!me.user) { goLogin(); return; }
      if (me.devicesPending > 0 && nav !== 'settings.devices') { devicesBanner(me.devicesPending); }
      var changed = sig(me.user) !== sig(cached);
      saveUser(me.user);
      if (!shown) { show(me.user); return; }
      if (changed) { location.reload(); }           // name or access changed since last time: redraw with the fresh details
    }, function (e) {
      if (shown) { return; }                        // page is already up; its own requests will show any problem
      document.body.classList.remove('pending');
      var box = el('div', 'adm-fatal');
      box.appendChild(el('h1', null, 'Cannot reach the server'));
      box.appendChild(el('p', null, e.message || 'Please check your internet and try again.'));
      var again = el('button', 'adm-btn primary', 'Try again'); again.type = 'button'; again.onclick = function () { location.reload(); };
      box.appendChild(again);
      document.body.textContent = '';
      document.body.appendChild(box);
    });
  });
})();