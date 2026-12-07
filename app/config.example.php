<?php
// Copia como app/config.php en el servidor. config.php NO se sube a GitHub.
// Deja UNA sola base con 'on' => true.
return [
    'mcp_token' => '',  // aleatorio, minimo 32 caracteres
    'simulado'  => true,
    'pey' => [ // solo en config.php del servidor
        'url'            => 'https://api.pey.mx',
        'api_key'        => '',
        'webhook_secret' => '', // lo muestra el portal al crear el webhook
    ],
    // Acceso a la pantalla. Genera el hash: php -r "echo password_hash('TU_CLAVE', PASSWORD_DEFAULT);"
    'ui_password_hash' => '',
    'bases' => [
        'mysql' => [
            'on'   => true,
            'dsn'  => 'mysql:host=localhost;dbname=TU_BASE;charset=utf8mb4',
            'user' => 'TU_USUARIO',
            'pass' => 'TU_PASSWORD',
        ],
        'supabase' => [ // requiere la extension pdo_pgsql; datos en Supabase > Connect > Session pooler
            'on'   => false,
            'dsn'  => 'pgsql:host=TU_POOLER;port=5432;dbname=postgres;sslmode=require',
            'user' => 'postgres.TU_PROYECTO',
            'pass' => 'TU_PASSWORD',
        ],
        'sqlite' => [ // solo pruebas locales
            'on'   => false,
            'dsn'  => 'sqlite:/ruta/privada/pagitos.db',
            'user' => null,
            'pass' => null,
        ],
        'mongodb' => [ // requiere la extension mongodb de PHP; URI de Atlas > Connect > Drivers
            'on'  => false,
            'uri' => 'mongodb+srv://USUARIO:PASSWORD@TU_CLUSTER.mongodb.net/?retryWrites=true&w=majority',
            'db'  => 'pagitos',
        ],
    ],
];
