// Cobranza: filtro instantaneo mientras se escribe (sin JS funciona igual con el formulario GET)
// y "← Volver" desde un cobro regresa a la lista con la misma busqueda y filtro (sessionStorage).
(function () {
  var LLAVE = 'pagitos:lista';
  function guardado() {
    try { return sessionStorage.getItem(LLAVE) || ''; } catch (e) { return ''; }
  }
  // Solo se conservan q y f, nada mas de la URL
  function limpio(search) {
    if (!window.URLSearchParams) return '';
    var p = new URLSearchParams(search), s = new URLSearchParams();
    if (p.get('f')) s.set('f', p.get('f').slice(0, 20));
    if (p.get('q')) s.set('q', p.get('q').slice(0, 100));
    var t = s.toString();
    return t ? '?' + t : '';
  }

  // Vista de un cobro: el enlace de volver recupera la lista filtrada
  var volver = document.querySelector('[data-volver]');
  if (volver) { var g = limpio(guardado()); if (g) volver.setAttribute('href', 'index.php' + g); }

  var lista = document.querySelector('[data-cobranza]');
  if (!lista) return;
  try { sessionStorage.setItem(LLAVE, limpio(location.search)); } catch (e) {}

  var campo = lista.querySelector('[data-buscar]');
  var vacio = lista.querySelector('[data-sin-resultados]');
  var total = lista.querySelector('[data-total-n]');
  var filas = Array.prototype.slice.call(lista.querySelectorAll('article[data-texto]'));
  if (!campo || !filas.length) return;

  function normal(t) {
    t = String(t || '').toLowerCase();
    return t.normalize ? t.normalize('NFD').replace(/[̀-ͯ]/g, '') : t;
  }
  filas.forEach(function (a) { a._texto = normal(a.getAttribute('data-texto')); });

  function filtrar() {
    var q = normal(campo.value).trim(), n = 0;
    filas.forEach(function (a) {
      var ve = !q || a._texto.indexOf(q) !== -1;
      a.hidden = !ve;
      if (ve) n++;
    });
    if (vacio) vacio.hidden = n > 0;
    if (total) total.textContent = n;
  }
  campo.addEventListener('input', filtrar);
})();
