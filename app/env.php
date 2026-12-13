<?php
// Lee el .env que vive UNA carpeta arriba del proyecto (fuera de public_html).
function leerEnv(string $ruta): array {
    if (!is_readable($ruta)) throw new RuntimeException("No se pudo leer .env");
    $env = [];
    foreach (file($ruta, FILE_IGNORE_NEW_LINES) as $linea) {
        $linea = trim(preg_replace('/^\xEF\xBB\xBF/', '', $linea));
        if ($linea === '' || $linea[0] === '#' || !str_contains($linea, '=')) continue;
        [$k, $v] = array_map('trim', explode('=', $linea, 2));
        if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) $v = substr($v, 1, -1);
        $env[$k] = $v;
    }
    return $env;
}

// Correo del .env tolerante a errores comunes al editar a mano: comentario al final ("x@y.com  # dueno"),
// comillas que no se quitaron por ese comentario, espacios y mayusculas. Devuelve '' si no queda un correo.
function correoEnv(string $v): string {
    $v = trim(preg_replace('/\s+#.*$/', '', $v));
    $v = strtolower(trim($v, " \t\"'"));
    return filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : '';
}
