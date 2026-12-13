<?php
// POLITICA DE PRIVACIDAD: pagina publica, sin login.
require __DIR__ . '/app/legal.php';
paginaLegal('Política de privacidad', 'Qué datos guarda PagitOS, para qué los usa y cómo pedir que los borremos.', 'terminos.php', 'Términos del servicio', function () { ?>
<p>PagitOS es un sistema para anotar lo que te deben y cobrarlo con CoDi. Lo desarrolla el equipo Ajolodevs. Esta política explica, sin rodeos, qué datos guardamos y para qué.</p>

<h2>Qué datos guardamos</h2>
<ul>
  <li><b>Tu cuenta:</b> nombre del negocio, correo y, si lo pusiste, una clave. La clave se guarda cifrada (no podemos leerla).</li>
  <li><b>Tu cobranza:</b> los clientes, deudas, cobros, pagos y comprobantes que tú registras. Cada negocio ve solo lo suyo.</li>
  <li><b>Bitácora técnica:</b> registro de lo que pasó en cada cobro (por ejemplo, cuándo se pagó) para poder auditarlo.</li>
</ul>

<h2>Si entras con Google</h2>
<p>PagitOS solo pide los permisos <code>openid</code>, <code>email</code> y <code>profile</code>. De tu cuenta de Google usamos únicamente tu <b>correo</b>, tu <b>nombre</b> y tu <b>identificador de Google</b>, para reconocer tu cuenta y no pedirte una clave. No leemos tu Gmail, tus contactos, tu Drive ni ningún otro dato de Google.</p>

<h2>Pagos</h2>
<p>Los cobros CoDi los procesa <b>pey</b> (api.pey.mx). Para generar un cobro le enviamos el monto y una referencia del cobro. PagitOS no guarda números de tarjeta ni claves bancarias de nadie. El tratamiento de datos dentro de pey se rige por sus propios avisos.</p>

<h2>Con quién compartimos datos</h2>
<p>No vendemos ni rentamos tus datos, ni los usamos para publicidad. Solo intervienen los servicios necesarios para operar: el hospedaje y la base de datos de PagitOS, Google (para el inicio de sesión, si lo usas) y pey (para los cobros). Si usas el conector con Claude, el asistente solo accede a los datos de tu negocio y únicamente después de que tú lo autorizas.</p>

<h2>Cookies</h2>
<p>Usamos una cookie de sesión necesaria para mantenerte dentro de tu cuenta y una preferencia de tema (claro u oscuro) en tu navegador. No usamos cookies de publicidad ni de rastreo.</p>

<h2>Tus derechos</h2>
<p>Puedes pedirnos acceder a tus datos, corregirlos o borrar tu cuenta y la información de tu negocio (derechos ARCO). Escríbenos al contacto de abajo desde el correo con el que te registraste.</p>

<h2>Conservación y seguridad</h2>
<p>Guardamos tus datos mientras tengas tu cuenta. Al borrarla eliminamos tu información, salvo lo que la ley nos obligue a conservar. Protegemos el acceso con conexión cifrada (HTTPS) y separación de datos por negocio, pero ningún sistema es infalible.</p>

<h2>Cambios</h2>
<p>Si cambiamos esta política, actualizaremos la fecha de arriba.</p>
<?php });
