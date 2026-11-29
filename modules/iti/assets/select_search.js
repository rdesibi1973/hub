/* select_search.js — a search box in front of every long <select> of the page (25+ options): every typed word must
   appear in the option (any order, no case / accents); the other options are hidden. One match left → chosen; Enter in
   the box → the first match (never submits the form). The empty "— nothing —" option always stays.
   Used by aliases.php (approve the staff's mappings) and program_final.php (map the Calc texts). 29 Nov 2026. */
(function () {
  'use strict';
  var MIN_OPTIONS = 25;
  function norm(s) { return String(s).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); }

  function attach(sel) {
    if (sel.dataset.searchReady) return;
    var opts = Array.prototype.filter.call(sel.options, function (o) { return o.value !== ''; });
    if (opts.length < MIN_OPTIONS) return;
    sel.dataset.searchReady = '1';
    var texts = opts.map(function (o) { return norm(o.textContent); });
    var inp = document.createElement('input');
    inp.type = 'search';
    inp.placeholder = '🔍 filter…';
    inp.autocomplete = 'off';
    inp.title = 'Type a part of the name to shorten the list';
    inp.style.cssText = 'width:120px;padding:4px 7px;border:1.5px solid #e5e7eb;border-radius:6px;font-size:.78rem;';
    sel.parentNode.insertBefore(inp, sel);
    var visible = function () { return opts.filter(function (o) { return !o.hidden; }); };
    var choose = function (o) {
      if (o && sel.value !== o.value) { sel.value = o.value; sel.dispatchEvent(new Event('change', {bubbles: true})); }
    };
    inp.addEventListener('input', function () {
      var words = norm(inp.value).split(/\s+/).filter(Boolean);
      opts.forEach(function (o, i) {
        o.hidden = words.length > 0 && !words.every(function (w) { return texts[i].indexOf(w) >= 0; });
      });
      Array.prototype.forEach.call(sel.querySelectorAll('optgroup'), function (g) {
        g.hidden = !Array.prototype.some.call(g.children, function (o) { return !o.hidden; });
      });
      var v = visible();
      inp.style.borderColor = words.length && !v.length ? '#c62828' : '#e5e7eb';
      if (v.length === 1) choose(v[0]);
    });
    inp.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); choose(visible()[0]); sel.focus(); }
    });
  }

  function scan(root) {
    Array.prototype.forEach.call((root || document).querySelectorAll('select'), attach);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { scan(); });
  else scan();
  window.itiSelectSearch = scan;   // pages that add selects later can call it again
})();
