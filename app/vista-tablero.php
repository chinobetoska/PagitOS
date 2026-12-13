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
  <section class="tablero" aria-label="Resumen del negocio" data-panel>
    <div class="cifras">
      <div><small>Por cobrar</small><strong><?= pesos($tablero['por_cobrar_centavos']) ?></strong><small><?= (int)$tablero['clientes'] ?> cliente<?= (int)$tablero['clientes'] === 1 ? '' : 's' ?></small></div>
      <div><small>Cobrado hoy</small><strong><?= pesos($tablero['cobrado_hoy_centavos']) ?></strong><small><?= (int)$tablero['pagos_hoy'] ?> pago<?= (int)$tablero['pagos_hoy'] === 1 ? '' : 's' ?></small></div>
    </div>
    <?php if (!empty($grafica)): $maxG = max($grafica['maximo_centavos'], 1); ?>
      <div class="grafica" role="group" aria-labelledby="grafica-titulo">
        <div class="grafica-tope"><h2 id="grafica-titulo">Cobrado en los últimos 7 días</h2><b><?= pesos($grafica['total_centavos']) ?></b></div>
        <ol class="barras">
        <?php foreach ($grafica['dias'] as $g): $alto = $g['centavos'] > 0 ? max(5, (int)(round($g['centavos'] / $maxG * 20) * 5)) : 0; $etiqueta = ucfirst($g['dia']) . ' ' . $g['num'] . ': ' . pesos($g['centavos']) . ' (' . $g['pagos'] . ' pago' . ($g['pagos'] === 1 ? '' : 's') . ')'; ?>
          <li class="<?= $g['hoy'] ? 'hoy' : '' ?><?= $g['centavos'] === 0 ? ' cero' : '' ?>" tabindex="0" aria-label="<?= e($etiqueta) ?>">
            <span class="barra-zona"><?php if ($g['centavos'] > 0 && $g['centavos'] === $grafica['maximo_centavos']): ?><span class="valor-max"><?= pesos($g['centavos']) ?></span><?php endif ?><span class="barra a<?= (int)$alto ?>"></span></span>
            <span class="dia"><?= e($g['hoy'] ? 'hoy' : $g['dia']) ?></span>
            <span class="tip" aria-hidden="true"><?= e($etiqueta) ?></span>
          </li>
        <?php endforeach ?>
        </ol>
      </div>
    <?php endif ?>
    <?php if ($tablero['top']): ?>
      <h2>Quién debe más</h2>
      <ol class="top">
      <?php foreach ($tablero['top'] as $t): ?>
        <li><a href="index.php?cliente=<?= e(rawurlencode($t['cliente'])) ?>"><?= e($t['cliente']) ?></a><?php if ($t['deudas'] > 1): ?> <small>(<?= (int)$t['deudas'] ?> deudas)</small><?php endif ?><strong><?= pesos($t['saldo_centavos']) ?></strong></li>
      <?php endforeach ?>
      </ol>
      <p class="ver-todos"><a href="index.php?clientes">Ver todos los clientes</a></p>
    <?php else: ?><p class="vacio">Nadie te debe. ¡Todo cobrado!</p><?php endif ?>
  </section>
<?php endif ?>
