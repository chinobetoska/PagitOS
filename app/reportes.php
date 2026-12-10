<?php
// REPORTES: grafica de cobros, historial con filtros, ficha del cliente y descarga en CSV (Excel).
// Solo lectura y solo con el contrato Repositorio: sirve igual en MySQL, Supabase, SQLite y MongoDB.
// Requiere tools.php, web.php y tablero.php.

const ZONA_MX = 'America/Mexico_City';
const DIAS_CORTOS = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];

// Fecha UTC de la base en hora del centro, en el formato que Excel entiende como fecha (AAAA-MM-DD HH:MM)
function fechaLocal(?string $utc, string $formato = 'Y-m-d H:i'): string {
    if (!$utc) return '';
    try { return (new DateTime($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(ZONA_MX))->format($formato); }
    catch (Throwable) { return ''; }
}

// Medianoche (hora del centro) de hace $dias dias, en UTC como la guardan las bases
function inicioHaceDiasUtc(int $dias, ?int $ahora = null): string {
    $f = new DateTime('@' . ($ahora ?? time()));
    $f->setTimezone(new DateTimeZone(ZONA_MX));
    $f->setTime(0, 0)->modify("-$dias days");
    return $f->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

// Cobrado por dia (hora del centro) en los ultimos $dias dias, incluido hoy. Cuenta pey, simulados y efectivo.
function cobradoPorDia(Repositorio $repo, int $dias = 7, ?int $ahora = null): array {
    $ahora ??= time();
    $zona = new DateTimeZone(ZONA_MX);
    $hoy = (new DateTime('@' . $ahora))->setTimezone($zona)->setTime(0, 0);
    $serie = [];
    for ($i = $dias - 1; $i >= 0; $i--) {
        $d = (clone $hoy)->modify("-$i days");
        $serie[$d->format('Y-m-d')] = ['fecha' => $d->format('Y-m-d'), 'dia' => DIAS_CORTOS[(int)$d->format('w')], 'num' => $d->format('j'),
            'hoy' => $i === 0, 'centavos' => 0, 'pagos' => 0];
    }
    foreach ($repo->listarPagos(['desde' => inicioHaceDiasUtc($dias - 1, $ahora), 'limite' => 5000]) as $p) {
        $k = fechaLocal($p['creado'], 'Y-m-d');
        if (!isset($serie[$k])) continue;
        $serie[$k]['centavos'] += (int)$p['monto_centavos'];
        $serie[$k]['pagos']++;
    }
    $serie = array_values($serie);
    return ['dias' => $serie, 'total_centavos' => array_sum(array_column($serie, 'centavos')),
        'maximo_centavos' => max(array_column($serie, 'centavos') ?: [0])];
}

// Historial de cobros: periodo y estado (clave => etiqueta)
const PERIODOS_HISTORIAL = ['7' => '7 días', '30' => '30 días', 'hoy' => 'Hoy', 'todo' => 'Todo'];
const ESTADOS_HISTORIAL = ['' => 'Todos', 'pagado' => 'Pagados', 'pendiente' => 'Pendientes', 'expirado' => 'Vencidos', 'cancelado' => 'Cancelados'];

function desdePeriodo(string $periodo, ?int $ahora = null): ?string {
    return match ($periodo) { 'hoy' => inicioDeHoyUtc($ahora), '7' => inicioHaceDiasUtc(6, $ahora), '30' => inicioHaceDiasUtc(29, $ahora), default => null };
}

function historial(Repositorio $repo, string $periodo, string $estado, int $limite = 200): array {
    $cobros = $repo->historialCobros(['desde' => desdePeriodo($periodo), 'estado' => $estado, 'limite' => $limite]);
    $cobrado = 0; $pagados = 0;
    foreach ($cobros as $c) { $cobrado += (int)$c['pagado_centavos']; if ((int)$c['pagado_centavos'] > 0) $pagados++; }
    return ['cobros' => $cobros, 'cobrado_centavos' => $cobrado, 'pagados' => $pagados];
}

// Ficha de un cliente: sus deudas (todas), sus pagos y sus cobros. El nombre se compara sin distinguir mayusculas.
function fichaCliente(Repositorio $repo, string $cliente): ?array {
    $cliente = trim($cliente);
    if ($cliente === '' || mb_strlen($cliente) > 100) return null;
    $igual = fn(string $n): bool => mb_strtolower(trim($n)) === mb_strtolower($cliente);
    $deudas = array_values(array_filter(buscarDeudas($repo, ['cliente' => $cliente, 'estado' => 'todas'])['deudas'], fn($d) => $igual($d['cliente'])));
    if (!$deudas) return null;
    $pagos = $repo->listarPagos(['cliente' => $cliente, 'limite' => 200]);
    $cobros = $repo->historialCobros(['cliente' => $cliente, 'limite' => 50]);
    $creadas = array_filter(array_column($deudas, 'creada'));
    return [
        'cliente' => $deudas[0]['cliente'], 'deudas' => $deudas, 'pagos' => $pagos, 'cobros' => $cobros,
        'debe_centavos' => array_sum(array_map(fn($d) => max((int)$d['saldo_centavos'], 0), $deudas)),
        'pagado_centavos' => array_sum(array_map(fn($p) => (int)$p['monto_centavos'], $pagos)),
        'cliente_desde' => $creadas ? min($creadas) : null,
    ];
}

// Celda segura para Excel: un texto que empieza con = + - @ se tomaria como formula
function celdaCsv($v): string {
    $v = (string)$v;
    return $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false ? "'" . $v : $v;
}

// Descarga CSV en UTF-8 con BOM (Excel muestra bien los acentos) y termina la peticion
function enviarCsv(string $nombre, array $encabezados, array $filas): never {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-z0-9._-]/', '', $nombre) . '"');
    $f = fopen('php://output', 'w');
    fwrite($f, "\xEF\xBB\xBF");
    fputcsv($f, $encabezados, ',', '"', '');
    foreach ($filas as $fila) fputcsv($f, array_map('celdaCsv', $fila), ',', '"', '');
    fclose($f);
    exit;
}

function montoCsv($centavos): string { return number_format((int)$centavos / 100, 2, '.', ''); }

// Exporta deudas, cobros o pagos del negocio del repositorio
function exportarCsv(Repositorio $repo, string $que): never {
    $fecha = fechaLocal(gmdate('Y-m-d H:i:s'), 'Y-m-d');
    $folio = fn($id) => 'PG-' . str_pad((string)(int)$id, 6, '0', STR_PAD_LEFT);
    $etiquetas = ['pendiente' => 'Pendiente', 'parcial' => 'Abono parcial', 'reserva' => 'Con reserva', 'liquidada' => 'Liquidada'];
    switch ($que) {
        case 'deudas':
            $filas = array_map(fn($d) => [$d['cliente'], $d['concepto'], montoCsv($d['monto_original_centavos']), montoCsv($d['saldo_centavos']),
                montoCsv($d['apartado_centavos']), $etiquetas[tipoDeuda($d)], fechaLocal($d['creada'])], buscarDeudas($repo, ['estado' => 'todas'])['deudas']);
            enviarCsv("pagitos-deudas-$fecha.csv", ['Cliente', 'Concepto', 'Monto original', 'Saldo', 'Apartado en cobro vigente', 'Estado', 'Creada'], $filas);
        case 'cobros':
            $filas = array_map(fn($c) => [$folio($c['cobro_id']), $c['cliente'], $c['concepto'], montoCsv($c['monto_centavos']), ucfirst(estadoVisible($c)[0]),
                montoCsv($c['pagado_centavos']), FORMAS_DE_PAGO[formaDePago($c['transaccion'])], fechaLocal($c['creado']), fechaLocal($c['pagado_en'])],
                $repo->historialCobros(['limite' => 5000]));
            enviarCsv("pagitos-cobros-$fecha.csv", ['Folio', 'Cliente', 'Concepto', 'Monto', 'Estado', 'Pagado', 'Forma de pago', 'Creado', 'Pagado el'], $filas);
        case 'pagos':
            $filas = array_map(fn($p) => [$folio($p['cobro_id']), $p['cliente'], $p['concepto'], montoCsv($p['monto_centavos']),
                FORMAS_DE_PAGO[formaDePago($p['transaccion_id'])], fechaLocal($p['creado']), formaDePago($p['transaccion_id']) === 'pey' ? $p['transaccion_id'] : ''],
                $repo->listarPagos(['limite' => 5000]));
            enviarCsv("pagitos-pagos-$fecha.csv", ['Folio', 'Cliente', 'Concepto', 'Monto', 'Forma de pago', 'Fecha', 'Referencia pey'], $filas);
    }
    throw new ErrorNegocio('Ese reporte no existe');
}
