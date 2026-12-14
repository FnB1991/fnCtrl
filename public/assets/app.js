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
document.addEventListener('keydown', (e) => {
  if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 'k') {
    const search = document.getElementById('global-search-input');
    if (!search) return;
    e.preventDefault();
    search.focus();
    search.select();
  }
});

// v2.0.0: "/" shortcut (GitHub/Slack-style) focuses global search, unless the user is already typing
// somewhere else. "Recent searches" dropdown reads/writes a small localStorage list; shown on focus
// when the field is empty, hidden on blur/Escape/outside click or once the user starts typing.
document.addEventListener('keydown', (e) => {
  if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
  const active = document.activeElement;
  const tag = active && active.tagName ? active.tagName.toLowerCase() : '';
  if (tag === 'input' || tag === 'textarea' || tag === 'select' || (active && active.isContentEditable)) return;
  const search = document.getElementById('global-search-input');
  if (!search) return;
  e.preventDefault();
  search.focus();
  search.select();
});
// UI-08: a dropdown that opens from its button's left edge (Customers Import / Export) is aligned to the button's
// right edge instead when it would otherwise run past the right edge of the screen (long PT / NL labels on phones).
document.addEventListener(
  'toggle',
  (e) => {
    const menu = e.target;
    if (!(menu instanceof HTMLDetailsElement) || !menu.open || !menu.matches('.import-export-menu')) return;
    const panel = menu.querySelector('.import-export-dropdown');
    if (!panel) return;
    panel.classList.remove('align-end');
    if (panel.getBoundingClientRect().right > document.documentElement.clientWidth - 8)
      panel.classList.add('align-end');
  },
  true
);
// UI-13: on phones the full search placeholder ("Search SH, CRN, customer or carrier…") does not fit the top bar and
// was cut off mid-word; there it shows the shorter text from data-placeholder-short (the aria-label keeps the full one).
(function () {
  const search = document.getElementById('global-search-input');
  if (!search || !search.dataset.placeholderShort) return;
  const full = search.placeholder,
    phone = window.matchMedia('(max-width:760px)');
  const apply = () => (search.placeholder = phone.matches ? search.dataset.placeholderShort : full);
  apply();
  phone.addEventListener('change', apply);
})();
(function () {
  /* 2.3.0 (S2): recent searches are kept per user (an opaque key from the server) and cleared when signing out */
  const RECENT_KEY = 'fnctrl_recent_searches_' + (document.body.dataset.searchKey || 'anon'),
    RECENT_MAX = 5;
  try {
    localStorage.removeItem('fnctrl_recent_searches');
  } catch (e) {}
  function getRecent() {
    try {
      const v = JSON.parse(localStorage.getItem(RECENT_KEY) || '[]');
      return Array.isArray(v) ? v.filter((x) => typeof x === 'string' && x.trim() !== '') : [];
    } catch (e) {
      return [];
    }
  }
  function saveRecent(q) {
    q = (q || '').trim();
    if (q === '') return;
    let list = getRecent().filter((x) => x !== q);
    list.unshift(q);
    try {
      localStorage.setItem(RECENT_KEY, JSON.stringify(list.slice(0, RECENT_MAX)));
    } catch (e) {}
  }
  // DUP-09: the one HTML escaper of the scripts (also used by admin-users.js through window.fnEscapeHtml)
  window.fnEscapeHtml = (s) =>
    String(s ?? '').replace(
      /[&<>"']/g,
      (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]
    );
  function escapeHtml(s) {
    return window.fnEscapeHtml(s);
  }
  function renderRecent() {
    const input = document.getElementById('global-search-input'),
      box = document.getElementById('global-search-recent');
    if (!input || !box) return;
    const list = getRecent();
    if (!list.length || input.value.trim() !== '') {
      box.hidden = true;
      box.innerHTML = '';
      return;
    }
    box.innerHTML = list.map((q) => '<button type="button">' + escapeHtml(q) + '</button>').join('');
    box.hidden = false;
  }
  function hideRecent() {
    const box = document.getElementById('global-search-recent');
    if (box) box.hidden = true;
  }
  document.addEventListener('focusin', (e) => {
    if (e.target && e.target.id === 'global-search-input') renderRecent();
  });
  document.addEventListener('input', (e) => {
    if (e.target && e.target.id === 'global-search-input') renderRecent();
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') hideRecent();
  });
  document.addEventListener('click', (e) => {
    const box = document.getElementById('global-search-recent');
    if (!box) return;
    const btn = e.target.closest && e.target.closest('#global-search-recent button');
    if (btn) {
      const input = document.getElementById('global-search-input');
      if (input) {
        input.value = btn.textContent;
        const form = input.closest('form');
        if (form) form.submit();
      }
      return;
    }
    if (e.target.id !== 'global-search-input' && !box.contains(e.target)) hideRecent();
  });
  document.addEventListener('submit', (e) => {
    const form = e.target;
    if (form && form.classList && form.classList.contains('global-search')) {
      const input = document.getElementById('global-search-input');
      if (input) saveRecent(input.value);
    }
  });
})();

function loadingBatchScannable(x) {
  return (Number(x.pallet_total) || 0) === 0 || (Number(x.pallet_scanned) || 0) >= (Number(x.pallet_total) || 0);
}
/* 2.12.0 (UX-01): the loading state of a row, derived from its pallets like the server-rendered rows (loading.php) */
function loadingRowState(total, scanned) {
  total = Number(total) || 0;
  scanned = Math.min(total, Number(scanned) || 0);
  if (total === 0) return 'none';
  return scanned >= total ? 'ready' : scanned > 0 ? 'progress' : 'new';
}
/* 2.12.0 (UX-01B): what the batch bar offers for a selection. rows: [{total, done}] (active pallets, scanned).
   mode: 'empty' | 'too_many' (more than max shipments) | 'start' (nothing scanned) | 'continue' (some scanned) |
   'confirm' (every pallet of every selected shipment scanned, or no pallets at all). */
function loadingBatchState(rows, max) {
  const count = rows.length;
  let total = 0,
    done = 0;
  rows.forEach((r) => {
    const t = Number(r.total) || 0;
    total += t;
    done += Math.min(t, Number(r.done) || 0);
  });
  let mode = 'start';
  if (count === 0) mode = 'empty';
  else if (max > 0 && count > max) mode = 'too_many';
  else if (done >= total) mode = 'confirm';
  else if (done > 0) mode = 'continue';
  return { count, total, done, mode };
}
function updateLoadingBatchBar() {
  const bar = document.getElementById('loading-batch-bar');
  if (!bar) return;
  const checks = [...document.querySelectorAll('.loading-batch-check')];
  const checked = checks.filter((c) => c.checked);
  const openBtn = document.getElementById('loading-batch-open');
  const scanBtn = document.getElementById('loading-batch-scan-open');
  const all = document.getElementById('loading-batch-all');
  const b = bar.dataset;
  const fill = (t, v) => String(t || '').replace(/\{(\w+)\}/g, (m, k) => (v[k] !== undefined ? String(v[k]) : m));
  // 2026-11-24 (post-release review) / 2.2.3 (audit D1): the bar floats at the bottom of the window (position:fixed,
  // out of the flow), so showing it never moves a row; only its visibility and interactivity toggle.
  bar.classList.toggle('is-empty', checked.length === 0);
  bar.setAttribute('aria-hidden', checked.length === 0 ? 'true' : 'false');
  if (all) {
    all.checked = checks.length > 0 && checked.length === checks.length;
    all.indeterminate = checked.length > 0 && checked.length < checks.length;
    all.disabled = checks.length === 0;
  }
  const st = loadingBatchState(
    checked.map((c) => ({ total: c.dataset.batchTotal, done: c.dataset.batchDone })),
    Number(b.max) || 0
  );
  const countEl = bar.querySelector('[data-batch-count]'),
    palletsEl = bar.querySelector('[data-batch-pallets]'),
    nextEl = bar.querySelector('[data-batch-next]');
  if (countEl) countEl.textContent = fill(st.count === 1 ? b.selectedOne : b.selected, { n: st.count });
  if (palletsEl)
    palletsEl.textContent =
      '· ' +
      (st.done > 0
        ? fill(b.scanned, { done: st.done, total: st.total })
        : fill(st.total === 1 ? b.palletsOne : b.pallets, { total: st.total }));
  if (nextEl)
    nextEl.textContent =
      st.mode === 'too_many'
        ? fill(b.tooMany, { max: b.max, n: st.count })
        : st.mode === 'confirm'
          ? b.nextConfirm
          : b.nextScan;
  bar.classList.toggle('is-error', st.mode === 'too_many');
  // one primary action at a time: Confirm replaces Start/Continue only when the whole selection is scanned
  const confirmMode = st.mode === 'confirm';
  if (scanBtn) {
    scanBtn.hidden = confirmMode;
    scanBtn.disabled = st.mode === 'empty' || st.mode === 'too_many';
    scanBtn.textContent = fill(st.mode === 'continue' ? b.labelContinue : b.labelStart, { n: st.count });
  }
  if (openBtn) {
    openBtn.hidden = !confirmMode;
    openBtn.disabled = !confirmMode || !checked.every((c) => c.dataset.batchScannable === '1');
    openBtn.textContent = fill(b.labelConfirm, { n: st.count });
  }
}
document.addEventListener('change', (e) => {
  if (!(e.target instanceof HTMLElement)) return;
  if (e.target.id === 'loading-batch-all') {
    const on = e.target.checked;
    document.querySelectorAll('.loading-batch-check').forEach((c) => (c.checked = on));
    updateLoadingBatchBar();
  } else if (e.target.classList.contains('loading-batch-check')) updateLoadingBatchBar();
});
document.addEventListener('click', (e) => {
  if (!e.target.closest('#loading-batch-clear')) return;
  document.querySelectorAll('.loading-batch-check:checked').forEach((c) => (c.checked = false));
  updateLoadingBatchBar();
  document.getElementById('loading-batch-all')?.focus();
});
// 2026-11-24 (issue #3, Camada 2): "Escanear selecionadas" opens one combined scan session for every checked
// shipment (loading-scan.php treats a comma-separated sh as a group); works on any selection, scanned or not.
document.addEventListener('click', (e) => {
  const btn = e.target.closest('#loading-batch-scan-open');
  if (!btn || btn.disabled) return;
  const checked = [...document.querySelectorAll('.loading-batch-check:checked')];
  if (!checked.length) return;
  const shList = checked.map((c) => c.dataset.batchSh);
  location.href = 'index.php?p=loading-scan&sh=' + encodeURIComponent(shList.join(','));
});
async function refreshLoadingTable() {
  const body = document.getElementById('loading-rows');
  if (!body) return;
  const dialog = document.getElementById('loading-dialog');
  if (dialog?.open) return;
  if (document.getElementById('loading-batch-dialog')?.open) return;
  try {
    const lq = new URLSearchParams(location.search).get('q') || '';
    const r = await fetch('index.php?p=loading-data&auto=1' + (lq ? '&q=' + encodeURIComponent(lq) : ''), {
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { Accept: 'application/json' },
    });
    if (!r.ok) return;
    const d = await r.json();
    if (
      !d.ok ||
      document.getElementById('loading-dialog')?.open ||
      document.getElementById('loading-batch-dialog')?.open
    )
      return;
    const st = document.querySelector('[data-loading-refresh]');
    if (st?.dataset.paused === '1' || document.getElementById('loading-table')?.contains(document.activeElement))
      return;
    const canConfirm = document.body.dataset.loadingCanConfirm === '1';
    const prevChecked = new Set(
      [...document.querySelectorAll('.loading-batch-check:checked')].map((c) => c.dataset.batchSh)
    );
    body.replaceChildren();
    const table = document.getElementById('loading-table');
    if (!d.rows.length) {
      const tr = document.createElement('tr'),
        td = document.createElement('td');
      td.colSpan = canConfirm ? 9 : 8;
      td.textContent = document.body.dataset.loadingEmpty || window.fnI18n('js_no_pending');
      tr.append(td);
      body.append(tr);
      updateLoadingBatchBar();
      return;
    }
    for (const x of d.rows) {
      const tr = document.createElement('tr');
      if (canConfirm) {
        /* 2026-11-24: same batch-select column as the server-rendered rows -- always selectable (scanning doesn't need it to be scanned yet; confirming does, enforced via data-batch-scannable in updateLoadingBatchBar) */ const td =
          document.createElement('td');
        td.dataset.label = table?.dataset.colTogether || window.fnI18n('js_select');
        const wrap = document.createElement('div');
        wrap.className = 'loading-batch-select';
        const cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.className = 'loading-batch-check';
        cb.dataset.batchSh = x.sh;
        cb.setAttribute(
          'aria-label',
          (document.body.dataset.loadingSelectLabel || window.fnI18n('js_select_shipment')) + ' ' + x.sh
        );
        cb.dataset.batchCustomer = x.company;
        cb.dataset.batchPallets = x.pallets;
        cb.dataset.batchTruck = x.planned_truck_plate || '';
        cb.dataset.batchCarrier = x.planned_carrier || '';
        cb.dataset.batchTotal = String(Number(x.pallet_total) || 0);
        cb.dataset.batchDone = String(Math.min(Number(x.pallet_total) || 0, Number(x.pallet_scanned) || 0));
        const scannable = loadingBatchScannable(x);
        cb.dataset.batchScannable = scannable ? '1' : '0';
        if (prevChecked.has(x.sh)) cb.checked = true;
        wrap.append(cb);
        td.append(wrap);
        tr.append(td);
      }
      const cells = [
        [x.sh, 'SH'],
        [
          x.company + ' (' + (x.country_iso || '') + ')',
          document.body.dataset.loadingCustomer || window.fnI18n('js_customer'),
        ],
        [x.crns || '—', 'CRN'],
        [x.pallets, document.body.dataset.loadingPallets || window.fnI18n('js_pallets')],
        [x.qty_text, document.body.dataset.loadingQty || window.fnI18n('js_quantity')],
        [
          x.planned_pickup_text || '—',
          document.body.dataset.loadingPlannedPickup || window.fnI18n('js_planned_pickup'),
        ],
        [
          x.planned_carrier || document.body.dataset.loadingToDefine || window.fnI18n('js_to_define'),
          document.body.dataset.loadingActualCarrier || window.fnI18n('js_carrier'),
        ],
      ];
      for (const [value, label] of cells) {
        /* pl21: same markup as the server-rendered rows */ const td = document.createElement('td');
        td.dataset.label = label;
        const wrap = document.createElement('div');
        const isCarrier = label === (document.body.dataset.loadingActualCarrier || window.fnI18n('js_carrier'));
        const isCustomer = label === (document.body.dataset.loadingCustomer || window.fnI18n('js_customer'));
        if (label === 'SH') {
          const b = document.createElement('b');
          b.textContent = String(value);
          wrap.append(b);
        } else if (label === 'CRN' && x.crns) {
          /* 2.2.3 (D2): one unbreakable span per CRN, so a list wraps between references, never inside one */ wrap.className =
            'loading-crns';
          String(x.crns)
            .split(', ')
            .forEach((ref, i) => {
              if (i) wrap.append(document.createTextNode(', '));
              const s = document.createElement('span');
              s.className = 'loading-crn';
              s.textContent = ref;
              wrap.append(s);
            });
        } else if (isCustomer) {
          wrap.className = 'loading-customer';
          wrap.append(document.createTextNode(String(x.company) + ' '));
          const muted = document.createElement('span');
          muted.className = 'muted';
          muted.textContent = '(' + (x.country_iso || '') + ')';
          wrap.append(muted);
        } else if (isCarrier) {
          wrap.className = 'loading-carrier-actions';
          const name = document.createElement('span');
          name.className = 'loading-carrier-name';
          name.title = String(value);
          name.textContent = String(value);
          /* v2.2.0: planned driver and truck / trailer plates under the carrier, as in the server-rendered rows */ for (const line of x.planned_transport_lines ||
            []) {
            const small = document.createElement('small');
            small.className = 'loading-transport-line muted';
            small.textContent = String(line);
            name.append(small);
          }
          wrap.append(name);
        } else {
          wrap.textContent = String(value);
        }
        td.append(wrap);
        tr.append(td);
      }
      /* 2.12.0 (UX-01): the Loading column, same markup as loading.php: state pill + Start / Continue / Confirm */
      const state = loadingRowState(x.pallet_total, x.pallet_scanned),
        td = document.createElement('td'),
        cell = document.createElement('div'),
        pill = document.createElement('span');
      tr.dataset.loadingState = state;
      td.dataset.label = table?.dataset.colLoading || '';
      cell.className = 'loading-state-cell';
      pill.className = 'loading-state loading-state-' + state;
      pill.textContent = String(table?.dataset['state' + state[0].toUpperCase() + state.slice(1)] || '')
        .replace('{done}', String(Math.min(Number(x.pallet_total) || 0, Number(x.pallet_scanned) || 0)))
        .replace('{total}', String(Number(x.pallet_total) || 0));
      cell.append(pill);
      if (canConfirm) {
        const start = document.createElement('a');
        const actionKey = state === 'none' ? 'ready' : state;
        start.className = 'btn small primary loading-start';
        start.href =
          'index.php?p=loading-scan&sh=' + encodeURIComponent(x.sh) + (actionKey === 'ready' ? '#scan-confirm' : '');
        start.textContent =
          table?.dataset['action' + actionKey[0].toUpperCase() + actionKey.slice(1)] ||
          document.body.dataset.loadingStartLabel ||
          window.fnI18n('js_start');
        start.setAttribute('aria-label', start.textContent + ' · ' + x.sh);
        cell.append(start);
      }
      td.append(cell);
      tr.append(td);
      body.append(tr);
    }
    updateLoadingBatchBar();
  } catch (e) {
    /* keep current table on transient errors */
  }
}
function initLoadingBatchDialog() {
  const dialog = document.getElementById('loading-batch-dialog'),
    form = document.getElementById('loading-batch-form');
  if (!dialog || !form) return;
  const openBtn = document.getElementById('loading-batch-open'),
    error = document.getElementById('loading-batch-error'),
    shListWrap = document.getElementById('loading-batch-sh-list'),
    reviewList = document.getElementById('loading-batch-review-list'),
    title = document.getElementById('loading-batch-dialog-title'),
    otherWrap = document.getElementById('batch-other-carrier-wrap'),
    carrierSelect = form.elements.carrier_choice,
    otherInput = form.elements.other_carrier,
    confirmButton = document.getElementById('loading-batch-confirm-button');
  const localAmsterdamNow = () => {
    const parts = new Intl.DateTimeFormat('sv-SE', {
      timeZone: 'Europe/Amsterdam',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      hourCycle: 'h23',
    }).formatToParts(new Date());
    const v = {};
    parts.forEach((p) => {
      if (p.type !== 'literal') v[p.type] = p.value;
    });
    return `${v.year}-${v.month}-${v.day}T${v.hour}:${v.minute}`;
  };
  const close = () => {
    if (dialog.open) dialog.close();
  };
  const showError = (message) => {
    error.textContent = message;
    error.hidden = false;
  };
  if (openBtn)
    openBtn.addEventListener('click', () => {
      const checked = [...document.querySelectorAll('.loading-batch-check:checked')];
      if (!checked.length) return;
      shListWrap.replaceChildren();
      reviewList.replaceChildren();
      checked.forEach((c) => {
        const hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'sh[]';
        hidden.value = c.dataset.batchSh;
        shListWrap.append(hidden);
        const li = document.createElement('li');
        const left = document.createElement('b');
        left.textContent = c.dataset.batchSh;
        const right = document.createElement('span');
        right.className = 'muted';
        right.textContent = c.dataset.batchCustomer || '';
        /* 2.12.0 (B-10): SH and customer were run together ("NL2612-0006Polska ...") */
        li.append(left, document.createTextNode(' · '), right);
        reviewList.append(li);
      });
      if (title)
        title.textContent =
          checked.length === 1 && title.dataset.titleOne
            ? title.dataset.titleOne
            : (document.body.dataset.loadingBatchDialogTitle || window.fnI18n('js_confirm_loading_n')).replace(
                '{n}',
                String(checked.length)
              );
      form
        .querySelectorAll('input[name="truck_plate"],input[name="seal_number"],textarea[name="load_notes"]')
        .forEach((el) => (el.value = ''));
      /* v2.2.0: pre-fill the truck plate when every selected shipment has the same planned truck plate */ const trucks =
        [...new Set(checked.map((c) => c.dataset.batchTruck || ''))];
      if (trucks.length === 1 && trucks[0] !== '' && form.elements.truck_plate)
        form.elements.truck_plate.value = trucks[0];
      /* 2.12.0 (UX-01B): pre-select the planned carrier only when every selected shipment has the same one and it is
         an active carrier in the list; otherwise the operator chooses (same rule as the single scan page) */
      const carriers = [...new Set(checked.map((c) => c.dataset.batchCarrier || ''))];
      carrierSelect.value =
        carriers.length === 1 && carriers[0] !== '' && [...carrierSelect.options].some((o) => o.value === carriers[0])
          ? carriers[0]
          : '';
      otherWrap.hidden = true;
      otherInput.disabled = true;
      otherInput.required = false;
      otherInput.value = '';
      form.elements.loaded_at_local.value = localAmsterdamNow();
      error.hidden = true;
      error.textContent = '';
      if (dialog.showModal) dialog.showModal();
      else dialog.setAttribute('open', '');
      carrierSelect.focus();
    });
  document.addEventListener('click', (e) => {
    if (e.target.closest('[data-loading-batch-close]')) close();
  });
  dialog.addEventListener('click', (e) => {
    if (e.target === dialog) close();
  });
  dialog.addEventListener('close', () => {
    error.hidden = true;
  });
  carrierSelect.addEventListener('change', () => {
    const other = carrierSelect.value === '__other__';
    otherWrap.hidden = !other;
    otherInput.disabled = !other;
    otherInput.required = other;
    if (!other) otherInput.value = '';
  });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    error.hidden = true;
    if (!form.reportValidity()) return;
    const carrier = carrierSelect.value === '__other__' ? otherInput.value.trim() : carrierSelect.value;
    if (!carrier) {
      showError(document.body.dataset.loadingCarrierRequired || window.fnI18n('js_actual_carrier_required'));
      return;
    }
    // 2.12.0: one request at a time; the button says it is saving and is restored only after a failure
    if (confirmButton.disabled) return;
    const idleLabel = confirmButton.textContent;
    confirmButton.disabled = true;
    confirmButton.setAttribute('aria-busy', 'true');
    confirmButton.textContent = confirmButton.dataset.savingLabel || idleLabel;
    let saved = false;
    try {
      const response = await fetch('index.php?p=loading-save-batch', {
        method: 'POST',
        body: new FormData(form),
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      });
      const result = await response.json();
      if (!response.ok || !result.ok) throw new Error(result.error || window.fnI18n('js_mark_loaded_failed_n'));
      saved = true;
      close();
      location.reload();
    } catch (err) {
      showError(err.message || window.fnI18n('js_save_loading_failed'));
    } finally {
      if (!saved) {
        confirmButton.disabled = false;
        confirmButton.removeAttribute('aria-busy');
        confirmButton.textContent = idleLabel;
      }
    }
  });
}
function initLoadingDialog() {
  const dialog = document.getElementById('loading-dialog'),
    form = document.getElementById('loading-form');
  if (!dialog || !form) return;
  const error = document.getElementById('loading-error'),
    review = document.getElementById('loading-review'),
    reviewButton = document.getElementById('loading-review-button'),
    confirmButton = document.getElementById('loading-confirm-button'),
    otherWrap = document.getElementById('other-carrier-wrap'),
    carrierSelect = form.elements.carrier_choice,
    otherInput = form.elements.other_carrier;
  let selectedRow = null;
  const close = () => {
    if (dialog.open) dialog.close();
  };
  const localAmsterdamNow = () => {
    const parts = new Intl.DateTimeFormat('sv-SE', {
      timeZone: 'Europe/Amsterdam',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      hourCycle: 'h23',
    }).formatToParts(new Date());
    const v = {};
    parts.forEach((p) => {
      if (p.type !== 'literal') v[p.type] = p.value;
    });
    return `${v.year}-${v.month}-${v.day}T${v.hour}:${v.minute}`;
  };
  const resetReview = () => {
    review.hidden = true;
    reviewButton.hidden = false;
    confirmButton.hidden = true;
  };
  const showError = (message) => {
    error.textContent = message;
    error.hidden = false;
  };
  document.addEventListener('click', (e) => {
    const closeButton = e.target.closest('[data-loading-close]');
    if (closeButton) {
      close();
      return;
    }
    const button = e.target.closest('.loading-open');
    if (!button) return;
    selectedRow = {
      sh: button.dataset.loadSh,
      customer: button.dataset.loadCustomer,
      pallets: button.dataset.loadPallets,
      planned: button.dataset.loadPlanned || '',
    };
    const title = document.getElementById('loading-dialog-title');
    if (title)
      title.textContent = (document.body.dataset.loadingTitle || window.fnI18n('js_load_title'))
        .replace('{sh}', selectedRow.sh)
        .replace('{customer}', selectedRow.customer);
    form.reset();
    form.elements.sh.value = selectedRow.sh;
    form.elements.loaded_at_local.value = localAmsterdamNow();
    error.hidden = true;
    error.textContent = '';
    review.hidden = true;
    reviewButton.hidden = false;
    confirmButton.hidden = true;
    otherWrap.hidden = true;
    otherInput.disabled = true;
    otherInput.required = false;
    const plannedOption = [...carrierSelect.options].find((o) => o.value === selectedRow.planned);
    carrierSelect.value = plannedOption ? selectedRow.planned : '';
    if (dialog.showModal) dialog.showModal();
    else dialog.setAttribute('open', '');
    carrierSelect.focus();
  });
  dialog.addEventListener('close', () => {
    form.reset();
    error.hidden = true;
    resetReview();
  });
  dialog.addEventListener('click', (e) => {
    if (e.target === dialog) close();
  });
  carrierSelect.addEventListener('change', () => {
    const other = carrierSelect.value === '__other__';
    otherWrap.hidden = !other;
    otherInput.disabled = !other;
    otherInput.required = other;
    if (!other) otherInput.value = '';
  });
  reviewButton.addEventListener('click', () => {
    error.hidden = true;
    if (!form.reportValidity()) return;
    const carrier = carrierSelect.value === '__other__' ? otherInput.value.trim() : carrierSelect.value;
    if (!carrier) {
      showError(document.body.dataset.loadingCarrierRequired || window.fnI18n('js_actual_carrier_required'));
      return;
    }
    document.querySelector('[data-review-sh]').textContent = selectedRow.sh;
    document.querySelector('[data-review-customer]').textContent = selectedRow.customer;
    document.querySelector('[data-review-pallets]').textContent = selectedRow.pallets;
    document.querySelector('[data-review-loaded-at]').textContent = form.elements.loaded_at_local.value.replace(
      'T',
      ' '
    );
    review.hidden = false;
    reviewButton.hidden = true;
    confirmButton.hidden = false;
    confirmButton.focus();
  });
  form.addEventListener('input', () => {
    if (!review.hidden) resetReview();
  });
  form.addEventListener('change', () => {
    if (!review.hidden) resetReview();
  });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (confirmButton.hidden) {
      reviewButton.click();
      return;
    }
    error.hidden = true;
    confirmButton.disabled = true;
    try {
      const response = await fetch('index.php?p=loading-save', {
        method: 'POST',
        body: new FormData(form),
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      });
      const result = await response.json();
      if (!response.ok || !result.ok) throw new Error(result.error || window.fnI18n('js_mark_loaded_failed'));
      close();
      location.reload();
    } catch (err) {
      showError(err.message || window.fnI18n('js_save_loading_failed'));
      confirmButton.disabled = false;
    }
  });
}
document.addEventListener('DOMContentLoaded', () => {
  initLoadingDialog();
  initLoadingBatchDialog();
  updateLoadingBatchBar();
  const company = document.querySelector('[name="company"]');
  const po = document.querySelectorAll('.po-field');
  function togglePo() {
    if (!company) return;
    const a = /amazon|amzn|amz/i.test(company.value);
    po.forEach((x) => {
      x.style.display = a ? 'block' : 'none';
      const i = x.querySelector('input');
      if (i) i.required = a && !!x.closest('[data-ref-row]')?.querySelector('.ref-input')?.value.trim();
    });
    const n = document.querySelector('.amazon-note');
    if (n) n.style.display = a ? 'block' : 'none';
  }
  if (company) {
    // RX-09: the saved-customer suggestions are asked 250 ms after the last keystroke, and a newer request cancels the older one
    let suggestTimer = 0,
      suggestAbort = null;
    company.addEventListener('input', () => {
      togglePo();
      const list = document.getElementById('customer-list');
      clearTimeout(suggestTimer);
      if (company.value.length < 2 || !list) return;
      suggestTimer = setTimeout(() => {
        if (suggestAbort) suggestAbort.abort();
        suggestAbort = new AbortController();
        fetch('index.php?p=api-customers&q=' + encodeURIComponent(company.value), { signal: suggestAbort.signal })
          .then((r) => r.json())
          .then((rows) => {
            list.innerHTML = '';
            rows.forEach((r) => {
              const o = document.createElement('option');
              o.value = r.company;
              list.appendChild(o);
            });
          })
          .catch(() => {});
      }, 250);
    });
    if (!document.getElementById('customer-match'))
      company.addEventListener('change', () => {
        fetch('index.php?p=api-customers&q=' + encodeURIComponent(company.value))
          .then((r) => r.json())
          .then((rows) => {
            const r = rows.find((x) => x.company.toLowerCase() === company.value.toLowerCase());
            if (r) {
              for (const [k, v] of Object.entries({
                street: r.street,
                postcode_city: r.postcode_city,
                country: r.country,
              })) {
                const el = document.querySelector('[name="' + k + '"]');
                if (el) el.value = v;
              }
            }
          })
          .catch(() => {});
      });
    togglePo();
  }
  document.querySelectorAll('form[action="logout.php"]').forEach((f) =>
    f.addEventListener('submit', () => {
      const m = { type: 'logout', at: Date.now() };
      try {
        localStorage.setItem('fncontrol-session-event', JSON.stringify(m));
        Object.keys(localStorage)
          .filter((k) => k.startsWith('fnctrl_recent_searches'))
          .forEach((k) => localStorage.removeItem(k));
      } catch (e) {}
    })
  );
  document.querySelectorAll('[data-confirm]').forEach((x) =>
    x.addEventListener('click', (e) => {
      if (x.dataset.confirmBypass === '1') {
        delete x.dataset.confirmBypass;
        return;
      }
      e.preventDefault();
      const form = x.closest('form');
      let message = x.dataset.confirm || window.fnI18n('js_confirm');
      if (form) {
        const reason = form.querySelector('[name=reason]');
        if (reason && reason.value.trim()) message += '\nReason: ' + reason.value.trim();
      }
      let dialog = document.getElementById('fn-confirm-dialog');
      if (!dialog) {
        dialog = document.createElement('dialog');
        dialog.id = 'fn-confirm-dialog';
        dialog.className = 'confirm-dialog';
        dialog.innerHTML =
          '<div class="confirm-dialog-body"><h2 id="fn-confirm-title"></h2><p id="fn-confirm-message"></p><div class="confirm-dialog-actions"><button type="button" class="outline-button" data-confirm-cancel>Cancel</button><button type="button" class="primary" data-confirm-accept>Confirm</button></div></div>';
        document.body.append(dialog);
      }
      dialog.querySelector('#fn-confirm-title').textContent = x.textContent.trim();
      dialog.querySelector('#fn-confirm-message').textContent = message;
      const cancel = dialog.querySelector('[data-confirm-cancel]'),
        accept = dialog.querySelector('[data-confirm-accept]');
      accept.textContent = x.dataset.confirmOkLabel || x.textContent.trim();
      cancel.textContent = x.dataset.confirmCancelLabel || window.fnI18n('js_cancel');
      cancel.onclick = () => dialog.close();
      accept.onclick = () => {
        dialog.close();
        if (form) {
          x.dataset.confirmBypass = '1';
          if (form.requestSubmit) form.requestSubmit(x);
          else form.submit();
        }
      };
      if (dialog.showModal) dialog.showModal();
      else if (confirm(message)) {
        if (form) {
          x.dataset.confirmBypass = '1';
          form.requestSubmit ? form.requestSubmit(x) : form.submit();
        }
      }
    })
  );
  setInterval(() => {
    const el = document.querySelector('[data-loading-refresh]');
    if (
      el &&
      !document.hidden &&
      el.dataset.paused !== '1' &&
      !document.getElementById('loading-table')?.contains(document.activeElement) &&
      !document.getElementById('loading-dialog')?.open &&
      !document.getElementById('loading-batch-dialog')?.open
    )
      refreshLoadingTable();
  }, 60000);
});

