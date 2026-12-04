<?php
// INTERFAZ WEB: usa la misma logica y capas que el MCP.
require __DIR__ . '/app/conexion/Conexion.php';
require __DIR__ . '/app/datos/RepositorioSql.php';
require __DIR__ . '/app/tools.php';
require __DIR__ . '/app/pey/Pey.php';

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

function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function pesos($c): string { return '$' . number_format($c / 100, 2); }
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

if ($accion === 'entrar') {
    if (!empty($cfg['ui_password_hash']) && password_verify($str($_POST, 'clave'), $cfg['ui_password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['dentro'] = true;
    } else { sleep(2); $_SESSION['aviso'] = 'Clave incorrecta'; }
    ir();
}
if ($accion === 'salir') { session_destroy(); ir(); }
$dentro = !empty($_SESSION['dentro']);

$llave = (string)($cfg['app_key'] ?? '');
$borrar = null; $cancelar = null;
$repo = null; $cobro = null; $deudas = []; $recientes = []; $fatal = null;
if ($dentro) {
    try {
        $repo = new RepositorioSql(Conexion::abrir($cfg));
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
        if (isset($_GET['borrar'])) {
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
        } else {
            $deudas = $repo->buscarDeudas(substr($str($_GET, 'q'), 0, 100));
            foreach ($deudas as &$d) $d['codigo'] = codigoDe('deuda', (int)$d['deuda_id'], $llave);
            unset($d);
            $recientes = $repo->cobrosRecientes();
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
