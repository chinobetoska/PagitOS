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

// Telefono de WhatsApp: 10 digitos en Mexico (se guarda asi) o internacional con lada (11 a 15 digitos). Vacio = sin telefono.
function telefonoValido(?string $t): ?string {
    $d = preg_replace('/\D+/', '', (string)$t) ?? '';
    if ($d === '') return null;
    if (strlen($d) === 12 && str_starts_with($d, '52')) $d = substr($d, 2);
    if (strlen($d) === 13 && str_starts_with($d, '521')) $d = substr($d, 3);
    if (strlen($d) < 10 || strlen($d) > 15) throw new ErrorNegocio('El teléfono debe tener 10 dígitos (o lada internacional)');
    return $d;
}
// Fecha limite AAAA-MM-DD. Vacio = sin fecha.
function fechaValida(?string $f): ?string {
    $f = trim((string)$f);
    if ($f === '') return null;
    $d = DateTime::createFromFormat('!Y-m-d', $f);
    if (!$d || $d->format('Y-m-d') !== $f || $f < '2020-01-01' || $f > '2100-12-31') throw new ErrorNegocio('La fecha límite no es válida');
    return $f;
}
// Extras opcionales de una deuda (telefono y fecha limite) desde un arreglo de entrada
function extrasDe(array $a): array {
    $t = $a['telefono'] ?? null; $v = $a['vence'] ?? null;
    if ($t !== null && !is_string($t)) throw new ErrorNegocio('telefono debe ser texto');
    if ($v !== null && !is_string($v)) throw new ErrorNegocio('vence debe ser texto AAAA-MM-DD');
    return ['telefono' => telefonoValido($t), 'vence' => fechaValida($v)];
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
        $t('registrar_deuda', 'Registra una deuda. El monto va en centavos (80 pesos = 8000). Telefono y fecha limite son opcionales.', ['cliente' => $s, 'concepto' => $s, 'monto_centavos' => $i,
            'telefono' => $s + ['description' => 'Opcional. WhatsApp del cliente, 10 digitos'], 'vence' => $s + ['description' => 'Opcional. Fecha limite de pago AAAA-MM-DD']], ['cliente', 'concepto', 'monto_centavos']),
        $t('consultar_deuda', 'Busca deudas pendientes por nombre del cliente.', ['cliente' => $s]),
        $t('preparar_cobro', 'Prepara un cobro SIN enviarlo. Muestra cliente y monto al usuario y pide confirmacion.', ['deuda_id' => $i, 'monto_centavos' => $i]),
        $t('confirmar_cobro', $simulado ? 'Genera el cobro. Usar solo despues de que el usuario confirme explicitamente.' : 'No genera cobros reales: el usuario confirma en la pantalla.', ['cobro_id' => $i]),
        $t('consultar_cobro', 'Consulta estado del cobro y saldo de la deuda.', ['cobro_id' => $i]),
        $t('buscar_deudas', 'SOLO LECTURA. Lista deudas filtrando por cliente (parcial, sin importar mayusculas), estado y monto minimo en centavos. Devuelve monto original, saldo, apartado en cobros vigentes y saldo libre para cobrar. El minimo se compara con el saldo (en "liquidadas", con el monto original).', [
            'cliente' => $s + ['description' => 'Parte del nombre; vacio = todos'],
            'estado' => ['type' => 'string', 'enum' => ['con_saldo', 'liquidadas', 'todas'], 'default' => 'con_saldo'],
            'monto_minimo_centavos' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
        ], []),
        $t('resumen_del_dia', 'SOLO LECTURA. Como va el negocio hoy: cuanto se cobro hoy (cada pago con cliente, monto, forma y hora), cuanto deben en total, quien debe mas y cuantos cobros esperan pago. Incluye un texto "resumen" listo para contestar.', [], []),
        $t('historial_cliente', 'SOLO LECTURA. Historial de un cliente: cuanto debe, cuanto ha pagado, sus deudas y cada pago con forma y fecha. Acepta parte del nombre; si coincide con varios clientes devuelve la lista para preguntar cual.', ['cliente' => $s]),
        $t('cobros_pendientes', 'SOLO LECTURA. Lista los cobros abiertos: preparados sin confirmar y pendientes con QR o link vigente.', [], []),
        $t('cancelar_cobro', $simulado ? 'Cancela un cobro preparado o pendiente y libera el saldo apartado. Usar solo despues de que el usuario lo pida o confirme.' : 'No cancela directamente: devuelve el enlace para que el usuario confirme la cancelacion en la pantalla de PagitOS.', ['cobro_id' => $i]),
        $t('texto_recordatorio', 'SOLO LECTURA. Prepara el mensaje de WhatsApp para recordarle a un cliente su saldo. Devuelve el texto y un enlace de WhatsApp (directo al chat si hay telefono). No envia nada: el usuario lo manda.', ['cliente' => $s]),
        $t('registrar_pago_efectivo', 'Registra un pago que el cliente hizo EN EFECTIVO (en mano, no por CoDi): lo descuenta de la deuda y genera comprobante. Usar solo cuando el usuario diga que ya recibio el dinero; confirma con el cliente, la deuda y el monto antes. No mueve dinero.', ['deuda_id' => $i, 'monto_centavos' => $i]),
        $t('editar_deuda', 'Corrige una deuda: cliente, concepto, monto, telefono o fecha limite. Solo manda los campos que cambian. El saldo se ajusta solo; el monto no puede quedar por debajo de lo ya pagado mas lo apartado en un cobro vigente. Confirma el cambio con el usuario antes.', [
            'deuda_id' => $i, 'cliente' => $s, 'concepto' => $s, 'monto_centavos' => $i,
            'telefono' => $s + ['description' => '10 digitos; vacio = quitarlo'], 'vence' => $s + ['description' => 'AAAA-MM-DD; vacio = quitarla'],
        ], ['deuda_id']),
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

// AUDITORIA. Lista blanca: solo estas llaves y solo escalares llegan a la bitacora.
// Nunca se guardan cuerpos crudos, cabeceras, firmas, secretos, api keys, qrString ni link_url.
const LLAVES_AUDITORIA = ['transaccion_id', 'referencia', 'link_id', 'canal', 'tipo_evento', 'motivo', 'http',
    'tardio', 'saldo_antes', 'monto_antes', 'cliente_antes', 'concepto_antes', 'abonado', 'excedente', 'vence', 'simulado', 'verificado', 'error'];
function sanearDetalle(array $meta): ?string {
    $limpio = [];
    foreach (LLAVES_AUDITORIA as $k) {
        $v = $meta[$k] ?? null;
        if (is_string($v)) { // sin mbstring: corta en 100 caracteres sin partir UTF-8
            $v = preg_replace('/[\x00-\x1F\x7F]/', ' ', $v) ?? '';
            $limpio[$k] = preg_match('/^.{0,100}/us', $v, $m) ? $m[0] : substr($v, 0, 100);
        }
        elseif (is_int($v) || is_bool($v)) $limpio[$k] = $v;
    }
    return $limpio ? json_encode($limpio, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : null;
}
// Llamar dentro de la transaccion del cambio: si el registro falla, el cambio se revierte con el.
function auditar(Repositorio $repo, string $evento, ?int $cobro, ?int $deuda, ?string $de = null, ?string $a = null, ?int $centavos = null, array $meta = []): void {
    $repo->registrarEvento($cobro, $deuda, $evento, $de, $a, $centavos, sanearDetalle($meta), time());
}
// Mensaje seguro de un error: los de negocio son para la persona; de los demas solo la clase.
function errorSeguro(Throwable $e): string { return $e instanceof ErrorNegocio ? $e->getMessage() : get_class($e); }

// Cobros pendientes cuyo QR y link ya vencieron pasan a 'expirado' y su saldo vuelve a estar disponible.
// Cada cobro se expira en su propia transaccion corta (deuda y luego cobro), con su evento en la bitacora.
function liberarCobrosExpirados(Repositorio $repo, ?int $deudaId = null): int {
    $ahora = time();
    $n = 0;
    foreach ($repo->vencidos($ahora, $deudaId) as $v) { // lectura sin candados: sin vencidos no se abre transaccion
        $id = (int)$v['cobro_id'];
        $d = (int)$v['deuda_id'];
        $n += (int)$repo->transaccion(function () use ($repo, $id, $d, $ahora) {
            $repo->saldo($d, true);
            if (!$repo->expirarVencido($id, $ahora)) return false; // otro proceso ya lo cambio
            $c = cobro($repo, $id);
            auditar($repo, 'cobro_expirado', $id, $d, 'pendiente', 'expirado', (int)$c['monto_centavos'], ['vence' => (int)$c['expira']]);
            return true;
        });
    }
    return $n;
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
        $id = (int)$c['cobro_id'];
        $canal = $c['referencia'] === $referencia ? 'qr' : 'link';
        if ($repo->pagoRegistrado($tx)) { // webhook repetido: no abona, solo deja constancia
            auditar($repo, 'webhook_duplicado', $id, $d, null, null, $centavos, ['transaccion_id' => $tx, 'canal' => $canal]);
            return;
        }
        // Tarde: el cobro ya se habia dado por vencido o cancelado, o se pago despues de que vencio el canal usado.
        // Un pago por QR se compara con los 10 min del QR aunque el link de 24 h siga vivo. El dinero llego: se abona igual.
        $vence = $canal === 'qr' ? qrVence($c) : ($c['expira'] !== null ? (int)$c['expira'] : null);
        $tardio = in_array($c['estado'], ['expirado', 'cancelado'], true) || ($vence !== null && $vence < time());
        $repo->crearPago($id, $tx, $centavos); // queda registrado completo aunque sobre dinero
        if ($centavos > $saldo) error_log("pey: ANOMALIA pago $tx de $centavos supera el saldo $saldo del cobro $id; excedente " . ($centavos - $saldo) . ' sin abonar');
        $abonado = $saldo > 0 ? min($centavos, $saldo) : 0;
        if ($abonado > 0) $repo->abonar($d, $abonado); // el saldo nunca queda negativo
        $repo->marcarPagado($id, $tardio);
        auditar($repo, $tardio ? 'pago_tardio' : 'pago_recibido', $id, $d, $c['estado'], 'pagado', $centavos, [
            'transaccion_id' => $tx, 'canal' => $canal, 'tardio' => $tardio, 'saldo_antes' => $saldo,
            'abonado' => $abonado, 'excedente' => max($centavos - $saldo, 0),
        ]);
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
        $repo->expirar($id, $vence = time() + SEGUNDOS_QR); // reserva: aparta el saldo y se libera sola si nada mas pasa
        auditar($repo, 'reserva_creada', $id, $d, 'preparado', 'pendiente', (int)$c['monto_centavos'], ['vence' => $vence]);
        return $c;
    });
    if ($c === null) return cobro($repo, $id);
    $m = (int)$c['monto_centavos'];
    $llave = $c['idempotency_key'] ?: null; // cobros anteriores a la migracion no tienen

    try {
        $qr = $pey->crearQr($m, $c['concepto'], $id, SEGUNDOS_QR, $llave);
    } catch (Throwable $e) {
        // Sin QR no hay nada que pagar: el cobro vuelve a 'preparado' y el saldo se libera
        $repo->transaccion(function () use ($repo, $id, $d, $e) {
            $repo->saldo($d, true);
            $c = cobro($repo, $id, true);
            $revertido = $c['estado'] === 'pendiente' && empty($c['referencia']) && $repo->cambiarEstado($id, 'pendiente', 'preparado');
            if ($revertido) $repo->expirar($id, null);
            auditar($repo, 'qr_fallido', $id, $d, $c['estado'], $revertido ? 'preparado' : $c['estado'], (int)$c['monto_centavos'], ['error' => errorSeguro($e)]);
        });
        throw $e;
    }

    $qrVence = $repo->transaccion(function () use ($repo, $id, $d, $qr) {
        $repo->saldo($d, true);
        $c = cobro($repo, $id, true);
        // qr_imagen guarda 'qr:' + el texto del QR (se dibuja en el navegador) o, en cobros viejos, la imagen base64.
        // La referencia se guarda aunque lo hayan cancelado mientras pey respondia: si el cliente paga, el webhook lo encuentra.
        $repo->guardarQr($id, $qr['id'], isset($qr['qrString']) ? 'qr:' . $qr['qrString'] : ($qr['qrImage'] ?? null));
        if ($c['estado'] !== 'pendiente') {
            auditar($repo, 'qr_creado', $id, $d, $c['estado'], $c['estado'], (int)$c['monto_centavos'], ['referencia' => (string)$qr['id'], 'motivo' => 'cobro ya no pendiente']);
            return null;
        }
        $vence = time() + SEGUNDOS_QR;
        $repo->expirar($id, $vence);
        auditar($repo, 'qr_creado', $id, $d, 'pendiente', 'pendiente', (int)$c['monto_centavos'], ['referencia' => (string)$qr['id'], 'vence' => $vence]);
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
            $vence = $c['estado'] === 'pendiente' ? $qrVence - SEGUNDOS_QR + SEGUNDOS_LINK : null;
            if ($vence !== null) $repo->expirar($id, $vence);
            auditar($repo, 'link_creado', $id, $d, $c['estado'], $c['estado'], (int)$c['monto_centavos'], ['link_id' => (string)$l['id'], 'vence' => $vence]);
        });
    } catch (Throwable $e) {
        error_log('pey link: ' . $e->getMessage());
        try { auditar($repo, 'link_fallido', $id, $d, null, null, $m, ['error' => errorSeguro($e)]); }
        catch (Throwable $x) { error_log('bitacora: ' . $x->getMessage()); } // el QR ya es valido: el cobro sigue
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
    $d = (int)cobro($repo, $id)['deuda_id'];
    $repo->transaccion(function () use ($repo, $id, $d) {
        $repo->saldo($d, true); // bloquea deuda y luego cobro
        $c = cobro($repo, $id, true);
        if (!in_array($c['estado'], ['preparado', 'pendiente'], true) || !$repo->cambiarEstado($id, $c['estado'], 'cancelado')) throw new ErrorNegocio('Este cobro ya no se puede cancelar');
        $repo->expirar($id, null);
        auditar($repo, 'cobro_cancelado', $id, $d, $c['estado'], 'cancelado', (int)$c['monto_centavos'], ['referencia' => (string)($c['referencia'] ?? '')]);
    });
}

