<?php
// Endpoints OAuth para conectar PagitOS a Claude (celular y web): metadatos, registro, autorizar y token.
// Las rutas limpias (/oauth/authorize, /.well-known/...) llegan aqui por .htaccess.
require __DIR__ . '/app/conexion/Conexion.php';
require __DIR__ . '/app/datos/CuentasSql.php';
require __DIR__ . '/app/tools.php';
require __DIR__ . '/app/cuentas.php';
require __DIR__ . '/app/web.php';
require __DIR__ . '/app/oauth.php';
require __DIR__ . '/app/google.php';

$ruta = getenv('PAGITOS_CONFIG') ?: __DIR__ . '/app/config.php';
if (!is_file($ruta)) { http_response_code(503); exit('PagitOS: falta app/config.php'); }
$cfg = require $ruta;
$base = urlBase($cfg);
$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = rtrim((string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');

function json_out(int $http, array $d): never {
    http_response_code($http);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    header('Pragma: no-cache');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function oerr(string $error, string $desc, int $http = 400): never { json_out($http, ['error' => $error, 'error_description' => $desc]); }
function volver(string $ru, array $q): never {
    header('Location: ' . $ru . (str_contains($ru, '?') ? '&' : '?') . http_build_query($q), true, 302);
    exit;
}
function pagina(string $titulo, string $html, int $http = 200): never {
    http_response_code($http);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'");
    echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . e($titulo) . '</title><style>'
       . 'body{font-family:system-ui,sans-serif;background:#f6f7f9;margin:0;padding:24px;color:#1b1f24}'
       . '.t{max-width:420px;margin:8vh auto;background:#fff;border-radius:16px;padding:24px;box-shadow:0 2px 12px #0001}'
       . 'h1{font-size:1.25rem;margin:0 0 12px}p{line-height:1.45;margin:8px 0}input{width:100%;box-sizing:border-box;padding:12px;font-size:1rem;border:1px solid #c9ced6;border-radius:10px;margin:12px 0}'
       . 'button{width:100%;padding:12px;font-size:1rem;border:0;border-radius:10px;background:#1f6feb;color:#fff;margin-top:6px}'
       . 'button.s{background:#e9ecf0;color:#1b1f24}a.g{display:flex;gap:10px;align-items:center;justify-content:center;padding:12px;border:1px solid #c9ced6;border-radius:10px;color:#1b1f24;text-decoration:none;margin:12px 0}.m{color:#5b6470;font-size:.9rem}.x{color:#b3261e}'
       . '</style></head><body><div class="t">' . $html . '</div></body></html>';
    exit;
}

// ---------- Metadatos (RFC 9728 y RFC 8414) ----------
if (str_contains($path, 'oauth-protected-resource')) {
    header('Access-Control-Allow-Origin: *');
    json_out(200, [
        'resource' => $base . '/mcp.php',
        'authorization_servers' => [$base],
        'bearer_methods_supported' => ['header'],
        'scopes_supported' => ['pagitos'],
    ]);
}
if (str_contains($path, 'oauth-authorization-server') || str_contains($path, 'openid-configuration')) {
    header('Access-Control-Allow-Origin: *');
    json_out(200, [
        'issuer' => $base,
        'authorization_endpoint' => $base . '/oauth/authorize',
        'token_endpoint' => $base . '/oauth/token',
        'registration_endpoint' => $base . '/oauth/register',
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'code_challenge_methods_supported' => ['S256'],
        'token_endpoint_auth_methods_supported' => ['none'],
        'scopes_supported' => ['pagitos'],
    ]);
}

try { oauthLlave($cfg); }
catch (Throwable $x) { error_log('oauth: ' . $x->getMessage()); oerr('server_error', 'OAuth no esta configurado (falta APP_KEY)', 500); }

// ---------- Registro dinamico de clientes (RFC 7591), sin estado ----------
if (str_ends_with($path, '/oauth/register')) {
    if ($metodo !== 'POST') oerr('invalid_request', 'Usa POST', 405);
    $b = json_decode(file_get_contents('php://input'), true);
    $uris = is_array($b) && is_array($b['redirect_uris'] ?? null) ? array_values($b['redirect_uris']) : [];
    if (!$uris || count($uris) > 5) oerr('invalid_redirect_uri', 'redirect_uris es obligatorio (maximo 5)');
    foreach ($uris as $u) {
        if (!is_string($u) || strlen($u) > 300 || !redirectPermitido($cfg, $u)) oerr('invalid_redirect_uri', 'Ese redirect_uri no esta permitido');
    }
    $nombre = is_string($b['client_name'] ?? null) ? mb_substr(trim($b['client_name']), 0, 60) : 'Cliente MCP';
    $cid = oauthFirmar($cfg, 'cli', ['ru' => $uris, 'n' => $nombre], 10 * 365 * 86400);
    json_out(201, [
        'client_id' => $cid,
        'client_id_issued_at' => time(),
        'client_name' => $nombre,
        'redirect_uris' => $uris,
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
    ]);
}

// ---------- Autorizar: entras con Google (o correo y clave) y confirmas ----------
if (str_ends_with($path, '/oauth/authorize')) {
    $src = $metodo === 'POST' ? $_POST : $_GET;
    $s = fn(string $k): string => is_string($src[$k] ?? null) ? $src[$k] : '';

    // Sesion web de PagitOS (la misma cookie de index.php): si el dueno ya entro, incluso con Google, solo confirma.
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
    session_start();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
    $sesionId = !empty($_SESSION['dentro']) && !isset($_SESSION['demo']) && time() - (int)($_SESSION['visto'] ?? time()) <= 8 * 3600
        ? (int)($_SESSION['negocio'] ?? 0) : 0;

    if ($s('req') !== '') {
        $r = oauthVerificar($cfg, 'req', $s('req'));
        if (!$r) pagina('Solicitud vencida', '<h1>Solicitud vencida</h1><p>Vuelve a conectar desde Claude.</p>', 400);
        $cli = ['n' => $r['n']];
        $ru = $r['ru']; $estado = $r['st']; $cc = $r['cc']; $cid = $r['ci'];
    } else {
        $cid = $s('client_id');
        $cli = oauthVerificar($cfg, 'cli', $cid);
        $ru = $s('redirect_uri');
        if (!$cli) pagina('Cliente no valido', '<h1>Cliente no válido</h1><p>Vuelve a conectar desde Claude.</p>', 400);
        if (!in_array($ru, $cli['ru'], true)) pagina('Redirección no válida', '<h1>Redirección no válida</h1>', 400);
        $estado = substr($s('state'), 0, 500);
        $cc = $s('code_challenge');
        if ($s('response_type') !== 'code') volver($ru, ['error' => 'unsupported_response_type', 'state' => $estado]);
        if (!preg_match('/^[A-Za-z0-9_-]{43,128}$/', $cc) || $s('code_challenge_method') !== 'S256')
            volver($ru, ['error' => 'invalid_request', 'error_description' => 'Se requiere PKCE S256', 'state' => $estado]);
    }
    $req = oauthFirmar($cfg, 'req', ['ci' => $cid, 'ru' => $ru, 'st' => $estado, 'cc' => $cc, 'n' => $cli['n']], 600);
    $host = (string)parse_url($ru, PHP_URL_HOST);

    $aviso = '';
    if ($metodo === 'POST') {
        if ($s('decision') === 'cancelar') volver($ru, ['error' => 'access_denied', 'state' => $estado]);
        try {
            if ($s('modo') === 'sesion') {
                // Confirmacion con la sesion ya abierta (Google o correo): el token CSRF evita que otro sitio la dispare
                if (!$sesionId || !hash_equals($_SESSION['csrf'], $s('csrf'))) throw new ErrorNegocio('Tu sesión de PagitOS venció. Entra de nuevo.');
                $n = Conexion::cuentas($cfg)->negocio($sesionId);
                if (!$n) throw new ErrorNegocio('No encontramos tu negocio. Entra de nuevo.');
            } else {
                $n = entrarNegocio(Conexion::cuentas($cfg), $cfg, $s('correo'), $s('clave'));
            }
            // El codigo y los tokens llevan el negocio: Claude solo vera sus deudas y cobros
            $code = oauthFirmar($cfg, 'cod', ['ci' => $cid, 'ru' => $ru, 'cc' => $cc, 'ng' => (int)$n['id']], 300);
            volver($ru, ['code' => $code, 'state' => $estado]);
        } catch (ErrorNegocio $x) {
            $aviso = $x->getMessage();
            if ($s('modo') === 'sesion') $sesionId = 0;
        } catch (Throwable $x) {
            error_log('oauth: ' . $x->getMessage());
            $aviso = 'No se pudo conectar con la base de datos.';
        }
    }

    $intro = '<h1>Conectar PagitOS</h1>'
        . '<p><b>' . e($cli['n']) . '</b> (' . e($host) . ') quiere conectarse a tu negocio en PagitOS.</p>'
        . '<p class="m">Podrá consultar y registrar deudas y preparar cobros. Los cobros reales se confirman solo en la pantalla de PagitOS.</p>'
        . ($aviso ? '<p class="x">' . e($aviso) . '</p>' : '');

    // Con sesion abierta: un toque para permitir
    if ($sesionId && $s('otra') === '') {
        try { $neg = Conexion::cuentas($cfg)->negocio($sesionId); } catch (Throwable $x) { $neg = null; }
        if ($neg) {
            pagina('Conectar PagitOS', $intro
                . '<p>Vas a conectar el negocio <b>' . e((string)$neg['nombre']) . '</b>.</p>'
                . '<form method="post" action="' . e($base) . '/oauth/authorize">'
                . '<input type="hidden" name="req" value="' . e($req) . '"><input type="hidden" name="modo" value="sesion">'
                . '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'
                . '<button type="submit" name="decision" value="permitir">Permitir</button>'
                . '<button type="submit" name="decision" value="cancelar" class="s" formnovalidate>Cancelar</button></form>'
                . '<p class="m"><a href="' . e($base) . '/oauth/authorize?req=' . e(urlencode($req)) . '&otra=1">Usar otra cuenta</a></p>');
        }
    }

    // Sin sesion: Google (si esta activo) o correo y clave
    $google = '';
    try {
        if (googleConfigurado($cfg) && Conexion::cuentas($cfg)->googleDisponible()) {
            $google = '<a class="g" href="' . e($base) . '/google.php?mcp=' . e(urlencode($req)) . '">' . logoGoogle() . ' Continuar con Google</a>'
                . '<p class="m" style="text-align:center">o con tu correo y clave</p>';
        }
    } catch (Throwable $x) { error_log('oauth google: ' . $x->getMessage()); }
    pagina('Conectar PagitOS', $intro . $google
        . '<form method="post" action="' . e($base) . '/oauth/authorize" autocomplete="off">'
        . '<input type="hidden" name="req" value="' . e($req) . '">'
        . '<input type="email" name="correo" placeholder="Correo de tu negocio" required autocomplete="email">'
        . '<input type="password" name="clave" placeholder="Tu clave de PagitOS" required autocomplete="current-password">'
        . '<button type="submit" name="decision" value="permitir">Permitir</button>'
        . '<button type="submit" name="decision" value="cancelar" class="s" formnovalidate>Cancelar</button>'
        . '</form>');
}

// ---------- Token ----------
if (str_ends_with($path, '/oauth/token')) {
    if ($metodo !== 'POST') oerr('invalid_request', 'Usa POST', 405);
    $s = fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    $tipo = $s('grant_type');
    $cid = $s('client_id');
    if (!oauthVerificar($cfg, 'cli', $cid)) oerr('invalid_client', 'client_id no valido', 401);

    if ($tipo === 'authorization_code') {
        $c = oauthVerificar($cfg, 'cod', $s('code'));
        $ver = $s('code_verifier');
        if (!$c || !hash_equals($c['ci'], $cid) || !hash_equals($c['ru'], $s('redirect_uri')))
            oerr('invalid_grant', 'Codigo no valido o vencido');
        if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $ver) || !hash_equals($c['cc'], b64u(hash('sha256', $ver, true))))
            oerr('invalid_grant', 'PKCE no coincide');
    } elseif ($tipo === 'refresh_token') {
        $c = oauthVerificar($cfg, 'ref', $s('refresh_token'));
        if (!$c || !hash_equals($c['ci'], $cid)) oerr('invalid_grant', 'refresh_token no valido o vencido');
    } else {
        oerr('unsupported_grant_type', 'Solo authorization_code y refresh_token');
    }

    $ng = (int)($c['ng'] ?? 1); // refresh de antes de multinegocio: negocio principal
    json_out(200, [
        'access_token' => oauthFirmar($cfg, 'acc', ['ci' => $cid, 'ng' => $ng], 3600),
        'token_type' => 'Bearer',
        'expires_in' => 3600,
        'refresh_token' => oauthFirmar($cfg, 'ref', ['ci' => $cid, 'ng' => $ng], 60 * 86400),
        'scope' => 'pagitos',
    ]);
}

http_response_code(404);
echo 'No encontrado';
