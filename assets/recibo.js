// Boton "Guardar o imprimir" del comprobante (en el celular permite guardarlo como PDF)
document.addEventListener('click', function (ev) {
  if (ev.target.closest('[data-imprimir]')) window.print();
});
