// Interfaz: menú desplegable en celular y avisos que se pueden cerrar.
// Sin JS todo sigue visible: el menú se ve completo y los avisos se quedan.
(function () {
  var boton = document.querySelector('[data-menu-boton]');
  var menu = document.getElementById('menu');
  var encabezado = boton && boton.closest('header');
  if (boton && menu && encabezado) {
    boton.hidden = false;
    encabezado.classList.add('con-menu');
    function abrir(si) {
      menu.classList.toggle('abierto', si);
      boton.setAttribute('aria-expanded', si ? 'true' : 'false');
    }
    boton.addEventListener('click', function (ev) {
      ev.stopPropagation();
      abrir(!menu.classList.contains('abierto'));
    });
    document.addEventListener('click', function (ev) {
      if (menu.classList.contains('abierto') && !menu.contains(ev.target)) abrir(false);
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && menu.classList.contains('abierto')) { abrir(false); boton.focus(); }
    });
  }

  Array.prototype.forEach.call(document.querySelectorAll('[data-cerrar-aviso]'), function (b) {
    b.hidden = false;
    b.addEventListener('click', function () {
      var aviso = b.closest('[data-aviso]');
      if (aviso) aviso.remove();
    });
  });
})();
