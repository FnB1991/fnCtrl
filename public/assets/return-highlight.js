(() => {
  if (document.getElementById('verification-review')) return;
  const id = location.hash.slice(1);
  if (!id) return;
  const row = document.getElementById(id);
  if (!row) return;
  row.classList.add('return-highlight');
  row.scrollIntoView({ block: 'center', behavior: 'smooth' });
  window.setTimeout(() => row.classList.remove('return-highlight'), 2200);
})();
