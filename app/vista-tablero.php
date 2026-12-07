<?php
// Parte de la pantalla principal: aviso de modo simulado y tablero del negocio.
// La incluye vista.php; usa $tablero, $sim, $demo y $negocio de index.php.
?>
<?php if ($sim && !$demo): ?>
  <section class="modo-prueba" role="note">
    <h2>Tu negocio está en modo de prueba</h2>
    <p>Los cobros de <b><?= e($negocio) ?></b> son simulados: puedes registrar deudas, generar cobros y marcarlos como pagados, pero no se mueve dinero real.</p>
    <details><summary>¿Cómo activo los cobros reales?</summary>
    <p><small>Los cobros reales con CoDi se activan cuando tu negocio conecta su propia cuenta de pey. Así el dinero siempre llega directo a tu cuenta y nunca a la de alguien más.</small></p></details>
  </section>
<?php endif ?>
<?php if (!empty($tablero)): ?>
  <section class="tablero" aria-label="Resumen del negocio">
    <div class="cifras">
      <div><small>Por cobrar</small><strong><?= pesos($tablero['por_cobrar_centavos']) ?></strong><small><?= (int)$tablero['clientes'] ?> cliente<?= (int)$tablero['clientes'] === 1 ? '' : 's' ?></small></div>
      <div><small>Cobrado hoy</small><strong><?= pesos($tablero['cobrado_hoy_centavos']) ?></strong><small><?= (int)$tablero['pagos_hoy'] ?> pago<?= (int)$tablero['pagos_hoy'] === 1 ? '' : 's' ?></small></div>
    </div>
    <?php if ($tablero['top']): ?>
      <h2>Quién debe más</h2>
      <ol class="top">
      <?php foreach ($tablero['top'] as $t): ?>
        <li><a href="index.php?q=<?= e(rawurlencode($t['cliente'])) ?>"><?= e($t['cliente']) ?></a><?php if ($t['deudas'] > 1): ?> <small>(<?= (int)$t['deudas'] ?> deudas)</small><?php endif ?><strong><?= pesos($t['saldo_centavos']) ?></strong></li>
      <?php endforeach ?>
      </ol>
    <?php else: ?><p class="vacio">Nadie te debe. ¡Todo cobrado!</p><?php endif ?>
  </section>
<?php endif ?>
