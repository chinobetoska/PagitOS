# PagitOS: entrega de la hackatón

> Borrador. Falta llenar lo marcado `[PENDIENTE]` antes de entregar.
> Cierre: 15 dic 2026, 23:59 hora del centro.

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
- Video: https://youtu.be/08SVxzdvHdA
- Repositorio: https://github.com/chinobetoska/PagitOS

## Equipo: Ajolodevs
Roles según lo que cada quien subió al repositorio (commits y pull requests):
- **Pedro Roberto Juárez Delgadillo** (GitHub `chinobetoska`) - Líder del proyecto y backend. Arquitectura en PHP,
  integración con pey (QR CoDi, link de pago y webhooks firmados), capa de datos modular (MySQL, Supabase, SQLite y
  MongoDB), registro multinegocio, conector MCP con OAuth para Claude, auditoría de seguridad, pruebas de punta a punta,
  despliegue en Hostinger, logo y app instalable. Integró el trabajo del equipo en `main`.
- **Liam Jacob Martínez Huerta** (GitHub `STYLO-SZN`) - Frontend y experiencia de usuario. Diseño premium y temas
  claro/oscuro, botones y navegación en celular, accesibilidad, modo sin internet, estado de cuenta para el cliente,
  pagos en efectivo y directorio de clientes, entrar con Google, pruebas en GitHub Actions y guion del video.
- **Dylan Abimael Orejas Degante** (GitHub `dylanogx-prg`) - Confiabilidad de cobros. Bitácora de auditoría,
  simulador de casos borde del webhook, seguimiento del cobro en vivo, filtros de cobranza y rediseño del comprobante.
- **David Tenopala Solís** - [PENDIENTE: ROL] (no tiene commits ni pull requests en el repositorio).

## Infraestructura
Todo corre en el entorno completo de **Hostinger**: su servidor web con PHP y su base MySQL (MariaDB 10.11).
Se despliega desde GitHub a Hostinger. No usamos otros servidores ni servicios de nube para la app.

## Componentes previos o de terceros
Todo el código de PagitOS se escribió durante la hackatón: el primer commit del repositorio es del
3 dic 2026. No reutilizamos código de proyectos anteriores del equipo. Usamos:
- **Claude Code (Anthropic)** como asistente de programación: buena parte de los commits se hicieron con él
  y lo dicen en el historial (autor "Claude" o coautor).
- **QR Code Generator for JavaScript** de Kazuhiko Arase (licencia MIT), en `assets/qrcode.js`, para dibujar el QR CoDi.
- **Fuente Inter** (The Inter Project Authors, SIL Open Font License 1.1), en `assets/fuentes/`.
- **API de pey** (CoDi por QR y link de pago, webhooks Standard Webhooks) para cobrar.
- **Google OpenID Connect** para entrar con Google (opcional).
- **Model Context Protocol (MCP)** para el conector con Claude; el servidor MCP (`mcp.php`) es nuestro, sin SDK.
- **Hostinger** (PHP + MySQL) para servir la app y **GitHub Actions** para correr las pruebas.
- No usamos Composer ni npm: no hay otras dependencias.

## Cómo probarlo
1. Entra al sitio y regístrate gratis (los negocios nuevos nacen en modo simulado) o usa la cuenta de prueba para jueces: correo `admin@pagitos.com`, clave `chicharchas`.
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

## Cobro real con pey
**Cobro CoDi real con pey.** La cuenta CoDi del equipo ya está activa en producción: el webhook y la llave
de pey están configurados y los pagos llegan a la cuenta del equipo.
- Fecha y hora: 13 dic 2026, 21:41 h
- Monto: $0.01 (pago QR CoDi)
- Folio del recibo en PagitOS: [PENDIENTE: FOLIO]
- Referencia del comprobante: 19
- Clave de rastreo: 6186893776
- Concepto: tortillas
- Cuenta que recibió el pago: CLABE del equipo terminación 8539
- El webhook respondió 204 (captura del portal de pey: [PENDIENTE: ENLACE O ARCHIVO])

## Bounty
[PENDIENTE: datos del bounty]
