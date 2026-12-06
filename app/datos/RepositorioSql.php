<?php
// CAPA DE DATOS para MySQL, PostgreSQL (Supabase) y SQLite.
require_once __DIR__ . '/Repositorio.php';

class RepositorioSql implements Repositorio {
    private int $nivel = 0; // transacciones anidadas: solo la externa abre y cierra

    public function __construct(private PDO $db) {}

    private function motor(): string { return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME); }
    // SQLite bloquea toda la base con BEGIN IMMEDIATE; MySQL y PostgreSQL bloquean la fila.
    private function bloqueo(bool $bloquear): string { return $bloquear && $this->motor() !== 'sqlite' ? ' FOR UPDATE' : ''; }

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
    // Solo lectura para el asistente. El minimo se compara con el saldo; en liquidadas, con el monto original.
    public function filtrarDeudas(string $cliente, string $estado, int $minimo, int $ahora): array {
        $n = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $cliente);
        $donde = match ($estado) {
            'liquidadas' => 'd.saldo_centavos <= 0 AND d.monto_centavos >= ?',
            'todas'      => 'd.saldo_centavos >= ?',
            default      => 'd.saldo_centavos > 0 AND d.saldo_centavos >= ?',
        };
        return $this->q("SELECT d.id AS deuda_id, d.cliente, d.concepto, d.monto_centavos, d.saldo_centavos, d.creada,
            (SELECT COALESCE(SUM(c.monto_centavos),0) FROM cobros c WHERE c.deuda_id = d.id AND c.estado = 'pendiente' AND (c.expira IS NULL OR c.expira > ?)) AS apartado_centavos
            FROM deudas d WHERE LOWER(d.cliente) LIKE LOWER(?) ESCAPE '!' AND $donde ORDER BY d.id DESC LIMIT 50", [$ahora, "%$n%", $minimo])->fetchAll();
    }
    public function totalesCobros(int $ahora): array {
        return $this->q("SELECT estado, COUNT(*) AS cobros, COALESCE(SUM(monto_centavos),0) AS total_centavos FROM cobros
            WHERE estado IN ('pagado', 'preparado') OR (estado = 'pendiente' AND (expira IS NULL OR expira > ?)) GROUP BY estado
            UNION ALL SELECT 'por_cobrar', COUNT(*), COALESCE(SUM(saldo_centavos),0) FROM deudas WHERE saldo_centavos > 0", [$ahora])->fetchAll();
    }
    public function saldo(int $deudaId, bool $bloquear = false): ?int {
        $v = $this->q('SELECT saldo_centavos FROM deudas WHERE id = ?' . $this->bloqueo($bloquear), [$deudaId])->fetchColumn();
        return $v === false ? null : (int)$v;
    }
    public function pendiente(int $deudaId): int {
        return (int)$this->q("SELECT COALESCE(SUM(monto_centavos),0) FROM cobros WHERE deuda_id = ? AND estado = 'pendiente' AND (expira IS NULL OR expira > ?)", [$deudaId, time()])->fetchColumn();
    }
    public function crearCobro(int $deudaId, int $centavos, string $llave): int {
        $this->q('INSERT INTO cobros (deuda_id, monto_centavos, idempotency_key) VALUES (?,?,?)', [$deudaId, $centavos, $llave]);
        return (int)$this->db->lastInsertId();
    }
    public function cobro(int $id, bool $bloquear = false): ?array {
        return $this->q('SELECT c.id AS cobro_id, c.deuda_id, c.monto_centavos, c.estado, c.referencia, c.link_url, c.link_id, c.expira, c.idempotency_key, c.pago_tardio, d.cliente, d.concepto, d.saldo_centavos
            FROM cobros c JOIN deudas d ON d.id = c.deuda_id WHERE c.id = ?' . $this->bloqueo($bloquear), [$id])->fetch() ?: null;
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
    // tardio no se borra: un segundo pago a tiempo no oculta que antes llego uno tarde
    public function marcarPagado(int $cobroId, bool $tardio = false): void {
        // Sin parametro para tardio: en SQLite "? = 1" compara el texto '1' con el entero 1 y siempre era falso
        $this->q("UPDATE cobros SET estado = 'pagado'" . ($tardio ? ', pago_tardio = 1' : '') . ' WHERE id = ?', [$cobroId]);
    }
    // Vencimiento perezoso: expira guarda el ultimo vencimiento (link 24 h o QR 10 min) y se conserva como registro.
    public function vencidos(int $ahora, ?int $deudaId = null): array {
        $sql = "SELECT id AS cobro_id, deuda_id, monto_centavos FROM cobros WHERE estado = 'pendiente' AND expira IS NOT NULL AND expira <= ?";
        $p = [$ahora];
        if ($deudaId !== null) { $sql .= ' AND deuda_id = ?'; $p[] = $deudaId; }
        return $this->q($sql . ' ORDER BY id', $p)->fetchAll();
    }
    public function expirarVencido(int $cobroId, int $ahora): bool {
        return $this->q("UPDATE cobros SET estado = 'expirado' WHERE id = ? AND estado = 'pendiente' AND expira IS NOT NULL AND expira <= ?", [$cobroId, $ahora])->rowCount() === 1;
    }
    public function registrarEvento(?int $cobroId, ?int $deudaId, string $evento, ?string $de, ?string $a, ?int $centavos, ?string $detalleJson, int $momento): void {
        if ($this->nivel === 0) $this->asegurarBitacora();
        $this->q('INSERT INTO bitacora (cobro_id, deuda_id, evento, estado_de, estado_a, monto_centavos, detalle, momento) VALUES (?,?,?,?,?,?,?,?)',
            [$cobroId, $deudaId, $evento, $de, $a, $centavos, $detalleJson, $momento]);
    }
    public function bitacora(?int $cobroId, ?int $deudaId = null): array {
        $this->asegurarBitacora();
        // Por cobro, por deuda o, sin ninguno, los eventos sueltos (webhooks rechazados); maximo 500
        [$donde, $p] = $cobroId !== null ? ['cobro_id = ?', [$cobroId]] : ($deudaId !== null ? ['deuda_id = ?', [$deudaId]] : ['cobro_id IS NULL AND deuda_id IS NULL', []]);
        return $this->q("SELECT id, cobro_id, deuda_id, evento, estado_de, estado_a, monto_centavos, detalle, momento FROM bitacora WHERE $donde ORDER BY id LIMIT 500", $p)->fetchAll();
    }
    // Crea la bitacora si falta, SIEMPRE fuera de transaccion: en MySQL un DDL hace COMMIT implicito
    // y en PostgreSQL una consulta fallida aborta la transaccion en curso.
    // La estructura sale de app/esquemas/<motor>-bitacora.sql (idempotente), la misma que se importa a mano.
    private bool $bitacoraLista = false;
    private function existeBitacora(): bool {
        try { $this->db->query('SELECT 1 FROM bitacora WHERE 1 = 0'); return true; } catch (PDOException) { return false; }
    }
    private function asegurarBitacora(): void {
        if ($this->bitacoraLista || $this->nivel > 0) return;
        if (!$this->existeBitacora()) {
            $motor = ['pgsql' => 'supabase', 'mysql' => 'mysql', 'sqlite' => 'sqlite'][$this->motor()] ?? throw new RuntimeException('Motor sin esquema de bitacora');
            $sql = preg_replace('/^\s*--.*$/m', '', (string)file_get_contents(__DIR__ . "/../esquemas/$motor-bitacora.sql"));
            try {
                foreach (array_filter(array_map('trim', explode(';', $sql))) as $s) $this->db->exec($s);
            } catch (PDOException $e) {
                if (!$this->existeBitacora()) throw $e; // otra peticion la creo al mismo tiempo: basta con que exista
            }
        }
        $this->bitacoraLista = true;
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
    // SQLite: BEGIN IMMEDIATE toma el candado de escritura al inicio y evita SQLITE_BUSY a medio camino.
    // MySQL/PostgreSQL: transaccion normal; las filas se bloquean con saldo(..., true) y cobro(..., true).
    public function transaccion(callable $fn): mixed {
        if ($this->nivel > 0) return $fn();
        $this->asegurarBitacora(); // antes de BEGIN: la auditoria va dentro de la transaccion
        $sqlite = $this->motor() === 'sqlite';
        $sqlite ? $this->db->exec('BEGIN IMMEDIATE') : $this->db->beginTransaction();
        $this->nivel = 1;
        try {
            $r = $fn();
            $sqlite ? $this->db->exec('COMMIT') : $this->db->commit();
            return $r;
        } catch (Throwable $e) {
            try { $sqlite ? $this->db->exec('ROLLBACK') : $this->db->rollBack(); } catch (Throwable) {}
            throw $e;
        } finally {
            $this->nivel = 0;
        }
    }
}
