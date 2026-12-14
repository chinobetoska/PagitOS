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
require __DIR__ . '/app/casos.php'; // solo se invoca dentro del demo (ver accion caso_borde)
require __DIR__ . '/app/tablero.php';
require __DIR__ . '/app/reportes.php';
require __DIR__ . '/app/google.php';
require __DIR__ . '/app/oauth.php';

$ruta = getenv('PAGITOS_CONFIG') ?: __DIR__ . '/app/config.php';
if (!is_file($ruta)) { http_response_code(503); exit('PagitOS: falta app/config.php'); }
$cfg = require $ruta;

$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
// Lax y no Strict: el enlace "aprobar" que entrega Claude llega desde otro sitio (claude.ai). Con Strict el
// navegador no manda la cookie, se abre una sesion nueva y el dueno queda fuera. Los POST siguen protegidos
// por el token csrf y Lax tampoco manda la cookie en POST desde otro sitio.
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
// Sesion por inactividad: si nadie usa PagitOS en ese tiempo (por ejemplo, un celular olvidado en el mostrador), hay que volver a entrar.
const SESION_INACTIVA = 8 * 3600; // segundos
ini_set('session.gc_maxlifetime', (string)SESION_INACTIVA);
session_start();
if (!empty($_SESSION['dentro']) && time() - (int)($_SESSION['visto'] ?? time()) > SESION_INACTIVA) {
    $esDemo = isset($_SESSION['demo']);
    session_unset(); session_regenerate_id(true);
    $_SESSION['aviso'] = $esDemo ? 'Tu demo se cerró por inactividad. Abre uno nuevo.' : 'Tu sesión se cerró por inactividad. Entra de nuevo.';
}
// El refresco automatico del panel (assets/panel.js) manda X-Pagitos-Refresco: no cuenta como actividad
// (la sesion se sigue cerrando por inactividad) y no se lleva los avisos pendientes.
$refresco = ($_SERVER['HTTP_X_PAGITOS_REFRESCO'] ?? '') === '1';
if (!$refresco || !isset($_SESSION['visto'])) $_SESSION['visto'] = time();
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'");
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));

