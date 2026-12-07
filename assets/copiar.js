// Boton "Copiar": copia el valor de data-copiar (data-copiar-que nombra lo copiado en el respaldo manual)
document.addEventListener('click', function (ev) {
  var b = ev.target.closest('[data-copiar]');
  if (!b) return;
  var t = b.getAttribute('data-copiar'), que = 'Copia ' + (b.getAttribute('data-copiar-que') || 'el link') + ':', ok = function () {
    if (b.hasAttribute('data-copiando')) return;
    var antes = b.textContent; b.setAttribute('data-copiando', ''); b.textContent = 'Copiado ✓';
    setTimeout(function () { b.textContent = antes; b.removeAttribute('data-copiando'); }, 2000);
  };
  if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(t).then(ok, function () { window.prompt(que, t); }); return; }
  var a = document.createElement('textarea'); a.value = t; document.body.appendChild(a); a.select();
  try { document.execCommand('copy'); ok(); } catch (e) { window.prompt(que, t); }
  document.body.removeChild(a);
});
