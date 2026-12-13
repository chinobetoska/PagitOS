<?php
// Paginas legales publicas (privacidad.php y terminos.php): sin sesion, sin base de datos, mismo estilo que la app.
require_once __DIR__ . '/web.php';

// Correo de contacto de las paginas legales. Cambialo aqui cuando haya un correo de soporte propio.
const LEGAL_CORREO = 'robertojuarezdelgadillo@gmail.com';
const LEGAL_FECHA = '13 de diciembre de 2026';

function paginaLegal(string $titulo, string $descripcion, string $otra, string $otraTitulo, callable $cuerpo): void {
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; frame-ancestors 'none'; form-action 'none'");
    $sinOg = true; $sinImagen = true; ?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#0a1630">
<title><?= e($titulo) ?> · PagitOS</title>
<meta name="description" content="<?= e($descripcion) ?>">
<?php require __DIR__ . '/cabeza.php'; ?>
<link rel="stylesheet" href="<?= e(asset('estilo.css')) ?>">
</head>
<body>
<a class="saltar" href="#contenido">Saltar al contenido</a>
<header><b><span class="sello-marca"><img class="logo" src="assets/mascota.svg" alt="" width="32" height="32">PagitOS</span></b></header>
<main id="contenido" tabindex="-1" class="medio">
<section class="legal">
<h1><?= e($titulo) ?></h1>
<p class="sutil">Última actualización: <?= e(LEGAL_FECHA) ?></p>
<?php $cuerpo(); ?>
<h2>Contacto</h2>
<p>Para cualquier duda o solicitud sobre este documento escríbenos a <b><?= e(LEGAL_CORREO) ?></b>.</p>
<p class="centro"><a href="<?= e($otra) ?>"><?= e($otraTitulo) ?></a> · <a href="index.php">Ir a PagitOS</a></p>
</section>
</main>
</body>
</html>
<?php }
