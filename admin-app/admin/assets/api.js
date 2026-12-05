/* Starz Admin - talks to the PHP backend. Every page uses this one file.
 *
 *   const data = await api.get('dashboard.stats');
 *   const data = await api.post('auth.login', {email, password});
 *
 * Success -> returns the "data" part. Problem -> throws an Error with a readable message
 * (err.status = HTTP code). If the login has expired, the browser goes to login.html.
 * Backend address:
 *   - on the live server (or php -S) the backend is on the same site: /backend/api.php
 *   - in VS Code Live Server (127.0.0.1:5500 or localhost:5500) the pages call the Hostinger backend (DEV_BACKEND below)
 *   - any page can override it:  <script>window.TM_API='https://.../backend/api.php'</script>
 */
(function () {
  'use strict';

  // Address of the site's top folder (the one that holds assets/, login.html ...). Pages inside folders use it for links.
  var here = document.currentScript && document.currentScript.src;
  var ROOT = here ? new URL('..', here).href : location.href.replace(/[^\/]*$/, '');
  window.TM_ROOT = ROOT;

  // Used only when the page is opened from VS Code Live Server. Change it when the domain changes.
  var DEV_BACKEND = 'https://shopifyclone.fourpirates.space/backend/api.php';
  var onLiveServer = /^(127\.0\.0\.1|localhost)$/.test(location.hostname) && location.port === '5500';

  var ENDPOINT = window.TM_API || (onLiveServer ? DEV_BACKEND : '/backend/api.php');
  var crossSite = /^https?:\/\//i.test(ENDPOINT) && ENDPOINT.indexOf(location.origin + '/') !== 0;
  var SITE = crossSite ? ENDPOINT.replace(/\/backend\/api\.php.*$/, '') : '';   // e.g. https://shopifyclone.fourpirates.space
  var csrf = '';
  var csrfPromise = null;

  function url(action, query) {
    var u = ENDPOINT + '?a=' + encodeURIComponent(action);
    if (query) {
      Object.keys(query).forEach(function (k) {
        if (query[k] !== undefined && query[k] !== null) { u += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(query[k]); }
      });
    }
    return u;
  }

  function fail(message, status) {
    var e = new Error(message);
    e.status = status || 0;
    return e;
  }

  /* How long a request may take before we stop waiting (a hung mobile connection would otherwise spin forever). */
  var TIMEOUT = { GET: 25000, POST: 45000, UPLOAD: 300000 };
  var busy = 0;
  function activity(d) {
    busy = Math.max(0, busy + d);
    try { document.dispatchEvent(new CustomEvent('tm:busy', { detail: busy })); } catch (e) { /* very old browser */ }
  }

  function request(action, opts) {
    opts = opts || {};
    var init = { method: opts.method || 'GET', credentials: crossSite ? 'include' : 'same-origin', headers: { 'Accept': 'application/json' } };
    if (init.method === 'POST') {
      init.headers['X-CSRF-Token'] = csrf;
      if (opts.form) {                       // file upload: the browser sets the content type itself
        init.body = opts.form;
      } else {
        init.headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(opts.body || {});
      }
    }
    var ctl = window.AbortController ? new AbortController() : null;
    var timedOut = false;
    var timer = ctl ? setTimeout(function () { timedOut = true; ctl.abort(); }, opts.form ? TIMEOUT.UPLOAD : TIMEOUT[init.method]) : null;
    if (ctl) { init.signal = ctl.signal; }
    activity(1);
    function done() { clearTimeout(timer); activity(-1); }
    return fetch(url(action, opts.query), init).then(function (r) {
      return r.text().then(function (t) {
        done();
        var j;
        try { j = JSON.parse(t); } catch (e) { throw fail('The server sent an unexpected reply (HTTP ' + r.status + ').', r.status); }
        if (!j.ok) { throw fail(j.error || 'Something went wrong.', r.status); }
        return j.data;
      }, function () {
        done();
        throw fail('The connection was cut off. Check your internet and try again.', 0);
      });
    }, function () {
      done();
      throw fail(timedOut ? 'The server is taking too long to answer. Check your internet and try again.' : 'Cannot reach the server. Check your internet and try again.', 0);
    });
  }

  /** Reading data: one quiet second try when the network hiccups or the server is briefly busy (502/503/504). */
  function getWithRetry(action, query) {
    return request(action, { query: query }).catch(function (e) {
      if (e.status === 0 || e.status === 502 || e.status === 503 || e.status === 504) {
        return new Promise(function (ok) { setTimeout(ok, 800); }).then(function () { return request(action, { query: query }); });
      }
      throw e;
    });
  }

  /* The same save sent twice at once (double click, two taps) is sent only once: both callers get the same answer. */
  var inFlight = {};
  function once(key, fn) {
    if (inFlight[key]) { return inFlight[key]; }
    var p = fn();
    inFlight[key] = p;
    function clear() { delete inFlight[key]; }
    p.then(clear, clear);
    return p;
  }

  /** Get the security token once (also tells us who is logged in). */
  function me() {
    if (!csrfPromise) {
      csrfPromise = getWithRetry('auth.me').then(function (d) { csrf = d.csrf; return d; }, function (e) {
        csrfPromise = null;                       // a failed check is not remembered: the next save asks again
        throw e;
      });
    }
    return csrfPromise;
  }

  function withToken(fn) {
    return me().then(fn);
  }

  var api = {
    /** Picture/file paths from the server (/uploads/...) -> full address when the page runs on Live Server. */
    asset: function (path) {
      path = String(path || '');
      return /^\/(?!\/)/.test(path) ? SITE + path : path;
    },
    me: function () { csrfPromise = null; return me(); },
    get: function (action, query) {
      return getWithRetry(action, query).catch(expired);
    },
    /** Send a file: api.upload('products.media_upload', {id: 5, version: '...'}, fileObject) */
    upload: function (action, fields, file) {
      function build() {
        var f = new FormData();
        Object.keys(fields || {}).forEach(function (k) { f.append(k, fields[k]); });
        f.append('file', file);
        return f;
      }
      return withToken(function () {
        return request(action, { method: 'POST', form: build() }).catch(function (e) {
          if (e.status === 419) {
            csrfPromise = null;
            return me().then(function () { return request(action, { method: 'POST', form: build() }); });
          }
          throw e;
        });
      }).catch(expired);
    },
    post: function (action, body) {
      var key = action + '|' + JSON.stringify(body || {});
      return once(key, function () {
        return withToken(function () {
          return request(action, { method: 'POST', body: body }).catch(function (e) {
            if (e.status === 419) {                       // token out of date: fetch a new one, try once more
              csrfPromise = null;
              return me().then(function () { return request(action, { method: 'POST', body: body }); });
            }
            throw e;
          });
        }).catch(expired);
      });
    },
    /** Number of requests still running (the shell shows a loading bar while it is above 0). */
    busy: function () { return busy; }
  };

  function expired(e) {
    if (e && e.status === 401 && !/login|setup/.test(location.pathname)) {
      location.replace(ROOT + 'login.html?next=' + encodeURIComponent(location.href.indexOf(ROOT) === 0 ? location.href.slice(ROOT.length) : 'dashboard.html'));
    }
    throw e;
  }

  window.api = api;
})();








