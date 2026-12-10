// 2.12.0 (UX-01 / UX-01B): RUNS the loading-state functions of public/assets/app.js and the combined-loading parts of
// public/assets/loading-scan.js against minimal fakes, and prints one JSON object of results for
// tests/v2120_loading_workflow_test.php.
'use strict';
const fs = require('fs'),
  path = require('path'),
  vm = require('vm');
const out = {};
// --- 1. state machine (app.js): extract the two pure functions by name and run them in a sandbox ---
const app = fs.readFileSync(path.join(__dirname, '../../public/assets/app.js'), 'utf8');
function extract(src, name) {
  const start = src.indexOf('function ' + name + '(');
  if (start < 0) throw new Error('missing ' + name);
  let i = src.indexOf('{', start),
    depth = 0;
  for (; i < src.length; i++) {
    if (src[i] === '{') depth++;
    else if (src[i] === '}' && --depth === 0) break;
  }
  return src.slice(start, i + 1);
}
const fx = {};
vm.runInNewContext(
  extract(app, 'loadingRowState') + extract(app, 'loadingBatchState') + ';fx.row=loadingRowState;fx.batch=loadingBatchState;',
  { fx, Number, Math }
);
out.row = {
  none: fx.row(0, 0),
  fresh: fx.row(6, 0),
  progress: fx.row(6, 2),
  ready: fx.row(6, 6),
  over: fx.row(3, 9),
};
const B = (rows, max = 30) => fx.batch(rows, max);
out.batch = {
  empty: B([]).mode,
  start: B([{ total: 6, done: 0 }, { total: 3, done: 0 }, { total: 2, done: 0 }]),
  cont: B([{ total: 6, done: 1 }, { total: 3, done: 2 }, { total: 2, done: 2 }]),
  confirm: B([{ total: 6, done: 6 }, { total: 0, done: 0 }]).mode,
  noPallets: B([{ total: 0, done: 0 }]).mode,
  partialOne: B([{ total: 6, done: 6 }, { total: 3, done: 0 }]).mode,
  max: B(Array.from({ length: 30 }, () => ({ total: 1, done: 0 }))).mode,
  tooMany: B(Array.from({ length: 31 }, () => ({ total: 1, done: 1 }))).mode,
  overCount: B([{ total: 2, done: 5 }, { total: 2, done: 0 }]),
};
// --- 2. combined scan page (loading-scan.js) against a fake page ---
const scanSrc = fs.readFileSync(path.join(__dirname, '../../public/assets/loading-scan.js'), 'utf8');
const listeners = {};
function el(id, extra = {}) {
  const attrs = {};
  return Object.assign(
    {
      id,
      hidden: false,
      disabled: false,
      textContent: '',
      className: '',
      dataset: {},
      value: '',
      classList: { toggle() {}, add() {}, remove() {} },
      setAttribute(k, v) {
        attrs[k] = v;
      },
      removeAttribute(k) {
        delete attrs[k];
      },
      attrs,
      addEventListener(t, f) {
        (listeners[id + ':' + t] = listeners[id + ':' + t] || []).push(f);
      },
      querySelector() {
        return null;
      },
      querySelectorAll() {
        return [];
      },
      scrollIntoView() {},
      getContext() {
        return {};
      },
      reportValidity() {
        return true;
      },
      elements: {},
    },
    extra
  );
}
const store = {};
const status = el('scan-status');
const blockedText = { textContent: '' };
const blocked = el('scan-blocked', { hidden: true, querySelector: (s) => (s === '[data-blocked-text]' ? blockedText : null) });
const remaining = { textContent: '' };
const locked = el('scan-locked', { querySelector: (s) => (s === '[data-locked-remaining]' ? remaining : null) });
const overall = { textContent: '' };
const page = el('scan-page', {
  dataset: {
    sh: 'NL-1,NL-2',
    group: '1',
    user: 'anna',
    api: 'api',
    save: 'save',
    back: 'back',
    tokenUrl: 'tok',
    msgOk: '{sh} · Pallet {n} scanned successfully · {scanned} of {total}',
    msgDuplicate: '{sh} · Pallet {n} was already scanned.',
    msgWrong: 'STOP: This pallet belongs to {sh}, which is not part of this loading.',
    msgNotPending: '{sh} single',
    msgNotPendingGroup: '{sh} is no longer waiting for loading.',
    msgOverall: '{done} of {total} pallets scanned · {complete} of {n} shipments complete',
    msgShipPallets: '{done}/{total} pallets',
    msgShipMissing: '{n} missing',
    msgShipComplete: 'Complete',
    msgRemaining: 'Remaining: {list}',
    msgRemainingItem: '{sh} ({n})',
    msgNetwork: 'net',
    msgServer: 'server',
    msgRejected: 'rejected',
    msgComplete: 'complete',
    stateDone: 'done',
    stateMissing: 'missing',
  },
  querySelector(s) {
    if (s === 'input[name="_csrf"]') return { value: 'T1' };
    if (s === '[data-scan-count]' || s === '[data-scan-total]') return { textContent: '' };
    if (s === '[data-scan-overall]') return overall;
    return null;
  },
});
const manual = el('scan-manual');
const codeInput = { value: '', focus() {} };
manual.elements = { code: codeInput };
const submitBtn = el('submit', { dataset: { savingLabel: 'Saving…' }, textContent: 'Confirm selected loading (2)', disabled: false });
const confirmForm = el('scan-confirm-form', {
  elements: { carrier_choice: { value: '', addEventListener() {} }, other_carrier: {} },
  querySelector: (s) => (s === 'button[type="submit"]' ? submitBtn : { hidden: true }),
});
const els = {
  'scan-page': page,
  'scan-video': el('scan-video'),
  'scan-canvas': el('scan-canvas'),
  'scan-start': el('scan-start'),
  'scan-stop': el('scan-stop'),
  'scan-status': status,
  'scan-pallets': el('scan-pallets'),
  'scan-confirm': el('scan-confirm', { dataset: { group: '1', complete: '0' } }),
  'scan-manual': manual,
  'scan-confirm-form': confirmForm,
  'scan-confirm-error': el('scan-confirm-error'),
  'scan-blocked': blocked,
  'scan-locked': locked,
};
const calls = [];
const replies = [];
let saveResolve = null;
const sandbox = {
  console,
  setTimeout: () => 0,
  setInterval: () => 0,
  clearInterval() {},
  URLSearchParams,
  FormData: function () {},
  JSON,
  Array,
  Object,
  String,
  Date,
  Math,
  Promise,
  CSS: { escape: (s) => s },
  crypto: { randomUUID: () => '11111111-1111-4111-8111-' + String(calls.length).padStart(12, '0'), getRandomValues: (a) => a },
  sessionStorage: { getItem: (k) => store[k] ?? null, setItem: (k, v) => (store[k] = v) },
  navigator: { mediaDevices: null },
  document: {
    getElementById: (id) => els[id] || null,
    querySelector: (s) => (s === '#scan-confirm-form button[type="submit"]' ? submitBtn : null),
    querySelectorAll: () => [],
    addEventListener() {},
    hidden: false,
    body: { dataset: {} },
  },
  window: {},
  fetch: async (url, opt) => {
    calls.push({ url, body: String((opt && opt.body) || '') });
    if (url === 'save') return new Promise((r) => (saveResolve = r));
    const r = replies.shift() || { status: 200, body: { ok: true, result: 'invalid', scanned: 0, total: 0, pallets: [] } };
    return { ok: r.status < 400, status: r.status, json: async () => r.body };
  },
};
sandbox.window = sandbox;
const tick = () => new Promise((r) => setImmediate(r));
const scan = async (code) => {
  codeInput.value = code;
  (listeners['scan-manual:submit'] || []).forEach((f) => f({ preventDefault() {}, target: manual }));
  for (let i = 0; i < 4; i++) await tick();
};
const pallets = (a, b) => [
  { sh: 'NL-1', no: 1, scanned: a >= 1 },
  { sh: 'NL-1', no: 2, scanned: a >= 2 },
  { sh: 'NL-2', no: 1, scanned: b >= 1 },
];
(async () => {
  vm.runInNewContext(scanSrc, sandbox, { filename: 'loading-scan.js' });
  replies.push({ status: 200, body: { ok: true, result: 'ok', pallet_no: 1, pallet_sh: 'NL-2', scanned: 1, total: 3, pallets: pallets(0, 1) } });
  await scan('NL-2-P01');
  out.okMsg = status.textContent;
  out.overall = overall.textContent;
  out.remaining = remaining.textContent;
  out.lockedHidden = locked.hidden;
  out.submitDisabledIncomplete = submitBtn.disabled;
  replies.push({ status: 200, body: { ok: true, result: 'duplicate', pallet_no: 1, pallet_sh: 'NL-2', scanned: 1, total: 3, pallets: pallets(0, 1) } });
  await scan('NL-2-P01');
  out.dupMsg = status.textContent;
  replies.push({ status: 200, body: { ok: true, result: 'wrong_shipment', pallet_no: 1, sh_found: 'NL-9', scanned: 1, total: 3, pallets: pallets(0, 1) } });
  await scan('NL-9-P01');
  out.wrongMsg = status.textContent;
  replies.push({ status: 200, body: { ok: true, result: 'ok', pallet_no: 2, pallet_sh: 'NL-1', scanned: 3, total: 3, pallets: pallets(2, 1) } });
  await scan('NL-1-P02');
  out.lockedHiddenComplete = locked.hidden;
  out.submitEnabledComplete = !submitBtn.disabled;
  // double submit: two submit events while the first request is still open -> one request, "Saving…" shown
  const submit = () => (listeners['scan-confirm-form:submit'] || []).forEach((f) => f({ preventDefault() {} }));
  submit();
  submit();
  await tick();
  out.saveRequests = calls.filter((c) => c.url === 'save').length;
  out.savingLabel = submitBtn.textContent;
  out.savingDisabled = submitBtn.disabled;
  saveResolve({ ok: false, status: 422, json: async () => ({ ok: false, error: 'refused' }) });
  for (let i = 0; i < 4; i++) await tick();
  out.labelRestored = submitBtn.textContent;
  out.enabledAfterRefusal = !submitBtn.disabled;
  // a shipment left the loading: named, blocked, nothing more is sent
  replies.push({ status: 200, body: { ok: true, result: 'not_pending', not_pending_sh: ['NL-1'], scanned: 3, total: 3, pallets: pallets(2, 1) } });
  await scan('NL-2-P01');
  out.blockedShown = !blocked.hidden;
  out.blockedText = blockedText.textContent;
  out.submitDisabledBlocked = submitBtn.disabled;
  const before = calls.filter((c) => c.url === 'api').length;
  await scan('NL-2-P02');
  out.noSendAfterBlock = calls.filter((c) => c.url === 'api').length === before;
  console.log(JSON.stringify(out));
})().catch((e) => console.log(JSON.stringify({ error: String(e && e.stack) })));
