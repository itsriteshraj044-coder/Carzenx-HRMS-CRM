/* Keeps the sidebar menu at the same scroll position across page loads.
   Loaded (not deferred) right after the sidebar, then re-applied once fonts/icons have settled the layout. */
(function () {
  var nav = document.getElementById('sidebar-nav');
  if (!nav) return;
  var KEY = 'sidebarScroll';
  var saved = null;
  try { saved = sessionStorage.getItem(KEY); } catch (e) {}
  var target = saved !== null ? (parseInt(saved, 10) || 0) : null;
  var userScrolled = false;

  function apply() {
    if (userScrolled) return;
    if (target !== null) {
      nav.scrollTop = target;
    } else {
      // First visit in this tab: bring the current page's item into view.
      var active = nav.querySelector('.nav-link.active');
      if (!active) return;
      var n = nav.getBoundingClientRect(), a = active.getBoundingClientRect();
      if (a.top < n.top || a.bottom > n.bottom) nav.scrollTop += a.top - n.top - (n.height - a.height) / 2;
    }
  }
  function save() { try { sessionStorage.setItem(KEY, String(nav.scrollTop)); } catch (e) {} }

  apply();
  // Layout can still shift (web font swap, icons replaced by SVG); restore again until the user scrolls.
  document.addEventListener('DOMContentLoaded', apply);
  window.addEventListener('load', function () { apply(); setTimeout(apply, 50); });
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(apply);

  ['wheel', 'touchmove', 'keydown', 'mousedown'].forEach(function (ev) {
    nav.addEventListener(ev, function () { userScrolled = true; }, { passive: true });
  });
  nav.addEventListener('scroll', function () { if (userScrolled) save(); }, { passive: true });
  nav.addEventListener('click', save);
  window.addEventListener('pagehide', function () { if (userScrolled || target === null) save(); });
})();
