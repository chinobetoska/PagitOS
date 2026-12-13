<?php
// ENTRAR CON GOOGLE (OpenID Connect, flujo de codigo con PKCE). Requiere tools.php y cuentas.php.
//
// Seguridad:
// - state (contra CSRF de inicio de sesion), nonce (contra repeticion del id_token) y PKCE (contra robo del codigo).
// - El id_token se pide directo a Google por HTTPS con el client_secret, asi que no hace falta revisar su firma
//   (OpenID Connect Core 3.1.3.7); igual se revisan iss, aud, exp, nonce y que el correo este verificado.
// - Se entra por google_sub (id permanente de la cuenta), nunca solo por el correo: si ya hay un negocio con ese
//   correo y sin Google, la primera vez se pide su clave para vincularlo. Asi nadie se apodera de una cuenta
//   creando un Google con el mismo correo.

const GOOGLE_VIGENCIA = 600; // 10 minutos para volver de Google y para terminar de vincular o registrar

function googleConfigurado(array $cfg): bool {
    return ($cfg['google']['client_id'] ?? '') !== '' && ($cfg['google']['client_secret'] ?? '') !== '' && ($cfg['app_url'] ?? '') !== '';
}

function googleRegreso(array $cfg): string { return rtrim((string)$cfg['app_url'], '/') . '/google.php'; }

function b64url(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }

// Arma la URL de Google y guarda en la sesion lo necesario para revisar el regreso
function googleInicio(array $cfg): string {
    $verificador = b64url(random_bytes(32));
    $_SESSION['google'] = ['state' => b64url(random_bytes(24)), 'nonce' => b64url(random_bytes(24)), 'verificador' => $verificador, 't' => time()];
    return $cfg['google']['auth_url'] . '?' . http_build_query([
        'client_id' => $cfg['google']['client_id'], 'redirect_uri' => googleRegreso($cfg), 'response_type' => 'code',
        'scope' => 'openid email profile', 'state' => $_SESSION['google']['state'], 'nonce' => $_SESSION['google']['nonce'],
        'code_challenge' => b64url(hash('sha256', $verificador, true)), 'code_challenge_method' => 'S256', 'prompt' => 'select_account',
    ]);
}

// Revisa el regreso de Google y devuelve ['sub', 'correo', 'nombre'] de una cuenta con correo verificado
function googleRegresar(array $cfg, array $get): array {
    $g = $_SESSION['google'] ?? null;
    unset($_SESSION['google']); // un solo uso
    if (isset($get['error'])) throw new ErrorNegocio('No se completó el acceso con Google. Intenta de nuevo.');
    $state = is_string($get['state'] ?? null) ? $get['state'] : '';
    $codigo = is_string($get['code'] ?? null) ? $get['code'] : '';
    if (!is_array($g) || $state === '' || !hash_equals((string)$g['state'], $state) || time() - (int)$g['t'] > GOOGLE_VIGENCIA || $codigo === '') {
        throw new ErrorNegocio('El acceso con Google expiró o no es válido. Intenta de nuevo.');
    }
    $h = curl_init($cfg['google']['token_url']);
    $op = [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_POSTFIELDS => http_build_query([
            'code' => $codigo, 'client_id' => $cfg['google']['client_id'], 'client_secret' => $cfg['google']['client_secret'],
            'redirect_uri' => googleRegreso($cfg), 'grant_type' => 'authorization_code', 'code_verifier' => $g['verificador'],
        ]),
    ];
    if (($cfg['ca_bundle'] ?? '') !== '') $op[CURLOPT_CAINFO] = $cfg['ca_bundle']; // p. ej. cacert.pem en Windows
    curl_setopt_array($h, $op);
    $texto = curl_exec($h);
    $http = curl_getinfo($h, CURLINFO_RESPONSE_CODE);
    if ($texto === false || $http !== 200) {
        error_log("google token HTTP $http: " . substr((string)$texto ?: curl_error($h), 0, 300));
        throw new ErrorNegocio('Google no respondió. Intenta de nuevo en un momento.');
    }
    $r = json_decode((string)$texto, true);
    $partes = explode('.', (string)($r['id_token'] ?? ''));
    $c = count($partes) === 3 ? json_decode((string)base64_decode(strtr($partes[1], '-_', '+/')), true) : null;
    $ahora = time();
    if (!is_array($c)
        || !in_array($c['iss'] ?? '', ['https://accounts.google.com', 'accounts.google.com'], true)
        || !in_array($cfg['google']['client_id'], (array)($c['aud'] ?? []), true)
        || (int)($c['exp'] ?? 0) < $ahora - 60
        || !hash_equals((string)$g['nonce'], (string)($c['nonce'] ?? ''))
        || !is_string($c['sub'] ?? null) || $c['sub'] === '' || strlen($c['sub']) > 255) {
        error_log('google: id_token no valido');
        throw new ErrorNegocio('No pudimos comprobar tu cuenta de Google. Intenta de nuevo.');
    }
    if (($c['email_verified'] ?? false) !== true && ($c['email_verified'] ?? '') !== 'true') {
        throw new ErrorNegocio('Tu cuenta de Google no tiene el correo verificado. Verifícalo o entra con correo y clave.');
    }
    $correo = correoValido((string)($c['email'] ?? ''));
    $nombre = trim(preg_replace('/\s+/u', ' ', (string)($c['name'] ?? '')));
    return ['sub' => $c['sub'], 'correo' => $correo, 'nombre' => mb_substr($nombre, 0, 80)];
}

