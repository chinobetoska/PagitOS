<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#0a1630">
<meta name="color-scheme" content="light dark">
<title>PagitOS · Cobra lo que te deben con CoDi</title>
<meta name="description" content="PagitOS ayuda a tienditas y negocios a anotar lo que les deben y cobrarlo con QR CoDi o link de pago, sin comisión para el cliente.">
<?php require __DIR__ . '/cabeza.php'; ?>
<link rel="stylesheet" href="<?= e(asset('estilo.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('tablero.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('panel.css')) ?>">
</head>
<body>
<a class="saltar" href="#contenido">Saltar al contenido</a>
<?php // Monto con signo y centavos atenuados; pesos() solo produce digitos, comas, punto y signo, asi que es HTML seguro.
$cifra = static function ($c): string { $t = pesos((int)$c); $p = strrpos($t, '.'); return '<span class="cifra"><span class="signo">$</span>' . substr($t, 1, $p - 1) . '<span class="cent">' . substr($t, $p) . '</span></span>'; }; ?>
<?php $esTablero = $dentro && !$registro && !$fatal && !$claude && !$borrar && !$cancelar && !$anular && $clientes === null && !$cobro && !$efectivo && !$ficha && $historial === null && !$editar && $recordar === null && !$datosNegocio; ?>
<?php $pagina = $esTablero ? 'inicio' : ($clientes !== null || $ficha ? 'clientes' : ($historial !== null ? 'historial' : ($recordar !== null ? 'recordatorios' : ($claude ? 'claude' : ($datosNegocio ? 'ajustes' : ''))))); $actual = fn(string $p): string => $pagina === $p ? ' aria-current="page"' : ''; ?>
<header><b><span class="sello-marca"><img class="logo" src="assets/mascota.svg" alt="" width="32" height="32">PagitOS</span><?php if ($dentro): ?> <small class="negocio"><?= e($negocio) ?></small><?php endif ?></b><?php if ($dentro): ?><button type="button" class="menu-boton" data-menu-boton aria-expanded="false" aria-controls="menu" hidden><?= icono('menu') ?><span>Menú</span></button><span class="menu" id="menu"><?php if (!$demo && $negocioId === 1): ?><a href="diagnostico.php"><?= icono('pulso') ?>Diagnóstico pey</a><?php endif ?><a href="index.php?clientes"<?= $actual('clientes') ?>><?= icono('usuario') ?>Clientes</a><a href="index.php?historial"<?= $actual('historial') ?>><?= icono('lista') ?>Historial</a><a href="index.php?recordatorios"<?= $actual('recordatorios') ?>><?= icono('campana') ?>Recordatorios</a><a href="index.php?claude" title="Conectar PagitOS con Claude"<?= $actual('claude') ?>><?= icono('chispa') ?>Claude</a><?php if (!$demo): ?><a href="index.php?ajustes"<?= $actual('ajustes') ?>><?= icono('engrane') ?>Ajustes</a><?php endif ?><?php if ($correoNegocio !== ''): ?><span class="cuenta-menu" title="Cuenta con la que entraste"><?= $conGoogleCuenta ? logoGoogle() : icono('usuario') ?><span><?= e($correoNegocio) ?></span></span><?php endif ?><form method="post"><?= campo('salir') ?><button class="liga"><?= icono('salir') ?><?= $demo ? 'Salir del demo' : 'Salir' ?></button></form></span><?php endif ?></header>
<?php if ($demo): ?><aside aria-label="Modo de prueba"><p class="sim">Demo con datos ficticios: no se mueve dinero real</p></aside>
<?php elseif ($sim): ?><aside aria-label="Modo de prueba"><p class="sim">Modo simulado: no se mueve dinero real</p></aside><?php endif ?>
<main id="contenido" tabindex="-1"<?= $esTablero ? ' class="ancho"' : ($ficha || $clientes !== null || $historial !== null || $recordar !== null || $claude || $datosNegocio ? ' class="medio"' : '') ?>>
<?php if ($aviso): ?><p class="aviso<?= $avisoError ? ' error' : ' cerrable' ?>" role="<?= $avisoError ? 'alert' : 'status' ?>" data-aviso><?= e($aviso) ?><?php if (!$avisoError): ?><button type="button" class="cerrar-aviso" data-cerrar-aviso aria-label="Cerrar aviso" hidden><?= icono('cerrar') ?></button><?php endif ?></p><?php endif ?>
<?php if ($registro): ?>
  <section><h1>Registra tu negocio en 30 segundos</h1>
  <p><small>Gratis. Solo 3 datos. Cada negocio ve solo sus propias deudas y cobros.</small></p>
  <?php if ($conGoogle): ?><a class="boton google" href="google.php"><?= logoGoogle() ?>Continuar con Google</a><p class="separador"><span>o con tu correo</span></p><?php endif ?>
  <form method="post"><?= campo('registro') ?>
    <label>Nombre del negocio<input name="nombre" maxlength="100" required autocomplete="organization" placeholder="Ej. Abarrotes Lupita" value="<?= e($b('nombre')) ?>"></label>
    <label>Correo<input type="email" name="correo" maxlength="190" required autocomplete="email" value="<?= e($b('correo')) ?>"></label>
    <label>Clave (mínimo 8 caracteres)<input type="password" name="clave" minlength="8" required autocomplete="new-password"></label>
    <button>Crear mi cuenta</button>
  </form>
  <p><small>Tu negocio empieza en modo de prueba: te dejamos un cliente y un cobro de prueba para que veas cómo funciona, sin mover dinero real. Los cobros reales se activan cuando conectas tu propia cuenta de pey.</small></p>
  <p class="centro"><a href="index.php">Ya tengo cuenta, entrar</a></p></section>
<?php elseif ($pasoGoogle): ?>
  <section class="paso-google">
    <p class="cuenta-google"><?= logoGoogle() ?><span><b><?= e($pasoGoogle['nombre'] !== '' ? $pasoGoogle['nombre'] : 'Tu cuenta de Google') ?></b><small><?= e($pasoGoogle['correo']) ?></small></span></p>
    <?php if ($pasoGoogle['tipo'] === 'vincular'): ?>
      <h1>Vincula tu cuenta de Google</h1>
      <p>Ya hay un negocio con este correo. Escribe su clave <b>solo esta vez</b> para confirmar que es tuyo; después entrarás con Google en un toque.</p>
      <form method="post"><?= campo('google_vincular') ?>
        <label>Clave de tu negocio<input type="password" name="clave" required autocomplete="current-password" autofocus></label>
        <button class="grande">Vincular y entrar</button>
      </form>
      <p class="sutil">Así nadie puede entrar a tu negocio solo por tener una cuenta de Google con tu correo.</p>
    <?php else: ?>
      <h1>Crea tu negocio</h1>
      <p>Es la primera vez que entras con esta cuenta de Google. Solo falta el nombre de tu negocio.</p>
      <form method="post"><?= campo('google_nuevo') ?>
        <label>Nombre del negocio<input name="nombre" maxlength="100" required autocomplete="organization" placeholder="Ej. Abarrotes Lupita" autofocus></label>
        <button class="grande">Crear mi cuenta</button>
      </form>
      <p class="sutil">Tu negocio empieza en modo de prueba, sin mover dinero real. Podrás ponerle una clave en Ajustes.</p>
    <?php endif ?>
    <form method="post" class="centro"><?= campo('google_cancelar') ?><button class="liga">Usar otra cuenta o cancelar</button></form>
  </section>
