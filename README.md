# PagitOS - MCP (PHP, cobros SIMULADOS)

## Capas
- `app/conexion/` a que base se conecta
- `app/datos/`    consultas (contrato `Repositorio`)
- `app/tools.php` logica de deudas y cobros
- `mcp.php`       protocolo MCP

## Cambiar de base
En `app/config.php` pon `'on' => true` en UNA sola base. Cambiar el interruptor NO copia datos.
Esquemas en `app/esquemas/`. MySQL, Supabase y SQLite usan `RepositorioSql`; MongoDB requeriria otro repositorio.

## Exportar datos
`php app/migrar.php supabase mysql` (esquema creado y tablas vacias en destino).

## Pantalla web
`index.php`: requiere `ui_password_hash` en `app/config.php`.

## Despliegue (Hostinger)
1. Conecta el repo por Git. 2. Crea `app/config.php` desde el ejemplo.
3. Verifica que `/app/config.php` responda 403.
Cliente MCP: `https://TU-DOMINIO/mcp.php` con `Authorization: Bearer TU_TOKEN`.

## Pendiente
API de pey, webhook verificado y confirmacion en pantalla antes de cobros reales.
