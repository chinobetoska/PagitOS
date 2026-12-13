<?php
// DIAGNOSTICO DE COBROS REALES CON PEY. Revisa el .env, la base y (opcional) la conexion con pey sin crear cobros
// y SIN mostrar secretos: de cada llave solo dice si esta, su formato y su largo.
//   Web: /diagnostico.php (solo con sesion del negocio principal).   CLI: php app/diagnostico.php [--red]
// Con red: (1) GET de solo lectura a pey para saber si acepta la llave y comparar el reloj; (2) el servidor se manda a
// si mismo un evento firmado de tipo "pagitos.diagnostico" a /webhook.php, que lo acepta con 204 y lo ignora.

// Cada revision: [grupo, nombre, estado (ok | aviso | mal | info), detalle sin secretos]
function diagnosticoPey(array $cfg, bool $red = false, ?string $hostActual = null): array {
    $r = [];
    $add = function (string $g, string $n, string $e, string $d) use (&$r) { $r[] = compact('g', 'n', 'e', 'd'); };
    $pey = $cfg['pey'] ?? [];

    // Servidor
    $add('Servidor', 'PHP', version_compare(PHP_VERSION, '8.1', '>=') ? 'ok' : 'mal', PHP_VERSION . ' (se necesita 8.1 o más)');
    $add('Servidor', 'Extensión curl', extension_loaded('curl') ? 'ok' : 'mal', extension_loaded('curl') ? 'instalada' : 'falta: sin curl no se puede llamar a pey');
    try { $base = Conexion::activa($cfg); } catch (Throwable $e) { $base = null; }
    $add('Servidor', 'BASE', $base ? 'ok' : 'mal', $base ?? 'debe haber exactamente una base activa');

    // .env general
    $url = (string)($cfg['app_url'] ?? '');
    $hostUrl = (string)parse_url($url, PHP_URL_HOST);
    if (!str_starts_with($url, 'https://') || $hostUrl === '') $add('.env', 'APP_URL', 'mal', 'falta o no empieza con https://');
    elseif ($hostActual !== null && strcasecmp($hostActual, $hostUrl) !== 0) $add('.env', 'APP_URL', 'aviso', "es $hostUrl pero esta página se abrió desde $hostActual");
    else $add('.env', 'APP_URL', 'ok', $url);
    $kl = strlen((string)($cfg['app_key'] ?? ''));
    $add('.env', 'APP_KEY', $kl >= 32 ? 'ok' : 'mal', $kl >= 32 ? "definida ($kl caracteres)" : 'falta o tiene menos de 32 caracteres');
    $pc = (string)($cfg['principal_correo'] ?? '');
    $crudo = trim((string)($cfg['principal_correo_crudo'] ?? $pc));
    if ($crudo === '') $add('.env', 'PRINCIPAL_CORREO', 'aviso', 'vacío: cualquiera con la clave vieja podría reclamar el negocio 1');
    elseif ($pc === '') $add('.env', 'PRINCIPAL_CORREO', 'mal', 'no se lee como correo: déjalo así, sin nada más en la línea: PRINCIPAL_CORREO="tu@correo.com"');
    else $add('.env', 'PRINCIPAL_CORREO', 'ok', $pc);
    $add('.env', 'DEMO', empty($cfg['demo']) ? 'ok' : 'aviso', empty($cfg['demo']) ? 'apagado' : 'encendido: el reglamento no acepta cobros simulados');
    $add('.env', 'DEBUG', empty($cfg['debug']) ? 'ok' : 'aviso', empty($cfg['debug']) ? 'apagado' : 'encendido: apágalo antes de la entrega');

    // pey
    $add('pey', 'SIMULADO', empty($cfg['simulado']) ? 'ok' : 'aviso', empty($cfg['simulado']) ? 'false: cobros reales activos' : 'true: todavía no se cobra de verdad');
    $k = (string)($pey['api_key'] ?? '');
    if ($k === '') $add('pey', 'PEY_API_KEY', 'mal', 'falta');
    elseif (preg_match('/\s|["\']/', $k)) $add('pey', 'PEY_API_KEY', 'mal', 'tiene espacios o comillas de más');
    else $add('pey', 'PEY_API_KEY', 'ok', 'definida (' . strlen($k) . ' caracteres)');
    $pu = rtrim((string)($pey['url'] ?? ''), '/');
    $add('pey', 'PEY_URL', $pu === 'https://api.pey.mx' ? 'ok' : 'aviso', $pu === 'https://api.pey.mx' ? 'https://api.pey.mx (producción)' : "$pu: pey solo documenta https://api.pey.mx");
    $s = (string)($pey['webhook_secret'] ?? '');
    $llave = base64_decode(preg_replace('/^whsec_/', '', $s), true);
    if ($s === '') $add('pey', 'PEY_WEBHOOK_SECRET', 'mal', 'falta: todo webhook responderá 401');
    elseif (!str_starts_with($s, 'whsec_')) $add('pey', 'PEY_WEBHOOK_SECRET', 'aviso', 'no empieza con whsec_; revisa que sea el secreto del webhook y no la API key');
    elseif ($llave === false || strlen($llave) < 16) $add('pey', 'PEY_WEBHOOK_SECRET', 'mal', 'después de whsec_ no es base64 válido');
    else $add('pey', 'PEY_WEBHOOK_SECRET', 'ok', 'formato whsec_ válido');
    $reales = $cfg['negocios_reales'] ?? [1];
    if (!in_array(1, $reales, true)) $add('pey', 'PEY_NEGOCIOS_REALES', 'mal', 'no incluye el negocio 1');
    elseif (count($reales) > 1) $add('pey', 'PEY_NEGOCIOS_REALES', 'aviso', implode(',', $reales) . ': el reglamento prohíbe cobrar a favor de terceros');
    else $add('pey', 'PEY_NEGOCIOS_REALES', 'ok', '1 (solo el negocio del equipo)');
    if ($hostUrl !== '') $add('pey', 'URL del webhook para el portal de pey', 'info', rtrim($url, '/') . '/webhook.php');

    // Base de datos
    if ($base) {
        try {
            $n = Conexion::cuentas($cfg)->negocio(1);
            if (!$n) $add('Base', 'Negocio 1', 'mal', 'no existe: corre el SQL de multinegocio');
            elseif (($n['modo'] ?? '') !== 'real') $add('Base', 'Negocio 1', 'aviso', "modo '{$n['modo']}': entra con tu correo y la clave de UI_PASSWORD_HASH para reclamarlo (queda en 'real')");
            else $add('Base', 'Negocio 1', 'ok', "modo real ({$n['nombre']})");
            // Solo informativo: PRINCIPAL_CORREO decide quien puede RECLAMAR el negocio 1 (una sola vez). Ya reclamado,
            // se entra con el correo guardado en la base; los cobros reales dependen de PEY_NEGOCIOS_REALES (por id), no del correo.
            $nc = strtolower(trim((string)($n['correo'] ?? '')));
            if ($n && $nc === Cuentas::PENDIENTE) $add('Base', 'Correo del negocio 1', 'aviso', 'todavía sin dueño: entra con ' . ($pc ?: 'tu correo') . ' y la clave de UI_PASSWORD_HASH');
            elseif ($n && $pc !== '' && $nc !== $pc) $add('Base', 'Correo del negocio 1', 'aviso', "en la base es $nc y PRINCIPAL_CORREO es $pc: se entra con el de la base");
            elseif ($n && $pc !== '') $add('Base', 'Correo del negocio 1', 'ok', "$nc (igual a PRINCIPAL_CORREO)");
            if (!Conexion::esMongo($cfg)) {
                $pdo = Conexion::abrir($cfg);
                // Cada columna con el esquema de app/esquemas/ que la crea (mysql-, supabase- o sqlite-).
                $columnas = [
                    'cobros' => ['idempotency_key' => 'resiliencia', 'pago_tardio' => 'resiliencia', 'link_url' => 'link', 'link_id' => 'link-id', 'negocio_id' => 'multinegocio'],
                    'bitacora' => ['negocio_id' => 'bitacora'],
                ];
                foreach ($columnas as $t => $cols) {
                    $faltan = [];
                    foreach ($cols as $col => $esq) {
                        try { $pdo->query("SELECT $col FROM $t WHERE 1 = 0"); } catch (PDOException) { $faltan[$esq][] = $col; }
                    }
                    if (!$faltan) { $add('Base', "Tabla $t", 'ok', 'columnas al día'); continue; }
                    $pistas = [];
                    foreach ($faltan as $esq => $cs) $pistas[] = implode(', ', $cs) . " (app/esquemas/*-$esq.sql)";
                    $add('Base', "Tabla $t", 'mal', 'faltan columnas: ' . implode('; ', $pistas));
                }
                // Opcionales: sin ellas la app funciona y solo esconde telefono y fecha limite
                try { $pdo->query('SELECT telefono, vence FROM deudas WHERE 1 = 0'); $add('Base', 'Teléfono y fecha límite', 'ok', 'activos'); }
                catch (PDOException) { $add('Base', 'Teléfono y fecha límite', 'aviso', 'opcional: importa app/esquemas/*-clientes.sql para activarlos'); }
                $col = Conexion::cuentas($cfg)->googleDisponible();
                $id = ($cfg['google']['client_id'] ?? '') !== '' && ($cfg['google']['client_secret'] ?? '') !== '';
                if ($col && $id) $add('Base', 'Entrar con Google', 'ok', 'activo. URI de redirección en Google Cloud: ' . rtrim((string)($cfg['app_url'] ?? ''), '/') . '/google.php');
                elseif (!$col && !$id) $add('Base', 'Entrar con Google', 'aviso', 'opcional: importa app/esquemas/*-google.sql y pon GOOGLE_CLIENT_ID y GOOGLE_CLIENT_SECRET en el .env');
                elseif (!$col) $add('Base', 'Entrar con Google', 'mal', 'hay Client ID pero falta la columna google_sub: importa app/esquemas/*-google.sql');
                else $add('Base', 'Entrar con Google', 'aviso', 'la base está lista; falta GOOGLE_CLIENT_ID y GOOGLE_CLIENT_SECRET en el .env');
            }
            $sueltos = array_slice(array_reverse(Conexion::repositorio($cfg)->bitacora(null, null)), 0, 5);
            foreach ($sueltos as $ev) {
                $det = json_decode((string)($ev['detalle'] ?? ''), true) ?: [];
                $add('Últimos webhooks sin cobro', gmdate('Y-m-d H:i', (int)$ev['momento']) . ' UTC', 'info',
                    $ev['evento'] . ' · HTTP ' . ($det['http'] ?? '?') . (isset($det['motivo']) ? ' · ' . $det['motivo'] : '') . (isset($det['tipo_evento']) ? ' · ' . $det['tipo_evento'] : ''));
            }
        } catch (Throwable $e) {
            error_log('diagnostico: ' . $e->getMessage());
            $add('Base', 'Conexión', 'mal', 'no se pudo leer la base (' . get_class($e) . '); detalle en error_log');
        }
    }

    if (!$red) return $r;

    // pey en vivo (solo lectura)
    if ($k !== '' && extension_loaded('curl')) {
        $p = (new Pey($pey))->probarLlave();
        $h = $p['http'];
        if ($h >= 200 && $h < 300) $add('pey en vivo', 'Llave', 'ok', "pey la aceptó (HTTP $h, consulta de solo lectura)");
        elseif ($h === 401 || $h === 403) $add('pey en vivo', 'Llave', 'mal', "pey la rechazó (HTTP $h): revisa PEY_API_KEY o pide que la activen en producción");
        elseif ($h === 0) $add('pey en vivo', 'Llave', 'mal', 'no hubo conexión con pey: ' . substr((string)$p['error'], 0, 120));
        else $add('pey en vivo', 'Llave', 'aviso', "HTTP $h: no es un rechazo de la llave; la ruta de consulta pudo cambiar");
        if ($p['fecha']) {
            $dif = abs(time() - $p['fecha']);
            $add('pey en vivo', 'Reloj del servidor', $dif <= 60 ? 'ok' : ($dif <= 240 ? 'aviso' : 'mal'), "diferencia con pey: {$dif} s (la firma del webhook tolera 300 s)");
        }
    }
    // Webhook propio: evento firmado que webhook.php acepta (204) e ignora. Prueba ruta publica, .env y secreto.
    if ($hostUrl !== '' && $llave !== false && $llave !== '' && extension_loaded('curl')) {
        $cuerpo = json_encode(['type' => 'pagitos.diagnostico']);
        $id = 'msg_diag_' . bin2hex(random_bytes(8));
        $ts = (string)time();
        $firma = 'v1,' . base64_encode(hash_hmac('sha256', "$id.$ts.$cuerpo", $llave, true));
        $h = curl_init(rtrim($url, '/') . '/webhook.php');
        curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10,
            CURLOPT_POSTFIELDS => $cuerpo, CURLOPT_HTTPHEADER => ['Content-Type: application/json', "webhook-id: $id", "webhook-timestamp: $ts", "webhook-signature: $firma"]]);
        curl_exec($h);
        $c = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        $d = [204 => 'responde 204 a un evento firmado: ruta, .env y secreto bien', 401 => 'respondió 401: el webhook no está leyendo el mismo PEY_WEBHOOK_SECRET',
            503 => 'respondió 503: webhook.php no encuentra la configuración', 403 => 'respondió 403: el hosting o .htaccess bloquea webhook.php',
            0 => 'el servidor no pudo llamarse a sí mismo (algunos hostings lo bloquean); prueba desde tu compu con el comando de PEY-CHECKLIST.md'];
        $add('pey en vivo', 'Webhook propio', $c === 204 ? 'ok' : ($c === 0 ? 'aviso' : 'mal'), $d[$c] ?? "respondió HTTP $c");
    }
    return $r;
}