<?php elseif (!$dentro): ?>
  <section class="portada">
    <h1>Cobra lo que te deben, sin comisión</h1>
    <p>PagitOS anota las deudas de tus clientes y las cobra con un QR CoDi que pagan desde la app de su banco. El pago se registra solo y el cliente recibe su comprobante por WhatsApp.</p>
    <ol class="pasos-portada">
      <li><b>Anota</b> la deuda o venta</li>
      <li><b>Cobra</b> con QR CoDi o link</li>
      <li><b>Comparte</b> el comprobante</li>
    </ol>
  </section>
  <section><h2>Entrar</h2>
  <?php if ($conGoogle): ?><a class="boton google" href="google.php"><?= logoGoogle() ?>Continuar con Google</a><p class="separador"><span>o con tu correo</span></p><?php endif ?>
  <form method="post"><?= campo('entrar') ?>
    <label>Correo<input type="email" name="correo" maxlength="190" required autocomplete="email" value="<?= e($b('correo')) ?>"></label>
    <label>Clave<input type="password" name="clave" required autocomplete="current-password"></label>
    <button>Entrar</button>
  </form>
  <?php if (!empty($cfg['registro'])): ?><p class="centro">¿Tienes un negocio? <a href="index.php?registro">Regístralo gratis</a></p><?php endif ?></section>
  <?php if (!empty($cfg['demo'])): ?><section class="centro">
    <h2>¿Eres juez o quieres conocerlo?</h2>
    <p>Entra a una tiendita de ejemplo con clientes y deudas ya cargados. Sin registro y sin dinero real.</p>
    <form method="post"><?= campo('demo') ?><button class="sec">Probar demo</button></form>
  </section><?php endif ?>
<?php elseif ($fatal): ?>
  <?= botonVolver('index.php', 'Volver al inicio', false) ?>
  <p class="aviso"><?= e($fatal) ?></p>
<?php elseif ($claude): ?>
  <?= botonVolver('index.php', 'Volver al inicio', false) ?>
  <section class="claude-pagina">
    <div class="claude-tope"><span class="claude-sello" aria-hidden="true"><?= icono('chispa') ?></span>
      <div><h1>Conectar con Claude</h1><p>Lleva tu cobranza platicando: Claude anota deudas, te dice cómo vas y prepara cobros. Tú confirmas siempre los cobros en esta pantalla.</p></div></div>
  <?php if ($demo): ?><p class="aviso">En el demo no se crean conexiones. Con tu propia cuenta puedes conectar PagitOS a Claude en tres pasos.</p>
  <?php else: ?>
    <ol class="pasos-claude">
      <li><b>Abre Claude</b> en el navegador o en la app del celular y ve a <b>Configuración → Conectores</b>.</li>
      <li><b>Agrega un conector personalizado</b> con esta dirección:
        <span class="url-copiar"><code class="enlace"><?= e(urlBase($cfg)) ?>/mcp.php</code><button type="button" class="sec" data-copiar="<?= e(urlBase($cfg) . '/mcp.php') ?>">Copiar URL</button></span></li>
      <li><b>Entra con tu correo y clave</b> de PagitOS cuando Claude te lo pida. Solo verá los datos de tu negocio.</li>
    </ol>
  <?php endif ?>
    <h2>Prueba a pedirle</h2>
    <ul class="ejemplos-claude">
      <li>“¿Cómo voy hoy?”</li>
      <li>“Anota que Don Chuy me debe $150 de refrescos”</li>
      <li>“¿Qué me ha pagado la señora Carmen?”</li>
      <li>“Prepara un recordatorio para Mari”</li>
      <li>“Cóbrale a Profe Toño lo que debe”</li>
      <li>“¿Qué cobros siguen sin pagar?”</li>
    </ul>
  </section>
  <?php if (!$demo): ?>
  <section class="tokens-claude"><h2>Claude Code y otros clientes</h2>
    <p><small>Crea un token y úsalo como <code>Authorization: Bearer TOKEN</code>. Se muestra una sola vez.</small></p>
    <?php if ($tokenNuevo): ?><p class="aviso enlace"><b><?= e($tokenNuevo) ?></b></p>
      <button type="button" class="sec" data-copiar="<?= e($tokenNuevo) ?>">Copiar token</button><?php endif ?>
    <form method="post" class="fila"><?= campo('token_crear') ?><input name="nombre" maxlength="100" placeholder="Nombre, ej. Claude Code" aria-label="Nombre del token"><button>Crear token</button></form>
    <?php foreach ($tokens as $t): ?>
      <article class="linea"><span><?= e($t['nombre']) ?><br><small>Creado <?= e(fechaMx($t['creado'])) ?><?= $t['ultimo_uso'] ? ' · usado ' . e(fechaMx($t['ultimo_uso'])) : ' · sin usar' ?></small></span>
        <form method="post"><?= campo('token_revocar', ['token_id' => $t['id']]) ?><button class="liga peligro-txt">Revocar</button></form></article>
    <?php endforeach ?>
    <?php if (!$tokens): ?><p class="vacio">No tienes tokens activos.</p><?php endif ?>
  </section>
  <?php endif ?>
<?php elseif ($borrar): ?>
  <?= botonVolver('index.php') ?>
  <section class="centro">
    <h2>¿Borrar esta deuda?</h2>
    <p><b><?= e($borrar['cliente']) ?></b> · <?= e($borrar['concepto']) ?></p>
    <p class="etiqueta-monto">Saldo de la deuda</p>
    <div class="monto"><?= $cifra($borrar['saldo_centavos']) ?></div>
    <?php if ($borrar['pagos'] > 0): ?><p class="aviso">Tiene <?= (int)$borrar['pagos'] ?> pago(s) registrado(s) por <?= pesos($borrar['pagado_centavos']) ?>. Su registro también se borrará.</p><?php endif ?>
    <?php if ($borrar['pendientes'] > 0): ?><p class="aviso">Tiene <?= (int)$borrar['pendientes'] ?> cobro(s) pendiente(s). Si el cliente paga ese QR o link después, el pago no se podrá abonar y habrá que reembolsarlo en pey.</p><?php endif ?>
    <p>Esto no se puede deshacer.</p>
    <form method="post"><?= campo('borrar_deuda', ['deuda_id' => $borrar['codigo']]) ?><button class="peligro">Sí, borrar</button></form>
    <p class="acciones"><a class="volver" href="index.php">No, volver</a></p>
  </section>
