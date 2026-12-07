(function () {
  const country = document.getElementById('customer-country');
  const iso = document.getElementById('customer-iso');
  if (country && iso) {
    let manual = false;
    iso.addEventListener('input', () => {
      manual = true;
    });
    country.addEventListener('change', async () => {
      if (manual) return;
      try {
        const response = await fetch('index.php?p=country-iso&country=' + encodeURIComponent(country.value), {
          credentials: 'same-origin',
          headers: { Accept: 'application/json' },
        });
        if (!response.ok) return;
        const data = await response.json();
        iso.value = data.iso || '';
      } catch (_error) {}
    });
  }
  const review = document.getElementById('verification-review');
  if (review) {
    const focusReview = () => {
      review.scrollIntoView({ block: 'start', behavior: 'instant' });
      const button = review.querySelector('[data-review-use-suggestion]') || review.querySelector('button');
      if (button) button.focus({ preventScroll: true });
      else review.focus({ preventScroll: true });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', focusReview, { once: true });
    else focusReview();
  }
  document.querySelectorAll('[data-auto-dismiss]').forEach((node) => {
    const dismiss = () => node.remove();
    const timer = window.setTimeout(dismiss, 6500);
    node.addEventListener(
      'click',
      () => {
        window.clearTimeout(timer);
        dismiss();
      },
      { once: true }
    );
  });
})();
