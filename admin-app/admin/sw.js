/* Starz Admin app helper (service worker). Makes the admin installable and opens fast:
   - admin pages: always fresh from the server first; the last copy is used only when there is no internet
   - admin styles / scripts / icons: shown from the phone at once and refreshed in the background
   - nothing else is touched: the API, orders data, logins and the shop are never stored here. */
var CACHE = 'starz-admin-v1';      // sw v3: website alerts (popup watch)
var OFFLINE = '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Offline</title>' +
  '<body style="font:16px/1.5 system-ui,sans-serif;background:#F6F3EF;color:#2B2622;display:grid;place-items:center;min-height:100vh;margin:0;text-align:center;padding:20px">' +
  '<div><div style="font-size:40px">📶</div><h1 style="font-size:20px;margin:8px 0">No internet</h1><p style="color:#6B625A">Starz Admin needs the internet. Check your connection and try again.</p>' +
  '<button onclick="location.reload()" style="margin-top:8px;padding:10px 18px;border:0;border-radius:10px;background:#C94C0A;color:#fff;font:inherit;font-weight:700">Try again</button></div></body></html>';

self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) {
  e.waitUntil(caches.keys().then(function (keys) {
    return Promise.all(keys.filter(function (k) { return k !== CACHE && k.indexOf('starz-admin-') === 0; }).map(function (k) { return caches.delete(k); }));
  }).then(function () { return self.clients.claim(); }));
});

self.addEventListener('fetch', function (e) {
  var req = e.request;
  if (req.method !== 'GET') { return; }
  var url = new URL(req.url);
  if (url.origin !== self.location.origin || url.pathname.indexOf('/admin/') !== 0) { return; }   // API, shop, other sites: untouched

  if (req.mode === 'navigate') {                       // a page: fresh first, last copy only when offline
    e.respondWith(fetch(req).then(function (res) {
      if (res.ok) { var copy = res.clone(); caches.open(CACHE).then(function (c) { c.put(req, copy); }); }
      return res;
    }).catch(function () {
      return caches.match(req).then(function (hit) { return hit || new Response(OFFLINE, { headers: { 'Content-Type': 'text/html; charset=utf-8' } }); });
    }));
    return;
  }
  if (url.pathname.indexOf('/admin/assets/') === 0) {  // styles, scripts, icons: from the phone, refreshed in the background
    e.respondWith(caches.open(CACHE).then(function (c) {
      return c.match(req).then(function (hit) {
        var net = fetch(req).then(function (res) { if (res.ok) { c.put(req, res.clone()); } return res; }).catch(function () { return hit; });
        return hit || net;
      });
    }));
  }
});

/* "New order" notifications (Settings > Order notifications). The server sends a small encrypted message;
   it is shown even when the admin app is closed. A tap opens the order. */
self.addEventListener('push', function (e) {
  var d = {};
  try { d = e.data ? e.data.json() : {}; } catch (x) { d = { title: 'Starz Admin', body: e.data ? e.data.text() : '' }; }
  // buttons on the notification ("OK, send AWB" for an order you created): { action, title, url }
  var acts = Array.isArray(d.actions) ? d.actions.slice(0, 2) : [], urls = {};
  acts.forEach(function (a) { urls[a.action] = a.url; });
  var jobs = [self.registration.showNotification(d.title || 'New order', {
    body: d.body || '', tag: d.tag || 'tm-order', renotify: true, requireInteraction: d.kind === 'ship' || d.kind === 'alert',
    icon: '/admin/assets/app/apple-180.png', badge: '/admin/assets/app/apple-180.png',
    actions: acts.map(function (a) { return { action: String(a.action), title: String(a.title) }; }),
    data: { url: d.url || '/admin/orders/index.html', actions: urls }
  })];
  // an admin page that is open plays the chosen sound and can say "new order" (Settings > Order notifications)
  if (d.kind !== 'ship' && d.kind !== 'alert') {        // not for "send AWB" or website alerts (popup watch)
    jobs.push(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
      list.forEach(function (c) { if (c.url.indexOf('/admin/') > -1) { c.postMessage({ type: 'tm-order', tag: d.tag || '', say: d.say || null }); } });
    }));
  }
  e.waitUntil(Promise.all(jobs));
});
self.addEventListener('notificationclick', function (e) {
  e.notification.close();
  var nd = e.notification.data || {};
  var url = (e.action && nd.actions && nd.actions[e.action]) || nd.url || '/admin/orders/index.html';      // a button: its own page
  if (url.charAt(0) !== '/') { url = '/admin/orders/index.html'; }        // only our own admin pages
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
    for (var i = 0; i < list.length; i++) {
      if (list[i].url.indexOf('/admin/') > -1 && 'focus' in list[i]) { list[i].navigate(url); return list[i].focus(); }
    }
    return self.clients.openWindow(url);
  }));
});