<?php elseif ($cancelar): ?>
  <?= botonVolver('index.php?cobro=' . $cancelar['codigo'], 'Volver al cobro') ?>
  <section class="centro">
    <h2>¿Cancelar este cobro?</h2>
    <p><?= e($cancelar['cliente']) ?> · <?= e($cancelar['concepto']) ?></p>
    <p class="etiqueta-monto">Monto del cobro</p>
    <div class="monto"><?= $cifra($cancelar['monto_centavos']) ?></div>
    <p>Se libera el saldo apartado. Si el cliente todavía paga el QR o el link, el pago sí se abonará.</p>
    <form method="post"><?= campo('cancelar_cobro', ['cobro_id' => $cancelar['codigo']]) ?><button class="peligro">Sí, cancelar cobro</button></form>
    <p class="acciones"><a class="volver" href="index.php?cobro=<?= e($cancelar['codigo']) ?>">No, volver</a></p>
  </section>
<?php elseif ($anular): ?>
  <?= botonVolver('index.php?cobro=' . $anular['codigo'], 'Volver al pago') ?>
  <section class="centro">
    <h2>¿Anular este pago en efectivo?</h2>
    <p><b><?= e($anular['cliente']) ?></b> · <?= e($anular['concepto']) ?></p>
    <p class="etiqueta-monto">Monto del pago</p>
    <div class="monto"><?= $cifra($anular['monto_centavos']) ?></div>
    <p>Úsalo si lo registraste por error. El monto regresa al saldo de la deuda y el comprobante deja de ser válido.</p>
    <p class="aviso">Si ya le mandaste el comprobante al cliente, avísale que quedó anulado.</p>
    <form method="post"><?= campo('anular_efectivo', ['cobro_id' => $anular['codigo']]) ?><button class="peligro">Sí, anular pago</button></form>
    <p class="acciones"><a class="volver" href="index.php?cobro=<?= e($anular['codigo']) ?>">No, volver</a></p>
  </section>
<?php elseif ($clientes !== null): ?>
  <?= botonVolver('index.php', 'Volver al inicio', false) ?>
  <section class="clientes">
    <h1>Clientes</h1>
    <div class="cifras-ficha">
      <div class="debe"><small>Te deben en total</small><strong><?= pesos($clientes['debe_centavos']) ?></strong></div>
      <div><small>Clientes con saldo</small><strong><?= (int)$clientes['con_saldo'] ?> de <?= count($clientes['clientes']) ?></strong></div>
    </div>
    <form method="get" class="fila" role="search"><input type="hidden" name="clientes" value=""><input type="search" name="q" placeholder="Buscar cliente" aria-label="Buscar cliente" value="<?= e($clientes['buscar']) ?>" maxlength="100"><button aria-label="Buscar"><?= icono('buscar') ?><span>Buscar</span></button></form>
    <?php if (!$clientes['clientes']): ?>
      <div class="vacio"><p><?= $clientes['buscar'] !== '' ? 'No hay clientes con ese nombre.' : 'Todavía no tienes clientes. Registra una deuda o venta para empezar.' ?></p>
      <?php if ($clientes['buscar'] !== ''): ?><p><a href="index.php?clientes">Ver todos los clientes</a></p><?php endif ?></div>
    <?php endif ?>
    <ul class="lista-clientes">
    <?php foreach ($clientes['clientes'] as $c): ?>
      <li><a class="linea item" href="index.php?cliente=<?= e(rawurlencode($c['cliente'])) ?>">
        <span class="avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($c['cliente'], 0, 1))) ?></span>
        <span class="quien"><b><?= e($c['cliente']) ?></b><small><?= (int)$c['deudas'] ?> deuda<?= $c['deudas'] === 1 ? '' : 's' ?> · pagó <?= pesos($c['pagado_centavos']) ?><?= $c['ultima'] ? ' · ' . e(preg_replace('/ \d{4},.*$/', '', fechaMx($c['ultima']))) : '' ?></small></span>
        <?php if ($c['debe_centavos'] > 0): ?><strong><?= pesos($c['debe_centavos']) ?></strong><?php else: ?><span class="estado pagado al-corriente"><?= icono('check') ?><span>Al corriente</span></span><?php endif ?>
      </a></li>
    <?php endforeach ?>
    </ul>
  </section>
<?php elseif ($datosNegocio): ?>
  <?= botonVolver('index.php', 'Volver al inicio', false) ?>
  <section class="ajustes">
    <h1>Ajustes del negocio</h1>
    <form method="post"><?= campo('ajustes') ?>
      <label>Nombre del negocio<input name="nombre" maxlength="100" required autocomplete="organization" value="<?= e($b('nombre') !== '' ? $b('nombre') : $datosNegocio['nombre']) ?>"></label>
      <label>Correo para entrar<input type="email" name="correo" maxlength="190" required autocomplete="email" value="<?= e($b('correo') !== '' ? $b('correo') : $datosNegocio['correo']) ?>"></label>
      <?php if ($negocioId === 1): ?><p class="guia">Si cambias el correo del negocio principal, actualiza también <code>PRINCIPAL_CORREO</code> en el <code>.env</code> del servidor.</p><?php endif ?>
      <p class="cuenta-google<?= $datosNegocio['google'] ? '' : ' apagado' ?>"><?= logoGoogle() ?><span><b><?= $datosNegocio['google'] ? 'Google vinculado' : 'Google sin vincular' ?></b><small><?= $datosNegocio['google'] ? 'Puedes entrar con tu cuenta de Google.' : ($datosNegocio['google_activo'] ? 'Sal y entra con "Continuar con Google" para vincularlo.' : 'Entrar con Google no está activado en este servidor.') ?></small></span></p>
      <fieldset><legend><?= $datosNegocio['sin_clave'] ? 'Ponle una clave <small>(opcional: para entrar también sin Google)</small>' : 'Cambiar clave <small>(déjalo vacío para no cambiarla)</small>' ?></legend>
        <label>Clave nueva<input type="password" name="clave_nueva" minlength="8" autocomplete="new-password"></label>
        <label>Repite la clave nueva<input type="password" name="clave_repetir" minlength="8" autocomplete="new-password"></label>
      </fieldset>
      <?php if (!$datosNegocio['sin_clave']): ?><label>Tu clave actual, para confirmar<input type="password" name="clave_actual" required autocomplete="current-password"></label><?php endif ?>
      <button class="grande"><?= icono('check') ?>Guardar ajustes</button>
    </form>
    <p class="sutil">Modo de cobro: <b><?= e(($datosNegocio['modo'] ?? '') === 'real' && !$sim ? 'real (CoDi con pey)' : 'simulado (pruebas)') ?></b></p>
  </section>
