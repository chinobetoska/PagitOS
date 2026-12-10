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

// Liga de WhatsApp. Sin telefono la persona elige el contacto; con telefono abre directo ese chat
// (10 digitos = Mexico, se antepone 52).
function whatsapp(string $texto, ?string $telefono = null): string {
    $t = preg_replace('/\D+/', '', (string)$telefono) ?? '';
    if (strlen($t) === 10) $t = '52' . $t;
    return 'https://wa.me/' . (strlen($t) >= 11 && strlen($t) <= 15 ? $t : '') . '?text=' . rawurlencode($texto);
}
// 5512345678 -> 55 1234 5678
function telefonoBonito(string $t): string {
    return strlen($t) === 10 ? substr($t, 0, 2) . ' ' . substr($t, 2, 4) . ' ' . substr($t, 6) : '+' . $t;
}
// Fecha limite en palabras: [texto, clase css] o null. Clases: vencida, pronto (3 dias o menos), al-dia.
function etiquetaVence(?string $vence, ?int $ahora = null): ?array {
    if (!$vence) return null;
    $hoy = new DateTime('@' . ($ahora ?? time())); $hoy->setTimezone(new DateTimeZone('America/Mexico_City')); $hoy->setTime(0, 0);
    $f = DateTime::createFromFormat('!Y-m-d', substr($vence, 0, 10), new DateTimeZone('America/Mexico_City'));
    if (!$f) return null;
    $meses = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    $txt = (int)$f->format('j') . ' ' . $meses[(int)$f->format('n') - 1] . ($f->format('Y') !== $hoy->format('Y') ? ' ' . $f->format('Y') : '');
    $dias = (int)round(($f->getTimestamp() - $hoy->getTimestamp()) / 86400);
    if ($dias < 0) return ['Venció el ' . $txt, 'vencida'];
    if ($dias === 0) return ['Vence hoy', 'pronto'];
    if ($dias === 1) return ['Vence mañana', 'pronto'];
    return ['Vence el ' . $txt, $dias <= 3 ? 'pronto' : 'al-dia'];
}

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

// Iconos de linea (24x24, toman el color del texto). Decorativos: el texto de al lado ya dice que hacen.
function icono(string $n): string {
    static $trazos = [
        'buscar'  => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'mas'     => '<path d="M12 5v14M5 12h14"/>',
        'qr'      => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM20 14v.01M14 20h.01M17 20h4v-3"/>',
        'whatsapp'=> '<path d="M20 11.5a8.5 8.5 0 0 1-12.6 7.4L3 20l1.2-4.2A8.5 8.5 0 1 1 20 11.5Z"/><path d="M9 8.5c0 3.5 2.5 6.5 6.5 6.5l1-1.6-2-1-1 1c-1.2-.5-2.4-1.7-2.9-2.9l1-1-1-2L9 8.5Z"/>',
        'basura'  => '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
        'chispa'  => '<path d="M12 3v4M12 17v4M3 12h4M17 12h4M6 6l2.5 2.5M15.5 15.5 18 18M6 18l2.5-2.5M15.5 8.5 18 6"/>',
        'salir'   => '<path d="M15 4h4v16h-4M10 8l-4 4 4 4M6 12h10"/>',
        'pulso'   => '<path d="M3 12h4l2-6 4 12 2-6h6"/>',
        'menu'    => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'cerrar'  => '<path d="M6 6l12 12M18 6 6 18"/>',
        'reloj'   => '<circle cx="12" cy="12" r="8"/><path d="M12 8v4l3 2"/>',
        'check'   => '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
        'billete' => '<rect x="2.5" y="6" width="19" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 9.5v.01M18 14.5v.01"/>',
        'telefono'=> '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2Z"/>',
        'engrane' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1Z"/>',
        'lapiz'   => '<path d="M4 20h4L19 9l-4-4L4 16v4Z"/><path d="m13.5 6.5 4 4"/>',
        'campana' => '<path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15L6 16Z"/><path d="M10 20a2 2 0 0 0 4 0"/>',
        'lista'   => '<path d="M9 6h11M9 12h11M9 18h11M4.5 6h.01M4.5 12h.01M4.5 18h.01"/>',
        'descargar'=> '<path d="M12 4v11M7.5 10.5 12 15l4.5-4.5M5 19h14"/>',
        'casa'    => '<path d="M4 11 12 4l8 7"/><path d="M6 10v10h4v-6h4v6h4V10"/>',
        'puntos'  => '<circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/>',
        'usuario' => '<circle cx="12" cy="8.5" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/>',
        'flecha'  => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
        'matraz'  => '<path d="M9 3h6M10 3v6l-5 9a2 2 0 0 0 1.8 3h10.4a2 2 0 0 0 1.8-3l-5-9V3M7.5 15h9"/>',
    ];
    return '<svg class="ico" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ($trazos[$n] ?? '') . '</svg>';
}
// Icono para el estado visible de un cobro (pendiente, pagado, vencido o cancelado)
function iconoEstado(string $clase): string {
    return icono(['pagado' => 'check', 'pendiente' => 'reloj', 'preparado' => 'reloj'][$clase] ?? 'cerrar');
}

