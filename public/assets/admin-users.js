(() => {
  'use strict';
  const userDialog = document.getElementById('userDialog');
  const roleDialog = document.getElementById('roleDialog');
  const closeDialog = (d) => {
    if (d?.open) d.close();
  };
  document.addEventListener('click', async (e) => {
    const close = e.target.closest('[data-dialog-close]');
    if (close) {
      closeDialog(close.closest('dialog'));
      return;
    }
    const userBtn = e.target.closest('[data-user-dialog]');
    if (userBtn) {
      const box = userDialog?.querySelector('[data-dialog-content]');
      if (!box) return;
      box.innerHTML = '<p>…</p>';
      userDialog.showModal();
      try {
        const mode = userBtn.dataset.userDialog;
        const url =
          mode === 'create'
            ? 'index.php?p=user-dialog&mode=create'
            : `index.php?p=user-dialog&id=${encodeURIComponent(userBtn.dataset.userId)}&mode=${encodeURIComponent(mode)}`;
        const r = await fetch(url, { headers: { 'X-Requested-With': 'fetch' } });
        box.innerHTML = await r.text();
      } catch (_) {
        box.textContent = userDialog.dataset.labelLoadError || '';
      }
      return;
    }
    const roleBtn = e.target.closest('[data-role-dialog]');
    if (roleBtn) {
      const box = roleDialog?.querySelector('[data-role-dialog-content]');
      if (!box) return;
      const mode = roleBtn.dataset.roleDialog;
      const roleKey = roleBtn.dataset.roleKey || '';
      const data = {
        mode,
        roleKey,
        en: roleBtn.dataset.nameEn || '',
        pt: roleBtn.dataset.namePt || '',
        nl: roleBtn.dataset.nameNl || '',
      };
      box.innerHTML = roleForm(data);
      roleDialog.showModal();
      return;
    }
    const temp = e.target.closest('[data-temp-password]');
    if (temp) {
      const form = temp.closest('form');
      const result = form?.querySelector('[data-temp-password-result]');
      if (!form || !result) return;
      const fd = new FormData(form);
      fd.set('action', 'temporary_password');
      fd.set('id', temp.dataset.userId);
      temp.disabled = true;
      try {
        const r = await fetch(form.getAttribute('action') || 'index.php?p=users', {
          method: 'POST',
          body: fd,
          headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' },
        });
        const data = await r.json();
        if (!data.ok) throw new Error(data.error || userDialog.dataset.labelLoadError || '');
        result.hidden = false;
        result.innerHTML = '';
        const label = document.createElement('strong');
        label.textContent = temp.dataset.tempLabel || userDialog.dataset.labelTemp || '';
        const code = document.createElement('code');
        code.textContent = data.password;
        result.append(label, code);
      } catch (err) {
        result.hidden = false;
        result.textContent = err.message;
      } finally {
        temp.disabled = false;
      }
      return;
    }
    const tab = e.target.closest('[data-user-tab]');
    if (tab) {
      const dialog = tab.closest('dialog');
      dialog.querySelectorAll('[data-user-tab]').forEach((x) => {
        x.classList.toggle('active', x === tab);
        x.setAttribute('aria-selected', x === tab ? 'true' : 'false');
      });
      dialog.querySelectorAll('[data-user-panel]').forEach((x) => {
        const active = x.dataset.userPanel === tab.dataset.userTab;
        x.classList.toggle('active', active);
        x.hidden = !active;
      });
      return;
    }
  });
  document.addEventListener('submit', async (e) => {
    const form = e.target.closest('.user-edit-form,.user-exceptions-form');
    if (!form) return;
    e.preventDefault();
    const box = form.closest('[data-user-panel]') || form;
    let alert = box.querySelector('.dialog-form-error');
    if (!alert) {
      alert = document.createElement('div');
      alert.className = 'alert error dialog-form-error';
      box.prepend(alert);
    }
    alert.hidden = true;
    try {
      const fd = new FormData(form, e.submitter || undefined);
      if (e.submitter?.name === 'action') fd.set('action', e.submitter.value);
      const r = await fetch(form.getAttribute('action') || 'index.php?p=users', {
        method: 'POST',
        body: fd,
        headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' },
      });
      const data = await r.json();
      if (!data.ok) throw new Error(data.error || userDialog.dataset.labelLoadError || '');
      closeDialog(userDialog);
      location.reload();
    } catch (err) {
      alert.textContent = err.message;
      alert.hidden = false;
    }
  });
  document.addEventListener('change', (e) => {
    if (!e.target.matches('[data-matrix-perm]')) return;
    const input = e.target;
    const table = input.closest('table');
    const col = input.closest('td').cellIndex;
    const deps = {
      'shipments.print': 'shipments.view',
      'shipments.correct': 'shipments.view',
      'shipments.cancel': 'shipments.view',
      'customers.edit': 'customers.view',
      'carriers.edit': 'carriers.view',
      'loading.confirm': 'loading.view',
    };
    const findInRole = (perm) =>
      [...table.querySelectorAll(`[data-matrix-perm="${perm}"]`)].find((x) => x.closest('td')?.cellIndex === col) ||
      null;
    const perm = input.dataset.matrixPerm;
    if (input.checked && deps[perm]) {
      const dep = findInRole(deps[perm]);
      if (dep) dep.checked = true;
    }
    if (!input.checked)
      for (const [child, parent] of Object.entries(deps))
        if (parent === perm) {
          const dependent = findInRole(child);
          if (dependent) dependent.checked = false;
        }
  });
  document.addEventListener('input', (e) => {
    if (e.target.matches('[data-delete-login]')) {
      const form = e.target.closest('form');
      const submit = form?.querySelector('[data-delete-submit]');
      if (submit) submit.disabled = e.target.value !== e.target.dataset.expectedLogin;
    }
  });
  document.addEventListener('change', (e) => {
    if (!e.target.matches('[data-exception-perm]')) return;
    const form = e.target.form;
    const deps = {
      'shipments.print': 'shipments.view',
      'shipments.correct': 'shipments.view',
      'shipments.cancel': 'shipments.view',
      'customers.edit': 'customers.view',
      'carriers.edit': 'carriers.view',
      'loading.confirm': 'loading.view',
    };
    const p = e.target.dataset.exceptionPerm;
    if (e.target.checked && deps[p]) {
      const d = form.querySelector(`[data-exception-perm="${deps[p]}"]`);
      if (d) d.checked = true;
    }
    if (!e.target.checked)
      for (const [k, v] of Object.entries(deps))
        if (v === p) {
          const d = form.querySelector(`[data-exception-perm="${k}"]`);
          if (d) d.checked = false;
        }
  });
  function roleForm(d) {
    const isCreate = d.mode === 'create';
    const action = isCreate ? 'create_role' : 'rename_role';
    const l = roleDialog.dataset;
    return `<div class="dialog-head"><h2>${esc(isCreate ? l.labelCreate : l.labelRename)}</h2><button type="button" class="icon-btn" data-dialog-close aria-label="${esc(l.labelCancel)}">×</button></div><form method="post" action="index.php?p=users">${csrfInput()}<input type="hidden" name="action" value="${action}"><input type="hidden" name="role_key" value="${esc(d.roleKey)}"><div class="dialog-fields"><label>${esc(l.labelEn)}<input name="name_en" value="${esc(d.en)}" required maxlength="80"></label><label>${esc(l.labelPt)}<input name="name_pt" value="${esc(d.pt)}" required maxlength="80"></label><label>${esc(l.labelNl)}<input name="name_nl" value="${esc(d.nl)}" required maxlength="80"></label>${isCreate ? `<label>${esc(l.labelCopy)}<select name="copy_from"><option value="operator">${esc(l.labelOperator)}</option><option value="viewer">${esc(l.labelViewer)}</option><option value="none">${esc(l.labelNone)}</option></select></label>` : ''}</div><div class="dialog-actions"><button type="button" class="btn-secondary" data-dialog-close>${esc(l.labelCancel)}</button><button class="btn-primary">${esc(l.labelSave)}</button></div></form>${isCreate ? '' : `<form method="post" action="index.php?p=users" class="role-delete-form">${csrfInput()}<input type="hidden" name="action" value="delete_role"><input type="hidden" name="role_key" value="${esc(d.roleKey)}"><button class="btn-danger btn-sm">${esc(l.labelDelete)}</button></form>`}`;
  }
  function csrfInput() {
    const v = document.querySelector('input[name="_csrf"]')?.value || '';
    return `<input type="hidden" name="_csrf" value="${esc(v)}">`;
  }
  function esc(v) {
    return window.fnEscapeHtml(v);
  } // defined by app.js, loaded on every page
  for (const d of [userDialog, roleDialog]) {
    d?.addEventListener('click', (e) => {
      if (e.target === d) d.close();
    });
    d?.addEventListener('cancel', () => {});
  }
})();
