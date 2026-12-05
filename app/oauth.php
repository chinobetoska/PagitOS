<?php
// OAuth 2.1 SIN ESTADO para conectores MCP (claude.ai y la app del celular).
// Todo (cliente, codigo, token) es un texto firmado con HMAC: no usa base de datos ni tablas nuevas.
// Revocar todo: cambia APP_KEY, o pon OAUTH_MIN_IAT con la hora actual (segundos Unix) en el .env.

function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64ud(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/'), true); }

function oauthLlave(array $cfg): string {
    $k = (string)($cfg['app_key'] ?? '');
    if (strlen($k) < 32) throw new RuntimeException('Define APP_KEY (32 caracteres o mas) en el .env para usar OAuth');
    return hash_hmac('sha256', 'pagitos-oauth-v1', $k, true);
}

function oauthFirmar(array $cfg, string $tipo, array $datos, int $vida): string {
    $datos['t'] = $tipo;
    $datos['iat'] = time();
    $datos['exp'] = time() + $vida;
    $cuerpo = b64u(json_encode($datos, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    return $cuerpo . '.' . b64u(hash_hmac('sha256', $cuerpo, oauthLlave($cfg), true));
}

function oauthVerificar(array $cfg, string $tipo, string $token): ?array {
    $p = explode('.', $token);
    if (count($p) !== 2 || $p[0] === '' || $p[1] === '') return null;
    $esperada = b64u(hash_hmac('sha256', $p[0], oauthLlave($cfg), true));
    if (!hash_equals($esperada, $p[1])) return null;
    $d = json_decode(b64ud($p[0]), true);
    if (!is_array($d) || ($d['t'] ?? '') !== $tipo || (int)($d['exp'] ?? 0) < time()) return null;
    if ((int)($d['iat'] ?? 0) < (int)($cfg['oauth_min_iat'] ?? 0)) return null;
    return $d;
}

// Solo claude.ai / claude.com (o lo que pongas en OAUTH_REDIRECT_HOSTS) y localhost para pruebas.
function redirectPermitido(array $cfg, string $u): bool {
    $p = parse_url($u);
    if (!$p || empty($p['host']) || isset($p['fragment']) || isset($p['user']) || isset($p['pass'])) return false;
    $host = strtolower($p['host']);
    $esquema = strtolower($p['scheme'] ?? '');
    if ($esquema === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) return true;
    $hosts = $cfg['oauth_redirect_hosts'] ?? ['claude.ai', 'claude.com'];
    return $esquema === 'https' && in_array($host, $hosts, true);
}

// Freno a la fuerza bruta de la clave: 5 fallos y espera de 15 minutos por IP.
function claveBloqueada(): bool {
    $f = sys_get_temp_dir() . '/pagitos_oauth_' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '?');
    $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    return is_array($d) && ($d['n'] ?? 0) >= 5 && time() - ($d['t'] ?? 0) < 900;
}
function claveFallo(): void {
    $f = sys_get_temp_dir() . '/pagitos_oauth_' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '?');
    $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    $d = (is_array($d) && time() - ($d['t'] ?? 0) < 900) ? ['n' => ($d['n'] ?? 0) + 1, 't' => $d['t']] : ['n' => 1, 't' => time()];
    @file_put_contents($f, json_encode($d), LOCK_EX);
}
function claveOk(): void {
    @unlink(sys_get_temp_dir() . '/pagitos_oauth_' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '?'));
}
