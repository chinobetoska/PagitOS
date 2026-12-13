// Panel al día: refresca en silencio el resumen (cifras, gráfica, quién debe más) y los cobros recientes cada 30 s,
// sin recargar la página. Solo en la pantalla principal ([data-panel]) y con la pestaña a la vista. Solo lee: pide la
// misma página con GET y copia lo que cambió. No cambia el aspecto. La lista por cobrar no se toca (puede haber algo escrito).
// El servidor no cuenta el refresco como actividad (X-Pagitos-Refresco): la sesión se cierra igual por inactividad.
// Sin JS el panel se ve igual, solo sin refresco.
(function () {
  var panel = document.querySelector('[data-panel]');
  if (!panel || !window.fetch || !window.DOMParser) return;
  var CADA = 30000;
  var ultimo = Date.now(), cargando = false, temporizador = null;
  var huella = { tablero: panel.innerHTML, recientes: html('.recientes') };

  function html(sel, doc) { var n = (doc || document).querySelector(sel); return n ? n.innerHTML : ''; }
  function aplicar(doc) {
    var nuevo = doc.querySelector('[data-panel]');
    if (!nuevo) { location.reload(); return; } // se cerró la sesión: que se vea la pantalla de entrar
    // Tablero: solo si cambió y nadie está dentro de él con el teclado
    if (nuevo.innerHTML !== huella.tablero && !panel.contains(document.activeElement)) {
      huella.tablero = nuevo.innerHTML;
      panel.innerHTML = nuevo.innerHTML;
    }
    // Cobros recientes: son solo enlaces, se reemplazan tal cual
    var rNuevo = html('.recientes', doc);
    if (rNuevo !== huella.recientes) {
      var actual = document.querySelector('.recientes'), traidos = doc.querySelector('.recientes');
      if (actual && traidos) actual.innerHTML = traidos.innerHTML;
      else if (!actual && traidos) { var nueva = document.querySelector('section.nueva'); if (nueva) nueva.after(document.importNode(traidos, true)); }
      else if (actual && !traidos) actual.remove();
      huella.recientes = rNuevo;
    }
  }

  function refrescar() {
    if (cargando || document.visibilityState === 'hidden') return;
    cargando = true;
    fetch(location.pathname + location.search, { credentials: 'same-origin', cache: 'no-store', headers: { 'X-Pagitos-Refresco': '1' } })
      .then(function (r) { if (!r.ok) throw new Error('http ' + r.status); return r.text(); })
      .then(function (t) {
        aplicar(new DOMParser().parseFromString(t, 'text/html'));
        ultimo = Date.now();
      })
      .catch(function () {})
      .then(function () { cargando = false; });
  }
  function programar() {
    clearInterval(temporizador);
    temporizador = setInterval(refrescar, CADA);
  }
  programar();
  // Al volver a la pestaña o a la app: refresca de una vez si ya pasó el tiempo
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') {
      if (Date.now() - ultimo >= CADA) refrescar();
      programar();
    } else clearInterval(temporizador);
  });
  window.addEventListener('online', refrescar);
})();
