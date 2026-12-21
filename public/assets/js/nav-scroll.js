/* Keeps the sidebar menu at the same scroll position across page loads (loaded right after the <nav>, not deferred). */
(function () {
  var nav = document.getElementById('sidebar-nav');
  if (!nav) return;
  var KEY = 'sidebarScroll';
  var saved = null;
  try { saved = sessionStorage.getItem(KEY); } catch (e) {}
  if (saved !== null) {
    nav.scrollTop = parseInt(saved, 10) || 0;
  }
  // Make sure the current page's menu item is visible (first visit, or the saved position no longer shows it).
  var active = nav.querySelector('.nav-link.active');
  if (active) {
    var n = nav.getBoundingClientRect(), a = active.getBoundingClientRect();
    if (a.top < n.top || a.bottom > n.bottom) nav.scrollTop += a.top - n.top - (n.height - a.height) / 2;
  }
  function save() { try { sessionStorage.setItem(KEY, String(nav.scrollTop)); } catch (e) {} }
  nav.addEventListener('click', save);
  window.addEventListener('pagehide', save);
})();
