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
(function () {
  const page = document.getElementById('shipments-page');
  if (!page) return;
  const dialogs = {
    correct: document.getElementById('shipment-correct-dialog'),
    history: document.getElementById('shipment-history-dialog'),
    reprint: document.getElementById('shipment-reprint-dialog'),
    cancel: document.getElementById('shipment-cancel-dialog'),
  };
  const close = (dialog) => {
    if (dialog?.open) dialog.close();
  };
  const shipmentMenus = [...page.querySelectorAll('.shipment-more')];
  const menuPanels = new WeakMap();
  shipmentMenus.forEach((details) => {
    const panel = details.querySelector('.shipment-more-menu');
    if (panel) menuPanels.set(details, panel);
  });
  const panelFor = (details) => menuPanels.get(details) || details.querySelector('.shipment-more-menu');
  const restoreShipmentMenu = (details) => {
    const panel = panelFor(details);
    if (!panel) return;
    panel.classList.remove('is-positioned');
    if (panel.parentElement !== details) details.appendChild(panel);
    panel.classList.remove('shipment-more-menu-portal');
    ['position', 'left', 'top', 'right'].forEach((prop) => panel.style.removeProperty(prop));
  };
  const closeShipmentMenu = (details) => {
    if (!details) return;
    const panel = panelFor(details);
    panel?.classList.remove('is-positioned');
    details.open = false;
    restoreShipmentMenu(details);
  };
  const positionShipmentMenu = (details) => {
    const panel = panelFor(details);
    const summary = details.querySelector('summary');
    if (!panel || !summary) return;
    panel.classList.remove('is-positioned');
    if (panel.parentElement !== document.body) document.body.appendChild(panel);
    panel.classList.add('shipment-more-menu-portal');
    panel.style.position = 'fixed';
    panel.style.left = '0px';
    panel.style.top = '0px';
    panel.style.right = 'auto';
    const anchor = summary.getBoundingClientRect();
    const menu = panel.getBoundingClientRect();
    const width = menu.width || 160;
    const height = menu.height || 120;
    let left;
    if (anchor.right + width + 8 <= window.innerWidth) left = anchor.right + 6;
    else if (anchor.left - width - 8 >= 8) left = anchor.left - width - 6;
    else left = Math.max(8, Math.min(anchor.right - width, window.innerWidth - width - 8));
    let top = anchor.top;
    if (top + height > window.innerHeight - 8) top = Math.max(8, window.innerHeight - height - 8);
    panel.style.left = left + 'px';
    panel.style.top = top + 'px';
    panel.classList.add('is-positioned');
  };
  const openShipmentMenu = (details) => {
    shipmentMenus.forEach((menu) => {
      if (menu !== details && menu.open) closeShipmentMenu(menu);
    });
    positionShipmentMenu(details);
    details.open = true;
    const first = panelFor(details)?.querySelector('button:not([disabled]),a[href]');
    if (first) requestAnimationFrame(() => first.focus());
  };
  shipmentMenus.forEach((details) => {
    const summary = details.querySelector('summary');
    summary?.addEventListener('click', (event) => {
      event.preventDefault();
      if (details.open) closeShipmentMenu(details);
      else openShipmentMenu(details);
    });
  });
  document.addEventListener('click', (event) => {
    if (event.target.closest?.('.shipment-more') || event.target.closest?.('.shipment-more-menu')) return;
    shipmentMenus.forEach((menu) => {
      if (menu.open) closeShipmentMenu(menu);
    });
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      const opened = shipmentMenus.find((menu) => menu.open);
      if (opened) {
        closeShipmentMenu(opened);
        opened.querySelector('summary')?.focus();
      }
      return;
    }
    if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
    const menu = event.target.closest?.('.shipment-more-menu');
    if (!menu) return;
    const items = [...menu.querySelectorAll('button:not([disabled]),a[href]')];
    if (!items.length) return;
    const index = items.indexOf(document.activeElement);
    const next = event.key === 'ArrowDown' ? (index + 1) % items.length : index <= 0 ? items.length - 1 : index - 1;
    event.preventDefault();
    items[next].focus();
  });
  const repositionOpenMenus = () => shipmentMenus.filter((menu) => menu.open).forEach(positionShipmentMenu);
  const hoverCloseTimers = new WeakMap();
  const finePointer = window.matchMedia?.('(hover:hover) and (pointer:fine)').matches;
  if (finePointer) {
    shipmentMenus.forEach((details) => {
      const panel = panelFor(details);
      const cancel = () => {
        const timer = hoverCloseTimers.get(details);
        if (timer) clearTimeout(timer);
        hoverCloseTimers.delete(details);
      };
      const schedule = () => {
        cancel();
        const timer = setTimeout(() => {
          if (details.open) closeShipmentMenu(details);
        }, 400);
        hoverCloseTimers.set(details, timer);
      };
      details.addEventListener('pointerenter', cancel);
      details.addEventListener('pointerleave', schedule);
      panel?.addEventListener('pointerenter', cancel);
      panel?.addEventListener('pointerleave', schedule);
    });
  }
  window.addEventListener('resize', () =>
    shipmentMenus.forEach((menu) => {
      if (menu.open) closeShipmentMenu(menu);
    })
  );
  window.addEventListener('scroll', repositionOpenMenus, true);
  page
    .querySelectorAll('[data-dialog-close]')
    .forEach((button) => button.addEventListener('click', () => close(button.closest('dialog'))));
  Object.values(dialogs).forEach((dialog) =>
    dialog?.addEventListener('click', (event) => {
      if (event.target === dialog) close(dialog);
    })
  );

  async function loadPartial(url, target) {
    target.textContent = '';
    const loading = document.createElement('p');
    loading.className = 'muted';
    loading.textContent = (page.dataset.loading || window.fnI18n('js_loading')) + '…';
    target.append(loading);
    try {
      const response = await fetch(url, {
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
      });
      const html = await response.text();
      if (!response.ok) throw new Error(html || page.dataset.requestFailed || window.fnI18n('js_request_failed'));
      target.innerHTML = html;
      target.querySelectorAll('[data-shipment-form]').forEach((form) => window.fnShipmentForm?.init(form));
    } catch (error) {
      target.textContent = error.message;
    }
  }

  page.querySelectorAll('[data-shipment-dialog]').forEach((button) =>
    button.addEventListener('click', async () => {
      const type = button.dataset.shipmentDialog;
      const dialog = dialogs[type];
      const sh = button.dataset.sh;
      {
        const owner = shipmentMenus.find((menu) => panelFor(menu)?.contains(button));
        if (owner) closeShipmentMenu(owner);
      }
      if (!dialog) return;
      if (type === 'correct') {
        dialog.querySelector('h2').textContent = (page.dataset.correct || window.fnI18n('js_correct')) + ' · ' + sh;
        dialog.showModal();
        await loadPartial(button.dataset.url, document.getElementById('shipment-correct-content'));
      }
      if (type === 'history') {
        dialog.querySelector('h2').textContent = (page.dataset.history || window.fnI18n('js_history')) + ' · ' + sh;
        dialog.showModal();
        await loadPartial(button.dataset.url, document.getElementById('shipment-history-content'));
      }
      if (type === 'cancel' || type === 'reprint') {
        const form = dialog.querySelector('form');
        form.elements.sh.value = sh;
        const summaryTemplate = type === 'reprint' ? page.dataset.summaryReprint : page.dataset.summaryCancel;
        form.querySelector('[data-shipment-summary]').textContent = (summaryTemplate || '')
          .replace('{sh}', sh)
          .replace('{customer}', button.dataset.company || '')
          .replace('{pallets}', button.dataset.pallets || '');
        form.querySelector('[name=reason]').value = '';
        form.querySelector('.dialog-error').hidden = true;
        dialog.showModal();
        form.querySelector('[name=reason]').focus();
      }
    })
  );

  page.querySelectorAll('[data-shipment-action]').forEach((form) =>
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const dialog = form.closest('dialog');
      const error = form.querySelector('.dialog-error');
      const submit = form.querySelector('button[type=submit],button:not([type])');
      error.hidden = true;
      const isReprint = form.elements.action.value === 'reprint'; // v1.3.0-pl2: reprint opens the print page in this tab (print dialog), no new tab
      if (submit) submit.disabled = true;
      try {
        const response = await fetch('index.php?p=shipments', {
          method: 'POST',
          body: new FormData(form),
          credentials: 'same-origin',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        const data = await response.json();
        if (!response.ok || !data.ok)
          throw new Error(data.message || page.dataset.requestFailed || window.fnI18n('js_request_failed'));
        close(dialog);
        if (isReprint && data.url) {
          window.location.href = data.url;
          return;
        }
        window.location.reload();
      } catch (err) {
        error.textContent = err.message;
        error.hidden = false;
      } finally {
        if (submit) submit.disabled = false;
      }
    })
  );
})();
