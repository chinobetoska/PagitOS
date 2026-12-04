-- Fase 1 multinegocio (ejecutar despues de sqlite.sql y sqlite-pey.sql).
CREATE TABLE negocios (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  nombre VARCHAR(100) NOT NULL,
  correo VARCHAR(190) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  modo VARCHAR(20) NOT NULL DEFAULT 'simulado',
  bank_account_id VARCHAR(40) NULL,
  codi_status VARCHAR(20) NULL,
  creado TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
INSERT INTO negocios (id, nombre, correo, password_hash) VALUES (1, 'Negocio principal', 'pendiente@pagitos.local', '');

CREATE TABLE tokens_mcp (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  negocio_id INT NOT NULL,
  nombre VARCHAR(100) NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  creado TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  ultimo_uso TIMESTAMP NULL,
  revocado SMALLINT NOT NULL DEFAULT 0,
  FOREIGN KEY (negocio_id) REFERENCES negocios(id)
);
CREATE TABLE intentos_login (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  clave VARCHAR(190) NOT NULL,
  momento BIGINT NOT NULL
);
CREATE INDEX intentos_clave_idx ON intentos_login (clave, momento);

-- SQLite no permite agregar la llave foranea con ALTER; solo pruebas locales.
ALTER TABLE deudas ADD COLUMN negocio_id INT NOT NULL DEFAULT 1;
ALTER TABLE cobros ADD COLUMN negocio_id INT NOT NULL DEFAULT 1;
CREATE INDEX deudas_negocio_idx ON deudas (negocio_id);
CREATE INDEX cobros_negocio_idx ON cobros (negocio_id);
CREATE UNIQUE INDEX cobros_referencia_uq ON cobros (referencia);
