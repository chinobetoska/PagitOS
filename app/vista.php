<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PagitOS</title>
<meta name="theme-color" content="#1e1b6e">
<link rel="stylesheet" href="assets/estilo.css">
</head>
<body>
<?php // Monto con signo y centavos atenuados; pesos() solo produce digitos, comas, punto y signo, asi que es HTML seguro.
$cifra = static function ($c): string { $t = pesos((int)$c); $p = strrpos($t, '.'); return '<span class="cifra"><span class="signo">$</span>' . substr($t, 1, $p - 1) . '<span class="cent">' . substr($t, $p) . '</span></span>'; }; ?>
<header><b>🦎 PagitOS<?php if ($dentro): ?> <small class="negocio">· <?= e($negocio) ?></small><?php endif ?></b><?php if ($dentro): ?><form method="post"><?= campo('salir') ?><button class="liga"><?= $demo ? 'Salir del demo' : 'Salir' ?></button></form><?php endif ?></header>
<?php if ($demo): ?><p class="sim">Demo con datos ficticios: no se mueve dinero real</p>
<?php elseif ($sim): ?><p class="sim">Modo simulado: no se mueve dinero real</p><?php endif ?>
<main>
<?php if ($aviso): ?><p class="aviso" role="status"><?= e($aviso) ?></p><?php endif ?>
<?php if (!$dentro): ?>
  <section><h1>Entrar</h1>
  <form method="post"><?= campo('entrar') ?>
    <label>Clave<input type="password" name="clave" required autocomplete="current-password"></label>
    <button>Entrar</button>
  </form></section>
  <?php if (!empty($cfg['demo'])): ?><section class="centro">
    <h2>¿Eres juez o quieres conocerlo?</h2>
    <p>Entra a una tiendita de ejemplo con clientes y deudas ya cargados. Sin registro y sin dinero real.</p>
    <form method="post"><?= campo('demo') ?><button class="sec">Probar demo</button></form>
  </section><?php endif ?>
<?php elseif ($fatal): ?>
  <p class="aviso"><?= e($fatal) ?></p>
<?php elseif ($borrar): ?>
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
  <section class="centro">
    <h2>¿Cancelar este cobro?</h2>
    <p><?= e($cancelar['cliente']) ?> · <?= e($cancelar['concepto']) ?></p>
    <p class="etiqueta-monto">Monto del cobro</p>
    <div class="monto"><?= $cifra($cancelar['monto_centavos']) ?></div>
    <p>Se libera el saldo apartado. Si el cliente todavía paga el QR o el link, el pago sí se abonará.</p>
    <form method="post"><?= campo('cancelar_cobro', ['cobro_id' => $cancelar['codigo']]) ?><button class="peligro">Sí, cancelar cobro</button></form>
    <p class="acciones"><a class="volver" href="index.php?cobro=<?= e($cancelar['codigo']) ?>">No, volver</a></p>
  </section>
