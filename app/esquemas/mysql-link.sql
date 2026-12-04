-- Links de pago (ejecutar una vez, despues de los esquemas anteriores)
ALTER TABLE cobros ADD COLUMN link_url VARCHAR(255) NULL;
