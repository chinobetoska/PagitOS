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
    $deudas = array_values(array_filter(buscarDeudas($repo, ['cliente' => $cliente, 'estado' => 'todas'], TODAS_LAS_DEUDAS)['deudas'], fn($d) => $igual($d['cliente'])));
    if (!$deudas) return null;
    $pagos = $repo->listarPagos(['cliente' => $cliente, 'limite' => 200]);
    $cobros = $repo->historialCobros(['cliente' => $cliente, 'limite' => 50]);
    $creadas = array_filter(array_column($deudas, 'creada'));
    return [
        'cliente' => $deudas[0]['cliente'], 'deudas' => $deudas, 'pagos' => $pagos, 'cobros' => $cobros,
        'debe_centavos' => array_sum(array_map(fn($d) => max((int)$d['saldo_centavos'], 0), $deudas)),
        'pagado_centavos' => array_sum(array_map(fn($p) => (int)$p['monto_centavos'], $pagos)),
        'cliente_desde' => $creadas ? min($creadas) : null,
        'telefono' => array_values(array_filter(array_column($deudas, 'telefono')))[0] ?? null,
        'vence' => min(array_filter(array_map(fn($d) => $d['saldo_centavos'] > 0 ? $d['vence'] : null, $deudas)) ?: [null]),
    ];
}

// Directorio de clientes: uno por nombre (sin distinguir mayusculas), con lo que debe, lo que ha pagado y su ultima deuda.
// Primero los que mas deben; luego los que ya estan al corriente, por nombre.
function directorioClientes(Repositorio $repo, string $buscar = ''): array {
    $por = [];
    foreach (buscarDeudas($repo, ['cliente' => $buscar, 'estado' => 'todas'], TODAS_LAS_DEUDAS)['deudas'] as $d) {
        $k = mb_strtolower(trim((string)$d['cliente']));
        $c = &$por[$k];
        $c ??= ['cliente' => trim((string)$d['cliente']), 'debe_centavos' => 0, 'pagado_centavos' => 0, 'deudas' => 0, 'abiertas' => 0, 'ultima' => null, 'vence' => null];
        $saldo = (int)$d['saldo_centavos'];
        $c['debe_centavos'] += max($saldo, 0);
        $c['pagado_centavos'] += max((int)$d['monto_original_centavos'] - $saldo, 0); // lo abonado (CoDi o efectivo)
        $c['deudas']++;
        if ($saldo > 0) {
            $c['abiertas']++;
            if (!empty($d['vence']) && ($c['vence'] === null || $d['vence'] < $c['vence'])) $c['vence'] = $d['vence'];
        }
        if (!empty($d['creada']) && ($c['ultima'] === null || $d['creada'] > $c['ultima'])) $c['ultima'] = $d['creada'];
        unset($c);
    }
    $lista = array_values($por);
    usort($lista, fn($a, $b) => [$b['debe_centavos'], mb_strtolower($a['cliente'])] <=> [$a['debe_centavos'], mb_strtolower($b['cliente'])]);
    return ['buscar' => $buscar, 'clientes' => $lista,
        'debe_centavos' => array_sum(array_column($lista, 'debe_centavos')),
        'con_saldo' => count(array_filter($lista, fn($c) => $c['debe_centavos'] > 0))];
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
                montoCsv($d['apartado_centavos']), $etiquetas[tipoDeuda($d)], fechaLocal($d['creada']), (string)($d['vence'] ?? ''), (string)($d['telefono'] ?? '')], buscarDeudas($repo, ['estado' => 'todas'], TODAS_LAS_DEUDAS)['deudas']);
            enviarCsv("pagitos-deudas-$fecha.csv", ['Cliente', 'Concepto', 'Monto original', 'Saldo', 'Apartado en cobro vigente', 'Estado', 'Creada', 'Fecha límite', 'Teléfono'], $filas);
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

// ===== Para el asistente (MCP) y la pantalla de recordatorios. Solo lectura. =====

