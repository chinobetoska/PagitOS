<?php
// COMPROBANTE PUBLICO: lo abre el cliente desde WhatsApp. Solo con el codigo firmado; no requiere sesion.
require __DIR__ . '/app/conexion/Conexion.php';
require __DIR__ . '/app/datos/RepositorioSql.php';
require __DIR__ . '/app/tools.php';
require __DIR__ . '/app/web.php';
require __DIR__ . '/app/demo.php';

header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; frame-ancestors 'none'; form-action 'none'");

$ruta = getenv('PAGITOS_CONFIG') ?: __DIR__ . '/app/config.php';
if (!is_file($ruta)) { http_response_code(503); exit('PagitOS: falta app/config.php'); }
$cfg = require $ruta;

$g = fn(string $k): string => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
$demo = $g('d') !== '' ? $g('d') : null;
$r = null; $error = null; $tardio = false; $enlace = '';
try {
    if ($demo !== null && !Demo::valido($demo)) throw new ErrorNegocio('No encontrado');
    $id = idDeCodigo(tipoRecibo($demo), $g('c'), (string)($cfg['app_key'] ?? ''));
    $repo = $demo ? (Demo::abrir($demo) ?? throw new ErrorNegocio('Este comprobante de demo ya expiró')) : Conexion::repositorio($cfg);
    $r = $repo->recibo($id) ?? throw new ErrorNegocio('No encontrado');
    if ((int)$r['pagado_centavos'] <= 0) throw new ErrorNegocio($r['estado'] === 'cancelado' && esEfectivo(cobro($repo, $id))
        ? 'Este comprobante fue anulado: el negocio corrigió un pago en efectivo registrado por error.'
        : 'Este cobro todavía no tiene un pago registrado');
    $tardio = (int)(cobro($repo, $id)['pago_tardio'] ?? 0) === 1; // el pago llego despues de vencer o cancelarse el cobro
    $enlace = urlRecibo($cfg, $id, $demo);
} catch (ErrorNegocio $x) {
    http_response_code(404); $error = $x->getMessage() === 'No encontrado' ? 'No encontramos este comprobante. Revisa que el link esté completo.' : $x->getMessage();
} catch (Throwable $x) {
    error_log('recibo: ' . $x->getMessage());
    http_response_code(500); $error = 'No se pudo consultar el comprobante, intenta más tarde.';
}
$negocio = $demo ? Demo::NEGOCIO : (string)(($r['negocio'] ?? '') ?: ($cfg['negocio'] ?? 'PagitOS'));
$forma = formaDePago($r['transaccion'] ?? null);
$simulado = $demo || $forma === 'simulado';
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<?php $ogTitulo = $r ? 'Comprobante de pago · ' . $negocio : 'Comprobante de pago · PagitOS';
$ogDesc = $r ? 'Pago recibido por ' . pesos($r['pagado_centavos']) . ' · ' . ($r['saldo_centavos'] > 0 ? 'Saldo pendiente: ' . pesos($r['saldo_centavos']) : 'Cuenta liquidada') . ' · Comprobante digital emitido por PagitOS.' : 'Comprobante digital de pago emitido por PagitOS.';
// Monto con signo y centavos atenuados (pesos() solo produce digitos, comas, punto y signo)
$cifra = static function ($c): string { $t = pesos((int)$c); $p = strrpos($t, '.'); return '<span class="cifra"><span class="signo">$</span>' . substr($t, 1, $p - 1) . '<span class="cent">' . substr($t, $p) . '</span></span>'; }; ?>
<title><?= e($ogTitulo) ?></title>
<meta name="description" content="<?= e($ogDesc) ?>">
<meta property="og:title" content="<?= e($ogTitulo) ?>">
<meta property="og:description" content="<?= e($ogDesc) ?>">
<meta name="theme-color" content="<?= $r ? '#059669' : '#0b1f44' ?>">
<?php $sinOg = true; require __DIR__ . '/app/cabeza.php'; ?>
<meta property="og:type" content="website">
<meta property="og:site_name" content="PagitOS">
<meta property="og:locale" content="es_MX">
<link rel="stylesheet" href="<?= e(asset('estilo.css')) ?>">
</head>
<body>
<a class="saltar" href="#contenido">Saltar al contenido</a>
<header><b><span class="sello-marca"><img class="logo" src="assets/mascota.svg" alt="" width="32" height="32">PagitOS</span></b><small class="negocio">Comprobante digital</small></header>
<?php if ($r && $simulado): ?><aside aria-label="Comprobante de prueba"><p class="sim">Comprobante de prueba: este pago fue simulado</p></aside><?php endif ?>
<main id="contenido">
<p class="migas noimprimir" data-solo-con-historial hidden><a href="#" data-atras><?= icono('flecha') ?>Volver</a></p>
<?php if ($error): ?>
  <section class="centro"><h1>Comprobante</h1><p class="aviso"><?= e($error) ?></p></section>
