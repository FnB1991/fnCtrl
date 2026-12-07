document.addEventListener('click', (event) => {
  const trigger = event.target.closest('[data-scroll-target]');
  if (!trigger) return;
  event.preventDefault();
  const target = document.getElementById(trigger.dataset.scrollTarget || '');
  if (target) target.scrollIntoView({ behavior: 'smooth', block: 'start' });
});