function centavos(string $v): int {
    // Acepta lo que se escribe a mano: "$80", "80.50", "80,50" y miles con coma ("1,000" o "1,000.50")
    $v = preg_replace('/^\$\s*/', '', trim($v));
    if (preg_match('/^\d{1,3}(,\d{3})+(\.\d{1,2})?$/', $v)) $v = str_replace(',', '', $v);
    if (!preg_match('/^(\d{1,6})(?:[.,](\d{1,2}))?$/', $v, $m)) throw new ErrorNegocio('Escribe un monto válido, por ejemplo 80 o 80.50');
    $c = (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
    if ($c <= 0) throw new ErrorNegocio('El monto debe ser mayor a $0');
    return $c;
}
function ir(string $a = ''): void {
    // Si el login venia de conectar Claude (OAuth), al entrar se regresa a la pantalla de confirmacion
    global $cfg;
    if (!empty($_SESSION['dentro']) && is_string($_SESSION['mcp_req'] ?? null)) {
        $req = $_SESSION['mcp_req']; unset($_SESSION['mcp_req']);
        header('Location: ' . urlBase($cfg) . '/oauth/authorize?req=' . urlencode($req), true, 303); exit;
    }
    header("Location: index.php$a", true, 303); exit; }
function json(int $http, array $b): void {
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function esCodigo(string $v): bool { return preg_match('/^\d+\.[0-9a-f]{32}$/', $v) === 1; }
// Abre la sesion de un negocio (correo y clave, registro o Google). Devuelve el enlace "aprobar" pendiente, si lo habia.
function iniciarSesion(int $negocioId): ?string {
    session_regenerate_id(true);
    Demo::borrar($_SESSION['demo'] ?? null);
    $pendiente = $_SESSION['aprobar'] ?? null; // deep link del asistente abierto antes de entrar
    $mcp = $_SESSION['mcp_req'] ?? null; // conexion de Claude (OAuth) en curso: se conserva para volver a confirmarla
    $_SESSION = ['csrf' => $_SESSION['csrf'], 'dentro' => true, 'negocio' => $negocioId];
    if (is_string($mcp)) $_SESSION['mcp_req'] = $mcp;
    return is_string($pendiente) && esCodigo($pendiente) ? $pendiente : null;
}
function campo(string $accion, array $extra = []): string {
    $h = '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '"><input type="hidden" name="accion" value="' . e($accion) . '">';
    foreach ($extra as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    return $h;
}

$sim = (bool)$cfg['simulado'];
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$str = fn(array $src, string $k): string => is_string($src[$k] ?? null) ? $src[$k] : '';
if ($post && !hash_equals($_SESSION['csrf'], $str($_POST, 'csrf'))) { $_SESSION['aviso'] = 'La sesión expiró, intenta de nuevo'; $_SESSION['error'] = true; ir(); }
$accion = $post ? $str($_POST, 'accion') : '';
$api = !$post && (isset($_GET['estado']) || isset($_GET['bitacora'])); // JSON (polling del QR o traza de auditoria), nunca redirige
if ($api && empty($_SESSION['dentro'])) json(401, ['ok' => false, 'error' => 'Inicia sesión de nuevo']);
// Deep link del asistente sin sesion: se guarda para abrirlo justo despues de entrar
if (!$post && empty($_SESSION['dentro']) && esCodigo($str($_GET, 'aprobar'))) {
    $_SESSION['aprobar'] = $str($_GET, 'aprobar');
    $_SESSION['aviso'] = 'Inicia sesión para revisar y confirmar el cobro que preparó el asistente.';
    ir();
}

// Entrar o registrarse: cada negocio tiene su correo y clave, y solo ve sus deudas y cobros.
if ($accion === 'entrar' || ($accion === 'registro' && !empty($cfg['registro']))) {
    try {
        $cu = Conexion::cuentas($cfg);
        $n = $accion === 'entrar'
            ? entrarNegocio($cu, $cfg, $str($_POST, 'correo'), $str($_POST, 'clave'))
            : registrarNegocio($cu, $str($_POST, 'nombre'), $str($_POST, 'correo'), $str($_POST, 'clave'));
        $pendiente = iniciarSesion((int)$n['id']);
        if ($accion === 'entrar' && $pendiente) ir('?aprobar=' . $pendiente);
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
    // Error: se conservan nombre y correo para no volver a escribirlos (la clave nunca)
    $_SESSION['error'] = true;
    $_SESSION['borrador'] = ['nombre' => substr($str($_POST, 'nombre'), 0, 100), 'correo' => substr($str($_POST, 'correo'), 0, 190)];
    ir($accion === 'registro' ? '?registro' : '');
}
// Entrar con Google. google.php (la URI de regreso registrada en Google Cloud) carga este archivo.
if (defined('PAGITOS_GOOGLE')) {
    try {
        if (!googleConfigurado($cfg)) throw new ErrorNegocio('El acceso con Google no está configurado en este servidor');
        $cu = Conexion::cuentas($cfg);
        if (!$cu->googleDisponible()) throw new ErrorNegocio('El acceso con Google aún no está activado en la base de datos');
        if (!isset($_GET['code']) && !isset($_GET['error'])) {
            // ?mcp=<solicitud firmada de /oauth/authorize>: al terminar el login se vuelve a confirmar la conexion con Claude
            unset($_SESSION['mcp_req']);
            if (is_string($_GET['mcp'] ?? null) && oauthVerificar($cfg, 'req', $_GET['mcp'])) $_SESSION['mcp_req'] = $_GET['mcp'];
            header('Location: ' . googleInicio($cfg), true, 302); exit;
        }
        $g = googleRegresar($cfg, $_GET);
        $d = googleDecidir($cu, $cfg, $g);
        if (isset($d['entrar'])) {
            $pendiente = iniciarSesion((int)$d['entrar']['id']);
            ir($pendiente ? '?aprobar=' . $pendiente : '');
        }
        $_SESSION['google_pendiente'] = $g + ['tipo' => isset($d['vincular']) ? 'vincular' : 'nuevo', 't' => time()];
        ir('?google');
    } catch (ErrorNegocio $x) { $_SESSION['aviso'] = $x->getMessage(); }
    catch (Throwable $x) { error_log('google: ' . $x->getMessage()); $_SESSION['aviso'] = 'No se pudo entrar con Google'; }
    $_SESSION['error'] = true;
    ir();
}
// Segundo paso con Google: vincular un negocio que ya existe (pide su clave una vez) o crear uno nuevo
$googlePendiente = $_SESSION['google_pendiente'] ?? null;
if (!is_array($googlePendiente) || time() - (int)($googlePendiente['t'] ?? 0) > GOOGLE_VIGENCIA) { unset($_SESSION['google_pendiente']); $googlePendiente = null; }
if ($accion === 'google_cancelar') { unset($_SESSION['google_pendiente']); ir(); }
if ($accion === 'google_vincular' || $accion === 'google_nuevo') {
    try {
        if (!$googlePendiente || $googlePendiente['tipo'] !== ($accion === 'google_vincular' ? 'vincular' : 'nuevo')) {
            throw new ErrorNegocio('El acceso con Google expiró. Intenta de nuevo.');
        }
        $cu = Conexion::cuentas($cfg);
        $n = $accion === 'google_vincular'
            ? googleVincular($cu, $cfg, $googlePendiente, $str($_POST, 'clave'))
            : googleRegistrar($cu, $googlePendiente, $str($_POST, 'nombre'));
        $pendiente = iniciarSesion((int)$n['id']);
        if ($accion === 'google_vincular') {
            $_SESSION['aviso'] = 'Listo: tu cuenta de Google quedó vinculada. La próxima vez entra con un toque.';
            ir($pendiente ? '?aprobar=' . $pendiente : '');
        }
        try {
            $c = primerosPasos(Conexion::repositorio($cfg, negocio: (int)$n['id']));
            $_SESSION['aviso'] = 'Listo, ' . $n['nombre'] . ' ya está en PagitOS. Te dejamos un cobro de prueba de $10: toca "Simular pago" para ver cómo se registra.';
            ir('?cobro=' . codigoCobro($c, (string)($cfg['app_key'] ?? '')));
        } catch (Throwable $x) {
            error_log('primeros pasos: ' . $x->getMessage());
            $_SESSION['aviso'] = 'Listo, ' . $n['nombre'] . ' ya está en PagitOS. Registra tu primera deuda.';
        }
        ir();
    } catch (ErrorNegocio $x) { $_SESSION['aviso'] = $x->getMessage(); }
    catch (Throwable $x) { error_log('google: ' . $x->getMessage()); $_SESSION['aviso'] = 'No se pudo conectar con la base de datos'; }
    $_SESSION['error'] = true;
    ir($googlePendiente ? '?google' : '');
}
// Demo para jueces: base propia con datos ficticios, siempre simulada
if ($accion === 'demo' && !empty($cfg['demo'])) {
    try {
        $nuevo = Demo::crear();
        session_regenerate_id(true);
        Demo::borrar($_SESSION['demo'] ?? null);
        $_SESSION = ['csrf' => $_SESSION['csrf'], 'dentro' => true, 'demo' => $nuevo,
            'aviso' => 'Bienvenido al demo. Los datos son ficticios y solo los ves tú. Prueba: cobra a Mari, simula el pago y envía el comprobante.'];
    } catch (ErrorNegocio $x) { $_SESSION['aviso'] = $x->getMessage(); $_SESSION['error'] = true; }
    catch (Throwable $x) { error_log('demo: ' . $x->getMessage()); $_SESSION['aviso'] = 'No se pudo abrir el demo'; $_SESSION['error'] = true; }
    ir();
}
if ($accion === 'salir') { Demo::borrar($_SESSION['demo'] ?? null); session_destroy(); ir(); }
$demo = Demo::valido($_SESSION['demo'] ?? null) ? $_SESSION['demo'] : null;
$negocioId = (int)($_SESSION['negocio'] ?? 0);
$dentro = !empty($_SESSION['dentro']) && ($demo || $negocioId > 0); // sesiones de antes (sin negocio) vuelven a entrar
if ($api && !$dentro) json(401, ['ok' => false, 'error' => 'Inicia sesión de nuevo']);
$negocio = $demo ? Demo::NEGOCIO : '';
if ($demo) $sim = true; // el demo jamas cobra de verdad
$registro = !$dentro && !empty($cfg['registro']) && isset($_GET['registro']);
$pasoGoogle = !$dentro && $googlePendiente && isset($_GET['google']) ? $googlePendiente : null;
// Boton "Continuar con Google": solo si hay Client ID y la base ya tiene la columna google_sub
$conGoogle = false;
if (!$dentro && googleConfigurado($cfg)) {
    try { $conGoogle = Conexion::cuentas($cfg)->googleDisponible(); } catch (Throwable $x) { error_log('google: ' . $x->getMessage()); }
}
$correoNegocio = ''; $conGoogleCuenta = false;
$claude = $dentro && isset($_GET['claude']);
$ajustes = $dentro && isset($_GET['ajustes']);
$datosNegocio = null;
$tokens = []; $tokenNuevo = null;

$llave = (string)($cfg['app_key'] ?? '');
$borrar = null; $cancelar = null; $anular = null; $clientes = null; $editar = null; $recordar = null; $efectivo = null; $ficha = null; $historial = null; $grafica = null;
$periodo = '7'; $estadoHist = '';
$repo = null; $cobro = null; $deudas = []; $recientes = []; $fatal = null; $tablero = null;
$q = ''; $filtro = 'activas'; $conteo = array_fill_keys(array_keys(FILTROS_COBRANZA), 0);
$caso = null; // resultado del ultimo caso borde (solo demo), se muestra una sola vez
if ($dentro) {
    try {
        if ($demo) {
            $repo = Demo::abrir($demo);
            if (!$repo) {
                if ($api) json(401, ['ok' => false, 'error' => 'Tu demo expiró, abre uno nuevo']);
                session_destroy(); session_start(); $_SESSION['aviso'] = 'Tu demo expiró, abre uno nuevo'; ir();
            }
        } else {
            $cuentas = Conexion::cuentas($cfg);
            $n = $cuentas->negocio($negocioId);
            if (!$n) {
                if ($api) json(401, ['ok' => false, 'error' => 'Inicia sesión de nuevo']);
                session_destroy(); session_start(); $_SESSION['aviso'] = 'Tu sesión terminó, entra de nuevo'; ir();
            }
            $negocio = (string)$n['nombre'];
            $correoNegocio = (string)$n['correo'];
            $conGoogleCuenta = $cuentas->googleDe($negocioId) !== null;
            $sim = negocioSimulado($cfg, $n);
            $repo = Conexion::repositorio($cfg, negocio: $negocioId);
        }
        if ($post && $accion === 'ajustes') {
            if ($demo) throw new ErrorNegocio('Los ajustes no están disponibles en el demo');
            $cambio = ajustarNegocio($cuentas, $negocioId, $str($_POST, 'clave_actual'), $str($_POST, 'nombre'), $str($_POST, 'correo'), $str($_POST, 'clave_nueva'), $str($_POST, 'clave_repetir'), $conGoogleCuenta);
            if ($cambio['clave']) { session_regenerate_id(true); }
            $_SESSION['aviso'] = in_array(true, $cambio, true) ? 'Ajustes guardados' . ($cambio['clave'] ? '. Usa tu clave nueva la próxima vez que entres.' : '') : 'No hubo cambios';
            ir('?ajustes');
        }
        if ($ajustes) {
            if ($demo) { $_SESSION['aviso'] = 'Los ajustes no están disponibles en el demo'; ir(); }
            $datosNegocio = $cuentas->negocio($negocioId);
            $datosNegocio['google'] = $conGoogleCuenta;
            $datosNegocio['google_activo'] = googleConfigurado($cfg) && $cuentas->googleDisponible();
            $datosNegocio['sin_clave'] = (string)($cuentas->negocioPorCorreo((string)$datosNegocio['correo'])['password_hash'] ?? 'x') === '';
        }
        if ($post && !$demo && ($accion === 'token_crear' || $accion === 'token_revocar')) {
            if ($accion === 'token_crear') {
                $_SESSION['token_nuevo'] = nuevoTokenMcp($cuentas, $negocioId, $str($_POST, 'nombre'));
                $_SESSION['aviso'] = 'Token creado. Cópialo ahora: no se volverá a mostrar.';
            } else {
                $revocado = $cuentas->revocarToken($negocioId, (int)$str($_POST, 'token_id'));
                $_SESSION['aviso'] = $revocado ? 'Token revocado' : 'Ese token ya estaba revocado o no existe';
                if (!$revocado) $_SESSION['error'] = true;
            }
            ir('?claude');
        }
        liberarCobrosExpirados($repo); // listas, detalle y acciones ven los saldos ya liberados
        if ($api && isset($_GET['bitacora'])) { // traza de auditoria de un cobro y de su deuda (solo lectura)
            $c = cobro($repo, cobroDeCodigo($str($_GET, 'bitacora'), $llave));
            $leer = fn(array $filas): array => array_map(fn(array $f): array => [
                'id' => (int)$f['id'], 'cobro_id' => $f['cobro_id'] === null ? null : (int)$f['cobro_id'], 'evento' => $f['evento'],
                'estado_de' => $f['estado_de'], 'estado_a' => $f['estado_a'],
                'monto_centavos' => $f['monto_centavos'] === null ? null : (int)$f['monto_centavos'],
                'detalle' => $f['detalle'] === null ? null : json_decode($f['detalle'], true),
                'momento' => gmdate('c', (int)$f['momento']),
            ], $filas);
            json(200, ['ok' => true, 'cobro' => [
                'cobro_id' => (int)$c['cobro_id'], 'deuda_id' => (int)$c['deuda_id'], 'estado' => $c['estado'],
                'monto_centavos' => (int)$c['monto_centavos'], 'pago_tardio' => (int)$c['pago_tardio'] === 1, 'saldo_centavos' => (int)$c['saldo_centavos'],
            ], 'eventos_cobro' => $leer($repo->bitacora((int)$c['cobro_id'])), 'eventos_deuda' => $leer($repo->bitacora(null, (int)$c['deuda_id']))]);
        }
        if ($api) {
            $c = cobro($repo, cobroDeCodigo($str($_GET, 'estado'), $llave));
            $qrFin = $c['estado'] === 'pendiente' ? qrVence($c) : null;
            json(200, estadoCobroJson($cfg, $c, $demo, $negocio) + [
                'qr_segundos_restantes' => $qrFin !== null ? max(0, $qrFin - time()) : null,
                'monto_centavos' => (int)$c['monto_centavos'],
            ]);
        }
        // Deep link del asistente (MCP): solo cobros de la base real. El demo nunca abre estos enlaces.
        if (!$post && isset($_GET['aprobar'])) {
            if ($demo) { $_SESSION['aviso'] = 'Ese enlace es de tu negocio real. Sal del demo e inicia sesión para confirmarlo.'; ir(); }
            $c = cobro($repo, idDeCodigo('aprobar', $str($_GET, 'aprobar'), $llave));
            [$etiqueta] = estadoVisible($c);
            if ($str($_GET, 'para') === 'cancelar' && in_array($c['estado'], ['preparado', 'pendiente'], true)) {
                $_SESSION['aviso'] = 'El asistente pidió cancelar este cobro. Revisa y confirma.';
                ir('?cancelar=' . codigoCobro((int)$c['cobro_id'], $llave));
            }
            $_SESSION['aviso'] = $c['estado'] === 'preparado'
                ? 'Cobro preparado por el asistente. Revisa cliente y monto y confírmalo.'
                : 'Este cobro ya no está por confirmar. Estado actual: ' . $etiqueta . '.';
            ir('?cobro=' . codigoCobro((int)$c['cobro_id'], $llave));
        }
        if ($post) {
            $n = fn(string $k): int => (int)$str($_POST, $k);
            if ($accion === 'registrar') {
                ejecutar($repo, $sim, 'registrar_deuda', ['cliente' => $str($_POST, 'cliente'), 'concepto' => $str($_POST, 'concepto'), 'monto_centavos' => centavos($str($_POST, 'monto'))]
                    + ($repo->extras() ? ['telefono' => $str($_POST, 'telefono'), 'vence' => $str($_POST, 'vence')] : []));
                $_SESSION['aviso'] = 'Deuda guardada';
                ir();
            }
            if ($accion === 'preparar') {
                $c = ejecutar($repo, $sim, 'preparar_cobro', ['deuda_id' => $n('deuda_id'), 'monto_centavos' => centavos($str($_POST, 'monto'))]);
                ir('?cobro=' . codigoCobro((int)$c['cobro_id'], $llave));
            }
            if ($accion === 'efectivo') {
                $id = pagoEfectivo($repo, idDeCodigo('deuda', $str($_POST, 'deuda_id'), $llave), centavos($str($_POST, 'monto')));
                $_SESSION['aviso'] = 'Pago en efectivo registrado. Ya puedes mandar el comprobante.';
                ir('?cobro=' . codigoCobro($id, $llave));
            }
            if ($accion === 'anular_efectivo') {
                $d = anularEfectivo($repo, cobroDeCodigo($str($_POST, 'cobro_id'), $llave));
                $_SESSION['aviso'] = 'Pago en efectivo anulado. El monto regresó al saldo de la deuda.';
                $r = $repo->resumenDeuda($d);
                ir($r ? '?cliente=' . rawurlencode((string)$r['cliente']) : '');
            }
            if ($accion === 'editar_deuda') {
                $cambio = editarDeuda($repo, idDeCodigo('deuda', $str($_POST, 'deuda_id'), $llave), $str($_POST, 'cliente'), $str($_POST, 'concepto'), centavos($str($_POST, 'monto')),
                    $repo->extras() && isset($_POST['telefono']) ? extrasDe(['telefono' => $str($_POST, 'telefono'), 'vence' => $str($_POST, 'vence')]) : null);
                $_SESSION['aviso'] = $cambio ? 'Deuda actualizada' : 'No hubo cambios';
                ir('?cliente=' . rawurlencode(trim($str($_POST, 'cliente'))));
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
            if ($accion === 'caso_borde') { // laboratorio de casos borde: SOLO en el demo (base SQLite propia, siempre simulada)
                if (!$demo) throw new ErrorNegocio('Los casos de prueba solo están disponibles en el demo');
                $r = ejecutarCasoBorde($repo, $str($_POST, 'caso'));
                $_SESSION['caso'] = $r;
                ir('?cobro=' . codigoCobro((int)$r['cobro_id'], $llave) . '&traza=1');
            }
            ir();
        }
        if ($claude) {
            if (!$demo) $tokens = $cuentas->tokens($negocioId);
            $tokenNuevo = $_SESSION['token_nuevo'] ?? null; unset($_SESSION['token_nuevo']);
        } elseif (isset($_GET['exportar'])) {
            exportarCsv($repo, $str($_GET, 'exportar'));
        } elseif (isset($_GET['efectivo'])) {
            $efectivo = $repo->resumenDeuda(idDeCodigo('deuda', $str($_GET, 'efectivo'), $llave)) ?? throw new ErrorNegocio('Deuda no encontrada');
            $efectivo['codigo'] = codigoDe('deuda', (int)$efectivo['deuda_id'], $llave);
            $efectivo['disponible_centavos'] = max(disponible($repo, (int)$efectivo['deuda_id']), 0);
            if ((int)$efectivo['saldo_centavos'] <= 0) throw new ErrorNegocio('Esta deuda ya está liquidada');
        } elseif (isset($_GET['cliente'])) {
            $ficha = fichaCliente($repo, $str($_GET, 'cliente')) ?? throw new ErrorNegocio('No encontramos a ese cliente');
            foreach ($ficha['deudas'] as &$d) { $d['tipo'] = tipoDeuda($d); $d['codigo'] = codigoDe('deuda', (int)$d['deuda_id'], $llave); }
            unset($d);
            foreach ($ficha['cobros'] as &$c) $c['codigo'] = codigoCobro((int)$c['cobro_id'], $llave);
            unset($c);
            foreach ($ficha['pagos'] as &$p) { $p['recibo'] = urlRecibo($cfg, (int)$p['cobro_id'], $demo); $p['codigo'] = codigoCobro((int)$p['cobro_id'], $llave); }
            $ficha['cuenta_url'] = urlCuenta($cfg, $demo ? 1 : $negocioId, $ficha['cliente'], $demo);
            unset($p);
        } elseif (isset($_GET['historial'])) {
            $periodo = $str($_GET, 'p');
            if (!isset(PERIODOS_HISTORIAL[$periodo])) $periodo = '7';
            $estadoHist = $str($_GET, 'e');
            if (!isset(ESTADOS_HISTORIAL[$estadoHist])) $estadoHist = '';
            $historial = historial($repo, $periodo, $estadoHist);
            foreach ($historial['cobros'] as &$c) $c['codigo'] = codigoCobro((int)$c['cobro_id'], $llave);
            unset($c);
        } elseif (isset($_GET['editar'])) {
            liberarCobrosExpirados($repo);
            $editar = $repo->resumenDeuda(idDeCodigo('deuda', $str($_GET, 'editar'), $llave)) ?? throw new ErrorNegocio('Deuda no encontrada');
            $editar['codigo'] = codigoDe('deuda', (int)$editar['deuda_id'], $llave);
            $editar['apartado_centavos'] = $repo->pendiente((int)$editar['deuda_id']);
            $editar['minimo_centavos'] = (int)$editar['monto_centavos'] - (int)$editar['saldo_centavos'] + $editar['apartado_centavos'];
        } elseif (isset($_GET['recordatorios'])) {
            $recordar = recordatorios($repo, $negocio, fn(string $c): string => urlCuenta($cfg, $demo ? 1 : $negocioId, $c, $demo));
        } elseif (isset($_GET['borrar'])) {
            $borrar = $repo->resumenDeuda(idDeCodigo('deuda', $str($_GET, 'borrar'), $llave)) ?? throw new ErrorNegocio('Deuda no encontrada');
            $borrar['codigo'] = codigoDe('deuda', (int)$borrar['deuda_id'], $llave);
        } elseif (isset($_GET['anular'])) {
            $anular = cobro($repo, cobroDeCodigo($str($_GET, 'anular'), $llave));
            if (!esEfectivo($anular)) throw new ErrorNegocio('Solo se puede anular un pago en efectivo');
            if ($anular['estado'] !== 'pagado') throw new ErrorNegocio('Este pago ya fue anulado');
            $anular['codigo'] = codigoCobro((int)$anular['cobro_id'], $llave);
        } elseif (isset($_GET['clientes'])) {
            $q = substr(trim($str($_GET, 'q')), 0, 100);
            $clientes = directorioClientes($repo, $q);
        } elseif (isset($_GET['cancelar'])) {
            $cancelar = cobro($repo, cobroDeCodigo($str($_GET, 'cancelar'), $llave));
            if (!in_array($cancelar['estado'], ['preparado', 'pendiente'], true)) throw new ErrorNegocio('Este cobro ya no se puede cancelar');
            $cancelar['codigo'] = codigoCobro((int)$cancelar['cobro_id'], $llave);
        } elseif (isset($_GET['cobro'])) {
            $cobro = cobro($repo, cobroDeCodigo($str($_GET, 'cobro'), $llave));
            $cobro['codigo'] = codigoCobro((int)$cobro['cobro_id'], $llave);
            $imagen = $repo->imagenQr((int)$cobro['cobro_id']);
            if ($cobro['estado'] === 'pagado') $cobro['recibo'] = urlRecibo($cfg, (int)$cobro['cobro_id'], $demo);
            if ($demo && is_array($_SESSION['caso'] ?? null) && (int)$_SESSION['caso']['cobro_id'] === (int)$cobro['cobro_id']) $caso = $_SESSION['caso'];
            unset($_SESSION['caso']);
        } else {
            // Cobranza con filtros: misma consulta de solo lectura que usa el asistente (saldo, apartado vigente y disponible)
            $q = substr(trim($str($_GET, 'q')), 0, 100);
            $filtro = $str($_GET, 'f');
            if (!isset(FILTROS_COBRANZA[$filtro])) $filtro = 'activas';
            // Ambas consultas siempre: los chips muestran el conteo de cada estado aunque el filtro activo sea otro
            $lista = array_merge(buscarDeudas($repo, ['estado' => 'con_saldo'], TODAS_LAS_DEUDAS)['deudas'], buscarDeudas($repo, ['estado' => 'liquidadas'], 200)['deudas']);
            if ($q !== '') $lista = array_values(array_filter($lista, fn(array $d): bool => stripos($d['cliente'], $q) !== false || stripos($d['concepto'], $q) !== false));
            $conteo = array_fill_keys(array_keys(FILTROS_COBRANZA), 0);
            foreach ($lista as &$d) {
                $d['tipo'] = tipoDeuda($d);
                $d['codigo'] = codigoDe('deuda', (int)$d['deuda_id'], $llave);
                $conteo[$d['tipo']]++;
                if ($d['tipo'] !== 'liquidada') $conteo['activas']++;
                $conteo['todas']++;
            }
            unset($d);
            $deudas = array_values(array_filter($lista, fn(array $d): bool => $filtro === 'todas' || ($filtro === 'activas' ? $d['tipo'] !== 'liquidada' : $d['tipo'] === $filtro)));
            $recientes = $repo->cobrosRecientes();
            $tablero = tablero($repo);
            $grafica = cobradoPorDia($repo, 7);
            foreach ($recientes as &$r) $r['codigo'] = codigoCobro((int)$r['cobro_id'], $llave);
            unset($r);
        }
    } catch (ErrorNegocio $x) {
        if ($api) json(404, ['ok' => false, 'error' => $x->getMessage()]);
        $_SESSION['aviso'] = $x->getMessage();
        $_SESSION['error'] = true;
        // Si falla "Nueva deuda" (monto mal escrito, etc.) se conserva lo que el usuario ya escribio
        if ($accion === 'registrar') $_SESSION['borrador'] = ['cliente' => substr($str($_POST, 'cliente'), 0, 100), 'concepto' => substr($str($_POST, 'concepto'), 0, 200), 'monto' => substr($str($_POST, 'monto'), 0, 12),
            'telefono' => substr($str($_POST, 'telefono'), 0, 20), 'vence' => substr($str($_POST, 'vence'), 0, 10)];
        if ($accion === 'editar_deuda' && esCodigo($str($_POST, 'deuda_id'))) ir('?editar=' . $str($_POST, 'deuda_id'));
        if ($accion === 'ajustes') { $_SESSION['borrador'] = ['nombre' => substr($str($_POST, 'nombre'), 0, 100), 'correo' => substr($str($_POST, 'correo'), 0, 190)]; ir('?ajustes'); }
        ir($post && esCodigo($str($_POST, 'cobro_id')) ? '?cobro=' . $str($_POST, 'cobro_id') : '');
    } catch (Throwable $x) {
        error_log($x->getMessage());
        if ($api) json(500, ['ok' => false, 'error' => 'No se pudo consultar el cobro']);
        $fatal = 'No se pudo conectar o consultar la base de datos.' . (!empty($cfg['debug']) ? ' [' . get_class($x) . ': ' . $x->getMessage() . ']' : '');
    }
}
$aviso = $_SESSION['aviso'] ?? null; $avisoError = !empty($_SESSION['error']);
$borrador = is_array($_SESSION['borrador'] ?? null) ? $_SESSION['borrador'] : [];
if ($refresco) $aviso = null; else unset($_SESSION['aviso'], $_SESSION['error'], $_SESSION['borrador']);
$b = fn(string $k): string => is_string($borrador[$k] ?? null) ? $borrador[$k] : '';
$extrasOn = false;
try { $extrasOn = $repo instanceof Repositorio && $repo->extras(); } catch (Throwable) {}
require __DIR__ . '/app/vista.php';
