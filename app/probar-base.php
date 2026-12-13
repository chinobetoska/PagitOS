<?php
// Prueba de humo de la capa de datos: php app/probar-base.php [mongodb|sqlite|...]
// Recorre deuda -> cobro -> pago -> comprobante -> borrar con la logica real de tools.php.
// Con mongodb usa la base MONGO_DB + "_prueba" y la borra al terminar: no toca tus datos.
// Con una base SQL hace todo dentro de una transaccion que se deshace al final.
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/conexion/Conexion.php';
require_once __DIR__ . '/datos/RepositorioSql.php';
require __DIR__ . '/tools.php';
require __DIR__ . '/web.php';
require __DIR__ . '/tablero.php';
require __DIR__ . '/reportes.php';
$cfg = require (getenv('PAGITOS_CONFIG') ?: __DIR__ . '/config.php');
$nombre = $argv[1] ?? Conexion::activa($cfg);

$fallas = 0;
$ok = function (bool $c, string $msg) use (&$fallas) { echo ($c ? 'OK   ' : 'FALLA') . " $msg\n"; if (!$c) $fallas++; };

if (Conexion::esMongo($cfg, $nombre)) {
    require_once __DIR__ . '/datos/RepositorioMongo.php';
    $b = $cfg['bases'][$nombre];
    $db = (($b['db'] ?? '') ?: 'pagitos') . '_prueba';
    // Negocio 1, negocio 2 y sin negocio (como el webhook de pey)
    $repo = new RepositorioMongo($b['uri'] ?? '', $db, 1);
    $otro = new RepositorioMongo($b['uri'] ?? '', $db, 2);
    $global = new RepositorioMongo($b['uri'] ?? '', $db);
    $limpiar = function () use ($b, $db) {
        (new MongoDB\Driver\Manager($b['uri']))->executeCommand($db, new MongoDB\Driver\Command(['dropDatabase' => 1]));
    };
    $limpiar();
    $otroRepo = fn(int $n) => new RepositorioMongo($b['uri'] ?? '', $db, $n);
    $cuentas = new CuentasMongo($b['uri'] ?? '', $db);
    echo "MongoDB, base temporal $db\n";
} else {
    $pdo = Conexion::abrir($cfg, $nombre);
    $pdo->beginTransaction();
    $limpiar = fn() => $pdo->inTransaction() && $pdo->rollBack();
    // Las funciones de tools.php abren su propia transaccion: aqui ya hay una
    $pdo->exec("INSERT INTO negocios (nombre, correo, password_hash) VALUES ('Otro negocio', 'otro@prueba.local', '')");
    $n2 = (int)$pdo->lastInsertId();
    $sinTx = fn(?int $negocio) => new class($pdo, $negocio) extends RepositorioSql { public function transaccion(callable $fn): mixed { return $fn(); } };
    $repo = $sinTx(1); $otro = $sinTx($n2); $global = $sinTx(null);
    (new RepositorioSql($pdo))->prepararBitacora();
    $otroRepo = $sinTx; // tablero y registro rapido (PR 8) usan el mismo envoltorio
    require_once __DIR__ . '/datos/CuentasSql.php';
    $cuentas = new CuentasSql($pdo);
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
    $repo->cambiarEstado($c2, 'preparado', 'pendiente'); // como cobrarConPey antes de llamar a pey
    $repo->expirar($c2, time() + 600);
    $repo->guardarQr($c2, "REF-$c2", 'qr:texto');
    $repo->guardarLink($c2, "LNK-$c2", 'https://pago.example/x');
    $repo->expirar($c2, time() + SEGUNDOS_LINK); // con link, expira guarda el vencimiento del link (como cobrarConPey)
    $ok($repo->imagenQr($c2) === 'qr:texto', 'guardarQr / imagenQr');
    $ok((int)$repo->cobroPorReferencia("LNK-$c2")['cobro_id'] === $c2, 'cobroPorReferencia por link');
    // El webhook usa el repositorio sin negocio, igual que webhook.php
    registrarPago($global, "REF-$c2", "TX-$c2", 1000);
    registrarPago($global, "REF-$c2", "TX-$c2", 1000);
    $ok((int)$repo->cobro($c2)['saldo_centavos'] === 2000 && $repo->pagoRegistrado("TX-$c2"), 'webhook repetido abona una sola vez');
    $ev = array_column($repo->bitacora($c2), 'evento');
    $ok(in_array('pago_recibido', $ev, true) && in_array('webhook_duplicado', $ev, true), 'bitacora del webhook queda en el negocio del cobro');

    // MULTINEGOCIO: el negocio 2 no ve nada del 1
    $ok($otro->cobro($c2) === null && $otro->saldo($id) === null && $otro->resumenDeuda($id) === null, 'otro negocio no ve cobro ni deuda');
    $ok($otro->bitacora($c2) === [] && $otro->bitacora(null, $id) === [], 'otro negocio no ve la bitacora');
    $ok($otro->filtrarDeudas('', 'todas', 0, time()) === [] && count($repo->filtrarDeudas('', 'todas', 0, time())) === 2, 'filtrarDeudas por negocio');
    $tot = fn(Repositorio $r) => array_column($r->totalesCobros(time()), 'total_centavos', 'estado');
    $ok(($tot($otro)['pagado'] ?? 0) === 0 && (int)$tot($repo)['pagado'] === 6000 && (int)$tot($otro)['por_cobrar'] === 0, 'totalesCobros por negocio');
    $ok(!$otro->cambiarEstado($c2, 'pagado', 'cancelado') && $repo->cobro($c2)['estado'] === 'pagado', 'otro negocio no cambia el cobro');
    try { ejecutar($otro, true, 'preparar_cobro', ['deuda_id' => $id, 'monto_centavos' => 100]); $ok(false, 'otro negocio no cobra deudas ajenas'); }
    catch (ErrorNegocio) { $ok(true, 'otro negocio no cobra deudas ajenas'); }
    $d2 = ejecutar($otro, true, 'registrar_deuda', ['cliente' => 'Cliente del 2', 'concepto' => 'y', 'monto_centavos' => 700])['deuda_id'];
    $ok(count(ejecutar($repo, true, 'buscar_deudas', ['cliente' => 'Cliente del 2'])['deudas']) === 0 && count($otro->bitacora(null, $d2)) === 1, 'deuda del 2 solo la ve el 2');

    // Vencimiento: un cobro vencido del negocio 1 no lo expira el 2
    $c4 = (int)ejecutar($repo, true, 'preparar_cobro', ['deuda_id' => $id, 'monto_centavos' => 100])['cobro_id'];
    $repo->cambiarEstado($c4, 'preparado', 'pendiente');
    $repo->expirar($c4, time() - 5);
    $ok($otro->vencidos(time()) === [] && liberarCobrosExpirados($otro) === 0, 'vencidos por negocio');
    $ok(liberarCobrosExpirados($repo, $id) === 1 && $repo->cobro($c4)['estado'] === 'expirado', 'liberarCobrosExpirados');

    $c3 = (int)ejecutar($repo, true, 'preparar_cobro', ['deuda_id' => $id, 'monto_centavos' => 500])['cobro_id'];
    cancelarCobro($repo, $c3);
    $ok($repo->cobro($c3)['estado'] === 'cancelado', 'cancelarCobro');
    $ok(count($repo->cobrosRecientes()) === 4 && (int)$repo->cobrosRecientes()[0]['cobro_id'] === $c3 && $otro->cobrosRecientes() === [], 'cobrosRecientes (mas nuevo primero, por negocio)');

    $s = $repo->resumenDeuda($id);
    $ok((int)$s['pagos'] === 2 && (int)$s['pagado_centavos'] === 6000 && (int)$s['pendientes'] === 0, 'resumenDeuda');

    // PR 7: el repositorio no crea cobros sobre deudas de otro negocio, aunque se salte tools.php
    try { $otro->crearCobro($id, 100, 'prueba-ajena'); $ok(false, 'crearCobro rechaza deuda ajena'); }
    catch (ErrorNegocio) { $ok(true, 'crearCobro rechaza deuda ajena'); }
    require_once __DIR__ . '/cuentas.php';
    $real = ['simulado' => false, 'negocios_reales' => [1]];
    $ok(!negocioSimulado($real, ['id' => 1, 'modo' => 'real']) && negocioSimulado($real, ['id' => 2, 'modo' => 'real']), 'solo PEY_NEGOCIOS_REALES cobra de verdad');
    // Anular pago en efectivo: otro negocio no puede; el dueno regresa el saldo y borra el pago
    $de = $repo->crearDeuda('Efectivo', 'Prueba', 500);
    $ce = pagoEfectivo($repo, $de, 200);
    try { anularEfectivo($otro, $ce); $ok(false, 'otro negocio no anula pagos ajenos'); }
    catch (ErrorNegocio) { $ok($repo->saldo($de) === 300, 'otro negocio no anula pagos ajenos'); }
    $otro->borrarPagos($ce);
    $ok($repo->recibo($ce)['pagado_centavos'] == 200, 'borrarPagos de otro negocio no toca nada');
    anularEfectivo($repo, $ce);
    $ok($repo->saldo($de) === 500 && $repo->cobro($ce)['estado'] === 'cancelado' && $repo->recibo($ce)['pagado_centavos'] == 0, 'anularEfectivo regresa el saldo y borra el pago');
    borrarDeuda($repo, $de);
    try { borrarDeuda($otro, $id); $ok(false, 'otro negocio no borra deudas ajenas'); }
    catch (ErrorNegocio) { $ok($repo->resumenDeuda($id) !== null, 'otro negocio no borra deudas ajenas'); }
    borrarDeuda($repo, $id);
    $ok($repo->resumenDeuda($id) === null && $repo->cobro($cid) === null && !$repo->pagoRegistrado("TX-$c2"), 'borrarDeuda borra cobros y pagos');

    // Tablero y registro rapido: un negocio nuevo no ve ni mueve los totales de otro
    $uno = $otroRepo(1);
    $antes = tablero($uno);
    $n2 = $cuentas->crearNegocio('Negocio de prueba', 'prueba-' . bin2hex(random_bytes(4)) . '@pagitos.local', 'x');
    $dos = $otroRepo($n2);
    $t = tablero($dos);
    $ok($t['por_cobrar_centavos'] === 0 && $t['cobrado_hoy_centavos'] === 0 && $t['top'] === [], 'tablero de negocio nuevo en ceros');
    $pc = primerosPasos($dos);
    $c = $dos->cobro($pc);
    $ok($c && $c['estado'] === 'pendiente' && $c['cliente'] === PRUEBA_CLIENTE && $uno->cobro($pc) === null, 'registro rapido deja cobro de prueba listo (y solo en su negocio)');
    $t = tablero($dos);
    $ok($t['por_cobrar_centavos'] === PRUEBA_CENTAVOS && $t['clientes'] === 1 && $t['cobrado_hoy_centavos'] === 0, 'tablero: por cobrar');
    ejecutar($dos, true, 'simular_pago', ['cobro_id' => $pc]);
    ejecutar($dos, true, 'registrar_deuda', ['cliente' => 'Zeta', 'concepto' => 'a', 'monto_centavos' => 5000]);
    ejecutar($dos, true, 'registrar_deuda', ['cliente' => 'zeta', 'concepto' => 'b', 'monto_centavos' => 2000]);
    ejecutar($dos, true, 'registrar_deuda', ['cliente' => 'Ana', 'concepto' => 'c', 'monto_centavos' => 3000]);
    $t = tablero($dos);
    $ok($t['cobrado_hoy_centavos'] === PRUEBA_CENTAVOS && $t['pagos_hoy'] === 1, 'tablero: cobrado hoy');
    $ok($t['por_cobrar_centavos'] === 10000 && $t['clientes'] === 2, 'tablero: por cobrar junta mayusculas y minusculas');
    $ok(count($t['top']) === 2 && strtolower($t['top'][0]['cliente']) === 'zeta' && $t['top'][0]['saldo_centavos'] === 7000 && $t['top'][0]['deudas'] === 2 && $t['top'][1]['cliente'] === 'Ana', 'tablero: quien debe mas');
    $ok(tablero($dos, time() + 86400 * 2)['cobrado_hoy_centavos'] === 0, 'tablero: cobrado hoy no cuenta pagos de ayer');
    $ok(tablero($uno) === $antes, 'tablero: el otro negocio no cambia');

    // Pago en efectivo, historial, pagos por cliente y grafica (solo del negocio del repositorio)
    $z = ejecutar($dos, true, 'registrar_deuda', ['cliente' => 'Zeta', 'concepto' => 'efectivo', 'monto_centavos' => 2000])['deuda_id'];
    try { pagoEfectivo($dos, $z, 2500); $ok(false, 'efectivo no deja pagar mas que el saldo'); }
    catch (ErrorNegocio) { $ok(true, 'efectivo no deja pagar mas que el saldo'); }
    try { pagoEfectivo($uno, $z, 100); $ok(false, 'efectivo no toca deudas de otro negocio'); }
    catch (ErrorNegocio) { $ok(true, 'efectivo no toca deudas de otro negocio'); }
    $ce = pagoEfectivo($dos, $z, 1500);
    $c = $dos->cobro($ce);
    $ok($c['estado'] === 'pagado' && (int)$c['saldo_centavos'] === 500 && formaDePago($c['referencia']) === 'efectivo', 'pago en efectivo abona y queda pagado');
    $ps = $dos->listarPagos(['cliente' => 'ZETA']);
    $ok(count($ps) === 1 && (int)$ps[0]['monto_centavos'] === 1500 && formaDePago($ps[0]['transaccion_id']) === 'efectivo' && $ps[0]['cliente'] === 'Zeta', 'listarPagos por cliente sin importar mayusculas');
    $ok(count($dos->listarPagos()) === 2 && !array_filter($uno->listarPagos(), fn($p) => (int)$p['cobro_id'] === $ce), 'listarPagos solo del negocio');
    $h = $dos->historialCobros(['cliente' => 'zeta']);
    $ok(count($h) === 1 && (int)$h[0]['pagado_centavos'] === 1500 && $h[0]['estado'] === 'pagado' && $h[0]['concepto'] === 'efectivo', 'historialCobros por cliente con lo pagado');
    $ok(count($dos->historialCobros(['estado' => 'pagado'])) === 2 && $dos->historialCobros(['estado' => 'pendiente']) === [], 'historialCobros por estado');
    $ok($dos->historialCobros(['desde' => gmdate('Y-m-d H:i:s', time() + 3600)]) === [], 'historialCobros desde una fecha');
    $ok(cobradoPorDia($dos)['total_centavos'] === PRUEBA_CENTAVOS + 1500 && count(cobradoPorDia($dos)['dias']) === 7, 'grafica: cobrado de los 7 dias');
    $f = fichaCliente($dos, 'ZETA');
    $ok($f && count($f['deudas']) === 3 && $f['pagado_centavos'] === 1500 && $f['debe_centavos'] === 7500 && fichaCliente($uno, 'Zeta') === null, 'ficha del cliente solo de su negocio');
    // Editar deuda, resumen del dia, cobros abiertos y recordatorios
    $ok(editarDeuda($dos, $z, 'Zeta', 'efectivo editado', 3000) === true && (int)$dos->saldo($z) === 1500 && (int)$dos->resumenDeuda($z)['monto_centavos'] === 3000, 'editarDeuda mueve el saldo lo mismo que el monto');
    try { editarDeuda($dos, $z, 'Zeta', 'x', 1000); $ok(false, 'editarDeuda no baja de lo pagado'); } catch (ErrorNegocio) { $ok(true, 'editarDeuda no baja de lo pagado'); }
    try { editarDeuda($uno, $z, 'Otro', 'x', 5000); $ok(false, 'editarDeuda no toca deudas de otro negocio'); } catch (ErrorNegocio) { $ok(true, 'editarDeuda no toca deudas de otro negocio'); }
    $ok(editarDeuda($dos, $z, 'Zeta', 'efectivo editado', 3000) === false, 'editarDeuda sin cambios no escribe');
    $rd = resumenDelDia($dos);
    $ok($rd['cobrado_hoy_centavos'] === PRUEBA_CENTAVOS + 1500 && $rd['pagos_hoy'] === 2 && str_starts_with($rd['resumen'], 'Hoy llevas'), 'resumenDelDia con lo cobrado hoy');
    $ok(cobrosPorPagar($uno) === [] || !in_array('Zeta', array_column(cobrosPorPagar($uno), 'cliente'), true), 'cobrosPorPagar solo del negocio');
    $hc = historialClienteAsistente($dos, 'zet');
    $ok(($hc['cliente'] ?? '') === 'Zeta' && $hc['pagado_centavos'] === 1500, 'historial del cliente con parte del nombre');
    $rs = recordatorios($dos, 'Mi tienda');
    $ok(count(array_filter($rs, fn($r) => $r['cliente'] === 'Zeta')) === 1 && str_contains($rs[0]['mensaje'], 'Mi tienda'), 'recordatorios: un renglon por cliente');
    // Mas de 50 deudas: pantallas y reportes las ven todas; el asistente sigue recibiendo 50
    for ($k = 0; $k < 55; $k++) $dos->crearDeuda('Muchas', "d$k", 100);
    $ok(count(fichaCliente($dos, 'Muchas')['deudas']) === 55 && fichaCliente($dos, 'Muchas')['debe_centavos'] === 5500, 'ficha con mas de 50 deudas');
    $ok(array_values(array_filter(recordatorios($dos, ''), fn($r) => $r['cliente'] === 'Muchas'))[0]['saldo_centavos'] === 5500, 'recordatorios suman mas de 50 deudas');
    $ok(count(buscarDeudas($dos, ['cliente' => 'Muchas'])['deudas']) === 50, 'el asistente recibe maximo 50');
} catch (Throwable $e) {
    $ok(false, get_class($e) . ': ' . $e->getMessage());
} finally {
    $limpiar();
}
echo $fallas ? "\n$fallas fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
