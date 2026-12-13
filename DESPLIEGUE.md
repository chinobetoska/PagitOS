# Publicar PagitOS en Hostinger y hacer un cobro real con pey

Guia corta. Requisitos: plan de Hostinger con PHP 8.1 o mas, extensiones `curl`, `pdo_mysql`
(y `pdo_sqlite` para la demo), dominio con SSL activo y llaves de pey (API key y secreto del webhook).

## 1. Conectar el repo (despliegue desde GitHub)
1. hPanel → Sitios web → tu dominio → **Avanzado → Git**.
2. Si el repo es privado: copia la **clave SSH** que muestra Hostinger y agregala en GitHub
   (repo → Settings → Deploy keys, solo lectura). Usa la URL SSH: `git@github.com:chinobetoska/PagitOS.git`.
3. Rama `main`, directorio vacio (instala en `public_html`, que debe estar vacia). Pulsa **Crear**.
4. Despliegue automatico: en la misma pantalla activa **Auto Deployment**, copia la URL del webhook
   y agregala en GitHub (repo → Settings → Webhooks, tipo `application/json`, evento *push*).
   Desde ahi cada merge a `main` se publica solo.

## 2. Base de datos
1. hPanel → Bases de datos → **MySQL**: crea base y usuario.
2. phpMyAdmin → importa en este orden: `mysql.sql`, `mysql-pey.sql`, `mysql-multinegocio.sql`,
   `mysql-link.sql`, `mysql-link-id.sql`, `mysql-resiliencia.sql`, `mysql-bitacora.sql` (estan en `app/esquemas/` del repo; descargalos de GitHub).
   Opcional, una sola vez: `mysql-clientes.sql` activa el teléfono del cliente y la fecha límite (sin él la app funciona igual).
   Opcional, una sola vez: `mysql-google.sql` agrega la columna `google_sub` para **Entrar con Google** (ver sección 3b).

## 3b. Entrar con Google (opcional)
1. [Google Cloud Console](https://console.cloud.google.com/) → crea un proyecto → **APIs y servicios → Pantalla de consentimiento de OAuth**:
   tipo *Externo*, nombre "PagitOS", tu correo de soporte; permisos `openid`, `email` y `profile`. Publica la app (o agrega
   como *usuarios de prueba* los correos que la van a usar mientras esté en modo de prueba).
2. **Credenciales → Crear credenciales → ID de cliente de OAuth**, tipo *Aplicación web*:
   - Orígenes de JavaScript autorizados: `https://TU-DOMINIO`
   - URI de redireccionamiento autorizados: `https://TU-DOMINIO/google.php` (el **dominio real**, con https; no `localhost`)
3. En el `.env`: `GOOGLE_CLIENT_ID="..."` y `GOOGLE_CLIENT_SECRET="..."`. El secreto vive **solo** en el `.env`, nunca en el repo.
4. Importa `mysql-google.sql` en phpMyAdmin. `/diagnostico.php` muestra "Entrar con Google: activo" y la URI exacta que debe
   estar en Google Cloud. Sin estos pasos el botón simplemente no aparece y todo lo demás sigue igual.
5. Prueba: sal, toca **Continuar con Google**. Si tu correo ya tenía negocio, PagitOS pide tu clave **una sola vez** para
   vincularlo (así nadie entra a tu negocio solo por crear un Google con tu correo); después entras con un toque.

Si en tu computadora con Windows (XAMPP) curl falla con "SSL certificate problem", descarga `cacert.pem` de
https://curl.se/docs/caextract.html y pon su ruta en `CA_BUNDLE` del `.env`. En Hostinger no hace falta.

## 3. El `.env` (fuera de `public_html`)
Con el Administrador de archivos crea `.env` **una carpeta arriba** de `public_html`
(ej. `domains/TU-DOMINIO/.env`), copiando `.env.example`. Minimo:

```
BASE="mysql"
DB_DSN="mysql:host=localhost;dbname=TU_BASE;charset=utf8mb4"
DB_USER="..."  DB_PASS="..."          # una variable por linea
APP_URL="https://TU-DOMINIO"
APP_KEY="32+ caracteres al azar"
UI_PASSWORD_HASH='$2y$...'            # php -r 'echo password_hash("tu-clave", PASSWORD_DEFAULT);'
MCP_TOKEN="otro valor al azar"
PEY_API_KEY="..."
PEY_WEBHOOK_SECRET="whsec_..."
SIMULADO="true"                       # primero en simulado; se cambia en el paso 6
```

`PEY_URL` es opcional (por defecto `https://api.pey.mx`). Si pey te dio otra URL para la llave de prueba, ponla aqui.

## 4. Comprobar que el sitio responde y esta cerrado
- `https://TU-DOMINIO/` muestra la pantalla de entrada; entra con tu clave.
- Deben responder **403**: `/app/config.php`, `/.env.example`, `/README.md`, `/.git/HEAD`.
- `curl -i -X POST https://TU-DOMINIO/webhook.php -d '{}'` debe responder **401** (firma invalida).
  Si responde 503, el `.env` no se esta leyendo (revisa la ruta).

## 5. Webhook en pey
En el panel de pey registra `https://TU-DOMINIO/webhook.php` con los eventos
`codi.qr.payment_received` y `payment_link.status_updated`. Copia el secreto (`whsec_...`)
a `PEY_WEBHOOK_SECRET`. pey no tiene boton de evento de prueba: el diagnostico se manda uno firmado a si mismo y debe dar 204.

## 6. Cobro real pequeño
Antes: abre **Diagnóstico pey** (`/diagnostico.php`, ver `PEY-CHECKLIST.md`) y deja todo en verde.
1. Cambia `SIMULADO="false"` en el `.env`.
2. En la pantalla crea un cliente de prueba con una deuda de **$10**.
3. Genera un cobro por $10: debe salir el QR CoDi y el link de pago.
   Si sale "pey no pudo crear el cobro (HTTP ...)", el detalle queda en el `error_log` de Hostinger.
4. Paga el QR desde la app de tu banco (CoDi) o abre el link.
5. En segundos el cobro debe pasar a **Pagado** y la deuda bajar a $0. Revisa en el panel de pey
   que el envio al webhook tenga respuesta 204.
6. Abre "Enviar comprobante por WhatsApp" y verifica que el recibo muestre la referencia de pey.

Si el pago se ve en pey pero no en PagitOS:
- 401: el secreto no coincide o la hora del servidor esta desfasada mas de 5 min.
- 404: pey mando una referencia que no corresponde al id guardado del QR o del link.
- 500: error de base; ver `error_log`.

Al terminar, deja `SIMULADO="false"` y `DEMO="false"` (o sin la linea DEMO): los jueces deben ver cobros CoDi reales.
