-- Opcional: telefono del cliente y fecha limite de pago en cada deuda.
-- Sin estas columnas PagitOS funciona igual; solo esconde esos dos campos.
ALTER TABLE deudas ADD COLUMN telefono VARCHAR(20) NULL;
ALTER TABLE deudas ADD COLUMN vence DATE NULL;
