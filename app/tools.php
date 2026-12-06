<?php
class ErrorNegocio extends RuntimeException {}

// Codigos para URLs y formularios: "id.firma". Sin la firma, cambiar el id no abre nada.
function codigoDe(string $tipo, int $id, string $llave): string {
    if ($llave === '') throw new RuntimeException('Falta APP_KEY en el .env');
    return $id . '.' . substr(hash_hmac('sha256', "$tipo:$id", $llave), 0, 32);
}
function idDeCodigo(string $tipo, string $codigo, string $llave): int {
    [$id, $firma] = array_pad(explode('.', $codigo, 2), 2, '');
    if (!ctype_digit($id) || $firma === '' || !hash_equals(codigoDe($tipo, (int)$id, $llave), (int)$id . '.' . $firma)) throw new ErrorNegocio('No encontrado');
    return (int)$id;
}
function codigoCobro(int $id, string $llave): string { return codigoDe('cobro', $id, $llave); }
function cobroDeCodigo(string $codigo, string $llave): int { return idDeCodigo('cobro', $codigo, $llave); }

function texto(array $a, string $k, int $max): string {
    $v = isset($a[$k]) && is_string($a[$k]) ? trim($a[$k]) : '';
    if ($v === '' || strlen($v) > $max) throw new ErrorNegocio("Falta o es muy largo: $k");
    return $v;
}

function entero(array $a, string $k): int {
    $v = $a[$k] ?? null;
    if (!is_int($v) || $v <= 0 || $v > 100000000) throw new ErrorNegocio("$k debe ser un entero positivo");
    return $v;
}

function definiciones(bool $simulado): array {
    $s = ['type' => 'string'];
    $i = ['type' => 'integer', 'minimum' => 1];
    // $requeridos null = todas las propiedades son obligatorias
    $t = function (string $n, string $d, array $props, ?array $requeridos = null) {
        return ['name' => $n, 'description' => $d, 'inputSchema' => [
            'type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $requeridos ?? array_keys($props),
        ]];
    };
    $lista = [
        $t('registrar_deuda', 'Registra una deuda. El monto va en centavos (80 pesos = 8000).', ['cliente' => $s, 'concepto' => $s, 'monto_centavos' => $i]),
        $t('consultar_deuda', 'Busca deudas pendientes por nombre del cliente.', ['cliente' => $s]),
        $t('preparar_cobro', 'Prepara un cobro SIN enviarlo. Muestra cliente y monto al usuario y pide confirmacion.', ['deuda_id' => $i, 'monto_centavos' => $i]),
        $t('confirmar_cobro', $simulado ? 'Genera el cobro. Usar solo despues de que el usuario confirme explicitamente.' : 'No genera cobros reales: el usuario confirma en la pantalla.', ['cobro_id' => $i]),
        $t('consultar_cobro', 'Consulta estado del cobro y saldo de la deuda.', ['cobro_id' => $i]),
        $t('buscar_deudas', 'SOLO LECTURA. Lista deudas filtrando por cliente (parcial, sin importar mayusculas), estado y monto minimo en centavos. Devuelve monto original, saldo, apartado en cobros vigentes y saldo libre para cobrar. El minimo se compara con el saldo (en "liquidadas", con el monto original).', [
            'cliente' => $s + ['description' => 'Parte del nombre; vacio = todos'],
            'estado' => ['type' => 'string', 'enum' => ['con_saldo', 'liquidadas', 'todas'], 'default' => 'con_saldo'],
            'monto_minimo_centavos' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
        ], []),
        $t('resumen_cobranza', 'SOLO LECTURA. Totales cobrados (pagado), apartados en cobros vigentes (pendiente), cobros preparados sin confirmar, saldo por cobrar y cobros recientes con enlace al comprobante.', [], []),
    ];
    if ($simulado) $lista[] = $t('simular_pago', 'SOLO PRUEBAS: marca un cobro pendiente como pagado.', ['cobro_id' => $i]);
    return $lista;
}

