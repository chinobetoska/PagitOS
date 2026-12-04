<?php
// CAPA DE CONEXION: decide a que base conectarse. No sabe nada de deudas ni cobros.
class Conexion {
    public static function activa(array $cfg): string {
        $on = array_keys(array_filter($cfg['bases'], fn($b) => !empty($b['on'])));
        if (count($on) !== 1) throw new RuntimeException('Debe haber exactamente una base con on => true');
        return $on[0];
    }

    public static function abrir(array $cfg, ?string $nombre = null): PDO {
        $nombre ??= self::activa($cfg);
        $b = $cfg['bases'][$nombre] ?? null;
        if (!$b) throw new RuntimeException("Base no configurada: $nombre");
        $db = new PDO($b['dsn'], $b['user'], $b['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $db->exec("SET time_zone = '+00:00'"); // fechas en UTC; la pantalla las pasa a hora de Mexico
        }
        return $db;
    }
}
