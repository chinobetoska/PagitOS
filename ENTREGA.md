# Entrega Hackatón México 2026 · PagitOS (equipo Ajolodevs)

Textos listos para copiar al Portal. Lo marcado **[PENDIENTE]** solo existirá cuando pey autorice
el ambiente productivo (unos 5 días hábiles desde la solicitud) y hagamos el primer cobro CoDi real.
No afirmes en el Portal nada marcado así hasta tenerlo.

Fechas (UTC−6): **10 dic 23:59** cierre de postulación e inscripción a bounties ·
**12 dic 23:59** cierre de entregas (todo queda congelado) · 14 dic resultados.

Checklist del Portal (falta uno = no entregado):

- [ ] 1. Descripción (máx. 500 palabras) → sección 1
- [ ] 2. Demo pública con credenciales de prueba → sección 2 **[PENDIENTE: cuenta de jueces]**
- [ ] 3. Video (máx. 3 min) con un cobro CoDi completo → sección 3 **[PENDIENTE: grabarlo con cobro real]**
- [ ] 4. Repositorio: https://github.com/chinobetoska/PagitOS
- [ ] 5. Declaración de componentes previos y de terceros → sección 5
- [ ] 6. Instrucciones de prueba (máx. 1000 palabras) → sección 2
- [ ] 7. Lista final de integrantes → sección 6 **[PENDIENTE: confirmar nombres con el Portal]**

---

## 1. Descripción (≈470 palabras; límite 500)

**PagitOS: la libreta de fiado que cobra sola con CoDi**

**El problema.** En México millones de tienditas, fondas y pequeños negocios fían. La deuda vive en
una libreta, el cobro depende de que el dueño se acuerde y se anime a pedirlo, y cuando el cliente
paga, nadie deja comprobante. Se pierde dinero y confianza.

**Qué hace.** PagitOS es una web móvil donde cualquier negocio se registra gratis con correo y clave,
anota quién le debe y cuánto, y cobra con un toque. Cada cobro genera un **QR CoDi** y un **link de
pago de pey**. El cliente paga desde la app de su banco; pey avisa a PagitOS por **webhook**, la deuda
baja sola (pagos parciales incluidos) y el negocio comparte por WhatsApp un **comprobante** con monto,
fecha, folio y la referencia de pey. También manda recordatorios de saldo por WhatsApp.

Además, PagitOS es un **servidor MCP**: el dueño conecta su negocio a Claude (claude.ai o la app del
celular, con OAuth) y puede decir "anota que Don Juan me debe 80 pesos de refrescos" o "prepárale
un cobro". Por seguridad, la IA solo prepara: el cobro real siempre lo confirma una persona en la pantalla.

**Cómo usa la API de pey.**
- `POST /codi/qr`: crea el Mensaje de Cobro CoDi con monto, concepto, referencia numérica, vigencia de
  10 minutos y metadata con nuestro id de cobro. Pedimos `qrString` y dibujamos el QR en el navegador,
  así la página es ligera en celulares.
- `POST /payment-link/create`: crea un link de pago (vigente 24 h) con `clientReferenceId`, metadata y
  URLs de regreso firmadas, para el cliente que no tiene el QR enfrente.
- **Webhooks** `codi.qr.payment_received` y `payment_link.status_updated`: verificamos la firma
  (Standard Webhooks, HMAC-SHA256, tolerancia de 5 min), registramos cada transacción una sola vez
  aunque pey reintente (idempotencia por `transactionId`), abonamos el monto base y respondemos 204.
- El saldo de la deuda se **aparta** mientras el cobro está vivo, para no cobrar dos veces lo mismo; si
  el cliente paga un QR ya cancelado, el pago se abona igual.

**Cómo está hecho.** PHP 8 sin framework, desplegado en Hostinger desde GitHub. La capa de datos es
intercambiable con un interruptor en el `.env`: MySQL, Supabase (Postgres), SQLite o MongoDB, con
script de migración entre ellas. Multinegocio real: cada negocio ve solo sus deudas, cobros y tokens
MCP. Comprobantes firmados con HMAC, freno a fuerza bruta y secretos fuera de la carpeta pública.

