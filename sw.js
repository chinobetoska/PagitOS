// PagitOS sin internet. Solo guarda archivos publicos (estilos, scripts, fuente, iconos) y una pagina "Sin conexion".
// Nunca guarda paginas con datos del negocio: index.php, recibos y el MCP siempre van a la red.
var VERSION = 'pagitos-v4';
var BASICOS = ['offline.html', 'assets/estilo.css', 'assets/tablero.css', 'assets/interfaz.js', 'assets/tema.js', 'assets/fuentes/inter.woff2', 'assets/fuentes/caveat.woff2',
  'assets/favicon.svg', 'assets/mascota.svg', 'assets/icono-192.png', 'assets/icono-512.png'];

self.addEventListener('install', function (ev) {
  ev.waitUntil(caches.open(VERSION).then(function (c) { return c.addAll(BASICOS); }).then(function () { return self.skipWaiting(); }));
});
self.addEventListener('activate', function (ev) {
  ev.waitUntil(caches.keys().then(function (ks) {
    return Promise.all(ks.filter(function (k) { return k !== VERSION; }).map(function (k) { return caches.delete(k); }));
  }).then(function () { return self.clients.claim(); }));
});
self.addEventListener('fetch', function (ev) {
  var r = ev.request;
  if (r.method !== 'GET') return;
  var u = new URL(r.url);
  if (u.origin !== self.location.origin) return;
  // Paginas: siempre de la red; sin red, la pagina "Sin conexion"
  if (r.mode === 'navigate') {
    ev.respondWith(fetch(r).catch(function () { return caches.match('offline.html'); }));
    return;
  }
  // Archivos publicos: primero la red (siempre la version nueva), sin red lo guardado
  if (u.pathname.indexOf('/assets/') !== -1) {
    var llave = u.origin + u.pathname; // sin ?v=: una copia por archivo
    ev.respondWith(fetch(r).then(function (res) {
      if (res.ok) { var copia = res.clone(); caches.open(VERSION).then(function (c) { c.put(llave, copia); }); }
      return res;
    }).catch(function () { return caches.match(llave).then(function (m) { return m || caches.match(r, { ignoreSearch: true }); }); }));
  }
});
