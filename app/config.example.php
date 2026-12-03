<?php
// Copia como app/config.php en el servidor. config.php NO se sube a GitHub.
// Deja UNA sola base con 'on' => true.
return [
    'mcp_token' => 'a8bfd447212aef3b946367170784c87c2f8ad91c178f541e39d3301948491e50', // aleatorio, minimo 32 caracteres
    'simulado'  => true,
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
    ],
];
