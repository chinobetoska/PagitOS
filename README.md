<p align="center"><img src="assets/logo-pagitos.svg" alt="PagitOS" width="260"></p>

# PagitOS - MCP (PHP, cobros CoDi con pey)

[![Pruebas](https://github.com/chinobetoska/PagitOS/actions/workflows/pruebas.yml/badge.svg)](https://github.com/chinobetoska/PagitOS/actions/workflows/pruebas.yml)

## Capas
- `app/conexion/` a que base se conecta
- `app/datos/`    consultas (contratos `Repositorio` y `Cuentas`)
- `app/cuentas.php` registro, entrada y tokens MCP por negocio
- `app/tools.php` logica de deudas y cobros
- `mcp.php`       protocolo MCP

## Cambiar de base
En el `.env` cambia `BASE` (mysql, supabase, sqlite o mongodb). Cambiar el interruptor NO copia datos.
Esquemas en `app/esquemas/`. MySQL, Supabase y SQLite usan `RepositorioSql`; MongoDB usa `RepositorioMongo`.
Las paginas piden el repositorio con `Conexion::repositorio($cfg)` y no saben cual base es.

### MongoDB
1. Requiere la extension `mongodb` de PHP (Hostinger: hPanel > Avanzado > Configuracion de PHP > Extensiones). No usa Composer.
2. En el `.env`: `BASE="mongodb"`, `MONGO_URI` (Atlas > Connect > Drivers, `mongodb+srv://...`) y `MONGO_DB` (por defecto `pagitos`).
   En Atlas > Network Access agrega la IP de salida de tu hosting.
3. No hay esquema que importar: las colecciones (`deudas`, `cobros`, `pagos`, `contadores`) y los indices se crean solos
   con la primera deuda. Los ids siguen siendo numeros (contador por coleccion), asi los codigos firmados y la migracion no cambian.
4. Prueba la conexion: `php app/probar-base.php mongodb` (usa la base `MONGO_DB_prueba` y la borra al terminar).

Transacciones: Atlas (replica set) usa transacciones reales y reintenta si dos pagos chocan.
En un `mongod` suelto (solo pruebas locales) corre sin transaccion.

## Exportar datos
`php app/migrar.php supabase mysql` (esquema creado y tablas vacias en destino).
Funciona igual con MongoDB de origen o destino: `php app/migrar.php mongodb mysql`.

## Probar la capa de datos
`php app/probar-base.php [mysql|supabase|sqlite|mongodb]` recorre deuda, cobro, pago, webhook repetido, comprobante y borrado.
En SQL todo se deshace al final; en MongoDB usa una base temporal.

## Probar los flujos de punta a punta
`php app/probar-flujos.php` levanta PagitOS con el servidor de PHP (SQLite temporal) y un pey falso, y recorre
como una persona: registro, entrar, aislamiento entre negocios, cobro real (QR + link), webhook firmado
(válido, firma mala, vieja, alterada, repetido, tardío, por link, monto mayor al saldo), pey caído, QR vencido,
recibo público, MCP con token fijo, token por negocio y OAuth (PKCE y refresh), demo y bitácora. No toca tu `.env`.
Para MySQL o PostgreSQL pásale una base vacía con las tablas: `php app/probar-flujos.php "mysql:host=...;dbname=..." usuario clave`.

## Pantalla web y registro abierto
`index.php`: cada negocio entra con su correo y clave, y solo ve sus propias deudas y cobros.
- "Regístralo gratis" crea un negocio nuevo (tabla `negocios`). `REGISTRO="false"` en el `.env` cierra el registro.
- Primera vez del negocio principal: entra con tu correo y la clave de siempre (`UI_PASSWORD_HASH`).
  El negocio 1, con los datos de antes, queda a tu nombre (`NEGOCIO_NOMBRE`) y desde entonces usas correo y clave.
- Freno a la fuerza bruta en la tabla `intentos_login`: 5 fallos por correo y 20 por IP cada 15 min.
- Los negocios nuevos nacen en modo `simulado`: aunque el servidor tenga `SIMULADO="false"`, sus cobros
  no llegan a la cuenta de pey del servidor. Para cobros reales: `UPDATE negocios SET modo = 'real' WHERE id = N`
  (hoy todos los cobros reales usan la misma `PEY_API_KEY`).
- Menu "Claude": URL del conector y tokens MCP del negocio (se muestran una vez; en la base solo queda su sha256).

## Reportes y pagos en efectivo
- **Ficha del cliente** (`index.php?cliente=Nombre`): sus deudas, lo que debe, lo que ha pagado, sus pagos con comprobante y sus cobros.
- **Pago en efectivo**: en cada deuda, "Pago en efectivo" abona lo que el cliente pagó en mano. Queda como un cobro pagado
  con folio y comprobante ("Forma de pago: Efectivo"). No llama a pey y no puede pasar del saldo libre (lo apartado en un QR o link vigente no cuenta).
  El id de la transacción empieza con `EFE-`. No necesita cambios en la base.
- **Anular un pago en efectivo** capturado por error: desde el pago o la ficha del cliente, con pantalla de confirmación.
  El cobro queda cancelado, se borra su pago, el monto regresa al saldo y su comprobante deja de valer. Queda en la bitácora
  (`pago_efectivo_anulado`). Solo pagos en efectivo y solo desde la pantalla: un pago CoDi se devuelve en pey.
- **Clientes** (`index.php?clientes`): todos los clientes con lo que deben, lo que han pagado, sus deudas y la fecha de la
  última; primero los que más deben, con búsqueda por nombre y enlace a su ficha.
- **Sesión por inactividad**: tras 8 horas sin usar PagitOS hay que volver a entrar (por si el celular se queda en el mostrador).
- **Gráfica**: cobrado por día en los últimos 7 días (hora del centro), dentro del resumen.
- **Historial** (`index.php?historial`): todos los cobros con filtros por periodo (hoy, 7 días, 30 días, todo) y estado.
- **Descargar para Excel**: `index.php?exportar=deudas|cobros|pagos` baja un CSV en UTF-8 con BOM. Las celdas que empiezan con
  `= + - @` se escriben con `'` adelante para que Excel no las tome como fórmulas.
- **Editar deuda** (`index.php?editar=...`): cambia cliente, concepto y monto. El saldo se mueve lo mismo que el monto, y el monto
  no puede quedar por debajo de lo ya pagado más lo apartado en un cobro vigente. El cambio queda en la bitácora (`deuda_editada`). No necesita cambios en la base.
- **Recordatorios** (`index.php?recordatorios`, o "Recordar a todos" en el tablero): un renglón por cliente con saldo y su mensaje de WhatsApp listo.
  Los enviados se marcan con ✓ solo en ese dispositivo (localStorage, por día). El mensaje incluye la liga del estado de cuenta del cliente.

## Estado de cuenta para el cliente
`cuenta.php?c=...` es una página pública que el negocio manda por WhatsApp (desde Recordatorios, la ficha del cliente o Claude).
- El cliente ve su saldo, lo que debe (con fecha límite) y sus pagos con comprobante. No necesita cuenta ni contraseña.
- "Pagar con CoDi" genera su propio cobro por el saldo libre de esa deuda: QR (10 min) y link de pago. Si ya hay uno vigente lo reusa y no vuelve a llamar a pey.
- La liga lleva el negocio y el nombre del cliente firmados con `APP_KEY` (HMAC); alterada o de otro negocio da 404. Si cambias el nombre del cliente, manda la liga nueva.
- Freno: 12 cobros nuevos por liga y 30 por IP cada hora (tabla `intentos_login`). Cada cobro queda en la bitácora (`cobro_desde_estado_de_cuenta`).
- En el demo el cobro es simulado y hay un botón "Simular que pagué". No necesita cambios en la base.

## Herramientas para Claude (MCP)
Además de registrar, consultar, preparar y confirmar cobros:
- `resumen_del_dia` (solo lectura): cobrado hoy con cada pago, cuánto deben, quién debe más y cobros abiertos, con un texto listo para contestar.
- `historial_cliente` (solo lectura): deudas y pagos de un cliente, con enlace a cada comprobante. Acepta parte del nombre.
- `cobros_pendientes` (solo lectura): cobros preparados sin confirmar y pendientes con QR o link vigente.
- `cancelar_cobro`: en modo simulado cancela; en modo real solo devuelve `cancelar_url` y la persona confirma en la pantalla.
- `texto_recordatorio` (solo lectura): mensaje de WhatsApp con el saldo de un cliente y su enlace (directo al chat si hay teléfono). No envía nada.
- `registrar_pago_efectivo`: registra un pago en mano, lo descuenta y devuelve `recibo_url`. No mueve dinero, así que funciona también en modo real.
- `editar_deuda`: corrige cliente, concepto, monto, teléfono o fecha límite; solo cambia los campos que se mandan.
- `historial_cliente` y `texto_recordatorio` devuelven `estado_cuenta_url` (la liga del estado de cuenta del cliente).
- `registrar_deuda` acepta `telefono` y `vence` (AAAA-MM-DD) opcionales.

## Entrar con Google (opcional)
Botón **Continuar con Google** en la entrada y el registro (OpenID Connect con `state`, `nonce` y PKCE; código en `app/google.php`,
regreso en `google.php`). Se entra por el id permanente de la cuenta de Google (`google_sub`), no solo por el correo:
- Correo nuevo: pide el nombre del negocio y lo crea en modo simulado (sin clave; puede ponerse una en Ajustes).
- Correo que ya tiene negocio: pide su clave **una sola vez** para vincularlo. Otro Google con el mismo correo no entra.
- El menú muestra el correo con el que entraste y "Salir".
Requiere `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` y `app/esquemas/*-google.sql`; pasos en `DESPLIEGUE.md` (sección 3b).
Sin eso el botón no aparece. `CA_BUNDLE` sirve para curl en Windows (certificados).

## Teléfono y fecha límite (opcional)
Importa `app/esquemas/mysql-clientes.sql` (o `supabase-`/`sqlite-clientes.sql`) para guardar el WhatsApp del cliente y la fecha límite de cada deuda.
Sin esas columnas la app funciona igual y solo esconde los dos campos; `/diagnostico.php` dice si están activas.
Con teléfono, "Recordar por WhatsApp" abre directo el chat del cliente. Las deudas muestran "Vence el…" o "Venció el…".

## Ajustes, app instalable y accesibilidad
- **Ajustes** (`index.php?ajustes`): nombre del negocio, correo y clave. Siempre pide la clave actual, con el mismo freno de intentos que al entrar.
- **App instalable**: `assets/app.webmanifest` con íconos; "Agregar a pantalla de inicio" la abre como app. Ícono del ajolote de PagitOS en la pestaña, la pantalla de inicio y el encabezado (`assets/mascota.svg`, logo completo en `assets/logo-pagitos.svg`).
- **Vista previa al compartir**: `assets/vista-previa.jpg` (1200×630) en `og:image`.
- **Fuente Inter** incluida en `assets/fuentes/` (licencia SIL OFL en `LICENCIA-Inter.txt`): no se carga nada de fuera.
- Enlace "Saltar al contenido", foco visible, títulos para lector de pantalla y sin animaciones si el sistema pide menos movimiento.
  Revisado con axe (WCAG 2 A/AA) en modo claro y oscuro.
- **Sin internet**: `sw.js` guarda solo archivos públicos (estilos, scripts, fuente, íconos) y muestra `offline.html`.
  Nunca guarda páginas con datos del negocio.

## Pruebas con MySQL / MariaDB
`php app/probar-flujos.php "mysql:host=127.0.0.1;dbname=BASE_VACIA;charset=utf8mb4" usuario clave` con una base vacía que
ya tenga los esquemas. Pasa en MariaDB 10.11 (con y sin `mysql-clientes.sql`).
Para el video y la entrega: `GUION-VIDEO.md` y `ENTREGA.md`.

## Pruebas automáticas en GitHub
`.github/workflows/pruebas.yml` corre en cada push y pull request: revisión de sintaxis, `probar-flujos.php`, `simulador.php` y
`probar-base.php` en SQLite, y otra vez flujos y capa de datos en MariaDB 10.11. No usa llaves reales (pey es falso).

## Demo para jueces
Boton "Probar demo" en la pantalla de entrada (`DEMO="true"`, apagado por defecto: el reglamento de la hackaton exige cobros reales, no simulados).
Cada visitante recibe su propia base SQLite con una tiendita ficticia, siempre en modo simulado:
nunca toca la base real ni la API de pey. Se borra al salir o tras 2 h sin uso (maximo 300 a la vez).
Requiere la extension `pdo_sqlite`. Carpeta: la temporal del servidor, o `PAGITOS_DEMO_DIR`.

## WhatsApp y comprobantes
- Cada deuda tiene "Recordar por WhatsApp" (mensaje con el saldo; la persona elige el contacto).
- Un cobro pagado tiene "Enviar comprobante por WhatsApp": link publico `recibo.php?c=...`
  firmado con `APP_KEY` (no se puede adivinar otro). Muestra monto, fecha, folio, referencia de pey y saldo.
- El nombre del negocio en mensajes y comprobantes sale de la tabla `negocios`.

## Despliegue (Hostinger)
Guia paso a paso, con el primer cobro real: `DESPLIEGUE.md`.
Antes y después del primer cobro real con pey: `PEY-CHECKLIST.md` y la página `/diagnostico.php`.
Borrador de la entrega de la hackatón (con plan B si pey no activa la cuenta): `ENTREGA.md`.
1. Conecta el repo por Git.
2. Copia `.env.example` como `.env` una carpeta arriba de `public_html` y llena los datos.
3. Importa en orden `app/esquemas/mysql.sql`, `mysql-pey.sql`, `mysql-multinegocio.sql`, `mysql-link.sql`, `mysql-link-id.sql`, `mysql-resiliencia.sql` y `mysql-bitacora.sql`.
   `mysql-multinegocio.sql` es obligatorio: sin las tablas `negocios`, `tokens_mcp` e `intentos_login` no se puede entrar.
   La bitácora (`*-bitacora.sql`) se crea sola si falta; `*-resiliencia.sql` no: sin él no se pueden preparar cobros.
4. Webhook en pey: `https://TU-DOMINIO/webhook.php`.
5. Verifica que `/app/config.php` y `/.env.example` respondan 403.

Cliente MCP: `https://TU-DOMINIO/mcp.php` con `Authorization: Bearer TOKEN` (token del menu "Claude" de cada negocio;
el `MCP_TOKEN` fijo del `.env` es del negocio principal).
En modo real los cobros solo se confirman en la pantalla.

## Pendiente
Probar con un pago y un webhook reales de pey.

## Conectar desde claude.ai o la app del celular (OAuth)
1. En el `.env` define `APP_KEY` (32+ caracteres al azar) y `APP_URL` con tu dominio https.
2. En claude.ai (navegador) → Configuración → Conectores → Agregar conector personalizado: URL `https://TU-DOMINIO/mcp.php`.
3. Claude abre una pantalla de PagitOS: pulsa **Continuar con Google** (la misma cuenta con la que entras a PagitOS; si ya tienes la sesión abierta solo confirma) o entra con correo y clave, y pulsa Permitir. Claude solo ve ese negocio. Google no pide configurar nada nuevo: reutiliza la URI `APP_URL/google.php` que ya está registrada.
4. El conector aparece tambien en la app del celular.

Sin base de datos: codigos y tokens van firmados con `APP_KEY` (acceso 1 h, renovacion 60 dias). Solo se aceptan redirecciones a claude.ai / claude.com (`OAUTH_REDIRECT_HOSTS`).
Revocar todas las conexiones: cambia `APP_KEY` o pon `OAUTH_MIN_IAT` con la hora actual (segundos Unix).
Para clientes que permiten encabezados (Claude Code, curl) usa un token del menu "Claude"; el `MCP_TOKEN` fijo sigue sirviendo al negocio principal.
