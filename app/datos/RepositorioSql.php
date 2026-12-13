<?php
// CAPA DE DATOS para MySQL, PostgreSQL (Supabase) y SQLite.
// Con $negocio, cada consulta ve solo las deudas y cobros de ese negocio.
// Sin negocio (null) ve todo: solo para el webhook de pey, que busca el cobro por su referencia.
require_once __DIR__ . '/Repositorio.php';

class RepositorioSql implements Repositorio {
    private int $nivel = 0; // transacciones anidadas: solo la externa abre y cierra
    private ?bool $extras = null;

    public function __construct(private PDO $db, private ?int $negocio = null) {}

    // Filtro por negocio. El id es un entero, se puede escribir directo en el SQL.
    private function n(string $alias = ''): string {
        return $this->negocio === null ? '' : " AND {$alias}negocio_id = " . (int)$this->negocio;
    }

    private function motor(): string { return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME); }
    // SQLite bloquea toda la base con BEGIN IMMEDIATE; MySQL y PostgreSQL bloquean la fila.
    private function bloqueo(bool $bloquear): string { return $bloquear && $this->motor() !== 'sqlite' ? ' FOR UPDATE' : ''; }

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
    // Solo lectura para el asistente. El minimo se compara con el saldo; en liquidadas, con el monto original.
    public function filtrarDeudas(string $cliente, string $estado, int $minimo, int $ahora, int $limite = 50): array {
        $n = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $cliente);
        $donde = match ($estado) {
            'liquidadas' => 'd.saldo_centavos <= 0 AND d.monto_centavos >= ?',
            'todas'      => 'd.saldo_centavos >= ?',
            default      => 'd.saldo_centavos > 0 AND d.saldo_centavos >= ?',
        };
        return $this->q("SELECT d.id AS deuda_id, d.cliente, d.concepto, d.monto_centavos, d.saldo_centavos, d.creada,
            (SELECT COALESCE(SUM(c.monto_centavos),0) FROM cobros c WHERE c.deuda_id = d.id AND c.estado = 'pendiente' AND (c.expira IS NULL OR c.expira > ?)) AS apartado_centavos{$this->colExtras()}
            FROM deudas d WHERE LOWER(d.cliente) LIKE LOWER(?) ESCAPE '!' AND $donde{$this->n('d.')} ORDER BY d.id DESC LIMIT " . max(1, min(10000, $limite)), [$ahora, "%$n%", $minimo])->fetchAll();
    }
    public function totalesCobros(int $ahora): array {
        return $this->q("SELECT estado, COUNT(*) AS cobros, COALESCE(SUM(monto_centavos),0) AS total_centavos FROM cobros
            WHERE (estado IN ('pagado', 'preparado') OR (estado = 'pendiente' AND (expira IS NULL OR expira > ?))){$this->n()} GROUP BY estado
            UNION ALL SELECT 'por_cobrar', COUNT(*), COALESCE(SUM(saldo_centavos),0) FROM deudas WHERE saldo_centavos > 0{$this->n()}", [$ahora])->fetchAll();
    }
    public function saldo(int $deudaId, bool $bloquear = false): ?int {
        $v = $this->q("SELECT saldo_centavos FROM deudas WHERE id = ?{$this->n()}" . $this->bloqueo($bloquear), [$deudaId])->fetchColumn();
        return $v === false ? null : (int)$v;
    }
    public function pendiente(int $deudaId): int {
        return (int)$this->q("SELECT COALESCE(SUM(monto_centavos),0) FROM cobros WHERE deuda_id = ? AND estado = 'pendiente' AND (expira IS NULL OR expira > ?){$this->n()}", [$deudaId, time()])->fetchColumn();
    }
    // El cobro toma el negocio de su deuda y solo se crea si la deuda es de este negocio.
    public function crearCobro(int $deudaId, int $centavos, string $llave): int {
        $s = $this->q('INSERT INTO cobros (deuda_id, monto_centavos, idempotency_key, negocio_id) SELECT id, ?, ?, negocio_id FROM deudas WHERE id = ?' . $this->n(), [$centavos, $llave, $deudaId]);
        if ($s->rowCount() !== 1) throw new ErrorNegocio('Deuda no encontrada');
        return (int)$this->db->lastInsertId();
    }
    public function cobro(int $id, bool $bloquear = false): ?array {
        return $this->q('SELECT c.id AS cobro_id, c.deuda_id, c.monto_centavos, c.estado, c.referencia, c.link_url, c.link_id, c.expira, c.idempotency_key, c.pago_tardio, d.cliente, d.concepto, d.saldo_centavos
            FROM cobros c JOIN deudas d ON d.id = c.deuda_id WHERE c.id = ?' . $this->n('c.') . $this->bloqueo($bloquear), [$id])->fetch() ?: null;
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
    // tardio no se borra: un segundo pago a tiempo no oculta que antes llego uno tarde
    public function marcarPagado(int $cobroId, bool $tardio = false): void {
        // Sin parametro para tardio: en SQLite "? = 1" compara el texto '1' con el entero 1 y siempre era falso
        $this->q("UPDATE cobros SET estado = 'pagado'" . ($tardio ? ', pago_tardio = 1' : '') . ' WHERE id = ?' . $this->n(), [$cobroId]);
    }
    // Vencimiento perezoso: expira guarda el ultimo vencimiento (link 24 h o QR 10 min) y se conserva como registro.
    public function vencidos(int $ahora, ?int $deudaId = null): array {
        $sql = "SELECT id AS cobro_id, deuda_id, monto_centavos FROM cobros WHERE estado = 'pendiente' AND expira IS NOT NULL AND expira <= ?" . $this->n();
        $p = [$ahora];
        if ($deudaId !== null) { $sql .= ' AND deuda_id = ?'; $p[] = $deudaId; }
        return $this->q($sql . ' ORDER BY id', $p)->fetchAll();
    }
    public function expirarVencido(int $cobroId, int $ahora): bool {
        return $this->q("UPDATE cobros SET estado = 'expirado' WHERE id = ? AND estado = 'pendiente' AND expira IS NOT NULL AND expira <= ?" . $this->n(), [$cobroId, $ahora])->rowCount() === 1;
    }
    // El negocio del evento: el del repositorio o, sin el (webhook de pey), el del cobro o la deuda.
    // Un webhook rechazado o sin cobro queda con negocio_id NULL: ningun negocio lo ve.
    private function negocioDe(?int $cobroId, ?int $deudaId): ?int {
        if ($this->negocio !== null) return $this->negocio;
        $v = $cobroId !== null ? $this->q('SELECT negocio_id FROM cobros WHERE id = ?', [$cobroId])->fetchColumn()
            : ($deudaId !== null ? $this->q('SELECT negocio_id FROM deudas WHERE id = ?', [$deudaId])->fetchColumn() : false);
        return $v === false || $v === null ? null : (int)$v;
    }
    public function registrarEvento(?int $cobroId, ?int $deudaId, string $evento, ?string $de, ?string $a, ?int $centavos, ?string $detalleJson, int $momento): void {
        if ($this->nivel === 0) $this->asegurarBitacora();
        $this->q('INSERT INTO bitacora (negocio_id, cobro_id, deuda_id, evento, estado_de, estado_a, monto_centavos, detalle, momento) VALUES (?,?,?,?,?,?,?,?,?)',
            [$this->negocioDe($cobroId, $deudaId), $cobroId, $deudaId, $evento, $de, $a, $centavos, $detalleJson, $momento]);
    }
    public function bitacora(?int $cobroId, ?int $deudaId = null): array {
        $this->asegurarBitacora();
        // Por cobro, por deuda o, sin ninguno, los eventos sueltos (webhooks rechazados): los 500 mas recientes, en orden.
        // Con negocio solo ve sus eventos: los sueltos (negocio_id NULL) quedan fuera.
        [$donde, $p] = $cobroId !== null ? ['cobro_id = ?', [$cobroId]] : ($deudaId !== null ? ['deuda_id = ?', [$deudaId]] : ['cobro_id IS NULL AND deuda_id IS NULL', []]);
        return array_reverse($this->q("SELECT id, cobro_id, deuda_id, evento, estado_de, estado_a, monto_centavos, detalle, momento FROM bitacora WHERE $donde{$this->n()} ORDER BY id DESC LIMIT 500", $p)->fetchAll());
    }
    // Crea la bitacora si falta, SIEMPRE fuera de transaccion: en MySQL un DDL hace COMMIT implicito
    // y en PostgreSQL una consulta fallida aborta la transaccion en curso.
    // La estructura sale de app/esquemas/<motor>-bitacora.sql (idempotente), la misma que se importa a mano.
    private bool $bitacoraLista = false;
    private function existeBitacora(): bool {
        try { $this->db->query('SELECT negocio_id FROM bitacora WHERE 1 = 0'); return true; } catch (PDOException) { return false; }
    }
    public function prepararBitacora(): void { $this->asegurarBitacora(); } // para app/migrar.php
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
            if (!$this->existeBitacora()) throw new RuntimeException('La tabla bitacora existe sin la columna negocio_id: agregala (ver app/esquemas/*-bitacora.sql)');
        }
        $this->bitacoraLista = true;
    }
    public function expirar(int $cobroId, ?int $momento): void {
        $this->q('UPDATE cobros SET expira = ? WHERE id = ?' . $this->n(), [$momento, $cobroId]);
    }
    public function abonar(int $deudaId, int $centavos): void {
        $this->q('UPDATE deudas SET saldo_centavos = saldo_centavos - ? WHERE id = ?' . $this->n(), [$centavos, $deudaId]);
    }
    public function resumenDeuda(int $id): ?array {
        return $this->q("SELECT d.id AS deuda_id, d.cliente, d.concepto, d.monto_centavos, d.saldo_centavos{$this->colExtras()},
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
    public function editarDeuda(int $id, string $cliente, string $concepto, int $monto, int $saldo): void {
        $this->q('UPDATE deudas SET cliente = ?, concepto = ?, monto_centavos = ?, saldo_centavos = ? WHERE id = ?' . $this->n(), [$cliente, $concepto, $monto, $saldo, $id]);
    }
    // Columnas opcionales (esquema *-clientes.sql). Se revisa una vez; dentro de una transaccion usa un savepoint
    // para que en PostgreSQL una consulta fallida no aborte la transaccion.
    public function extras(): bool {
        if ($this->extras !== null) return $this->extras;
        $sp = $this->db->inTransaction();
        try {
            if ($sp) $this->db->exec('SAVEPOINT pagitos_extras');
            $this->db->query('SELECT telefono, vence FROM deudas WHERE 1 = 0');
            if ($sp) $this->db->exec('RELEASE SAVEPOINT pagitos_extras');
            return $this->extras = true;
        } catch (PDOException) {
            if ($sp) { try { $this->db->exec('ROLLBACK TO SAVEPOINT pagitos_extras'); } catch (PDOException) {} }
            return $this->extras = false;
        }
    }
    private function colExtras(): string { return $this->extras() ? ', d.telefono, d.vence' : ', NULL AS telefono, NULL AS vence'; }
    public function guardarExtras(int $id, ?string $telefono, ?string $vence): void {
        if ($this->extras()) $this->q('UPDATE deudas SET telefono = ?, vence = ? WHERE id = ?' . $this->n(), [$telefono, $vence, $id]);
    }
    public function borrarPagos(int $cobroId): void {
        if (!$this->cobro($cobroId)) return; // no es de este negocio
        $this->q('DELETE FROM pagos WHERE cobro_id = ?', [$cobroId]);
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
    // Limite seguro para el historial y los reportes (CSV): de 1 a 5000 filas
    private static function limite(array $f, int $def): int { return max(1, min(5000, (int)($f['limite'] ?? $def))); }
    public function historialCobros(array $f = []): array {
        $donde = ''; $p = [];
        if (!empty($f['desde'])) { $donde .= ' AND c.creado >= ?'; $p[] = (string)$f['desde']; }
        if (!empty($f['estado'])) { $donde .= ' AND c.estado = ?'; $p[] = (string)$f['estado']; }
        if (isset($f['cliente']) && $f['cliente'] !== '') { $donde .= ' AND LOWER(d.cliente) = LOWER(?)'; $p[] = (string)$f['cliente']; }
        return $this->q('SELECT c.id AS cobro_id, c.deuda_id, c.monto_centavos, c.estado, c.expira, c.link_url, c.link_id, c.referencia, c.pago_tardio, c.creado,
            d.cliente, d.concepto,
            (SELECT COALESCE(SUM(p.monto_centavos),0) FROM pagos p WHERE p.cobro_id = c.id) AS pagado_centavos,
            (SELECT MAX(p.creado) FROM pagos p WHERE p.cobro_id = c.id) AS pagado_en,
            (SELECT MAX(p.transaccion_id) FROM pagos p WHERE p.cobro_id = c.id) AS transaccion
            FROM cobros c JOIN deudas d ON d.id = c.deuda_id WHERE 1 = 1' . $donde . $this->n('c.') . ' ORDER BY c.creado DESC, c.id DESC LIMIT ' . self::limite($f, 200), $p)->fetchAll();
    }
    public function listarPagos(array $f = []): array {
        $donde = ''; $p = [];
        if (!empty($f['desde'])) { $donde .= ' AND p.creado >= ?'; $p[] = (string)$f['desde']; }
        if (isset($f['cliente']) && $f['cliente'] !== '') { $donde .= ' AND LOWER(d.cliente) = LOWER(?)'; $p[] = (string)$f['cliente']; }
        return $this->q('SELECT p.id AS pago_id, p.cobro_id, c.deuda_id, p.monto_centavos, p.transaccion_id, p.creado, d.cliente, d.concepto
            FROM pagos p JOIN cobros c ON c.id = p.cobro_id JOIN deudas d ON d.id = c.deuda_id WHERE 1 = 1' . $donde . $this->n('c.') . ' ORDER BY p.creado DESC, p.id DESC LIMIT ' . self::limite($f, 500), $p)->fetchAll();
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
