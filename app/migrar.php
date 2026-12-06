<?php
// Copia datos entre bases: php app/migrar.php supabase mysql  (destino vacio y con esquema creado)
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/conexion/Conexion.php';
[$_, $de, $a] = array_pad($argv, 3, null);
if (!$de || !$a || $de === $a) exit("Uso: php app/migrar.php origen destino\n");
$cfg = require (getenv('PAGITOS_CONFIG') ?: __DIR__ . '/config.php');
$origen = Conexion::abrir($cfg, $de);
$destino = Conexion::abrir($cfg, $a);
$tablas = ['negocios', 'deudas', 'cobros', 'pagos', 'tokens_mcp', 'bitacora']; // en este orden por las llaves foraneas
// El esquema crea un negocio 1 vacio; si es el unico, se reemplaza por el del origen
$sobra = $destino->query("SELECT COUNT(*) FROM negocios WHERE correo = 'pendiente@pagitos.local'")->fetchColumn();
if ($sobra && $destino->query('SELECT COUNT(*) FROM negocios')->fetchColumn() == 1) $destino->exec('DELETE FROM negocios');
foreach ($tablas as $t) {
    if ($destino->query("SELECT COUNT(*) FROM $t")->fetchColumn() > 0) exit("El destino ya tiene datos en $t\n");
}
$destino->beginTransaction();
foreach ($tablas as $t) {
    $n = 0;
    foreach ($origen->query("SELECT * FROM $t ORDER BY id") as $f) {
        $cols = implode(',', array_keys($f));
        $marcas = implode(',', array_fill(0, count($f), '?'));
        $destino->prepare("INSERT INTO $t ($cols) VALUES ($marcas)")->execute(array_values($f));
        $n++;
    }
    echo "$t: $n filas\n";
}
$destino->commit();
if ($destino->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
    foreach ($tablas as $t) $destino->query("SELECT setval(pg_get_serial_sequence('$t','id'), COALESCE(MAX(id),0)+1, false) FROM $t");
}
