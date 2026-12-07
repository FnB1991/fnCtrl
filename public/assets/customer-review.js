/* v2.3.0: texts a script needs when the page did not provide one come from the page's language catalogue (#fn-i18n), never an English literal */
window.fnI18n =
  window.fnI18n ||
  function (k) {
    try {
      const el = document.getElementById('fn-i18n');
      const c = el ? JSON.parse(el.textContent || '{}') : {};
      return c[k] || '';
    } catch (e) {
      return '';
    }
  };
(() => {
  'use strict';
  const selectAll = document.getElementById('customer-review-select-all');
  if (selectAll) {
    const boxes = () => [...document.querySelectorAll('input[name="review_ids[]"]')];
    selectAll.addEventListener('change', () => {
      boxes().forEach((box) => {
        box.checked = selectAll.checked;
      });
      selectAll.indeterminate = false;
    });
    document.addEventListener('change', (event) => {
      if (!(event.target instanceof HTMLInputElement) || event.target.name !== 'review_ids[]') return;
      const all = boxes(),
        checked = all.filter((box) => box.checked).length;
      selectAll.checked = all.length > 0 && checked === all.length;
      selectAll.indeterminate = checked > 0 && checked < all.length;
    });
  }
  function dataPaused(text, button) {
    return text === (button.dataset.labelPaused || window.fnI18n('js_paused'));
  }
  document.querySelectorAll('[data-bulk-decision]').forEach((button) =>
    button.addEventListener('click', () => {
      const input = button.closest('form')?.querySelector('input[name="decision"]');
      if (input) input.value = button.dataset.bulkDecision || 'reject';
    })
  );
  const button = document.getElementById('customer-verify-all');
  if (!button) return;
  const output = document.getElementById('customer-verify-progress');
  let running = false;
  button.addEventListener('click', async () => {
    if (running) return;
    running = true;
    button.disabled = true;
    let after = 0,
      total = 0,
      verified = 0,
      review = 0,
      failed = 0,
      done = false;
    try {
      while (!done) {
        const body = new URLSearchParams({ after_id: String(after), limit: '5', _csrf: button.dataset.csrf || '' });
        const response = await fetch(button.dataset.endpoint, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
          body,
        });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.error || window.fnI18n('js_verification_failed'));
        total += Number(data.processed || 0);
        verified += Number(data.verified || 0);
        review += Number(data.review || 0);
        failed += Number(data.failed || 0);
        after = Number(data.last_id || after);
        done = Boolean(data.done);
        output.textContent = data.paused
          ? button.dataset.labelPaused || window.fnI18n('js_paused')
          : `${button.dataset.labelProcessed || window.fnI18n('js_processed')}: ${total} · ${button.dataset.labelVerified || window.fnI18n('js_verified')}: ${verified} · ${button.dataset.labelReview || window.fnI18n('js_review')}: ${review} · ${button.dataset.labelFailed || window.fnI18n('js_failed')}: ${failed}`;
        if (data.paused || data.processed === 0) done = true;
      }
      if (done && !dataPaused(output.textContent, button))
        output.textContent += ' · ' + (button.dataset.labelComplete || window.fnI18n('js_complete'));
    } catch (error) {
      output.textContent = error.message || window.fnI18n('js_verification_failed');
    } finally {
      running = false;
      button.disabled = false;
    }
  });
})();
