-- Entrar con Google (opcional; ejecutar despues de *-multinegocio.sql). Sin esta columna PagitOS funciona igual
-- y el boton "Continuar con Google" no aparece. google_sub es el id permanente de la cuenta de Google ("sub").
ALTER TABLE negocios ADD COLUMN google_sub VARCHAR(255) NULL;
CREATE UNIQUE INDEX negocios_google_uq ON negocios (google_sub);
