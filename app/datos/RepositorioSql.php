<?php
// CAPA DE DATOS para MySQL, PostgreSQL (Supabase) y SQLite.
// Con $negocio, cada consulta ve solo las deudas y cobros de ese negocio.
// Sin negocio (null) ve todo: solo para el webhook de pey, que busca el cobro por su referencia.
require_once __DIR__ . '/Repositorio.php';

class RepositorioSql implements Repositorio {
    public function __construct(private PDO $db, private ?int $negocio = null) {}

    // Filtro por negocio. El id es un entero, se puede escribir directo en el SQL.
    private function n(string $alias = ''): string {
        return $this->negocio === null ? '' : " AND {$alias}negocio_id = " . (int)$this->negocio;
    }

    private function q(string $sql, array $p = []): PDOStatement {
        $s = $this->db->prepare($sql);
        $s->execute($p);
        return $s;
    }

    public function crearDeuda(string $cliente, string $concepto, int $centavos): int {
        $this->q('INSERT INTO deudas (cliente, concepto, monto_centavos, saldo_centavos, negocio_id) VALUES (?,?,?,?,?)', [$cliente, $concepto, $centavos, $centavos, $this->negocio ?? 1]);
        return (int)$this->db->lastInsertId();
    }
    public function buscarDeudas(string $cliente): array {
        $n = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $cliente);
        return $this->q("SELECT id AS deuda_id, cliente, concepto, saldo_centavos FROM deudas
            WHERE saldo_centavos > 0 AND LOWER(cliente) LIKE LOWER(?) ESCAPE '!'{$this->n()} ORDER BY id LIMIT 20", ["%$n%"])->fetchAll();
    }
    public function saldo(int $deudaId, bool $bloquear = false): ?int {
        $lock = $bloquear && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR UPDATE' : '';
        $v = $this->q("SELECT saldo_centavos FROM deudas WHERE id = ?{$this->n()}$lock", [$deudaId])->fetchColumn();
        return $v === false ? null : (int)$v;
    }
    public function pendiente(int $deudaId): int {
        return (int)$this->q("SELECT COALESCE(SUM(monto_centavos),0) FROM cobros WHERE deuda_id = ? AND estado = 'pendiente' AND (expira IS NULL OR expira > ?){$this->n()}", [$deudaId, time()])->fetchColumn();
    }
    public function crearCobro(int $deudaId, int $centavos): int {
        $this->q('INSERT INTO cobros (deuda_id, monto_centavos, negocio_id) VALUES (?,?,?)', [$deudaId, $centavos, $this->negocio ?? 1]);
        return (int)$this->db->lastInsertId();
    }
    public function cobro(int $id): ?array {
        return $this->q('SELECT c.id AS cobro_id, c.deuda_id, c.monto_centavos, c.estado, c.referencia, c.link_url, c.link_id, c.expira, d.cliente, d.concepto, d.saldo_centavos
            FROM cobros c JOIN deudas d ON d.id = c.deuda_id WHERE c.id = ?' . $this->n('c.'), [$id])->fetch() ?: null;
    }
    public function cobrosRecientes(): array {
        return $this->q('SELECT c.id AS cobro_id, c.monto_centavos, c.estado, c.expira, c.link_url, c.link_id, d.cliente, d.concepto
            FROM cobros c JOIN deudas d ON d.id = c.deuda_id WHERE 1 = 1' . $this->n('c.') . ' ORDER BY c.id DESC LIMIT 10')->fetchAll();
    }
    public function cambiarEstado(int $id, string $de, string $a, ?string $referencia = null): bool {
        return $this->q('UPDATE cobros SET estado = ?, referencia = COALESCE(?, referencia) WHERE id = ? AND estado = ?' . $this->n(), [$a, $referencia, $id, $de])->rowCount() === 1;
    }
    public function guardarQr(int $id, string $referencia, ?string $imagen): void {
        $this->q('UPDATE cobros SET referencia = ?, qr_imagen = ? WHERE id = ?' . $this->n(), [$referencia, $imagen, $id]);
    }
    public function guardarLink(int $id, string $referencia, string $url): void {
        $this->q('UPDATE cobros SET link_id = ?, link_url = ? WHERE id = ?' . $this->n(), [$referencia, $url, $id]);
    }
    public function imagenQr(int $id): ?string {
        return $this->q('SELECT qr_imagen FROM cobros WHERE id = ?' . $this->n(), [$id])->fetchColumn() ?: null;
    }
    public function cobroPorReferencia(string $referencia): ?array {
        return $this->q('SELECT id AS cobro_id, deuda_id FROM cobros WHERE (referencia = ? OR link_id = ?)' . $this->n(), [$referencia, $referencia])->fetch() ?: null;
    }
    public function pagoRegistrado(string $transaccionId): bool {
        return (bool)$this->q('SELECT 1 FROM pagos WHERE transaccion_id = ?', [$transaccionId])->fetchColumn();
    }
    public function crearPago(int $cobroId, string $transaccionId, int $centavos): void {
        $this->q('INSERT INTO pagos (cobro_id, transaccion_id, monto_centavos) VALUES (?,?,?)', [$cobroId, $transaccionId, $centavos]);
    }
    public function marcarPagado(int $cobroId): void {
        $this->q("UPDATE cobros SET estado = 'pagado' WHERE id = ?{$this->n()}", [$cobroId]);
    }
    public function expirar(int $cobroId, ?int $momento): void {
        $this->q('UPDATE cobros SET expira = ? WHERE id = ?' . $this->n(), [$momento, $cobroId]);
    }
    public function abonar(int $deudaId, int $centavos): void {
        $this->q('UPDATE deudas SET saldo_centavos = saldo_centavos - ? WHERE id = ?' . $this->n(), [$centavos, $deudaId]);
    }
    public function resumenDeuda(int $id): ?array {
        return $this->q("SELECT d.id AS deuda_id, d.cliente, d.concepto, d.saldo_centavos,
            (SELECT COUNT(*) FROM cobros c WHERE c.deuda_id = d.id AND c.estado = 'pendiente') AS pendientes,
            (SELECT COUNT(*) FROM pagos p JOIN cobros c ON c.id = p.cobro_id WHERE c.deuda_id = d.id) AS pagos,
            (SELECT COALESCE(SUM(p.monto_centavos),0) FROM pagos p JOIN cobros c ON c.id = p.cobro_id WHERE c.deuda_id = d.id) AS pagado_centavos
            FROM deudas d WHERE d.id = ?{$this->n('d.')}", [$id])->fetch() ?: null;
    }
    public function recibo(int $cobroId): ?array {
        return $this->q('SELECT c.id AS cobro_id, c.estado, c.monto_centavos, d.cliente, d.concepto, d.saldo_centavos, n.nombre AS negocio,
            (SELECT COALESCE(SUM(p.monto_centavos),0) FROM pagos p WHERE p.cobro_id = c.id) AS pagado_centavos,
            (SELECT MAX(p.creado) FROM pagos p WHERE p.cobro_id = c.id) AS pagado_en,
            (SELECT MAX(p.transaccion_id) FROM pagos p WHERE p.cobro_id = c.id) AS transaccion
            FROM cobros c JOIN deudas d ON d.id = c.deuda_id LEFT JOIN negocios n ON n.id = c.negocio_id WHERE c.id = ?', [$cobroId])->fetch() ?: null;
    }
    public function borrarDeuda(int $id): void {
        if ($this->saldo($id) === null) return; // no es de este negocio
        $this->q('DELETE FROM pagos WHERE cobro_id IN (SELECT id FROM cobros WHERE deuda_id = ?)', [$id]);
        $this->q('DELETE FROM cobros WHERE deuda_id = ?', [$id]);
        $this->q('DELETE FROM deudas WHERE id = ?' . $this->n(), [$id]);
    }
    // Totales del negocio para el tablero. Una consulta por dato: igual en MySQL, PostgreSQL y SQLite.
    public function tablero(string $desdeUtc, int $top = 5): array {
        $t = $this->q("SELECT COALESCE(SUM(saldo_centavos),0) AS total, COUNT(DISTINCT LOWER(cliente)) AS clientes
            FROM deudas WHERE saldo_centavos > 0{$this->n()}")->fetch();
        $h = $this->q("SELECT COALESCE(SUM(p.monto_centavos),0) AS total, COUNT(*) AS pagos
            FROM pagos p JOIN cobros c ON c.id = p.cobro_id WHERE p.creado >= ?{$this->n('c.')}", [$desdeUtc])->fetch();
        $lista = $this->q("SELECT MIN(cliente) AS cliente, SUM(saldo_centavos) AS total, COUNT(*) AS deudas
            FROM deudas WHERE saldo_centavos > 0{$this->n()} GROUP BY LOWER(cliente) ORDER BY 2 DESC, 1 LIMIT " . max(1, min(20, $top)))->fetchAll();
        return [
            'por_cobrar_centavos' => (int)$t['total'], 'clientes' => (int)$t['clientes'],
            'cobrado_hoy_centavos' => (int)$h['total'], 'pagos_hoy' => (int)$h['pagos'],
            'top' => array_map(fn($r) => ['cliente' => $r['cliente'], 'saldo_centavos' => (int)$r['total'], 'deudas' => (int)$r['deudas']], $lista),
        ];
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