// 2.10.1: a language link changes the session only; the signed-in user's stored language is saved with a POST
document.addEventListener('DOMContentLoaded', () => {
  const b = document.body,
    lang = b.dataset.langSave || '',
    csrf = b.dataset.sessionCsrf || '';
  if (!lang || !csrf) return;
  fetch('index.php?p=language-save', {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
    body: '_csrf=' + encodeURIComponent(csrf) + '&lang=' + encodeURIComponent(lang),
    credentials: 'same-origin',
  }).catch(() => {});
});

document.addEventListener('DOMContentLoaded', () => {
  const b = document.body,
    idle = Number(b.dataset.sessionIdle || 0),
    max = Number(b.dataset.sessionMax || 0);
  if (!idle || !max || !b.dataset.sessionLast) return;
  const warning = document.getElementById('session-warning'),
    keep = document.getElementById('keep-session');
  const csrf = b.dataset.sessionCsrf || '',
    channel = 'BroadcastChannel' in window ? new BroadcastChannel('fncontrol-session') : null;
  let last = Number(b.dataset.sessionLast),
    expired = false,
    serverRemaining = idle,
    lastStatus = 0;
  const broadcast = (type, data = {}) => {
    const msg = { type, ...data, at: Date.now() };
    if (channel) channel.postMessage(msg);
    try {
      localStorage.setItem('fncontrol-session-event', JSON.stringify(msg));
    } catch (e) {}
  };
  const goLogin = () => {
    if (!expired) {
      expired = true;
      broadcast('logout');
      location.href = 'login.php?expired=1&lang=' + encodeURIComponent(document.documentElement.lang || 'en');
    }
  };
  const syncMessage = (m) => {
    if (!m || !m.type) return;
    if (m.type === 'logout') goLogin();
    if (m.type === 'activity' && Number(m.last_activity) > last) {
      last = Number(m.last_activity);
      if (warning) warning.hidden = true;
    }
    // 2.12.1 (PERF-03): one tab's server answer serves every tab of the same browser
    if (m.type === 'status' && Number(m.at) > lastStatus) {
      last = Number(m.last_activity || last);
      serverRemaining = Number(m.remaining_seconds || 0);
      lastStatus = Number(m.at);
    }
  };
  if (channel) channel.onmessage = (e) => syncMessage(e.data);
  window.addEventListener('storage', (e) => {
    if (e.key === 'fncontrol-session-event' && e.newValue) {
      try {
        syncMessage(JSON.parse(e.newValue));
      } catch (x) {}
    }
  });
  const checkServer = async () => {
    const r = await fetch('index.php?p=session-status&auto=1', {
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { Accept: 'application/json' },
    });
    if (!r.ok) {
      if (r.status === 401) goLogin();
      return null;
    }
    const d = await r.json();
    if (!d.ok) return null;
    last = Number(d.last_activity || last);
    serverRemaining = Number(d.remaining_seconds || 0);
    lastStatus = Date.now();
    if (serverRemaining <= 0) {
      goLogin();
      return null;
    }
    broadcast('status', { last_activity: last, remaining_seconds: serverRemaining });
    return serverRemaining;
  };
  const warningLead = Math.min(300, Math.max(60, Math.floor(idle / 5)));
  // 2.12.1 (PERF-03): every open tab asked the server every 12 s, also in the background. Now a visible tab asks once a
  // minute, every 12 s only close to the warning, a hidden tab only when its own estimate runs out, and the answer is
  // shared with the other tabs; a tab that becomes visible again asks at once.
  const tick = async () => {
    if (expired) return;
    const now = Date.now();
    const estimate = serverRemaining - Math.floor((now - lastStatus) / 1000);
    const interval = estimate > warningLead + 60 ? 60000 : 12000;
    if (!document.hidden && now - lastStatus > interval) {
      await checkServer();
    }
    const remaining = serverRemaining - Math.floor((now - lastStatus) / 1000);
    if (remaining <= 0) {
      await checkServer();
      if (serverRemaining <= 0) goLogin();
      return;
    }
    if (warning) warning.hidden = remaining > warningLead;
  };
  if (keep)
    keep.addEventListener('click', async () => {
      keep.disabled = true;
      try {
        const r = await fetch('index.php?p=keepalive', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
          body: '_csrf=' + encodeURIComponent(csrf),
          credentials: 'same-origin',
        });
        if (!r.ok) throw new Error();
        const d = await r.json();
        if (!d.ok) throw new Error();
        last = Number(d.last_activity);
        serverRemaining = idle;
        lastStatus = Date.now();
        if (warning) warning.hidden = true;
        broadcast('activity', { last_activity: last });
      } catch (e) {
        goLogin();
      } finally {
        keep.disabled = false;
      }
    });
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden && !expired && Date.now() - lastStatus > 12000) checkServer();
  });
  checkServer().then(() => tick());
  setInterval(tick, 1000);
});

