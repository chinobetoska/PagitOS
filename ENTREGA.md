# PagitOS: entrega de la hackatón

> Borrador. Llena lo que está entre `[...]` antes de entregar y borra la sección que no aplique (A o B).
> Cierre: 12 dic 2026, 23:59 hora del centro.

## Qué es
PagitOS ayuda a un negocio pequeño a llevar quién le debe y a cobrar esas deudas con **CoDi a través de pey**,
desde una pantalla web o platicando con **Claude** (conector MCP).

- Registra deudas (cliente, concepto y monto) y las consulta por nombre o saldo.
- Cobra con QR CoDi (`POST /codi/qr`) y link de pago (`POST /payment-link/create`) en la API de producción de pey.
- Registra el pago al llegar el webhook firmado de pey (`codi.qr.payment_received` y `payment_link.status_updated`,
  verificación Standard Webhooks). No abona dos veces el mismo pago ni lo que se pague de más.
- Recordatorios y comprobantes por WhatsApp (el recibo es un link público firmado).
- Pagos en efectivo con su comprobante, ficha de cada cliente, historial con filtros, gráfica de lo cobrado
  en 7 días y descarga para Excel (CSV).
- Directorio de clientes, anular un pago en efectivo registrado por error y cierre de sesión tras 8 horas sin uso.
- Entrar y registrarse con Google (OpenID Connect con PKCE), con candado: un negocio existente pide su clave una vez para vincular Google.
- Editar deudas, teléfono del cliente (WhatsApp directo) y fecha límite con aviso de "venció".
- Recordatorio a todos los que deben: un mensaje de WhatsApp listo por cliente.
- Estado de cuenta para el cliente: una liga firmada donde ve su saldo y sus pagos, y paga con CoDi él mismo.
- Con Claude también se registran pagos en efectivo y se corrigen deudas.
- Varios negocios, cada uno con su cuenta; cada uno ve solo sus deudas y cobros. Ajustes de nombre, correo y clave.
- Se instala como app en el celular, funciona en modo oscuro y tiene página de "Sin conexión".
- Accesibilidad revisada con axe (WCAG 2 A/AA) en modo claro y oscuro.
- Con Claude (12 herramientas): registrar deudas, "¿cómo voy hoy?", historial de un cliente, cobros pendientes,
  texto de recordatorio y **preparar** cobros. En modo real Claude no cobra ni cancela: solo da el enlace y la
  persona confirma en la pantalla.

## Enlaces
- Sitio: https://pagitos.chinobetoska.com
- Conector para Claude: `https://pagitos.chinobetoska.com/mcp.php` (OAuth o token del menú "Claude")
- Video: [URL DEL VIDEO]
- Repositorio: https://github.com/chinobetoska/PagitOS

## Equipo
- [NOMBRE] - [ROL]
- [NOMBRE] - [ROL]

## Cómo probarlo
1. Entra al sitio y regístrate gratis (los negocios nuevos nacen en modo simulado) o usa la cuenta que les dimos: [CORREO].
2. Crea una deuda, genera el cobro y mira el QR CoDi y el link de pago.
3. En Claude agrega el conector de arriba y pide, por ejemplo: "¿Cómo voy hoy?", "¿Quién me debe más de 100 pesos?"
   o "Prepara un recordatorio para [CLIENTE]".
4. [Solo si dejan DEMO="true"] En la pantalla de entrada, "Probar demo" abre una tiendita ficticia propia de cada visitante
   (siempre simulada: no toca la base real ni pey).

Pruebas automáticas (no tocan el `.env` ni pey): `php app/probar-flujos.php` recorre registro, cobro, webhooks
válidos e inválidos, recibo, efectivo, reportes, ajustes, MCP y OAuth contra un pey falso. Pasan en SQLite y en
MariaDB 10.11 (la base de Hostinger); `php app/probar-base.php` prueba la capa de datos y `php app/simulador.php`
los casos borde del webhook. GitHub Actions corre todas en cada cambio, en SQLite y en MariaDB.

---

## A. Si el cobro real se hizo
**Cobro CoDi real con pey.**
- Fecha y hora: [FECHA HORA]
- Monto: $[MONTO]
- Folio del recibo en PagitOS: [FOLIO]
- Referencia de pey (IDC o transacción): [REFERENCIA]
- Cuenta que recibió el pago: CLABE del equipo terminación [XXXX] / cuenta de pruebas de pey (autorizada por pey el [FECHA])
- El webhook respondió 204 (captura del portal de pey: [ENLACE O ARCHIVO])

## B. Si pey no activó la cuenta a tiempo
**Estado de la integración con pey.** PagitOS genera cobros CoDi por QR (`POST /codi/qr`) y link de pago
(`POST /payment-link/create`) en la API de producción de pey, y registra el pago con el webhook firmado
(`codi.qr.payment_received` y `payment_link.status_updated`, verificación Standard Webhooks). Solicitamos la
activación de la cuenta CoDi el [FECHA]; pey indica 5 días hábiles para el registro con Banxico y al cierre seguía
en proceso ([EVIDENCIA]). La llave de producción y el webhook ya están configurados y verificados con el
diagnóstico de `/diagnostico.php`. En cuanto la cuenta se active, el primer cobro real funciona sin cambiar código.

Evidencia:
- Correo o ticket de la solicitud a pey con fecha: [ENLACE O ARCHIVO]
- Captura del portal de pey con la cuenta "en registro con Banxico": [ENLACE O ARCHIVO]
- Captura de `/diagnostico.php` en verde: [ENLACE O ARCHIVO]
