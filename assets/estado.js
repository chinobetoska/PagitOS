// Polling ligero del QR activo: mientras el cobro visible esta 'pendiente' consulta index.php?estado=codigo
// cada 2.5 s. Se detiene al pagarse, vencer o cancelarse, y al ocultar o salir de la pagina.
(function () {
  var caja = document.querySelector('[data-vigilar]');
  if (!caja || !window.fetch || !window.AbortController) return;

  var url = 'index.php?estado=' + encodeURIComponent(caja.getAttribute('data-vigilar'));
  var etiqueta = caja.querySelector('[data-estado-etiqueta]');
  var cuenta = caja.querySelector('[data-cuenta]');
  var resultado = caja.querySelector('[data-resultado]');
  var timer = null, ctrl = null, terminado = false;

  function detener() {
    if (timer) clearInterval(timer);
    timer = null;
    if (ctrl) ctrl.abort();
    ctrl = null;
  }
  function iniciar() {
    if (terminado || timer || document.hidden) return;
    consultar();
    timer = setInterval(consultar, 2500);
  }
  function terminar() { terminado = true; detener(); if (cuenta) cuenta.textContent = ''; }

  function pesos(c) {
    return '$' + (c / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function reloj(s) {
    var h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60;
    var dos = function (n) { return (n < 10 ? '0' : '') + n; };
    return (h ? h + ':' + dos(m) : m) + ':' + dos(x);
  }
  function el(tag, texto, attrs) {
    var n = document.createElement(tag);
    if (texto) n.textContent = texto;
    for (var k in attrs || {}) n.setAttribute(k, attrs[k]);
    return n;
  }
  function ocultarPendiente() {
    document.querySelectorAll('[data-solo-pendiente]').forEach(function (n) { n.hidden = true; });
  }
  function mostrar(nodos) {
    resultado.textContent = '';
    nodos.forEach(function (n) { resultado.appendChild(n); });
    resultado.hidden = false;
  }

  function pintar(d) {
    etiqueta.textContent = d.etiqueta;
    etiqueta.className = 'estado ' + d.clase;

    if (d.estado === 'pendiente') {
      if (cuenta) cuenta.textContent = d.segundos_restantes != null ? 'vence en ' + reloj(d.segundos_restantes) : '';
      var qr = caja.querySelector('[data-qr-bloque]');
      if (qr && !d.qr_vigente && !qr.hasAttribute('data-vencido')) {
        qr.setAttribute('data-vencido', '');
        qr.textContent = '';
        qr.appendChild(el('p', 'El QR venció. Si el link sigue activo, compártelo; si no, cancela y prepara otro cobro.', { 'class': 'aviso' }));
      }
      return;
    }

    terminar();
    ocultarPendiente();
    if (d.estado === 'pagado') {
      var p = el('p', '✅ Pago registrado' + (d.pago_tardio ? ' (llegó después del vencimiento). ' : '. '));
      p.appendChild(el('b', d.saldo_centavos > 0 ? 'Saldo restante: ' + pesos(d.saldo_centavos) : 'Deuda liquidada'));
      var nodos = [p];
      if (d.whatsapp_url) nodos.push(el('p').appendChild(el('a', 'Enviar comprobante por WhatsApp', { 'class': 'boton', href: d.whatsapp_url, target: '_blank', rel: 'noopener' })).parentNode);
      if (d.recibo_url) {
        nodos.push(el('button', 'Copiar link del comprobante', { type: 'button', 'class': 'sec', 'data-copiar': d.recibo_url }));
        nodos.push(el('p').appendChild(el('a', 'Ver comprobante', { href: d.recibo_url, target: '_blank', rel: 'noopener' })).parentNode);
      }
      mostrar(nodos);
      return;
    }

    // expirado o cancelado: el saldo apartado ya se libero, se ofrece preparar otro cobro
    var msg = d.estado === 'cancelado'
      ? 'Este cobro fue cancelado. Si el cliente aún paga, se abonará igual.'
      : 'Este cobro venció sin pago y su monto volvió al saldo de la deuda.';
    var nodos2 = [el('p', msg, { 'class': 'aviso' })];
    var t = document.getElementById('reintentar');
    if (t && t.content) nodos2.push(document.importNode(t.content, true));
    else nodos2.push(el('p').appendChild(el('a', 'Volver para preparar otro cobro', { href: 'index.php' })).parentNode);
    mostrar(nodos2);
  }

  function consultar() {
    if (ctrl || terminado) return; // la consulta anterior sigue en curso
    var mio = ctrl = new AbortController();
    var limite = setTimeout(function () { mio.abort(); }, 8000);
    fetch(url, { signal: mio.signal, credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
      .then(function (r) {
        return r.json().then(function (d) { return { status: r.status, d: d }; });
      })
      .then(function (x) {
        if (x.d && x.d.ok) { pintar(x.d); return; }
        if (x.status === 401 || x.status === 404) { // sesion vencida o cobro inexistente: no tiene caso seguir
          terminar();
          mostrar([el('p', (x.d && x.d.error) || 'No se pudo consultar el cobro', { 'class': 'aviso' }),
            el('p').appendChild(el('a', 'Recargar', { href: location.href })).parentNode]);
        }
      })
      .catch(function () {}) // red caida o abortada: se reintenta en el siguiente ciclo
      .then(function () {
        clearTimeout(limite);
        if (ctrl === mio) ctrl = null;
      });
  }

  // Limpiar siempre: pestaña oculta, salir de la pagina o volver desde el historial
  document.addEventListener('visibilitychange', function () { document.hidden ? detener() : iniciar(); });
  window.addEventListener('pagehide', detener);
  window.addEventListener('pageshow', function (ev) { if (ev.persisted) iniciar(); });
  iniciar();
})();
