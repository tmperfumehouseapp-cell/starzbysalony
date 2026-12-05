/* About us / Help pages: footer menus open on desktop + the floating WhatsApp button (from tmperfumehouse.com). */
if (window.matchMedia('(min-width: 750px)').matches) { document.querySelectorAll('[data-desk-open]').forEach(function (d) { d.open = true; }); }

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
    