<?php else: ?>
  <?php $folio = 'PG-' . str_pad((string)(int)$r['cobro_id'], 6, '0', STR_PAD_LEFT); $debe = $r['saldo_centavos'] > 0; ?>
  <section class="recibo" aria-labelledby="recibo-titulo">
    <div class="tope">
      <p class="marca">PagitOS · Comprobante <?= e($folio) ?></p>
      <p class="ok" aria-hidden="true">✓</p>
      <h1 id="recibo-titulo">Pago recibido</h1>
      <p class="negocio-recibo"><?= e($negocio) ?></p>
    </div>
    <div class="cuerpo">
      <p class="etiqueta-monto">Monto pagado</p>
      <div class="monto"><?= $cifra($r['pagado_centavos']) ?></div>
      <div class="liquidacion<?= $debe ? ' debe' : '' ?>">
        <p class="sello<?= $debe ? ' debe' : '' ?>"><?= $debe ? 'Abono parcial' : '✓ Cuenta liquidada' ?></p>
        <p class="restante"><?= $debe ? 'Saldo restante: <b>' . pesos($r['saldo_centavos']) . '</b>' : 'No queda saldo pendiente' ?></p>
      </div>
      <?php if ($tardio): ?><p class="aviso-tardio"><b>Pago tardío.</b> Se recibió después de que el cobro venció o se canceló; el monto se abonó igual a la cuenta.</p><?php endif ?>
      <dl class="desglose">
        <?php if ((int)$r['monto_centavos'] > 0 && (int)$r['monto_centavos'] !== (int)$r['pagado_centavos']): ?><div><dt>Monto del cobro</dt><dd><?= pesos($r['monto_centavos']) ?></dd></div><?php endif ?>
        <div><dt>Pagado en este comprobante</dt><dd><?= pesos($r['pagado_centavos']) ?></dd></div>
        <div class="saldo<?= $debe ? '' : ' cero' ?>"><dt>Saldo pendiente</dt><dd><?= pesos(max(0, (int)$r['saldo_centavos'])) ?></dd></div>
      </dl>
      <dl class="detalle">
        <dt>Cliente</dt><dd><?= e($r['cliente']) ?></dd>
        <dt>Concepto</dt><dd><?= e($r['concepto']) ?></dd>
        <dt>Fecha</dt><dd><?= e(fechaMx($r['pagado_en'])) ?></dd>
        <dt>Folio</dt><dd class="folio-num"><?= e($folio) ?></dd>
        <dt>Estado</dt><dd><?= $debe ? 'Abono parcial' : 'Liquidada' ?><?= $tardio ? ' · pago tardío' : '' ?></dd>
        <dt>Forma de pago</dt><dd><?= e($forma === 'efectivo' ? 'Efectivo' : 'CoDi / transferencia (pey)') ?></dd>
        <?php if (!$simulado && $forma === 'pey'): ?><dt>Referencia</dt><dd class="folio-num"><?= e($r['transaccion']) ?></dd><?php endif ?>
      </dl>
      <div class="acciones-recibo noimprimir">
        <button type="button" class="sec" data-copiar="<?= e($folio) ?>" data-copiar-que="el folio">Copiar folio</button>
        <button type="button" class="sec" data-copiar="<?= e($enlace) ?>" data-copiar-que="el enlace">Copiar enlace</button>
        <button type="button" class="sec" data-imprimir>Guardar o imprimir</button>
      </div>
      <p class="pie">Comprobante emitido por PagitOS. No es un comprobante fiscal (CFDI).</p>
      <p class="pie solo-imprimir">Consultado el <?= e(fechaMx(gmdate('Y-m-d H:i:s'))) ?></p>
    </div>
  </section>
<?php endif ?>
</main>
<script src="<?= e(asset('copiar.js')) ?>" defer></script>
<script src="<?= e(asset('recibo.js')) ?>" defer></script>
</body>
</html>
