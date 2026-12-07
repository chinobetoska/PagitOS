<?php
// SIMULADOR DE CASOS BORDE (solo CLI): php app/simulador.php [--conservar]
// Crea un demo SQLite desechable (igual que "Probar demo"), nunca toca la base real ni llama a pey.
// Los webhooks pasan por procesarWebhook(), el mismo codigo que usa webhook.php, firmados con un secreto
// aleatorio de esta corrida. Sale con 0 si todos los casos pasan y con 1 si alguno falla.
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/datos/RepositorioSql.php';
require __DIR__ . '/tools.php';
require __DIR__ . '/pey/Pey.php';
require __DIR__ . '/demo.php';

$conservar = in_array('--conservar', $argv, true);
$fallas = 0;
function revisar(string $que, bool $ok): void {
    global $fallas;
    if (!$ok) $fallas++;
    echo ($ok ? '  PASS ' : '  FAIL ') . $que . "\n";
}

// Firma Standard Webhooks escrita aparte (no reutiliza Pey::firmaValida, que es lo que se prueba)
$llave = random_bytes(24);
$secreto = 'whsec_' . base64_encode($llave);
function firmar(string $llave, string $id, string $ts, string $cuerpo): string {
    return 'v1,' . base64_encode(hash_hmac('sha256', "$id.$ts.$cuerpo", $llave, true));
}
// Envia un pago por QR al webhook. $firma null = firma correcta.
function webhook(Repositorio $repo, string $secreto, string $llave, string $qrId, string $tx, int $centavos, ?string $firma = null): int {
    $cuerpo = json_encode(['type' => 'codi.qr.payment_received', 'codiQrId' => $qrId, 'transactionId' => $tx, 'amount' => $centavos / 100]);
    $id = 'msg_' . $tx;
    $ts = (string)time();
    return procesarWebhook($secreto, ['id' => $id, 'ts' => $ts, 'firma' => $firma ?? firmar($llave, $id, $ts, $cuerpo)], $cuerpo, fn() => $repo);
}
// Deuda nueva con un cobro confirmado en modo simulado: queda 'pendiente' con referencia SIM-<id>
function cobroPendiente(Repositorio $repo, string $cliente, int $monto): array {
    $d = ejecutar($repo, true, 'registrar_deuda', ['cliente' => $cliente, 'concepto' => 'Caso borde', 'monto_centavos' => $monto])['deuda_id'];
    $c = ejecutar($repo, true, 'preparar_cobro', ['deuda_id' => $d, 'monto_centavos' => $monto])['cobro_id'];
    ejecutar($repo, true, 'confirmar_cobro', ['cobro_id' => $c]);
    return [(int)$d, (int)$c, "SIM-$c"];
}
function eventos(Repositorio $repo, int $cobro): array { return array_column($repo->bitacora($cobro), 'evento'); }
function pagos(Repositorio $repo, int $deuda): int { return (int)$repo->resumenDeuda($deuda)['pagos']; }
function traza(Repositorio $repo, int $cobro): void {
    foreach ($repo->bitacora($cobro) as $e) {
        printf("    #%d %s %-18s %s -> %s %s %s\n", $e['id'], gmdate('H:i:s', (int)$e['momento']), $e['evento'],
            $e['estado_de'] ?? '-', $e['estado_a'] ?? '-', $e['monto_centavos'] ?? '', $e['detalle'] ?? '');
    }
}

