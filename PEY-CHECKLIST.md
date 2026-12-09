# Cobros CoDi reales con pey: lista de verificación

Objetivo: que el primer cobro real funcione a la primera en cuanto pey active la cuenta CoDi del equipo,
y tener un plan B documentado si no llega antes del cierre (12 dic, 23:59 hora del centro).

Fuente: documentación pública de pey (docs.pey.mx, revisada el 7 dic 2026).

## 1. Lo que dice pey y cómo está PagitOS

| Tema | pey (docs) | PagitOS | Estado |
|---|---|---|---|
| URL de la API | Solo `https://api.pey.mx` (producción). El ambiente de pruebas dice "próximamente". | `PEY_URL` por defecto `https://api.pey.mx` | ✅ |
| Autenticación | `Authorization: Bearer <API_KEY>` | Igual; se agregó `Accept: application/json` | ✅ |
| `POST /codi/qr` | `amount`, `concept`, `expiration` (mínimo 360 s), `numRef` (1 a 7 dígitos), `metadata`. Responde 201 con `id` (IDC) y `qrString`. | Manda los mismos campos; QR de 600 s; `numRef` = id del cobro mod 10,000,000 | ✅ |
| `POST /payment-link/create` | `amount`, `successUrl`, `backUrl` (https), `clientReferenceId`, `metadata`. Responde 200 con `id` y `url`. | Igual; acepta 200 y 201 | ✅ |
| Firma del webhook | Standard Webhooks: cabeceras `webhook-id`, `webhook-timestamp`, `webhook-signature`; HMAC-SHA256 de `id.timestamp.cuerpo` con el secreto sin `whsec_` en base64; tolerancia de 5 min | `Pey::firmaValida` hace exactamente eso con el cuerpo crudo | ✅ |
| `codi.qr.payment_received` | `codiQrId`, `transactionId`, `amount` (número). Un QR se puede pagar más de una vez antes de vencer: un evento por pago. | Busca el cobro por `codiQrId`; no repite abonos por `transactionId`; si pagan de más, el excedente no se abona y queda en `error_log` | ✅ |
| `payment_link.status_updated` | `status` en `PROCESSING`, `PARTIAL` o `PAID`; `transactions[]` con `amountBreakdown.base` | Abona solo con `PAID`, el monto `base` (sin comisión ni propina). Ahora acepta `paid` en minúsculas también. | ✅ (ajustado) |
| Un webhook por API key | Se registra en portal.pey.mx → Developer → engrane de la llave. El secreto se muestra una sola vez. | Una sola URL: `/webhook.php` | ✅ |
| Cuenta CoDi | Registrar la CLABE con Banxico tarda **5 días hábiles** | Es la espera actual del equipo | ⏳ |

Diferencias que quedan, sin cambio de código:
- pey no documenta un botón de "enviar evento de prueba". Para probar el webhook usamos el diagnóstico (abajo).
- pey no documenta reintentos ni a qué códigos responde. PagitOS responde 204 si todo bien, 404 si la referencia no es
  de ningún cobro, 401 si la firma no cuadra, 500 si falla la base (para que pey reintente).
- `codi.pn.payment_received` (cobro push al celular) no se usa; PagitOS lo ignora con 204.

## 2. ¿Se puede probar hoy sin esperar los 5 días?

No hay sandbox. pey recomienda **probar en producción con montos mínimos ($0.01)** y ofrece una **cuenta bancaria de
pruebas** que se activa al instante mientras la tuya pasa por Banxico (está en la guía "Crear una API key").
Ojo: lo que se pague ahí **no se devuelve** y la cuenta no es del equipo. Sirve para comprobar QR + pago + webhook
de punta a punta con un centavo, pero **el cobro del video y de los jueces debe ir a la CLABE del equipo** (regla 7.3).
Antes de usarla, confirma con pey (soporte o el canal de la hackatón) que está bien para la llave de la hackatón.

## 3. Variables del `.env` (una carpeta arriba de `public_html`)

| Variable | Valor para cobros reales | Lo revisa el diagnóstico |
|---|---|---|
| `SIMULADO` | `"false"` | ✅ |
| `PEY_API_KEY` | La llave de **producción** de portal.pey.mx → Developer, ligada a la cuenta CoDi del equipo | ✅ formato, y en vivo si pey la acepta |
| `PEY_WEBHOOK_SECRET` | El `whsec_...` que muestra pey al crear el webhook | ✅ formato, y en vivo con un evento firmado |
| `PEY_URL` | Sin la línea, o `"https://api.pey.mx"` | ✅ |
| `PEY_NEGOCIOS_REALES` | `"1"` (solo el negocio del equipo) | ✅ |
| `PRINCIPAL_CORREO` | El correo del dueño del negocio 1 | ✅ |
| `APP_URL` | `"https://pagitos.chinobetoska.com"` | ✅ |
| `APP_KEY` | 32+ caracteres al azar | ✅ |
| `DEMO` / `DEBUG` | `"false"` | ✅ |

