<?php
// Regreso de "Continuar con Google" (registra APP_URL/google.php como URI de redireccion en Google Cloud).
// Toda la logica vive en index.php (misma sesion, cabeceras y base) y en app/google.php.
define('PAGITOS_GOOGLE', true);
require __DIR__ . '/index.php';
