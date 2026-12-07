<?php
// Ayudas para las paginas web (index.php y recibo.php).
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function pesos($c): string { return '$' . number_format($c / 100, 2); }
// Ruta de un archivo de assets/ con su version (fecha de modificacion): tras cada cambio el navegador
// descarga el JS/CSS nuevo en lugar de usar el que tenia en cache.
function asset(string $archivo): string {
    $v = @filemtime(__DIR__ . '/../assets/' . $archivo);
    return 'assets/' . $archivo . ($v ? '?v=' . $v : '');
}

// https://tu-dominio sin diagonal final. Usa APP_URL; si falta, la deduce de la peticion.
function urlBase(array $cfg): string {
    $u = rtrim((string)($cfg['app_url'] ?? ''), '/');
    if (str_starts_with($u, 'https://') || str_starts_with($u, 'http://')) return $u;
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $host = preg_replace('/[^A-Za-z0-9.:\-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    return ($https ? 'https' : 'http') . "://$host$dir";
}

// Comprobante publico de un cobro. La firma incluye el demo para que un codigo no sirva en otra base.
function tipoRecibo(?string $demo): string { return $demo ? "recibo:$demo" : 'recibo'; }
function urlRecibo(array $cfg, int $cobroId, ?string $demo): string {
    $c = codigoDe(tipoRecibo($demo), $cobroId, (string)($cfg['app_key'] ?? ''));
    return urlBase($cfg) . '/recibo.php?c=' . rawurlencode($c) . ($demo ? '&d=' . $demo : '');
}

// Liga de WhatsApp sin numero: la persona elige el contacto.
function whatsapp(string $texto): string { return 'https://wa.me/?text=' . rawurlencode($texto); }

// Deep link que entrega el asistente tras preparar un cobro. Firma propia ('aprobar'): solo abre cobros de la
// base real con sesion iniciada; nunca se resuelve dentro de un demo.
function urlAprobar(array $cfg, int $cobroId): string {
    return urlBase($cfg) . '/index.php?aprobar=' . rawurlencode(codigoDe('aprobar', $cobroId, (string)($cfg['app_key'] ?? '')));
}

// Mensaje de WhatsApp con el comprobante de un cobro pagado.
function mensajeRecibo(array $c, string $negocio, string $recibo): string {
    return 'Hola ' . $c['cliente'] . ', recibimos tu pago de ' . pesos($c['monto_centavos']) . ' en ' . $negocio . '. '
        . ($c['saldo_centavos'] > 0 ? 'Te queda un saldo de ' . pesos($c['saldo_centavos']) . '. ' : 'Tu cuenta quedó liquidada. ¡Gracias! ')
        . 'Tu comprobante: ' . $recibo;
}

// Respuesta del polling del QR activo (index.php?estado=codigo).
function estadoCobroJson(array $cfg, array $c, ?string $demo, string $negocio): array {
    $exp = $c['expira'] !== null && $c['expira'] !== '' ? (int)$c['expira'] : null;
    [$etiqueta, $clase, $qrVivo] = estadoVisible($c);
    $recibo = $c['estado'] === 'pagado' ? urlRecibo($cfg, (int)$c['cobro_id'], $demo) : null;
    return [
        'ok' => true,
        'cobro_id' => (int)$c['cobro_id'],
        'estado' => $c['estado'],
        'etiqueta' => $etiqueta,
        'clase' => $clase,
        'qr_vigente' => $c['estado'] === 'pendiente' && $qrVivo,
        'expires_at' => $exp ? gmdate('c', $exp) : null,
        'segundos_restantes' => $exp && $c['estado'] === 'pendiente' ? max(0, $exp - time()) : null,
        'saldo_centavos' => (int)$c['saldo_centavos'],
        'pago_tardio' => !empty($c['pago_tardio']),
        'recibo_url' => $recibo,
        'whatsapp_url' => $recibo ? whatsapp(mensajeRecibo($c, $negocio, $recibo)) : null,
    ];
}

// Fecha guardada en UTC mostrada en hora del centro de Mexico.
function fechaMx(?string $utc): string {
    if (!$utc) return '';
    try {
        $f = new DateTime($utc, new DateTimeZone('UTC'));
        $f->setTimezone(new DateTimeZone('America/Mexico_City'));
        $meses = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        return $f->format('j') . ' ' . $meses[(int)$f->format('n') - 1] . ' ' . $f->format('Y, H:i');
    } catch (Throwable) { return ''; }
}
