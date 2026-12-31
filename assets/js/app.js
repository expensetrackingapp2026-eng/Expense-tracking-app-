/* ==========================================================================
   Expense Tracker — shared UI helpers
   Loaded on every page by includes/footer.php
   ========================================================================== */
(function () {
  'use strict';

  /* ── Toast ─────────────────────────────────────────────────────────── */
  var toastEl = null;
  function toast(msg, type) {
    if (!toastEl) toastEl = document.getElementById('toast');
    if (!toastEl) return;
    toastEl.textContent = msg;
    toastEl.className = type === 'err' ? 'show err' : 'show';
    clearTimeout(toastEl._t);
    toastEl._t = setTimeout(function () { toastEl.className = ''; }, 3200);
  }
  window.toast = toast;

  /* ── Money formatting (₹) ──────────────────────────────────────────── */
  window.formatINR = function (n, decimals) {
    var d = decimals === undefined ? 2 : decimals;
    n = Number(n) || 0;
    var neg = n < 0;
    n = Math.abs(n);
    var parts = n.toFixed(d).split('.');
    parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    return (neg ? '−₹' : '₹') + parts.join('.');
  };

  /* ── Count-up animation for stat values ────────────────────────────── */
  window.countUp = function (el, target, prefix, decimals) {
    if (!el) return;
    prefix = prefix || '₹';
    decimals = decimals === undefined ? 2 : decimals;
    target = Number(target) || 0;
    var dur = 700, start = null;
    function step(ts) {
      if (start === null) start = ts;
      var p = Math.min((ts - start) / dur, 1);
      var eased = 1 - Math.pow(1 - p, 3);
      var v = target * eased;
      el.textContent = prefix + v.toLocaleString('en-IN', {
        minimumFractionDigits: decimals, maximumFractionDigits: decimals
      });
      if (p < 1) requestAnimationFrame(step);
    }
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      el.textContent = prefix + target.toLocaleString('en-IN', {
        minimumFractionDigits: decimals, maximumFractionDigits: decimals
      });
      return;
    }
    requestAnimationFrame(step);
  };

  /* ── Confirm before destructive actions ────────────────────────────── */
  window.confirmAction = function (form, message) {
    if (form && window.confirm(message || 'Are you sure? This cannot be undone.')) {
      var btn = form.querySelector('[type="submit"]');
      if (btn) { btn.disabled = true; btn.dataset.label = btn.textContent; btn.textContent = 'Please wait…'; }
      return true;
    }
    return false;
  };

  /* ── Client-side form validation helper ────────────────────────────── */
  window.validateForm = function (form) {
    var ok = true;
    var fields = form.querySelectorAll('[data-required]');
    fields.forEach(function (f) {
      var wrap = f.closest('.field');
      var err = wrap ? wrap.querySelector('.field-error') : null;
      var val = (f.value || '').trim();
      var msg = '';
      if (!val) {
        msg = f.dataset.required || 'This field is required.';
      } else if (f.type === 'number' || f.dataset.type === 'amount') {
        var n = parseFloat(val);
        if (isNaN(n)) msg = 'Enter a valid number.';
        else if (f.min !== '' && n < parseFloat(f.min)) msg = 'Must be at least ' + f.min + '.';
        else if (f.max !== '' && n > parseFloat(f.max)) msg = 'Must be at most ' + f.max + '.';
      }
      if (msg) {
        ok = false;
        f.classList.add('is-invalid');
        if (err) { err.textContent = msg; err.style.display = 'block'; }
      } else {
        f.classList.remove('is-invalid');
        if (err) { err.style.display = 'none'; }
      }
    });
    if (!ok) {
      var first = form.querySelector('.is-invalid');
      if (first) first.focus();
      toast('Please fix the highlighted fields.', 'err');
    }
    return ok;
  };

  /* ── Chart.js global theme (safe no-op if Chart is absent) ─────────── */
  window.themeChart = function () {
    if (typeof Chart === 'undefined') return;
    Chart.defaults.font.family = "'Inter', sans-serif";
    Chart.defaults.font.size = 11;
    Chart.defaults.color = '#96A586';
    Chart.defaults.borderColor = 'rgba(233,241,221,0.07)';
    Chart.defaults.plugins.tooltip.backgroundColor = '#243018';
    Chart.defaults.plugins.tooltip.borderColor = 'rgba(198,242,78,0.35)';
    Chart.defaults.plugins.tooltip.borderWidth = 1;
    Chart.defaults.plugins.tooltip.titleColor = '#E9F1DD';
    Chart.defaults.plugins.tooltip.bodyColor = '#E9F1DD';
    Chart.defaults.plugins.tooltip.padding = 10;
    Chart.defaults.plugins.tooltip.cornerRadius = 10;
    Chart.defaults.plugins.tooltip.displayColors = false;
  };

  /* ── Live "unsaved changes" guard for edit forms ───────────────────── */
  document.addEventListener('DOMContentLoaded', function () {
    var f = document.querySelectorAll('form[data-dirty-guard]');
    f.forEach(function (form) {
      var initial = new FormData(form);
      form.addEventListener('submit', function () { form._dirty = false; });
      form.addEventListener('input', function () {
        var now = new FormData(form);
        var changed = false;
        now.forEach(function (v, k) { if (initial.get(k) !== v) changed = true; });
        form._dirty = changed;
      });
    });
  });
})();
