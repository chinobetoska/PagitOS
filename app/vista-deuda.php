<?php
// Una deuda en la lista de cobranza o en la ficha del cliente. Usa $d (de buscarDeudas, con tipo y codigo),
// $negocio y $etiquetasTipo. Con $sinNombre = true (ficha del cliente) no repite el nombre.
?>
    <article data-tipo="<?= e($d['tipo']) ?>" data-texto="<?= e($d['cliente'] . ' ' . $d['concepto']) ?>">
      <div class="linea"><span><?php if (empty($sinNombre)): ?><a class="nombre" href="index.php?cliente=<?= e(rawurlencode($d['cliente'])) ?>"><b><?= e($d['cliente']) ?></b></a><br><?php endif ?><small><?= e($d['concepto']) ?></small><br><span class="badge-tipo <?= e($d['tipo']) ?>"><?= e($etiquetasTipo[$d['tipo']]) ?></span><?php if ($d['tipo'] !== 'liquidada' && ($ev = etiquetaVence($d['vence'] ?? null))): ?> <span class="vence <?= e($ev[1]) ?>"><?= icono('reloj') ?><?= e($ev[0]) ?></span><?php endif ?></span>
        <strong><?= pesos($d['saldo_centavos']) ?><?php if ($d['tipo'] === 'parcial' || $d['tipo'] === 'reserva'): ?><br><small class="de-total">de <?= pesos($d['monto_original_centavos']) ?></small><?php endif ?></strong></div>
      <?php if ($d['apartado_centavos'] > 0 && $d['disponible_centavos'] > 0): ?><p class="apartado"><small>Apartado en un cobro vigente: <b><?= pesos($d['apartado_centavos']) ?></b> · libre para cobrar: <b><?= pesos($d['disponible_centavos']) ?></b></small></p><?php endif ?>
      <?php if ($d['tipo'] !== 'liquidada' && $d['disponible_centavos'] > 0): ?>
      <form method="post" class="fila cobrar-fila"><?= campo('preparar', ['deuda_id' => $d['deuda_id']]) ?>
        <input name="monto" inputmode="decimal" aria-label="Monto a cobrar a <?= e($d['cliente']) ?>" pattern="\s*\d{1,6}([.,]\d{1,2})?\s*" title="Solo números, con hasta 2 decimales. Ej. 80 o 80.50" value="<?= e(number_format($d['disponible_centavos'] / 100, 2, '.', '')) ?>" required><button><?= icono('qr') ?>Cobrar</button>
      </form>
      <?php elseif ($d['tipo'] !== 'liquidada'): ?><p class="apartado"><small>Todo el saldo está apartado en un cobro vigente. Revísalo en “Cobros recientes” o cancélalo para cobrar de nuevo.</small></p><?php endif ?>
      <div class="acciones-deuda">
        <?php if ($d['tipo'] !== 'liquidada'): ?><a class="accion wa" href="<?= e(whatsapp(mensajeRecordatorio($d['cliente'], (int)$d['saldo_centavos'], $negocio, [$d['concepto']], $d['vence'] ?? null), $d['telefono'] ?? null)) ?>" target="_blank" rel="noopener" title="Recordar por WhatsApp"><?= icono('whatsapp') ?><span>Recordar</span></a><a class="accion efectivo" href="index.php?efectivo=<?= e($d['codigo']) ?>" title="Registrar pago en efectivo"><?= icono('billete') ?><span>Efectivo</span></a><?php endif ?>
        <details class="mas-acciones" data-mas>
          <summary class="accion" aria-label="Más acciones para <?= e($d['cliente']) ?>"><?= icono('puntos') ?><span>Más</span></summary>
          <div class="menu-mas"><a class="editar" href="index.php?editar=<?= e($d['codigo']) ?>"><?= icono('lapiz') ?>Editar deuda</a><a class="peligro" href="index.php?borrar=<?= e($d['codigo']) ?>"><?= icono('basura') ?>Borrar deuda</a></div>
        </details>
      </div>
    </article>
