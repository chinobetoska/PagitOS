<?php
// Servidor MCP de PagitOS (Streamable HTTP, sin estado)
require __DIR__ . '/app/conexion/Conexion.php';
require __DIR__ . '/app/tools.php';
require __DIR__ . '/app/cuentas.php';
require __DIR__ . '/app/web.php';
require __DIR__ . '/app/oauth.php';
require __DIR__ . '/app/tablero.php';
require __DIR__ . '/app/reportes.php';

function salir(int $http, ?array $body = null): void {
    http_response_code($http);
    if ($body !== null) {
        header('Content-Type: application/json');
        echo json_encode($body, JSON_UNESCAPED_UNICODE);
    }
    exit;
}
function ok($id, $res): void { salir(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $res]); }
function falla($id, int $cod, string $msg, int $http = 200): void {
    salir($http, ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $cod, 'message' => $msg]]);
}

// Enlaces para el asistente. El MCP solo usa la base real: nunca resuelve ni genera enlaces de un demo.
// El asistente solo prepara: la confirmacion ocurre en la pantalla con sesion iniciada.
function conEnlaces(array $cfg, string $nombre, array $r, int $negocio = 0): array {
    if ($nombre === 'preparar_cobro' && isset($r['cobro_id'])) {
        try { $r['aprobar_url'] = urlAprobar($cfg, (int)$r['cobro_id']); } catch (RuntimeException) { return $r; } // sin APP_KEY no hay enlace
        $r['resumen'] = 'Cobro #' . $r['cobro_id'] . ' preparado: ' . $r['cliente'] . ' · ' . pesos($r['monto_centavos']) . ' (' . $r['concepto'] . '). Saldo de la deuda: ' . pesos($r['saldo_centavos']) . '.';
        $r['siguiente'] = 'Muestra el resumen y pide al usuario abrir aprobar_url para confirmar el cobro en PagitOS. No lo confirmes tu.';
    }
    if ($nombre === 'cancelar_cobro' && ($r['cancelado'] ?? null) === false) {
        try { $r['cancelar_url'] = urlAprobar($cfg, (int)$r['cobro_id']) . '&para=cancelar'; } catch (RuntimeException) {}
    }
    if ($nombre === 'registrar_pago_efectivo' && isset($r['cobro_id'])) {
        try { $r['recibo_url'] = urlRecibo($cfg, (int)$r['cobro_id'], null); } catch (RuntimeException) {}
    }
    if ($nombre === 'cobros_pendientes') {
        foreach ($r['cobros'] as &$c) { try { if ($c['estado'] === 'preparado') $c['aprobar_url'] = urlAprobar($cfg, $c['cobro_id']); } catch (RuntimeException) {} }
        unset($c);
    }
    if ($nombre === 'historial_cliente' && isset($r['cliente'])) {
        try { $r['estado_cuenta_url'] = urlCuenta($cfg, $negocio, $r['cliente'], null); } catch (RuntimeException) {}
    }
    if ($nombre === 'historial_cliente' && isset($r['pagos'])) {
        foreach ($r['pagos'] as &$p) { try { $p['recibo_url'] = urlRecibo($cfg, $p['cobro_id'], null); } catch (RuntimeException) {} }
        unset($p);
    }
    if ($nombre === 'resumen_cobranza' && isset($r['recientes'])) {
        foreach ($r['recientes'] as &$c) {
            try {
                if ($c['estado'] === 'pagado') $c['recibo_url'] = urlRecibo($cfg, $c['cobro_id'], null);
                if ($c['estado'] === 'preparado') $c['aprobar_url'] = urlAprobar($cfg, $c['cobro_id']);
            } catch (RuntimeException) {}
        }
        unset($c);
    }
    return $r;
}

