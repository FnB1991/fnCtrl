/* v1.3.0-pl1: pallet scanning on the loading dock (phone camera via jsQR, or typed pallet number). */
(function () {
  'use strict';
  const page = document.getElementById('scan-page');
  if (!page) return;
  const d = page.dataset;
  let csrf = page.querySelector('input[name="_csrf"]')?.value || document.body.dataset.sessionCsrf || '';
  const video = document.getElementById('scan-video'),
    canvas = document.getElementById('scan-canvas'),
    ctx = canvas.getContext('2d', { willReadFrequently: true });
  const startBtn = document.getElementById('scan-start'),
    stopBtn = document.getElementById('scan-stop'),
    status = document.getElementById('scan-status');
  const list = document.getElementById('scan-pallets'),
    confirmBox = document.getElementById('scan-confirm');
  let stream = null,
    timer = null,
    starting = false,
    complete = false,
    lastCode = '',
    lastAt = 0,
    audio = null;
  // Every scan/typed value is queued and sent in order; the queue is kept in sessionStorage so a reload does not lose it.
  // Queue key: unambiguous per shipment AND per user.
  const qKey = 'fnc-scan-queue-' + encodeURIComponent(JSON.stringify([d.sh, d.user]));
  let queue = [],
    foreign = [];
  try {
    const all = JSON.parse(sessionStorage.getItem(qKey) || '[]');
    if (Array.isArray(all)) {
      queue = all.filter((i) => i && i.user === d.user);
      foreign = all.filter((i) => !(i && i.user === d.user));
    }
  } catch (e) {
    queue = [];
    foreign = [];
  }
  // Items that are not this user's are never sent and never deleted: they are written back untouched.
  const saveQueue = () => {
    try {
      sessionStorage.setItem(qKey, JSON.stringify(foreign.concat(queue)));
    } catch (e) {}
  };
  let sending = false,
    cancelling = false,
    blocked = false,
    saving = false,
    inflight = null,
    serverFailures = 0;
  // 2.11.3: a server error (HTTP 5xx) is not a connection problem. It is retried a few times with a growing pause
  // (a deadlock or a restart clears quickly), then the automatic retry stops: the scan stays queued on this device
  // and is sent again with the next scan or after a reload. Only a request that never reached the server
  // (fetch failed: offline) keeps the endless "check the connection" retry.
  const SERVER_RETRIES = 3;
  function serverError(message) {
    serverFailures++;
    beep(false);
    if (serverFailures <= SERVER_RETRIES) {
      say(message || d.msgServer, 'error');
      setTimeout(pump, 3000 * 2 ** (serverFailures - 1));
    } else {
      say(d.msgServerStopped, 'error');
    }
    return false;
  }
  async function renewToken() {
    try {
      const r = await fetch(d.tokenUrl, {
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { Accept: 'application/json' },
      });
      const j = await r.json();
      if (j && j.ok && j.token) {
        if (j.login !== d.user) {
          say(d.msgOtherUser, 'error');
          return false;
        }
        csrf = j.token;
        page.querySelectorAll('input[name="_csrf"]').forEach((i) => (i.value = j.token));
        return true;
      }
    } catch (e) {}
    return false;
  }
  const uuid = () =>
    crypto.randomUUID
      ? crypto.randomUUID()
      : '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (c) =>
          (c ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (c / 4)))).toString(16)
        );
  function beep(ok) {
    try {
      audio = audio || new (window.AudioContext || window.webkitAudioContext)();
      const o = audio.createOscillator(),
        g = audio.createGain();
      o.frequency.value = ok ? 880 : 220;
      g.gain.value = 0.12;
      o.connect(g);
      g.connect(audio.destination);
      o.start();
      o.stop(audio.currentTime + (ok ? 0.12 : 0.35));
    } catch (e) {}
  }
  const flashBox = document.getElementById('scan-flash'),
    live = document.getElementById('scan-live');
  let flashTimer = null;
  // v1.3.0-pl3: big coloured overlay on the camera (iPhone has no vibration) + the status line at the top.
  function flash(kind, text) {
    if (!flashBox) return;
    flashBox.className = 'scan-flash show scan-' + kind;
    flashBox.querySelector('b').textContent = kind === 'ok' ? '✓' : kind === 'warn' ? '!' : '✗';
    flashBox.querySelector('span').textContent = text;
    clearTimeout(flashTimer);
    flashTimer = setTimeout(
      () => {
        flashBox.className = 'scan-flash';
      },
      kind === 'ok' ? 1200 : 2600
    );
  }
  function say(text, kind) {
    status.textContent = text;
    status.className = 'scan-status scan-' + kind;
  }
  function fill(t, v) {
    return String(t || '').replace(/\{(\w+)\}/g, (m, k) => (v[k] !== undefined ? v[k] : m));
  }
  function render(r) {
    page.querySelector('[data-scan-count]').textContent = r.scanned;
    page.querySelector('[data-scan-total]').textContent = r.total;
    // 2026-11-24 (issue #3, Camada 2): a combined session's response items carry their own 'sh' (a single-shipment
    // session's items do not -- there is only one shipment, d.sh), so data-scan-key disambiguates "pallet 1 of A" from
    // "pallet 1 of B" when both are on screen together; data-pallet-no alone would match the first one it found.
    (r.pallets || []).forEach((p) => {
      const key = (p.sh || d.sh) + '|' + p.no;
      const li =
        list.querySelector('[data-scan-key="' + CSS.escape(key) + '"]') ||
        list.querySelector('[data-pallet-no="' + p.no + '"]');
      if (!li) return;
      li.classList.toggle('scanned', !!p.scanned);
      const st = li.querySelector('.scan-pallet-state');
      if (st) st.textContent = p.scanned ? d.stateDone : d.stateMissing;
    });
    // Complete whatever the result of this particular scan (e.g. a retried last scan answers "duplicate"): stop the camera.
    const inc = document.getElementById('scan-incomplete');
    if (inc) {
      const missing = Math.max(0, r.total - r.scanned);
      const cb = inc.querySelector('input');
      inc.hidden = missing === 0;
      cb.disabled = missing === 0;
      cb.required = missing > 0;
      const t = inc.querySelector('[data-incomplete-text]');
      if (t) t.textContent = fill(d.msgIncomplete, { missing });
    }
    // A combined session has no "load anyway" -- keep the confirm button disabled until the whole group is scanned.
    const allDone = r.total > 0 && r.scanned >= r.total;
    if (confirmBox.dataset.group === '1') {
      const submitBtn = document.querySelector('#scan-confirm-form button[type="submit"]');
      if (submitBtn && !saving) {
        submitBtn.disabled = !allDone || blocked;
        if (allDone) submitBtn.removeAttribute?.('aria-describedby');
      }
      renderGroup(r);
    }
    renderSteps(allDone);
    if (r.total > 0 && r.scanned >= r.total && !complete) {
      complete = true;
      stop();
      confirmBox.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }
  // 2.12.0 (UX-01B): progress per shipment of a combined loading, the overall line and what is still missing before
  // the confirmation unlocks (computed from the pallets the server returned, never from local guesses).
  function renderGroup(r) {
    const per = {};
    (r.pallets || []).forEach((p) => {
      const c = (per[p.sh] = per[p.sh] || { done: 0, total: 0 });
      c.total++;
      if (p.scanned) c.done++;
    });
    let shipsComplete = 0;
    const remaining = [];
    const shs = Object.keys(per);
    shs.forEach((sh) => {
      const c = per[sh];
      if (c.done >= c.total) shipsComplete++;
      else remaining.push(fill(d.msgRemainingItem, { sh, n: c.total - c.done }));
      const li = document.querySelector('#scan-group-list [data-group-sh="' + CSS.escape(sh) + '"]');
      if (!li) return;
      li.classList.toggle('is-complete', c.done >= c.total);
      const count = li.querySelector('[data-group-count]'),
        st = li.querySelector('[data-group-state]');
      if (count) count.textContent = fill(d.msgShipPallets, { done: c.done, total: c.total });
      if (st) st.textContent = c.done >= c.total ? d.msgShipComplete : fill(d.msgShipMissing, { n: c.total - c.done });
    });
    const overall = page.querySelector('[data-scan-overall]');
    if (overall)
      overall.textContent = fill(d.msgOverall, {
        done: r.scanned,
        total: r.total,
        complete: shipsComplete,
        n: shs.length,
      });
    const locked = document.getElementById('scan-locked');
    if (locked) {
      locked.hidden = remaining.length === 0;
      const rem = locked.querySelector('[data-locked-remaining]');
      if (rem) rem.textContent = fill(d.msgRemaining, { list: remaining.join(', ') });
    }
  }
  // Step 1 (scan pallets) is done once every pallet is scanned; step 2 (confirm loading) is then the current step.
  function renderSteps(allDone) {
    (document.querySelectorAll?.('.loading-step') || []).forEach((li) => {
      const current = (li.dataset.step === 'confirm') === allDone;
      li.classList.toggle('is-current', current);
      li.classList.toggle('is-done', allDone && li.dataset.step === 'scan');
      if (current) li.setAttribute('aria-current', 'step');
      else li.removeAttribute('aria-current');
    });
  }
  // A shipment of this loading is no longer pending: nothing more can be scanned or confirmed here (the server
  // refuses the whole group); say which shipment and offer the way back to the list.
  function block(text) {
    blocked = true;
    stop();
    queue.length = 0;
    saveQueue();
    const box = document.getElementById('scan-blocked');
    if (box) {
      const p = box.querySelector('[data-blocked-text]');
      if (p) p.textContent = text;
      box.hidden = false;
      box.setAttribute?.('role', 'alert');
    }
    const submitBtn = document.querySelector('#scan-confirm-form button[type="submit"]');
    if (submitBtn) submitBtn.disabled = true;
    startBtn.hidden = true;
  }
  function enqueue(code, source) {
    if (cancelling || blocked) return;
    if (source === 'camera' && queue.some((q) => q.code === code)) return;
    queue.push({ code, source, id: uuid(), user: d.user });
    saveQueue();
    pump();
  }
  async function pump() {
    if (sending || cancelling) return;
    sending = true;
    try {
      while (queue.length && !cancelling) {
        const item = queue[0];
        inflight = send(item);
        const done = await inflight;
        inflight = null;
        if (done) {
          queue.shift();
          saveQueue();
        } else break;
      }
    } finally {
      sending = false;
    }
  }
  // Returns true when the item is finished (answered by the server), false to keep it for a retry.
  async function send(item) {
    try {
      if (item.user !== d.user) {
        foreign.push(queue.shift());
        saveQueue();
        return false;
      } // defensive: park it, never send or drop it
      const body = new URLSearchParams({
        _csrf: csrf,
        sh: d.sh,
        code: item.code,
        source: item.source,
        client_event_id: item.id,
        expected_user: d.user,
      });
      const res = await fetch(d.api, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
        body,
      });
      // CSRF token changed (e.g. signed in again in another tab): renew it and resend the SAME item (same id).
      if (res.status === 419) {
        if (await renewToken()) {
          setTimeout(pump, 200);
        } else {
          say(d.msgSession, 'error');
          setTimeout(pump, 5000);
        }
        return false;
      }
      if (res.status === 409) {
        say(d.msgOtherUser, 'error');
        beep(false);
        setTimeout(async () => {
          await renewToken();
          pump();
        }, 10000);
        return false;
      } // other user signed in: keep, wait for the right one
      const r = await res.json().catch(() => null);
      // A server error page (HTTP 5xx, not JSON) is a server error, not an ended session.
      if (!r && res.status >= 500) return serverError('');
      // Not JSON = the session ended and we were sent to the sign-in page: keep the queue, ask to sign in, keep retrying.
      if (!r) {
        say(d.msgSession, 'error');
        beep(false);
        setTimeout(async () => {
          await renewToken();
          pump();
        }, 5000);
        return false;
      }
      if (res.status >= 500) return serverError(r.error);
      if (!res.ok || !r.ok) {
        // 4xx: refused for good (validation, permission, business rule): show why and drop it, never retry.
        say(r.error || d.msgRejected, 'error');
        beep(false);
        serverFailures = 0;
        return true;
      }
      serverFailures = 0;
      // 2.12.0: every scan message names its shipment: the pallet's own SH (combined loading), the shipment it really
      // belongs to (wrong shipment) or the shipments that are no longer pending.
      const notPending = (r.not_pending_sh || []).join(', ');
      const v = {
        n: r.pallet_no ?? '',
        sh:
          r.result === 'wrong_shipment'
            ? (r.sh_found ?? '')
            : r.result === 'not_pending'
              ? notPending || d.sh
              : r.pallet_sh || d.sh,
        scanned: r.scanned,
        total: r.total,
      };
      const map = {
        ok: [d.msgOk, 'ok'],
        duplicate: [d.msgDuplicate, 'warn'],
        wrong_shipment: [d.msgWrong, 'error'],
        invalid: [d.msgInvalid, 'error'],
        invalid_token: [d.msgInvalidToken, 'error'],
        unknown: [d.msgUnknown, 'error'],
        void: [d.msgVoid, 'error'],
        not_pending: [d.group === '1' ? d.msgNotPendingGroup || d.msgNotPending : d.msgNotPending, 'error'],
      };
      const [msg, kind] = map[r.result] || [d.msgInvalid, 'error'];
      say(fill(msg, v) + (r.total > 0 && r.scanned >= r.total ? ' ' + d.msgComplete : ''), kind);
      flash(kind, fill(msg, v));
      beep(kind === 'ok');
      if (navigator.vibrate) navigator.vibrate(kind === 'ok' ? 60 : [120, 60, 120]);
      render(r);
      if (r.result === 'not_pending') block(fill(msg, v));
      return true;
    } catch (e) {
      say(d.msgNetwork, 'error');
      beep(false);
      setTimeout(pump, 3000);
      return false;
    } // network down: keep it queued, same id, retry
  }
  function tick() {
    if (!stream || video.readyState < 2) return;
    const w = Math.min(640, video.videoWidth),
      h = Math.round(video.videoHeight * (w / video.videoWidth));
    if (!w || !h) return;
    canvas.width = w;
    canvas.height = h;
    ctx.drawImage(video, 0, 0, w, h);
    const img = ctx.getImageData(0, 0, w, h);
    const code = window.jsQR ? window.jsQR(img.data, w, h, { inversionAttempts: 'dontInvert' }) : null;
    if (code && code.data) {
      const now = Date.now();
      if (code.data === lastCode && now - lastAt < 2500) return;
      lastCode = code.data;
      lastAt = now;
      enqueue(code.data, 'camera');
    }
  }
  async function start() {
    if (starting || stream || complete) return;
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || !window.jsQR) {
      say(d.msgCameraUnavailable, 'error');
      return;
    }
    starting = true;
    startBtn.disabled = true;
    let s = null;
    try {
      s = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false });
    } catch (e) {
      say(e && e.name === 'NotAllowedError' ? d.msgCameraDenied : d.msgCameraUnavailable, 'error');
    } finally {
      starting = false;
      startBtn.disabled = false;
    }
    if (!s) return;
    // The page may have been hidden, the scan completed or stop pressed while the permission prompt was open.
    if (document.hidden || complete) {
      s.getTracks().forEach((t) => t.stop());
      return;
    }
    stream = s;
    video.srcObject = stream;
    video.hidden = false;
    await video.play().catch(() => {});
    startBtn.hidden = true;
    stopBtn.hidden = false;
    if (live) live.hidden = false;
    timer = setInterval(tick, 180);
    try {
      audio = audio || new (window.AudioContext || window.webkitAudioContext)();
      if (audio.state === 'suspended') audio.resume();
    } catch (e) {} // iOS: sound only after a tap
  }
  function stop() {
    if (timer) {
      clearInterval(timer);
      timer = null;
    }
    if (stream) {
      stream.getTracks().forEach((t) => t.stop());
      stream = null;
    }
    video.srcObject = null;
    video.hidden = true;
    startBtn.hidden = complete;
    stopBtn.hidden = true;
    if (live) live.hidden = true;
  }
  startBtn.addEventListener('click', start);
  stopBtn.addEventListener('click', stop);
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) stop();
  });
  document.getElementById('scan-manual')?.addEventListener('submit', (e) => {
    e.preventDefault();
    const i = e.target.elements.code;
    const v = i.value.trim();
    if (v) {
      enqueue(v, 'manual');
      i.value = '';
      i.focus();
    }
  });
  const form = document.getElementById('scan-confirm-form'),
    err = document.getElementById('scan-confirm-error');
  const sel = form.elements.carrier_choice,
    otherWrap = form.querySelector('[data-other-carrier]'),
    other = form.elements.other_carrier;
  sel.addEventListener('change', () => {
    const o = sel.value === '__other__';
    otherWrap.hidden = !o;
    other.disabled = !o;
    other.required = o;
  });
  // 2.12.0: one confirmation request at a time; the button says "Saving…" until the answer arrives.
  const submitBtn = form.querySelector('button[type="submit"]');
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (saving || blocked) return;
    err.hidden = true;
    if (!form.reportValidity()) return;
    saving = true;
    const label = submitBtn ? submitBtn.textContent : '';
    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.setAttribute?.('aria-busy', 'true');
      if (submitBtn.dataset?.savingLabel) submitBtn.textContent = submitBtn.dataset.savingLabel;
    }
    try {
      const res = await fetch(d.save, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
        body: new FormData(form),
      });
      const r = await res.json().catch(() => null);
      if (res.ok && r && r.ok) {
        window.location.href = d.back;
        return;
      }
      err.textContent = (r && r.error) || (res.status >= 500 ? d.msgServer : d.msgRejected);
      err.hidden = false;
    } catch (x) {
      err.textContent = d.msgNetwork;
      err.hidden = false;
    }
    saving = false;
    if (submitBtn) {
      submitBtn.textContent = label;
      submitBtn.removeAttribute?.('aria-busy');
      submitBtn.disabled = blocked || (confirmBox.dataset.group === '1' && !complete);
    }
  });
  if (confirmBox.dataset.complete === '1') complete = true;
  // v1.3.0-pl3: cancel the scan session (pallets back to "not scanned") and return to the Loading list.
  const cancelBtn = document.getElementById('scan-cancel'),
    cancelDlg = document.getElementById('scan-cancel-dialog');
  if (cancelBtn && cancelDlg) {
    cancelBtn.addEventListener('click', () => {
      if (cancelDlg.showModal) cancelDlg.showModal();
    });
    cancelDlg.addEventListener('close', async () => {
      if (cancelDlg.returnValue !== 'yes') return;
      // Block new scans, stop the camera and WAIT for the request already on its way, so it cannot re-mark a pallet after the reset.
      cancelling = true;
      stop();
      if (inflight) {
        try {
          await inflight;
        } catch (e) {}
      }
      queue.length = 0;
      saveQueue();
      try {
        const res = await fetch(d.reset, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
          body: new URLSearchParams({ _csrf: csrf, sh: d.sh }),
        });
        const r = await res.json().catch(() => null);
        if (res.ok && r && r.ok) {
          window.location.href = d.back;
          return;
        }
        say((r && r.error) || (res.status >= 500 ? d.msgServer : d.msgRejected), 'error');
      } catch (e) {
        say(d.msgNetwork, 'error');
      }
      cancelling = false;
    });
  }
  if (queue.length) pump(); // resend anything left from before a reload
})();
