# PagitOS - MCP (PHP + MySQL, cobros SIMULADOS)

## Subir a Hostinger
1. Sube estos archivos al repo y conectalo en hPanel (Git) a la carpeta del sitio.
2. Crea la base MySQL e importa `app/schema.sql` en phpMyAdmin.
3. En el servidor copia `app/config.example.php` a `app/config.php` y llena los datos.
4. Genera el token (minimo 32 caracteres): `php -r "echo bin2hex(random_bytes(32));"`
5. Comprueba que `/app/config.php` y `/app/schema.sql` respondan 403.

## Conectar
URL: `https://TU-DOMINIO/mcp.php`  con header `Authorization: Bearer TU_TOKEN`
(el cliente MCP debe permitir headers personalizados).

## Flujo
registrar_deuda -> consultar_deuda -> preparar_cobro -> (confirmas) -> confirmar_cobro -> simular_pago -> consultar_cobro

## Pendiente
- Integrar API de pey y webhook verificado (Standard Webhooks).
- La confirmacion depende del asistente: antes de cobrar real, agregar confirmacion en pantalla.
- Un solo negocio por instalacion.
