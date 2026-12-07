(() => {
  const dialogs = [...document.querySelectorAll('.confirm-dialog')];
  document.querySelectorAll('[data-open-update-dialog]').forEach((button) =>
    button.addEventListener('click', () => {
      const id = button.dataset.openUpdateDialog === 'rollback' ? 'rollback-update-dialog' : 'apply-update-dialog';
      const dialog = document.getElementById(id);
      if (dialog && !dialog.open) dialog.showModal();
    })
  );
  document
    .querySelectorAll('[data-close-confirm]')
    .forEach((button) => button.addEventListener('click', () => button.closest('dialog')?.close()));
  dialogs.forEach((dialog) => {
    const form = dialog.querySelector('form');
    if (!form) return;
    const password = form.querySelector('input[name=password]');
    const check = form.querySelector('input[name=understand]');
    const submit = form.querySelector('button[type=submit]');
    const update = () => {
      submit.disabled = !(password.value.trim() && check.checked);
    };
    password.addEventListener('input', update);
    check.addEventListener('change', update);
    update();
    dialog.addEventListener('click', (event) => {
      if (event.target === dialog) dialog.close();
    });
  });
})();
