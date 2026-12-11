<?php
// CUENTAS para MySQL, PostgreSQL (Supabase) y SQLite. Usa las tablas de *-multinegocio.sql.
require_once __DIR__ . '/Cuentas.php';

class CuentasSql implements Cuentas {
    public function __construct(private PDO $db) {}

    private function q(string $sql, array $p = []): PDOStatement {
        $s = $this->db->prepare($sql);
        $s->execute($p);
        return $s;
    }

    public function negocio(int $id): ?array {
        return $this->q('SELECT id, nombre, correo, modo FROM negocios WHERE id = ?', [$id])->fetch() ?: null;
    }
    public function negocioPorCorreo(string $correo): ?array {
        return $this->q('SELECT id, nombre, correo, modo, password_hash FROM negocios WHERE correo = ?', [$correo])->fetch() ?: null;
    }
    public function actualizarNegocio(int $id, string $nombre, string $correo, ?string $hash): void {
        if ($hash === null) $this->q('UPDATE negocios SET nombre = ?, correo = ? WHERE id = ?', [$nombre, $correo, $id]);
        else $this->q('UPDATE negocios SET nombre = ?, correo = ?, password_hash = ? WHERE id = ?', [$nombre, $correo, $hash, $id]);
    }
    public function crearNegocio(string $nombre, string $correo, string $hash): int {
        $this->q("INSERT INTO negocios (nombre, correo, password_hash, modo) VALUES (?,?,?,'simulado')", [$nombre, $correo, $hash]);
        return (int)$this->db->lastInsertId();
    }
    public function reclamarPrincipal(string $nombre, string $correo, string $hash): bool {
        // Conserva el modo de antes (cobros reales si SIMULADO=false): era el unico negocio
        return $this->q("UPDATE negocios SET nombre = ?, correo = ?, password_hash = ?, modo = 'real'
            WHERE id = 1 AND correo = ? AND password_hash = ''", [$nombre, $correo, $hash, self::PENDIENTE])->rowCount() === 1;
    }
    public function intentos(string $clave, int $desde): int {
        return (int)$this->q('SELECT COUNT(*) FROM intentos_login WHERE clave = ? AND momento > ?', [$clave, $desde])->fetchColumn();
    }
    public function registrarIntento(string $clave): void {
        $this->q('DELETE FROM intentos_login WHERE momento < ?', [time() - 86400]);
        $this->q('INSERT INTO intentos_login (clave, momento) VALUES (?,?)', [$clave, time()]);
    }
    public function borrarIntentos(string $clave): void {
        $this->q('DELETE FROM intentos_login WHERE clave = ?', [$clave]);
    }
    public function crearToken(int $negocioId, string $nombre, string $hash): int {
        $this->q('INSERT INTO tokens_mcp (negocio_id, nombre, token_hash) VALUES (?,?,?)', [$negocioId, $nombre, $hash]);
        return (int)$this->db->lastInsertId();
    }
    public function negocioPorToken(string $hash): ?int {
        $id = $this->q('SELECT negocio_id FROM tokens_mcp WHERE token_hash = ? AND revocado = 0', [$hash])->fetchColumn();
        if ($id === false) return null;
        $this->q('UPDATE tokens_mcp SET ultimo_uso = CURRENT_TIMESTAMP WHERE token_hash = ?', [$hash]);
        return (int)$id;
    }
    public function tokens(int $negocioId): array {
        return $this->q('SELECT id, nombre, creado, ultimo_uso FROM tokens_mcp WHERE negocio_id = ? AND revocado = 0 ORDER BY id DESC', [$negocioId])->fetchAll();
    }
    public function revocarToken(int $negocioId, int $id): bool {
        return $this->q('UPDATE tokens_mcp SET revocado = 1 WHERE id = ? AND negocio_id = ? AND revocado = 0', [$id, $negocioId])->rowCount() === 1;
    }
    private ?bool $google = null;
    public function googleDisponible(): bool {
        if ($this->google === null) {
            try { $this->q('SELECT google_sub FROM negocios WHERE 1 = 0'); $this->google = true; }
            catch (PDOException) { $this->google = false; }
        }
        return $this->google;
    }
    public function negocioPorGoogle(string $sub): ?array {
        return $this->q('SELECT id, nombre, correo, modo FROM negocios WHERE google_sub = ?', [$sub])->fetch() ?: null;
    }
    public function googleDe(int $id): ?string {
        if (!$this->googleDisponible()) return null;
        $s = $this->q('SELECT google_sub FROM negocios WHERE id = ?', [$id])->fetchColumn();
        return is_string($s) && $s !== '' ? $s : null;
    }
    public function vincularGoogle(int $id, string $sub): bool {
        return $this->q('UPDATE negocios SET google_sub = ? WHERE id = ? AND google_sub IS NULL', [$sub, $id])->rowCount() === 1;
    }
    public function crearNegocioGoogle(string $nombre, string $correo, string $sub): int {
        // Sin clave (password_hash vacio): solo entra con Google hasta que ponga una en Ajustes
        $this->q("INSERT INTO negocios (nombre, correo, password_hash, modo, google_sub) VALUES (?,?,'','simulado',?)", [$nombre, $correo, $sub]);
        return (int)$this->db->lastInsertId();
    }
}