document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('form [data-pdf-generate]').forEach((btn) =>
    btn.closest('form')?.addEventListener('submit', () => {
      if (btn.disabled) return;
      btn.disabled = true;
      btn.dataset.originalLabel = btn.textContent;
      btn.textContent = btn.dataset.generatingLabel || window.fnI18n('js_generating');
      btn.setAttribute('aria-busy', 'true');
    })
  );
});

// Restore PDF generation controls when a page is returned from the back-forward cache.
window.addEventListener('pageshow', (event) => {
  if (event.persisted !== true) return;
  document.querySelectorAll('[data-pdf-generate]').forEach((btn) => {
    btn.disabled = false;
    if (Object.prototype.hasOwnProperty.call(btn.dataset, 'originalLabel')) {
      btn.textContent = btn.dataset.originalLabel;
      delete btn.dataset.originalLabel;
    }
    btn.removeAttribute('aria-busy');
  });
});

// Accessible password visibility toggle on the sign-in screen.
document.addEventListener('DOMContentLoaded', () => {
  const toggle = document.getElementById('toggle-password');
  const password = document.getElementById('login-password');
  if (!toggle || !password) return;
  toggle.addEventListener('click', () => {
    const visible = password.type === 'password';
    password.type = visible ? 'text' : 'password';
    toggle.setAttribute('aria-pressed', visible ? 'true' : 'false');
    toggle.setAttribute('aria-label', visible ? toggle.dataset.hideLabel : toggle.dataset.showLabel);
    password.focus({ preventScroll: true });
  });
});