function borrarDeuda(Repositorio $repo, int $id): void {
    $repo->transaccion(function () use ($repo, $id) {
        $saldo = $repo->saldo($id, true) ?? throw new ErrorNegocio('Deuda no encontrada');
        $repo->borrarDeuda($id);
        auditar($repo, 'deuda_borrada', null, $id, null, null, $saldo, ['saldo_antes' => $saldo]);
    });
}

// Pago en efectivo: el cliente pago en mano. Queda como un cobro pagado con su pago, asi tiene folio y comprobante.
// Solo abona lo que no esta apartado en un cobro vigente (QR o link): asi el cliente no puede pagar dos veces lo mismo.
const PREFIJO_EFECTIVO = 'EFE-';
function pagoEfectivo(Repositorio $repo, int $deuda, int $centavos): int {
    if ($centavos < 1) throw new ErrorNegocio('Escribe un monto mayor a cero');
    liberarCobrosExpirados($repo, $deuda);
    return $repo->transaccion(function () use ($repo, $deuda, $centavos) {
        $libre = disponible($repo, $deuda, true);
        if ($centavos > $libre) throw new ErrorNegocio($libre > 0
            ? 'El monto supera el saldo libre de $' . number_format($libre / 100, 2) . '. Si hay un QR o link vigente, cancélalo primero.'
            : 'No hay saldo libre: todo está apartado en un cobro vigente. Cancélalo primero.');
        $id = $repo->crearCobro($deuda, $centavos, uuid4());
        $tx = PREFIJO_EFECTIVO . bin2hex(random_bytes(16)); // 36 caracteres: cabe en transaccion_id (40)
        if (!$repo->cambiarEstado($id, 'preparado', 'pagado', $tx)) throw new ErrorNegocio('No se pudo registrar el pago, intenta de nuevo');
        $repo->crearPago($id, $tx, $centavos);
        $repo->abonar($deuda, $centavos);
        auditar($repo, 'pago_efectivo', $id, $deuda, 'preparado', 'pagado', $centavos, ['transaccion_id' => $tx, 'canal' => 'efectivo', 'saldo_antes' => $libre]);
        return $id;
    });
}
// Anular un pago en efectivo capturado por error: el cobro queda cancelado, su pago se borra y el saldo regresa.
// Solo pagos en efectivo: un pago CoDi es dinero real que ya llego y se devuelve en pey, no aqui.
// Solo desde la pantalla (no desde Claude): quita un pago, lo decide la persona.
function esEfectivo(array $c): bool { return str_starts_with((string)($c['referencia'] ?? ''), PREFIJO_EFECTIVO); }
function anularEfectivo(Repositorio $repo, int $id): int {
    $d = (int)cobro($repo, $id)['deuda_id'];
    return $repo->transaccion(function () use ($repo, $id, $d) {
        $antes = $repo->saldo($d, true) ?? throw new ErrorNegocio('Deuda no encontrada'); // bloquea deuda y luego cobro
        $c = cobro($repo, $id, true);
        if (!esEfectivo($c)) throw new ErrorNegocio('Solo se puede anular un pago en efectivo');
        if ($c['estado'] !== 'pagado' || !$repo->cambiarEstado($id, 'pagado', 'cancelado')) throw new ErrorNegocio('Este pago ya fue anulado');
        $repo->borrarPagos($id);
        $repo->abonar($d, -(int)$c['monto_centavos']);
        auditar($repo, 'pago_efectivo_anulado', $id, $d, 'pagado', 'cancelado', (int)$c['monto_centavos'], ['transaccion_id' => (string)$c['referencia'], 'saldo_antes' => $antes]);
        return $d;
    });
}
// Editar una deuda: cliente, concepto y monto. El saldo se mueve lo mismo que el monto.
// El monto nuevo no puede quedar por debajo de lo ya pagado ni de lo apartado en un QR o link vigente.
// $extras: ['telefono' => ?, 'vence' => ?] ya validados con extrasDe(); null = no se tocan.
function editarDeuda(Repositorio $repo, int $id, string $cliente, string $concepto, int $monto, ?array $extras = null): bool {
    $cliente = trim($cliente); $concepto = trim($concepto);
    if ($cliente === '' || strlen($cliente) > 100) throw new ErrorNegocio('Escribe el nombre del cliente (máximo 100 caracteres)');
    if ($concepto === '' || strlen($concepto) > 200) throw new ErrorNegocio('Escribe el concepto (máximo 200 caracteres)');
    if ($monto < 1 || $monto > 100000000) throw new ErrorNegocio('Escribe un monto mayor a cero');
    liberarCobrosExpirados($repo, $id);
    if ($extras !== null && !$repo->extras()) $extras = null;
    return $repo->transaccion(function () use ($repo, $id, $cliente, $concepto, $monto, $extras) {
        $saldo = $repo->saldo($id, true) ?? throw new ErrorNegocio('Deuda no encontrada');
        $d = $repo->resumenDeuda($id) ?? throw new ErrorNegocio('Deuda no encontrada');
        $antes = (int)$d['monto_centavos'];
        $vAntes = isset($d['vence']) && $d['vence'] !== null ? substr((string)$d['vence'], 0, 10) : null;
        $extrasIguales = $extras === null || ($extras['telefono'] === ($d['telefono'] ?? null) && $extras['vence'] === $vAntes);
        if ($d['cliente'] === $cliente && $d['concepto'] === $concepto && $antes === $monto && $extrasIguales) return false;
        $pagado = $antes - $saldo;
        $apartado = $repo->pendiente($id);
        $nuevoSaldo = $saldo + ($monto - $antes);
        if ($monto < $pagado + $apartado) throw new ErrorNegocio($apartado > 0
            ? 'El monto no puede ser menor a $' . number_format(($pagado + $apartado) / 100, 2) . ' (ya pagado más lo apartado en un cobro vigente).'
            : 'El monto no puede ser menor a lo que ya te pagaron: $' . number_format($pagado / 100, 2) . '.');
        $repo->editarDeuda($id, $cliente, $concepto, $monto, $nuevoSaldo);
        if (!$extrasIguales) $repo->guardarExtras($id, $extras['telefono'], $extras['vence']);
        auditar($repo, 'deuda_editada', null, $id, null, null, $monto, ['monto_antes' => $antes, 'saldo_antes' => $saldo,
            'cliente_antes' => $d['cliente'] !== $cliente ? $d['cliente'] : null, 'concepto_antes' => $d['concepto'] !== $concepto ? $d['concepto'] : null]);
        return true;
    });
}
// Forma de pago a partir del id de transaccion guardado: efectivo, simulado (pruebas) o pey (CoDi o link)
function formaDePago(?string $tx): string {
    $tx = (string)$tx;
    if (str_starts_with($tx, PREFIJO_EFECTIVO)) return 'efectivo';
    if (str_starts_with($tx, 'SIM-')) return 'simulado';
    return $tx === '' ? '' : 'pey';
}
const FORMAS_DE_PAGO = ['efectivo' => 'Efectivo', 'simulado' => 'Simulado (prueba)', 'pey' => 'CoDi / transferencia (pey)', '' => ''];

