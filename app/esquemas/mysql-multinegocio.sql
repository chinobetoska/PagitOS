-- Fase 1 multinegocio (ejecutar despues de mysql.sql y mysql-pey.sql). Respalda antes.
CREATE TABLE negocios (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(100) NOT NULL,
  correo VARCHAR(190) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  modo VARCHAR(20) NOT NULL DEFAULT 'simulado',
  bank_account_id VARCHAR(40) NULL,
  codi_status VARCHAR(20) NULL,
  creado TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
-- Negocio 1 recibe los datos que ya existen. Sin clave: nadie puede entrar con el hasta que se le asigne una.
INSERT INTO negocios (id, nombre, correo, password_hash) VALUES (1, 'Negocio principal', 'pendiente@pagitos.local', '');

CREATE TABLE tokens_mcp (
  id INT AUTO_INCREMENT PRIMARY KEY,
  negocio_id INT NOT NULL,
  nombre VARCHAR(100) NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  creado TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  ultimo_uso TIMESTAMP NULL,
  revocado SMALLINT NOT NULL DEFAULT 0,
  FOREIGN KEY (negocio_id) REFERENCES negocios(id)
);
CREATE TABLE intentos_login (
  id INT AUTO_INCREMENT PRIMARY KEY,
  clave VARCHAR(190) NOT NULL,
  momento BIGINT NOT NULL
);
CREATE INDEX intentos_clave_idx ON intentos_login (clave, momento);

-- DEFAULT 1 mantiene funcionando el codigo actual; la Fase 2 lo quita.
ALTER TABLE deudas ADD COLUMN negocio_id INT NOT NULL DEFAULT 1, ADD CONSTRAINT deudas_negocio_fk FOREIGN KEY (negocio_id) REFERENCES negocios(id);
ALTER TABLE cobros ADD COLUMN negocio_id INT NOT NULL DEFAULT 1, ADD CONSTRAINT cobros_negocio_fk FOREIGN KEY (negocio_id) REFERENCES negocios(id);
CREATE INDEX deudas_negocio_idx ON deudas (negocio_id);
CREATE INDEX cobros_negocio_idx ON cobros (negocio_id);
CREATE UNIQUE INDEX cobros_referencia_uq ON cobros (referencia);