$ruta = getenv('PAGITOS_CONFIG') ?: __DIR__ . '/app/config.php';
if (!is_file($ruta)) falla(null, -32603, 'Falta config.php', 500);
$cfg = require $ruta;

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
// Acceso y negocio: token OAuth (claude.ai y la app del celular), token MCP del negocio (pgt_...)
// o el MCP_TOKEN fijo del .env, que es del negocio principal (1).
$negocioId = null; $cuentas = null;
if (strlen($cfg['mcp_token']) >= 32 && hash_equals('Bearer ' . $cfg['mcp_token'], $auth)) {
    $negocioId = 1;
} elseif (preg_match('/^Bearer (\S+)$/', $auth, $mt)) {
    try {
        if (str_starts_with($mt[1], 'pgt_')) {
            $cuentas = Conexion::cuentas($cfg);
            $negocioId = negocioDeTokenMcp($cuentas, $mt[1]);
        } elseif ($d = oauthVerificar($cfg, 'acc', $mt[1])) {
            $negocioId = (int)($d['ng'] ?? 1); // tokens de antes de multinegocio: negocio principal
        }
    } catch (Throwable $e) { error_log('mcp auth: ' . $e->getMessage()); $negocioId = null; }
}
if (!$negocioId) {
    header('WWW-Authenticate: Bearer resource_metadata="' . urlBase($cfg) . '/.well-known/oauth-protected-resource"');
    falla(null, -32001, 'No autorizado', 401);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: POST'); salir(405); }

$m = json_decode(file_get_contents('php://input'), true);
if (!is_array($m) || !isset($m['method'])) falla(null, -32600, 'Peticion invalida', 400);
if (!array_key_exists('id', $m)) salir(202); // notificaciones
$id = $m['id'];
$p = is_array($m['params'] ?? null) ? $m['params'] : [];
// Modo del negocio: los negocios nuevos son simulados aunque el servidor cobre de verdad.
$modo = function () use (&$cuentas, $cfg, $negocioId): bool {
    $cuentas ??= Conexion::cuentas($cfg);
    $n = $cuentas->negocio($negocioId) ?? throw new ErrorNegocio('Negocio no encontrado');
    return negocioSimulado($cfg, $n);
};

switch ($m['method']) {
    case 'initialize':
        $versiones = ['2025-03-26', '2025-06-18', '2025-11-25'];
        $v = in_array($p['protocolVersion'] ?? '', $versiones, true) ? $p['protocolVersion'] : '2025-06-18';
        ok($id, ['protocolVersion' => $v, 'capabilities' => ['tools' => new stdClass()], 'serverInfo' => ['name' => 'pagitos', 'version' => '0.1.0']]);
    case 'ping':
        ok($id, new stdClass());
    case 'tools/list':
        try { $sim = $modo(); } catch (Throwable $e) { error_log($e->getMessage()); falla($id, -32603, 'Error interno'); }
        ok($id, ['tools' => definiciones($sim)]);
    case 'tools/call':
        try {
            $sim = $modo();
            $repo = Conexion::repositorio($cfg, negocio: $negocioId);
            $nombre = (string)($p['name'] ?? '');
            $args = (array)($p['arguments'] ?? []);
            $r = conEnlaces($cfg, $nombre, $nombre === 'texto_recordatorio' // necesita el nombre del negocio para el mensaje
                ? textoRecordatorio($repo, texto($args, 'cliente', 100), (string)(($cuentas ??= Conexion::cuentas($cfg))->negocio($negocioId)['nombre'] ?? ''),
                    fn(string $c): string => urlCuenta($cfg, $negocioId, $c, null))
                : ejecutar($repo, $sim, $nombre, $args), $negocioId);
            ok($id, ['content' => [['type' => 'text', 'text' => json_encode($r, JSON_UNESCAPED_UNICODE)]]]);
        } catch (ErrorNegocio $e) {
            ok($id, ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true]);
        } catch (Throwable $e) {
            error_log($e->getMessage());
            ok($id, ['content' => [['type' => 'text', 'text' => 'Error interno']], 'isError' => true]);
        }
    default:
        falla($id, -32601, 'Metodo no soportado');
}
