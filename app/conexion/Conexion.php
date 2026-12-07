<?php
// CAPA DE CONEXION: decide a que base conectarse. No sabe nada de deudas ni cobros.
class Conexion {
    public static function activa(array $cfg): string {
        $on = array_keys(array_filter($cfg['bases'], fn($b) => !empty($b['on'])));
        if (count($on) !== 1) throw new RuntimeException('Debe haber exactamente una base con on => true');
        return $on[0];
    }

    public static function esMongo(array $cfg, ?string $nombre = null): bool {
        return ($nombre ?? self::activa($cfg)) === 'mongodb';
    }

    // Lo que usan las paginas: el repositorio de la base activa (SQL o MongoDB), sin saber cual es.
    public static function repositorio(array $cfg, ?string $nombre = null): Repositorio {
        $nombre ??= self::activa($cfg);
        if (self::esMongo($cfg, $nombre)) {
            require_once dirname(__DIR__) . '/datos/RepositorioMongo.php';
            $b = $cfg['bases'][$nombre];
            return new RepositorioMongo($b['uri'] ?? '', ($b['db'] ?? '') ?: 'pagitos');
        }
        require_once dirname(__DIR__) . '/datos/RepositorioSql.php';
        return new RepositorioSql(self::abrir($cfg, $nombre));
    }

    public static function abrir(array $cfg, ?string $nombre = null): PDO {
        $nombre ??= self::activa($cfg);
        $b = $cfg['bases'][$nombre] ?? null;
        if (!$b) throw new RuntimeException("Base no configurada: $nombre");
        if (self::esMongo($cfg, $nombre)) throw new RuntimeException('MongoDB no usa PDO: usa Conexion::repositorio()');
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
