// Interfaz: menú desplegable en celular y avisos que se pueden cerrar.
// Sin JS todo sigue visible: el menú se ve completo y los avisos se quedan.
(function () {
  // Botones "Volver" (data-atras): si la pagina anterior de esta pestaña fue de PagitOS, regresa a ella
  // como la flecha del navegador; si se abrio directo, sigue el enlace normal.
  var anterior = null;
  try { anterior = sessionStorage.getItem('pagitos-actual'); sessionStorage.setItem('pagitos-actual', location.href); } catch (e) {}
  document.addEventListener('click', function (ev) {
    var a = ev.target.closest('[data-atras]');
    if (!a || ev.ctrlKey || ev.metaKey || ev.shiftKey) return;
    if (anterior && anterior !== location.href && history.length > 1) { ev.preventDefault(); history.back(); }
  });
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

  // Menu "Mas" de cada deuda: uno abierto a la vez; se cierra al tocar fuera o con Escape
  var mas = document.querySelectorAll('[data-mas]');
  Array.prototype.forEach.call(mas, function (d) {
    d.addEventListener('toggle', function () {
      if (!d.open) return;
      Array.prototype.forEach.call(mas, function (o) { if (o !== d) o.open = false; });
      // Si no cabe abajo (barra inferior o fin de pantalla), abre hacia arriba
      var m = d.querySelector('.menu-mas'), barra = document.querySelector('.barra-inferior');
      var limite = window.innerHeight - (barra && barra.offsetParent !== null ? barra.offsetHeight + 24 : 12);
      d.classList.remove('arriba');
      if (m && m.getBoundingClientRect().bottom > limite) d.classList.add('arriba');
    });
  });
  document.addEventListener('click', function (ev) {
    Array.prototype.forEach.call(mas, function (d) { if (d.open && !d.contains(ev.target)) d.open = false; });
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Escape') return;
    Array.prototype.forEach.call(mas, function (d) { if (d.open) { d.open = false; d.querySelector('summary').focus(); } });
  });

  // Boton "Nueva" de la barra inferior: en el inicio lleva al formulario y pone el cursor en Cliente
  function irANueva() {
    var f = document.getElementById('nueva');
    if (location.hash !== '#nueva' || !f) return;
    f.scrollIntoView({ block: 'start' });
    var c = f.querySelector('input[name="cliente"]');
    if (c) c.focus({ preventScroll: true });
  }
  window.addEventListener('hashchange', irANueva);
  var nueva = document.querySelector('[data-nueva]');
  if (nueva && document.getElementById('nueva')) nueva.addEventListener('click', function (ev) {
    ev.preventDefault();
    if (location.hash !== '#nueva') history.replaceState(null, '', '#nueva');
    irANueva();
  });
  irANueva();

  Array.prototype.forEach.call(document.querySelectorAll('[data-cerrar-aviso]'), function (b) {
    b.hidden = false;
    b.addEventListener('click', function () {
      var aviso = b.closest('[data-aviso]');
      if (aviso) aviso.remove();
    });
  });

  // Recordatorios: marca con ✓ a quien ya se le envio hoy (se guarda solo en este dispositivo).
  var filas = document.querySelectorAll('[data-recordatorio]');
  if (filas.length) {
    var hoy = new Date(); var llave = 'pagitos-recordados-' + hoy.getFullYear() + '-' + (hoy.getMonth() + 1) + '-' + hoy.getDate();
    var enviados = [];
    try { enviados = JSON.parse(localStorage.getItem(llave) || '[]'); } catch (e) { enviados = []; }
    var contador = document.querySelector('[data-enviados]');
    function pintar() {
      var n = 0;
      Array.prototype.forEach.call(filas, function (f) {
        var si = enviados.indexOf(f.getAttribute('data-recordatorio')) !== -1;
        f.classList.toggle('enviado', si);
        var t = f.querySelector('[data-enviar] span');
        if (t) t.textContent = si ? 'Enviado ✓' : 'Enviar';
        if (si) n++;
      });
      if (contador) contador.textContent = n;
    }
    Array.prototype.forEach.call(filas, function (f) {
      var b = f.querySelector('[data-enviar]');
      if (b) b.addEventListener('click', function () {
        var k = f.getAttribute('data-recordatorio');
        if (enviados.indexOf(k) === -1) enviados.push(k);
        try { localStorage.setItem(llave, JSON.stringify(enviados)); } catch (e) {}
        pintar();
      });
    });
    pintar();
  }

  // App instalable: archivos basicos y pagina "Sin conexion" (solo https o localhost)
  if ('serviceWorker' in navigator && (location.protocol === 'https:' || location.hostname === 'localhost' || location.hostname === '127.0.0.1')) {
    window.addEventListener('load', function () { navigator.serviceWorker.register('sw.js').catch(function () {}); });
  }
})();
