<?php
// ESTADO DE CUENTA PUBLICO: lo abre el cliente desde WhatsApp con la liga firmada que le manda el negocio.
// Muestra lo que debe y lo que ha pagado, y le deja generar su propio cobro CoDi. No requiere sesion.
require __DIR__ . '/app/conexion/Conexion.php';
require __DIR__ . '/app/datos/RepositorioSql.php';
require __DIR__ . '/app/datos/CuentasSql.php';
require __DIR__ . '/app/tools.php';
require __DIR__ . '/app/cuentas.php';
require __DIR__ . '/app/pey/Pey.php';
require __DIR__ . '/app/web.php';
require __DIR__ . '/app/demo.php';
require __DIR__ . '/app/reportes.php';

header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'");

$ruta = getenv('PAGITOS_CONFIG') ?: __DIR__ . '/app/config.php';
if (!is_file($ruta)) { http_response_code(503); exit('PagitOS: falta app/config.php'); }
$cfg = require $ruta;
$llave = (string)($cfg['app_key'] ?? '');

const CUENTA_PAGOS_POR_HORA = 12; // cobros que una liga puede generar por hora (cada uno llama a pey)
const CUENTA_PAGOS_POR_IP = 30;

$g = fn(array $a, string $k): string => is_string($a[$k] ?? null) ? $a[$k] : '';
$demo = $g($_GET, 'd') !== '' ? $g($_GET, 'd') : null;
$codigo = $g($_GET, 'c');
$ficha = null; $error = null; $negocio = 'PagitOS'; $sim = true; $cobro = null; $imagen = null; $aviso = null;
$url = fn(array $extra = []): string => 'cuenta.php?' . http_build_query(['c' => $codigo] + ($demo ? ['d' => $demo] : []) + $extra);
try {
    if ($demo !== null && !Demo::valido($demo)) throw new ErrorNegocio('No encontrado');
    [$negocioId, $nombre] = cuentaDeCodigo($cfg, $codigo, $demo);
    if ($demo) {
        $repo = Demo::abrir($demo) ?? throw new ErrorNegocio('Este estado de cuenta de demo ya expiró');
        $negocio = Demo::NEGOCIO;
    } else {
        $cuentas = Conexion::cuentas($cfg);
        $n = $cuentas->negocio($negocioId) ?? throw new ErrorNegocio('No encontrado');
        $negocio = (string)$n['nombre'];
        $sim = negocioSimulado($cfg, $n);
        $repo = Conexion::repositorio($cfg, negocio: $negocioId);
    }

    // Pagar una deuda: reusa el cobro vigente o genera uno nuevo por todo el saldo libre
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $deudaId = idDeCodigo('deuda', $g($_POST, 'deuda'), $llave);
        $deuda = $repo->resumenDeuda($deudaId) ?? throw new ErrorNegocio('No encontrado');
        if (mb_strtolower(trim($deuda['cliente'])) !== $nombre) throw new ErrorNegocio('No encontrado');
        if ((int)$deuda['saldo_centavos'] <= 0) throw new ErrorNegocio('Esta deuda ya está pagada');
        liberarCobrosExpirados($repo, $deudaId);
        $vigente = null;
        foreach ($repo->historialCobros(['cliente' => $deuda['cliente'], 'estado' => 'pendiente', 'limite' => 50]) as $c) {
            if ((int)$c['deuda_id'] === $deudaId && cobroVigente($c) && time() <= (int)qrVence($c)) { $vigente = (int)$c['cobro_id']; break; }
        }
        if ($vigente === null) {
            $libre = disponible($repo, $deudaId);
            if ($libre <= 0) throw new ErrorNegocio('Ya hay un cobro en proceso para esta deuda. Intenta en unos minutos.');
            if (!$demo) { // freno: cada cobro nuevo llama a pey
                $ip = 'cuenta-ip:' . hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''));
                $liga = 'cuenta:' . hash('sha256', $codigo);
                if ($cuentas->intentos($liga, time() - 3600) >= CUENTA_PAGOS_POR_HORA || $cuentas->intentos($ip, time() - 3600) >= CUENTA_PAGOS_POR_IP)
                    throw new ErrorNegocio('Generaste muchos cobros seguidos. Espera un rato o pídele el cobro al negocio.');
                $cuentas->registrarIntento($liga);
                $cuentas->registrarIntento($ip);
            }
            $c = ejecutar($repo, $sim, 'preparar_cobro', ['deuda_id' => $deudaId, 'monto_centavos' => $libre]);
            auditar($repo, 'cobro_desde_estado_de_cuenta', (int)$c['cobro_id'], $deudaId, null, 'preparado', $libre);
            ejecutar($repo, $sim, 'confirmar_cobro', ['cobro_id' => (int)$c['cobro_id']], $sim ? null : new Pey(($cfg['pey'] ?? []) + ['app_url' => (string)($cfg['app_url'] ?? ''), 'app_key' => $llave]));
            $vigente = (int)$c['cobro_id'];
        }
        header('Location: ' . $url(['pago' => codigoDe(tipoCuenta($demo) . ':cobro', $vigente, $llave)]), true, 303);
        exit;
    }
    if ($demo && $g($_GET, 'simular') !== '') { // solo demo: el cliente "paga" para ver el flujo completo
        $id = idDeCodigo(tipoCuenta($demo) . ':cobro', $g($_GET, 'simular'), $llave);
        if (mb_strtolower(trim(cobro($repo, $id)['cliente'])) !== $nombre) throw new ErrorNegocio('No encontrado');
        if (cobro($repo, $id)['estado'] === 'pendiente') ejecutar($repo, true, 'simular_pago', ['cobro_id' => $id]);
        header('Location: ' . $url(['pago' => $g($_GET, 'simular')]), true, 303);
        exit;
    }

    liberarCobrosExpirados($repo);
    $ficha = fichaCliente($repo, $nombre) ?? throw new ErrorNegocio('No encontrado');
    if ($g($_GET, 'pago') !== '') {
        $id = idDeCodigo(tipoCuenta($demo) . ':cobro', $g($_GET, 'pago'), $llave);
        $cobro = cobro($repo, $id);
        if (mb_strtolower(trim($cobro['cliente'])) !== $nombre) throw new ErrorNegocio('No encontrado');
        $cobro['codigo'] = $g($_GET, 'pago');
        $cobro['visible'] = estadoVisible($cobro);
        $imagen = $repo->imagenQr($id);
        if ($cobro['estado'] === 'pagado') $cobro['recibo'] = urlRecibo($cfg, $id, $demo);
    }
} catch (ErrorNegocio $x) {
    http_response_code(404);
    $error = $x->getMessage() === 'No encontrado' ? 'No encontramos este estado de cuenta. Revisa que el link esté completo o pídele uno nuevo al negocio.' : $x->getMessage();
    // Un error al pagar no debe esconder la cuenta: se vuelve a mostrar con el aviso
    if (isset($repo, $nombre) && ($ficha = fichaCliente($repo, $nombre))) { http_response_code(200); $aviso = $x->getMessage() === 'No encontrado' ? 'No se pudo generar ese cobro. Recarga la página e intenta de nuevo.' : $error; $error = null; }
} catch (Throwable $x) {
    error_log('cuenta: ' . $x->getMessage());
    http_response_code(500); $error = 'No se pudo consultar el estado de cuenta, intenta más tarde.';
}
$abiertas = $ficha ? array_values(array_filter($ficha['deudas'], fn($d) => (int)$d['saldo_centavos'] > 0)) : [];
$pagos = $ficha ? array_slice($ficha['pagos'], 0, 20) : [];
$titulo = $ficha ? 'Estado de cuenta · ' . $negocio : 'Estado de cuenta · PagitOS';
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($titulo) ?></title>
<meta name="description" content="Consulta tu saldo y paga con CoDi desde la app de tu banco.">
<meta property="og:title" content="<?= e($titulo) ?>">
<meta property="og:description" content="Consulta tu saldo y paga con CoDi desde la app de tu banco, sin comisión.">
<meta name="theme-color" content="#0b1f44">
<?php $sinOg = true; require __DIR__ . '/app/cabeza.php'; ?>
<meta property="og:type" content="website">
<meta property="og:site_name" content="PagitOS">
<meta property="og:locale" content="es_MX">
<link rel="stylesheet" href="<?= e(asset('estilo.css')) ?>">
</head>
<body>
<a class="saltar" href="#contenido">Saltar al contenido</a>
<header><b><span class="sello-marca"><img class="logo" src="assets/mascota.svg" alt="" width="32" height="32">PagitOS</span></b><small class="negocio">Estado de cuenta</small></header>
<?php if ($ficha && ($demo || $sim)): ?><aside aria-label="Cuenta de prueba"><p class="sim">Cuenta de prueba: los pagos aquí son simulados</p></aside><?php endif ?>
<main id="contenido" class="cuenta-cliente">
<?php if ($error): ?>
  <section class="centro"><h1>Estado de cuenta</h1><p class="aviso error"><?= e($error) ?></p></section>
