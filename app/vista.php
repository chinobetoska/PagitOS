<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#0b1f44">
<title>PagitOS</title>
<link rel="stylesheet" href="assets/estilo.css?v=2">
<link rel="stylesheet" href="assets/tablero.css?v=1">
</head>
<body>
<header><b>🦎 PagitOS<?php if ($dentro): ?> <small class="negocio"><?= e($negocio) ?></small><?php endif ?></b><?php if ($dentro): ?><span class="menu"><a href="index.php?claude">Claude</a><form method="post"><?= campo('salir') ?><button class="liga"><?= $demo ? 'Salir del demo' : 'Salir' ?></button></form></span><?php endif ?></header>
<?php if ($demo): ?><p class="sim">Demo con datos ficticios: no se mueve dinero real</p>
<?php elseif ($sim): ?><p class="sim">Modo simulado: no se mueve dinero real</p><?php endif ?>
<main>
<?php if ($aviso): ?><p class="aviso" role="status"><?= e($aviso) ?></p><?php endif ?>
<?php if ($registro): ?>
  <section><h1>Registra tu negocio en 30 segundos</h1>
  <p><small>Gratis. Solo 3 datos. Cada negocio ve solo sus propias deudas y cobros.</small></p>
  <form method="post"><?= campo('registro') ?>
    <label>Nombre del negocio<input name="nombre" maxlength="100" required autocomplete="organization" placeholder="Abarrotes Lupita"></label>
    <label>Correo<input type="email" name="correo" maxlength="190" required autocomplete="email"></label>
    <label>Clave (mínimo 8 caracteres)<input type="password" name="clave" minlength="8" required autocomplete="new-password"></label>
    <button>Crear mi cuenta</button>
  </form>
  <p><small>Tu negocio empieza en modo de prueba: te dejamos un cliente y un cobro de prueba para que veas cómo funciona, sin mover dinero real. Los cobros reales se activan cuando conectas tu propia cuenta de pey.</small></p>
  <p class="centro"><a href="index.php">Ya tengo cuenta, entrar</a></p></section>
<?php elseif (!$dentro): ?>
  <section><h1>Entrar</h1>
  <form method="post"><?= campo('entrar') ?>
    <label>Correo<input type="email" name="correo" maxlength="190" required autocomplete="email"></label>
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
  <p class="aviso"><?= e($fatal) ?></p>
<?php elseif ($claude): ?>
  <section><h2>Conectar con Claude</h2>
  <?php if ($demo): ?><p>En el demo no se crean tokens. Con tu propia cuenta puedes conectar PagitOS a Claude para registrar deudas y preparar cobros platicando.</p>
  <?php else: ?>
    <p><b>Claude en el navegador o el celular:</b> en Configuración → Conectores agrega un conector personalizado con esta URL y entra con tu correo y clave.</p>
    <p class="enlace"><b><?= e(urlBase($cfg)) ?>/mcp.php</b></p>
    <button type="button" class="sec" data-copiar="<?= e(urlBase($cfg) . '/mcp.php') ?>">Copiar URL</button>
    <hr>
    <p><b>Claude Code u otros clientes:</b> crea un token y úsalo como <code>Authorization: Bearer TOKEN</code>.</p>
    <?php if ($tokenNuevo): ?><p class="aviso enlace"><b><?= e($tokenNuevo) ?></b></p>
      <button type="button" class="sec" data-copiar="<?= e($tokenNuevo) ?>">Copiar token</button><?php endif ?>
    <form method="post" class="fila"><?= campo('token_crear') ?><input name="nombre" maxlength="100" placeholder="Nombre, ej. Claude Code" aria-label="Nombre del token"><button>Crear token</button></form>
    <?php foreach ($tokens as $t): ?>
      <article class="linea"><span><?= e($t['nombre']) ?><br><small>Creado <?= e(fechaMx($t['creado'])) ?><?= $t['ultimo_uso'] ? ' · usado ' . e(fechaMx($t['ultimo_uso'])) : ' · sin usar' ?></small></span>
        <form method="post"><?= campo('token_revocar', ['token_id' => $t['id']]) ?><button class="liga peligro-txt">Revocar</button></form></article>
    <?php endforeach ?>
    <?php if (!$tokens): ?><p class="vacio">No tienes tokens activos.</p><?php endif ?>
  <?php endif ?>
  <p><a href="index.php">← Volver</a></p></section>