<?php elseif ($cobro): ?>
  <?php [$etiqueta, $clase, $qrVivo, $linkVivo] = estadoVisible($cobro);
    $reintentable = in_array($cobro['estado'], ['pendiente', 'expirado', 'cancelado'], true) && $cobro['saldo_centavos'] > 0; ?>
  <section class="centro cobro estado-<?= e($cobro['estado']) ?>"<?= $cobro['estado'] === 'pendiente' ? ' data-vigilar="' . e($cobro['codigo']) . '"' : '' ?>>
    <ol class="pasos" data-pasos data-fase="<?= e($cobro['estado']) ?>" aria-label="Avance del cobro">
      <li>Preparado</li><li>Esperando pago</li><li data-paso-final><?= $cobro['estado'] === 'expirado' ? 'Vencido' : ($cobro['estado'] === 'cancelado' ? 'Cancelado' : 'Pagado') ?></li>
    </ol>
    <p class="quien"><b><?= e($cobro['cliente']) ?></b><br><small><?= e($cobro['concepto']) ?></small></p>
    <p class="etiqueta-monto">Monto a cobrar</p>
    <div class="monto"><?= $cifra($cobro['monto_centavos']) ?></div>
    <p class="meta"><span class="estado <?= e($clase) ?>" data-estado-etiqueta><?= e($etiqueta) ?></span> <small class="cuenta" data-cuenta></small></p>
    <?php if (!empty($cobro['cobro_id'])): ?><p class="folio">Folio PG-<?= str_pad((string)(int)$cobro['cobro_id'], 6, '0', STR_PAD_LEFT) ?></p><?php endif ?>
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
        <button type="button" class="sec" data-compartir-qr data-texto="<?= e('Paga ' . pesos($cobro['monto_centavos']) . ' escaneando este QR con la app de tu banco (CoDi). Vence en 10 minutos.') ?>">Compartir QR por WhatsApp</button>
      <?php elseif (!empty($imagen)): ?><img class="qrimg" width="240" height="240" alt="QR CoDi" src="data:image/png;base64,<?= e(preg_replace('/^data:[^,]*,/', '', $imagen)) ?>"><p class="guia">Escanéalo desde la app de tu banco (vence en 10 min). Sin comisión.</p>
      <?php else: ?><p>No llegó la imagen del QR.</p><?php endif ?>
      </div>
      <?php if (!$sim && !empty($cobro['link_url']) && $linkVivo): ?>
        <div class="enlace-caja">
        <p class="metodo"><span>Link de pago</span> o comparte</p>
        <p class="enlace"><?= e($cobro['link_url']) ?></p>
        <button type="button" class="sec" data-copiar="<?= e($cobro['link_url']) ?>">Copiar link</button>
        <a class="boton wa" href="https://wa.me/?text=<?= rawurlencode('Hola, te comparto tu link para pagar ' . pesos($cobro['monto_centavos']) . ': ' . $cobro['link_url']) ?>" target="_blank" rel="noopener">Enviar por WhatsApp</a>
        <p><small>El link se paga desde el navegador y pey suma una comisión que paga el cliente (en una prueba, $2.50 por $0.01). Dura 24 h.</small></p>
        </div>
      <?php endif ?>
      <?php if (!$sim): ?><p class="sutil"><a href="index.php?cobro=<?= e($cobro['codigo']) ?>">Actualizar estado</a></p><?php endif ?>
      <?php if ($sim): ?><form method="post" class="panel-demo"><?= campo('simular', ['cobro_id' => $cobro['codigo']]) ?><p><b>Modo demo</b><br><small>Simula que el cliente ya pagó para ver el flujo completo.</small></p><button class="grande">Simular pago</button></form><?php endif ?>
      </div>
      <div data-resultado role="status" aria-live="polite" hidden></div>
    <?php elseif ($cobro['estado'] === 'expirado'): ?>
      <p class="aviso">Este cobro venció sin pago y su monto volvió al saldo de la deuda. Si el cliente aún paga, se abonará igual.</p>
    <?php elseif ($cobro['estado'] === 'cancelado'): ?>
      <p class="aviso">Este cobro fue cancelado. Si el cliente aún paga, se abonará igual.</p>
    <?php else: ?>
      <div class="exito">
      <p class="check" aria-hidden="true">✓</p>
      <p><b>Pago registrado</b><?= !empty($cobro['pago_tardio']) ? ' <small>(llegó después del vencimiento)</small>' : '' ?><br><?= $cobro['saldo_centavos'] > 0 ? 'Saldo restante: <b>' . pesos($cobro['saldo_centavos']) . '</b>' : '<b>Deuda liquidada</b>' ?></p>
      <?php if (!empty($cobro['recibo'])): ?>
        <a class="boton wa" href="<?= e(whatsapp(mensajeRecibo($cobro, $negocio, $cobro['recibo']))) ?>" target="_blank" rel="noopener">Enviar comprobante por WhatsApp</a>
        <a class="boton ver" href="<?= e($cobro['recibo']) ?>" target="_blank" rel="noopener">Ver comprobante</a>
        <button type="button" class="sec" data-copiar="<?= e($cobro['recibo']) ?>">Copiar link del comprobante</button>
      <?php endif ?>
      </div>
    <?php endif ?>
    <?php if ($reintentable): ?>
      <?php $formReintento = '<form method="post" class="reintento">' . campo('preparar', ['deuda_id' => $cobro['deuda_id'], 'monto' => number_format(min($cobro['monto_centavos'], $cobro['saldo_centavos']) / 100, 2, '.', '')]) . '<button class="grande">Preparar de nuevo por ' . pesos(min($cobro['monto_centavos'], $cobro['saldo_centavos'])) . '</button></form>'; ?>
      <?php if ($cobro['estado'] === 'pendiente'): ?><template id="reintentar"><?= $formReintento ?></template>
      <?php else: ?><?= $formReintento ?><?php endif ?>
    <?php endif ?>
    <?php if (in_array($cobro['estado'], ['preparado', 'pendiente'], true)): ?><p class="acciones" data-solo-pendiente><a class="cancelar" href="index.php?cancelar=<?= e($cobro['codigo']) ?>">Cancelar cobro</a></p><?php endif ?>
    <p class="acciones"><a class="volver" href="index.php">← Volver</a></p>
  </section>
<?php else: ?>
  <section><h2>Nueva deuda o venta</h2>
  <form method="post"><?= campo('registrar') ?>
    <label>Cliente<input name="cliente" maxlength="100" required></label>
    <label>Concepto<input name="concepto" maxlength="200" required></label>
    <label>Monto (MXN)<input name="monto" inputmode="decimal" placeholder="80.00" required></label>
    <button>Guardar</button>
  </form></section>
  <section><h2>Por cobrar<?php if ($deudas): ?> <span class="total"><?= count($deudas) ?> · <b><?= pesos(array_sum(array_map(fn($d) => (int)$d['saldo_centavos'], $deudas))) ?></b></span><?php endif ?></h2>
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
<script src="assets/estado.js" defer></script>
</body>
</html>