// Resumen del dia: cobrado hoy (con cada pago), por cobrar, quien debe mas y cobros que esperan pago.
function resumenDelDia(Repositorio $repo, ?int $ahora = null): array {
    $ahora ??= time();
    $t = tablero($repo, $ahora);
    $pagos = array_map(fn(array $p): array => [
        'cobro_id' => (int)$p['cobro_id'], 'cliente' => $p['cliente'], 'concepto' => $p['concepto'],
        'monto_centavos' => (int)$p['monto_centavos'], 'forma' => FORMAS_DE_PAGO[formaDePago($p['transaccion_id'])] ?? '',
        'hora' => fechaLocal($p['creado'], 'H:i'),
    ], $repo->listarPagos(['desde' => inicioDeHoyUtc($ahora), 'limite' => 200]));
    $porPagar = count(cobrosPorPagar($repo, $ahora));
    $texto = 'Hoy llevas ' . pesos($t['cobrado_hoy_centavos']) . ' cobrados en ' . $t['pagos_hoy'] . ' pago' . ($t['pagos_hoy'] === 1 ? '' : 's')
        . '. Te deben ' . pesos($t['por_cobrar_centavos']) . ' entre ' . $t['clientes'] . ' cliente' . ($t['clientes'] === 1 ? '' : 's') . '.'
        . ($t['top'] ? ' Quien más debe: ' . $t['top'][0]['cliente'] . ' (' . pesos($t['top'][0]['saldo_centavos']) . ').' : '')
        . ($porPagar ? " Hay $porPagar cobro" . ($porPagar === 1 ? '' : 's') . ' esperando pago o confirmación.' : '');
    return [
        'fecha' => fechaLocal(gmdate('Y-m-d H:i:s', $ahora), 'Y-m-d'),
        'cobrado_hoy_centavos' => $t['cobrado_hoy_centavos'], 'pagos_hoy' => $t['pagos_hoy'], 'pagos' => $pagos,
        'por_cobrar_centavos' => $t['por_cobrar_centavos'], 'clientes_con_deuda' => $t['clientes'],
        'quien_debe_mas' => $t['top'], 'cobros_por_pagar' => $porPagar, 'resumen' => $texto,
    ];
}

// Cobros que siguen abiertos: preparados sin confirmar y pendientes con QR o link vigente.
function cobrosPorPagar(Repositorio $repo, ?int $ahora = null): array {
    $ahora ??= time();
    $lista = array_merge($repo->historialCobros(['estado' => 'preparado', 'limite' => 100]), $repo->historialCobros(['estado' => 'pendiente', 'limite' => 100]));
    $lista = array_values(array_filter($lista, fn(array $c): bool => $c['estado'] === 'preparado' || estadoVisible($c, $ahora)[1] === 'pendiente'));
    usort($lista, fn($a, $b) => [$b['creado'], (int)$b['cobro_id']] <=> [$a['creado'], (int)$a['cobro_id']]);
    return array_map(fn(array $c): array => [
        'cobro_id' => (int)$c['cobro_id'], 'deuda_id' => (int)$c['deuda_id'], 'cliente' => $c['cliente'], 'concepto' => $c['concepto'],
        'monto_centavos' => (int)$c['monto_centavos'], 'estado' => $c['estado'], 'estado_visible' => estadoVisible($c, $ahora)[0],
        'creado' => fechaLocal($c['creado']),
    ], $lista);
}

// Historial de un cliente para el asistente. Acepta parte del nombre: si coincide con varios clientes, los lista.
function historialClienteAsistente(Repositorio $repo, string $nombre): array {
    $nombre = trim($nombre);
    if ($nombre === '' || strlen($nombre) > 100) throw new ErrorNegocio('Falta o es muy largo: cliente');
    $nombres = [];
    foreach (buscarDeudas($repo, ['cliente' => $nombre, 'estado' => 'todas'], TODAS_LAS_DEUDAS)['deudas'] as $d) $nombres[mb_strtolower(trim($d['cliente']))] ??= $d['cliente'];
    if (!$nombres) throw new ErrorNegocio('No encontré a ningún cliente con ese nombre');
    $exacto = $nombres[mb_strtolower($nombre)] ?? (count($nombres) === 1 ? reset($nombres) : null);
    if ($exacto === null) return ['varios_clientes' => array_values($nombres), 'siguiente' => 'Pregunta al usuario cuál de estos clientes quiere ver.'];
    $f = fichaCliente($repo, $exacto) ?? throw new ErrorNegocio('No encontré a ningún cliente con ese nombre');
    return [
        'cliente' => $f['cliente'], 'debe_centavos' => $f['debe_centavos'], 'pagado_centavos' => $f['pagado_centavos'],
        'cliente_desde' => fechaLocal($f['cliente_desde'], 'Y-m-d'),
        'deudas' => array_map(fn($d) => ['deuda_id' => $d['deuda_id'], 'concepto' => $d['concepto'], 'monto_original_centavos' => $d['monto_original_centavos'],
            'saldo_centavos' => $d['saldo_centavos'], 'estado' => tipoDeuda($d), 'creada' => fechaLocal($d['creada'], 'Y-m-d'), 'vence' => $d['vence']], $f['deudas']),
        'telefono' => $f['telefono'],
        'pagos' => array_map(fn($p) => ['cobro_id' => (int)$p['cobro_id'], 'concepto' => $p['concepto'], 'monto_centavos' => (int)$p['monto_centavos'],
            'forma' => FORMAS_DE_PAGO[formaDePago($p['transaccion_id'])] ?? '', 'fecha' => fechaLocal($p['creado'])], $f['pagos']),
    ];
}

