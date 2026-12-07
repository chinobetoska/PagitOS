<?php
// INTERFAZ WEB: usa la misma logica y capas que el MCP.
require __DIR__ . '/app/conexion/Conexion.php';
require __DIR__ . '/app/datos/RepositorioSql.php';
require __DIR__ . '/app/datos/CuentasSql.php';
require __DIR__ . '/app/tools.php';
require __DIR__ . '/app/cuentas.php';
require __DIR__ . '/app/pey/Pey.php';
require __DIR__ . '/app/web.php';
require __DIR__ . '/app/demo.php';
require __DIR__ . '/app/tablero.php';

$ruta = getenv('PAGITOS_CONFIG') ?: __DIR__ . '/app/config.php';
if (!is_file($ruta)) { http_response_code(503); exit('PagitOS: falta app/config.php'); }
$cfg = require $ruta;

$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
session_start();
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'");
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));

function centavos(string $v): int {
    if (!preg_match('/^(\d{1,6})(?:[.,](\d{1,2}))?$/', trim($v), $m)) throw new ErrorNegocio('Escribe un monto válido, por ejemplo 80 o 80.50');
    return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
}
function ir(string $a = ''): void { header("Location: index.php$a", true, 303); exit; }
function campo(string $accion, array $extra = []): string {
    $h = '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '"><input type="hidden" name="accion" value="' . e($accion) . '">';
    foreach ($extra as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    return $h;
}

$sim = (bool)$cfg['simulado'];
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$str = fn(array $src, string $k): string => is_string($src[$k] ?? null) ? $src[$k] : '';
if ($post && !hash_equals($_SESSION['csrf'], $str($_POST, 'csrf'))) { $_SESSION['aviso'] = 'La sesión expiró, intenta de nuevo'; ir(); }
$accion = $post ? $str($_POST, 'accion') : '';

// Entrar o registrarse: cada negocio tiene su correo y clave, y solo ve sus deudas y cobros.
if ($accion === 'entrar' || ($accion === 'registro' && !empty($cfg['registro']))) {
    try {
        $cu = Conexion::cuentas($cfg);
        $n = $accion === 'entrar'
            ? entrarNegocio($cu, $cfg, $str($_POST, 'correo'), $str($_POST, 'clave'))
            : registrarNegocio($cu, $str($_POST, 'nombre'), $str($_POST, 'correo'), $str($_POST, 'clave'));
        session_regenerate_id(true);
        Demo::borrar($_SESSION['demo'] ?? null);
        $_SESSION = ['csrf' => $_SESSION['csrf'], 'dentro' => true, 'negocio' => (int)$n['id']];
        if ($accion === 'registro') {
            // Registro rapido: deja un cliente y un cobro de prueba listos para "Simular pago"
            try {
                $c = primerosPasos(Conexion::repositorio($cfg, negocio: (int)$n['id']));
                $_SESSION['aviso'] = 'Listo, ' . $n['nombre'] . ' ya está en PagitOS. Te dejamos un cobro de prueba de $10: toca "Simular pago" para ver cómo se registra.';
                ir('?cobro=' . codigoCobro($c, (string)($cfg['app_key'] ?? '')));
            } catch (Throwable $x) {
                error_log('primeros pasos: ' . $x->getMessage());
                $_SESSION['aviso'] = 'Listo, ' . $n['nombre'] . ' ya está en PagitOS. Registra tu primera deuda.';
            }
        }
        ir();
    } catch (ErrorNegocio $x) { $_SESSION['aviso'] = $x->getMessage(); }
    catch (Throwable $x) { error_log('cuentas: ' . $x->getMessage()); $_SESSION['aviso'] = 'No se pudo conectar con la base de datos'; }
    ir($accion === 'registro' ? '?registro' : '');
}
// Demo para jueces: base propia con datos ficticios, siempre simulada
if ($accion === 'demo' && !empty($cfg['demo'])) {
    try {
        $nuevo = Demo::crear();
        session_regenerate_id(true);
        Demo::borrar($_SESSION['demo'] ?? null);
        $_SESSION = ['csrf' => $_SESSION['csrf'], 'dentro' => true, 'demo' => $nuevo,
            'aviso' => 'Bienvenido al demo. Los datos son ficticios y solo los ves tú. Prueba: cobra a Mari, simula el pago y envía el comprobante.'];
    } catch (ErrorNegocio $x) { $_SESSION['aviso'] = $x->getMessage(); }
    catch (Throwable $x) { error_log('demo: ' . $x->getMessage()); $_SESSION['aviso'] = 'No se pudo abrir el demo'; }
    ir();
}
if ($accion === 'salir') { Demo::borrar($_SESSION['demo'] ?? null); session_destroy(); ir(); }
$demo = Demo::valido($_SESSION['demo'] ?? null) ? $_SESSION['demo'] : null;
$negocioId = (int)($_SESSION['negocio'] ?? 0);
$dentro = !empty($_SESSION['dentro']) && ($demo || $negocioId > 0); // sesiones de antes (sin negocio) vuelven a entrar
$negocio = $demo ? Demo::NEGOCIO : '';
if ($demo) $sim = true; // el demo jamas cobra de verdad
$registro = !$dentro && !empty($cfg['registro']) && isset($_GET['registro']);
$claude = $dentro && isset($_GET['claude']);
$tokens = []; $tokenNuevo = null;

$llave = (string)($cfg['app_key'] ?? '');
$borrar = null; $cancelar = null;
$repo = null; $cobro = null; $deudas = []; $recientes = []; $fatal = null; $tablero = null;
if ($dentro) {
    try {
        if ($demo) {
            $repo = Demo::abrir($demo);
            if (!$repo) { session_destroy(); session_start(); $_SESSION['aviso'] = 'Tu demo expiró, abre uno nuevo'; ir(); }
        } else {
            $cuentas = Conexion::cuentas($cfg);
            $n = $cuentas->negocio($negocioId);
            if (!$n) { session_destroy(); session_start(); $_SESSION['aviso'] = 'Tu sesión terminó, entra de nuevo'; ir(); }
            $negocio = (string)$n['nombre'];
            $sim = negocioSimulado($cfg, $n);
            $repo = Conexion::repositorio($cfg, negocio: $negocioId);
        }
        if ($post && !$demo && ($accion === 'token_crear' || $accion === 'token_revocar')) {
            if ($accion === 'token_crear') {
                $_SESSION['token_nuevo'] = nuevoTokenMcp($cuentas, $negocioId, $str($_POST, 'nombre'));
                $_SESSION['aviso'] = 'Token creado. Cópialo ahora: no se volverá a mostrar.';
            } else {
                $cuentas->revocarToken($negocioId, (int)$str($_POST, 'token_id'));
                $_SESSION['aviso'] = 'Token revocado';
            }
            ir('?claude');
        }
        if ($post) {
            $n = fn(string $k): int => (int)$str($_POST, $k);
            if ($accion === 'registrar') {
                ejecutar($repo, $sim, 'registrar_deuda', ['cliente' => $str($_POST, 'cliente'), 'concepto' => $str($_POST, 'concepto'), 'monto_centavos' => centavos($str($_POST, 'monto'))]);
                $_SESSION['aviso'] = 'Deuda guardada';
                ir();
            }
            if ($accion === 'preparar') {
                $c = ejecutar($repo, $sim, 'preparar_cobro', ['deuda_id' => $n('deuda_id'), 'monto_centavos' => centavos($str($_POST, 'monto'))]);
                ir('?cobro=' . codigoCobro((int)$c['cobro_id'], $llave));
            }
            if ($accion === 'borrar_deuda') {
                borrarDeuda($repo, idDeCodigo('deuda', $str($_POST, 'deuda_id'), $llave));
                $_SESSION['aviso'] = 'Deuda borrada';
                ir();
            }
            if ($accion === 'cancelar_cobro') {
                cancelarCobro($repo, cobroDeCodigo($str($_POST, 'cobro_id'), $llave));
                $_SESSION['aviso'] = 'Cobro cancelado';
                ir('?cobro=' . rawurlencode($str($_POST, 'cobro_id')));
            }
            if ($accion === 'confirmar' || $accion === 'simular') {
                ejecutar($repo, $sim, $accion === 'confirmar' ? 'confirmar_cobro' : 'simular_pago', ['cobro_id' => cobroDeCodigo($str($_POST, 'cobro_id'), $llave)], new Pey(($cfg['pey'] ?? []) + ['app_url' => (string)($cfg['app_url'] ?? ''), 'app_key' => $llave]));
                ir('?cobro=' . rawurlencode($str($_POST, 'cobro_id')));
            }
            ir();
        }
        if ($claude) {
            if (!$demo) $tokens = $cuentas->tokens($negocioId);
            $tokenNuevo = $_SESSION['token_nuevo'] ?? null; unset($_SESSION['token_nuevo']);
        } elseif (isset($_GET['borrar'])) {
            $borrar = $repo->resumenDeuda(idDeCodigo('deuda', $str($_GET, 'borrar'), $llave)) ?? throw new ErrorNegocio('Deuda no encontrada');
            $borrar['codigo'] = codigoDe('deuda', (int)$borrar['deuda_id'], $llave);
        } elseif (isset($_GET['cancelar'])) {
            $cancelar = cobro($repo, cobroDeCodigo($str($_GET, 'cancelar'), $llave));
            if (!in_array($cancelar['estado'], ['preparado', 'pendiente'], true)) throw new ErrorNegocio('Este cobro ya no se puede cancelar');
            $cancelar['codigo'] = codigoCobro((int)$cancelar['cobro_id'], $llave);
        } elseif (isset($_GET['cobro'])) {
            $cobro = cobro($repo, cobroDeCodigo($str($_GET, 'cobro'), $llave));
            $cobro['codigo'] = codigoCobro((int)$cobro['cobro_id'], $llave);
            $imagen = $repo->imagenQr((int)$cobro['cobro_id']);
            if ($cobro['estado'] === 'pagado') $cobro['recibo'] = urlRecibo($cfg, (int)$cobro['cobro_id'], $demo);
        } else {
            $deudas = $repo->buscarDeudas(substr($str($_GET, 'q'), 0, 100));
            foreach ($deudas as &$d) $d['codigo'] = codigoDe('deuda', (int)$d['deuda_id'], $llave);
            unset($d);
            $recientes = $repo->cobrosRecientes();
            $tablero = tablero($repo);
            foreach ($recientes as &$r) $r['codigo'] = codigoCobro((int)$r['cobro_id'], $llave);
            unset($r);
        }
    } catch (ErrorNegocio $x) {
        $_SESSION['aviso'] = $x->getMessage();
        ir($post && $str($_POST, 'cobro_id') !== '' && preg_match('/^\d+\.[0-9a-f]{32}$/', $str($_POST, 'cobro_id')) ? '?cobro=' . $str($_POST, 'cobro_id') : '');
    } catch (Throwable $x) {
        error_log($x->getMessage());
        $fatal = 'No se pudo conectar o consultar la base de datos.' . (!empty($cfg['debug']) ? ' [' . get_class($x) . ': ' . $x->getMessage() . ']' : '');
    }
}
$aviso = $_SESSION['aviso'] ?? null; unset($_SESSION['aviso']);
require __DIR__ . '/app/vista.php';