**Impacto.** Llevamos CoDi, que ya está en la app de todos los bancos, al fiado del día a día. El dueño
no necesita terminal ni saber de tecnología: cobra con su celular y su cliente recibe un comprobante formal.

Estado: integración completa en código y probada contra la API de pey en ambiente de pruebas.
**[PENDIENTE]** cobro CoDi real en ambiente productivo (solicitado a pey; autorización en curso).
Cuando exista, cambiar esta última línea por: "Probado con cobros CoDi reales en producción".

---

## 2. Instrucciones de prueba (≈720 palabras con notas internas; límite 1000)

**Demo pública:** https://pagitos.chinobetoska.com (sin invitación; funciona en celular y computadora).

**Credenciales de prueba para el Jurado [PENDIENTE]:**
- Correo: `[PENDIENTE]` · Clave: `[PENDIENTE]`
- Esta cuenta está en modo real y cobra a la cuenta de pey del propio equipo (titular de las
  credenciales). Los montos de prueba son de $1 a $10 MXN.

> Nota interna (borrar antes de entregar): crear la cuenta con "Regístralo gratis", luego en phpMyAdmin
> `UPDATE negocios SET modo = 'real' WHERE id = N`. Precargar 2–3 clientes con deudas pequeñas.
> No usar el demo simulado (`DEMO`): el reglamento exige cobros reales.

### A. Cobro CoDi completo (5 minutos)
1. Entra a la demo con las credenciales de arriba.
2. En **Deudas**, elige un cliente (o crea uno: nombre, concepto y monto, por ejemplo $5).
3. Pulsa **Cobrar**, deja el monto completo o escribe un abono parcial y confirma.
4. PagitOS llama a la API de pey y muestra:
   - el **QR CoDi** (vigencia 10 minutos), y
   - el **link de pago de pey** (vigencia 24 horas), con botones para copiarlo o compartirlo por WhatsApp.
5. Escanea el QR con la app de tu banco (opción CoDi / "Cobrar y pagar con QR") y paga. Si no
   quieres usar tu banco, abre el link de pago.
6. En segundos pey avisa por webhook. Actualiza la pantalla del cobro: aparece **Pagado** y la deuda
   baja por el monto pagado.
7. Pulsa **Enviar comprobante por WhatsApp**. Abre el link del comprobante: muestra negocio, monto,
   fecha, folio, **referencia de pey** y saldo restante. El link está firmado; si cambias un carácter,
   deja de funcionar.

¿Prefieres no pagar? Los pasos 1 a 4 ya muestran un QR CoDi real generado por la API de pey; el video
muestra los pasos 5 a 7 con un pago real.

### B. Pagos parciales y cobros simultáneos
1. A una deuda de $10, genera un cobro de $4. Mientras está pendiente, el saldo disponible es $6:
   PagitOS aparta lo que ya se está cobrando para no cobrar dos veces lo mismo.
2. Paga el cobro de $4: la deuda queda en $6.
3. Si cancelas un cobro pendiente, el saldo se libera. Si el cliente aun así paga el QR viejo, el pago
   se abona igual (no se pierde dinero).

### C. Recordatorios por WhatsApp
En cualquier deuda, **Recordar por WhatsApp** abre WhatsApp con un mensaje listo que incluye el
nombre del negocio y el saldo. Tú eliges el contacto; PagitOS no guarda teléfonos.

### D. Registro abierto (multinegocio)
1. Cierra sesión y pulsa **Regístralo gratis**. Crea un negocio con tu correo.
2. Verás un negocio vacío: cada negocio solo ve sus propias deudas, cobros y comprobantes.
3. Los negocios nuevos nacen en **modo de prueba** (cobros simulados, sin mover dinero). Lo hacemos así
   porque el reglamento prohíbe cobrar a favor de terceros con nuestras credenciales de pey; un negocio
   pasa a cobros reales cuando tiene sus propias credenciales.