// Que hacer con la cuenta de Google:
//  ['entrar' => negocio]  ya estaba vinculada
//  ['vincular' => negocio] hay un negocio con ese correo y sin Google: se pide su clave una vez
//  ['nuevo' => true]      no hay negocio con ese correo: se crea (si el registro esta abierto)
function googleDecidir(Cuentas $cu, array $cfg, array $g): array {
    if ($n = $cu->negocioPorGoogle($g['sub'])) return ['entrar' => $cu->negocio((int)$n['id'])];
    $n = $cu->negocioPorCorreo($g['correo']);
    if ($n) {
        if ($cu->googleDe((int)$n['id'])) throw new ErrorNegocio('Ese correo ya está vinculado a otra cuenta de Google. Entra con esa cuenta o con tu clave.');
        if ((string)$n['password_hash'] === '') throw new ErrorNegocio('Esa cuenta no tiene clave. Entra con correo y clave para activarla.');
        return ['vincular' => $n];
    }
    // El dueno del negocio principal lo reclama primero con su correo y la clave de siempre (UI_PASSWORD_HASH)
    $dueno = strtolower(trim((string)($cfg['principal_correo'] ?? '')));
    if ($dueno !== '' && hash_equals($dueno, $g['correo']) && $cu->negocioPorCorreo(Cuentas::PENDIENTE)) {
        throw new ErrorNegocio('Primero entra con tu correo y tu clave de siempre para reclamar tu negocio. Después puedes vincular Google.');
    }
    if (empty($cfg['registro'])) throw new ErrorNegocio('No hay un negocio con ese correo y el registro está cerrado.');
    return ['nuevo' => true];
}

// Primera vez con Google en un negocio que ya existe: su clave demuestra que es el dueno (mismo freno que al entrar)
function googleVincular(Cuentas $cu, array $cfg, array $pendiente, string $clave): array {
    $n = entrarNegocio($cu, $cfg, $pendiente['correo'], $clave);
    if (!$cu->vincularGoogle((int)$n['id'], $pendiente['sub'])) throw new ErrorNegocio('Ese negocio ya está vinculado a otra cuenta de Google');
    return $n;
}

function googleRegistrar(Cuentas $cu, array $pendiente, string $nombre): array {
    $nombre = trim(preg_replace('/\s+/u', ' ', $nombre));
    if ($nombre === '' || mb_strlen($nombre) > 100) throw new ErrorNegocio('Escribe el nombre de tu negocio (máximo 100 letras)');
    $ki = 'registro:' . ipCliente();
    frenoIntentos($cu, [$ki]);
    $cu->registrarIntento($ki);
    if ($cu->negocioPorCorreo($pendiente['correo'])) throw new ErrorNegocio('Ese correo ya tiene cuenta. Entra con tu clave.');
    try { $id = $cu->crearNegocioGoogle($nombre, $pendiente['correo'], $pendiente['sub']); }
    catch (PDOException) { throw new ErrorNegocio('Esa cuenta ya existe. Intenta entrar de nuevo.'); }
    return $cu->negocio($id);
}

// Logo oficial de Google ("G" de 4 colores), como lo piden sus reglas para botones de acceso
function logoGoogle(): string {
    return '<svg class="g-logo" viewBox="0 0 48 48" width="20" height="20" aria-hidden="true" focusable="false">'
        . '<path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/>'
        . '<path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/>'
        . '<path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/>'
        . '<path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/>'
        . '</svg>';
}
