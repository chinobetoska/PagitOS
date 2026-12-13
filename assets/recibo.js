// Boton "Guardar o imprimir" del comprobante (en el celular permite guardarlo como PDF)
document.addEventListener('click', function (ev) {
  if (ev.target.closest('[data-imprimir]')) window.print();
});

// Boton "Volver": solo aparece si se llego desde otra pagina (por ejemplo, el estado de cuenta)
(function () {
  var p = document.querySelector('[data-solo-con-historial]');
  var anterior = null;
  try { anterior = sessionStorage.getItem('pagitos-actual'); } catch (e) {}
  if (p && anterior && anterior !== location.href && history.length > 1) p.hidden = false;
  document.addEventListener('click', function (ev) {
    if (ev.target.closest('[data-atras]')) { ev.preventDefault(); history.back(); }
  });
})();