// ESTADO DE CUENTA PUBLICO de un cliente: liga firmada que se manda por WhatsApp.
// El codigo lleva negocio + nombre (en minusculas) y una firma; incluye el demo para que no sirva en otra base.
// Si se cambia el nombre del cliente, la liga anterior deja de servir (hay que mandar la nueva).
function tipoCuenta(?string $demo): string { return $demo ? "cuenta:$demo" : 'cuenta'; }
function firmaCuenta(string $tipo, int $negocio, string $nombre, string $llave): string {
    if ($llave === '') throw new RuntimeException('Falta APP_KEY en el .env');
    return substr(hash_hmac('sha256', "$tipo:$negocio:$nombre", $llave), 0, 32);
}
function codigoCuenta(array $cfg, int $negocio, string $cliente, ?string $demo): string {
    $nombre = mb_strtolower(trim($cliente));
    return $negocio . '.' . rtrim(strtr(base64_encode($nombre), '+/', '-_'), '=') . '.' . firmaCuenta(tipoCuenta($demo), $negocio, $nombre, (string)($cfg['app_key'] ?? ''));
}
// Devuelve [negocio, nombre en minusculas] o lanza 'No encontrado'
function cuentaDeCodigo(array $cfg, string $codigo, ?string $demo): array {
    $p = explode('.', $codigo);
    if (count($p) !== 3 || !ctype_digit($p[0]) || strlen($p[1]) > 600) throw new ErrorNegocio('No encontrado');
    $nombre = base64_decode(strtr($p[1], '-_', '+/'), true);
    if ($nombre === false || $nombre === '' || !mb_check_encoding($nombre, 'UTF-8')) throw new ErrorNegocio('No encontrado');
    if (!hash_equals(firmaCuenta(tipoCuenta($demo), (int)$p[0], $nombre, (string)($cfg['app_key'] ?? '')), $p[2])) throw new ErrorNegocio('No encontrado');
    return [(int)$p[0], $nombre];
}
function urlCuenta(array $cfg, int $negocio, string $cliente, ?string $demo): string {
    return urlBase($cfg) . '/cuenta.php?c=' . rawurlencode(codigoCuenta($cfg, $negocio, $cliente, $demo)) . ($demo ? '&d=' . $demo : '');
}
function mensajeCuenta(string $cliente, int $saldo, string $negocio, string $url): string {
    return 'Hola ' . $cliente . ', aquí puedes ver tu cuenta' . ($negocio !== '' ? ' en ' . $negocio : '')
        . ($saldo > 0 ? ' (saldo: ' . pesos($saldo) . ') y pagar con CoDi desde la app de tu banco, sin comisión' : '') . ': ' . $url;
}

// Boton de regreso arriba de cada pantalla. Con $atras el navegador regresa a la pagina anterior de PagitOS
// (interfaz.js / recibo.js); si se abrio directo (link de WhatsApp, pestaña nueva), va a $href.
function botonVolver(string $href, string $texto = 'Volver', bool $atras = true): string {
    return '<p class="migas noimprimir"><a href="' . e($href) . '"' . ($atras ? ' data-atras' : '') . '>' . icono('flecha') . e($texto) . '</a></p>';
}
