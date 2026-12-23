/* Upigram admin helpers (no inline scripts, works with a strict CSP) */
(function () {
  'use strict';
  var csrf = document.body.getAttribute('data-csrf') || '';
  var toastEl = document.getElementById('toast');
  var toastTimer = null;

  function toast(msg, type) {
    if (!toastEl) { return; }
    toastEl.textContent = msg;
    toastEl.className = 'toast show ' + (type || '');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toastEl.className = 'toast'; }, type === 'err' ? 7000 : 4500);
  }

  // bar chart heights
  document.querySelectorAll('.bar-fill[data-h]').forEach(function (el) {
    var h = parseInt(el.getAttribute('data-h'), 10) || 0;
    requestAnimationFrame(function () { el.style.height = Math.max(2, h) + '%'; });
  });

  // confirm before destructive buttons
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-confirm]');
    if (b && !b.hasAttribute('data-action') && !window.confirm(b.getAttribute('data-confirm'))) {
      e.preventDefault();
    }
  }, true);

  // show / hide password
  document.querySelectorAll('[data-toggle-pass]').forEach(function (b) {
    b.addEventListener('click', function () {
      var i = document.getElementById(b.getAttribute('data-toggle-pass'));
      if (!i) { return; }
      i.type = i.type === 'password' ? 'text' : 'password';
      b.textContent = i.type === 'password' ? 'Show' : 'Hide';
    });
  });

  // copy buttons
  document.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      var el = document.getElementById(b.getAttribute('data-copy'));
      if (!el) { return; }
      var text = el.textContent.trim();
      var done = function () { toast('Copied', 'ok'); };
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(done, function () { fallbackCopy(text); done(); });
      } else { fallbackCopy(text); done(); }
    });
  });
  function fallbackCopy(text) {
    var t = document.createElement('textarea');
    t.value = text; t.setAttribute('readonly', '');
    t.style.position = 'fixed'; t.style.opacity = '0';
    document.body.appendChild(t); t.select();
    try { document.execCommand('copy'); } catch (e) { /* ignore */ }
    document.body.removeChild(t);
  }

  // AJAX action buttons
  document.querySelectorAll('[data-action]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (b.hasAttribute('data-confirm') && !window.confirm(b.getAttribute('data-confirm'))) { return; }
      var fd = new FormData();
      var formId = b.getAttribute('data-form');
      if (formId) {
        var f = document.getElementById(formId);
        if (f) {
          var map = { imap_host: 'host', imap_port: 'port', imap_secure: 'secure', imap_user: 'user', imap_pass: 'pass', imap_folder: 'folder' };
          Object.keys(map).forEach(function (k) {
            var el = f.querySelector('[name="' + k + '"]');
            if (el) { fd.append(map[k], el.value); }
          });
        }
      }
      var tokField = b.getAttribute('data-field-token');
      if (tokField) {
        var ti = document.getElementById(tokField);
        fd.append('token', ti ? ti.value.trim() : '');
      }
      if (b.getAttribute('data-reload')) { fd.append('reload', '1'); }
      if (b.getAttribute('data-id')) { fd.append('id', b.getAttribute('data-id')); }
      if (b.getAttribute('data-value')) { fd.append('value', b.getAttribute('data-value')); }
      fd.append('action', b.getAttribute('data-action'));
      fd.append('csrf', csrf);
      var label = b.innerHTML;
      b.disabled = true;
      b.textContent = 'Working...';
      fetch('ajax.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          toast(j.message || (j.ok ? 'Done' : 'Failed'), j.ok ? 'ok' : 'err');
          if (j.ok && j.reload) { setTimeout(function () { location.reload(); }, 1300); }
        })
        .catch(function () { toast('Network error. Try again.', 'err'); })
        .finally(function () { b.disabled = false; b.innerHTML = label; });
    });
  });
})();
