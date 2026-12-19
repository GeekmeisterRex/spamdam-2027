// Ask before submitting destructive forms (kept out of inline handlers so the CSP can forbid inline script).
document.addEventListener('submit', function (ev) {
  var msg = ev.target.getAttribute('data-confirm');
  if (msg && !window.confirm(msg)) {
    ev.preventDefault();
  }
});
