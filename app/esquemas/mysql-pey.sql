-- Cambios para pey (ejecutar una vez, despues del esquema base)
ALTER TABLE cobros ADD COLUMN qr_imagen MEDIUMTEXT NULL;
ALTER TABLE cobros ADD COLUMN expira BIGINT NULL;
CREATE TABLE pagos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  cobro_id INT NOT NULL,
  transaccion_id VARCHAR(40) NOT NULL UNIQUE,
  monto_centavos INT NOT NULL,
  creado TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (cobro_id) REFERENCES cobros(id)
);
