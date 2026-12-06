<?php
// Servidor MCP de PagitOS (Streamable HTTP, sin estado)
require __DIR__ . '/app/conexion/Conexion.php';
require __DIR__ . '/app/datos/RepositorioSql.php';
require __DIR__ . '/app/tools.php';
require __DIR__ . '/app/web.php';
require __DIR__ . '/app/oauth.php';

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
function conEnlaces(array $cfg, string $nombre, array $r): array {
    if ($nombre === 'preparar_cobro' && isset($r['cobro_id'])) {
        try { $r['aprobar_url'] = urlAprobar($cfg, (int)$r['cobro_id']); } catch (RuntimeException) { return $r; } // sin APP_KEY no hay enlace
        $r['resumen'] = 'Cobro #' . $r['cobro_id'] . ' preparado: ' . $r['cliente'] . ' · ' . pesos($r['monto_centavos']) . ' (' . $r['concepto'] . '). Saldo de la deuda: ' . pesos($r['saldo_centavos']) . '.';
        $r['siguiente'] = 'Muestra el resumen y pide al usuario abrir aprobar_url para confirmar el cobro en PagitOS. No lo confirmes tu.';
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
// Acceso: token fijo del .env (Claude Code, curl) o token OAuth (claude.ai y la app del celular).
$autorizado = strlen($cfg['mcp_token']) >= 32 && hash_equals('Bearer ' . $cfg['mcp_token'], $auth);
if (!$autorizado && preg_match('/^Bearer (\S+)$/', $auth, $mt)) {
    try { $autorizado = oauthVerificar($cfg, 'acc', $mt[1]) !== null; } catch (Throwable) { $autorizado = false; }
}
if (!$autorizado) {
    header('WWW-Authenticate: Bearer resource_metadata="' . urlBase($cfg) . '/.well-known/oauth-protected-resource"');
    falla(null, -32001, 'No autorizado', 401);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: POST'); salir(405); }

$m = json_decode(file_get_contents('php://input'), true);
if (!is_array($m) || !isset($m['method'])) falla(null, -32600, 'Peticion invalida', 400);
if (!array_key_exists('id', $m)) salir(202); // notificaciones
$id = $m['id'];
$p = is_array($m['params'] ?? null) ? $m['params'] : [];
$sim = (bool)$cfg['simulado'];

switch ($m['method']) {
    case 'initialize':
        $versiones = ['2025-03-26', '2025-06-18', '2025-11-25'];
        $v = in_array($p['protocolVersion'] ?? '', $versiones, true) ? $p['protocolVersion'] : '2025-06-18';
        ok($id, ['protocolVersion' => $v, 'capabilities' => ['tools' => new stdClass()], 'serverInfo' => ['name' => 'pagitos', 'version' => '0.1.0']]);
    case 'ping':
        ok($id, new stdClass());
    case 'tools/list':
        ok($id, ['tools' => definiciones($sim)]);
    case 'tools/call':
        try {
            $repo = new RepositorioSql(Conexion::abrir($cfg));
            $nombre = (string)($p['name'] ?? '');
            $r = conEnlaces($cfg, $nombre, ejecutar($repo, $sim, $nombre, (array)($p['arguments'] ?? [])));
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
