# PagitOS - MCP (PHP, cobros CoDi con pey)

## Capas
- `app/conexion/` a que base se conecta
- `app/datos/`    consultas (contrato `Repositorio`)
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

## Pantalla web
`index.php`: requiere `UI_PASSWORD_HASH` en el `.env`.

## Demo para jueces
Boton "Probar demo" en la pantalla de entrada (`DEMO="true"`, activo por defecto).
Cada visitante recibe su propia base SQLite con una tiendita ficticia, siempre en modo simulado:
nunca toca la base real ni la API de pey. Se borra al salir o tras 2 h sin uso (maximo 300 a la vez).
Requiere la extension `pdo_sqlite`. Carpeta: la temporal del servidor, o `PAGITOS_DEMO_DIR`.

## WhatsApp y comprobantes
- Cada deuda tiene "Recordar por WhatsApp" (mensaje con el saldo; la persona elige el contacto).
- Un cobro pagado tiene "Enviar comprobante por WhatsApp": link publico `recibo.php?c=...`
  firmado con `APP_KEY` (no se puede adivinar otro). Muestra monto, fecha, folio, referencia de pey y saldo.
- `NEGOCIO_NOMBRE` en el `.env` aparece en mensajes y comprobantes. Con multinegocio debe salir de la tabla `negocios`.

## Despliegue (Hostinger)
1. Conecta el repo por Git.
2. Copia `.env.example` como `.env` una carpeta arriba de `public_html` y llena los datos.
3. Importa en orden `app/esquemas/mysql.sql`, `mysql-pey.sql`, `mysql-multinegocio.sql` y `mysql-link.sql` y `mysql-link-id.sql`.
4. Webhook en pey: `https://TU-DOMINIO/webhook.php`.
5. Verifica que `/app/config.php` y `/.env.example` respondan 403.

Cliente MCP: `https://TU-DOMINIO/mcp.php` con `Authorization: Bearer TU_TOKEN`.
En modo real los cobros solo se confirman en la pantalla.

## Pendiente
Probar con un pago y un webhook reales de pey.

## Conectar desde claude.ai o la app del celular (OAuth)
1. En el `.env` define `APP_KEY` (32+ caracteres al azar) y `APP_URL` con tu dominio https.
2. En claude.ai (navegador) → Configuración → Conectores → Agregar conector personalizado: URL `https://TU-DOMINIO/mcp.php`.
3. Claude abre una pantalla de PagitOS: entra con tu clave de la pantalla (`UI_PASSWORD_HASH`) y pulsa Permitir.
4. El conector aparece tambien en la app del celular.

Sin base de datos: codigos y tokens van firmados con `APP_KEY` (acceso 1 h, renovacion 60 dias). Solo se aceptan redirecciones a claude.ai / claude.com (`OAUTH_REDIRECT_HOSTS`).
Revocar todas las conexiones: cambia `APP_KEY` o pon `OAUTH_MIN_IAT` con la hora actual (segundos Unix).
El `MCP_TOKEN` fijo sigue funcionando para clientes que permiten encabezados (Claude Code, curl).
