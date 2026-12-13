<?php
// LOGICA DE CUENTAS: registro abierto, entrada con correo y clave, y tokens MCP por negocio.
// Solo habla con el contrato Cuentas. Requiere tools.php (ErrorNegocio).

const INTENTOS_VENTANA = 900;  // 15 minutos
// Fallos permitidos en la ventana. Por IP es mas alto: en un evento muchos comparten la misma red.
const INTENTOS_MAX = ['correo' => 5, 'ip' => 20, 'registro' => 10];

function correoValido(string $c): string {
    $c = strtolower(trim($c));
    if (strlen($c) > 190 || !filter_var($c, FILTER_VALIDATE_EMAIL)) throw new ErrorNegocio('Escribe un correo válido');
    return $c;
}

function ipCliente(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? '?'); }

function frenoIntentos(Cuentas $cu, array $claves): void {
    foreach ($claves as $k) {
        $max = INTENTOS_MAX[strstr($k, ':', true)] ?? 5;
        if ($cu->intentos($k, time() - INTENTOS_VENTANA) >= $max) throw new ErrorNegocio('Demasiados intentos. Espera 15 minutos.');
    }
}

// Devuelve el negocio. La primera vez, el dueno del negocio principal entra con su correo y la clave
// de siempre (UI_PASSWORD_HASH): el negocio 1, con los datos de antes, queda a su nombre.
function entrarNegocio(Cuentas $cu, array $cfg, string $correo, string $clave): array {
    $correo = correoValido($correo);
    $kc = 'correo:' . $correo; $ki = 'ip:' . ipCliente();
    frenoIntentos($cu, [$kc, $ki]);
    $n = $cu->negocioPorCorreo($correo);
    if ($n && $n['password_hash'] !== '' && password_verify($clave, $n['password_hash'])) {
        $cu->borrarIntentos($kc);
        return $cu->negocio((int)$n['id']);
    }
    $legado = (string)($cfg['ui_password_hash'] ?? '');
    // Si PRINCIPAL_CORREO esta definido, solo ese correo reclama el negocio 1. Si esta escrito pero no se lee como
    // correo (config.php lo deja en ''), nadie lo reclama: un .env mal escrito nunca abre la puerta.
    $dueno = (string)($cfg['principal_correo'] ?? '');
    $duenoEscrito = trim((string)($cfg['principal_correo_crudo'] ?? $dueno)) !== '';
    if (!$n && $legado !== '' && (!$duenoEscrito || ($dueno !== '' && hash_equals(strtolower(trim($dueno)), $correo))) && password_verify($clave, $legado)
        && $cu->reclamarPrincipal((string)($cfg['negocio'] ?? 'Mi negocio'), $correo, password_hash($clave, PASSWORD_DEFAULT))) {
        return $cu->negocio(1);
    }
    $cu->registrarIntento($kc);
    $cu->registrarIntento($ki);
    sleep(1);
    throw new ErrorNegocio('Correo o clave incorrectos');
}

function registrarNegocio(Cuentas $cu, string $nombre, string $correo, string $clave): array {
    $nombre = trim(preg_replace('/\s+/u', ' ', $nombre));
    if ($nombre === '' || mb_strlen($nombre) > 100) throw new ErrorNegocio('Escribe el nombre de tu negocio (máximo 100 letras)');
    $correo = correoValido($correo);
    if (strlen($clave) < 8 || strlen($clave) > 200) throw new ErrorNegocio('La clave debe tener al menos 8 caracteres');
    $ki = 'registro:' . ipCliente();
    frenoIntentos($cu, [$ki]);
    $cu->registrarIntento($ki); // maximo 10 registros por IP cada 15 minutos
    if ($correo === CuentasSql::PENDIENTE || $cu->negocioPorCorreo($correo)) throw new ErrorNegocio('Ese correo ya tiene cuenta. Entra con tu clave.');
    try {
        $id = $cu->crearNegocio($nombre, $correo, password_hash($clave, PASSWORD_DEFAULT));
    } catch (PDOException) {
        throw new ErrorNegocio('Ese correo ya tiene cuenta. Entra con tu clave.'); // carrera con otro registro igual
    }
    return $cu->negocio($id);
}