// Consulta de solo lectura: no prepara ni confirma nada.
// $limite: 50 para el asistente (respuesta corta); las pantallas y reportes piden mas (TODAS_LAS_DEUDAS).
const TODAS_LAS_DEUDAS = 10000;
function buscarDeudas(Repositorio $repo, array $a, int $limite = 50): array {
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
            'telefono' => $d['telefono'] ?? null, 'vence' => isset($d['vence']) && $d['vence'] !== null ? substr((string)$d['vence'], 0, 10) : null,
        ];
    }, $repo->filtrarDeudas($cliente, $estado, $min, time(), $limite));
    return ['filtro' => ['cliente' => $cliente, 'estado' => $estado, 'monto_minimo_centavos' => $min], 'total' => count($deudas), 'deudas' => $deudas];
}

// Filtros de la pantalla de cobranza (clave => etiqueta). 'activas' = todo lo que aun tiene saldo.
const FILTROS_COBRANZA = ['activas' => 'Por cobrar', 'pendiente' => 'Pendiente', 'parcial' => 'Parcial',
    'reserva' => 'Con reserva', 'liquidada' => 'Liquidada', 'todas' => 'Todas'];
// Tipo de una deuda tal como la devuelve buscarDeudas(). Prioridad: liquidada > reserva > parcial > pendiente.
// 'reserva' = hay saldo apartado en un cobro vigente (pendiente y sin vencer: misma regla que disponible()).
function tipoDeuda(array $d): string {
    if ($d['saldo_centavos'] <= 0) return 'liquidada';
    if ($d['apartado_centavos'] > 0) return 'reserva';
    return $d['saldo_centavos'] < $d['monto_original_centavos'] ? 'parcial' : 'pendiente';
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
            $cliente = texto($a, 'cliente', 100);
            $concepto = texto($a, 'concepto', 200);
            $ex = extrasDe($a);
            $id = $repo->transaccion(function () use ($repo, $cliente, $concepto, $m, $ex) {
                $id = $repo->crearDeuda($cliente, $concepto, $m);
                if ($ex['telefono'] !== null || $ex['vence'] !== null) $repo->guardarExtras($id, $ex['telefono'], $ex['vence']);
                auditar($repo, 'deuda_registrada', null, $id, null, null, $m);
                return $id;
            });
            return ['deuda_id' => $id, 'saldo_centavos' => $m];

        case 'consultar_deuda':
            return ['deudas' => $repo->buscarDeudas(texto($a, 'cliente', 100))];

        case 'preparar_cobro':
            $d = entero($a, 'deuda_id');
            $m = entero($a, 'monto_centavos');
            $id = $repo->transaccion(function () use ($repo, $d, $m) {
                if ($m > disponible($repo, $d, true)) throw new ErrorNegocio('El monto supera el saldo disponible');
                $id = $repo->crearCobro($d, $m, uuid4());
                auditar($repo, 'cobro_preparado', $id, $d, null, 'preparado', $m);
                return $id;
            });
            return cobro($repo, $id) + ['siguiente' => 'Pide confirmacion al usuario'];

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
                    if ($listo) {
                        // Misma vigencia que un QR real (10 min): hay cuenta regresiva y la reserva se libera sola al vencer
                        $repo->expirar($id, $vence = time() + SEGUNDOS_QR);
                        auditar($repo, 'cobro_confirmado', $id, $d, 'preparado', 'pendiente', $m, ['referencia' => "SIM-$id", 'simulado' => true, 'vence' => $vence]);
                    }
                } else {
                    $listo = $repo->cambiarEstado($id, 'pendiente', 'pagado');
                    if ($listo) {
                        $repo->abonar($d, $m);
                        $repo->crearPago($id, "SIM-PAGO-$id", $m); // para que el comprobante tenga fecha y folio
                        auditar($repo, 'pago_simulado', $id, $d, 'pendiente', 'pagado', $m, ['transaccion_id' => "SIM-PAGO-$id", 'simulado' => true]);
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

        case 'resumen_del_dia':
            return resumenDelDia($repo);

        case 'historial_cliente':
            return historialClienteAsistente($repo, texto($a, 'cliente', 100));

        case 'texto_recordatorio':
            return textoRecordatorio($repo, texto($a, 'cliente', 100), '');

        case 'registrar_pago_efectivo':
            $id = pagoEfectivo($repo, entero($a, 'deuda_id'), entero($a, 'monto_centavos'));
            $c = cobro($repo, $id);
            return ['cobro_id' => $id, 'cliente' => $c['cliente'], 'concepto' => $c['concepto'], 'pagado_centavos' => (int)$c['monto_centavos'],
                'saldo_centavos' => (int)$c['saldo_centavos'], 'forma' => 'efectivo', 'siguiente' => 'Confirma al usuario el pago y el saldo que queda. Puede mandar recibo_url al cliente.'];

        case 'editar_deuda':
            $id = entero($a, 'deuda_id');
            $d = $repo->resumenDeuda($id) ?? throw new ErrorNegocio('Deuda no encontrada');
            $cad = fn(string $k, int $max): string => array_key_exists($k, $a) ? texto($a, $k, $max) : (string)$d[$k];
            $extras = null;
            if (array_key_exists('telefono', $a) || array_key_exists('vence', $a)) {
                if (!$repo->extras()) throw new ErrorNegocio('Telefono y fecha limite no estan activos: falta importar el archivo SQL de clientes');
                $extras = extrasDe([
                    'telefono' => array_key_exists('telefono', $a) ? $a['telefono'] : ($d['telefono'] ?? null),
                    'vence' => array_key_exists('vence', $a) ? $a['vence'] : (isset($d['vence']) ? substr((string)$d['vence'], 0, 10) : null),
                ]);
            }
            $cambio = editarDeuda($repo, $id, $cad('cliente', 100), $cad('concepto', 200), array_key_exists('monto_centavos', $a) ? entero($a, 'monto_centavos') : (int)$d['monto_centavos'], $extras);
            return ['cambio' => $cambio] + ($repo->resumenDeuda($id) ?? []) + ['siguiente' => $cambio ? 'Confirma al usuario como quedo la deuda.' : 'No hubo cambios.'];

        case 'cobros_pendientes':
            $l = cobrosPorPagar($repo);
            return ['total' => count($l), 'cobros' => $l];

        case 'cancelar_cobro':
            $id = entero($a, 'cobro_id');
            $c = cobro($repo, $id);
            if (!in_array($c['estado'], ['preparado', 'pendiente'], true)) throw new ErrorNegocio('Este cobro ya no se puede cancelar (estado: ' . estadoVisible($c)[0] . ')');
            if (!$simulado) return ['cobro_id' => $id, 'cliente' => $c['cliente'], 'monto_centavos' => (int)$c['monto_centavos'], 'cancelado' => false,
                'siguiente' => 'Pide al usuario abrir cancelar_url para confirmar la cancelacion en PagitOS. No digas que ya se cancelo.'];
            cancelarCobro($repo, $id);
            return cobro($repo, $id) + ['cancelado' => true];
    }
    throw new ErrorNegocio('Herramienta desconocida');
}

