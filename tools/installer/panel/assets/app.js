/* fnCtrl installer panel (runs on this computer only). No framework; every text from the server is set with
 * textContent, never as HTML. */
(() => {
  'use strict';
  const token = document.querySelector('meta[name="panel-token"]').content;
  const $ = (id) => document.getElementById(id);
  const el = (tag, attrs = {}, ...kids) => {
    const e = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs)) {
      if (k === 'class') e.className = v; else if (k.startsWith('on')) e.addEventListener(k.slice(2), v); else if (v !== null && v !== undefined && v !== false) e.setAttribute(k, v === true ? '' : v);
    }
    for (const k of kids.flat()) if (k !== null && k !== undefined && k !== false) e.append(k instanceof Node ? k : document.createTextNode(String(k)));
    return e;
  };
  const icon = (level) => el('div', { class: 'ic ' + level, 'aria-hidden': 'true' }, { ok: '✓', warn: '!', error: '✕', running: '…' }[level] || '·');
  let toastTimer = null;
  const toast = (msg, isErr = false) => { const t = $('toast'); t.textContent = msg; t.className = 'toast' + (isErr ? ' err' : ''); t.hidden = false; clearTimeout(toastTimer); toastTimer = setTimeout(() => { t.hidden = true; }, 6000); };

  async function api(path, body, isForm = false) {
    const opt = body === undefined ? {} : { method: 'POST', headers: { 'X-Panel-Token': token }, body: isForm ? body : JSON.stringify(body) };
    if (body !== undefined && !isForm) opt.headers['Content-Type'] = 'application/json';
    const r = await fetch(path, opt);
    let j = {}; try { j = await r.json(); } catch (e) { j = { error: 'Unexpected answer from the panel (' + r.status + ').' }; }
    if (!r.ok || j.error) throw new Error(j.error || ('Error ' + r.status));
    return j;
  }
  /** Runs a job and calls onEvent for each event; resolves with the result event. */
  async function runJob(body, onEvent) {
    const { id } = await api('/api/jobs', body);
    let since = 0;
    for (;;) {
      await new Promise((r) => setTimeout(r, 900));
      const j = await api('/api/jobs?id=' + id + '&since=' + since);
      since = j.next;
      for (const e of j.events) { if (e.event === 'result') return e; onEvent(e); }
      if (j.done) return { ok: false, error: 'The job ended without a result.' };
    }
  }

  let S = { servers: [], packages: [], timezones: [] };
  const W = { step: 1, tested: null, preflight: null, running: false, result: null };
  const STEPS = ['Server', 'Client', 'Package and licence', 'Administrator', 'Review', 'Install', 'Done'];

  async function loadState() {
    S = await api('/api/state');
    fillServers(); fillPackages();
    const tz = $('c-tz');
    if (!tz.options.length) { for (const z of S.timezones) tz.append(el('option', { value: z }, z)); tz.value = 'Europe/Amsterdam'; }
  }
  function fillServers() {
    for (const sel of [$('srv-select'), $('k-server')]) {
      const keep = sel.value;
      sel.replaceChildren();
      for (const s of S.servers) sel.append(el('option', { value: s.id }, s.name + ' · ' + s.user + '@' + s.host));
      if (sel.id === 'srv-select') sel.append(el('option', { value: '' }, '+ Add a new server…'));
      if ([...sel.options].some((o) => o.value === keep)) sel.value = keep;
    }
    showServer();
  }
  function showServer() {
    const s = S.servers.find((x) => x.id === $('srv-select').value);
    $('srv-name').value = s ? s.name : ''; $('srv-host').value = s ? s.host : ''; $('srv-port').value = s ? s.port : 22; $('srv-user').value = s ? s.user : 'ubuntu'; $('srv-key').value = s ? s.key : '';
    $('srv-delete').hidden = !s;
    if (!s || W.tested !== s.id) { $('srv-checks').hidden = true; W.tested = null; }
  }
  function fillPackages() {
    const sel = $('p-package'); const keep = sel.value;
    sel.replaceChildren();
    if (!S.packages.length) sel.append(el('option', { value: '' }, 'No package yet: add one'));
    for (const p of S.packages) sel.append(el('option', { value: p.version }, 'fnCtrl ' + p.version + (p.installer ? '' : ' (too old for the panel)')));
    if ([...sel.options].some((o) => o.value === keep)) sel.value = keep;
    const p = S.packages.find((x) => x.version === sel.value);
    $('p-package-help').textContent = !p ? 'Download the release ZIP (for example from GitHub) and add it here.' : (p.installer ? 'Ready to install.' : 'This version cannot be installed by the panel (it needs fnCtrl 2.4.0 or newer). It can still be used by Check & repair.');
  }

  // ------------------------------------------------------------- wizard
  function render() {
    const ol = $('stepper'); ol.replaceChildren();
    STEPS.forEach((label, i) => { const n = i + 1; ol.append(el('li', { class: n === W.step ? 'cur' : (n < W.step ? 'done' : ''), 'aria-current': n === W.step ? 'step' : null }, el('span', { class: 'dot' }, n < W.step ? '✓' : String(n)), label)); });
    document.querySelectorAll('#tab-install .screen').forEach((s) => { s.hidden = Number(s.dataset.step) !== W.step; });
    $('wiz-nav').hidden = W.step >= 6;
    $('wiz-back').disabled = W.step === 1;
    $('wiz-next').textContent = W.step === 5 ? 'Install' : 'Next';
    if (W.step === 3) { $('l-domain').value = $('c-domain').value.trim().toLowerCase(); if (!$('l-code').value) newCode(); }
    if (W.step === 5) review();
    const h = document.querySelector('#tab-install .screen:not([hidden]) h1'); if (h) h.setAttribute('tabindex', '-1');
  }
  const v = (id) => $(id).value.trim();
  function collect() {
    return { type: 'create', server: $('srv-select').value, domain: v('c-domain').toLowerCase(), site_user: v('c-siteuser'), company: v('c-company'), sh_prefix: v('c-prefix').toUpperCase(),
      street: v('c-street'), postcode_city: v('c-postcode'), country: v('c-country'), place_city: v('c-place'), timezone: $('c-tz').value, lang: $('c-lang').value,
      package: $('p-package').value, install_id: v('l-code'), license_text: $('l-text').value.trim(), admin_login: v('a-login').toLowerCase(), admin_name: v('a-name'),
      admin_password: $('a-pw').value, admin_password_confirm: $('a-pw2').value, must_change: $('a-must').checked, require_2fa: $('a-2fa').checked, backup_cron: $('a-backup').checked, demo: $('a-demo').checked };
  }
  function validate(step) {
    const d = collect();
    if (step === 1 && W.tested !== d.server) return 'Test the connection to the server first.';
    if (step === 2) {
      if (!/^(?=.{4,190}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/.test(d.domain)) return 'Enter a valid domain, for example cmr.client-company.com.';
      if ((W.preflight?.sites || []).some((s) => s.domain === d.domain)) return 'fnCtrl is already installed for this domain on this server.';
      if (!/^[a-z][a-z0-9-]{2,31}$/.test(d.site_user)) return 'The site user must have 3 to 32 characters: lowercase letters, digits and hyphens, starting with a letter.';
      if (!d.company) return 'Enter the company name.';
      if (!/^[A-Z]{1,4}$/.test(d.sh_prefix)) return 'The shipment number prefix must be 1 to 4 capital letters.';
      if (!d.place_city) return 'Enter the place of issue.';
    }
    if (step === 3) {
      const p = S.packages.find((x) => x.version === d.package);
      if (!p) return 'Add and choose an fnCtrl package.';
      if (!p.installer) return 'This package is too old for the panel. Use fnCtrl 2.4.0 or newer.';
      if (d.license_text) { try { const j = JSON.parse(d.license_text); if (j.format !== 'fncontrol-license') throw new Error(); } catch (e) { return 'The licence is not a valid fnCtrl licence file.'; } }
    }
    if (step === 4) {
      if (!/^[a-z0-9._-]{2,64}$/.test(d.admin_login)) return 'The admin login must have 2 to 64 lowercase letters, digits, dots, hyphens or underscores.';
      if (!d.admin_name) return 'Enter the admin\'s full name.';
      if (d.admin_password.length < 10 || !/[A-Za-z]/.test(d.admin_password) || !/[0-9]/.test(d.admin_password)) return 'The password must have at least 10 characters, with letters and numbers.';
      if (d.admin_password !== d.admin_password_confirm) return 'The two passwords are not the same.';
    }
    return '';
  }
  function review() {
    const d = collect(); const s = S.servers.find((x) => x.id === d.server) || {};
    const rows = [['Server', s.name + ' · ' + s.host], ['Website', 'https://' + d.domain], ['Site user and database', d.site_user + ' · fnc_' + d.site_user.replace(/-/g, '_')],
      ['Company', d.company + ' · prefix ' + d.sh_prefix], ['Sender address', [d.street, d.postcode_city, d.country].filter(Boolean).join(', ') || '—'], ['Place of issue', d.place_city],
      ['Time zone and language', d.timezone + ' · ' + $('c-lang').selectedOptions[0].textContent], ['fnCtrl version', d.package], ['Installation code', d.install_id],
      ['Licence', d.license_text ? 'Licence file included' : 'None (3-day trial)'], ['Administrator', d.admin_login + ' (' + d.admin_name + ')' + (d.must_change ? ' · new password at first sign-in' : '') + (d.require_2fa ? ' · 2FA required' : '')],
      ['Will be created', 'Site user, PHP 8.3 site, database and user, SSL certificate, cron jobs' + (d.backup_cron ? ' (with daily backup)' : '')], ['Demo data', d.demo ? 'Yes' : 'No']];
    $('review').replaceChildren(...rows.map(([k, val]) => el('div', { class: 'kv' }, el('span', {}, k), el('span', {}, val))));
  }
  async function next() {
    const err = validate(W.step);
    if (err) { toast(err, true); return; }
    if (W.step === 5) { install(); return; }
    W.step++; render(); focusTitle();
  }
  const focusTitle = () => { const h = document.querySelector('#tab-install .screen:not([hidden]) h1'); if (h) h.focus(); };

  async function install() {
    const body = collect();
    W.step = 6; W.running = true; render();
    const list = $('run-steps'); list.replaceChildren();
    const rows = {}; let n = 0; const expected = 12;
    $('run-title').textContent = 'Installing…'; $('run-sub').textContent = 'Keep this window open. If a step fails, everything created in this run is removed.';
    const onEvent = (e) => {
      if (e.event !== 'step') return;
      let r = rows[e.key];
      if (!r) { r = rows[e.key] = el('div', { class: 'item' }); list.append(r); n++; }
      r.replaceChildren(icon(e.status), el('div', { class: 't' }, el('b', {}, e.text)));
      $('run-bar').style.width = Math.min(95, Math.round(n / expected * 100)) + '%';
    };
    let res;
    try { res = await runJob(body, onEvent); } catch (e) { res = { ok: false, error: e.message }; }
    // the password leaves the page as soon as the job has it
    $('a-pw').value = ''; $('a-pw2').value = ''; $('l-text').value = '';
    $('run-bar').style.width = '100%';
    W.running = false; W.result = res; W.step = 7; render(); done(res, body); focusTitle();
    loadState().catch(() => {});
  }
  function done(res, body) {
    const box = $('done'); box.replaceChildren();
    if (!res.ok) {
      box.append(el('div', { class: 'done-head' }, el('div', { class: 'big-ic error', 'aria-hidden': 'true' }, '✕'), el('h1', {}, 'Installation stopped'), el('p', { class: 'muted' }, 'Nothing is left half-installed: the steps that had run were undone.')),
        el('div', { class: 'errbox' }, res.error || 'Unknown error'),
        el('div', { class: 'row-btns' }, el('button', { type: 'button', class: 'btn pri', onclick: () => { W.step = 5; render(); } }, 'Back to review'), el('button', { type: 'button', class: 'btn', onclick: restart }, 'Start again')));
      return;
    }
    const lic = res.license || {};
    const rows = [['Website', 'https://' + res.domain], ['Administrator', res.admin_login + (res.must_change_password ? ' (asked for a new password at first sign-in)' : '')],
      ['Installation code', res.install_code], ['Licence', lic.given ? (lic.ok ? 'Installed' : 'Not installed: ' + lic.error) : 'Trial (3 days) until a licence is pasted'],
      ['fnCtrl version', res.version], ['Site user and database', res.site_user + ' · ' + res.database], ['Folder on the server', res.path]];
    const open = el('a', { class: 'btn pri', href: res.login_url, target: '_blank', rel: 'noopener' }, 'Open fnCtrl');
    box.append(el('div', { class: 'done-head' }, el('div', { class: 'big-ic ok', 'aria-hidden': 'true' }, '✓'), el('h1', {}, 'fnCtrl installed successfully'), el('p', { class: 'muted' }, body.company + ' is ready.')),
      el('div', { class: 'list' }, rows.map(([k, val]) => el('div', { class: 'kv' }, el('span', {}, k), el('span', {}, val)))),
      res.warnings && res.warnings.length ? el('div', { class: 'warnbox' }, el('b', {}, 'Please check:'), el('ul', {}, res.warnings.map((w) => el('li', {}, w)))) : null,
      el('div', { class: 'row-btns' }, open, el('button', { type: 'button', class: 'btn', onclick: () => report(res, body) }, 'Download report'), el('button', { type: 'button', class: 'btn', onclick: restart }, 'Install another client')));
    window.open(res.login_url, '_blank', 'noopener');
  }
  function report(res, body) {
    const lines = ['fnCtrl installation report', '==========================', 'Date: ' + new Date().toISOString().replace('T', ' ').slice(0, 16) + ' UTC', 'Company: ' + body.company,
      'Website: https://' + res.domain, 'Sign in: ' + res.login_url, 'Administrator login: ' + res.admin_login, 'Installation code: ' + res.install_code, 'fnCtrl version: ' + res.version,
      'Licence: ' + ((res.license || {}).ok ? 'installed' : 'trial'), 'Server folder: ' + res.path, 'Site user: ' + res.site_user, 'Database: ' + res.database,
      '', 'Warnings:', ...(res.warnings && res.warnings.length ? res.warnings.map((w) => '- ' + w) : ['- none']), '', 'No password is written in this report.'];
    const a = el('a', { href: URL.createObjectURL(new Blob([lines.join('\n') + '\n'], { type: 'text/plain' })), download: 'fnctrl-install-' + res.domain + '.txt' });
    document.body.append(a); a.click(); a.remove();
  }
  function restart() {
    for (const id of ['c-domain', 'c-siteuser', 'c-company', 'c-prefix', 'c-street', 'c-postcode', 'c-country', 'c-place', 'l-code', 'l-text', 'a-name', 'a-pw', 'a-pw2']) $(id).value = '';
    $('a-login').value = 'admin'; W.step = 1; W.result = null; render();
  }
  async function newCode() { try { $('l-code').value = (await api('/api/install-code', {})).code; } catch (e) { toast(e.message, true); } }
  function genPassword() {
    const a = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789-_';
    let p = '';
    do { const b = new Uint32Array(18); crypto.getRandomValues(b); p = Array.from(b, (x) => a[x % a.length]).join(''); } while (!/[0-9]/.test(p) || !/[a-z]/.test(p) || !/[A-Z]/.test(p));
    $('a-pw').value = p; $('a-pw2').value = p; $('a-pw').type = 'text'; $('a-pw2').type = 'text'; $('a-show').textContent = 'Hide'; $('a-show').setAttribute('aria-pressed', 'true');
    toast('Password generated. Save it in your password manager before installing.');
  }

  async function testServer() {
    const id = await saveServer(true); if (!id) return;
    const box = $('srv-checks'); box.hidden = false; box.replaceChildren(el('div', { class: 'item' }, icon('running'), el('div', { class: 't' }, el('b', {}, 'Connecting…'))));
    $('srv-test').disabled = true;
    const rows = [];
    try {
      const res = await runJob({ type: 'preflight', server: id }, (e) => { if (e.event === 'step' && e.key !== 'connect') rows.push(el('div', { class: 'item' }, icon(e.status), el('div', { class: 't' }, el('b', {}, e.text)))); });
      box.replaceChildren(...rows);
      if (res.ok) {
        W.tested = id; W.preflight = res;
        box.append(el('div', { class: 'item' }, icon('ok'), el('div', { class: 't' }, el('b', {}, 'Ready'), el('span', {}, (res.sites || []).length + ' fnCtrl installation(s) found on this server' + (res.templates && res.templates.length ? ' · vhost template: ' + res.templates[res.templates.length - 1] : '')))));
      } else { W.tested = null; box.append(el('div', { class: 'item' }, icon('error'), el('div', { class: 't' }, el('b', {}, 'Not ready'), el('span', {}, res.error || 'A check above failed.')))); }
    } catch (e) { box.replaceChildren(el('div', { class: 'item' }, icon('error'), el('div', { class: 't' }, el('b', {}, 'Connection failed'), el('span', {}, e.message)))); }
    $('srv-test').disabled = false;
  }
  async function saveServer(quiet = false) {
    try {
      const r = await api('/api/servers', { id: $('srv-select').value, name: v('srv-name'), host: v('srv-host'), port: v('srv-port'), user: v('srv-user'), key: v('srv-key') });
      await loadState(); $('srv-select').value = r.server.id; $('k-server').value = r.server.id; showServer();
      if (!quiet) toast('Server saved.');
      return r.server.id;
    } catch (e) { toast(e.message, true); return null; }
  }

  // ------------------------------------------------------------- check & repair
  const K = { site: null, sites: [], checks: [], busy: false };
  async function findSites() {
    const id = $('k-server').value; if (!id) { toast('Add a server under New installation first.', true); return; }
    $('k-load').disabled = true; $('k-sites').replaceChildren(el('p', { class: 'muted small' }, 'Looking…'));
    try {
      const res = await runJob({ type: 'preflight', server: id }, () => {});
      if (!res.sites) throw new Error(res.error || 'No answer');
      K.sites = res.sites; drawSites();
    } catch (e) { $('k-sites').replaceChildren(el('p', { class: 'muted small' }, e.message)); }
    $('k-load').disabled = false;
  }
  function drawSites() {
    $('k-sites').replaceChildren(...(K.sites.length ? K.sites.map((s) => el('button', { type: 'button', class: 'site' + (K.site && K.site.domain === s.domain ? ' sel' : ''), onclick: () => pickSite(s) },
      el('b', {}, s.domain), el('span', {}, 'v' + s.version + (s.installed ? '' : ' · not installed') + ' · ' + s.user)))
      : [el('p', { class: 'muted small' }, 'No fnCtrl installation found on this server.')]));
  }
  function pickSite(s) {
    K.site = s; drawSites();
    $('k-empty').hidden = true; $('k-main').hidden = false; $('k-title').textContent = s.domain;
    const hasPkg = S.packages.some((p) => p.version === s.version);
    $('k-sub').textContent = 'fnCtrl ' + s.version + ' · ' + (hasPkg ? 'files compared with the official ' + s.version + ' package' : 'no ' + s.version + ' package in the panel: files are not compared');
    $('k-checks').replaceChildren(); $('k-log').hidden = true; $('k-fixall').disabled = true; for (const id of ['k-ok', 'k-warn', 'k-err']) $(id).textContent = '–';
    check();
  }
  async function check() {
    if (!K.site || K.busy) return; K.busy = true; $('k-run').disabled = true; $('k-fixall').disabled = true;
    $('k-checks').replaceChildren(el('div', { class: 'item' }, icon('running'), el('div', { class: 't' }, el('b', {}, 'Checking…'))));
    try {
      const res = await runJob({ type: 'check', server: $('k-server').value, domain: K.site.domain, version: K.site.version }, () => {});
      if (!res.ok) throw new Error(res.error || 'The check failed');
      K.checks = res.checks; drawChecks(res.summary);
    } catch (e) { $('k-checks').replaceChildren(el('div', { class: 'item' }, icon('error'), el('div', { class: 't' }, el('b', {}, 'Check failed'), el('span', {}, e.message)))); }
    K.busy = false; $('k-run').disabled = false;
  }
  const repairLabel = { files: 'Restore from package', migrations: 'Run migrations', permissions: 'Fix permissions', cron: 'Recreate cron jobs', ssl: 'Issue certificate' };
  function drawChecks(sum) {
    $('k-ok').textContent = sum.ok; $('k-warn').textContent = sum.warn; $('k-err').textContent = sum.error;
    $('k-checks').replaceChildren(...K.checks.map((c) => el('div', { class: 'item' }, icon(c.level), el('div', { class: 't' }, el('b', {}, c.title), el('span', {}, c.detail)),
      c.repair ? el('button', { type: 'button', class: 'btn', onclick: () => repair([c.repair]) }, repairLabel[c.repair] || 'Repair') : null)));
    $('k-fixall').disabled = !K.checks.some((c) => c.repair);
  }
  async function repair(actions) {
    if (!K.site || K.busy) return;
    if (actions.includes('files') && !S.packages.some((p) => p.version === K.site.version)) { toast('Add the official ' + K.site.version + ' package to the panel first (New installation → Package).', true); return; }
    K.busy = true; $('k-fixall').disabled = true; $('k-run').disabled = true;
    const log = $('k-log'); log.hidden = false; log.replaceChildren();
    try {
      const res = await runJob({ type: 'repair', server: $('k-server').value, domain: K.site.domain, version: K.site.version, actions }, (e) => {
        if (e.event === 'step' && e.status !== 'running') log.append(el('div', { class: 'item' }, icon(e.status), el('div', { class: 't' }, el('b', {}, e.text))));
      });
      toast(res.ok ? 'Repair finished.' : 'Repair finished with problems: ' + (res.error || (res.failed || []).join(', ')), !res.ok);
    } catch (e) { toast(e.message, true); }
    K.busy = false; check();
  }

  // ------------------------------------------------------------- wiring
  function wire() {
    document.querySelectorAll('[data-tab]').forEach((b) => b.addEventListener('click', () => {
      if (W.running) { toast('Wait for the installation to finish.', true); return; }
      document.querySelectorAll('[data-tab]').forEach((x) => x.classList.toggle('pri', x === b));
      $('tab-install').hidden = b.dataset.tab !== 'install'; $('tab-check').hidden = b.dataset.tab !== 'check';
      if (b.dataset.tab === 'check' && !K.sites.length && $('k-server').value) findSites();
    }));
    $('srv-select').addEventListener('change', showServer);
    $('srv-save').addEventListener('click', () => saveServer());
    $('srv-delete').addEventListener('click', async () => { const id = $('srv-select').value; if (!id) return; await api('/api/servers/delete', { id }); await loadState(); toast('Server removed from the panel.'); });
    $('srv-test').addEventListener('click', testServer);
    $('c-domain').addEventListener('change', async () => { const d = v('c-domain').toLowerCase(); $('c-domain').value = d; if (d && !$('c-siteuser').dataset.edited) { try { $('c-siteuser').value = (await api('/api/site-user', { domain: d })).site_user; } catch (e) {} } });
    $('c-siteuser').addEventListener('input', () => { $('c-siteuser').dataset.edited = '1'; });
    $('c-prefix').addEventListener('input', () => { $('c-prefix').value = $('c-prefix').value.toUpperCase().replace(/[^A-Z]/g, ''); });
    $('p-package').addEventListener('change', fillPackages);
    $('p-upload').addEventListener('change', async () => {
      const f = $('p-upload').files[0]; if (!f) return;
      const fd = new FormData(); fd.append('package', f);
      toast('Checking the package…');
      try { const r = await api('/api/packages', fd, true); await loadState(); $('p-package').value = r.version; fillPackages(); toast('Package fnCtrl ' + r.version + ' added.'); } catch (e) { toast(e.message, true); }
      $('p-upload').value = '';
    });
    $('l-new').addEventListener('click', newCode);
    $('l-copy').addEventListener('click', async () => { try { await navigator.clipboard.writeText($('l-code').value); toast('Installation code copied.'); } catch (e) { $('l-code').select(); } });
    $('l-file').addEventListener('change', async () => { const f = $('l-file').files[0]; if (f && f.size < 20000) $('l-text').value = (await f.text()).trim(); $('l-file').value = ''; });
    $('a-gen').addEventListener('click', genPassword);
    $('a-show').addEventListener('click', () => { const show = $('a-pw').type === 'password'; for (const id of ['a-pw', 'a-pw2']) $(id).type = show ? 'text' : 'password'; $('a-show').textContent = show ? 'Hide' : 'Show'; $('a-show').setAttribute('aria-pressed', String(show)); });
    $('wiz-back').addEventListener('click', () => { if (W.step > 1) { W.step--; render(); focusTitle(); } });
    $('wiz-next').addEventListener('click', next);
    $('k-load').addEventListener('click', findSites);
    $('k-server').addEventListener('change', () => { K.sites = []; K.site = null; drawSites(); $('k-main').hidden = true; $('k-empty').hidden = false; });
    $('k-run').addEventListener('click', check);
    $('k-fixall').addEventListener('click', () => repair([...new Set(K.checks.filter((c) => c.repair).map((c) => c.repair))]));
    window.addEventListener('beforeunload', (e) => { if (W.running || K.busy) { e.preventDefault(); e.returnValue = ''; } });
  }

  wire(); render();
  loadState().catch((e) => toast(e.message, true));
})();
