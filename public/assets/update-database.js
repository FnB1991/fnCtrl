(function () {
  const dialog = document.getElementById('migrationConfirmDialog');
  const openButton = document.getElementById('open-migration-confirm');
  const checkbox = document.getElementById('understand-migrations');
  const submit = document.getElementById('confirm-migration-submit');
  if (!dialog || !openButton) return;
  openButton.addEventListener('click', () => dialog.showModal());
  checkbox?.addEventListener('change', () => {
    if (submit) submit.disabled = !checkbox.checked;
  });
  dialog.addEventListener('click', (event) => {
    if (event.target.matches('[data-close-migration]') || event.target === dialog) dialog.close();
  });
})();