<?php elseif ($editar): ?>
  <?= botonVolver('index.php?cliente=' . rawurlencode($editar['cliente']), 'Volver a ' . $editar['cliente']) ?>
  <section class="centro editar-form">
    <p class="icono-grande" aria-hidden="true"><?= icono('lapiz') ?></p>
    <h1>Editar deuda</h1>
    <form method="post"><?= campo('editar_deuda', ['deuda_id' => $editar['codigo']]) ?>
      <label>Cliente<input name="cliente" maxlength="100" required value="<?= e($editar['cliente']) ?>"></label>
      <label>Concepto<input name="concepto" maxlength="200" required value="<?= e($editar['concepto']) ?>"></label>
      <label>Monto total<input name="monto" inputmode="decimal" required pattern="\s*\d{1,6}([.,]\d{1,2})?\s*" title="Solo números, con hasta 2 decimales. Ej. 80 o 80.50" value="<?= e(number_format($editar['monto_centavos'] / 100, 2, '.', '')) ?>"></label>
      <?php if ($extrasOn): ?>
      <label>WhatsApp del cliente <small>(opcional)</small><input name="telefono" type="tel" inputmode="tel" maxlength="20" autocomplete="off" placeholder="10 dígitos" pattern="[\d\s()+.-]{0,20}" value="<?= e((string)($editar['telefono'] ?? '')) ?>"></label>
      <label>Fecha límite de pago <small>(opcional)</small><input name="vence" type="date" value="<?= e(substr((string)($editar['vence'] ?? ''), 0, 10)) ?>"></label>
      <?php endif ?>
      <?php if ($editar['minimo_centavos'] > 0): ?><p class="guia">Ya te pagaron <?= pesos($editar['monto_centavos'] - $editar['saldo_centavos']) ?><?= $editar['apartado_centavos'] > 0 ? ' y hay ' . pesos($editar['apartado_centavos']) . ' apartados en un cobro vigente' : '' ?>: el monto no puede ser menor a <?= pesos($editar['minimo_centavos']) ?>. El saldo se ajusta solo.</p><?php else: ?><p class="guia">El saldo se ajusta al nuevo monto. El cambio queda en la bitácora.</p><?php endif ?>
      <button class="grande"><?= icono('check') ?>Guardar cambios</button>
    </form>
    <p class="acciones"><a class="volver" href="index.php?cliente=<?= e(rawurlencode($editar['cliente'])) ?>">← Volver</a></p>
  </section>
<?php elseif ($recordar !== null): ?>
  <?= botonVolver('index.php', 'Volver al inicio', false) ?>
  <section class="recordatorios">
    <h1>Recordatorios</h1>
    <?php if (!$recordar): ?><p class="vacio">Nadie te debe. ¡Todo al corriente!</p><?php else: ?>
    <div class="cifras-ficha">
      <div class="debe"><small>Te deben</small><strong><?= pesos(array_sum(array_column($recordar, 'saldo_centavos'))) ?></strong></div>
      <div><small>Clientes</small><strong><?= count($recordar) ?></strong><small>Enviados hoy: <span data-enviados>0</span></small></div>
    </div>
    <p class="guia">Toca cada botón para abrir WhatsApp con el mensaje listo. Si guardaste el teléfono del cliente se abre directo su chat; si no, eliges el contacto. Los ya enviados se marcan con ✓.</p>
    <?php foreach ($recordar as $r): ?>
      <div class="linea item recordatorio" data-recordatorio="<?= e(mb_strtolower($r['cliente'])) ?>">
        <span><a href="index.php?cliente=<?= e(rawurlencode($r['cliente'])) ?>"><b><?= e($r['cliente']) ?></b></a> · <b><?= pesos($r['saldo_centavos']) ?></b><br><small><?= e(implode(', ', $r['conceptos'])) ?></small><?php if ($ev = etiquetaVence($r['vence'])): ?> <span class="vence <?= e($ev[1]) ?>"><?= icono('reloj') ?><?= e($ev[0]) ?></span><?php endif ?><?php if ($r['telefono']): ?><br><small class="sutil"><?= icono('telefono') ?><?= e(telefonoBonito($r['telefono'])) ?></small><?php endif ?></span>
        <a class="boton wa" href="<?= e(whatsapp($r['mensaje'], $r['telefono'])) ?>" target="_blank" rel="noopener" data-enviar><?= icono('whatsapp') ?><span>Enviar</span></a>
      </div>
    <?php endforeach ?>
    <?php endif ?>
  </section>
<?php elseif ($efectivo): ?>
  <?= botonVolver('index.php?cliente=' . rawurlencode($efectivo['cliente']), 'Volver a ' . $efectivo['cliente']) ?>
  <section class="centro efectivo-form">
    <p class="icono-grande" aria-hidden="true"><?= icono('billete') ?></p>
    <h1>Registrar pago en efectivo</h1>
    <p><b><?= e($efectivo['cliente']) ?></b> · <?= e($efectivo['concepto']) ?></p>
    <p class="etiqueta-monto">Saldo de la deuda</p>
    <div class="monto"><?= $cifra($efectivo['saldo_centavos']) ?></div>
    <?php if ($efectivo['disponible_centavos'] < $efectivo['saldo_centavos']): ?><p class="aviso"><?= pesos($efectivo['saldo_centavos'] - $efectivo['disponible_centavos']) ?> están apartados en un QR o link vigente. Solo puedes registrar en efectivo hasta <?= pesos($efectivo['disponible_centavos']) ?>.</p><?php endif ?>
    <?php if ($efectivo['disponible_centavos'] > 0): ?>
    <form method="post"><?= campo('efectivo', ['deuda_id' => $efectivo['codigo']]) ?>
      <label>¿Cuánto te pagó?<input name="monto" inputmode="decimal" required pattern="\s*\d{1,6}([.,]\d{1,2})?\s*" title="Solo números, con hasta 2 decimales. Ej. 80 o 80.50" value="<?= e(number_format($efectivo['disponible_centavos'] / 100, 2, '.', '')) ?>"></label>
      <button class="grande"><?= icono('check') ?>Registrar pago en efectivo</button>
    </form>
    <p class="guia">Se abona a la deuda y queda un comprobante con folio para mandarlo por WhatsApp.</p>
    <?php endif ?>
    <p class="acciones"><a class="volver" href="index.php?cliente=<?= e(rawurlencode($efectivo['cliente'])) ?>">← Volver</a></p>
  </section>
