// 2.9.0: proof of delivery, public page. The receiver signs with a finger or the mouse; on submit the drawing is sent
// as a JPEG data URL in the hidden "signature" field (white background, so it prints on the proof-of-delivery PDF).
(() => {
  const form = document.getElementById('pod-form');
  const pad = document.getElementById('pod-signature-pad');
  const field = document.getElementById('pod-signature-data');
  if (!form || !pad || !field) return;
  const ctx = pad.getContext('2d');
  let drawing = false;
  let signed = false;
  const reset = () => {
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, pad.width, pad.height);
    ctx.strokeStyle = '#111';
    ctx.lineWidth = 3;
    ctx.lineCap = 'round';
    signed = false;
  };
  const point = (e) => {
    const r = pad.getBoundingClientRect();
    return [((e.clientX - r.left) * pad.width) / r.width, ((e.clientY - r.top) * pad.height) / r.height];
  };
  reset();
  pad.addEventListener('pointerdown', (e) => {
    drawing = true;
    pad.setPointerCapture(e.pointerId);
    const [x, y] = point(e);
    ctx.beginPath();
    ctx.moveTo(x, y);
  });
  pad.addEventListener('pointermove', (e) => {
    if (!drawing) return;
    const [x, y] = point(e);
    ctx.lineTo(x, y);
    ctx.stroke();
    signed = true;
  });
  const stop = () => {
    drawing = false;
  };
  pad.addEventListener('pointerup', stop);
  pad.addEventListener('pointercancel', stop);
  document.getElementById('pod-signature-clear')?.addEventListener('click', reset);
  form.addEventListener('submit', (event) => {
    // 2.10.0: one answer per tap; a second tap while the first is uploading is ignored
    if (form.dataset.sent === '1') {
      event.preventDefault();
      return;
    }
    form.dataset.sent = '1';
    field.value = signed ? pad.toDataURL('image/jpeg', 0.8) : '';
    form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((b) => {
      b.setAttribute('aria-disabled', 'true');
    });
  });
})();
