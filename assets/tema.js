// Tema claro/oscuro y detalles de desplazamiento. Se carga en <head> SIN defer para fijar el tema antes de pintar
// (sin parpadeo). Sin JS todo sigue igual: el tema sigue al sistema.
(function () {
  var raiz = document.documentElement, CLAVE = 'pagitos-tema';
  var guardado = null;
  try { guardado = localStorage.getItem(CLAVE); } catch (e) {}
  if (guardado === 'claro' || guardado === 'oscuro') raiz.setAttribute('data-tema', guardado);
  var sistemaOscuro = window.matchMedia ? matchMedia('(prefers-color-scheme: dark)') : null;
  function oscuro() {
    var t = raiz.getAttribute('data-tema');
    return t ? t === 'oscuro' : !!(sistemaOscuro && sistemaOscuro.matches);
  }
  var colorBarra = null;
  function pintarBarra() { // color de la barra del navegador en el celular
    var m = document.querySelector('meta[name="theme-color"]');
    if (!m) return;
    if (colorBarra === null) colorBarra = m.getAttribute('content');
    m.setAttribute('content', oscuro() ? '#07090f' : colorBarra);
  }
  var ICONOS = '<svg class="luna" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>'
    + '<svg class="sol" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>';

  document.addEventListener('DOMContentLoaded', function () {
    var cab = document.querySelector('body > header');
    var quieto = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;

    // Botón ☾/☀
    if (cab) {
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'tema-boton'; b.innerHTML = ICONOS;
      var etiquetar = function () {
        var o = oscuro();
        b.setAttribute('aria-label', o ? 'Cambiar a modo claro' : 'Cambiar a modo oscuro');
        b.title = o ? 'Modo claro' : 'Modo oscuro';
        b.setAttribute('aria-pressed', o ? 'true' : 'false');
      };
      b.addEventListener('click', function () {
        var nuevo = oscuro() ? 'claro' : 'oscuro';
        var cambiar = function () {
          raiz.setAttribute('data-tema', nuevo);
          try { localStorage.setItem(CLAVE, nuevo); } catch (e) {}
          etiquetar(); pintarBarra();
        };
        if (document.startViewTransition && !quieto) document.startViewTransition(cambiar); else cambiar();
      });
      etiquetar();
      var menuBoton = cab.querySelector('.menu-boton');
      if (menuBoton) cab.insertBefore(b, menuBoton); else cab.appendChild(b);
      if (sistemaOscuro && sistemaOscuro.addEventListener) sistemaOscuro.addEventListener('change', function () { etiquetar(); pintarBarra(); });
    }
    pintarBarra();

    // Onda al tocar botones, filtros y "Volver"
    if (!quieto) document.addEventListener('pointerdown', function (ev) {
      var el = ev.target.closest('button, a.boton, a.boton-sec, .chip, .migas a');
      if (!el || el.classList.contains('subir') || el.disabled) return;
      var r = el.getBoundingClientRect(), d = Math.max(r.width, r.height) * 2.2;
      var o = document.createElement('span');
      o.className = 'onda';
      o.style.width = o.style.height = d + 'px';
      o.style.left = (ev.clientX - r.left - d / 2) + 'px';
      o.style.top = (ev.clientY - r.top - d / 2) + 'px';
      el.classList.add('con-onda');
      el.appendChild(o);
      setTimeout(function () { o.remove(); }, 600);
    });

    // Encabezado compacto al bajar y botón "subir"
    var subir = document.createElement('button');
    subir.type = 'button'; subir.className = 'subir noimprimir'; subir.setAttribute('aria-label', 'Subir al inicio de la página');
    subir.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 19V5M5 12l7-7 7 7"/></svg>';
    subir.addEventListener('click', function () { window.scrollTo({ top: 0, behavior: quieto ? 'auto' : 'smooth' }); });
    document.body.appendChild(subir);
    var pendiente = false;
    var revisar = function () {
      pendiente = false;
      var y = window.scrollY || 0;
      if (cab) cab.classList.toggle('desplazado', y > 12);
      subir.classList.toggle('visible', y > 600);
    };
    window.addEventListener('scroll', function () { if (!pendiente) { pendiente = true; requestAnimationFrame(revisar); } }, { passive: true });
    revisar();

    // Aparecer al bajar: solo lo que está fuera de la vista al cargar
    if (!quieto && 'IntersectionObserver' in window) {
      var alto = window.innerHeight;
      var io = new IntersectionObserver(function (entradas) {
        entradas.forEach(function (en) {
          if (!en.isIntersecting) return;
          var el = en.target, retraso = +(el.getAttribute('data-retraso') || 0);
          setTimeout(function () { el.classList.add('visto'); }, retraso);
          io.unobserve(el);
        });
      }, { rootMargin: '0px 0px -40px 0px', threshold: 0.05 });
      window.addEventListener('beforeprint', function () { document.querySelectorAll('.revelar').forEach(function (el) { el.classList.add('visto'); }); });
      var grupo = 0, ultimoPadre = null;
      document.querySelectorAll('main section, main article, .recientes .item, .lista-cuenta li').forEach(function (el) {
        if (el.getBoundingClientRect().top < alto) return;
        if (el.closest('.revelar')) return; // su contenedor ya aparece
        grupo = el.parentNode === ultimoPadre ? Math.min(grupo + 1, 5) : 0; ultimoPadre = el.parentNode;
        el.setAttribute('data-retraso', String(grupo * 45));
        el.classList.add('revelar'); io.observe(el);
      });
    }
  });
})();
