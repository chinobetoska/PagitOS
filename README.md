# PagitOS - MCP (PHP, cobros CoDi con pey)

## Capas
- `app/conexion/` a que base se conecta
- `app/datos/`    consultas (contrato `Repositorio`)
- `app/tools.php` logica de deudas y cobros
- `mcp.php`       protocolo MCP

## Cambiar de base
En el `.env` cambia `BASE` (mysql, supabase o sqlite). Cambiar el interruptor NO copia datos.
Esquemas en `app/esquemas/`. MySQL, Supabase y SQLite usan `RepositorioSql`; MongoDB requeriria otro repositorio.

## Exportar datos
`php app/migrar.php supabase mysql` (esquema creado y tablas vacias en destino).

## Pantalla web
`index.php`: requiere `UI_PASSWORD_HASH` en el `.env`.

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
