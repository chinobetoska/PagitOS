// Seguimiento en vivo del cobro visible con index.php?estado=codigo (sin recargar la pagina).
// Ritmo segun el estado:
//   pendiente con QR vivo ........ cada 2.5 s (cuenta regresiva local cada segundo)
//   preparado / solo link activo . cada 10 s
//   vencido o cancelado .......... cada 30 s: si aun llega el pago (tardio) se muestra solo
//   pagado ....................... se detiene
// Si falla la red espera el doble cada vez (max 30 s). Se detiene al pausar, ocultar la pestaña o salir,
// y al volver (pestaña visible, foco, red de vuelta, historial) consulta de inmediato.
// Cada cambio de estado, saldo o pago tardio se anuncia con el evento 'pagitos:estado' (lo usa la bitacora).
(function () {
  var caja = document.querySelector('[data-vigilar]');
  if (!caja || !window.fetch) return;

  var url = 'index.php?estado=' + encodeURIComponent(caja.getAttribute('data-vigilar'));
  var faseInicial = caja.getAttribute('data-fase-inicial') || 'pendiente';
  var etiqueta = caja.querySelector('[data-estado-etiqueta]');
  var cuenta = caja.querySelector('[data-cuenta]');
  var resultado = caja.querySelector('[data-resultado]');
  var saldo = caja.querySelector('[data-saldo]');
  var barra = caja.querySelector('[data-seguimiento]');
  var texto = caja.querySelector('[data-seguimiento-texto]');
  var pausar = caja.querySelector('[data-pausar]');

  var RAPIDO = 2500, LENTO = 10000, TARDIO = 30000, MAXIMO = 30000;
  var timer = null, tick = null, ctrl = null;
  var terminado = false, pausado = false, fallos = 0;
  var ultimo = null;                       // ultima respuesta valida
  var pintado = faseInicial;               // estado que muestra la pantalla
  var fin = null, finEsQr = false, avisoCero = false;

  function el(tag, txt, attrs) {
    var n = document.createElement(tag);
    if (txt) n.textContent = txt;
    for (var k in attrs || {}) n.setAttribute(k, attrs[k]);
    return n;
  }
  function pesos(c) {
    return '$' + (c / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function reloj(s) {
    var h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60;
    var dos = function (n) { return (n < 10 ? '0' : '') + n; };
    return (h ? h + ':' + dos(m) : m) + ':' + dos(x);
  }
  function hora() { return new Date().toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit', second: '2-digit' }); }
  function avisar(t, modo) {
    if (texto) texto.textContent = t;
    if (barra) barra.setAttribute('data-modo', modo || 'vivo');
  }

  // ---- ciclo de consultas ----
  function detener() {
    if (timer) clearTimeout(timer);
    timer = null;
    if (ctrl) ctrl.abort();
    ctrl = null;
  }
  function programar(ms) {
    if (timer) clearTimeout(timer);
    timer = (terminado || pausado || document.hidden) ? null : setTimeout(consultar, ms);
  }
  function ritmo() {
    if (fallos) return Math.min(MAXIMO, RAPIDO * Math.pow(2, fallos));
    var e = ultimo ? ultimo.estado : faseInicial;
    if (e === 'expirado' || e === 'cancelado') return TARDIO;
    if (e === 'pendiente' && (!ultimo || ultimo.qr_vigente)) return RAPIDO;
    return LENTO;
  }
  // Consulta inmediata (al volver a la pestaña, recuperar la red, etc.)
  function refrescar() {
    if (terminado || pausado || document.hidden || ctrl) return;
    if (timer) clearTimeout(timer);
    timer = null;
    consultar();
  }
  function terminar(msg) {
    terminado = true;
    detener();
    pararReloj();
    if (cuenta) { cuenta.textContent = ''; cuenta.classList.remove('urgente'); }
    caja.classList.remove('por-vencer');
    avisar(msg || 'Seguimiento terminado', 'fin');
    if (pausar) pausar.hidden = true;
  }

  // ---- reloj local ----
  function pararReloj() { if (tick) clearInterval(tick); tick = null; }
  function pintarReloj() {
    if (!cuenta || fin === null) return;
    var s = Math.max(0, Math.round((fin - Date.now()) / 1000));
    cuenta.textContent = (finEsQr ? 'QR vence en ' : 'link vence en ') + reloj(s);
    var urgente = finEsQr && s <= 60;
    cuenta.classList.toggle('urgente', urgente);
    caja.classList.toggle('por-vencer', urgente); // solo visual: borde coral en el ultimo minuto
    if (s === 0 && !avisoCero) { avisoCero = true; refrescar(); } // al llegar a cero se confirma con el servidor
  }
  function ponerReloj(d) {
    var esQr = !!(d.qr_vigente && d.qr_segundos_restantes != null);
    var s = esQr ? d.qr_segundos_restantes : d.segundos_restantes;
    if (s == null) { // cobro sin vencimiento registrado
      fin = null; pararReloj();
      if (cuenta) { cuenta.textContent = 'sin vencimiento'; cuenta.classList.remove('urgente'); }
      return;
    }
    var nuevo = Date.now() + s * 1000;
    if (fin === null || esQr !== finEsQr || Math.abs(nuevo - fin) > 1500) { fin = nuevo; avisoCero = s === 0; } // corrige deriva
    finEsQr = esQr;
    pintarReloj();
    if (!tick) tick = setInterval(pintarReloj, 1000);
  }
  function quitarReloj() {
    fin = null; pararReloj();
    if (cuenta) { cuenta.textContent = ''; cuenta.classList.remove('urgente'); }
    caja.classList.remove('por-vencer');
  }

  // ---- pintado ----
  function mostrar(nodos) {
    if (!resultado) { location.reload(); return; } // esta vista no tiene panel dinamico: el servidor la pinta
    resultado.textContent = '';
    nodos.forEach(function (n) { resultado.appendChild(n); });
    resultado.hidden = false;
  }
  function fase(estado) {
    var pasos = caja.querySelector('[data-pasos]');
    if (!pasos) return;
    pasos.setAttribute('data-fase', estado);
    var f = pasos.querySelector('[data-paso-final]');
    if (f) f.textContent = estado === 'expirado' ? 'Vencido' : estado === 'cancelado' ? 'Cancelado' : 'Pagado';
  }
  function resaltar(estado) {
    caja.className = caja.className.replace(/\bestado-\S+/g, '').trim();
    caja.classList.add('estado-' + estado, 'cambio');
  }
  function etiquetar(d) {
    if (!etiqueta) return;
    var tarde = d.estado === 'pagado' && d.pago_tardio;
    etiqueta.textContent = d.etiqueta + (tarde ? ' · tardío' : '');
    etiqueta.className = 'estado ' + d.clase + (tarde ? ' tardio' : '');
  }
  function panelPagado(d) {
    document.title = '✓ Pagado · PagitOS';
    var panel = el('div', null, { 'class': 'exito' });
    panel.appendChild(el('p', '✓', { 'class': 'check', 'aria-hidden': 'true' }));
    var p = el('p');
    p.appendChild(el('b', 'Pago registrado'));
    if (d.pago_tardio) { p.appendChild(document.createTextNode(' ')); p.appendChild(el('small', '(pago tardío: llegó después del vencimiento y se abonó igual)', { 'class': 'tardio' })); }
    p.appendChild(el('br'));
    p.appendChild(el('b', d.saldo_centavos > 0 ? 'Saldo restante: ' + pesos(d.saldo_centavos) : 'Deuda liquidada'));
    panel.appendChild(p);
    if (d.whatsapp_url) panel.appendChild(el('a', 'Enviar comprobante por WhatsApp', { 'class': 'boton wa', href: d.whatsapp_url, target: '_blank', rel: 'noopener' }));
    if (d.recibo_url) {
      panel.appendChild(el('a', 'Ver comprobante', { 'class': 'boton ver', href: d.recibo_url, target: '_blank', rel: 'noopener' }));
      panel.appendChild(el('button', 'Copiar link del comprobante', { type: 'button', 'class': 'sec', 'data-copiar': d.recibo_url }));
    }
    return panel;
  }
  function panelCerrado(d) {
    document.title = (d.estado === 'cancelado' ? 'Cobro cancelado' : 'Cobro vencido') + ' · PagitOS';
    var msg = d.estado === 'cancelado'
      ? 'Este cobro fue cancelado. Si el cliente aún paga, se abonará igual.'
      : 'Este cobro venció sin pago y su monto volvió al saldo de la deuda. Si el cliente aún paga, se abonará igual.';
    var nodos = [el('p', msg, { 'class': 'aviso' })];
    var t = document.getElementById('reintentar');
    if (t && t.content) nodos.push(document.importNode(t.content, true));
    else nodos.push(el('a', 'Volver para preparar otro cobro', { 'class': 'boton ver', href: 'index.php' }));
    return nodos;
  }

  function pintar(d) {
    var antes = ultimo;
    ultimo = d;
    var cambio = antes
      ? antes.estado !== d.estado || antes.saldo_centavos !== d.saldo_centavos || antes.pago_tardio !== d.pago_tardio
      : d.estado !== faseInicial;
    if (cambio) document.dispatchEvent(new CustomEvent('pagitos:estado', { detail: { estado: d.estado } }));

    // Preparado que cambio (confirmado desde otra pestaña o el asistente, o cancelado): el QR lo dibuja el servidor.
    if (faseInicial === 'preparado' && d.estado !== 'preparado') { terminar('Actualizando…'); location.reload(); return; }

    etiquetar(d);
    if (saldo && d.saldo_centavos != null) saldo.textContent = pesos(d.saldo_centavos);
    fase(d.estado);

    if (d.estado === 'preparado') { avisar('Falta que confirmes el cobro · actualizado ' + hora()); return; }

    if (d.estado === 'pendiente') {
      ponerReloj(d);
      avisar((d.qr_vigente ? 'En vivo' : 'QR vencido, link activo') + ' · actualizado ' + hora());
      var qr = caja.querySelector('[data-qr-bloque]');
      if (qr && !d.qr_vigente && !qr.hasAttribute('data-vencido')) {
        qr.setAttribute('data-vencido', '');
        qr.textContent = '';
        qr.appendChild(el('p', 'El QR venció. Si el link sigue activo, compártelo; si no, cancela y prepara otro cobro.', { 'class': 'aviso' }));
      }
      pintado = 'pendiente';
      return;
    }

    quitarReloj();
    if (pintado !== d.estado) {
      document.querySelectorAll('[data-solo-pendiente]').forEach(function (n) { n.hidden = true; });
      resaltar(d.estado);
      pintado = d.estado;
      mostrar(d.estado === 'pagado' ? [panelPagado(d)] : panelCerrado(d));
    }
    if (d.estado === 'pagado') { terminar('Pago registrado · seguimiento terminado'); return; }
    // vencido o cancelado: se sigue vigilando despacio por si llega un pago tardio
    avisar('Vigilando si llega un pago tardío · actualizado ' + hora(), 'lento');
  }

  function consultar() {
    timer = null;
    if (ctrl || terminado || pausado) return; // la consulta anterior sigue en curso
    var mio = ctrl = window.AbortController ? new AbortController() : { abort: function () {}, signal: undefined };
    var limite = setTimeout(function () { mio.abort(); }, 8000);
    fetch(url, { signal: mio.signal, credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
      .then(function (r) {
        return r.json().then(function (d) { return { status: r.status, d: d }; }, function () { return { status: r.status, d: null }; });
      })
      .then(function (x) {
        if (ctrl !== mio) return; // consulta cancelada (pausa, pestaña oculta)
        if (x.d && x.d.ok) { fallos = 0; pintar(x.d); return; }
        if (x.status === 401 || x.status === 404) { // sesion vencida o cobro inexistente: no tiene caso seguir
          terminar((x.d && x.d.error) || 'No se pudo consultar el cobro');
          var a = el('a', 'Recargar', { href: location.href });
          if (resultado) { var p = el('p'); p.appendChild(a); mostrar([el('p', (x.d && x.d.error) || 'No se pudo consultar el cobro', { 'class': 'aviso' }), p]); }
          return;
        }
        fallos++;
      })
      .catch(function () { if (ctrl === mio) fallos++; }) // red caida o timeout (una cancelacion propia no cuenta)
      .then(function () {
        clearTimeout(limite);
        if (ctrl !== mio) return; // detener() ya limpio; quien reanude programara
        ctrl = null;
        if (fallos && !terminado) avisar('Sin conexión · reintento en ' + Math.round(ritmo() / 1000) + ' s', 'error');
        programar(ritmo());
      });
  }

  if (pausar) pausar.addEventListener('click', function () {
    pausado = !pausado;
    pausar.setAttribute('aria-pressed', pausado ? 'true' : 'false');
    pausar.textContent = pausado ? 'Seguir' : 'Pausar';
    if (pausado) {
      detener(); // se dejan de consultar cambios; el reloj local sigue corriendo porque el QR vence igual
      avisar('Seguimiento en pausa · el contador sigue corriendo', 'pausa');
    } else {
      fallos = 0;
      avisar('Reanudando…');
      refrescar();
    }
  });

  // Ahorro: nada corre con la pestaña oculta. Al volver se consulta de inmediato.
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { detener(); pararReloj(); }
    else { if (fin !== null && !terminado) { pintarReloj(); tick = tick || setInterval(pintarReloj, 1000); } refrescar(); }
  });
  window.addEventListener('focus', refrescar);
  window.addEventListener('online', function () { fallos = 0; refrescar(); });
  window.addEventListener('pagehide', function () { detener(); pararReloj(); });
  window.addEventListener('pageshow', function (ev) { if (ev.persisted) refrescar(); });
  refrescar();
})();