### E. PagitOS dentro de Claude (servidor MCP)
1. En claude.ai (navegador): Configuración → Conectores → **Agregar conector personalizado**.
2. URL: `https://pagitos.chinobetoska.com/mcp.php`.
3. Se abre una pantalla de PagitOS: entra con las credenciales de prueba y pulsa **Permitir** (OAuth).
4. En un chat, prueba:
   - "Anota que Lupita me debe 30 pesos de tortillas."
   - "¿Cuánto me debe Lupita?"
   - "Prepárale un cobro por 10 pesos."
5. Claude registra y consulta, y prepara el cobro, pero no lo dispara: en modo real el cobro se
   confirma en la pantalla de PagitOS. Es una decisión de seguridad para que una IA nunca mueva
   dinero sin que una persona lo vea.

Herramientas MCP: `registrar_deuda`, `consultar_deuda`, `preparar_cobro`, `confirmar_cobro`,
`consultar_cobro`.

### F. Para revisores técnicos
- Código: https://github.com/chinobetoska/PagitOS
- Cliente de pey: `app/pey/Pey.php` (QR CoDi, link de pago, verificación de firma).
- Webhook: `webhook.php` (firma Standard Webhooks, idempotencia por `transactionId`, 204/401/404).
- Lógica de cobros: `app/tools.php` (apartar saldo, pagos parciales, cancelación).
- Capa de datos intercambiable: `app/conexion/`, `app/datos/` (MySQL, Supabase, SQLite, MongoDB).
- Pruebas de la capa de datos: `php app/probar-base.php sqlite` recorre deuda, cobro, pago, webhook
  repetido, comprobante y borrado.
- Seguridad: `/app/config.php` y `/.env.example` responden 403; un POST sin firma a `/webhook.php`
  responde 401.

Si algo falla durante la evaluación: `[PENDIENTE: correo o teléfono de contacto del equipo]`.

---

## 3. Guion del video (máx. 3:00)

Grabar en celular (pantalla) + una toma del celular que paga. Sin edición profesional.
Requisito: **cobro CoDi real** de punta a punta. **[PENDIENTE: grabar cuando pey autorice producción.]**

| Tiempo | En pantalla | Voz |
|---|---|---|
| 0:00–0:15 | Libreta de fiado real, luego logo de PagitOS | "En México casi todas las tienditas fían. La deuda vive en una libreta y cobrarla da pena. PagitOS la convierte en cobros CoDi." |
| 0:15–0:35 | Entrar a PagitOS en el celular; lista de deudas | "Cualquier negocio se registra gratis. Aquí veo quién me debe y cuánto. Don Juan me debe 10 pesos." |
| 0:35–1:00 | Pulsar Cobrar → confirmar $10 → aparece QR CoDi y link | "Pulso Cobrar. PagitOS le pide a la API de pey un Mensaje de Cobro CoDi y un link de pago. El QR vive 10 minutos; el link, 24 horas." |
| 1:00–1:35 | Segundo celular: app del banco escanea el QR y paga **[PENDIENTE: banco y monto reales]** | "Don Juan escanea con la app de su banco. Sin comisión, sin terminal." |
| 1:35–1:55 | Actualizar PagitOS: el cobro aparece **Pagado**; deuda en $0. Inserto: panel de pey con el webhook entregado (respuesta 204) **[PENDIENTE: captura]** | "En segundos pey nos avisa por webhook firmado. PagitOS verifica la firma, abona el pago una sola vez y la deuda queda en cero." |
| 1:55–2:15 | Enviar comprobante por WhatsApp → abrir el recibo con referencia de pey | "Le mando su comprobante por WhatsApp: monto, fecha, folio y referencia de pey. Firmado, no se puede falsificar." |
| 2:15–2:40 | claude.ai con el conector: "Anota que Lupita me debe 30 pesos" / "Prepárale un cobro" | "Y si prefiero hablar: PagitOS es un servidor MCP. Claude anota y prepara cobros, pero el dinero solo se mueve cuando yo confirmo." |
| 2:40–3:00 | Diagrama simple: Negocio → PagitOS → pey (QR/link) → banco → webhook → comprobante. Cierre con URL | "CoDi y pey, llevados al fiado de todos los días. PagitOS, del equipo Ajolodevs. Pruébalo en pagitos.chinobetoska.com." |