// Close the mobile "More" sheet after navigation.
document.addEventListener('click', (event) => {
  const link = event.target.closest('.mobile-more-sheet a');
  if (link) document.querySelector('.mobile-more')?.removeAttribute('open');
});
// Escape closes the open disclosure menus (phone "More" sheet, language menu) and returns focus to
// their button, like the customer/carrier row menus.
document.addEventListener('keydown', (event) => {
  if (event.key !== 'Escape') return;
  document.querySelectorAll('details.mobile-more[open], details.profile-menu[open]').forEach((menu) => {
    const hadFocus = menu.contains(document.activeElement);
    menu.removeAttribute('open');
    if (hadFocus) menu.querySelector('summary')?.focus();
  });
});
// A tap or click outside an open disclosure menu closes it.
document.addEventListener('click', (event) => {
  document.querySelectorAll('details.mobile-more[open], details.profile-menu[open]').forEach((menu) => {
    if (!menu.contains(event.target)) menu.removeAttribute('open');
  });
});
/* v1.2.7-pl23: accessibility helpers */
(function () {
  function initLoadingPause() {
    const btn = document.querySelector('[data-loading-pause]'),
      status = document.querySelector('[data-loading-refresh]');
    if (!btn || !status) return;
    btn.addEventListener('click', () => {
      const paused = status.dataset.paused !== '1';
      status.dataset.paused = paused ? '1' : '0';
      btn.setAttribute('aria-pressed', paused ? 'true' : 'false');
      btn.textContent = paused
        ? btn.dataset.resumeLabel || window.fnI18n('js_resume')
        : btn.dataset.pauseLabel || window.fnI18n('js_pause');
      status.textContent = paused ? status.dataset.pausedText || '' : status.dataset.runningText || '';
      if (!paused) refreshLoadingTable();
    });
  }
  const controlSel =
    'input[required]:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]),select[required],textarea[required]'; // v1.3.0-pl5: no "*" on tick boxes
  function labelFor(el) {
    if (el.id) {
      const l = document.querySelector('label[for="' + CSS.escape(el.id) + '"]');
      if (l) return l;
    }
    return el.closest('label');
  }
  function markRequired(form) {
    if (document.body.classList.contains('login')) return;
    form.querySelectorAll('.req-mark').forEach((m) => {
      const l = m.closest('label');
      if (!l || !l.querySelector(controlSel)) m.remove();
    });
    let count = 0;
    form.querySelectorAll(controlSel).forEach((el) => {
      const l = labelFor(el);
      if (!l) return;
      count++;
      if (l.querySelector('.req-mark')) return;
      const mark = document.createElement('span');
      mark.className = 'req-mark';
      mark.setAttribute('aria-hidden', 'true');
      mark.textContent = '*';
      const first = [...l.childNodes].find((n) => n.nodeType === 3 && n.textContent.trim() !== '');
      if (first) first.after(mark);
      else l.prepend(mark);
    });
    let hint = form.querySelector('.form-required-hint');
    const text = document.body.dataset.requiredHint || '';
    if (count >= 2 && !hint && text) {
      const host = hintHost(form);
      if (host) {
        hint = document.createElement('p');
        hint.className = 'form-required-hint muted';
        hint.textContent = text;
        const kids = [...host.children].filter((c) => !c.matches('input[type="hidden"]'));
        const anchor = kids[0] && /^H[1-3]$/.test(kids[0].tagName) ? kids[1] : kids[0];
        host.insertBefore(hint, anchor || null);
      }
    } else if (count < 2 && hint) hint.remove();
  }
  // v1.2.7-pl24: never put the hint into a grid/flex layout (it would take a column); descend to the first block container that holds required fields.
  function hintHost(form) {
    let c = form;
    for (let i = 0; i < 5; i++) {
      const d = getComputedStyle(c).display;
      if (!/(grid|flex)/.test(d)) return c;
      const next = [...c.children].find(
        (k) => !k.matches('label,input,select,textarea,button') && k.querySelector(controlSel)
      );
      if (!next) return null;
      c = next;
    }
    return null;
  }
  let uid = 0;
  function showError(el) {
    const msg = el.validationMessage;
    if (!msg) return;
    el.setAttribute('aria-invalid', 'true');
    if (!el.id) el.id = 'fn-field-' + ++uid;
    const errId = el.id + '-error';
    let err = document.getElementById(errId);
    if (!err) {
      err = document.createElement('span');
      err.id = errId;
      err.className = 'field-error';
      const wrap = el.closest('label');
      if (wrap) wrap.append(err);
      else el.after(err);
    }
    err.textContent = (document.body.dataset.fieldErrorPrefix || '') + ' ' + msg;
    const ids = (el.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
    if (!ids.includes(errId)) ids.push(errId);
    el.setAttribute('aria-describedby', ids.join(' '));
  }
  function clearError(el) {
    if (el.getAttribute('aria-invalid') !== 'true' || !el.validity.valid) return;
    el.removeAttribute('aria-invalid');
    const errId = el.id + '-error';
    document.getElementById(errId)?.remove();
    const ids = (el.getAttribute('aria-describedby') || '').split(/\s+/).filter((x) => x && x !== errId);
    if (ids.length) el.setAttribute('aria-describedby', ids.join(' '));
    else el.removeAttribute('aria-describedby');
  }
  document.addEventListener(
    'invalid',
    (e) => {
      const el = e.target;
      if (el instanceof HTMLElement && el.matches('input,select,textarea')) showError(el);
    },
    true
  );
  const onEdit = (e) => {
    const el = e.target;
    if (!(el instanceof HTMLElement) || !el.matches('input,select,textarea')) return;
    clearError(el);
    const f = el.form;
    if (f) markRequired(f);
  };
  document.addEventListener('input', onEdit);
  document.addEventListener('change', onEdit);
  document.addEventListener('DOMContentLoaded', () => {
    initLoadingPause();
    document.querySelectorAll('form').forEach(markRequired);
  });
})();

function initThemeSwitch() {
  /* 2.3.0 (D4): the top bar switch and the phone "More" sheet switch stay in sync */ const wraps = Array.from(
    document.querySelectorAll('.theme-switch')
  );
  if (!wraps.length) return;
  const KEY = 'fnctrl-theme';
  const media = window.matchMedia('(prefers-color-scheme: dark)');
  const apply = (choice) => {
    const dark = choice === 'dark' || (choice === 'auto' && media.matches);
    if (dark) document.documentElement.setAttribute('data-theme', 'dark');
    else document.documentElement.removeAttribute('data-theme');
    document.querySelectorAll('.theme-switch .theme-option').forEach((btn) => {
      const on = btn.dataset.themeChoice === choice;
      btn.classList.toggle('active', on);
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
  };
  const current = () => {
    try {
      return localStorage.getItem(KEY) || 'auto';
    } catch (e) {
      return 'auto';
    }
  };
  apply(current());
  wraps.forEach((wrap) =>
    wrap.addEventListener('click', (e) => {
      const btn = e.target.closest('.theme-option');
      if (!btn) return;
      const choice = btn.dataset.themeChoice;
      try {
        localStorage.setItem(KEY, choice);
      } catch (e) {}
      apply(choice);
    })
  );
  media.addEventListener('change', () => {
    if (current() === 'auto') apply('auto');
  });
}
document.addEventListener('DOMContentLoaded', initThemeSwitch);
/* 2.3.0 (D7): generic dialog opener: a button with data-open-dialog="id" opens that <dialog>; [data-dialog-close] inside closes it */
document.addEventListener('click', (e) => {
  const opener = e.target.closest?.('[data-open-dialog]');
  if (opener) {
    const d = document.getElementById(opener.dataset.openDialog);
    if (d && typeof d.showModal === 'function') {
      e.preventDefault();
      d.showModal();
      d.querySelector('textarea,input:not([type=hidden])')?.focus();
    }
    return;
  }
  const closer = e.target.closest?.('dialog [data-dialog-close]');
  if (closer && !closer.closest('#shipments-page') && !closer.closest('.admin-dialog')) {
    closer.closest('dialog')?.close();
  }
});
/* 2.3.0 (U5): filter panels marked data-collapse-mobile="1" start folded on phones */
document.querySelectorAll('details.filter-disclosure[data-collapse-mobile="1"]').forEach((d) => {
  if (window.matchMedia('(max-width:899px)').matches) d.open = false;
});

/* Row action menus (Customers, Carriers): the list scrolls sideways inside .tablewrap, which also clips anything that
 * sticks out below it, so a menu opened on the last rows was cut off. The open menu is placed in the viewport
 * instead (position: fixed), opens upwards when there is no room below, and closes on scroll, resize, Escape, a
 * click outside, or when another menu opens. */
(function () {
  const place = (menu) => {
    const s = menu.querySelector('summary');
    const dd = menu.querySelector('.row-menu-dropdown');
    if (!s || !dd) return;
    const r = s.getBoundingClientRect();
    dd.style.position = 'fixed';
    const w = dd.offsetWidth;
    /* right edge under the button's right edge; when that would run off the left side (phone cards), start at the button's left edge */
    if (r.right - w < 8) {
      dd.style.right = 'auto';
      dd.style.left = Math.max(8, Math.min(r.left, window.innerWidth - w - 8)) + 'px';
    } else {
      dd.style.left = 'auto';
      dd.style.right = Math.max(8, window.innerWidth - r.right) + 'px';
    }
    const h = dd.offsetHeight;
    const below = window.innerHeight - r.bottom;
    if (below < h + 12 && r.top > below) {
      dd.style.top = 'auto';
      dd.style.bottom = window.innerHeight - r.top + 6 + 'px';
    } else {
      dd.style.bottom = 'auto';
      dd.style.top = r.bottom + 6 + 'px';
    }
  };
  const closeAll = (except) =>
    document.querySelectorAll('details.row-menu[open]').forEach((m) => {
      if (m !== except) m.open = false;
    });
  document.addEventListener(
    'toggle',
    (e) => {
      const m = e.target;
      if (!(m instanceof HTMLDetailsElement) || !m.classList.contains('row-menu')) return;
      if (m.open) {
        closeAll(m);
        place(m);
      }
    },
    true
  );
  document.addEventListener('click', (e) => {
    if (!e.target.closest?.('details.row-menu')) closeAll(null);
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') closeAll(null);
  });
  window.addEventListener('resize', () => closeAll(null));
  document.addEventListener(
    'scroll',
    (e) => {
      if (!(e.target instanceof Element && e.target.closest('.row-menu-dropdown'))) closeAll(null);
    },
    true
  );
})();

// 2.5.0: New CMR customer check. When the operator leaves a customer field, the typed details are compared field by
// field with the saved customers: an exact match fills in the saved (standardized) details, a similar one is shown
// side by side to choose from, and a new customer is standardized ("acme gmbh" -> "Acme GmbH") and checked online
// in the background. Nothing here blocks saving.
(function () {
  const panel = document.getElementById('customer-match');
  if (!panel) return;
  const form = panel.closest('form');
  if (!form) return;
  const d = panel.dataset,
    csrf = d.csrf || '';
  const map = {
    company: 'company',
    street: 'street',
    postcode_city: 'postcode_city',
    country: 'country',
    vat_number: 'customer_vat_number',
  };
  const el = (k) => form.querySelector('[name="' + map[k] + '"]');
  const label = (k) =>
    ({
      company: d.lCompany,
      street: d.lStreet,
      postcode_city: d.lPostcodeCity,
      country: d.lCountry,
      vat_number: d.lVat,
    })[k] || k;
  const values = () => {
    const v = {};
    for (const k in map) {
      const e = el(k);
      v[k] = e ? e.value.trim() : '';
    }
    return v;
  };
  const setValues = (v) => {
    for (const k in v) {
      const e = el(k);
      if (e && typeof v[k] === 'string' && v[k] !== '' && e.value !== v[k]) {
        e.value = v[k];
        e.dispatchEvent(new Event('input', { bubbles: true }));
      }
    }
  };
  const esc = window.fnEscapeHtml;
  let timer = null,
    seq = 0,
    dismissed = new Set(),
    undo = null,
    lastKey = '';
  const post = (endpoint, v) => {
    const fd = new FormData();
    fd.append('_csrf', csrf);
    for (const k in v) fd.append(k, v[k]);
    return fetch(endpoint, {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
      .then((r) => (r.ok ? r.json() : null))
      .catch(() => null);
  };
  const show = (html) => {
    panel.innerHTML = html;
    panel.hidden = html === '';
  };
  const table = (fields, leftHead, rightHead, leftKey, rightKey) =>
    '<table class="customer-match-table"><thead><tr><th></th><th>' +
    esc(leftHead) +
    '</th><th>' +
    esc(rightHead) +
    '</th></tr></thead><tbody>' +
    Object.keys(fields)
      .filter((k) => (fields[k][leftKey] || '') !== '' || (fields[k][rightKey] || '') !== '')
      .map((k) => {
        const f = fields[k];
        const diff = f.same === false || f.diff === true;
        return (
          '<tr class="' +
          (diff ? 'is-diff' : 'is-same') +
          '"><th scope="row">' +
          esc(label(k)) +
          '</th><td>' +
          esc(f[leftKey]) +
          '</td><td>' +
          esc(f[rightKey]) +
          '</td></tr>'
        );
      })
      .join('') +
    '</tbody></table>';
  function verify(v) {
    if (d.verify !== '1' || !v.company || !v.street || !v.postcode_city || !v.country) return;
    const my = ++seq;
    panel.insertAdjacentHTML(
      'beforeend',
      '<p class="customer-match-checking muted" data-checking>' + esc(d.tChecking) + '</p>'
    );
    post(d.verifyUrl, v).then((r) => {
      if (my !== seq) return;
      panel.querySelector('[data-checking]')?.remove();
      if (!r || !r.ok || !r.available) {
        panel.hidden = panel.innerHTML.trim() === '';
        return;
      }
      const diffs = r.differences || {};
      const keys = Object.keys(diffs).filter((k) => map[k]);
      if (!keys.length) {
        if (r.verified)
          panel.insertAdjacentHTML('beforeend', '<p class="customer-match-ok">✓ ' + esc(d.tVerified) + '</p>');
        panel.hidden = false;
        return;
      }
      const rows = {};
      keys.forEach((k) => (rows[k] = { typed: diffs[k].typed, found: diffs[k].found, diff: true }));
      panel.insertAdjacentHTML(
        'beforeend',
        '<div class="customer-match-suggest"><p><b>' +
          esc(d.tSuggest) +
          '</b></p>' +
          table(rows, d.tTyped, d.tFound, 'typed', 'found') +
          '<p class="actions"><button type="button" class="btn-secondary" data-use-suggestion>' +
          esc(d.tUseSuggestion) +
          '</button></p></div>'
      );
      panel.hidden = false;
      panel.querySelector('[data-use-suggestion]')?.addEventListener('click', () => {
        const s = {};
        keys.forEach((k) => (s[k] = diffs[k].found));
        setValues(s);
        panel.querySelector('.customer-match-suggest')?.remove();
        panel.insertAdjacentHTML('beforeend', '<p class="customer-match-ok">✓ ' + esc(d.tVerified) + '</p>');
        lastKey = JSON.stringify(values());
      });
    });
  }
  function run() {
    const v = values();
    const key = JSON.stringify(v);
    if (key === lastKey) return;
    lastKey = key;
    if (!v.company) {
      show('');
      return;
    }
    const my = ++seq;
    post(d.matchUrl, v).then((r) => {
      if (my !== seq || !r || !r.ok) return;
      const parts = [];
      const active = document.activeElement;
      // standardized spelling of what was typed (never rewrites the field being typed in)
      const std = {};
      (r.changed || []).forEach((k) => {
        const e = el(k);
        if (e && e !== active && r.standardized && r.standardized[k]) std[k] = r.standardized[k];
      });
      if (Object.keys(std).length) {
        setValues(std);
        lastKey = JSON.stringify(values());
        parts.push(
          '<p class="customer-match-note">' +
            esc(d.tStandardized.replace('{fields}', Object.keys(std).map(label).join(', '))) +
            '</p>'
        );
      }
      const m = r.match;
      const keep = form.querySelector('[name=customer_keep_typed]');
      if (keep && !(m && dismissed.has(m.id))) keep.value = '';
      if (m && (m.kind === 'exact' || m.kind === 'typo') && !dismissed.has(m.id)) {
        const before = values();
        const fill = {};
        for (const k in m.fields) {
          if (!m.fields[k].exact && m.fields[k].saved) fill[k] = m.fields[k].saved;
        }
        if (Object.keys(fill).length) {
          undo = before;
          setValues(fill);
          parts.push(
            '<p class="customer-match-ok">✓ ' +
              esc(
                (m.kind === 'typo' ? d.tTypo : d.tFilled).replace('{fields}', Object.keys(fill).map(label).join(', '))
              ) +
              ' <button type="button" class="link-button" data-undo>' +
              esc(d.tUndo) +
              '</button></p>'
          );
        } else parts.push('<p class="customer-match-ok">✓ ' + esc(d.tSaved) + '</p>');
        lastKey = JSON.stringify(values());
        show(parts.join(''));
        panel.querySelector('[data-undo]')?.addEventListener('click', () => {
          if (undo) {
            for (const k in undo) {
              const e = el(k);
              if (e) e.value = undo[k];
            }
          }
          undo = null;
          dismissed.add(m.id);
          if (keep) keep.value = '1';
          lastKey = JSON.stringify(values());
          show('');
        });
        return;
      }
      if (m && m.kind === 'similar' && !dismissed.has(m.id)) {
        parts.push(
          '<div class="customer-match-similar"><p><b>' +
            esc(d.tSimilar) +
            '</b></p>' +
            table(m.fields, d.tTyped, d.tSavedHead, 'typed', 'saved') +
            '<p class="actions"><button type="button" class="btn-secondary" data-use-saved>' +
            esc(d.tUseSaved) +
            '</button> <button type="button" class="link-button" data-keep>' +
            esc(d.tKeep) +
            '</button></p></div>'
        );
        show(parts.join(''));
        panel.querySelector('[data-use-saved]')?.addEventListener('click', () => {
          const fill = {};
          for (const k in m.fields) if (m.fields[k].saved) fill[k] = m.fields[k].saved;
          setValues(fill);
          lastKey = JSON.stringify(values());
          show('<p class="customer-match-ok">✓ ' + esc(d.tSaved) + '</p>');
        });
        panel.querySelector('[data-keep]')?.addEventListener('click', () => {
          dismissed.add(m.id);
          if (keep) keep.value = '1';
          panel.querySelector('.customer-match-similar')?.remove();
          panel.hidden = panel.innerHTML.trim() === '';
          verify(values());
        });
        return;
      }
      show(parts.join(''));
      verify(values());
    });
  }
  for (const k in map) {
    const e = el(k);
    if (e)
      e.addEventListener('change', () => {
        clearTimeout(timer);
        timer = setTimeout(run, 250);
      });
  }
  // the company list: picking a saved customer runs the check at once
  el('company')?.addEventListener('input', (e) => {
    if (e.inputType === 'insertReplacementText' || !e.inputType) {
      clearTimeout(timer);
      timer = setTimeout(run, 250);
    }
  });
})();

// Settings sub-tabs scroll sideways on phones: bring the active tab into view instead of leaving it cut off at the edge
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('.admin-fnctrl-tabs').forEach((nav) => {
    const active = nav.querySelector('a.active');
    if (!active || nav.scrollWidth <= nav.clientWidth) return;
    const offset = active.getBoundingClientRect().left - nav.getBoundingClientRect().left + nav.scrollLeft;
    nav.scrollLeft = Math.max(0, offset - (nav.clientWidth - active.offsetWidth) / 2);
  });
});

// 2.7.2: a country typed as an abbreviation or in another language ("NL", "D", "Holanda") is replaced by its full
// English name when the field is left; the server does the same on save.
document.addEventListener('change', async (event) => {
  const field = event.target;
  if (!(field instanceof HTMLInputElement) || !field.hasAttribute('data-country-field')) return;
  const typed = field.value.trim();
  if (typed === '') return;
  try {
    const response = await fetch('index.php?p=country-iso&country=' + encodeURIComponent(typed), {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    });
    if (!response.ok) return;
    const data = await response.json();
    if (data.name && data.name !== field.value && field.value.trim() === typed) {
      field.value = data.name;
      field.dispatchEvent(new Event('input', { bubbles: true }));
    }
  } catch (_error) {}
});
// 2.9.0: install as a phone app (PWA) when an administrator switched it on; switching it off removes the service worker.
(() => {
  if (!('serviceWorker' in navigator)) return;
  if (document.body && document.body.dataset.pwa === '1') {
    navigator.serviceWorker.register('sw.js').catch(() => {});
  } else if (document.body && document.body.dataset.pwa === '0') {
    navigator.serviceWorker
      .getRegistrations()
      .then((regs) => regs.forEach((r) => r.unregister()))
      .catch(() => {});
  }
})();