// Recordatorios: un renglon por cliente con saldo, con su mensaje de WhatsApp listo.
function recordatorios(Repositorio $repo, string $negocio, ?callable $cuentaUrl = null): array {
    $por = [];
    foreach (buscarDeudas($repo, ['estado' => 'con_saldo'], TODAS_LAS_DEUDAS)['deudas'] as $d) {
        $k = mb_strtolower(trim($d['cliente']));
        $por[$k] ??= ['cliente' => $d['cliente'], 'saldo_centavos' => 0, 'conceptos' => [], 'telefono' => null, 'vence' => null];
        $por[$k]['saldo_centavos'] += (int)$d['saldo_centavos'];
        $por[$k]['conceptos'][] = $d['concepto'];
        $por[$k]['telefono'] ??= $d['telefono'] ?? null; // las deudas vienen de la mas nueva a la mas vieja
        if (!empty($d['vence']) && ($por[$k]['vence'] === null || $d['vence'] < $por[$k]['vence'])) $por[$k]['vence'] = $d['vence'];
    }
    usort($por, fn($a, $b) => [$b['saldo_centavos'], $a['cliente']] <=> [$a['saldo_centavos'], $b['cliente']]);
    foreach ($por as &$r) {
        $r['cuenta_url'] = $cuentaUrl ? $cuentaUrl($r['cliente']) : null;
        $r['mensaje'] = mensajeRecordatorio($r['cliente'], $r['saldo_centavos'], $negocio, $r['conceptos'], $r['vence'], $r['cuenta_url']);
    }
    unset($r);
    return $por;
}
// Con $cuenta (liga del estado de cuenta) el cliente puede pagar solo; sin ella se ofrece mandarle el cobro.
function mensajeRecordatorio(string $cliente, int $saldo, string $negocio, array $conceptos, ?string $vence = null, ?string $cuenta = null): string {
    $c = count($conceptos) === 1 ? $conceptos[0] : implode(', ', array_slice($conceptos, 0, 3)) . (count($conceptos) > 3 ? '…' : '');
    $v = etiquetaVence($vence);
    return 'Hola ' . $cliente . ', te recuerdo que tienes un saldo pendiente de ' . pesos($saldo) . ($negocio !== '' ? ' en ' . $negocio : '') . ' (' . $c . ')'
        . ($v ? '. ' . $v[0] : '') . '. ' . ($cuenta ? 'Puedes ver tu cuenta y pagar con CoDi desde la app de tu banco, sin comisión: ' . $cuenta : 'Si quieres te mando tu cobro CoDi para pagar desde la app de tu banco, sin comisión.');
}
// Recordatorio de un cliente para el asistente: acepta parte del nombre, como historial_cliente.
function textoRecordatorio(Repositorio $repo, string $nombre, string $negocio, ?callable $cuentaUrl = null): array {
    $nombre = trim($nombre);
    if ($nombre === '' || strlen($nombre) > 100) throw new ErrorNegocio('Falta o es muy largo: cliente');
    $todos = recordatorios($repo, $negocio, $cuentaUrl);
    $coinciden = array_values(array_filter($todos, fn($r) => stripos($r['cliente'], $nombre) !== false));
    $exacto = array_values(array_filter($coinciden, fn($r) => mb_strtolower($r['cliente']) === mb_strtolower($nombre)));
    if ($exacto) $coinciden = $exacto;
    if (!$coinciden) throw new ErrorNegocio('Ese cliente no tiene saldo pendiente o no existe');
    if (count($coinciden) > 1) return ['varios_clientes' => array_column($coinciden, 'cliente'), 'siguiente' => 'Pregunta al usuario a cuál cliente quiere recordarle.'];
    $r = $coinciden[0];
    return ['cliente' => $r['cliente'], 'saldo_centavos' => $r['saldo_centavos'], 'vence' => $r['vence'], 'mensaje' => $r['mensaje'], 'estado_cuenta_url' => $r['cuenta_url'],
        'whatsapp_url' => whatsapp($r['mensaje'], $r['telefono']), 'chat_directo' => $r['telefono'] !== null,
        'siguiente' => 'Muestra el mensaje y el enlace. PagitOS no envia mensajes: el usuario lo manda desde WhatsApp.'];
}
