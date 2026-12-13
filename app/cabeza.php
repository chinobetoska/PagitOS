<?php // Iconos, app instalable y vista previa al compartir. Requiere web.php ($cfg opcional para la URL absoluta de la imagen).
$baseOg = isset($cfg) && is_array($cfg) ? urlBase($cfg) : ''; ?>
<meta name="color-scheme" content="light dark">
<script src="<?= e(asset('tema.js')) ?>"></script>
<link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
<link rel="icon" href="assets/favicon-32.png" sizes="32x32" type="image/png">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
<link rel="manifest" href="assets/app.webmanifest">
<link rel="preload" href="assets/fuentes/caveat.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="assets/fuentes/inter.woff2" as="font" type="font/woff2" crossorigin>
<meta name="apple-mobile-web-app-title" content="PagitOS">
<meta name="mobile-web-app-capable" content="yes">
<?php if (empty($sinOg)): ?>
<meta property="og:type" content="website">
<meta property="og:site_name" content="PagitOS">
<meta property="og:locale" content="es_MX">
<meta property="og:title" content="PagitOS · Cobra lo que te deben, sin comisión">
<meta property="og:description" content="Anota las deudas de tus clientes y cóbralas con QR CoDi o link de pago. El comprobante llega por WhatsApp.">
<?php endif ?>
<?php if ($baseOg !== '' && empty($sinImagen)): ?>
<meta property="og:image" content="<?= e($baseOg) ?>/assets/vista-previa.jpg">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="PagitOS: cobra lo que te deben, sin comisión">
<meta name="twitter:card" content="summary_large_image">
<?php endif ?>
