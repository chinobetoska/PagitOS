<?php
// Recibe los pagos confirmados por pey. La logica vive en procesarWebhook() (app/tools.php) para que el
// simulador de casos borde (app/simulador.php) pruebe exactamente el mismo camino.
require __DIR__ . '/app/conexion/Conexion.php';
require __DIR__ . '/app/datos/RepositorioSql.php';
require __DIR__ . '/app/tools.php';
require __DIR__ . '/app/pey/Pey.php';

function fin(int $http): void { http_response_code($http); exit; }
$ruta = getenv('PAGITOS_CONFIG') ?: __DIR__ . '/app/config.php';
if (!is_file($ruta)) fin(503);
$cfg = require $ruta;
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fin(405);

// Repositorio sin negocio: el cobro se busca por la referencia de pey y la bitacora toma el negocio del cobro.
fin(procesarWebhook(
    (string)($cfg['pey']['webhook_secret'] ?? ''),
    ['id' => $_SERVER['HTTP_WEBHOOK_ID'] ?? '', 'ts' => $_SERVER['HTTP_WEBHOOK_TIMESTAMP'] ?? '', 'firma' => $_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? ''],
    (string)file_get_contents('php://input'),
    fn() => Conexion::repositorio($cfg)
));
