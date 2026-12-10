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
  function init(root) {
    const form = root.matches('form[data-shipment-form]') ? root : root.querySelector('form[data-shipment-form]');
    if (!form || form.dataset.fnInit === '1') return;
    form.dataset.fnInit = '1';
    const cfg = form.dataset,
      doc = form.ownerDocument,
      company = form.querySelector('#customer-name'),
      grid = form.querySelector('#refgrid'),
      sh = form.querySelector('#live-sh'),
      panel = form.querySelector('#manual-panel'),
      mode = form.querySelector('#sh-mode'),
      toggle = form.querySelector('#manual-toggle'),
      kind = form.querySelector('#manual-kind'),
      typed = form.querySelector('#typed-sh-wrap'),
      prefix = cfg.shPrefix || 'NL',
      refRe = (() => {
        try {
          return cfg.refRegex ? new RegExp(cfg.refRegex) : null;
        } catch (e) {
          return null;
        }
      })();
    grid.addEventListener('input', (e) => {
      const el = e.target;
      if (!el.matches || !el.matches('.ref-input, .po-field input')) return;
      const up = el.value.toUpperCase();
      if (up !== el.value) {
        const a = el.selectionStart,
          b = el.selectionEnd;
        el.value = up;
        try {
          el.setSelectionRange(a, b);
        } catch (_) {}
      }
    });
    const rows = () => [...grid.querySelectorAll('[data-ref-row]')];
    function refLabelText(n) {
      return n === 1
        ? cfg.referenceLabel || window.fnI18n('js_reference')
        : (cfg.referenceNumberedLabel || window.fnI18n('js_reference_n')).replace('{n}', String(n).padStart(2, '0'));
    }
    // v1.3.0-pl2: a new reference starts as the previous one +1 on its trailing digits, keeping leading zeros (…0011 -> …0012).
    function nextReference(v) {
      v = String(v || '').trim();
      const m = v.match(/^(.*?)(\d+)$/);
      if (!m) return v;
      const next = String(BigInt(m[2]) + 1n).padStart(m[2].length, '0');
      return m[1] + next;
    }
    function renumber() {
      rows().forEach((row, i) => {
        const n = i + 1;
        const lt = row.querySelector('.ref-label-text');
        if (lt) lt.textContent = refLabelText(n);
        row.querySelector('.ref-input').name = `crn[${n}]`;
        row.querySelector('.ref-input').dataset.index = n;
        if (i === 0) row.querySelector('.ref-input').setAttribute('placeholder', cfg.referencePlaceholder || '');
        else row.querySelector('.ref-input').removeAttribute('placeholder');
        row.querySelector('input[name^="po["]').name = `po[${n}]`;
        row.querySelector('.remove-ref').hidden = rows().length === 1;
      });
    }
    function update() {
      const amazon = /amazon|amzn|amz/i.test(company.value);
      form.querySelector('#amazon-note').style.display = amazon ? 'block' : 'none';
      rows().forEach((row) => {
        const po = row.querySelector('.po-field');
        po.hidden = !amazon;
        const inp = po.querySelector('input');
        inp.required = amazon && row.querySelector('.ref-input').value.trim() !== '';
      });
      const raw =
        rows()
          .map((r) => r.querySelector('.ref-input').value.trim())
          .find(Boolean) || '';
      const norm = raw.toUpperCase().replace(/[\s\-_./]/g, '');
      /* v1.4.0-pl4: the installation's reference format (data-ref-regex, data-ref-mode) instead of one fixed reference rule */ const m =
        refRe && cfg.refMode === 'reference' ? norm.match(refRe) : null;
      const typedSh =
        mode.value === 'manual' && kind.value === 'typed' ? String(form.elements.manual_sh.value || '').trim() : '';
      const autoSeq =
        mode.value !== 'manual' && cfg.refMode === 'sequential' && raw !== '' ? cfg.shSequentialPreview || '' : '';
      const shValue = m && m.groups ? prefix + m.groups.yy + m.groups.mm + m.groups.num : typedSh || autoSeq;
      /* 2.4.0 (review L7): in sequential mode nothing manual is needed; the SH appears once a reference is typed */ const waitingForRef =
        mode.value !== 'manual' && cfg.refMode === 'sequential' && raw === '';
      sh.textContent =
        shValue ||
        (waitingForRef
          ? cfg.shEnterReference || window.fnI18n('js_sh_enter_reference')
          : cfg.shManualRequired || window.fnI18n('js_sh_manual_required'));
      sh.classList.toggle('sh-manual-required', !shValue);
      form.querySelector('#preview-company').textContent =
        company.value || cfg.customerPlaceholder || window.fnI18n('js_customer_name');
      form.querySelector('#preview-pallets').textContent =
        (form.elements.pallets.value || '1') + ' / ' + (form.elements.pallets.value || '1');
      form.querySelector('#preview-city').textContent = [form.elements.postcode_city.value, form.elements.country.value]
        .filter(Boolean)
        .join(', ');
      const countryName = (form.elements.country.value || '').trim().toLowerCase();
      const isoMap = {
        'the netherlands': 'NL',
        netherlands: 'NL',
        nederland: 'NL',
        sweden: 'SE',
        sverige: 'SE',
        germany: 'DE',
        deutschland: 'DE',
        belgium: 'BE',
        belgië: 'BE',
        france: 'FR',
        portugal: 'PT',
        spain: 'ES',
        españa: 'ES',
        italy: 'IT',
        'united kingdom': 'GB',
        uk: 'GB',
        ireland: 'IE',
        poland: 'PL',
        denmark: 'DK',
        finland: 'FI',
        norway: 'NO',
        austria: 'AT',
        switzerland: 'CH',
        hungary: 'HU',
        romania: 'RO',
        bulgaria: 'BG',
        greece: 'GR',
        croatia: 'HR',
        slovenia: 'SI',
        estonia: 'EE',
        latvia: 'LV',
        lithuania: 'LT',
        canada: 'CA',
        china: 'CN',
        japan: 'JP',
        taiwan: 'TW',
        'united states': 'US',
      };
      form.querySelector('#preview-country').textContent =
        isoMap[countryName] ||
        countryName
          .replace(/[^a-z]/g, '')
          .slice(0, 2)
          .toUpperCase();
      const carrierPreview = form.querySelector('#preview-carrier');
      carrierPreview.textContent = form.elements.planned_carrier.value || ' ';
      carrierPreview.classList.toggle('carrier-blank', !form.elements.planned_carrier.value);
      const ctnRaw = form.elements.ctn.value.trim();
      const ctn = ctnRaw === '' ? null : Math.max(0, parseInt(ctnRaw, 10));
      const qtyOne = cfg.qtyOne || 'CARTON';
      const qtyMany = cfg.qtyMany || 'CARTONS';
      form.querySelector('#preview-ctn').textContent =
        ctn === null ? '—' : ctn === 1 ? qtyOne : qtyMany.replace('2', String(ctn));
      const pallets = Math.max(1, parseInt(form.elements.pallets.value || '1', 10));
      const weightRaw = form.elements.gross_kg.value.trim();
      const weight = weightRaw === '' ? null : parseFloat(weightRaw);
      form.querySelector('#preview-weight').textContent =
        weight !== null && Number.isFinite(weight) ? '~ ' + Math.round(weight / pallets) + ' kg' : '—';
      form.querySelector('#preview-date').textContent = form.elements.cmr_date.value
        ? form.elements.cmr_date.value.split('-').reverse().join('-')
        : '—';
      form.querySelector('#preview-refs').textContent = rows()
        .map((r) => r.querySelector('.ref-input').value.trim())
        .filter(Boolean)
        .join('\n');
    }
    form.querySelector('#add-ref').addEventListener('click', () => {
      if (rows().length >= 10) return;
      const n = rows().length + 1,
        row = doc.createElement('div');
      row.className = 'refrow';
      row.dataset.refRow = '';
      const refLabel = doc.createElement('label');
      const lt = doc.createElement('span');
      lt.className = 'ref-label-text';
      lt.textContent = refLabelText(n);
      refLabel.append(lt);
      const refInput = doc.createElement('input');
      const prev = rows().length ? rows()[rows().length - 1].querySelector('.ref-input') : null;
      refInput.value = prev ? nextReference(prev.value) : '';
      refInput.name = `crn[${n}]`;
      refInput.className = 'ref-input';
      refInput.dataset.index = n;
      refInput.maxLength = 40;
      if (n === 1) refInput.placeholder = cfg.referencePlaceholder || '';
      refLabel.append(refInput);
      const poLabel = doc.createElement('label');
      poLabel.className = 'po-field';
      poLabel.hidden = true;
      poLabel.append(doc.createTextNode(cfg.poLabel || 'PO'));
      const poInput = doc.createElement('input');
      poInput.name = `po[${n}]`;
      poLabel.append(poInput);
      const remove = doc.createElement('button');
      remove.type = 'button';
      remove.className = 'remove-ref';
      remove.setAttribute('aria-label', cfg.removeReferenceLabel || window.fnI18n('js_remove_reference'));
      remove.textContent = '×';
      row.append(refLabel, poLabel, remove);
      grid.appendChild(row);
      renumber();
      update();
      refInput.focus();
      refInput.select();
    });
    grid.addEventListener('click', (e) => {
      if (e.target.matches('.remove-ref')) {
        e.target.closest('[data-ref-row]').remove();
        renumber();
        update();
      }
    });
    grid.addEventListener('input', update);
    company.addEventListener('input', update);
    form.addEventListener('input', update);
    toggle.addEventListener('click', () => {
      panel.hidden = !panel.hidden;
      mode.value = panel.hidden ? 'auto' : 'manual';
    });
    kind.addEventListener('change', () => (typed.hidden = kind.value !== 'typed'));
    const carrierOpt = () => {
      const s = form.elements.planned_carrier;
      const o = s && s.selectedOptions && s.selectedOptions[0];
      return o ? o.dataset : {};
    }; // v1.3.0-pl6: box 16 address in the preview
    const cmrBindings = {
      c_name: () => form.elements.company.value,
      c_str: () => form.elements.street.value,
      c_city: () => form.elements.postcode_city.value,
      c_cty: () => form.elements.country.value,
      d_city: () => form.elements.postcode_city.value,
      d_cty: () => form.elements.country.value,
      carrier: () => form.elements.planned_carrier.value,
      carrier_str: () => carrierOpt().street || '',
      carrier_city: () => carrierOpt().city || '',
      carrier_cty: () => carrierOpt().country || '',
      g_v1: () => form.elements.pallets.value,
      g_u1: () => (parseInt(form.elements.pallets.value || '1', 10) === 1 ? 'Pallet' : 'Pallets'),
      g_v2: () => String(Math.max(0, parseInt(form.elements.ctn.value || '0', 10))),
      g_u2: () => (parseInt(form.elements.ctn.value || '0', 10) === 1 ? 'Carton' : 'Cartons'),
      g_desc: () => form.elements.goods.value,
      keepdry: () =>
        form.elements.instructions.value
          .split('\n')
          .map((x) => x.trim())
          .filter(Boolean)[0] || '',
      i13_1: () =>
        form.elements.instructions.value
          .split('\n')
          .map((x) => x.trim())
          .filter(Boolean)[1] || '',
      i13_2: () =>
        form.elements.instructions.value
          .split('\n')
          .map((x) => x.trim())
          .filter(Boolean)[2] || '',
      i13_3: () =>
        form.elements.instructions.value
          .split('\n')
          .map((x) => x.trim())
          .filter(Boolean)[3] || '',
      t_date: () => form.elements.cmr_date.value.split('-').reverse().join('-'),
      e_date: () => form.elements.cmr_date.value.split('-').reverse().join('-'),
    };
    // UI-01: each CMR preview field carries its box in data-box ("left top width height fontPx weight", percent of
    // the sheet). Applied through the CSSOM because a nonced <style> in the view is refused when this form is loaded
    // as a fragment into another page (the Correct dialog), and style="" attributes are blocked by the CSP.
    form.querySelectorAll('.cmr-preview-field[data-box]').forEach((el) => {
      const [left, top, width, height, font, weight] = el.dataset.box.split(' ');
      el.style.left = left + '%';
      el.style.top = top + '%';
      el.style.width = width + '%';
      el.style.height = height + '%';
      el.style.fontSize = font + 'px';
      el.style.fontWeight = weight;
    });
    // UI-11: server-side validation errors arrive as data-field-errors ({"company": "message", "crn[1]": ...}). Each
    // field is marked aria-invalid and gets its message right below it, linked through aria-describedby, so the
    // operator does not have to match the list at the top of the page to the fields.
    let fieldErrors = {};
    try {
      fieldErrors = JSON.parse(cfg.fieldErrors || '{}') || {};
    } catch (e) {
      fieldErrors = {};
    }
    let firstInvalid = null;
    Object.keys(fieldErrors).forEach((name, n) => {
      const field = form.querySelector('[name="' + CSS.escape(name) + '"]');
      if (!field) return;
      const note = doc.createElement('small');
      note.className = 'field-error';
      note.id = 'field-error-' + n;
      note.textContent = String(fieldErrors[name]);
      field.setAttribute('aria-invalid', 'true');
      field.setAttribute('aria-describedby', ((field.getAttribute('aria-describedby') || '') + ' ' + note.id).trim());
      field.insertAdjacentElement('afterend', note);
      field.addEventListener(
        'input',
        () => {
          field.removeAttribute('aria-invalid');
          note.remove();
        },
        { once: true }
      );
      firstInvalid = firstInvalid || field;
    });
    if (firstInvalid && cfg.partial !== '1') firstInvalid.focus({ preventScroll: true });
    function updateCmr() {
      form.querySelectorAll('[data-cmr-bind]').forEach((el) => {
        let fn = cmrBindings[el.dataset.cmrBind];
        if (fn) el.textContent = fn();
      });
      form.querySelectorAll('.cmr-preview-field').forEach((el) => {
        let size = parseFloat(el.dataset.baseFont || getComputedStyle(el).fontSize) || 7;
        if (!el.dataset.baseFont) el.dataset.baseFont = size;
        const max = el.clientWidth - 2,
          canvas = updateCmr.measureCanvas || (updateCmr.measureCanvas = document.createElement('canvas')),
          ctx = canvas.getContext('2d');
        if (ctx && max > 0) {
          const weight = getComputedStyle(el).fontWeight;
          ctx.font = weight + ' ' + size + 'px Arial';
          while (size > 4 && ctx.measureText(el.textContent).width > max) {
            size -= 0.25;
            ctx.font = weight + ' ' + size + 'px Arial';
          }
        }
        el.style.fontSize = size + 'px';
      });
      rows().forEach((r, i) => {
        let a = form.querySelector('[data-cmr-bind="ref' + (i + 1) + '"]');
        if (a) a.textContent = r.querySelector('.ref-input').value;
      });
    }
    form.querySelectorAll('[data-preview-tab]').forEach((b) =>
      b.addEventListener('click', () => {
        form.querySelectorAll('[data-preview-tab]').forEach((x) => x.classList.toggle('active', x === b));
        form
          .querySelectorAll('[data-preview-panel]')
          .forEach((x) => x.classList.toggle('active', x.dataset.previewPanel === b.dataset.previewTab));
      })
    );
    form.addEventListener('input', updateCmr);
    form.addEventListener('change', updateCmr);
    if (cfg.partial === '1') {
      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const submitter = e.submitter;
        const data = new FormData(form);
        if (submitter && submitter.name) data.set(submitter.name, submitter.value);
        const buttons = [...form.querySelectorAll('button[type=submit],button:not([type])')];
        buttons.forEach((b) => (b.disabled = true));
        try {
          const response = await fetch(form.action || location.href, {
            method: 'POST',
            body: data,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
          });
          const body = await response.text();
          if (response.ok) {
            let result;
            try {
              result = JSON.parse(body);
            } catch (_) {
              throw new Error(cfg.unexpectedResponse || window.fnI18n('js_unexpected_response'));
            }
            if (!result.ok)
              throw new Error(result.message || cfg.saveError || window.fnI18n('js_save_correction_failed'));
            doc.getElementById('shipment-correct-dialog')?.close();
            window.location.reload();
            return;
          }
          const content = doc.getElementById('shipment-correct-content');
          const parsed = new DOMParser().parseFromString(body, 'text/html');
          const replacement = parsed.querySelector('.shipment-correction-partial');
          if (!replacement)
            throw new Error(body || cfg.validationError || window.fnI18n('js_validate_correction_failed'));
          content.replaceChildren(replacement);
          const nextForm = content.querySelector('[data-shipment-form]');
          if (nextForm) window.fnShipmentForm.init(nextForm);
          return;
        } catch (err) {
          let box = form.querySelector('.partial-submit-error');
          if (!box) {
            box = document.createElement('div');
            box.className = 'alert error partial-submit-error';
            form.prepend(box);
          }
          box.textContent = err.message;
        } finally {
          buttons.forEach((b) => (b.disabled = false));
        }
      });
    } else {
      // 2026-11-25: double-submission guard for the main, full-page creation/correction form.
      // This is a plain native submit (no fetch/AJAX here, unlike the partial branch above), so
      // the server-side idempotency protection (shipment_claim_attempt() in shipments.php) is the
      // authoritative guard; this is a UX-layer backstop against the common cause (double-click,
      // or mashing the button while the page is still loading the next one).
      // No preventDefault(): the native submission proceeds immediately and normally. Disabling
      // is deferred one tick (setTimeout 0) so the browser has already read the clicked button's
      // name/value into the submitted form data before it becomes disabled -- disabling it
      // synchronously in this handler can make some browsers omit a disabled submitter's
      // name=value pair (here, submit_action) from the request.
      form.addEventListener('submit', () => {
        const buttons = [...form.querySelectorAll('button[type=submit],button:not([type])')];
        if (buttons.some((b) => b.disabled)) return; // already mid-submit (a second, near-simultaneous submit event): do nothing new
        setTimeout(() => {
          buttons.forEach((b) => (b.disabled = true));
        }, 0);
      });
    }

    update();
    updateCmr();
  }
  window.fnShipmentForm = { init };
  document.addEventListener('DOMContentLoaded', () =>
    document.querySelectorAll('[data-shipment-form]').forEach((form) => init(form))
  );
})();