// Listo para cobrar de verdad: nada en 'mal', SIMULADO=false y negocio 1 en modo real.
function diagnosticoListo(array $r): bool {
    foreach ($r as $x) {
        if ($x['e'] === 'mal') return false;
        if ($x['e'] === 'aviso' && in_array($x['n'], ['SIMULADO', 'Negocio 1'], true)) return false;
    }
    return true;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require __DIR__ . '/conexion/Conexion.php';
    require __DIR__ . '/datos/RepositorioSql.php';
    require __DIR__ . '/datos/CuentasSql.php';
    require __DIR__ . '/tools.php';
    require __DIR__ . '/pey/Pey.php';
    $cfg = require (getenv('PAGITOS_CONFIG') ?: __DIR__ . '/config.php');
    $r = diagnosticoPey($cfg, in_array('--red', $argv, true));
    $marca = ['ok' => '[ OK ]', 'aviso' => '[AVISO]', 'mal' => '[ MAL ]', 'info' => '[INFO]'];
    $g = null;
    foreach ($r as $x) {
        if ($x['g'] !== $g) echo "\n" . ($g = $x['g']) . "\n";
        echo '  ' . $marca[$x['e']] . ' ' . $x['n'] . ': ' . $x['d'] . "\n";
    }
    echo "\n" . (diagnosticoListo($r) ? 'LISTO para cobros reales.' : 'Todavía NO está listo para cobros reales.') . "\n";
    exit(diagnosticoListo($r) ? 0 : 1);
}
