<?php
// Sin secretos: todo sale del .env (ver .env.example).
require_once __DIR__ . '/env.php';
$env = leerEnv(getenv('PAGITOS_ENV') ?: dirname(__DIR__, 2) . '/.env');
$v = fn(string $k, string $def = ''): string => $env[$k] ?? $def;
$activa = $v('BASE', 'mysql'); // interruptor: mysql, supabase, sqlite o mongodb

$base = fn(string $nombre, string $p) => [
    'on' => $activa === $nombre, 'dsn' => $v("{$p}_DSN"),
    'user' => $v("{$p}_USER") ?: null, 'pass' => $v("{$p}_PASS") ?: null,
];

return [
    'debug'            => strtolower($v('DEBUG')) === 'true', // muestra el error real en pantalla (solo con sesion iniciada)
    'app_key'          => $v('APP_KEY') ?: $v('UI_PASSWORD_HASH'), // firma los codigos de cobro; mejor definir APP_KEY
    'app_url'          => $v('APP_URL'), // https://tu-dominio, para el regreso desde el link de pago
    'mcp_token'        => $v('MCP_TOKEN'),
    'oauth_min_iat'    => (int)$v('OAUTH_MIN_IAT', '0'), // revoca todos los tokens OAuth emitidos antes de esta hora (segundos Unix)
    'oauth_redirect_hosts' => array_values(array_filter(array_map('trim', explode(',', strtolower($v('OAUTH_REDIRECT_HOSTS', 'claude.ai,claude.com,www.claude.ai')))))),
    'ui_password_hash' => $v('UI_PASSWORD_HASH'),
    'negocio'          => $v('NEGOCIO_NOMBRE', 'Mi negocio'), // nombre del negocio principal (1) al reclamarlo; despues sale de la tabla negocios
    'registro'         => strtolower($v('REGISTRO', 'true')) !== 'false', // cualquier negocio puede crear su cuenta
    'demo'             => strtolower($v('DEMO', 'false')) === 'true', // boton "Probar demo": apagado por defecto (el reglamento pide cobros reales)
    'simulado'         => strtolower($v('SIMULADO', 'true')) !== 'false', // solo "false" activa cobros reales
    // Negocios que pueden cobrar de verdad con la PEY_API_KEY del servidor (ids separados por coma). El reglamento
    // prohibe cobrar a favor de terceros: deja solo el negocio del equipo hasta que cada negocio tenga su propia llave.
    'negocios_reales'  => array_values(array_filter(array_map('intval', explode(',', $v('PEY_NEGOCIOS_REALES', '1'))))),
    'principal_correo' => correoEnv($v('PRINCIPAL_CORREO')), 'principal_correo_crudo' => $v('PRINCIPAL_CORREO'), // correo del dueno: solo el puede reclamar el negocio 1
    // Entrar con Google: Client ID y secreto de Google Cloud (Credenciales > ID de cliente OAuth, tipo "Aplicacion web").
    // URI de redireccion autorizada: APP_URL + /google.php. Sin estos datos el boton no aparece.
    'google' => [
        'client_id'     => $v('GOOGLE_CLIENT_ID'),
        'client_secret' => $v('GOOGLE_CLIENT_SECRET'),
        'auth_url'      => $v('GOOGLE_AUTH_URL', 'https://accounts.google.com/o/oauth2/v2/auth'),
        'token_url'     => $v('GOOGLE_TOKEN_URL', 'https://oauth2.googleapis.com/token'), // solo las pruebas lo cambian
    ],
    // Certificados para HTTPS saliente (pey y Google). Vacio = los del sistema. En Windows/XAMPP: ruta a cacert.pem
    'ca_bundle'        => $v('CA_BUNDLE'),
    'pey' => [
        'url'            => $v('PEY_URL', 'https://api.pey.mx'),
        'api_key'        => $v('PEY_API_KEY'),
        'webhook_secret' => $v('PEY_WEBHOOK_SECRET'),
        'ca_bundle'      => $v('CA_BUNDLE'),
    ],
    'bases' => [
        'mysql'    => $base('mysql', 'DB'),
        'supabase' => $base('supabase', 'SUPABASE'),
        'sqlite'   => $base('sqlite', 'SQLITE'),
        // MongoDB no usa PDO: MONGO_URI (mongodb+srv://... de Atlas) y MONGO_DB
        'mongodb'  => ['on' => $activa === 'mongodb', 'uri' => $v('MONGO_URI'), 'db' => $v('MONGO_DB', 'pagitos')],
    ],
];