<?php elseif ($ficha): ?>
  <?php $etiquetasTipo = ['pendiente' => 'Pendiente', 'parcial' => 'Abono parcial', 'reserva' => 'Con reserva', 'liquidada' => 'Liquidada']; ?>
  <?= botonVolver('index.php', 'Volver al inicio', false) ?>
  <section class="ficha">
    <div class="ficha-tope">
      <span class="avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($ficha['cliente'], 0, 1))) ?></span>
      <div><h1><?= e($ficha['cliente']) ?></h1>
      <small><?= count($ficha['deudas']) ?> deuda<?= count($ficha['deudas']) === 1 ? '' : 's' ?><?= $ficha['cliente_desde'] ? ' · cliente desde ' . e(fechaLocal($ficha['cliente_desde'], 'd/m/Y')) : '' ?></small></div>
    </div>
    <div class="cifras-ficha">
      <div class="debe"><small>Debe ahora</small><strong><?= pesos($ficha['debe_centavos']) ?></strong></div>
      <div class="pagado"><small>Ha pagado</small><strong><?= pesos($ficha['pagado_centavos']) ?></strong><small><?= count($ficha['pagos']) ?> pago<?= count($ficha['pagos']) === 1 ? '' : 's' ?></small></div>
    </div>
    <?php if ($ficha['telefono']): ?><p class="tel-ficha"><a href="tel:<?= e($ficha['telefono']) ?>"><?= icono('telefono') ?><?= e(telefonoBonito($ficha['telefono'])) ?></a></p><?php endif ?>
    <?php if ($ficha['debe_centavos'] > 0): ?><a class="boton wa" href="<?= e(whatsapp(mensajeRecordatorio($ficha['cliente'], (int)$ficha['debe_centavos'], $negocio, array_column(array_filter($ficha['deudas'], fn($x) => $x['saldo_centavos'] > 0), 'concepto'), $ficha['vence'], $ficha['cuenta_url']), $ficha['telefono'])) ?>" target="_blank" rel="noopener"><?= icono('whatsapp') ?>Recordar saldo por WhatsApp</a>
    <?php else: ?><a class="boton wa" href="<?= e(whatsapp(mensajeCuenta($ficha['cliente'], 0, $negocio, $ficha['cuenta_url']), $ficha['telefono'])) ?>" target="_blank" rel="noopener"><?= icono('whatsapp') ?>Enviar estado de cuenta</a><?php endif ?>
    <p class="cuenta-liga"><a href="<?= e($ficha['cuenta_url']) ?>" target="_blank" rel="noopener"><?= icono('usuario') ?>Ver lo que ve el cliente</a> <button type="button" class="sec chico" data-copiar="<?= e($ficha['cuenta_url']) ?>" data-copiar-que="el enlace del estado de cuenta">Copiar enlace</button></p>
  </section>
  <section data-cobranza><h2>Deudas</h2>
  <?php $sinNombre = true; foreach ($ficha['deudas'] as $d): ?>
    <?php require __DIR__ . '/vista-deuda.php'; ?>
  <?php endforeach; $sinNombre = false; ?>
  </section>
  <section><h2>Pagos recibidos</h2>
  <?php if (!$ficha['pagos']): ?><p class="vacio">Todavía no hay pagos de este cliente.</p><?php endif ?>
  <?php foreach ($ficha['pagos'] as $p): $forma = formaDePago($p['transaccion_id']); ?>
    <div class="linea item movimiento"><span><b><?= pesos($p['monto_centavos']) ?></b> · <?= e($p['concepto']) ?><br><small><?= e(fechaMx($p['creado'])) ?> · <span class="forma <?= e($forma) ?>"><?= e(FORMAS_DE_PAGO[$forma]) ?></span></small></span>
      <span class="acciones-pago-ficha"><a class="ver-recibo" href="<?= e($p['recibo']) ?>" target="_blank" rel="noopener">Comprobante</a><?php if ($forma === 'efectivo'): ?><a class="anular-chico" href="index.php?anular=<?= e($p['codigo']) ?>">Anular</a><?php endif ?></span></div>
  <?php endforeach ?>
  </section>
  <?php if ($ficha['cobros']): ?><section class="recientes"><h2>Cobros</h2>
  <?php foreach ($ficha['cobros'] as $c): [$et, $cl] = estadoVisible($c); ?>
    <a class="linea item" href="index.php?cobro=<?= e($c['codigo']) ?>"><span><?= e($c['concepto']) ?><br><small><?= e(fechaMx($c['creado'])) ?></small> <span class="estado <?= e($cl) ?>"><?= iconoEstado($cl) ?><span><?= e($et) ?></span></span></span><strong><?= pesos($c['monto_centavos']) ?></strong></a>
  <?php endforeach ?></section><?php endif ?>
<?php elseif ($historial !== null): ?>
  <?= botonVolver('index.php', 'Volver al inicio', false) ?>
  <section class="historial">
    <h1>Historial de cobros</h1>
    <div class="cifras-ficha">
      <div class="pagado"><small>Cobrado</small><strong><?= pesos($historial['cobrado_centavos']) ?></strong><small><?= (int)$historial['pagados'] ?> cobro<?= $historial['pagados'] === 1 ? '' : 's' ?> con pago</small></div>
      <div><small>Cobros en la lista</small><strong><?= count($historial['cobros']) ?></strong><small><?= e(PERIODOS_HISTORIAL[$periodo]) ?></small></div>
    </div>
    <nav class="chips" aria-label="Periodo">
      <?php foreach (PERIODOS_HISTORIAL as $k => $nombre): $k = (string)$k; ?><a class="chip<?= $k === $periodo ? ' activo' : '' ?>" href="index.php?<?= e(http_build_query(array_filter(['historial' => '1', 'p' => $k, 'e' => $estadoHist]))) ?>"<?= $k === $periodo ? ' aria-current="true"' : '' ?>><?= e($nombre) ?></a><?php endforeach ?>
    </nav>
    <nav class="chips" aria-label="Estado">
      <?php foreach (ESTADOS_HISTORIAL as $k => $nombre): $k = (string)$k; ?><a class="chip<?= $k === $estadoHist ? ' activo' : '' ?>" href="index.php?<?= e(http_build_query(array_filter(['historial' => '1', 'p' => $periodo, 'e' => $k]))) ?>"<?= $k === $estadoHist ? ' aria-current="true"' : '' ?>><?= e($nombre) ?></a><?php endforeach ?>
    </nav>
    <?php if (!$historial['cobros']): ?><p class="vacio">No hay cobros con estos filtros.</p><?php endif ?>
    <?php foreach ($historial['cobros'] as $c): [$et, $cl] = estadoVisible($c); $forma = formaDePago($c['transaccion']); ?>
      <a class="linea item" href="index.php?cobro=<?= e($c['codigo']) ?>"><span><b><?= e($c['cliente']) ?></b> · <small><?= e($c['concepto']) ?></small><br><small><?= e(fechaMx($c['creado'])) ?><?= $forma ? ' · ' . e(FORMAS_DE_PAGO[$forma]) : '' ?></small> <span class="estado <?= e($cl) ?>"><?= iconoEstado($cl) ?><span><?= e($et) ?></span></span></span><strong><?= pesos($c['monto_centavos']) ?></strong></a>
    <?php endforeach ?>
    <?php if (count($historial['cobros']) >= 200): ?><p class="sutil">Se muestran los 200 más recientes. Descarga el CSV para verlos todos.</p><?php endif ?>
  </section>
  <section class="descargas"><h2>Descargar para Excel</h2>
    <p><small>Archivos CSV con todos los datos de tu negocio. Se abren en Excel, Google Sheets o Numbers.</small></p>
    <div class="botones-descarga">
      <a class="boton-sec" href="index.php?exportar=deudas"><?= icono('descargar') ?>Deudas</a>
      <a class="boton-sec" href="index.php?exportar=cobros"><?= icono('descargar') ?>Cobros</a>
      <a class="boton-sec" href="index.php?exportar=pagos"><?= icono('descargar') ?>Pagos</a>
    </div>
  </section>
