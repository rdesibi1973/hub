/**
 * Days tab of program_edit.php (24 Dec 2026): days on top, one open day below ("Show all days" = continuous view).
 * Every day has its own form. A day is "not saved" when its form differs from what the page loaded, however it was
 * changed (typing, a pick from a list, a row added / removed). The open day stays in the URL (&day=), so a save or a
 * reload comes back to it. Needs: window.ITI_DAYS = {program: id}; the page's progDetailsDirty (Program Details panel).
 */
(function () {
    var panel = document.getElementById('day-nav-panel'), grid = document.getElementById('days-grid');
    if (!panel || !grid) return;
    var PID = (window.ITI_DAYS || {}).program;
    var blocks = Array.prototype.slice.call(document.querySelectorAll('.day-editor-block'));
    var saved = {}, showAll = false, current = '', leaving = false, busy = false;

    function $(id) { return document.getElementById(id); }
    function idOf(b) { return b.id.replace('day-anchor-', ''); }
    function formOf(id) { return $('day-save-form-' + id); }
    function label(id) { return $('day-nav-' + id).getAttribute('data-label'); }
    function snap(form) { return JSON.stringify(Array.from(new FormData(form).entries())); }
    function detailsDirty() { return typeof progDetailsDirty !== 'undefined' && progDetailsDirty && !!$('prog-details-form'); }

    // ── Not saved ──
    function dirtyIds(except) {
        return blocks.map(idOf).filter(function (id) { return id !== String(except || '') && snap(formOf(id)) !== saved[id]; });
    }
    function names(ids) { return ids.map(label).join(', '); }
    function refresh() {
        var d = dirtyIds();
        blocks.forEach(function (b) {
            var id = idOf(b), nav = $('day-nav-' + id), on = d.indexOf(id) >= 0;
            nav.classList.toggle('unsaved', on);
            nav.title = nav.getAttribute('data-title') + (on ? ' — not saved' : '') + ' (drag to change the order)';
        });
        $('days-unsaved').textContent = d.length ? '● ' + names(d) + ' not saved' : '';
        if (!busy) ['btn-save-current', 'btn-save-strip'].forEach(function (b) {
            if ($(b)) $(b).textContent = d.length > 1 ? '💾 Save ' + d.length + ' days' : '💾 Save';
        });
    }
    var timer = null;
    function later() { clearTimeout(timer); timer = setTimeout(refresh, 60); }   // after the field's own handlers
    ['input', 'change', 'click', 'mousedown'].forEach(function (ev) {
        grid.addEventListener(ev, function (e) { if (e.target.closest && e.target.closest('.day-editor-block')) later(); });
    });
    window.itiUnsavedDays = function () { return names(dirtyIds()); };   // "Save PDF to Dropbox" asks first
    window.itiLeaving = function () { leaving = true; };
    window.addEventListener('beforeunload', function (e) {
        if (leaving || !dirtyIds().length) return;
        e.preventDefault();
        e.returnValue = '';
    });

    // ── Question box: buttons = [[text, function or null, main?], …]; closing it = nothing done ──
    function ask(title, text, buttons, onCancel) {
        var d = document.createElement('dialog'), done = false;
        d.className = 'days-dialog';
        d.appendChild(document.createElement('strong')).textContent = title;
        d.appendChild(document.createElement('p')).textContent = text;
        var row = d.appendChild(document.createElement('div'));
        buttons.forEach(function (b) {
            var x = row.appendChild(document.createElement('button'));
            x.type = 'button'; x.className = 'btn btn-sm ' + (b[2] ? 'btn-red' : 'btn-outline'); x.textContent = b[0];
            x.onclick = function () { if (b[1]) { done = true; d.close(); b[1](); } else d.close(); };
        });
        d.addEventListener('close', function () { d.remove(); if (!done && onCancel) onCancel(); });
        document.body.appendChild(d);
        d.showModal();
    }

    // ── Save ──
    function setBusy(on) {
        busy = on;
        document.querySelectorAll('#btn-save-current, #btn-save-strip, .day-save-btn').forEach(function (b) { b.disabled = on; });
        if (on) ['btn-save-current', 'btn-save-strip'].forEach(function (b) { if ($(b)) $(b).textContent = '💾 Saving…'; });
        else refresh();
    }
    function post(form) {
        return fetch(form.getAttribute('action'), { method: 'POST', body: new FormData(form), headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); });
    }
    /** Save these days one after the other, then then(). A day that fails stays "not saved" and nothing else is done. */
    function saveDays(ids, then, onFail) {
        if (busy) return;
        setBusy(true);
        ids.reduce(function (p, id) {
            return p.then(function () {
                var sent = snap(formOf(id));
                return post(formOf(id)).then(function (t) {
                    var j = null;
                    try { j = JSON.parse(t); } catch (e) { /* login page, read-only sample… */ }
                    if (!j || !j.ok) throw new Error(label(id) + ': ' + ((j && j.error) || 'not saved — reload the page in another tab and check that you are signed in'));
                    saved[id] = sent;
                });
            });
        }, Promise.resolve()).then(function () { return then(); }).catch(function (err) {
            setBusy(false);
            if (onFail) onFail();
            alert('Save failed. Your changes are still on this page.\n' + err.message);
        });
    }
    function reload() { leaving = true; window.location.reload(); }
    function saveEverything() {
        var ids = dirtyIds(), details = detailsDirty();
        if (!ids.length && !details) {
            var b = $('btn-save-strip');
            b.textContent = '✔ Nothing to save';
            setTimeout(refresh, 1500);
            return;
        }
        saveDays(ids, function () {
            if (!details) return reload();
            return post($('prog-details-form')).then(function () { progDetailsDirty = false; reload(); });
        });
    }
    window.saveCurrentDay = saveEverything;   // header button
    function saveOne(id) {
        var others = dirtyIds(id);
        if (!others.length) { saveDays([id], reload); return; }
        ask('Other days are not saved', names(others) + (others.length > 1 ? ' have' : ' has') + ' changes too. Save them together?', [
            ['Only ' + label(id), function () { saveDays([id], function () { setBusy(false); }); }],
            ['Save all', function () { saveDays(blocks.map(idOf).filter(function (x) { return x === id || others.indexOf(x) >= 0; }), reload); }, true]
        ]);
    }
    blocks.forEach(function (b) {
        formOf(idOf(b)).addEventListener('submit', function (e) { e.preventDefault(); saveOne(idOf(b)); });
    });
    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && e.key === 's') { e.preventDefault(); if (current && !document.querySelector('dialog[open]')) saveOne(current); }
    });
    /** fn() reloads the page: the changed days are saved first, when the user agrees. */
    function withSaved(except, what, fn, onCancel) {
        var ids = dirtyIds(except);
        if (!ids.length) { leaving = true; fn(); return; }
        ask('Save the changes first?', names(ids) + ' not saved: the page reloads after this.', [
            ['Cancel', null], ['Save and ' + what, function () { saveDays(ids, function () { leaving = true; fn(); }, onCancel); }, true]
        ], onCancel);
    }

    // ── Open day ──
    function open(id, scroll) {
        id = String(id);
        if (!formOf(id)) return;
        current = id;
        blocks.forEach(function (b) { b.hidden = !showAll && idOf(b) !== id; });
        document.querySelectorAll('.day-btn').forEach(function (a) {
            var on = a.id === 'day-nav-' + id;
            a.classList.toggle('active', on);
            if (on) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current');
        });
        try { history.replaceState(null, '', 'program_edit.php?id=' + PID + '&tab=days&day=' + id); } catch (e) { /* preview */ }
        if (!scroll) return;
        var stuck = getComputedStyle(panel).position === 'sticky' ? panel.offsetHeight : 0;
        var top = window.scrollY + (showAll ? $('day-anchor-' + id).getBoundingClientRect().top - stuck - 10 : grid.getBoundingClientRect().top);
        if (showAll || window.scrollY > top) window.scrollTo({ top: top, behavior: showAll ? 'smooth' : 'auto' });
    }
    function mode(all) {
        showAll = all;
        grid.classList.toggle('all-days', all);
        $('btn-days-mode').textContent = all ? 'One day at a time' : 'Show all days';
        try { sessionStorage.setItem('iti_days_all_' + PID, all ? '1' : '0'); } catch (e) { /* no storage */ }
    }
    panel.addEventListener('click', function (e) {
        var a = e.target.closest('.day-btn');
        if (!a || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        open(a.id.replace('day-nav-', ''), true);
    });
    grid.addEventListener('click', function (e) {
        var b = e.target.closest('[data-go-day]');
        if (b) open(b.getAttribute('data-go-day'), true);
    });

    // ── Add / delete / change the order ──
    $('day-add-form').addEventListener('submit', function (e) {
        e.preventDefault();
        var f = this;
        withSaved(null, 'add', function () { f.submit(); });
    });
    document.querySelectorAll('.day-delete-form').forEach(function (f) {
        f.addEventListener('submit', function (e) {
            e.preventDefault();
            var id = f.getAttribute('data-day');
            ask('Delete ' + label(id) + '?', $('day-nav-' + id).getAttribute('data-title') + ' is removed for good and the next days are renumbered.', [
                ['Cancel', null], ['Delete ' + label(id), function () { withSaved(id, 'delete', function () { f.submit(); }); }, true]
            ]);
        });
    });
    var list = $('day-sort-list'), script = document.createElement('script');
    script.src = 'https://cdnjs.cloudflare.com/ajax/libs/Sortable/1.15.2/Sortable.min.js';
    script.onload = function () {
        var before = blocks.map(idOf);   // as loaded: every change of order reloads the page
        var s = window.Sortable.create(list, {
            draggable: '.day-sort-item', animation: 150, ghostClass: 'day-sort-ghost',
            forceFallback: true, fallbackTolerance: 5,   // the same in every browser; a plain click opens the day
            delay: 200, delayOnTouchOnly: true,
            onEnd: function () {
                var order = s.toArray();
                if (order.join() === before.join()) return;
                withSaved(null, 'change the order', function () {
                    var fd = new FormData();
                    fd.append('_sub', 'reorder_days');
                    order.forEach(function (id) { fd.append('order[]', id); });
                    fetch('program_edit.php?id=' + PID, { method: 'POST', body: fd }).then(reload, reload);
                }, function () { s.sort(before); });
            }
        });
    };
    document.head.appendChild(script);

    // ── Start ──
    blocks.forEach(function (b) { saved[idOf(b)] = snap(formOf(idOf(b))); });
    var hash = /^#day-anchor-(\d+)$/.exec(window.location.hash), first = blocks.filter(function (b) { return !b.hidden; })[0];
    try { showAll = sessionStorage.getItem('iti_days_all_' + PID) === '1'; } catch (e) { /* no storage */ }
    mode(showAll);
    $('btn-days-mode').onclick = function () { mode(!showAll); open(current, true); };
    $('btn-save-strip').onclick = saveEverything;
    if (blocks.length) open(hash && formOf(hash[1]) ? hash[1] : idOf(first || blocks[0]), showAll);
    refresh();
})();