<?php else: ?>
  <?php if ($aviso): ?><p class="aviso error" role="alert"><?= e($aviso) ?></p><?php endif ?>

  <?php if ($cobro): [$etiqueta, $clase, $qrVivo, $linkVivo] = $cobro['visible']; ?>
  <?= botonVolver($url(), 'Volver a mi cuenta', false) ?>
  <section class="tarjeta pagar-cuenta" aria-labelledby="pago-titulo">
    <?php if ($cobro['estado'] === 'pagado'): ?>
      <h2 id="pago-titulo">¡Pago recibido!</h2>
      <p>Gracias, <?= e($cobro['cliente']) ?>. Se abonaron <b><?= pesos($cobro['monto_centavos']) ?></b> a «<?= e($cobro['concepto']) ?>».</p>
      <p><a class="boton" href="<?= e($cobro['recibo']) ?>">Ver comprobante</a></p>
    <?php elseif ($clase === 'pendiente'): ?>
      <h2 id="pago-titulo">Paga <?= pesos($cobro['monto_centavos']) ?></h2>
      <p class="guia">«<?= e($cobro['concepto']) ?>» en <?= e($negocio) ?></p>
      <?php if ($sim || $demo): ?>
        <div class="qr">QR simulado<br><small><?= e((string)$cobro['referencia']) ?></small></div>
        <?php if ($demo): ?><p><a class="boton" href="<?= e($url(['simular' => $cobro['codigo']])) ?>">Simular que pagué (demo)</a></p><?php endif ?>
      <?php else: ?>
        <?php if ($qrVivo && $imagen && str_starts_with($imagen, 'qr:')): ?>
          <img class="qrimg" data-qr="<?= e(substr($imagen, 3)) ?>" width="240" height="240" alt="QR CoDi para pagar <?= pesos($cobro['monto_centavos']) ?>">
          <p class="guia">Escanéalo desde la app de tu banco (vence en 10 min). Si estás en el mismo celular, usa el botón de abajo.</p>
        <?php endif ?>
        <?php if ($linkVivo): ?><p><a class="boton" href="<?= e($cobro['link_url']) ?>" rel="noopener noreferrer">Pagar desde mi banco</a></p><?php endif ?>
      <?php endif ?>
      <p><a class="boton-sec" href="<?= e($url(['pago' => $cobro['codigo']])) ?>">Ya pagué: actualizar</a></p>
    <?php else: ?>
      <h2 id="pago-titulo">Este cobro ya no está activo</h2>
      <p>Venció o se canceló. Puedes generar uno nuevo abajo.</p>
    <?php endif ?>
  </section>
  <?php endif ?>

  <section class="tarjeta" aria-labelledby="cuenta-titulo">
    <p class="marca"><?= e($negocio) ?></p>
    <h1 id="cuenta-titulo">Hola, <?= e($ficha['cliente']) ?></h1>
    <div class="total-cuenta<?= $ficha['debe_centavos'] > 0 ? '' : ' cero' ?>">
      <p>Saldo pendiente</p>
      <b><?= pesos($ficha['debe_centavos']) ?></b>
      <?php if ($ficha['pagado_centavos'] > 0): ?><small>Has pagado <?= pesos($ficha['pagado_centavos']) ?> en total</small><?php endif ?>
    </div>
    <?php if (!$abiertas): ?>
      <p class="vacio">✓ No tienes saldo pendiente. ¡Gracias!</p>
    <?php else: ?>
      <h2>Lo que debes</h2>
      <ul class="lista-cuenta">
      <?php foreach ($abiertas as $d): $v = etiquetaVence($d['vence'] ?? null); ?>
        <li>
          <div>
            <b><?= e($d['concepto']) ?></b>
            <small><?= e(fechaMx($d['creada'] ?? null)) ?><?php if ($v): ?> · <span class="vence <?= e($v[1]) ?>"><?= e($v[0]) ?></span><?php endif ?></small>
          </div>
          <div class="monto-cuenta">
            <b><?= pesos($d['saldo_centavos']) ?></b>
            <form method="post" action="<?= e($url()) ?>">
              <input type="hidden" name="deuda" value="<?= e(codigoDe('deuda', (int)$d['deuda_id'], $llave)) ?>">
              <button type="submit"><?= icono('qr') ?>Pagar con CoDi</button>
            </form>
          </div>
        </li>
      <?php endforeach ?>
      </ul>
      <p class="guia">Al tocar «Pagar con CoDi» se genera un cobro por el saldo de esa cuenta. Pagas desde la app de tu banco, sin comisión.</p>
    <?php endif ?>
  </section>

  <?php if ($pagos): ?>
  <section class="tarjeta" aria-labelledby="pagos-titulo">
    <h2 id="pagos-titulo">Tus pagos</h2>
    <ul class="lista-cuenta">
    <?php foreach ($pagos as $p): ?>
      <li>
        <div><b><?= e($p['concepto']) ?></b><small><?= e(fechaMx($p['creado'])) ?> · <?= e(formaDePago($p['transaccion_id']) === 'efectivo' ? 'Efectivo' : 'CoDi') ?></small></div>
        <div class="monto-cuenta"><b><?= pesos($p['monto_centavos']) ?></b><a href="<?= e(urlRecibo($cfg, (int)$p['cobro_id'], $demo)) ?>">Comprobante</a></div>
      </li>
    <?php endforeach ?>
    </ul>
  </section>
  <?php endif ?>
  <p class="pie">Estado de cuenta generado por PagitOS. Si algo no coincide, habla con <?= e($negocio) ?>.</p>
<?php endif ?>
</main>
<script src="<?= e(asset('qrcode.js')) ?>" defer></script>
<script src="<?= e(asset('qr.js')) ?>" defer></script>
<script src="<?= e(asset('volver.js')) ?>" defer></script>
</body>
</html>
