<?php
// TERMINOS DEL SERVICIO: pagina publica, sin login.
require __DIR__ . '/app/legal.php';
paginaLegal('Términos del servicio', 'Condiciones para usar PagitOS, el sistema de cobros CoDi del equipo Ajolodevs.', 'privacidad.php', 'Política de privacidad', function () { ?>
<p>Al crear una cuenta o usar PagitOS aceptas estas condiciones. PagitOS lo desarrolla el equipo Ajolodevs.</p>

<h2>Qué es PagitOS</h2>
<p>Es una herramienta para que un negocio anote lo que le deben sus clientes y genere cobros con CoDi (QR o link de pago). Los pagos los procesa <b>pey</b>; PagitOS no es un banco ni una institución financiera y no custodia tu dinero.</p>

<h2>Tu cuenta</h2>
<ul>
  <li>Debes dar datos verdaderos y cuidar tu clave o tu cuenta de Google. Lo que se haga desde tu cuenta cuenta como hecho por ti.</li>
  <li>Eres responsable de los datos de tus clientes que registres y de tener derecho a usarlos.</li>
  <li>Puedes dejar de usar PagitOS y pedir que borremos tu cuenta cuando quieras.</li>
</ul>

<h2>Modo de prueba y cobros reales</h2>
<p>Los negocios nuevos empiezan en <b>modo de prueba</b>: no se mueve dinero real. Los cobros reales se activan cuando conectas tu propia cuenta de pey. Solo debes cobrar a favor de tu propio negocio.</p>

<h2>Uso permitido</h2>
<p>No uses PagitOS para fraude, para cobrar a favor de terceros sin su autorización, para actividades ilegales ni para intentar dañar, saturar o entrar sin permiso al servicio o a las cuentas de otros.</p>

<h2>Disponibilidad y responsabilidad</h2>
<p>PagitOS se ofrece “tal cual”, sin garantía de que esté siempre disponible o libre de errores. Revisa tus cobros y comprobantes. En la medida que permita la ley, no somos responsables por pérdidas derivadas del uso del servicio, de fallas de pey, de tu banco o de tu conexión.</p>

<h2>Privacidad</h2>
<p>El uso de tus datos se explica en la <a href="privacidad.php">política de privacidad</a>.</p>

<h2>Cambios y terminación</h2>
<p>Podemos actualizar estos términos o suspender cuentas que incumplan. Si cambian, actualizaremos la fecha de arriba; seguir usando PagitOS después significa que los aceptas. Estos términos se rigen por las leyes de México.</p>
<?php });
