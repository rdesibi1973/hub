/*
 * night_confirm.js — confirmation before an arrival / departure at night (00:00–05:59) is saved
 * (21 Dec 2026, proposal from Anderson, approved by Roberto; case GRP2212 Marioni).
 * The daily list shows such a row on the evening before (OPS_NIGHT_CUTOFF), so the driver goes the night
 * BEFORE the flight date: one day off = a guide at JRO one night early. Every save path of
 * modules/operations/index.php and modules/leads/index.php goes through here (one copy: change it here only).
 *
 *   mxIsNight(type, time)    arrival / departure at 00:00–05:59
 *   mxNightConfirm(rows)     one dialog listing every night row → Promise<boolean>
 *                            row: {client, type, date (dd/mm/yyyy or yyyy-mm-dd), time, flight,
 *                                  calc (Calc flight text), flightDate (yyyy-mm-dd parsed from the Calc text)}
 *   mxSaveMovement(fd)       POST to api/save_movement.php; when the server answers need_night_confirm,
 *                            shows the dialog and posts again with night_confirmed=1 → the JSON answer,
 *                            {cancelled: true} when the person cancels (nothing saved).
 * save_movement.php refuses a night row without night_confirmed=1 and stores night_confirmed_by / _at.
 */

const MXN_CUTOFF = '06:00';
const MXN_DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const MXN_MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/** "0:15", "00.15", "00,15", "0015" → "00:15"; '' when not a time. */
function mxnTime(t) {
  const s = String(t || '').trim();
  let m = s.match(/^(\d{1,2})[:.,h](\d{2})/i);
  if (!m) m = s.match(/^(\d{1,2})(\d{2})$/);
  if (!m || +m[1] > 23 || +m[2] > 59) return '';
  return String(+m[1]).padStart(2, '0') + ':' + m[2];
}
/** dd/mm/yyyy or yyyy-mm-dd → yyyy-mm-dd ('' otherwise). */
function mxnIso(d) {
  const s = String(d || '').trim();
  let m = s.match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (m) return m[1] + '-' + m[2] + '-' + m[3];
  m = s.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);
  return m ? m[3] + '-' + m[2].padStart(2, '0') + '-' + m[1].padStart(2, '0') : '';
}
function mxnAdd(iso, n) { const d = new Date(iso + 'T12:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().substring(0, 10); }
/** yyyy-mm-dd → "Tue 22 Dec". */
function mxnDay(iso) { const d = new Date(iso + 'T12:00:00Z'); return MXN_DAYS[d.getUTCDay()] + ' ' + d.getUTCDate() + ' ' + MXN_MONTHS[d.getUTCMonth()]; }
function mxnEsc(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }

function mxIsNight(type, time) {
  const t = mxnTime(time);
  return (type === 'Arrival' || type === 'Departure') && t !== '' && t < MXN_CUTOFF;
}

/** One dialog line: {html, mismatch}. Mismatch = the Calc flight date is not the date being saved. */
function mxnLine(r) {
  const iso = mxnIso(r.date), t = mxnTime(r.time);
  const mismatch = !!(r.flightDate && iso && r.flightDate !== iso);
  let h = '<b>' + mxnEsc(r.client || '(no name)') + '</b>' + (r.pax ? ' (' + mxnEsc(r.pax) + ' pax)' : '') + ' — ' + mxnEsc(String(r.type || '').toUpperCase()) + ' '
        + (iso ? mxnDay(iso) : mxnEsc(r.date || '(no date)')) + ' ' + t + (r.flight ? ' ' + mxnEsc(r.flight) : '') + '.';
  if (iso) h += ' Driver goes on the <b>night of ' + mxnDay(mxnAdd(iso, -1)) + '</b>.';
  if (r.calc) h += ' Calc says: <i>“' + mxnEsc(String(r.calc).trim()) + '”</i>.';
  else h += ' <span style="color:#667085">No Calc flight text for this row.</span>';
  if (mismatch) h += '<br><b style="color:#b42318">⚠ Flight date in the Calc: ' + mxnDay(r.flightDate) + ' — not the date being saved.</b>';
  return { html: h, mismatch };
}

let mxnPending = null;   // {key, promise}: two save handlers of one form share one dialog
function mxNightConfirm(rows) {
  rows = (rows || []).filter(Boolean);
  if (!rows.length) return Promise.resolve(true);
  const key = JSON.stringify(rows);
  if (mxnPending && mxnPending.key === key) return mxnPending.promise;
  const promise = new Promise(resolve => {
    const lines = rows.map(mxnLine);
    const anyMismatch = lines.some(l => l.mismatch);
    const ov = document.createElement('div');
    ov.className = 'mxn-overlay';
    ov.style.cssText = 'position:fixed;inset:0;background:rgba(16,24,40,.55);z-index:10050;display:flex;align-items:center;justify-content:center;padding:16px;';
    ov.innerHTML =
      '<div role="dialog" aria-modal="true" style="background:#fff;border-radius:10px;max-width:640px;width:100%;max-height:85vh;overflow:auto;box-shadow:0 10px 40px rgba(0,0,0,.3);font-family:\'Open Sans\',Arial,sans-serif;font-size:.86rem;color:#1d2939;">' +
      '<div style="padding:14px 18px;border-bottom:1px solid #eaecf0;font-weight:700;font-size:1rem;">🌙 Night ' + (rows.length > 1 ? 'movements (' + rows.length + ')' : 'movement') + ' — check the date</div>' +
      '<div style="padding:10px 18px 4px;color:#475467;">Between 00:00 and 06:00 the daily list shows the movement on the evening before: the driver goes the night before the flight date.</div>' +
      '<div style="padding:6px 18px 10px;">' + lines.map(l =>
        '<div class="mxn-line' + (l.mismatch ? ' mxn-mismatch' : '') + '" style="margin:8px 0;padding:9px 11px;border-radius:7px;line-height:1.5;' +
        (l.mismatch ? 'background:#fef3f2;border:1.5px solid #f04438;' : 'background:#f9fafb;border:1px solid #eaecf0;') + '">' + l.html + '</div>').join('') + '</div>' +
      '<div style="padding:12px 18px;border-top:1px solid #eaecf0;display:flex;gap:10px;justify-content:flex-end;flex-wrap:wrap;">' +
      '<button type="button" class="mxn-cancel" style="padding:8px 16px;border-radius:6px;border:1px solid #d0d5dd;background:#fff;cursor:pointer;font-weight:600;">Cancel</button>' +
      '<button type="button" class="mxn-ok" style="padding:8px 16px;border-radius:6px;border:none;cursor:pointer;font-weight:700;color:#fff;background:' + (anyMismatch ? '#b42318' : '#1a3a5c') + ';">' +
      (anyMismatch ? 'Save anyway' : 'Confirm') + '</button></div></div>';
    const done = ok => { document.removeEventListener('keydown', onKey, true); ov.remove(); mxnPending = null; resolve(ok); };
    const onKey = e => { if (e.key === 'Escape') { e.stopPropagation(); done(false); } };
    ov.querySelector('.mxn-cancel').onclick = () => done(false);
    ov.querySelector('.mxn-ok').onclick = () => done(true);
    document.addEventListener('keydown', onKey, true);
    document.body.appendChild(ov);
    ov.querySelector(anyMismatch ? '.mxn-cancel' : '.mxn-ok').focus();
  });
  mxnPending = { key, promise };
  return promise;
}

/** Dialog row of a Movement extractor row (movement_extractor.js), null when it is not at night. */
function mxExtNightRow(r) {
  if (!r || !mxIsNight(r.type, r.time)) return null;
  const sub = /sub-group/.test(r._note || '') && r.notes;   // a group's sub-group: its own name is in the notes
  return { client: sub ? r.notes : r.client, pax: r.pax, type: r.type, date: r.date, time: r.time, flight: r.flight,
           calc: r._calc || '', flightDate: r._flightDate || '' };
}

async function mxSaveMovement(fd) {
  const url = (typeof BASE !== 'undefined' ? BASE : '') + '/modules/operations/api/save_movement.php';
  let d = await (await fetch(url, { method: 'POST', body: fd })).json();
  if (d && d.need_night_confirm) {
    if (!await mxNightConfirm([d.night])) return { cancelled: true };
    fd.set('night_confirmed', '1');
    d = await (await fetch(url, { method: 'POST', body: fd })).json();
  }
  return d;
}