<?php elseif ($cobro): ?>
  <?php [$etiqueta, $clase, $qrVivo, $linkVivo] = estadoVisible($cobro);
    $reintentable = in_array($cobro['estado'], ['pendiente', 'expirado', 'cancelado'], true) && $cobro['saldo_centavos'] > 0; ?>
  <?php // Se vigila tambien vencido/cancelado: si aun llega el pago (tardio) la pantalla lo muestra sola
    $vigilar = in_array($cobro['estado'], ['preparado', 'pendiente', 'expirado', 'cancelado'], true);
    $tardio = $cobro['estado'] === 'pagado' && !empty($cobro['pago_tardio']); ?>
  <?= botonVolver('index.php', 'Volver a la lista') ?>
  <h1 class="solo-lector">Cobro a <?= e($cobro['cliente']) ?></h1>
  <section class="centro cobro estado-<?= e($cobro['estado']) ?>"<?= $vigilar ? ' data-vigilar="' . e($cobro['codigo']) . '" data-fase-inicial="' . e($cobro['estado']) . '"' : '' ?>>
    <?php if ($caso): ?>
      <div class="resultado-caso noimprimir" role="status">
        <p class="titulo-caso"><b>Caso borde: <?= e($caso['titulo']) ?></b><br><small>Generado en tu demo actual (datos ficticios)</small></p>
        <p><?= e($caso['resultado']) ?></p>
        <dl class="datos-caso">
          <dt>Cliente de prueba</dt><dd><?= e($caso['cliente']) ?></dd>
          <dt>Concepto</dt><dd><?= e($caso['concepto']) ?></dd>
          <dt>Deuda</dt><dd>#<?= (int)$caso['deuda_id'] ?> · <?= pesos($caso['monto_centavos']) ?></dd>
          <dt>Cobro</dt><dd>Folio PG-<?= str_pad((string)(int)$caso['cobro_id'], 6, '0', STR_PAD_LEFT) ?></dd>
          <dt>Estado final</dt><dd><?= e($caso['estado']) ?><?= $caso['pago_tardio'] ? ' · pago tardío' : '' ?></dd>
          <dt>Saldo restante</dt><dd><?= pesos($caso['saldo_centavos']) ?></dd>
          <?php foreach ($caso['http'] as $que => $codigo): ?><dt><?= e($que) ?></dt><dd>HTTP <?= (int)$codigo ?></dd><?php endforeach ?>
        </dl>
        <?php if ($caso['sueltos']): ?>
          <p><small>Eventos sin cobro asociado (el webhook se rechazó antes de identificar el cobro):</small></p>
          <ul class="sueltos">
          <?php foreach ($caso['sueltos'] as $s): ?><li><b><?= e($s['evento']) ?></b> · motivo: <?= e($s['motivo']) ?> · HTTP <?= (int)$s['http'] ?> · <?= e(gmdate('H:i:s', (int)$s['momento'])) ?> UTC</li><?php endforeach ?>
          </ul>
        <?php endif ?>
        <p><small>Abajo, en “Historial del cobro”, está la traza completa de la bitácora.</small></p>
      </div>
    <?php endif ?>
    <ol class="pasos" data-pasos data-fase="<?= e($cobro['estado']) ?>" aria-label="Avance del cobro">
      <li>Preparado</li><li>Esperando pago</li><li data-paso-final><?= $cobro['estado'] === 'expirado' ? 'Vencido' : ($cobro['estado'] === 'cancelado' ? 'Cancelado' : 'Pagado') ?></li>
    </ol>
    <p class="quien"><b><?= e($cobro['cliente']) ?></b><br><small><?= e($cobro['concepto']) ?></small></p>
    <p class="etiqueta-monto">Monto a cobrar</p>
    <div class="monto"><?= $cifra($cobro['monto_centavos']) ?></div>
    <p class="meta"><span class="estado <?= e($clase) ?><?= $tardio ? ' tardio' : '' ?>" data-estado-etiqueta><?= e($etiqueta) ?><?= $tardio ? ' · tardío' : '' ?></span> <?php // Cuenta regresiva inicial (estado.js la actualiza cada segundo): QR si sigue vivo, si no el link
      $fin = $cobro['estado'] === 'pendiente' ? ($qrVivo ? qrVence($cobro) : ($linkVivo ? (int)$cobro['expira'] : null)) : null;
      $resta = $fin !== null ? max(0, $fin - time()) : null; ?>
      <small class="cuenta" data-cuenta><?= $resta !== null ? ($qrVivo ? 'QR vence en ' : 'link vence en ') . e(sprintf('%d:%02d', intdiv($resta, 60), $resta % 60)) : '' ?></small></p>
    <p class="saldo-vivo">Saldo de la deuda: <b data-saldo><?= pesos($cobro['saldo_centavos']) ?></b></p>
    <?php if (!empty($cobro['cobro_id'])): ?><p class="folio">Folio PG-<?= str_pad((string)(int)$cobro['cobro_id'], 6, '0', STR_PAD_LEFT) ?></p><?php endif ?>
    <?php if ($vigilar): ?>
      <div class="seguimiento noimprimir" data-seguimiento>
        <span class="vivo" aria-hidden="true"></span>
        <span class="seguimiento-texto" data-seguimiento-texto role="status" aria-live="polite">Conectando…</span>
        <button type="button" class="boton-seguimiento" data-pausar aria-pressed="false">Pausar</button>
      </div>
    <?php endif ?>
    <?php if ($cobro['estado'] === 'preparado'): ?>
      <p class="guia">Revisa cliente y monto antes de generar el cobro.</p>
      <form method="post"><?= campo('confirmar', ['cobro_id' => $cobro['codigo']]) ?><button class="grande"><?= $sim ? 'Confirmar cobro' : 'Generar QR y link de pago' ?></button></form>
    <?php elseif ($cobro['estado'] === 'pendiente'): ?>
      <div data-solo-pendiente>
      <div data-qr-bloque>
      <?php if ($sim || $qrVivo): ?><p class="metodo"><span>QR CoDi</span> sin comisión</p><?php endif ?>
      <?php if ($sim): ?><div class="qr">QR simulado<br><small><?= e($cobro['referencia']) ?></small></div>
      <?php elseif (!$qrVivo): ?><p class="aviso">El QR venció.<?= $linkVivo ? ' El link sigue activo.' : ' Cancela este cobro y genera uno nuevo.' ?></p>
      <?php elseif (!empty($imagen) && str_starts_with($imagen, 'qr:')): ?><img class="qrimg" data-qr="<?= e(substr($imagen, 3)) ?>" width="240" height="240" alt="QR CoDi"><p class="guia">Escanéalo desde la app de tu banco (vence en 10 min). Sin comisión.</p>
        <button type="button" class="sec" data-compartir-qr data-texto="<?= e('Paga ' . pesos($cobro['monto_centavos']) . ' escaneando este QR con la app de tu banco (CoDi). Vence en 10 minutos.') ?>"><?= icono('whatsapp') ?>Compartir QR por WhatsApp</button>
      <?php elseif (!empty($imagen)): ?><img class="qrimg" width="240" height="240" alt="QR CoDi" src="data:image/png;base64,<?= e(preg_replace('/^data:[^,]*,/', '', $imagen)) ?>"><p class="guia">Escanéalo desde la app de tu banco (vence en 10 min). Sin comisión.</p>
      <?php else: ?><p>No llegó la imagen del QR.</p><?php endif ?>
      </div>
      <?php if (!$sim && !empty($cobro['link_url']) && $linkVivo): ?>
        <div class="enlace-caja">
        <p class="metodo"><span>Link de pago</span> o comparte</p>
        <p class="enlace"><?= e($cobro['link_url']) ?></p>
        <button type="button" class="sec" data-copiar="<?= e($cobro['link_url']) ?>">Copiar link</button>
        <a class="boton wa" href="https://wa.me/?text=<?= rawurlencode('Hola, te comparto tu link para pagar ' . pesos($cobro['monto_centavos']) . ': ' . $cobro['link_url']) ?>" target="_blank" rel="noopener"><?= icono('whatsapp') ?>Enviar por WhatsApp</a>
        <p><small>El link se paga desde el navegador y pey suma una comisión que paga el cliente (en una prueba, $2.50 por $0.01). Dura 24 h.</small></p>
        </div>
      <?php endif ?>
      <?php if (!$sim): ?><p class="sutil"><a href="index.php?cobro=<?= e($cobro['codigo']) ?>">Actualizar estado</a></p><?php endif ?>
      <?php if ($sim): ?><form method="post" class="panel-demo"><?= campo('simular', ['cobro_id' => $cobro['codigo']]) ?><p><b>Modo demo</b><br><small>Simula que el cliente ya pagó para ver el flujo completo.</small></p><button class="grande">Simular pago</button></form><?php endif ?>
      </div>
      <div data-resultado role="status" aria-live="polite" hidden></div>
    <?php elseif ($cobro['estado'] === 'expirado'): ?>
      <p class="aviso">Este cobro venció sin pago y su monto volvió al saldo de la deuda. Si el cliente aún paga, se abonará igual.</p>
    <?php elseif ($cobro['estado'] === 'cancelado' && esEfectivo($cobro)): ?>
      <p class="aviso">Este pago en efectivo fue anulado y su monto regresó al saldo de la deuda.</p>
    <?php elseif ($cobro['estado'] === 'cancelado'): ?>
      <p class="aviso">Este cobro fue cancelado. Si el cliente aún paga, se abonará igual.</p>
    <?php else: ?>
      <div class="exito acciones-pago">
      <p class="check" aria-hidden="true">✓</p>
      <p><b>Pago registrado</b><?= $tardio ? ' <small class="tardio">(pago tardío: llegó después del vencimiento y se abonó igual)</small>' : '' ?><br><?= $cobro['saldo_centavos'] > 0 ? 'Saldo restante: <b>' . pesos($cobro['saldo_centavos']) . '</b>' : '<b>Deuda liquidada</b>' ?></p>
      <?php if (!empty($cobro['recibo'])): ?>
        <a class="boton wa" href="<?= e(whatsapp(mensajeRecibo($cobro, $negocio, $cobro['recibo']))) ?>" target="_blank" rel="noopener"><?= icono('whatsapp') ?>Enviar comprobante por WhatsApp</a>
        <a class="boton ver" href="<?= e($cobro['recibo']) ?>" target="_blank" rel="noopener">Ver comprobante</a>
        <button type="button" class="sec" data-copiar="<?= e($cobro['recibo']) ?>">Copiar link del comprobante</button>
      <?php endif ?>
      <?php if (esEfectivo($cobro)): ?><p class="anular"><a href="index.php?anular=<?= e($cobro['codigo']) ?>">¿Lo registraste por error? Anular este pago en efectivo</a></p><?php endif ?>
      </div>
    <?php endif ?>
    <?php if ($reintentable): ?>
      <?php $formReintento = '<form method="post" class="reintento">' . campo('preparar', ['deuda_id' => $cobro['deuda_id'], 'monto' => number_format(min($cobro['monto_centavos'], $cobro['saldo_centavos']) / 100, 2, '.', '')]) . '<button class="grande">Preparar de nuevo por ' . pesos(min($cobro['monto_centavos'], $cobro['saldo_centavos'])) . '</button></form>'; ?>
      <?php if ($cobro['estado'] === 'pendiente'): ?><template id="reintentar"><?= $formReintento ?></template>
      <?php else: ?><?= $formReintento ?><?php endif ?>
    <?php endif ?>
    <?php if (in_array($cobro['estado'], ['preparado', 'pendiente'], true)): ?><p class="acciones" data-solo-pendiente><a class="cancelar" href="index.php?cancelar=<?= e($cobro['codigo']) ?>">Cancelar cobro</a></p><?php endif ?>
    <details class="bitacora noimprimir" data-bitacora="<?= e($cobro['codigo']) ?>"<?= isset($_GET['traza']) ? ' open' : '' ?>>
      <summary>Historial del cobro</summary>
      <div data-bitacora-lista><p class="vacio">Abre esta sección para ver los eventos.</p></div>
    </details>
    <p class="acciones"><a class="volver" href="index.php" data-volver>← Volver</a></p>
  </section>
