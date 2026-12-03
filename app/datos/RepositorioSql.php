<?php
// CAPA DE DATOS para MySQL, PostgreSQL (Supabase) y SQLite.
require_once __DIR__ . '/Repositorio.php';

class RepositorioSql implements Repositorio {
    public function __construct(private PDO $db) {}

    private function q(string $sql, array $p = []): PDOStatement {
        $s = $this->db->prepare($sql);
        $s->execute($p);
        return $s;
    }

    public function crearDeuda(string $cliente, string $concepto, int $centavos): int {
        $this->q('INSERT INTO deudas (cliente, concepto, monto_centavos, saldo_centavos) VALUES (?,?,?,?)', [$cliente, $concepto, $centavos, $centavos]);
        return (int)$this->db->lastInsertId();
    }
    public function buscarDeudas(string $cliente): array {
        $n = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $cliente);
        return $this->q("SELECT id AS deuda_id, cliente, concepto, saldo_centavos FROM deudas
            WHERE saldo_centavos > 0 AND LOWER(cliente) LIKE LOWER(?) ESCAPE '!' ORDER BY id LIMIT 20", ["%$n%"])->fetchAll();
    }
    public function saldo(int $deudaId, bool $bloquear = false): ?int {
        $lock = $bloquear && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR UPDATE' : '';
        $v = $this->q("SELECT saldo_centavos FROM deudas WHERE id = ?$lock", [$deudaId])->fetchColumn();
        return $v === false ? null : (int)$v;
    }
    public function pendiente(int $deudaId): int {
        return (int)$this->q("SELECT COALESCE(SUM(monto_centavos),0) FROM cobros WHERE deuda_id = ? AND estado = 'pendiente'", [$deudaId])->fetchColumn();
    }
    public function crearCobro(int $deudaId, int $centavos): int {
        $this->q('INSERT INTO cobros (deuda_id, monto_centavos) VALUES (?,?)', [$deudaId, $centavos]);
        return (int)$this->db->lastInsertId();
    }
    public function cobro(int $id): ?array {
        return $this->q('SELECT c.id AS cobro_id, c.deuda_id, c.monto_centavos, c.estado, c.referencia, d.cliente, d.concepto, d.saldo_centavos
            FROM cobros c JOIN deudas d ON d.id = c.deuda_id WHERE c.id = ?', [$id])->fetch() ?: null;
    }
    public function cobrosRecientes(): array {
        return $this->q('SELECT c.id AS cobro_id, c.monto_centavos, c.estado, d.cliente, d.concepto
            FROM cobros c JOIN deudas d ON d.id = c.deuda_id ORDER BY c.id DESC LIMIT 10')->fetchAll();
    }
    public function cambiarEstado(int $id, string $de, string $a, ?string $referencia = null): bool {
        return $this->q('UPDATE cobros SET estado = ?, referencia = COALESCE(?, referencia) WHERE id = ? AND estado = ?', [$a, $referencia, $id, $de])->rowCount() === 1;
    }
    public function abonar(int $deudaId, int $centavos): void {
        $this->q('UPDATE deudas SET saldo_centavos = saldo_centavos - ? WHERE id = ?', [$centavos, $deudaId]);
    }
    public function transaccion(callable $fn): mixed {
        $this->db->beginTransaction();
        try {
            $r = $fn();
            $this->db->commit();
            return $r;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
