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
    $t = function (string $n, string $d, array $props) {
        return ['name' => $n, 'description' => $d, 'inputSchema' => [
            'type' => 'object', 'properties' => $props, 'required' => array_keys($props),
        ]];
    };
    $lista = [
        $t('registrar_deuda', 'Registra una deuda. El monto va en centavos (80 pesos = 8000).', ['cliente' => $s, 'concepto' => $s, 'monto_centavos' => $i]),
        $t('consultar_deuda', 'Busca deudas pendientes por nombre del cliente.', ['cliente' => $s]),
        $t('preparar_cobro', 'Prepara un cobro SIN enviarlo. Muestra cliente y monto al usuario y pide confirmacion.', ['deuda_id' => $i, 'monto_centavos' => $i]),
        $t('confirmar_cobro', $simulado ? 'Genera el cobro. Usar solo despues de que el usuario confirme explicitamente.' : 'No genera cobros reales: el usuario confirma en la pantalla.', ['cobro_id' => $i]),
        $t('consultar_cobro', 'Consulta estado del cobro y saldo de la deuda.', ['cobro_id' => $i]),
    ];
    if ($simulado) $lista[] = $t('simular_pago', 'SOLO PRUEBAS: marca un cobro pendiente como pagado.', ['cobro_id' => $i]);
    return $lista;
}

// CAPA DE LOGICA: solo habla con el contrato Repositorio.
function cobro(Repositorio $repo, int $id): array {
    return $repo->cobro($id) ?? throw new ErrorNegocio('Cobro no encontrado');
}

// Saldo que aun no esta comprometido en cobros pendientes
function disponible(Repositorio $repo, int $deuda, bool $bloquear = false): int {
    $saldo = $repo->saldo($deuda, $bloquear) ?? throw new ErrorNegocio('Deuda no encontrada');
    return $saldo - $repo->pendiente($deuda);
}

// Pago confirmado por pey. Repetir la misma transaccion no abona dos veces.
function registrarPago(Repositorio $repo, string $referencia, string $tx, int $centavos): bool {
    $c = $repo->cobroPorReferencia($referencia);
    if (!$c) return false;
    $repo->transaccion(function () use ($repo, $c, $tx, $centavos) {
        $repo->saldo((int)$c['deuda_id'], true); // bloquea la deuda
        if ($repo->pagoRegistrado($tx)) return;
        $saldo = $repo->saldo((int)$c['deuda_id']) ?? 0;
        $repo->crearPago((int)$c['cobro_id'], $tx, $centavos); // queda registrado aunque sobre dinero
        if ($centavos > $saldo) error_log("pey: pago $tx de $centavos supera el saldo $saldo (pagaron dos veces?)");
        if ($saldo > 0) $repo->abonar((int)$c['deuda_id'], min($centavos, $saldo));
        $repo->marcarPagado((int)$c['cobro_id']);
    });
    return true;
}

// Aparta el saldo del cobro (preparado -> pendiente) para que no se cobre dos veces.
function apartarCobro(Repositorio $repo, int $id, int $segundos): array {
    $repo->transaccion(function () use ($repo, $id, $segundos) {
        $c = cobro($repo, $id);
        if ((int)$c['monto_centavos'] > disponible($repo, (int)$c['deuda_id'], true)) throw new ErrorNegocio('El monto supera el saldo disponible');
        if (!$repo->cambiarEstado($id, 'preparado', 'pendiente')) throw new ErrorNegocio('El cobro no esta en el estado correcto');
        $repo->expirar($id, time() + $segundos);
    });
    return cobro($repo, $id);
}
function liberarCobro(Repositorio $repo, int $id): void {
    $repo->cambiarEstado($id, 'pendiente', 'preparado');
    $repo->expirar($id, null);
}

// Cobro real: QR CoDi (obligatorio, vence en 10 min) y link de pago (si falla, se sigue solo con el QR).
function cobrarConPey(Repositorio $repo, Pey $pey, int $id): array {
    $c = apartarCobro($repo, $id, 600);
    try {
        $qr = $pey->crearQr((int)$c['monto_centavos'], $c['concepto'], $id, 600);
    } catch (Throwable $e) { liberarCobro($repo, $id); throw $e; }
    // qr_imagen guarda 'qr:' + el texto del QR (se dibuja en el navegador) o, en cobros viejos, la imagen base64
    $repo->guardarQr($id, $qr['id'], isset($qr['qrString']) ? 'qr:' . $qr['qrString'] : ($qr['qrImage'] ?? null));
    try {
        $l = $pey->crearLink((int)$c['monto_centavos'], $id);
        $repo->guardarLink($id, $l['id'], $l['url']);
        $repo->expirar($id, time() + 86400); // el link dura mas que el QR: el saldo sigue apartado 24 h
    } catch (Throwable $e) {
        error_log('pey link: ' . $e->getMessage());
    }
    return cobro($repo, $id);
}

// Estado que ve la persona. En la base un cobro sigue "pendiente" aunque venza.
// Con QR y link a la vez, el QR dura 10 min y el link 24 h (expira guarda el vencimiento del link).
// Devuelve [etiqueta, clase css, qr vigente, link vigente].
function estadoVisible(array $c, ?int $ahora = null): array {
    $ahora ??= time();
    if ($c['estado'] !== 'pendiente' || empty($c['expira'])) return [$c['estado'], $c['estado'], true, !empty($c['link_url'])];
    $exp = (int)$c['expira'];
    $link = !empty($c['link_url']);
    $qrVence = ($link && !empty($c['link_id'])) ? $exp - 86400 + 600 : $exp;
    $qrVivo = $ahora <= $qrVence;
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

function ejecutar(Repositorio $repo, bool $simulado, string $nombre, array $a, ?Pey $pey = null): array {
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
            return cobro($repo, $repo->crearCobro($d, $m)) + ['siguiente' => 'Pide confirmacion al usuario'];

        case 'confirmar_cobro':
        case 'simular_pago':
            if (!$simulado) {
                // $pey solo llega desde la pantalla: el asistente no puede cobrar dinero real
                if ($nombre !== 'confirmar_cobro' || !$pey) throw new ErrorNegocio('Confirma el cobro en la pantalla de PagitOS');
                return cobrarConPey($repo, $pey, entero($a, 'cobro_id'));
            }
            $id = entero($a, 'cobro_id');
            $repo->transaccion(function () use ($repo, $nombre, $id) {
                $c = cobro($repo, $id);
                $d = (int)$c['deuda_id'];
                $m = (int)$c['monto_centavos'];
                $libre = disponible($repo, $d, true); // bloquea la deuda
                if ($nombre === 'confirmar_cobro') {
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
    }
    throw new ErrorNegocio('Herramienta desconocida');
}