<?php else: ?>
  <?php // Celular: una columna en este orden (order en CSS). Computadora: resumen, alta y cobros recientes a la izquierda; cobranza a la derecha. ?>
  <h1 class="solo-lector">Cobranza de <?= e($negocio) ?></h1>
  <div class="escritorio"><div class="col col-izq">
  <?php require __DIR__ . '/vista-tablero.php'; ?>
  <section class="nueva" id="nueva"><h2>Nueva deuda o venta</h2>
  <form method="post"><?= campo('registrar') ?>
    <label>Cliente<input name="cliente" maxlength="100" required autocomplete="off" placeholder="Ej. Doña Mari" value="<?= e($b('cliente')) ?>"></label>
    <label>Concepto<input name="concepto" maxlength="200" required autocomplete="off" placeholder="Ej. Despensa de la semana" value="<?= e($b('concepto')) ?>"></label>
    <label>Monto (MXN)<input name="monto" inputmode="decimal" placeholder="Ej. 80.50" required pattern="\s*\d{1,6}([.,]\d{1,2})?\s*" title="Solo números, con hasta 2 decimales. Ej. 80 o 80.50" value="<?= e($b('monto')) ?>"></label>
    <?php if ($extrasOn): ?><details class="mas-datos"<?= $b('telefono') !== '' || $b('vence') !== '' ? ' open' : '' ?>><summary>Teléfono y fecha límite <small>(opcional)</small></summary>
      <label>WhatsApp del cliente<input name="telefono" type="tel" inputmode="tel" maxlength="20" autocomplete="off" placeholder="10 dígitos" pattern="[\d\s()+.-]{0,20}" value="<?= e($b('telefono')) ?>"></label>
      <label>Fecha límite de pago<input name="vence" type="date" value="<?= e($b('vence')) ?>"></label>
    </details><?php endif ?>
    <button><?= icono('mas') ?>Guardar</button>
  </form></section>
  <?php if ($recientes): ?><section class="recientes"><h2>Cobros recientes</h2>
  <?php foreach ($recientes as $c): ?>
    <a class="linea item" href="index.php?cobro=<?= e($c['codigo']) ?>"><span class="avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr(trim((string)$c['cliente']), 0, 1)) ?: '?') ?></span><span><?= e($c['cliente']) ?><br><?php [$et, $cl] = estadoVisible($c); ?><span class="estado <?= e($cl) ?>"><?= iconoEstado($cl) ?><span><?= e($et) ?></span></span></span><strong><?= pesos($c['monto_centavos']) ?></strong></a>
  <?php endforeach ?></section><?php endif ?>
  </div><div class="col col-der">
  <?php $etiquetasTipo = ['pendiente' => 'Pendiente', 'parcial' => 'Abono parcial', 'reserva' => 'Con reserva', 'liquidada' => 'Liquidada']; ?>
  <section data-cobranza><h2><?= e(FILTROS_COBRANZA[$filtro]) ?><?php if ($deudas): ?> <span class="total"><span data-total-n><?= count($deudas) ?></span> · <b><?= pesos(array_sum(array_map(fn($d) => (int)$d['saldo_centavos'], $deudas))) ?></b></span><?php endif ?></h2>
  <?php if ($conteo['activas'] > 1): ?><p class="recordar-fila"><a class="recordar-todos" href="index.php?recordatorios"><?= icono('campana') ?>Recordar a todos por WhatsApp</a></p><?php endif ?>
  <form method="get" class="fila" role="search"><input type="search" name="q" placeholder="Buscar cliente" aria-label="Buscar cliente o concepto" value="<?= e($q) ?>" maxlength="100" data-buscar><?php if ($filtro !== 'activas'): ?><input type="hidden" name="f" value="<?= e($filtro) ?>"><?php endif ?><button aria-label="Buscar"><?= icono('buscar') ?><span>Buscar</span></button></form>
  <nav class="chips" aria-label="Filtrar por estado">
    <?php foreach (FILTROS_COBRANZA as $clave => $nombre): ?><a class="chip<?= $clave === $filtro ? ' activo' : '' ?>" href="index.php?<?= e(http_build_query(array_filter(['f' => $clave === 'activas' ? '' : $clave, 'q' => $q]))) ?>"<?= $clave === $filtro ? ' aria-current="true"' : '' ?>><?= e($nombre) ?> <small><?= (int)$conteo[$clave] ?></small></a><?php endforeach ?>
  </nav>
  <?php if ($q !== '' || $filtro !== 'activas'): ?><p class="sutil"><a href="index.php">Quitar filtros</a></p><?php endif ?>
  <p class="vacio" data-sin-resultados<?= $deudas ? ' hidden' : '' ?>><?= $q !== '' || $filtro !== 'activas' ? 'Ninguna deuda coincide con el filtro.' : 'No hay deudas pendientes.' ?></p>
  <?php foreach ($deudas as $d): ?>
    <?php require __DIR__ . '/vista-deuda.php'; ?>
  <?php endforeach ?>
  </section>
  <?php if ($demo): ?><details class="laboratorio">
    <summary><?= icono('matraz') ?><span><b>Pruebas técnicas</b><small>Casos borde del webhook de pey: pago repetido, tardío y firma falsa</small></span></summary>
    <p><small>Solo en el demo. Cada botón crea una deuda y un cobro de prueba en tu demo y envía webhooks firmados (o con una firma falsa) por el mismo código que usa el servidor real. Al terminar verás el resultado y la bitácora.</small></p>
    <?php foreach (['normal' => 'Pago aceptado y abonado una vez.', 'duplicado' => 'El mismo webhook llega dos veces: solo se abona una.', 'tardio' => 'El cobro vence y después llega el pago: se abona y se marca tardío.', 'firma' => 'Webhook con firma falsa: se rechaza con 401 sin tocar saldos.'] as $k => $desc): ?>
      <form method="post" class="caso"><?= campo('caso_borde', ['caso' => $k]) ?><button class="sec"><?= e(CASOS_BORDE[$k][0]) ?></button><small><?= e($desc) ?></small></form>
    <?php endforeach ?>
  </details><?php endif ?>
  </div></div>