$demo = Demo::crear();
$repo = Demo::abrir($demo);
echo "Demo SQLite: $demo\n";
try {
    // 1. Pago exitoso normal
    echo "\n[1] Pago exitoso normal\n";
    [$d, $c, $ref] = cobroPendiente($repo, 'Caso normal', 15000);
    revisar('reserva activa antes del pago (pendiente = 15000)', $repo->pendiente($d) === 15000);
    revisar('webhook firmado responde 204', webhook($repo, $secreto, $llave, $ref, "SIM-TX-normal-$c", 15000) === 204);
    $x = cobro($repo, $c);
    revisar('cobro pagado, sin pago_tardio', $x['estado'] === 'pagado' && (int)$x['pago_tardio'] === 0);
    revisar('saldo abonado (15000 -> 0) y 1 pago', $repo->saldo($d) === 0 && pagos($repo, $d) === 1);
    revisar('bitacora: preparado -> confirmado -> pago_recibido', eventos($repo, $c) === ['cobro_preparado', 'cobro_confirmado', 'pago_recibido']);
    traza($repo, $c);

    // 2. Webhook duplicado: el saldo no se abona dos veces
    echo "\n[2] Webhook duplicado (idempotencia)\n";
    [$d, $c, $ref] = cobroPendiente($repo, 'Caso duplicado', 10000);
    $r1 = webhook($repo, $secreto, $llave, $ref, "SIM-TX-dup-$c", 6000);
    $r2 = webhook($repo, $secreto, $llave, $ref, "SIM-TX-dup-$c", 6000);
    revisar('ambos envios responden 204', $r1 === 204 && $r2 === 204);
    revisar('1 solo pago registrado', pagos($repo, $d) === 1);
    revisar('saldo abonado una vez (10000 -> 4000)', $repo->saldo($d) === 4000);
    revisar('bitacora: un pago_recibido y un webhook_duplicado', array_count_values(eventos($repo, $c)) === ['cobro_preparado' => 1, 'cobro_confirmado' => 1, 'pago_recibido' => 1, 'webhook_duplicado' => 1]);
    traza($repo, $c);

    // 3. Cobro expirado + pago tardio
    echo "\n[3] Cobro expirado + pago tardio\n";
    [$d, $c, $ref] = cobroPendiente($repo, 'Caso tardio', 20000);
    $repo->expirar($c, time() - 60); // el QR vencio hace un minuto
    revisar('liberarCobrosExpirados expira 1 cobro', liberarCobrosExpirados($repo, $d) === 1);
    revisar('estado expirado y reserva liberada (pendiente = 0)', cobro($repo, $c)['estado'] === 'expirado' && $repo->pendiente($d) === 0);
    revisar('saldo intacto al vencer (20000)', $repo->saldo($d) === 20000);
    revisar('webhook tardio responde 204', webhook($repo, $secreto, $llave, $ref, "SIM-TX-tarde-$c", 20000) === 204);
    $x = cobro($repo, $c);
    revisar('cobro pagado y marcado pago_tardio = 1', $x['estado'] === 'pagado' && (int)$x['pago_tardio'] === 1);
    revisar('saldo abonado (20000 -> 0) y 1 pago', $repo->saldo($d) === 0 && pagos($repo, $d) === 1);
    $ult = $repo->bitacora($c);
    $ult = end($ult);
    revisar('bitacora: cobro_expirado y pago_tardio expirado -> pagado', in_array('cobro_expirado', eventos($repo, $c), true)
        && $ult['evento'] === 'pago_tardio' && $ult['estado_de'] === 'expirado' && $ult['estado_a'] === 'pagado');
    traza($repo, $c);

    // 4. Firma invalida: rechazo limpio, sin abono y sin datos sensibles en la bitacora
    echo "\n[4] Firma invalida\n";
    [$d, $c, $ref] = cobroPendiente($repo, 'Caso firma', 9000);
    $falsa = 'v1,' . base64_encode(random_bytes(32));
    revisar('webhook con firma falsa responde 401', webhook($repo, $secreto, $llave, $ref, "SIM-TX-firma-$c", 9000, $falsa) === 401);
    revisar('webhook firmado con otro secreto responde 401', webhook($repo, 'whsec_' . base64_encode(random_bytes(24)), $llave, $ref, "SIM-TX-firma2-$c", 9000) === 401);
    revisar('sin pagos, saldo intacto (9000) y cobro pendiente', pagos($repo, $d) === 0 && $repo->saldo($d) === 9000 && cobro($repo, $c)['estado'] === 'pendiente');
    $sueltos = $repo->bitacora(null); // eventos sin cobro ni deuda: los webhooks rechazados
    $todo = json_encode([$sueltos, $repo->bitacora($c), $repo->bitacora(null, $d)]);
    revisar('2 eventos webhook_rechazado (motivo firma, http 401)', count(array_filter($sueltos, fn($e) => $e['evento'] === 'webhook_rechazado'
        && json_decode($e['detalle'], true) === ['motivo' => 'firma', 'http' => 401, 'verificado' => false])) === 2);
    revisar('la bitacora no guarda firma, secreto ni cuerpo', !str_contains($todo, $falsa) && !str_contains($todo, substr($secreto, 6))
        && !str_contains($todo, base64_encode($llave)) && !str_contains($todo, 'codiQrId'));
    traza($repo, $c);
} catch (Throwable $e) {
    $fallas++;
    echo '  ERROR ' . get_class($e) . ': ' . $e->getMessage() . "\n";
}

// 5. Autocreacion: una base sin la tabla bitacora la crea sola y audita dentro de la transaccion
echo "\n[5] Autocreacion de la bitacora\n";
$ruta = rtrim(getenv('PAGITOS_DEMO_DIR') ?: sys_get_temp_dir(), '/\\') . '/pagitos-sim-' . bin2hex(random_bytes(4)) . '.sqlite';
try {
    $pdo = new PDO("sqlite:$ruta", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    foreach (['sqlite', 'sqlite-pey', 'sqlite-multinegocio', 'sqlite-link', 'sqlite-link-id', 'sqlite-resiliencia'] as $e) $pdo->exec(file_get_contents(__DIR__ . "/esquemas/$e.sql"));
    $sinTabla = !$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'bitacora'")->fetchColumn();
    $r = new RepositorioSql($pdo);
    $d = ejecutar($r, true, 'registrar_deuda', ['cliente' => 'Base vieja', 'concepto' => 'Sin bitacora', 'monto_centavos' => 100])['deuda_id'];
    revisar('la tabla no existia y se creo sola', $sinTabla && array_column($r->bitacora(null, $d), 'evento') === ['deuda_registrada']);
} catch (Throwable $e) {
    $fallas++;
    echo '  ERROR ' . get_class($e) . ': ' . $e->getMessage() . "\n";
} finally {
    $pdo = $r = null;
    @unlink($ruta);
}

if ($conservar) echo "\nBase conservada (demo $demo). Bórrala con Demo::borrar o espera " . Demo::VIDA / 3600 . " h.\n";
else { $repo = null; gc_collect_cycles(); Demo::borrar($demo); }
echo $fallas ? "\nRESULTADO: $fallas falla(s)\n" : "\nRESULTADO: todos los casos pasan\n";
exit($fallas ? 1 : 0);
