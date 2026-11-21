/*
 * 1.7.0 DM-2 evidence tooling (test-only; never loaded by the application).
 * WCAG 2.x contrast audit on the real CSS cascade of a theme gallery page.
 * Injected by tests/fixtures/theme_gallery_capture.py into the local test pages
 * and called as fnThemeContrastAudit(); returns an array of measurements:
 *   k: text | placeholder | border | indicator | focus, el, fg, bg, r (ratio),
 *   need (minimum: 4.5 normal text, 3 large text / UI boundary / focus), dis (disabled).
 * The background is composited from the element's ancestors (alpha included);
 * focusable elements are focused for real to measure their focus indicator.
 */
window.fnThemeContrastAudit = function () {
  function parse(c) {
    var m = /rgba?\(([^)]+)\)/.exec(c || '');
    if (!m) return null;
    var p = m[1].split(/[\s,\/]+/).filter(Boolean).map(function (x) { return x.endsWith('%') ? parseFloat(x) / 100 : parseFloat(x); });
    return [p[0], p[1], p[2], p.length > 3 ? p[3] : 1];
  }
  function over(t, b) {
    var a = t[3] + b[3] * (1 - t[3]);
    if (a === 0) return [0, 0, 0, 0];
    var r = [0, 1, 2].map(function (i) { return (t[i] * t[3] + b[i] * b[3] * (1 - t[3])) / a; });
    r.push(a); return r;
  }
  function lum(c) {
    var v = [c[0], c[1], c[2]].map(function (x) { x /= 255; return x <= 0.04045 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4); });
    return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2];
  }
  function ratio(a, b) { var x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); }
  function hex(c) { return '#' + [0, 1, 2].map(function (i) { return ('0' + Math.round(c[i]).toString(16)).slice(-2); }).join(''); }
  var canvas = parse(getComputedStyle(document.documentElement).backgroundColor);
  var bodyBg = parse(getComputedStyle(document.body).backgroundColor);
  var base = (canvas && canvas[3] > 0) ? canvas : (bodyBg && bodyBg[3] > 0 ? bodyBg : [255, 255, 255, 1]);
  function effBg(el) {
    var stack = [];
    for (var e = el; e && e.nodeType === 1; e = e.parentElement) {
      var b = parse(getComputedStyle(e).backgroundColor);
      if (b && b[3] > 0) { stack.push(b); if (b[3] >= 1) break; }
    }
    var res = [base[0], base[1], base[2], 1];
    for (var i = stack.length - 1; i >= 0; i--) res = over(stack[i], res);
    return res;
  }
  function visible(el) {
    var r = el.getBoundingClientRect(), cs = getComputedStyle(el);
    return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none' && parseFloat(cs.opacity) > 0;
  }
  function name(el) {
    var parts = [];
    for (var e = el, n = 0; e && e.nodeType === 1 && n < 3; e = e.parentElement, n++) {
      var s = e.tagName.toLowerCase();
      if (e.id) s += '#' + e.id;
      if (e.classList.length) s += '.' + Array.prototype.slice.call(e.classList, 0, 2).join('.');
      parts.unshift(s);
      if (e.id || e.classList.length) break;
    }
    return parts.join(' ');
  }
  function disabled(el) { return !!el.closest(':disabled,[aria-disabled=true]'); }
  var out = [];
  var all = document.querySelectorAll('body *');
  all.forEach(function (el) {
    if (!visible(el) || el.closest('script,style,svg,#audit-out')) return;
    var cs = getComputedStyle(el);
    var own = Array.prototype.some.call(el.childNodes, function (n) { return n.nodeType === 3 && n.textContent.trim() !== ''; });
    if (own) {
      var fg = parse(cs.color), bg = effBg(el);
      var f = over(fg, bg);
      var size = parseFloat(cs.fontSize), weight = parseInt(cs.fontWeight, 10);
      var large = size >= 24 || (size >= 18.66 && weight >= 700);
      out.push({ k: 'text', el: name(el), fg: hex(f), bg: hex(bg), r: +ratio(f, bg).toFixed(2), need: large ? 3 : 4.5, dis: disabled(el), t: el.textContent.trim().slice(0, 24) });
    }
    if (/\b(status-dot|db-status-dot)\b/.test(el.className)) {
      var d = parse(cs.backgroundColor), pb = effBg(el.parentElement);
      out.push({ k: 'indicator', el: name(el), fg: hex(over(d, pb)), bg: hex(pb), r: +ratio(over(d, pb), pb).toFixed(2), need: 3 });
    }
    if (/^(INPUT|SELECT|TEXTAREA)$/.test(el.tagName) && el.type !== 'checkbox' && el.type !== 'radio' && el.type !== 'hidden') {
      var bc = parse(cs.borderTopColor), ob = effBg(el.parentElement);
      out.push({ k: 'border', el: name(el), fg: hex(over(bc, ob)), bg: hex(ob), r: +ratio(over(bc, ob), ob).toFixed(2), need: 3, dis: disabled(el) });
      var ph = parse(getComputedStyle(el, '::placeholder').color);
      if (el.placeholder && ph) { var ib = effBg(el); out.push({ k: 'placeholder', el: name(el), fg: hex(over(ph, ib)), bg: hex(ib), r: +ratio(over(ph, ib), ib).toFixed(2), need: 4.5 }); }
    }
  });
  // focus indicators
  document.querySelectorAll('a[href],button,input:not([type=hidden]),select,textarea,summary').forEach(function (el) {
    if (!visible(el) || disabled(el)) return;
    try { el.focus({ focusVisible: true, preventScroll: true }); } catch (e) { el.focus(); }
    if (document.activeElement !== el) return;
    var cs = getComputedStyle(el), pb = effBg(el.parentElement), col = null, how = '';
    if (cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) > 0) { col = parse(cs.outlineColor); how = 'outline ' + cs.outlineWidth; }
    else if (cs.boxShadow && cs.boxShadow !== 'none') { col = parse(cs.boxShadow); how = 'box-shadow'; }
    if (col) out.push({ k: 'focus', el: name(el), fg: hex(over(col, pb)), bg: hex(pb), r: +ratio(over(col, pb), pb).toFixed(2), need: 3, how: how });
    else out.push({ k: 'focus', el: name(el), fg: '', bg: hex(pb), r: 0, need: 3, how: 'none' });
    el.blur();
  });
  return out;
};
