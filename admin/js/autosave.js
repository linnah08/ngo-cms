(function () {
  'use strict';

  // Clear a draft only after the server confirms a successful save. The success
  // redirect carries ?_asclear=<key>; we reach it only when the POST actually
  // landed, so a slow / failed / aborted save can never wipe the draft first.
  // (autosave.js is loaded on every admin page, including the redirect targets.)
  try {
    var _clearKey = new URLSearchParams(window.location.search).get('_asclear');
    if (_clearKey) {
      localStorage.removeItem('autosave:' + _clearKey);
      // The editors land back on themselves after a save: drop the marker from the
      // address, so reloading the page later can't wipe a newer draft.
      var _u = new URL(window.location.href);
      _u.searchParams.delete('_asclear');
      history.replaceState(history.state, '', _u.pathname + _u.search + _u.hash);
    }
  } catch (e) {}

  window.initAutosave = function (cfg) {
    // cfg: { key: string, formId: string, tinyIds: string[] }
    var storageKey = 'autosave:' + cfg.key;
    var form = document.getElementById(cfg.formId);
    if (!form) return;
    var tinyIds = cfg.tinyIds || [];
    var timer = null;

    // Fields the draft keeps, grouped by name. A name shared by several fields —
    // one per row, like a product's variants (pv_label_bg[]) or a campaign's
    // expenses — is a list: the draft keeps every row's value in order and puts
    // each back in its own row. (It once kept only the last row's value and
    // restored it into every row: all of a product's variants got one name.)
    function fieldsByName() {
      var groups = {};
      Array.from(form.elements).forEach(function (el) {
        if (!el.name || el.type === 'file' || el.type === 'hidden' || el.type === 'radio') return;
        (groups[el.name] = groups[el.name] || []).push(el);
      });
      return groups;
    }

    // A rich-text field's own editor holds its latest text.
    function editorFor(el) {
      return (el.id && typeof tinymce !== 'undefined') ? tinymce.get(el.id) : null;
    }
    function readField(el) {
      if (el.type === 'checkbox') return el.checked;
      var ed = editorFor(el);
      return (ed && ed.initialized) ? ed.getContent() : el.value;
    }
    function writeField(el, value) {
      if (el.type === 'checkbox') { el.checked = !!value; return; }
      el.value = value;
      var ed = editorFor(el);
      if (ed && ed.initialized) ed.setContent(value);
    }

    function snapshot() {
      var data = {};
      var groups = fieldsByName();
      Object.keys(groups).forEach(function (name) {
        var els = groups[name];
        data[name] = els.length > 1 ? els.map(readField) : readField(els[0]);
      });
      Array.from(form.elements).forEach(function (el) {
        if (el.name && el.type === 'radio' && el.checked) data[el.name] = el.value;
      });
      tinyIds.forEach(function (id) {
        var ed = (typeof tinymce !== 'undefined') ? tinymce.get(id) : null;
        if (ed) data['_tiny_' + id] = ed.getContent();
      });
      return data;
    }

    function save() {
      try {
        localStorage.setItem(storageKey, JSON.stringify({ ts: Date.now(), data: snapshot() }));
      } catch (e) {}
    }

    function schedule() {
      // Tells session-guard.js someone is working here, so it keeps the session alive.
      try { document.dispatchEvent(new Event('om:activity')); } catch (e) {}
      clearTimeout(timer);
      timer = setTimeout(save, 2000);
    }

    // Hook regular form fields
    form.addEventListener('input', schedule);
    form.addEventListener('change', schedule);

    // Hook TinyMCE — current and future editors
    function hookEditor(ed) {
      if (tinyIds.indexOf(ed.id) === -1) return;
      ed.on('Change keyup', schedule);
    }
    if (typeof tinymce !== 'undefined') {
      tinymce.get().forEach(hookEditor);
      tinymce.on('AddEditor', function (e) { hookEditor(e.editor); });
    }

    // On submit, persist the very latest content instead of deleting the draft.
    // The draft is cleared only once the server confirms the save (via the
    // ?_asclear= handler above), so a failed or slow submit keeps a safety copy.
    form.addEventListener('submit', function () {
      clearTimeout(timer);
      save();
    });

    // Restore banner — shown if a draft exists for this key
    (function () {
      var raw;
      try { raw = localStorage.getItem(storageKey); } catch (e) { return; }
      if (!raw) return;
      var saved;
      try { saved = JSON.parse(raw); } catch (e) { return; }
      if (!saved || !saved.data) return;

      // Opened from the „Незапазени чернови“ box on a list page (?restore=1):
      // put the text back straight away instead of asking again.
      var params = new URLSearchParams(window.location.search);
      if (params.get('restore') === '1') {
        params.delete('restore');
        try {
          var qs = params.toString();
          history.replaceState(null, '', window.location.pathname + (qs ? '?' + qs : '') + window.location.hash);
        } catch (e) {}
        restore(saved.data);
        var note = document.createElement('div');
        note.setAttribute('role', 'status');
        note.style.cssText = 'background:#fffbeb;border:1px solid #b45309;color:#78350f;border-radius:6px;'
          + 'padding:.75rem 1rem;margin-bottom:1.25rem;font-size:.95rem;';
        note.textContent = 'Текстът ви е върнат. Натиснете „Запази“, за да не се загуби.';
        form.insertBefore(note, form.firstChild);
        return;
      }

      var diff = Math.floor((Date.now() - (saved.ts || 0)) / 1000);
      var ago = diff < 60  ? ('преди ' + diff + ' сек.')
              : diff < 3600 ? ('преди ' + Math.floor(diff / 60) + ' мин.')
              : ('преди ' + Math.floor(diff / 3600) + ' ч.');

      var banner = document.createElement('div');
      banner.style.cssText = 'background:#fffbeb;border:1px solid #f59e0b;border-radius:6px;'
        + 'padding:.75rem 1rem;margin-bottom:1.25rem;display:flex;align-items:center;'
        + 'gap:.75rem;font-size:.9rem;flex-wrap:wrap;';
      banner.innerHTML =
        '<span style="flex:1;min-width:180px;">Имате незапазен черновец от ' + ago + '.</span>'
        + '<button type="button" id="_asRestore" style="padding:.4rem .9rem;background:#f59e0b;'
        + 'color:#fff;border:none;border-radius:5px;cursor:pointer;font-size:.85rem;font-weight:600;">'
        + 'Върни черновата</button>'
        + '<button type="button" id="_asDiscard" style="padding:.4rem .9rem;background:#fff;'
        + 'color:#555;border:1px solid #d1d5db;border-radius:5px;cursor:pointer;font-size:.85rem;">'
        + 'Игнорирай</button>';

      form.insertBefore(banner, form.firstChild);

      document.getElementById('_asDiscard').addEventListener('click', function () {
        try { localStorage.removeItem(storageKey); } catch (e) {}
        banner.remove();
      });

      document.getElementById('_asRestore').addEventListener('click', function () {
        restore(saved.data);
        banner.remove();
      });
    }());

    // A save that doesn't leave the page (the Socials panel saves in the background)
    // gets no ?_asclear redirect, so it clears the draft through this instead.
    // clear(before) keeps a draft written after `before` (ms): text typed while the
    // save was on its way is newer than what was saved. Only a removed draft cancels
    // the pending write — text typed just now still gets saved. setKey() follows the
    // article's new address, as the redirect after a normal save would, and takes a
    // kept draft along so it is offered under the new address.
    return {
      clear: function (before) {
        try {
          var raw = localStorage.getItem(storageKey);
          var kept = raw ? JSON.parse(raw) : null;
          if (!before || !kept || (kept.ts || 0) <= before) {
            clearTimeout(timer);
            localStorage.removeItem(storageKey);
          }
        } catch (e) {}
      },
      setKey: function (key) {
        var next = 'autosave:' + key;
        if (next === storageKey) return;
        try {
          var raw = localStorage.getItem(storageKey);
          if (raw) {
            localStorage.setItem(next, raw);
            localStorage.removeItem(storageKey);
          }
        } catch (e) {}
        storageKey = next;
      }
    };

    function restore(data) {
      var groups = fieldsByName();
      Object.keys(data).forEach(function (name) {
        if (name.indexOf('_tiny_') === 0) return;
        var value = data[name];
        var els = groups[name] || [];
        if (Array.isArray(value)) {
          // One value per row, in order — only while the rows are the ones the
          // draft saw. Rows added or removed since: leave them as they are
          // rather than put one row's text into another.
          if (els.length === value.length) els.forEach(function (el, i) { writeField(el, value[i]); });
        } else if (els.length === 1) {
          writeField(els[0], value);
        }
        // A single value for several rows is a draft from before lists were kept:
        // it holds only the last row's value, so it is not put back.
        Array.from(form.elements).forEach(function (el) {
          if (el.name === name && el.type === 'radio') el.checked = (el.value === value);
        });
      });
      tinyIds.forEach(function (id) {
        var key = '_tiny_' + id;
        if (!(key in data)) return;
        var ed = (typeof tinymce !== 'undefined') ? tinymce.get(id) : null;
        if (ed && ed.initialized) {
          ed.setContent(data[key]);
          return;
        }
        // The editor hasn't started yet (restoring on page load, or the EN editor
        // that starts when its section opens): it starts from the textarea, so put
        // the text there, and set it again once the editor is up in case it already
        // read the old value.
        var ta = document.getElementById(id);
        if (ta) ta.value = data[key];
        var whenUp = function (e) { e.setContent(data[key]); };
        if (ed) {
          ed.once('init', function () { whenUp(ed); });
        } else if (typeof tinymce !== 'undefined') {
          var handler = function (e) {
            if (e.editor.id === id) {
              e.editor.once('init', function () { whenUp(e.editor); });
              tinymce.off('AddEditor', handler);
            }
          };
          tinymce.on('AddEditor', handler);
        }
      });
    }
  };
}());