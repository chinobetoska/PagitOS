<?php
// Recibe los pagos confirmados por pey
require __DIR__ . '/app/conexion/Conexion.php';
require __DIR__ . '/app/datos/RepositorioSql.php';
require __DIR__ . '/app/tools.php';
require __DIR__ . '/app/pey/Pey.php';

function fin(int $http): void { http_response_code($http); exit; }
$ruta = getenv('PAGITOS_CONFIG') ?: __DIR__ . '/app/config.php';
if (!is_file($ruta)) fin(503);
$cfg = require $ruta;
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fin(405);

$cuerpo = file_get_contents('php://input');
if (!Pey::firmaValida($cfg['pey']['webhook_secret'] ?? '', $_SERVER['HTTP_WEBHOOK_ID'] ?? '',
    $_SERVER['HTTP_WEBHOOK_TIMESTAMP'] ?? '', $_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? '', $cuerpo)) fin(401);

$p = json_decode($cuerpo, true);
if (!is_array($p)) fin(400);
$pagos = []; // cada uno: [referencia del cobro en pey, id de transaccion, centavos]
$tipo = $p['type'] ?? '';
if ($tipo === 'codi.qr.payment_received') {
    $monto = $p['amount'] ?? null;
    if (!is_string($p['codiQrId'] ?? null) || !is_string($p['transactionId'] ?? null) || !is_numeric($monto) || $monto <= 0) fin(400);
    $pagos[] = [$p['codiQrId'], $p['transactionId'], (int)round($monto * 100)];
} elseif ($tipo === 'payment_link.status_updated') {
    if (($p['status'] ?? '') !== 'PAID') fin(204); // PROCESSING y PARTIAL no abonan
    if (!is_string($p['paymentLinkId'] ?? null) || !is_array($p['transactions'] ?? null)) fin(400);
    foreach ($p['transactions'] as $t) {
        // Se abona el monto base: el total incluye la comision que paga el cliente
        $m = is_array($t) ? ($t['amountBreakdown']['base'] ?? $t['amount'] ?? null) : null;
        if (!is_string($t['transactionId'] ?? null) || !is_numeric($m) || $m <= 0) fin(400);
        $pagos[] = [$p['paymentLinkId'], $t['transactionId'], (int)round($m * 100)];
    }
} else {
    fin(204); // otros eventos se ignoran
}
try {
    $repo = new RepositorioSql(Conexion::abrir($cfg));
    $todos = true;
    foreach ($pagos as [$ref, $tx, $centavos]) $todos = registrarPago($repo, $ref, $tx, $centavos) && $todos;
    fin($todos ? 204 : 404);
} catch (Throwable $e) {
    error_log($e->getMessage());
    fin(500);
}
