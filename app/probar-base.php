<?php
// Prueba de humo de la capa de datos: php app/probar-base.php [mongodb|sqlite|...]
// Recorre deuda -> cobro -> pago -> comprobante -> borrar con la logica real de tools.php.
// Con mongodb usa la base MONGO_DB + "_prueba" y la borra al terminar: no toca tus datos.
// Con una base SQL hace todo dentro de una transaccion que se deshace al final.
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/conexion/Conexion.php';
require_once __DIR__ . '/datos/RepositorioSql.php';
require __DIR__ . '/tools.php';
$cfg = require (getenv('PAGITOS_CONFIG') ?: __DIR__ . '/config.php');
$nombre = $argv[1] ?? Conexion::activa($cfg);

$fallas = 0;
$ok = function (bool $c, string $msg) use (&$fallas) { echo ($c ? 'OK   ' : 'FALLA') . " $msg\n"; if (!$c) $fallas++; };

if (Conexion::esMongo($cfg, $nombre)) {
    require_once __DIR__ . '/datos/RepositorioMongo.php';
    $b = $cfg['bases'][$nombre];
    $db = (($b['db'] ?? '') ?: 'pagitos') . '_prueba';
    $repo = new RepositorioMongo($b['uri'] ?? '', $db);
    $limpiar = function () use ($b, $db) {
        (new MongoDB\Driver\Manager($b['uri']))->executeCommand($db, new MongoDB\Driver\Command(['dropDatabase' => 1]));
    };
    $limpiar();
    echo "MongoDB, base temporal $db\n";
} else {
    $pdo = Conexion::abrir($cfg, $nombre);
    $pdo->beginTransaction();
    $limpiar = fn() => $pdo->inTransaction() && $pdo->rollBack();
    // Las funciones de tools.php abren su propia transaccion: aqui ya hay una
    $repo = new class($pdo) extends RepositorioSql { public function transaccion(callable $fn): mixed { return $fn(); } };
    echo "$nombre (todo se deshace al final)\n";
}

try {
    $d = ejecutar($repo, true, 'registrar_deuda', ['cliente' => 'Doña Prueba', 'concepto' => 'Tortillas', 'monto_centavos' => 8000]);
    $ok($d['deuda_id'] > 0 && $d['saldo_centavos'] === 8000, 'registrar_deuda');
    $id = $d['deuda_id'];
    $ok(ejecutar($repo, true, 'registrar_deuda', ['cliente' => 'Otro', 'concepto' => 'x', 'monto_centavos' => 100])['deuda_id'] === $id + 1, 'ids consecutivos');

    $l = ejecutar($repo, true, 'consultar_deuda', ['cliente' => 'doña'])['deudas'];
    $ok(count($l) === 1 && (int)$l[0]['deuda_id'] === $id, 'consultar_deuda sin importar mayusculas');
    $ok(count(ejecutar($repo, true, 'consultar_deuda', ['cliente' => '.*'])['deudas']) === 0, 'busqueda con caracteres especiales no es comodin');

    $c = ejecutar($repo, true, 'preparar_cobro', ['deuda_id' => $id, 'monto_centavos' => 5000]);
    $cid = (int)$c['cobro_id'];
    $ok($c['estado'] === 'preparado' && (int)$c['monto_centavos'] === 5000 && $c['cliente'] === 'Doña Prueba', 'preparar_cobro');

    $c = ejecutar($repo, true, 'confirmar_cobro', ['cobro_id' => $cid]);
    $ok($c['estado'] === 'pendiente' && $c['referencia'] === "SIM-$cid", 'confirmar_cobro');
    $ok($repo->pendiente($id) === 5000, 'saldo apartado (pendiente)');
    try { ejecutar($repo, true, 'preparar_cobro', ['deuda_id' => $id, 'monto_centavos' => 4000]); $ok(false, 'no deja cobrar mas que el saldo libre'); }
    catch (ErrorNegocio) { $ok(true, 'no deja cobrar mas que el saldo libre'); }

    $c = ejecutar($repo, true, 'simular_pago', ['cobro_id' => $cid]);
    $ok($c['estado'] === 'pagado' && (int)$c['saldo_centavos'] === 3000, 'simular_pago abona a la deuda');

    $r = $repo->recibo($cid);
    $ok($r && (int)$r['pagado_centavos'] === 5000 && $r['transaccion'] === "SIM-PAGO-$cid" && $r['pagado_en'], 'recibo');

    // Pago por webhook (referencia de pey), repetido: debe abonar una sola vez
    $c2 = (int)ejecutar($repo, true, 'preparar_cobro', ['deuda_id' => $id, 'monto_centavos' => 1000])['cobro_id'];
    apartarCobro($repo, $c2, 600);
    $repo->guardarQr($c2, "REF-$c2", 'qr:texto');
    $repo->guardarLink($c2, "LNK-$c2", 'https://pago.example/x');
    $ok($repo->imagenQr($c2) === 'qr:texto', 'guardarQr / imagenQr');
    $ok((int)$repo->cobroPorReferencia("LNK-$c2")['cobro_id'] === $c2, 'cobroPorReferencia por link');
    registrarPago($repo, "REF-$c2", "TX-$c2", 1000);
    registrarPago($repo, "REF-$c2", "TX-$c2", 1000);
    $ok((int)$repo->cobro($c2)['saldo_centavos'] === 2000 && $repo->pagoRegistrado("TX-$c2"), 'webhook repetido abona una sola vez');

    $c3 = (int)ejecutar($repo, true, 'preparar_cobro', ['deuda_id' => $id, 'monto_centavos' => 500])['cobro_id'];
    cancelarCobro($repo, $c3);
    $ok($repo->cobro($c3)['estado'] === 'cancelado', 'cancelarCobro');
    $ok(count($repo->cobrosRecientes()) === 3 && (int)$repo->cobrosRecientes()[0]['cobro_id'] === $c3, 'cobrosRecientes (mas nuevo primero)');

    $s = $repo->resumenDeuda($id);
    $ok((int)$s['pagos'] === 2 && (int)$s['pagado_centavos'] === 6000 && (int)$s['pendientes'] === 0, 'resumenDeuda');

    borrarDeuda($repo, $id);
    $ok($repo->resumenDeuda($id) === null && $repo->cobro($cid) === null && !$repo->pagoRegistrado("TX-$c2"), 'borrarDeuda borra cobros y pagos');
} catch (Throwable $e) {
    $ok(false, get_class($e) . ': ' . $e->getMessage());
} finally {
    $limpiar();
}
echo $fallas ? "\n$fallas fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
