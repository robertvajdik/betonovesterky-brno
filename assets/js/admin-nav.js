/* Menu administrace na mobilu: hamburger a panel zleva. Bez JavaScriptu zůstane posuvná lišta. */
(function () {
  var bar = document.querySelector('.admin-bar');
  if (!bar) return;
  var btn = bar.querySelector('.admin-burger'), nav = bar.querySelector('nav'), shade = bar.querySelector('.admin-shade');
  bar.classList.add('has-drawer');

  function set(open, keepFocus) {
    bar.classList.toggle('is-open', open);
    document.body.classList.toggle('admin-menu-open', open);
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (!open && !keepFocus) btn.focus();
  }
  function isOpen() { return bar.classList.contains('is-open'); }

  btn.addEventListener('click', function () { set(!isOpen()); });
  shade.addEventListener('click', function () { set(false); });
  nav.addEventListener('click', function (e) { if (e.target.closest('a') && isOpen()) set(false, true); });
  document.addEventListener('keydown', function (e) {
    if (!isOpen()) return;
    if (e.key === 'Escape') set(false);
    if (e.key !== 'Tab') return;
    // klávesnice zůstane v otevřeném menu: tlačítko → odkazy → tlačítko
    var links = nav.querySelectorAll('a'), last = links[links.length - 1];
    if (e.shiftKey && document.activeElement === btn) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); btn.focus(); }
  });
  // návrat tlačítkem Zpět a otočení/zvětšení okna: nezůstat zamčený
  window.addEventListener('pageshow', function () { if (isOpen()) set(false, true); });
  window.matchMedia('(min-width: 900px)').addEventListener('change', function (m) { if (m.matches && isOpen()) set(false, true); });
})();