<?php elseif ($borrar): ?>
  <section class="centro">
    <h2>¿Borrar esta deuda?</h2>
    <p><b><?= e($borrar['cliente']) ?></b> · <?= e($borrar['concepto']) ?></p>
    <div class="monto"><?= pesos($borrar['saldo_centavos']) ?></div>
    <?php if ($borrar['pagos'] > 0): ?><p class="aviso">Tiene <?= (int)$borrar['pagos'] ?> pago(s) registrado(s) por <?= pesos($borrar['pagado_centavos']) ?>. Su registro también se borrará.</p><?php endif ?>
    <?php if ($borrar['pendientes'] > 0): ?><p class="aviso">Tiene <?= (int)$borrar['pendientes'] ?> cobro(s) pendiente(s). Si el cliente paga ese QR o link después, el pago no se podrá abonar y habrá que reembolsarlo en pey.</p><?php endif ?>
    <p>Esto no se puede deshacer.</p>
    <form method="post"><?= campo('borrar_deuda', ['deuda_id' => $borrar['codigo']]) ?><button class="peligro">Sí, borrar</button></form>
    <p><a href="index.php">No, volver</a></p>
  </section>
<?php elseif ($cancelar): ?>
  <section class="centro">
    <h2>¿Cancelar este cobro?</h2>
    <p><?= e($cancelar['cliente']) ?> · <?= e($cancelar['concepto']) ?></p>
    <div class="monto"><?= pesos($cancelar['monto_centavos']) ?></div>
    <p>Se libera el saldo apartado. Si el cliente todavía paga el QR o el link, el pago sí se abonará.</p>
    <form method="post"><?= campo('cancelar_cobro', ['cobro_id' => $cancelar['codigo']]) ?><button class="peligro">Sí, cancelar cobro</button></form>
    <p><a href="index.php?cobro=<?= e($cancelar['codigo']) ?>">No, volver</a></p>
  </section>
<?php elseif ($cobro): ?>
  <section class="centro">
    <p><?= e($cobro['cliente']) ?> · <?= e($cobro['concepto']) ?></p>
    <div class="monto"><?= pesos($cobro['monto_centavos']) ?></div>
    <?php [$etiqueta, $clase, $qrVivo, $linkVivo] = estadoVisible($cobro); ?>
    <p><span class="estado <?= e($clase) ?>"><?= e($etiqueta) ?></span></p>
    <?php if ($cobro['estado'] === 'preparado'): ?>
      <p>Revisa cliente y monto antes de generar el cobro.</p>
      <form method="post"><?= campo('confirmar', ['cobro_id' => $cobro['codigo']]) ?><button><?= $sim ? 'Confirmar cobro' : 'Generar QR y link de pago' ?></button></form>
    <?php elseif ($cobro['estado'] === 'pendiente'): ?>
      <?php if ($sim): ?><div class="qr">QR simulado<br><small><?= e($cobro['referencia']) ?></small></div>
      <?php elseif (!$qrVivo): ?><p class="aviso">El QR venció.<?= $linkVivo ? ' El link sigue activo.' : ' Cancela este cobro y genera uno nuevo.' ?></p>
      <?php elseif (!empty($imagen) && str_starts_with($imagen, 'qr:')): ?><img class="qrimg" data-qr="<?= e(substr($imagen, 3)) ?>" width="240" height="240" alt="QR CoDi"><p>Escanéalo desde la app de tu banco (vence en 10 min). Sin comisión.</p>
        <button type="button" class="sec" data-compartir-qr data-texto="<?= e('Paga ' . pesos($cobro['monto_centavos']) . ' escaneando este QR con la app de tu banco (CoDi). Vence en 10 minutos.') ?>">Compartir QR por WhatsApp</button>
      <?php elseif (!empty($imagen)): ?><img width="240" height="240" alt="QR CoDi" src="data:image/png;base64,<?= e(preg_replace('/^data:[^,]*,/', '', $imagen)) ?>"><p>Escanéalo desde la app de tu banco (vence en 10 min). Sin comisión.</p>
      <?php else: ?><p>No llegó la imagen del QR.</p><?php endif ?>
      <?php if (!$sim && !empty($cobro['link_url']) && $linkVivo): ?>
        <hr>
        <p><b>O comparte el link</b></p>
        <p class="enlace"><?= e($cobro['link_url']) ?></p>
        <button type="button" class="sec" data-copiar="<?= e($cobro['link_url']) ?>">Copiar link</button>
        <p><a href="https://wa.me/?text=<?= rawurlencode('Hola, te comparto tu link para pagar ' . pesos($cobro['monto_centavos']) . ': ' . $cobro['link_url']) ?>" target="_blank" rel="noopener">Enviar por WhatsApp</a></p>
        <p><small>El link se paga desde el navegador y pey suma una comisión que paga el cliente (en una prueba, $2.50 por $0.01). Dura 24 h.</small></p>
      <?php endif ?>
      <?php if (!$sim): ?><p><a href="index.php?cobro=<?= e($cobro['codigo']) ?>">Actualizar estado</a></p><?php endif ?>
      <?php if ($sim): ?><form method="post"><?= campo('simular', ['cobro_id' => $cobro['codigo']]) ?><button>Simular pago</button></form><?php endif ?>
    <?php else: ?>
      <p>✅ Pago registrado. <?= $cobro['saldo_centavos'] > 0 ? 'Saldo restante: <b>' . pesos($cobro['saldo_centavos']) . '</b>' : '<b>Deuda liquidada</b>' ?></p>
      <?php if (!empty($cobro['recibo'])): ?>
        <?php $msg = 'Hola ' . $cobro['cliente'] . ', recibimos tu pago de ' . pesos($cobro['monto_centavos']) . ' en ' . $negocio . '. '
          . ($cobro['saldo_centavos'] > 0 ? 'Te queda un saldo de ' . pesos($cobro['saldo_centavos']) . '. ' : 'Tu cuenta quedó liquidada. ¡Gracias! ')
          . 'Tu comprobante: ' . $cobro['recibo']; ?>
        <p><a class="boton" href="<?= e(whatsapp($msg)) ?>" target="_blank" rel="noopener">Enviar comprobante por WhatsApp</a></p>
        <button type="button" class="sec" data-copiar="<?= e($cobro['recibo']) ?>">Copiar link del comprobante</button>
        <p><a href="<?= e($cobro['recibo']) ?>" target="_blank" rel="noopener">Ver comprobante</a></p>
      <?php endif ?>
    <?php endif ?>
    <?php if (in_array($cobro['estado'], ['preparado', 'pendiente'], true)): ?><p><a href="index.php?cancelar=<?= e($cobro['codigo']) ?>">Cancelar cobro</a></p><?php endif ?>
    <p><a href="index.php">← Volver</a></p>
  </section>