// WEBHOOK DE PEY: devuelve el codigo HTTP. La firma se valida ANTES de leer el cuerpo o tocar saldos.
// $cab = ['id' => webhook-id, 'ts' => webhook-timestamp, 'firma' => webhook-signature]. $abrirRepo: fn(): Repositorio
// Los rechazos quedan en la bitacora sin cuerpo, sin cabeceras y sin firma; si ese registro falla, el codigo no cambia.
function procesarWebhook(string $secreto, array $cab, string $cuerpo, callable $abrirRepo): int {
    $repo = null;
    $rechazo = function (int $http, string $motivo, array $meta = []) use (&$repo, $abrirRepo): int {
        try {
            $repo ??= $abrirRepo();
            auditar($repo, 'webhook_rechazado', null, null, null, null, null, ['motivo' => $motivo, 'http' => $http] + $meta);
        } catch (Throwable $e) { error_log('bitacora webhook: ' . $e->getMessage()); }
        return $http;
    };
    if (!Pey::firmaValida($secreto, (string)($cab['id'] ?? ''), (string)($cab['ts'] ?? ''), (string)($cab['firma'] ?? ''), $cuerpo)) {
        return $rechazo(401, 'firma', ['verificado' => false]);
    }
    $p = json_decode($cuerpo, true);
    if (!is_array($p)) return $rechazo(400, 'payload', ['verificado' => true]);
    $pagos = []; // cada uno: [referencia del cobro en pey, id de transaccion, centavos]
    $tipo = $p['type'] ?? '';
    $malo = fn() => $rechazo(400, 'payload', ['verificado' => true, 'tipo_evento' => is_string($tipo) ? $tipo : '']);
    if ($tipo === 'codi.qr.payment_received') {
        $monto = $p['amount'] ?? null;
        if (!is_string($p['codiQrId'] ?? null) || !is_string($p['transactionId'] ?? null) || !is_numeric($monto) || $monto <= 0) return $malo();
        $pagos[] = [$p['codiQrId'], $p['transactionId'], (int)round($monto * 100)];
    } elseif ($tipo === 'payment_link.status_updated') {
        if (!is_string($p['status'] ?? null) || strtoupper($p['status']) !== 'PAID') return 204; // PROCESSING y PARTIAL no abonan
        if (!is_string($p['paymentLinkId'] ?? null) || !is_array($p['transactions'] ?? null)) return $malo();
        foreach ($p['transactions'] as $t) {
            // Se abona el monto base: el total incluye la comision que paga el cliente
            $m = is_array($t) ? ($t['amountBreakdown']['base'] ?? $t['amount'] ?? null) : null;
            if (!is_string($t['transactionId'] ?? null) || !is_numeric($m) || $m <= 0) return $malo();
            $pagos[] = [$p['paymentLinkId'], $t['transactionId'], (int)round($m * 100)];
        }
    } else {
        return 204; // otros eventos se ignoran
    }
    try {
        $repo ??= $abrirRepo();
        $todos = true;
        foreach ($pagos as [$ref, $tx, $centavos]) {
            if (registrarPago($repo, $ref, $tx, $centavos)) continue;
            $todos = false;
            auditar($repo, 'webhook_sin_cobro', null, null, null, null, $centavos, ['referencia' => $ref, 'transaccion_id' => $tx, 'tipo_evento' => $tipo, 'http' => 404]);
        }
        return $todos ? 204 : 404;
    } catch (Throwable $e) {
        error_log($e->getMessage());
        return 500; // la transaccion se revirtio: pey reintenta
    }
}
