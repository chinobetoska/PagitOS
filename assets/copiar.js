// Boton "Copiar link": copia el valor de data-copiar
document.addEventListener('click', function (ev) {
  var b = ev.target.closest('[data-copiar]');
  if (!b) return;
  var t = b.getAttribute('data-copiar'), ok = function () {
    var antes = b.textContent; b.textContent = 'Copiado ✓'; setTimeout(function () { b.textContent = antes; }, 2000);
  };
  if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(t).then(ok, function () { window.prompt('Copia el link:', t); }); return; }
  var a = document.createElement('textarea'); a.value = t; document.body.appendChild(a); a.select();
  try { document.execCommand('copy'); ok(); } catch (e) { window.prompt('Copia el link:', t); }
  document.body.removeChild(a);
});
