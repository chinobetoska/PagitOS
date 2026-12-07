<?php
// Copia datos entre bases: php app/migrar.php supabase mysql  (destino vacio y con esquema creado)
// Tambien con MongoDB: php app/migrar.php mongodb mysql  /  php app/migrar.php mysql mongodb
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/conexion/Conexion.php';
require_once __DIR__ . '/datos/RepositorioSql.php';
[$_, $de, $a] = array_pad($argv, 3, null);
if (!$de || !$a || $de === $a) exit("Uso: php app/migrar.php origen destino\n");
$cfg = require (getenv('PAGITOS_CONFIG') ?: __DIR__ . '/config.php');
$tablas = ['negocios', 'deudas', 'cobros', 'pagos', 'tokens_mcp', 'bitacora']; // en este orden por las llaves foraneas

// Lectura y escritura iguales para SQL y MongoDB
$abrir = function (string $nombre) use ($cfg, $tablas) {
    if (Conexion::esMongo($cfg, $nombre)) {
        $m = Conexion::repositorio($cfg, $nombre);
        return [
            'leer'    => fn(string $t) => $m->filas($t),
            'cuenta'  => fn(string $t) => $m->cuenta($t),
            'vaciar'  => fn() => null, // MongoDB no crea el negocio 1 de relleno
            'escribir' => function (string $t, iterable $filas) use ($m) {
                $lote = [];
                foreach ($filas as $f) $lote[] = $f;
                $m->insertarFilas($t, $lote);
                return count($lote);
            },
            'empezar' => fn() => $m->preparar(), // indices antes de copiar
            'cerrar'  => fn() => null,
        ];
    }
    $db = Conexion::abrir($cfg, $nombre);
    (new RepositorioSql($db))->prepararBitacora(); // la bitacora puede no existir aun en bases viejas
    // Columnas reales de cada tabla: lo que venga de MongoDB y no exista en SQL se ignora
    $columnas = function (string $t) use ($db): array {
        $s = $db->query("SELECT * FROM $t LIMIT 0");
        return array_map(fn($i) => $s->getColumnMeta($i)['name'], range(0, $s->columnCount() - 1));
    };
    return [
        'leer'    => fn(string $t) => $db->query("SELECT * FROM $t ORDER BY id"),
        'cuenta'  => fn(string $t) => (int)$db->query("SELECT COUNT(*) FROM $t")->fetchColumn(),
        'vaciar'  => function () use ($db) {
            // El esquema crea un negocio 1 vacio; si es el unico, se reemplaza por el del origen
            $sobra = $db->query("SELECT COUNT(*) FROM negocios WHERE correo = 'pendiente@pagitos.local'")->fetchColumn();
            if ($sobra && $db->query('SELECT COUNT(*) FROM negocios')->fetchColumn() == 1) $db->exec('DELETE FROM negocios');
        },
        'escribir' => function (string $t, iterable $filas) use ($db, $columnas) {
            $validas = array_flip($columnas($t));
            $n = 0;
            foreach ($filas as $f) {
                $f = array_intersect_key($f, $validas);
                $cols = implode(',', array_keys($f));
                $marcas = implode(',', array_fill(0, count($f), '?'));
                $db->prepare("INSERT INTO $t ($cols) VALUES ($marcas)")->execute(array_values($f));
                $n++;
            }
            return $n;
        },
        'empezar' => fn() => $db->beginTransaction(), // todo o nada
        'cerrar'  => function () use ($db, $tablas) {
            $db->commit();
            if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                foreach ($tablas as $t) $db->query("SELECT setval(pg_get_serial_sequence('$t','id'), COALESCE(MAX(id),0)+1, false) FROM $t");
            }
        },
    ];
};

$origen = $abrir($de);
$destino = $abrir($a);
$destino['vaciar']();
foreach ($tablas as $t) {
    if ($destino['cuenta']($t) > 0) exit("El destino ya tiene datos en $t\n");
}
$destino['empezar']();
foreach ($tablas as $t) echo "$t: " . $destino['escribir']($t, $origen['leer']($t)) . " filas\n";
$destino['cerrar']();