<?php else: ?>
  <?php require __DIR__ . '/vista-tablero.php'; ?>
  <section><h2>Nueva deuda o venta</h2>
  <form method="post"><?= campo('registrar') ?>
    <label>Cliente<input name="cliente" maxlength="100" required></label>
    <label>Concepto<input name="concepto" maxlength="200" required></label>
    <label>Monto (MXN)<input name="monto" inputmode="decimal" placeholder="80.00" required></label>
    <button>Guardar</button>
  </form></section>
  <section><h2>Por cobrar</h2>
  <form method="get" class="fila"><input name="q" placeholder="Buscar cliente" value="<?= e($str($_GET, 'q')) ?>"><button>Buscar</button></form>
  <?php if (!$deudas): ?><p class="vacio">No hay deudas pendientes.</p><?php endif ?>
  <?php foreach ($deudas as $d): ?>
    <article>
      <div class="linea"><span><b><?= e($d['cliente']) ?></b><br><small><?= e($d['concepto']) ?></small></span><strong><?= pesos($d['saldo_centavos']) ?></strong></div>
      <p class="borrar"><a class="wa" href="<?= e(whatsapp('Hola ' . $d['cliente'] . ', te recuerdo que tienes un saldo pendiente de ' . pesos($d['saldo_centavos']) . ' en ' . $negocio . ' (' . $d['concepto'] . '). Si quieres te mando tu cobro CoDi para pagar desde la app de tu banco, sin comisión.')) ?>" target="_blank" rel="noopener">Recordar por WhatsApp</a> · <a href="index.php?borrar=<?= e($d['codigo']) ?>">Borrar deuda</a></p>
      <form method="post" class="fila"><?= campo('preparar', ['deuda_id' => $d['deuda_id']]) ?>
        <input name="monto" inputmode="decimal" aria-label="Monto a cobrar" value="<?= e(number_format($d['saldo_centavos'] / 100, 2, '.', '')) ?>" required><button>Cobrar</button>
      </form>
    </article>
  <?php endforeach ?>
  </section>
  <?php if ($recientes): ?><section><h2>Cobros recientes</h2>
  <?php foreach ($recientes as $c): ?>
    <a class="linea item" href="index.php?cobro=<?= e($c['codigo']) ?>"><span><?= e($c['cliente']) ?><br><?php [$et, $cl] = estadoVisible($c); ?><span class="estado <?= e($cl) ?>"><?= e($et) ?></span></span><strong><?= pesos($c['monto_centavos']) ?></strong></a>
  <?php endforeach ?></section><?php endif ?>
<?php endif ?>
</main>
<script src="assets/qrcode.js" defer></script>
<script src="assets/qr.js" defer></script>
<script src="assets/copiar.js" defer></script>
<script src="assets/compartir.js" defer></script>
</body>
</html>
