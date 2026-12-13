<?php
// Diagnostico de cobros reales con pey (ver app/diagnostico.php). Solo para el dueno del negocio principal (1)
// con sesion iniciada; a cualquier otro le responde 404. No crea cobros ni muestra secretos.
require __DIR__ . '/app/conexion/Conexion.php';
require __DIR__ . '/app/datos/RepositorioSql.php';
require __DIR__ . '/app/datos/CuentasSql.php';
require __DIR__ . '/app/tools.php';
require __DIR__ . '/app/pey/Pey.php';
require __DIR__ . '/app/web.php';
require __DIR__ . '/app/diagnostico.php';

$ruta = getenv('PAGITOS_CONFIG') ?: __DIR__ . '/app/config.php';
if (!is_file($ruta)) { http_response_code(503); exit; }
$cfg = require $ruta;
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
session_start();
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; form-action 'self'");
if (empty($_SESSION['dentro']) || !empty($_SESSION['demo']) || (int)($_SESSION['negocio'] ?? 0) !== 1) { http_response_code(404); exit; }

// La prueba en vivo sale a internet: solo con POST y el token CSRF de la sesion
$red = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && is_string($_POST['csrf'] ?? null) && hash_equals((string)($_SESSION['csrf'] ?? ''), $_POST['csrf']);
$host = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')) ?: null;
$r = diagnosticoPey($cfg, $red, $host);
$listo = diagnosticoListo($r);
$icono = ['ok' => '✅', 'aviso' => '⚠️', 'mal' => '❌', 'info' => 'ℹ️'];
?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Diagnóstico pey · PagitOS</title>
<?php $sinOg = true; $sinImagen = true; require __DIR__ . '/app/cabeza.php'; ?>
<link rel="stylesheet" href="<?= e(asset('estilo.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('diagnostico.css')) ?>">
</head>
<body>
<a class="saltar" href="#contenido">Saltar al contenido</a>
<header><b><span class="sello-marca"><img class="logo" src="assets/mascota.svg" alt="" width="32" height="32">PagitOS</span> <small class="negocio">Diagnóstico de cobros reales</small></b><span class="menu"><a href="index.php">Volver</a></span></header>
<main class="diag" id="contenido">
<h1>Diagnóstico de cobros reales</h1>
<?php $cuenta = array_count_values(array_column($r, 'e')); ?>
<div class="diag-resumen <?= $listo ? 'listo' : 'falta' ?>"><span class="diag-sello" aria-hidden="true"><?= $listo ? '✅' : '⚠️' ?></span>
  <div><b><?= $listo ? 'Listo para cobros CoDi reales.' : 'Todavía no está listo para cobros reales.' ?></b>
  <small><?= (int)($cuenta['ok'] ?? 0) ?> en orden · <?= (int)($cuenta['aviso'] ?? 0) ?> por revisar · <?= (int)($cuenta['mal'] ?? 0) ?> con error<?= $listo ? '' : '. Revisa lo marcado con ❌ o ⚠️.' ?></small></div></div>
<?php $g = null; foreach ($r as $x): if ($x['g'] !== $g): if ($g !== null) echo '</ul>'; $g = $x['g']; ?>
<h2><?= e($g) ?></h2><ul>
<?php endif ?>
<li class="<?= e($x['e']) ?>"><span class="diag-ico" aria-hidden="true"><?= $icono[$x['e']] ?></span><span><b><?= e($x['n']) ?></b><br><small><?= e($x['d']) ?></small></span></li>
<?php endforeach; if ($g !== null) echo '</ul>' ?>
<?php if (!$red): ?>
<form method="post"><input type="hidden" name="csrf" value="<?= e((string)($_SESSION['csrf'] ?? '')) ?>">
<button>Probar conexión con pey y el webhook</button>
<p class="diag-nota">Hace una consulta de solo lectura a pey y se manda un evento de prueba firmado a su propio webhook. No crea cobros ni mueve dinero.</p>
</form>
<?php endif ?>
</main>
</body>
</html>
