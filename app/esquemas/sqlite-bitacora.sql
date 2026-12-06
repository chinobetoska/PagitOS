-- Bitacora de auditoria por cobro y deuda. Idempotente: la app la crea sola si falta (RepositorioSql::asegurarBitacora).
-- Sin llaves foraneas: la traza sobrevive al borrar una deuda y admite eventos sin cobro (webhook rechazado).
CREATE TABLE IF NOT EXISTS bitacora (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  cobro_id INT NULL,
  deuda_id INT NULL,
  evento VARCHAR(40) NOT NULL,
  estado_de VARCHAR(20) NULL,
  estado_a VARCHAR(20) NULL,
  monto_centavos INT NULL,
  detalle TEXT NULL,
  momento BIGINT NOT NULL
);
CREATE INDEX IF NOT EXISTS bitacora_cobro_idx ON bitacora (cobro_id, id);
CREATE INDEX IF NOT EXISTS bitacora_deuda_idx ON bitacora (deuda_id, id);
