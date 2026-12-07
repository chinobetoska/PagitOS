<?php
// CASOS BORDE DESDE LA PANTALLA (solo demo). Misma idea que app/simulador.php, pero para un solo caso
// y sobre la base SQLite del demo del visitante: nunca la base real ni la API de pey.
// Los webhooks pasan por procesarWebhook() (el mismo codigo que webhook.php) firmados con un secreto
// aleatorio de esta llamada. Nada de secretos, firmas ni cuerpos sale de esta funcion.
const CASOS_BORDE = [
    'normal'    => ['Pago normal', 'Caso normal (demo)', 15000],
    'duplicado' => ['Webhook duplicado', 'Caso duplicado (demo)', 10000],
    'tardio'    => ['Expirado + pago tardío', 'Caso tardío (demo)', 20000],
    'firma'     => ['Firma inválida', 'Caso firma (demo)', 9000],
];

function ejecutarCasoBorde(Repositorio $repo, string $caso): array {
    if (!isset(CASOS_BORDE[$caso])) throw new ErrorNegocio('Caso de prueba desconocido');
    [$titulo, $cliente, $monto] = CASOS_BORDE[$caso];
    $concepto = 'Prueba de caso borde: ' . $titulo;

    $llave = random_bytes(24);
    $secreto = 'whsec_' . base64_encode($llave);
    $enviar = function (string $ref, string $tx, int $centavos, bool $firmaFalsa = false) use ($repo, $secreto, $llave): int {
        $cuerpo = json_encode(['type' => 'codi.qr.payment_received', 'codiQrId' => $ref, 'transactionId' => $tx, 'amount' => $centavos / 100]);
        $id = 'msg_' . $tx;
        $ts = (string)time();
        $firma = $firmaFalsa ? 'v1,' . base64_encode(random_bytes(32)) : 'v1,' . base64_encode(hash_hmac('sha256', "$id.$ts.$cuerpo", $llave, true));
        return procesarWebhook($secreto, ['id' => $id, 'ts' => $ts, 'firma' => $firma], $cuerpo, fn() => $repo);
    };

    // Ultimo evento suelto antes del caso: despues solo se muestran los nuevos (webhooks rechazados)
    $antes = array_column($repo->bitacora(null), 'id');
    $ultimo = $antes ? (int)max($antes) : 0;

    $d = (int)ejecutar($repo, true, 'registrar_deuda', ['cliente' => $cliente, 'concepto' => $concepto, 'monto_centavos' => $monto])['deuda_id'];
    $c = (int)ejecutar($repo, true, 'preparar_cobro', ['deuda_id' => $d, 'monto_centavos' => $monto])['cobro_id'];
    ejecutar($repo, true, 'confirmar_cobro', ['cobro_id' => $c]);
    $ref = "SIM-$c";
    $http = [];

    switch ($caso) {
        case 'normal':
            $http['Webhook firmado'] = $enviar($ref, "SIM-TX-normal-$c", $monto);
            $resultado = 'El pago se abonó una vez y el cobro quedó pagado a tiempo.';
            break;
        case 'duplicado':
            $http['Primer envío'] = $enviar($ref, "SIM-TX-dup-$c", 6000);
            $http['Mismo envío repetido'] = $enviar($ref, "SIM-TX-dup-$c", 6000);
            $resultado = 'Se recibieron dos webhooks con la misma transacción: solo se abonó una vez ($60.00) y el segundo quedó como webhook_duplicado.';
            break;
        case 'tardio':
            $repo->expirar($c, time() - 60); // el QR vencio hace un minuto
            liberarCobrosExpirados($repo, $d);
            $http['Webhook después de vencer'] = $enviar($ref, "SIM-TX-tarde-$c", $monto);
            $resultado = 'El cobro venció y liberó su reserva; el pago llegó después, se abonó igual y quedó marcado como pago tardío.';
            break;
        default: // firma
            $http['Webhook con firma falsa'] = $enviar($ref, "SIM-TX-firma-$c", $monto, true);
            $resultado = 'El webhook se rechazó antes de leer el cuerpo: sin abono, el cobro sigue pendiente y la bitácora solo guarda el motivo.';
    }

    $x = cobro($repo, $c);
    $sueltos = [];
    foreach ($repo->bitacora(null) as $e) {
        if ((int)$e['id'] <= $ultimo) continue;
        $det = $e['detalle'] === null ? [] : (json_decode($e['detalle'], true) ?: []);
        $sueltos[] = ['evento' => (string)$e['evento'], 'motivo' => (string)($det['motivo'] ?? ''), 'http' => (int)($det['http'] ?? 0), 'momento' => (int)$e['momento']];
    }
    return [
        'caso' => $caso, 'titulo' => $titulo, 'resultado' => $resultado,
        'cliente' => $cliente, 'concepto' => $concepto, 'deuda_id' => $d, 'cobro_id' => $c,
        'estado' => (string)$x['estado'], 'pago_tardio' => (int)$x['pago_tardio'] === 1, 'saldo_centavos' => (int)$x['saldo_centavos'],
        'monto_centavos' => $monto, 'http' => $http, 'sueltos' => $sueltos,
    ];
}
