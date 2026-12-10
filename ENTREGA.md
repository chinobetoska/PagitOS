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
- Varios negocios, cada uno con su cuenta; cada uno ve solo sus deudas y cobros.
- Con Claude: registrar, consultar y **preparar** cobros. En modo real el cobro solo se confirma en la pantalla.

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
3. En Claude agrega el conector de arriba y pide, por ejemplo: "¿Quién me debe más de 100 pesos?"

Pruebas automáticas (no tocan el `.env` ni pey): `php app/probar-flujos.php` recorre registro, cobro, webhooks
válidos e inválidos, recibo, MCP y OAuth contra un pey falso.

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