<?php endif ?>
</main>
<?php if (!$dentro || $registro): ?><footer class="pie-legal"><a href="privacidad.php">Privacidad</a> · <a href="terminos.php">Términos</a></footer><?php endif ?>
<?php if ($dentro && !$registro && !$fatal): ?>
<nav class="barra-inferior" aria-label="Accesos rápidos">
  <a href="index.php"<?= $actual('inicio') ?>><?= icono('casa') ?><span>Inicio</span></a>
  <a href="index.php?clientes"<?= $actual('clientes') ?>><?= icono('usuario') ?><span>Clientes</span></a>
  <a class="boton-nueva" href="index.php#nueva" data-nueva><?= icono('mas') ?><span>Nueva</span></a>
  <a href="index.php?historial"<?= $actual('historial') ?>><?= icono('lista') ?><span>Historial</span></a>
  <a href="index.php?recordatorios"<?= $actual('recordatorios') ?>><?= icono('campana') ?><span>Recordar</span></a>
</nav>
<?php endif ?>
<?php foreach (['qrcode', 'qr', 'copiar', 'compartir', 'estado', 'bitacora', 'cobranza', 'interfaz', 'panel'] as $js): ?>
<script src="<?= e(asset("$js.js")) ?>" defer></script>
<?php endforeach ?>
</body>
</html>
