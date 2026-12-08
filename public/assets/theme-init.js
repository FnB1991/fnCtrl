(function () {
  try {
    var t = localStorage.getItem('fnctrl-theme') || 'auto';
    var d = t === 'dark' || (t === 'auto' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    if (d) document.documentElement.setAttribute('data-theme', 'dark');
  } catch (e) {}
})();