Además, en la base: el **negocio 1 en modo `real`** (pasa solo cuando el dueño entra con su correo y la clave de
`UI_PASSWORD_HASH`) y todos los esquemas de `app/esquemas/` importados (`mysql-resiliencia.sql`, `mysql-link.sql`,
`mysql-link-id.sql`, `mysql-multinegocio.sql` y `mysql-bitacora.sql` agregan las columnas que se revisan).
El diagnóstico revisa las dos cosas y, si falta una columna, dice qué archivo importar.

**URL del webhook a registrar en pey:** `https://pagitos.chinobetoska.com/webhook.php`

## 4. Diagnóstico (no crea cobros ni muestra secretos)

- **Web:** entra a PagitOS con la cuenta del negocio 1 → menú **Diagnóstico pey** (`/diagnostico.php`).
  A cualquier otra sesión le responde 404. El botón "Probar conexión" hace una consulta de solo lectura a pey
  (dice si acepta la llave y si el reloj del servidor está bien) y se manda a sí mismo un evento firmado
  `pagitos.diagnostico` a `/webhook.php`, que responde 204 y lo ignora.
- **Terminal (SSH):** `php app/diagnostico.php` o `php app/diagnostico.php --red`. Sale con código 0 si está listo.
- **Desde tu compu**, el webhook sin firma debe dar 401:
  `curl -i -X POST https://pagitos.chinobetoska.com/webhook.php -d '{}'`

De las llaves solo muestra si están, su formato y cuántos caracteres tienen. También lista los últimos webhooks
rechazados (401 por firma, 404 por referencia desconocida) para ver si pey está llegando.

## 5. El día que pey active la cuenta (15 minutos)

1. Portal de pey: crea (o revisa) la API key de producción ligada a la cuenta CoDi del equipo y registra el webhook
   con la URL de arriba. Copia el secreto.
2. `.env`: pega `PEY_API_KEY` y `PEY_WEBHOOK_SECRET`, pon `SIMULADO="false"`.
3. Abre **Diagnóstico pey** → "Probar conexión". Todo en ✅ y el letrero "Listo para cobros CoDi reales".
4. Crea una deuda de **$1** a un cliente de prueba, genera el cobro y págalo con CoDi desde tu banco.
5. En segundos pasa a **Pagado** (la pantalla consulta el estado sola). En el portal de pey, el envío al webhook debe
   tener respuesta 204. Si no cambia: abre el diagnóstico y mira "Últimos webhooks sin cobro".
6. **Graba el video** con ese mismo flujo y anota el folio del recibo para la entrega.

## 6. Plan B si pey no activa la cuenta antes del 12 dic

El reglamento (6.2 y 6.3) dice que un cobro simulado o prometido **no cuenta**, así que el plan B no lo reemplaza:
es para entregar algo que se pueda evaluar y dejar constancia de que el equipo hizo su parte.

1. **Lo más fuerte:** cobro real de $0.01 con la cuenta de pruebas de pey (sección 2), si pey confirma que se vale.
   Es producción real: QR CoDi real, pago real, webhook firmado real. Se graba igual que el plan A.
2. **Si tampoco:** se entrega con `SIMULADO="false"` y la llave real configurada, el diagnóstico en verde hasta donde
   se pueda (llave aceptada, webhook propio 204) y el video muestra el flujo en simulado con la pantalla del
   diagnóstico y la fecha de la solicitud a pey.
3. Guardar evidencia: captura del correo o ticket de la solicitud a pey con fecha, y del portal mostrando la cuenta
   "en registro con Banxico".

Borrador completo en `ENTREGA.md` (llenar los `[...]`). Texto para el punto 2:

> **Estado de la integración con pey.** PagitOS genera cobros CoDi por QR (`POST /codi/qr`) y link de pago
> (`POST /payment-link/create`) en la API de producción de pey, y registra el pago con el webhook firmado
> (`codi.qr.payment_received` y `payment_link.status_updated`, verificación Standard Webhooks). Solicitamos la
> activación de la cuenta CoDi el [FECHA]; pey indica 5 días hábiles para el registro con Banxico y al cierre seguía
> en proceso ([evidencia]). La llave de producción y el webhook ya están configurados y verificados con el
> diagnóstico de `/diagnostico.php`. En cuanto la cuenta se active, el primer cobro real funciona sin cambiar código.
