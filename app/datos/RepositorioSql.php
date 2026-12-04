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
        return (int)$this->q("SELECT COALESCE(SUM(monto_centavos),0) FROM cobros WHERE deuda_id = ? AND estado = 'pendiente' AND (expira IS NULL OR expira > ?)", [$deudaId, time()])->fetchColumn();
    }
    public function crearCobro(int $deudaId, int $centavos): int {
        $this->q('INSERT INTO cobros (deuda_id, monto_centavos) VALUES (?,?)', [$deudaId, $centavos]);
        return (int)$this->db->lastInsertId();
    }
    public function cobro(int $id): ?array {
        return $this->q('SELECT c.id AS cobro_id, c.deuda_id, c.monto_centavos, c.estado, c.referencia, c.link_url, c.link_id, c.expira, d.cliente, d.concepto, d.saldo_centavos
            FROM cobros c JOIN deudas d ON d.id = c.deuda_id WHERE c.id = ?', [$id])->fetch() ?: null;
    }
    public function cobrosRecientes(): array {
        return $this->q('SELECT c.id AS cobro_id, c.monto_centavos, c.estado, c.expira, c.link_url, c.link_id, d.cliente, d.concepto
            FROM cobros c JOIN deudas d ON d.id = c.deuda_id ORDER BY c.id DESC LIMIT 10')->fetchAll();
    }
    public function cambiarEstado(int $id, string $de, string $a, ?string $referencia = null): bool {
        return $this->q('UPDATE cobros SET estado = ?, referencia = COALESCE(?, referencia) WHERE id = ? AND estado = ?', [$a, $referencia, $id, $de])->rowCount() === 1;
    }
    public function guardarQr(int $id, string $referencia, ?string $imagen): void {
        $this->q('UPDATE cobros SET referencia = ?, qr_imagen = ? WHERE id = ?', [$referencia, $imagen, $id]);
    }
    public function guardarLink(int $id, string $referencia, string $url): void {
        $this->q('UPDATE cobros SET link_id = ?, link_url = ? WHERE id = ?', [$referencia, $url, $id]);
    }
    public function imagenQr(int $id): ?string {
        return $this->q('SELECT qr_imagen FROM cobros WHERE id = ?', [$id])->fetchColumn() ?: null;
    }
    public function cobroPorReferencia(string $referencia): ?array {
        return $this->q('SELECT id AS cobro_id, deuda_id FROM cobros WHERE referencia = ? OR link_id = ?', [$referencia, $referencia])->fetch() ?: null;
    }
    public function pagoRegistrado(string $transaccionId): bool {
        return (bool)$this->q('SELECT 1 FROM pagos WHERE transaccion_id = ?', [$transaccionId])->fetchColumn();
    }
    public function crearPago(int $cobroId, string $transaccionId, int $centavos): void {
        $this->q('INSERT INTO pagos (cobro_id, transaccion_id, monto_centavos) VALUES (?,?,?)', [$cobroId, $transaccionId, $centavos]);
    }
    public function marcarPagado(int $cobroId): void {
        $this->q("UPDATE cobros SET estado = 'pagado' WHERE id = ?", [$cobroId]);
    }
    public function expirar(int $cobroId, ?int $momento): void {
        $this->q('UPDATE cobros SET expira = ? WHERE id = ?', [$momento, $cobroId]);
    }
    public function abonar(int $deudaId, int $centavos): void {
        $this->q('UPDATE deudas SET saldo_centavos = saldo_centavos - ? WHERE id = ?', [$centavos, $deudaId]);
    }
    public function resumenDeuda(int $id): ?array {
        return $this->q("SELECT d.id AS deuda_id, d.cliente, d.concepto, d.saldo_centavos,
            (SELECT COUNT(*) FROM cobros c WHERE c.deuda_id = d.id AND c.estado = 'pendiente') AS pendientes,
            (SELECT COUNT(*) FROM pagos p JOIN cobros c ON c.id = p.cobro_id WHERE c.deuda_id = d.id) AS pagos,
            (SELECT COALESCE(SUM(p.monto_centavos),0) FROM pagos p JOIN cobros c ON c.id = p.cobro_id WHERE c.deuda_id = d.id) AS pagado_centavos
            FROM deudas d WHERE d.id = ?", [$id])->fetch() ?: null;
    }
    public function recibo(int $cobroId): ?array {
        return $this->q('SELECT c.id AS cobro_id, c.estado, c.monto_centavos, d.cliente, d.concepto, d.saldo_centavos,
            (SELECT COALESCE(SUM(p.monto_centavos),0) FROM pagos p WHERE p.cobro_id = c.id) AS pagado_centavos,
            (SELECT MAX(p.creado) FROM pagos p WHERE p.cobro_id = c.id) AS pagado_en,
            (SELECT MAX(p.transaccion_id) FROM pagos p WHERE p.cobro_id = c.id) AS transaccion
            FROM cobros c JOIN deudas d ON d.id = c.deuda_id WHERE c.id = ?', [$cobroId])->fetch() ?: null;
    }
    public function borrarDeuda(int $id): void {
        $this->q('DELETE FROM pagos WHERE cobro_id IN (SELECT id FROM cobros WHERE deuda_id = ?)', [$id]);
        $this->q('DELETE FROM cobros WHERE deuda_id = ?', [$id]);
        $this->q('DELETE FROM deudas WHERE id = ?', [$id]);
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
