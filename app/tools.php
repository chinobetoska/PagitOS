<?php
class ErrorNegocio extends RuntimeException {}

function q(PDO $db, string $sql, array $p = []): PDOStatement {
    $s = $db->prepare($sql);
    $s->execute($p);
    return $s;
}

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

function cobro(PDO $db, int $id): array {
    $c = q($db, 'SELECT c.id cobro_id, c.deuda_id, c.monto_centavos, c.estado, c.referencia, d.cliente, d.concepto, d.saldo_centavos
                 FROM cobros c JOIN deudas d ON d.id = c.deuda_id WHERE c.id = ?', [$id])->fetch(PDO::FETCH_ASSOC);
    if (!$c) throw new ErrorNegocio('Cobro no encontrado');
    return $c;
}

// Saldo que aun no esta comprometido en cobros pendientes
function disponible(PDO $db, int $deuda): int {
    $bloqueo = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $saldo = q($db, "SELECT saldo_centavos FROM deudas WHERE id = ?$bloqueo", [$deuda])->fetchColumn();
    if ($saldo === false) throw new ErrorNegocio('Deuda no encontrada');
    $pend = q($db, "SELECT COALESCE(SUM(monto_centavos),0) FROM cobros WHERE deuda_id = ? AND estado = 'pendiente'$bloqueo", [$deuda])->fetchColumn();
    return (int)$saldo - (int)$pend;
}

function ejecutar(PDO $db, bool $simulado, string $nombre, array $a): array {
    switch ($nombre) {
        case 'registrar_deuda':
            $m = entero($a, 'monto_centavos');
            q($db, 'INSERT INTO deudas (cliente, concepto, monto_centavos, saldo_centavos) VALUES (?,?,?,?)',
              [texto($a, 'cliente', 100), texto($a, 'concepto', 200), $m, $m]);
            return ['deuda_id' => (int)$db->lastInsertId(), 'saldo_centavos' => $m];

        case 'consultar_deuda':
            $n = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], texto($a, 'cliente', 100));
            return ['deudas' => q($db, "SELECT id deuda_id, cliente, concepto, saldo_centavos FROM deudas
                    WHERE saldo_centavos > 0 AND cliente LIKE ? ESCAPE '!' LIMIT 20", ["%$n%"])->fetchAll(PDO::FETCH_ASSOC)];

        case 'preparar_cobro':
            $d = entero($a, 'deuda_id');
            $m = entero($a, 'monto_centavos');
            if ($m > disponible($db, $d)) throw new ErrorNegocio('El monto supera el saldo disponible');
            q($db, 'INSERT INTO cobros (deuda_id, monto_centavos) VALUES (?,?)', [$d, $m]);
            return cobro($db, (int)$db->lastInsertId()) + ['siguiente' => 'Pide confirmacion al usuario'];

        case 'confirmar_cobro':
        case 'simular_pago':
            if ($nombre === 'simular_pago' && !$simulado) throw new ErrorNegocio('Solo disponible en modo simulado');
            // Mientras no se integre pey, nunca se generan cobros reales
            if (!$simulado) throw new ErrorNegocio('La integracion real con pey aun no esta implementada');
            $id = entero($a, 'cobro_id');
            $db->beginTransaction();
            try {
                $c = cobro($db, $id);
                if ($nombre === 'confirmar_cobro') {
                    if ((int)$c['monto_centavos'] > disponible($db, (int)$c['deuda_id'])) throw new ErrorNegocio('El monto supera el saldo disponible');
                    $r = q($db, "UPDATE cobros SET estado = 'pendiente', referencia = ? WHERE id = ? AND estado = 'preparado'", ["SIM-$id", $id]);
                } else {
                    $r = q($db, "UPDATE cobros SET estado = 'pagado' WHERE id = ? AND estado = 'pendiente'", [$id]);
                }
                if ($r->rowCount() !== 1) throw new ErrorNegocio('El cobro no esta en el estado correcto');
                if ($nombre === 'simular_pago') {
                    q($db, 'UPDATE deudas SET saldo_centavos = saldo_centavos - ? WHERE id = ?', [$c['monto_centavos'], $c['deuda_id']]);
                }
                $db->commit();
            } catch (Throwable $e) {
                $db->rollBack();
                throw $e;
            }
            return cobro($db, $id) + ['simulado' => true];

        case 'consultar_cobro':
            return cobro($db, entero($a, 'cobro_id'));
    }
    throw new ErrorNegocio('Herramienta desconocida');
}