// CAPA DE LOGICA: solo habla con el contrato Repositorio.
function cobro(Repositorio $repo, int $id, bool $bloquear = false): array {
    return $repo->cobro($id, $bloquear) ?? throw new ErrorNegocio('Cobro no encontrado');
}

// UUID v4 para Idempotency-Key
function uuid4(): string {
    $b = random_bytes(16);
    $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
    $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

// Cobros pendientes cuyo QR y link ya vencieron pasan a 'expirado' y su saldo vuelve a estar disponible.
function liberarCobrosExpirados(Repositorio $repo, ?int $deudaId = null): int {
    return $repo->expirarVencidos(time(), $deudaId);
}

// Pendiente con referencia de pey (o simulada) y aun sin vencer: confirmar otra vez no debe volver a cobrar.
function cobroVigente(array $c, ?int $ahora = null): bool {
    return $c['estado'] === 'pendiente' && !empty($c['referencia']) && ($c['expira'] === null || (int)$c['expira'] > ($ahora ?? time()));
}

// Saldo que aun no esta comprometido en cobros pendientes
function disponible(Repositorio $repo, int $deuda, bool $bloquear = false): int {
    $saldo = $repo->saldo($deuda, $bloquear) ?? throw new ErrorNegocio('Deuda no encontrada');
    return $saldo - $repo->pendiente($deuda);
}

// Pago confirmado por pey. Repetir la misma transaccion no abona dos veces.
// Siempre se bloquea primero la deuda y luego el cobro (mismo orden que al confirmar) para no cruzar candados.
// Si algo falla la transaccion se revierte y el webhook responde 500 para que pey reintente.
function registrarPago(Repositorio $repo, string $referencia, string $tx, int $centavos): bool {
    $ref = $repo->cobroPorReferencia($referencia);
    if (!$ref) return false;
    $repo->transaccion(function () use ($repo, $ref, $referencia, $tx, $centavos) {
        $d = (int)$ref['deuda_id'];
        $saldo = $repo->saldo($d, true) ?? 0;
        $c = cobro($repo, (int)$ref['cobro_id'], true);
        if ($repo->pagoRegistrado($tx)) return; // webhook repetido
        // Tarde: el cobro ya se habia dado por vencido o cancelado, o se pago despues de que vencio el canal usado.
        // Un pago por QR se compara con los 10 min del QR aunque el link de 24 h siga vivo. El dinero llego: se abona igual.
        $vence = $c['referencia'] === $referencia ? qrVence($c) : ($c['expira'] !== null ? (int)$c['expira'] : null);
        $tardio = in_array($c['estado'], ['expirado', 'cancelado'], true) || ($vence !== null && $vence < time());
        $repo->crearPago((int)$c['cobro_id'], $tx, $centavos); // queda registrado completo aunque sobre dinero
        if ($centavos > $saldo) error_log("pey: ANOMALIA pago $tx de $centavos supera el saldo $saldo del cobro {$c['cobro_id']}; excedente " . ($centavos - $saldo) . ' sin abonar');
        if ($saldo > 0) $repo->abonar($d, min($centavos, $saldo)); // el saldo nunca queda negativo
        $repo->marcarPagado((int)$c['cobro_id'], $tardio);
    });
    return true;
}

// Cobro real: QR CoDi (obligatorio, vence en 10 min) y link de pago (si falla, se sigue solo con el QR).
// Las llamadas a pey (hasta 20 s cada una) van FUERA de toda transaccion: SQLite bloquea todas las escrituras
// mientras una transaccion esta abierta, y en MySQL/PostgreSQL se retendrian los candados de deuda y cobro.
//   1. Reserva corta: el cobro pasa a 'pendiente' SIN referencia y aparta el saldo 10 min. Si el proceso muere
//      a medio camino, la reserva vence sola y liberarCobrosExpirados() devuelve el saldo.
//   2. pey crea el QR (Idempotency-Key: un reintento devuelve el mismo QR). Si falla, se deshace la reserva.
//   3. Transaccion corta: se guarda la referencia y el vencimiento real del QR.
//   4. Link de pago (opcional) y otra transaccion corta para guardarlo.
const SEGUNDOS_QR = 600;
const SEGUNDOS_LINK = 86400;
function cobrarConPey(Repositorio $repo, Pey $pey, int $id): array {
    $d = (int)cobro($repo, $id)['deuda_id'];
    $c = $repo->transaccion(function () use ($repo, $id, $d) {
        $repo->saldo($d, true) ?? throw new ErrorNegocio('Deuda no encontrada'); // bloquea deuda y luego cobro
        liberarCobrosExpirados($repo, $d);
        $c = cobro($repo, $id, true);
        if (cobroVigente($c)) return null; // doble clic o reintento: ya tiene QR vivo, no se llama a pey
        if ($c['estado'] === 'pendiente') throw new ErrorNegocio('El cobro se está generando, espera unos segundos');
        if ($c['estado'] === 'expirado') throw new ErrorNegocio('Este cobro expiró. Prepara uno nuevo');
        if ($c['estado'] !== 'preparado') throw new ErrorNegocio('El cobro no esta en el estado correcto');
        if ((int)$c['monto_centavos'] > disponible($repo, $d)) throw new ErrorNegocio('El monto supera el saldo disponible');
        if (!$repo->cambiarEstado($id, 'preparado', 'pendiente')) throw new ErrorNegocio('El cobro no esta en el estado correcto');
        $repo->expirar($id, time() + SEGUNDOS_QR); // reserva: aparta el saldo y se libera sola si nada mas pasa
        return $c;
    });
    if ($c === null) return cobro($repo, $id);
    $m = (int)$c['monto_centavos'];
    $llave = $c['idempotency_key'] ?: null; // cobros anteriores a la migracion no tienen

    try {
        $qr = $pey->crearQr($m, $c['concepto'], $id, SEGUNDOS_QR, $llave);
    } catch (Throwable $e) {
        // Sin QR no hay nada que pagar: el cobro vuelve a 'preparado' y el saldo se libera
        $repo->transaccion(function () use ($repo, $id, $d) {
            $repo->saldo($d, true);
            $c = cobro($repo, $id, true);
            if ($c['estado'] === 'pendiente' && empty($c['referencia']) && $repo->cambiarEstado($id, 'pendiente', 'preparado')) $repo->expirar($id, null);
        });
        throw $e;
    }

    $qrVence = $repo->transaccion(function () use ($repo, $id, $d, $qr) {
        $repo->saldo($d, true);
        $c = cobro($repo, $id, true);
        // qr_imagen guarda 'qr:' + el texto del QR (se dibuja en el navegador) o, en cobros viejos, la imagen base64.
        // La referencia se guarda aunque lo hayan cancelado mientras pey respondia: si el cliente paga, el webhook lo encuentra.
        $repo->guardarQr($id, $qr['id'], isset($qr['qrString']) ? 'qr:' . $qr['qrString'] : ($qr['qrImage'] ?? null));
        if ($c['estado'] !== 'pendiente') return null;
        $vence = time() + SEGUNDOS_QR;
        $repo->expirar($id, $vence);
        return $vence;
    });
    if ($qrVence === null) return cobro($repo, $id); // cancelado mientras se generaba: no se crea link

    try {
        $l = $pey->crearLink($m, $id, $llave);
        $repo->transaccion(function () use ($repo, $id, $d, $l, $qrVence) {
            $repo->saldo($d, true);
            $c = cobro($repo, $id, true);
            $repo->guardarLink($id, $l['id'], $l['url']);
            // expira = vencimiento del link, calculado desde el del QR para que qrVence() lo recupere exacto
            if ($c['estado'] === 'pendiente') $repo->expirar($id, $qrVence - SEGUNDOS_QR + SEGUNDOS_LINK);
        });
    } catch (Throwable $e) {
        error_log('pey link: ' . $e->getMessage());
    }
    return cobro($repo, $id);
}

// Vencimiento del QR. Con link, expira guarda el del link (24 h) y el del QR se deduce de el.
function qrVence(array $c): ?int {
    if ($c['expira'] === null || $c['expira'] === '') return null;
    $exp = (int)$c['expira'];
    return (!empty($c['link_url']) && !empty($c['link_id'])) ? $exp - SEGUNDOS_LINK + SEGUNDOS_QR : $exp;
}

// Estado que ve la persona. En la base un cobro sigue "pendiente" aunque venza.
// Con QR y link a la vez, el QR dura 10 min y el link 24 h (expira guarda el vencimiento del link).
// Devuelve [etiqueta, clase css, qr vigente, link vigente].
function estadoVisible(array $c, ?int $ahora = null): array {
    $ahora ??= time();
    if ($c['estado'] === 'expirado') return ['vencido', 'vencido', false, false];
    if ($c['estado'] !== 'pendiente' || empty($c['expira'])) return [$c['estado'], $c['estado'], true, !empty($c['link_url'])];
    $exp = (int)$c['expira'];
    $link = !empty($c['link_url']);
    $qrVivo = $ahora <= qrVence($c);
    $linkVivo = $link && $ahora <= $exp;
    if ($qrVivo) return ['pendiente', 'pendiente', true, $linkVivo];
    if ($linkVivo) return ['QR vencido, link activo', 'pendiente', false, true];
    return ['vencido', 'vencido', false, false];
}

// Cancelar libera el saldo apartado. Si el cliente aun paga el QR o link, el pago se abona igual.
function cancelarCobro(Repositorio $repo, int $id): void {
    $c = cobro($repo, $id);
    if (!in_array($c['estado'], ['preparado', 'pendiente'], true) || !$repo->cambiarEstado($id, $c['estado'], 'cancelado')) throw new ErrorNegocio('Este cobro ya no se puede cancelar');
    $repo->expirar($id, null);
}

function borrarDeuda(Repositorio $repo, int $id): void {
    $repo->transaccion(function () use ($repo, $id) {
        if ($repo->saldo($id, true) === null) throw new ErrorNegocio('Deuda no encontrada');
        $repo->borrarDeuda($id);
    });
}

// Consulta de solo lectura: no prepara ni confirma nada.
function buscarDeudas(Repositorio $repo, array $a): array {
    $cliente = isset($a['cliente']) && is_string($a['cliente']) ? trim($a['cliente']) : '';
    if (strlen($cliente) > 100) throw new ErrorNegocio('Falta o es muy largo: cliente');
    $estado = $a['estado'] ?? 'con_saldo';
    if (!in_array($estado, ['con_saldo', 'liquidadas', 'todas'], true)) throw new ErrorNegocio('estado debe ser con_saldo, liquidadas o todas');
    $min = $a['monto_minimo_centavos'] ?? 0;
    if (!is_int($min) || $min < 0 || $min > 100000000) throw new ErrorNegocio('monto_minimo_centavos debe ser un entero de 0 en adelante');
    $deudas = array_map(function (array $d): array {
        $saldo = (int)$d['saldo_centavos'];
        $apartado = min((int)$d['apartado_centavos'], max($saldo, 0));
        return [
            'deuda_id' => (int)$d['deuda_id'], 'cliente' => $d['cliente'], 'concepto' => $d['concepto'],
            'monto_original_centavos' => (int)$d['monto_centavos'], 'saldo_centavos' => $saldo,
            'apartado_centavos' => $apartado, 'disponible_centavos' => max($saldo - $apartado, 0),
            'liquidada' => $saldo <= 0, 'creada' => $d['creada'],
        ];
    }, $repo->filtrarDeudas($cliente, $estado, $min, time()));
    return ['filtro' => ['cliente' => $cliente, 'estado' => $estado, 'monto_minimo_centavos' => $min], 'total' => count($deudas), 'deudas' => $deudas];
}

function resumenCobranza(Repositorio $repo): array {
    $cero = ['cobros' => 0, 'total_centavos' => 0];
    $tot = ['pagado' => $cero, 'pendiente' => $cero, 'preparado' => $cero, 'por_cobrar' => $cero];
    foreach ($repo->totalesCobros(time()) as $f) $tot[$f['estado']] = ['cobros' => (int)$f['cobros'], 'total_centavos' => (int)$f['total_centavos']];
    $recientes = array_map(fn(array $c): array => [
        'cobro_id' => (int)$c['cobro_id'], 'cliente' => $c['cliente'], 'concepto' => $c['concepto'],
        'monto_centavos' => (int)$c['monto_centavos'], 'estado' => $c['estado'], 'estado_visible' => estadoVisible($c)[0],
    ], $repo->cobrosRecientes());
    return [
        'cobrado' => $tot['pagado'], 'apartado_vigente' => $tot['pendiente'], 'preparado_sin_confirmar' => $tot['preparado'],
        'por_cobrar' => ['deudas' => $tot['por_cobrar']['cobros'], 'saldo_centavos' => $tot['por_cobrar']['total_centavos']],
        'recientes' => $recientes,
    ];
}

function ejecutar(Repositorio $repo, bool $simulado, string $nombre, array $a, ?Pey $pey = null): array {
    if ($nombre !== 'registrar_deuda') liberarCobrosExpirados($repo); // consultas y cobros siempre ven saldos al dia
    switch ($nombre) {
        case 'registrar_deuda':
            $m = entero($a, 'monto_centavos');
            $id = $repo->crearDeuda(texto($a, 'cliente', 100), texto($a, 'concepto', 200), $m);
            return ['deuda_id' => $id, 'saldo_centavos' => $m];

        case 'consultar_deuda':
            return ['deudas' => $repo->buscarDeudas(texto($a, 'cliente', 100))];

        case 'preparar_cobro':
            $d = entero($a, 'deuda_id');
            $m = entero($a, 'monto_centavos');
            if ($m > disponible($repo, $d)) throw new ErrorNegocio('El monto supera el saldo disponible');
            return cobro($repo, $repo->crearCobro($d, $m, uuid4())) + ['siguiente' => 'Pide confirmacion al usuario'];

        case 'confirmar_cobro':
        case 'simular_pago':
            if (!$simulado) {
                // $pey solo llega desde la pantalla: el asistente no puede cobrar dinero real
                if ($nombre !== 'confirmar_cobro' || !$pey) throw new ErrorNegocio('Confirma el cobro en la pantalla de PagitOS');
                return cobrarConPey($repo, $pey, entero($a, 'cobro_id'));
            }
            $id = entero($a, 'cobro_id');
            $d = (int)cobro($repo, $id)['deuda_id'];
            $repo->transaccion(function () use ($repo, $nombre, $id, $d) {
                $libre = disponible($repo, $d, true); // bloquea la deuda y luego el cobro
                $c = cobro($repo, $id, true);
                $m = (int)$c['monto_centavos'];
                if ($nombre === 'confirmar_cobro') {
                    if (cobroVigente($c)) return; // doble clic: ya estaba confirmado
                    if ($m > $libre) throw new ErrorNegocio('El monto supera el saldo disponible');
                    $listo = $repo->cambiarEstado($id, 'preparado', 'pendiente', "SIM-$id");
                } else {
                    $listo = $repo->cambiarEstado($id, 'pendiente', 'pagado');
                    if ($listo) {
                        $repo->abonar($d, $m);
                        $repo->crearPago($id, "SIM-PAGO-$id", $m); // para que el comprobante tenga fecha y folio
                    }
                }
                if (!$listo) throw new ErrorNegocio('El cobro no esta en el estado correcto');
            });
            return cobro($repo, $id) + ['simulado' => true];

        case 'consultar_cobro':
            return cobro($repo, entero($a, 'cobro_id'));

        case 'buscar_deudas':
            return buscarDeudas($repo, $a);

        case 'resumen_cobranza':
            return resumenCobranza($repo);
    }
    throw new ErrorNegocio('Herramienta desconocida');
}
