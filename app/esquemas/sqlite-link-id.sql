-- QR y link en un mismo cobro (ejecutar despues de *-link.sql)
ALTER TABLE cobros ADD COLUMN link_id VARCHAR(40) NULL;
CREATE INDEX cobros_link_idx ON cobros (link_id);
