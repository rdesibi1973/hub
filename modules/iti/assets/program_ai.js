/* program_ai.js — form of "Create Program with AI" (program_ai.php). Globals from the page:
   AIJ_LODGES / AIJ_ACTS {"Name — Destination": id}, AIJ_PREV (posted values after a refused submit, or null). */
(function () {
  'use strict';
  var days = [];          // template days [{n, label, hotel, activity}]
  var prev = window.AIJ_PREV || null;

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
    });
  }
  function el(html) { var d = document.createElement('div'); d.innerHTML = html.trim(); return d.firstChild; }

  // Search box over a list {"Name — Destination": id}: every typed word must appear (any order, no accents / case),
  // up to 40 matches, arrows + Enter, click. The hidden input next to it gets the id (0 = typed text, not a Hub record).
  function norm(s) { return String(s).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); }
  var normCache = new WeakMap();
  function normKeys(map) {
    var c = normCache.get(map);
    if (!c) { c = Object.keys(map).map(function (k) { return [k, norm(k)]; }); normCache.set(map, c); }
    return c;
  }
  function bindPicker(input, map) {
    var hid = input.nextElementSibling;
    input.removeAttribute('list');
    input.setAttribute('autocomplete', 'off');
    var box = document.createElement('div');
    box.className = 'aij-combo';
    box.style.display = 'none';
    input.parentNode.style.position = 'relative';
    input.parentNode.appendChild(box);
    var items = [], active = -1;
    var sync = function () { if (hid && hid.type === 'hidden') hid.value = map[input.value] || 0; };
    var close = function () { box.style.display = 'none'; active = -1; };
    var pick = function (t) { input.value = t; sync(); close(); input.dispatchEvent(new Event('change')); };
    var paint = function () {
      Array.prototype.forEach.call(box.children, function (c, i) { c.classList.toggle('on', i === active); });
      if (active >= 0 && box.children[active]) box.children[active].scrollIntoView({block: 'nearest'});
    };
    var show = function () {
      var words = norm(input.value).split(/\s+/).filter(Boolean);
      if (!words.length) { close(); return; }
      items = [];
      normKeys(map).some(function (k) {
        if (words.every(function (w) { return k[1].indexOf(w) >= 0; })) items.push(k[0]);
        return items.length >= 40;
      });
      if (!items.length) { box.innerHTML = '<div class="none">Not in the Hub — the text is sent as typed</div>'; box.style.display = ''; active = -1; return; }
      box.innerHTML = items.map(function (t) { return '<div>' + esc(t) + '</div>'; }).join('');
      Array.prototype.forEach.call(box.children, function (c, i) {
        c.addEventListener('mousedown', function (e) { e.preventDefault(); pick(items[i]); });
      });
      active = items.length === 1 ? 0 : -1;
      box.style.display = '';
      paint();
    };
    input.addEventListener('input', function () { sync(); show(); });
    input.addEventListener('focus', show);
    input.addEventListener('blur', function () { setTimeout(close, 120); });
    input.addEventListener('keydown', function (e) {
      if (box.style.display === 'none' || !items.length) return;
      if (e.key === 'ArrowDown') { active = Math.min(items.length - 1, active + 1); paint(); e.preventDefault(); }
      else if (e.key === 'ArrowUp') { active = Math.max(0, active - 1); paint(); e.preventDefault(); }
      else if (e.key === 'Enter') { if (active >= 0) { pick(items[active]); e.preventDefault(); } }
      else if (e.key === 'Escape') { close(); }
    });
    sync();
  }
  function dayOptions(sel, withZero) {
    var o = withZero ? '<option value="0">before day 1</option>' : '<option value="">day…</option>';
    days.forEach(function (d) {
      o += '<option value="' + d.n + '"' + (String(sel) === String(d.n) ? ' selected' : '') + '>Day ' + d.n + (d.label ? ' · ' + esc(d.label) : '') + '</option>';
    });
    return o;
  }

  // ── Ages ──
  function renderAges() {
    var box = document.getElementById('aijAges');
    var keep = {};
    box.querySelectorAll('input').forEach(function (i) { (keep[i.name] = keep[i.name] || []).push(i.value); });
    var t = parseInt(document.getElementById('aijTeens').value || '0', 10);
    var c = parseInt(document.getElementById('aijChildren').value || '0', 10);
    var h = '';
    var add = function (n, name, label, lo, hi, prevList) {
      for (var i = 0; i < n; i++) {
        var v = (keep[name] && keep[name][i]) || (prevList && prevList[i]) || '';
        h += '<div><label>' + label + ' ' + (i + 1) + ' — age *</label><input type="number" min="' + lo + '" max="' + hi + '" name="' + name + '" value="' + esc(v) + '" required></div>';
      }
    };
    add(Math.min(t, 20), 'teen_ages[]', 'Teen', 12, 17, prev && prev.teen_ages);
    add(Math.min(c, 20), 'child_ages[]', 'Child', 0, 11, prev && prev.child_ages);
    box.innerHTML = h;
  }

  // ── Template days ──
  var paxNote = '';       // base Calc of the folder: its pax sheets
  function renderDays() {
    var box = document.getElementById('aijDaysBox');
    if (!days.length) { box.innerHTML = '<p class="aij-hint">Choose a Calc to see its days.</p>'; return; }
    var pLodge = {};
    if (prev) (prev.lodge_day || []).forEach(function (d, i) { pLodge[d] = (prev.lodge_text || [])[i] || ''; });
    var pRemove = prev ? (prev.remove_days || []).map(String) : [];
    var h = (paxNote ? '<p class="aij-hint">' + esc(paxNote) + '</p>' : '')
      + '<table class="aij-days"><thead><tr><th>Day</th><th>Overnight</th><th>Lodge in the Calc</th><th>Activities in the Calc</th><th>New lodge</th><th>Remove</th></tr></thead><tbody>';
    days.forEach(function (d) {
      var rm = pRemove.indexOf(String(d.n)) >= 0;
      h += '<tr' + (rm ? ' class="removed"' : '') + '><td>' + d.n + '</td><td>' + esc(d.label) + '</td><td>' + esc(d.hotel || '—') + '</td>'
         + '<td style="font-size:.72rem;color:var(--grey-mid);">' + esc(d.activity) + '</td>'
         + '<td>' + (d.hotel ? '<input type="hidden" name="lodge_day[]" value="' + d.n + '"><input type="text" class="aij-lodge" name="lodge_text[]" value="' + esc(pLodge[d.n] || '') + '" placeholder="keep"><input type="hidden" name="lodge_id[]" value="0">' : '<span style="font-size:.72rem;color:var(--grey-mid);">no night</span>') + '</td>'
         + '<td style="text-align:center;"><input type="checkbox" name="remove_days[]" value="' + d.n + '"' + (rm ? ' checked' : '') + '></td></tr>';
    });
    box.innerHTML = h + '</tbody></table>';
    box.querySelectorAll('input.aij-lodge').forEach(function (i) { bindPicker(i, window.AIJ_LODGES || {}); });
    box.querySelectorAll('input[name="remove_days[]"]').forEach(function (c) {
      c.addEventListener('change', function () { c.closest('tr').classList.toggle('removed', c.checked); });
    });
    // day selects of the activity / nights rows follow the template
    document.querySelectorAll('select.aij-day').forEach(function (s) { var v = s.value; s.innerHTML = dayOptions(v, s.dataset.zero === '1'); });
  }

  // A Calc template (program) or, with baseCalc, a Calc already in the request folder.
  function loadTemplate(program, baseCalc) {
    document.getElementById('aijDayCount').value = 0;
    days = [];
    paxNote = '';
    var box = document.getElementById('aijDaysBox');
    if (!program && !baseCalc) { renderDays(); return; }
    box.innerHTML = '<p class="aij-hint">Reading the Calc…</p>';
    var x = new XMLHttpRequest();
    x.open('GET', baseCalc
      ? 'program_ai.php?ajax=calc&request_id=' + encodeURIComponent(window.AIJ_RID || 0) + '&file=' + encodeURIComponent(baseCalc)
      : 'program_ai.php?ajax=template&program=' + encodeURIComponent(program));
    x.onload = function () {
      var j = null;
      try { j = JSON.parse(x.responseText); } catch (e) {}
      if (!j || !j.ok) { box.innerHTML = '<p class="aij-hint" style="color:#c62828;">Calc not readable: ' + esc(j ? j.error : 'server error') + '. You can still send the request: say the changes in "Anything else".</p>'; return; }
      days = j.days || [];
      if (baseCalc && j.pax_sheets) paxNote = 'Pax sheets in this Calc: ' + (j.pax_sheets.join(', ') || '—') + '. Day numbers below are the days of this Calc.';
      document.getElementById('aijDayCount').value = days.length;
      renderDays();
      prev = prev ? Object.assign({}, prev, {lodge_day: [], remove_days: []}) : null;   // used once
    };
    x.onerror = function () { box.innerHTML = '<p class="aij-hint" style="color:#c62828;">Network error reading the template.</p>'; };
    x.send();
  }

  // ── Activities / nights rows ──
  window.aijAddAct = function (v) {
    v = v || {};
    var row = el('<div class="aij-row">'
      + '<div><label>Day *</label><select class="aij-day" name="act_day[]">' + dayOptions(v.day || '', false) + '</select></div>'
      + '<div><label>Activity *</label><input type="text" class="aij-act" name="act_text[]" value="' + esc(v.text || '') + '"><input type="hidden" name="act_id[]" value="0"></div>'
      + '<div><label>Where / when</label><input type="text" name="act_when[]" value="' + esc(v.when || '') + '" placeholder="morning, from the lodge"></div>'
      + '<button type="button" class="aij-x" title="Remove">✕</button></div>');
    row.querySelector('.aij-x').onclick = function () { row.remove(); };
    document.getElementById('aijActs').appendChild(row);
    bindPicker(row.querySelector('.aij-act'), window.AIJ_ACTS || {});
  };
  window.aijAddNights = function (v) {
    v = v || {};
    var row = el('<div class="aij-row add">'
      + '<div><label>After *</label><select class="aij-day" data-zero="1" name="add_after[]">' + dayOptions(v.after || '', true) + '</select></div>'
      + '<div><label>Nights *</label><input type="number" min="1" max="30" name="add_nights[]" value="' + esc(v.nights || 1) + '"></div>'
      + '<div><label>Where *</label><input type="text" name="add_where[]" value="' + esc(v.where || '') + '" placeholder="Serengeti, Ndutu…"></div>'
      + '<div><label>Lodge</label><input type="text" class="aij-lodge" name="add_lodge_text[]" value="' + esc(v.lodge || '') + '"><input type="hidden" name="add_lodge_id[]" value="0"></div>'
      + '<button type="button" class="aij-x" title="Remove">✕</button></div>');
    row.querySelector('.aij-x').onclick = function () { row.remove(); };
    document.getElementById('aijAdds').appendChild(row);
    bindPicker(row.querySelector('.aij-lodge'), window.AIJ_LODGES || {});
  };

  // Search box above a <select>: keeps only the options with every typed word; one match left (or Enter) → chosen.
  function filterSelect(sel, placeholder) {
    var inp = document.createElement('input');
    inp.type = 'text'; inp.placeholder = placeholder; inp.autocomplete = 'off'; inp.className = 'aij-selsearch';
    sel.parentNode.insertBefore(inp, sel);
    var opts = Array.prototype.slice.call(sel.querySelectorAll('option')).filter(function (o) { return o.value !== ''; });
    var choose = function (o) { if (o && sel.value !== o.value) { sel.value = o.value; sel.dispatchEvent(new Event('change')); } };
    var visible = function () { return opts.filter(function (o) { return !o.hidden; }); };
    inp.addEventListener('input', function () {
      var words = norm(inp.value).split(/\s+/).filter(Boolean);
      opts.forEach(function (o) { o.hidden = words.length > 0 && !words.every(function (w) { return norm(o.textContent).indexOf(w) >= 0; }); });
      Array.prototype.forEach.call(sel.querySelectorAll('optgroup'), function (g) {
        g.hidden = !Array.prototype.some.call(g.children, function (o) { return !o.hidden; });
      });
      var v = visible();
      if (v.length === 1) choose(v[0]);
    });
    inp.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); choose(visible()[0]); }
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    var prog = document.getElementById('aijProgram');
    if (!prog) return;
    filterSelect(prog, 'search a template (e.g. simba beach)…');
    var base = document.getElementById('aijBase');
    var progBox = document.getElementById('aijProgramBox');
    var newOpt = base ? base.querySelector('option[value=""]') : null;
    var newOptText = newOpt ? newOpt.textContent : '';
    // Partner trip (Kenya…): no template, no day changes — the Calc and the partner's program are uploaded.
    var isPartner = function () { var k = document.querySelector('input[name=kind]:checked'); return !!k && k.value === 'partner'; };
    var calcUp = document.getElementById('aijCalcUp');
    var reload = function () {
      var b = base ? base.value : '';
      var p = isPartner();
      if (newOpt) newOpt.textContent = p ? 'The Calc I upload below' : newOptText;
      progBox.style.display = (b || p) ? 'none' : '';
      prog.required = !b && !p;
      document.getElementById('aijPartner').style.display = p ? '' : 'none';
      document.querySelectorAll('.aij-own').forEach(function (c) { c.style.display = p ? 'none' : ''; });
      document.querySelectorAll('.aij-n7').forEach(function (s) { s.textContent = p ? '4' : '7'; });
      var cf = calcUp.querySelector('input[type=file]');
      cf.required = p && !b;
      calcUp.querySelector('.req').style.display = (p && !b) ? '' : 'none';
      document.querySelector('input[name=partner_program]').required = p;
      if (p) { document.getElementById('aijDayCount').value = 0; return; }
      if (b || prog.value) loadTemplate(prog.value, b); else loadTemplate('', '');
    };
    prog.addEventListener('change', reload);
    if (base) base.addEventListener('change', reload);
    document.querySelectorAll('input[name=kind]').forEach(function (r) { r.addEventListener('change', reload); });
    ['aijTeens', 'aijChildren'].forEach(function (id) { document.getElementById(id).addEventListener('input', renderAges); });
    renderAges();
    document.querySelectorAll('#aijBeach input.aij-lodge').forEach(function (i) { bindPicker(i, window.AIJ_LODGES || {}); });
    var on = document.getElementById('aijBeachOn');
    on.addEventListener('change', function () { document.getElementById('aijBeach').style.display = on.checked ? '' : 'none'; });
    if (prev) {
      (prev.act_day || []).forEach(function (d, i) { aijAddAct({day: d, text: (prev.act_text || [])[i], when: (prev.act_when || [])[i]}); });
      (prev.add_after || []).forEach(function (d, i) { aijAddNights({after: d, nights: (prev.add_nights || [])[i], where: (prev.add_where || [])[i], lodge: (prev.add_lodge_text || [])[i]}); });
    }
    reload();
  });
})();
