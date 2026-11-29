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

  // A text input bound to a datalist fills the hidden id next to it (0 = typed text, not a Hub record).
  function bindPicker(input, map) {
    var hid = input.nextElementSibling;
    var sync = function () { if (hid) hid.value = map[input.value] || 0; };
    input.addEventListener('input', sync);
    input.addEventListener('change', sync);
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
  function renderDays() {
    var box = document.getElementById('aijDaysBox');
    if (!days.length) { box.innerHTML = '<p class="aij-hint">Choose a Calc template to see its days.</p>'; return; }
    var pLodge = {};
    if (prev) (prev.lodge_day || []).forEach(function (d, i) { pLodge[d] = (prev.lodge_text || [])[i] || ''; });
    var pRemove = prev ? (prev.remove_days || []).map(String) : [];
    var h = '<table class="aij-days"><thead><tr><th>Day</th><th>Overnight</th><th>Template lodge</th><th>Template activities</th><th>New lodge</th><th>Remove</th></tr></thead><tbody>';
    days.forEach(function (d) {
      var rm = pRemove.indexOf(String(d.n)) >= 0;
      h += '<tr' + (rm ? ' class="removed"' : '') + '><td>' + d.n + '</td><td>' + esc(d.label) + '</td><td>' + esc(d.hotel || '—') + '</td>'
         + '<td style="font-size:.72rem;color:var(--grey-mid);">' + esc(d.activity) + '</td>'
         + '<td>' + (d.hotel ? '<input type="hidden" name="lodge_day[]" value="' + d.n + '"><input type="text" class="aij-lodge" name="lodge_text[]" list="aijLodgeList" value="' + esc(pLodge[d.n] || '') + '" placeholder="keep"><input type="hidden" name="lodge_id[]" value="0">' : '<span style="font-size:.72rem;color:var(--grey-mid);">no night</span>') + '</td>'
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

  function loadTemplate(program) {
    document.getElementById('aijDayCount').value = 0;
    days = [];
    var box = document.getElementById('aijDaysBox');
    if (!program) { renderDays(); return; }
    box.innerHTML = '<p class="aij-hint">Reading the template…</p>';
    var x = new XMLHttpRequest();
    x.open('GET', 'program_ai.php?ajax=template&program=' + encodeURIComponent(program));
    x.onload = function () {
      var j = null;
      try { j = JSON.parse(x.responseText); } catch (e) {}
      if (!j || !j.ok) { box.innerHTML = '<p class="aij-hint" style="color:#c62828;">Template not readable: ' + esc(j ? j.error : 'server error') + '. You can still send the request: say the changes in "Anything else".</p>'; return; }
      days = j.days || [];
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
      + '<div><label>Activity *</label><input type="text" class="aij-act" name="act_text[]" list="aijActList" value="' + esc(v.text || '') + '"><input type="hidden" name="act_id[]" value="0"></div>'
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
      + '<div><label>Lodge</label><input type="text" class="aij-lodge" name="add_lodge_text[]" list="aijLodgeList" value="' + esc(v.lodge || '') + '"><input type="hidden" name="add_lodge_id[]" value="0"></div>'
      + '<button type="button" class="aij-x" title="Remove">✕</button></div>');
    row.querySelector('.aij-x').onclick = function () { row.remove(); };
    document.getElementById('aijAdds').appendChild(row);
    bindPicker(row.querySelector('.aij-lodge'), window.AIJ_LODGES || {});
  };

  document.addEventListener('DOMContentLoaded', function () {
    var prog = document.getElementById('aijProgram');
    if (!prog) return;
    prog.addEventListener('change', function () { loadTemplate(prog.value); });
    ['aijTeens', 'aijChildren'].forEach(function (id) { document.getElementById(id).addEventListener('input', renderAges); });
    renderAges();
    document.querySelectorAll('#aijBeach input.aij-lodge').forEach(function (i) { bindPicker(i, window.AIJ_LODGES || {}); });
    var on = document.getElementById('aijBeachOn');
    on.addEventListener('change', function () { document.getElementById('aijBeach').style.display = on.checked ? '' : 'none'; });
    if (prev) {
      (prev.act_day || []).forEach(function (d, i) { aijAddAct({day: d, text: (prev.act_text || [])[i], when: (prev.act_when || [])[i]}); });
      (prev.add_after || []).forEach(function (d, i) { aijAddNights({after: d, nights: (prev.add_nights || [])[i], where: (prev.add_where || [])[i], lodge: (prev.add_lodge_text || [])[i]}); });
    }
    if (prog.value) loadTemplate(prog.value);
  });
})();
