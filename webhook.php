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
if (($p['type'] ?? '') !== 'codi.qr.payment_received') fin(204); // otros eventos se ignoran
$qr = $p['codiQrId'] ?? ''; $tx = $p['transactionId'] ?? ''; $monto = $p['amount'] ?? null;
if (!is_string($qr) || !is_string($tx) || $qr === '' || $tx === '' || !is_numeric($monto) || $monto <= 0) fin(400);
try {
    $ok = registrarPago(new RepositorioSql(Conexion::abrir($cfg)), $qr, $tx, (int)round($monto * 100));
    fin($ok ? 204 : 404);
} catch (Throwable $e) {
    error_log($e->getMessage());
    fin(500);
}
