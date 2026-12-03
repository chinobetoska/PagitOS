<?php
class ErrorNegocio extends RuntimeException {}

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
        $t('confirmar_cobro', 'Genera el cobro. Usar solo despues de que el usuario confirme explicitamente.', ['cobro_id' => $i]),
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

function ejecutar(Repositorio $repo, bool $simulado, string $nombre, array $a): array {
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
            // Mientras no se integre pey, nunca se generan cobros reales
            if (!$simulado) throw new ErrorNegocio('La integracion real con pey aun no esta implementada');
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
                    if ($listo) $repo->abonar($d, $m);
                }
                if (!$listo) throw new ErrorNegocio('El cobro no esta en el estado correcto');
            });
            return cobro($repo, $id) + ['simulado' => true];

        case 'consultar_cobro':
            return cobro($repo, entero($a, 'cobro_id'));
    }
    throw new ErrorNegocio('Herramienta desconocida');
}