// Ajustes del negocio: nombre, correo y clave. Siempre pide la clave actual (con el mismo freno que al entrar).
// Devuelve lo que cambio: ['nombre' => bool, 'correo' => bool, 'clave' => bool].
// $soloGoogle: la cuenta se creo con Google y aun no tiene clave; su sesion ya la confirmo Google.
function ajustarNegocio(Cuentas $cu, int $id, string $claveActual, string $nombre, string $correo, string $nueva, string $repetir, bool $soloGoogle = false): array {
    $n = $cu->negocio($id) ?? throw new ErrorNegocio('Negocio no encontrado');
    $kc = 'correo:' . $n['correo'];
    frenoIntentos($cu, [$kc, 'ip:' . ipCliente()]);
    $conHash = $cu->negocioPorCorreo((string)$n['correo']);
    $soloGoogle = $soloGoogle && $conHash && $conHash['password_hash'] === '' && $cu->googleDe($id) !== null;
    if (!$soloGoogle && (!$conHash || $conHash['password_hash'] === '' || !password_verify($claveActual, $conHash['password_hash']))) {
        $cu->registrarIntento($kc); $cu->registrarIntento('ip:' . ipCliente());
        sleep(1);
        throw new ErrorNegocio('Tu clave actual no es correcta');
    }
    $cu->borrarIntentos($kc);
    $nombre = trim(preg_replace('/\s+/u', ' ', $nombre));
    if ($nombre === '' || mb_strlen($nombre) > 100) throw new ErrorNegocio('Escribe el nombre de tu negocio (máximo 100 letras)');
    $correo = correoValido($correo);
    if ($correo !== $n['correo'] && ($correo === CuentasSql::PENDIENTE || $cu->negocioPorCorreo($correo))) throw new ErrorNegocio('Ese correo ya lo usa otra cuenta');
    $hash = null;
    if ($nueva !== '' || $repetir !== '') {
        if (strlen($nueva) < 8 || strlen($nueva) > 200) throw new ErrorNegocio('La clave nueva debe tener al menos 8 caracteres');
        if (!hash_equals($nueva, $repetir)) throw new ErrorNegocio('Las dos claves nuevas no coinciden');
        $hash = password_hash($nueva, PASSWORD_DEFAULT);
    }
    $cambio = ['nombre' => $nombre !== $n['nombre'], 'correo' => $correo !== $n['correo'], 'clave' => $hash !== null];
    if (!in_array(true, $cambio, true)) return $cambio;
    try { $cu->actualizarNegocio($id, $nombre, $correo, $hash); }
    catch (PDOException) { throw new ErrorNegocio('Ese correo ya lo usa otra cuenta'); }
    return $cambio;
}

// Cobros reales solo si el servidor no esta en simulado Y el negocio tiene modo 'real'.
// Los negocios nuevos nacen en 'simulado': su dinero no debe llegar a la cuenta de pey del servidor.
// Ademas, solo los negocios de PEY_NEGOCIOS_REALES (por defecto el 1, el del equipo) pueden cobrar de verdad:
// aunque alguien cambie 'modo' en la base, un negocio ajeno no cobra con la cuenta de pey del equipo.
function negocioSimulado(array $cfg, array $negocio): bool {
    $reales = $cfg['negocios_reales'] ?? [1];
    return !empty($cfg['simulado']) || ($negocio['modo'] ?? 'simulado') !== 'real'
        || !in_array((int)($negocio['id'] ?? 0), $reales, true);
}

// Token MCP por negocio: se muestra una sola vez; en la base solo queda su huella sha256.
function nuevoTokenMcp(Cuentas $cu, int $negocioId, string $nombre): string {
    $nombre = trim($nombre) === '' ? 'Token MCP' : mb_substr(trim($nombre), 0, 100);
    if (count($cu->tokens($negocioId)) >= 20) throw new ErrorNegocio('Máximo 20 tokens activos. Revoca alguno.');
    $token = 'pgt_' . bin2hex(random_bytes(24));
    $cu->crearToken($negocioId, $nombre, hash('sha256', $token));
    return $token;
}
function negocioDeTokenMcp(Cuentas $cu, string $token): ?int {
    return str_starts_with($token, 'pgt_') ? $cu->negocioPorToken(hash('sha256', $token)) : null;
}
