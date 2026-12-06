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
$r = null; $error = null;
try {
    if ($demo !== null && !Demo::valido($demo)) throw new ErrorNegocio('No encontrado');
    $id = idDeCodigo(tipoRecibo($demo), $g('c'), (string)($cfg['app_key'] ?? ''));
    $repo = $demo ? (Demo::abrir($demo) ?? throw new ErrorNegocio('Este comprobante de demo ya expiró')) : new RepositorioSql(Conexion::abrir($cfg));
    $r = $repo->recibo($id) ?? throw new ErrorNegocio('No encontrado');
    if ((int)$r['pagado_centavos'] <= 0) throw new ErrorNegocio('Este cobro todavía no tiene un pago registrado');
} catch (ErrorNegocio $x) {
    http_response_code(404); $error = $x->getMessage() === 'No encontrado' ? 'No encontramos este comprobante. Revisa que el link esté completo.' : $x->getMessage();
} catch (Throwable $x) {
    error_log('recibo: ' . $x->getMessage());
    http_response_code(500); $error = 'No se pudo consultar el comprobante, intenta más tarde.';
}
$negocio = $demo ? Demo::NEGOCIO : (string)($cfg['negocio'] ?? 'Mi negocio');
$simulado = $demo || str_starts_with((string)($r['transaccion'] ?? ''), 'SIM-');
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Comprobante de pago · <?= e($negocio) ?></title>
<?php $ogTitulo = $r ? 'Comprobante de pago · ' . $negocio : 'Comprobante de pago · PagitOS';
$ogDesc = $r ? 'Pago recibido por ' . pesos($r['pagado_centavos']) . ' · ' . ($r['saldo_centavos'] > 0 ? 'Saldo pendiente: ' . pesos($r['saldo_centavos']) : 'Cuenta liquidada') . ' · Comprobante digital emitido por PagitOS.' : 'Comprobante digital de pago emitido por PagitOS.'; ?>
<meta property="og:type" content="website">
<meta property="og:site_name" content="PagitOS">
<meta property="og:title" content="<?= e($ogTitulo) ?>">
<meta property="og:description" content="<?= e($ogDesc) ?>">
<meta name="description" content="<?= e($ogDesc) ?>">
<meta name="theme-color" content="#1f8f4e">
<link rel="stylesheet" href="assets/estilo.css">
</head>
<body>
<header><b>🦎 PagitOS</b></header>
<?php if ($r && $simulado): ?><p class="sim">Comprobante de prueba: este pago fue simulado</p><?php endif ?>
<main>
<?php if ($error): ?>
  <section class="centro"><h2>Comprobante</h2><p><?= e($error) ?></p></section>
<?php else: ?>
  <section class="recibo">
    <div class="tope">
      <p class="ok" aria-hidden="true">✓</p>
      <h1>Pago recibido</h1>
      <p><?= e($negocio) ?></p>
    </div>
    <div class="cuerpo">
    <div class="monto"><?= pesos($r['pagado_centavos']) ?></div>
    <p><span class="sello<?= $r['saldo_centavos'] > 0 ? ' debe' : '' ?>"><?= $r['saldo_centavos'] > 0 ? 'Saldo pendiente: ' . pesos($r['saldo_centavos']) : 'Cuenta liquidada' ?></span></p>
    <dl>
      <dt>Cliente</dt><dd><?= e($r['cliente']) ?></dd>
      <dt>Concepto</dt><dd><?= e($r['concepto']) ?></dd>
      <dt>Fecha</dt><dd><?= e(fechaMx($r['pagado_en'])) ?></dd>
      <dt>Folio</dt><dd>PG-<?= str_pad((string)(int)$r['cobro_id'], 6, '0', STR_PAD_LEFT) ?></dd>
      <dt>Forma de pago</dt><dd>CoDi / transferencia (pey)</dd>
      <?php if (!$simulado && !empty($r['transaccion'])): ?><dt>Referencia</dt><dd><?= e($r['transaccion']) ?></dd><?php endif ?>
    </dl>
    <button type="button" class="sec noimprimir" data-imprimir>Guardar o imprimir</button>
    <p class="pie">Comprobante emitido por PagitOS. No es un comprobante fiscal (CFDI).</p>
    </div>
  </section>
<?php endif ?>
</main>
<script src="assets/recibo.js" defer></script>
</body>
</html>
