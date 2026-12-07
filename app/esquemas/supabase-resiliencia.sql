-- Resiliencia (ejecutar una vez, despues de *-link-id.sql). Vencimiento: se reutiliza cobros.expira (epoch).
ALTER TABLE cobros ADD COLUMN idempotency_key VARCHAR(36) NULL;
ALTER TABLE cobros ADD COLUMN pago_tardio SMALLINT NOT NULL DEFAULT 0;
CREATE UNIQUE INDEX cobros_idempotency_uq ON cobros (idempotency_key);
CREATE INDEX cobros_estado_expira_idx ON cobros (estado, expira);