Consejos: mostrar el reloj del celular para que se vea que es en vivo; no cortar entre el pago y el
"Pagado"; no mostrar llaves, `.env` ni datos bancarios completos.

---

## 4. Texto de inscripción al bounty (cierra **10 dic 23:59**)

**[PENDIENTE]** nombre del bounty, patrocinador y monto según el Documento de Premios. Revisar que la
especificación y los criterios de validación coincidan con lo de abajo antes de inscribir.

> Ojo: el entregable del bounty (plugin de WordPress + backend en AWS) **todavía no existe**; el plan es
> construirlo después de cerrar PagitOS. Inscribirse obliga a entregarlo completo (código,
> documentación, activos e instrucciones) y a ceder sus derechos si ganamos. Se puede renunciar sin
> penalidad antes de firmar la cesión.

**Texto propuesto:**

> **PagitOS para WordPress: cobros CoDi con pey en cualquier sitio WordPress.**
> Entregable separable: un plugin de WordPress que agrega cobros CoDi (QR y link de pago de pey) a
> cualquier sitio, con un backend propio en AWS que crea los cobros con la API de pey, recibe y
> verifica los webhooks firmados y devuelve al sitio el estado del pago y el comprobante.
> El entregable se construye como componente independiente de PagitOS. La cesión cubre solo el plugin
> y su backend; no incluye la aplicación PagitOS, su servidor MCP ni su capa de datos, que declaramos
> como componentes previos. Componentes de terceros: los que se declaren en el repositorio del
> entregable **[PENDIENTE]**.
> Entregaremos código, documentación de instalación, activos e instrucciones de prueba.

---

## 5. Declaración de componentes previos y de terceros

- **Terceros:**
  - *QR Code Generator for JavaScript* (Kazuhiko Arase, licencia MIT), en `assets/qrcode.js`, para
    dibujar el QR CoDi en el navegador.
  - API de **pey** (CoDi y links de pago), servicio del patrocinador.
  - Infraestructura: Hostinger (hosting PHP y MySQL); opcionales Supabase y MongoDB Atlas.
  - PHP y sus extensiones (PDO, curl, mongodb), sin librerías de Composer.
  - Claude (Anthropic) como cliente del servidor MCP; no se incluye código de Anthropic.
- **Componentes previos:** ninguno. Todo el código de PagitOS se escribió durante el periodo de
  construcción **[PENDIENTE: confirmar; el repo se creó el 3 dic 2026]**.
- Herramientas de asistencia: parte del código y la documentación se escribió con ayuda de Claude Code.
  **[PENDIENTE: confirmar si el Portal pide declararlo]**

---

## 6. Integrantes (debe coincidir con el Portal)

Equipo **Ajolodevs** **[PENDIENTE: nombres completos tal como aparecen en el Portal]**:
- Roberto (chinobetoska), representante
- Dylan (dylanogx-prg)
- [PENDIENTE] (STYLO-SZN)

---

## Antes de enviar (lista corta)

1. pey autoriza producción → `SIMULADO="false"`, webhook registrado, cobro real de $10 (ver `DESPLIEGUE.md`, paso 6).
2. Crear la cuenta de jueces en modo real y llenar las credenciales de la sección 2.
3. Grabar el video y subirlo (público o por enlace).
4. Quitar todas las marcas **[PENDIENTE]** y las notas internas.
5. Revisar conteo: descripción ≤ 500 palabras, instrucciones ≤ 1000.
6. Mantener la demo arriba al menos hasta el 31 de enero de 2027.
