// Historial (bitacora) del cobro visible: se pide a index.php?bitacora=codigo al abrir <details data-bitacora>.
// Solo usa textContent. Del detalle se muestran unicamente llaves de una lista blanca: nunca ids de
// transaccion, referencias, links ni mensajes de error (aunque el servidor ya los sanea).
// Con el evento 'pagitos:estado' (cambio de estado del cobro): si esta abierto recarga ya; si esta cerrado,
// la siguiente vez que se abra vuelve a pedirla.
(function () {
  var caja = document.querySelector('[data-bitacora]');
  if (!caja || !window.fetch) return;
  var lista = caja.querySelector('[data-bitacora-lista]');
  var url = 'index.php?bitacora=' + encodeURIComponent(caja.getAttribute('data-bitacora'));
  var vieja = true, cargando = false, otraVez = false;

  var NOMBRES = {
    deuda_registrada: 'Deuda registrada', deuda_editada: 'Deuda editada', deuda_borrada: 'Deuda borrada',
    cobro_preparado: 'Cobro preparado', cobro_confirmado: 'Cobro confirmado (simulado)',
    reserva_creada: 'Saldo apartado (reserva)', qr_creado: 'QR CoDi generado', qr_fallido: 'No se pudo generar el QR',
    link_creado: 'Link de pago generado', link_fallido: 'No se pudo generar el link',
    pago_recibido: 'Pago recibido', pago_tardio: 'Pago tardío recibido', pago_simulado: 'Pago simulado', pago_efectivo: 'Pago en efectivo',
    webhook_duplicado: 'Webhook duplicado (no se abonó otra vez)', webhook_rechazado: 'Webhook rechazado',
    webhook_sin_cobro: 'Webhook sin cobro asociado',
    cobro_expirado: 'Cobro vencido (reserva liberada)', cobro_cancelado: 'Cobro cancelado'
  };
  var TONO = {
    pago_recibido: 'bien', pago_simulado: 'bien', pago_efectivo: 'bien', pago_tardio: 'alerta', webhook_duplicado: 'alerta',
    cobro_expirado: 'mal', cobro_cancelado: 'mal', webhook_rechazado: 'mal', qr_fallido: 'mal', link_fallido: 'mal', deuda_borrada: 'mal'
  };
  var CANAL = { qr: 'QR CoDi', link: 'link de pago' };

  function el(tag, txt, cls) {
    var n = document.createElement(tag);
    if (txt) n.textContent = txt;
    if (cls) n.className = cls;
    return n;
  }
  function pesos(c) {
    return '$' + (c / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function hora(iso) {
    var f = new Date(iso);
    return isNaN(f) ? '' : f.toLocaleString('es-MX', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', second: '2-digit' });
  }
  function entero(v) { return typeof v === 'number' && isFinite(v); }
  // Lista blanca de lo que se muestra del detalle
  function detalle(d) {
    var p = [];
    if (!d || typeof d !== 'object') return p;
    if (CANAL[d.canal]) p.push('por ' + CANAL[d.canal]);
    if (d.tardio === true) p.push('tardío');
    if (entero(d.saldo_antes)) p.push('saldo antes ' + pesos(d.saldo_antes));
    if (entero(d.abonado)) p.push('abonado ' + pesos(d.abonado));
    if (entero(d.excedente) && d.excedente > 0) p.push('excedente sin abonar ' + pesos(d.excedente));
    if (typeof d.motivo === 'string' && d.motivo) p.push('motivo: ' + d.motivo.slice(0, 40));
    if (entero(d.http)) p.push('HTTP ' + d.http);
    if (d.simulado === true) p.push('simulado');
    return p;
  }

  function pintar(x) {
    lista.textContent = '';
    var c = x.cobro || {};
    var res = el('p', null, 'resumen-bitacora');
    res.appendChild(el('b', 'Estado actual: ' + (c.estado || '?') + (c.pago_tardio ? ' · pago tardío' : '')));
    res.appendChild(document.createTextNode(' · cobro ' + pesos(c.monto_centavos || 0) + ' · saldo de la deuda ' + pesos(c.saldo_centavos || 0)));
    lista.appendChild(res);

    // Eventos del cobro + eventos de la deuda sin cobro (registro/borrado), en orden
    var vistos = {}, todos = [];
    (x.eventos_cobro || []).concat((x.eventos_deuda || []).filter(function (e) { return e.cobro_id === null; }))
      .forEach(function (e) { if (!vistos[e.id]) { vistos[e.id] = 1; todos.push(e); } });
    todos.sort(function (a, b) { return a.id - b.id; });
    if (!todos.length) { lista.appendChild(el('p', 'Sin eventos registrados todavía.', 'vacio')); return; }

    var ol = el('ol', null, 'linea-tiempo');
    todos.forEach(function (e) {
      var li = el('li', null, TONO[e.evento] || '');
      var cab = el('p');
      cab.appendChild(el('b', NOMBRES[e.evento] || e.evento));
      cab.appendChild(el('time', hora(e.momento)));
      li.appendChild(cab);
      var linea = [];
      if (e.estado_de || e.estado_a) linea.push((e.estado_de || '—') + ' → ' + (e.estado_a || '—'));
      if (entero(e.monto_centavos)) linea.push(pesos(e.monto_centavos));
      linea = linea.concat(detalle(e.detalle));
      if (linea.length) li.appendChild(el('small', linea.join(' · ')));
      ol.appendChild(li);
    });
    lista.appendChild(ol);
  }

  function cargar() {
    if (cargando) { otraVez = true; return; }
    cargando = true; otraVez = false;
    if (!lista.firstChild || vieja) lista.setAttribute('aria-busy', 'true');
    fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (x) {
        if (!x || !x.ok) throw new Error((x && x.error) || 'No se pudo leer el historial');
        vieja = false;
        pintar(x);
      })
      .catch(function (err) {
        lista.textContent = '';
        lista.appendChild(el('p', (err && err.message) || 'No se pudo leer el historial', 'aviso'));
        vieja = true; // se reintenta al volver a abrir
      })
      .then(function () {
        cargando = false;
        lista.removeAttribute('aria-busy');
        if (otraVez && caja.open) cargar();
      });
  }

  caja.addEventListener('toggle', function () { if (caja.open && vieja && !cargando) cargar(); });
  document.addEventListener('pagitos:estado', function () {
    vieja = true;
    if (caja.open) cargar();
  });
  if (caja.open) cargar(); // abierto de inicio (por ejemplo, despues de un caso borde)
})();
