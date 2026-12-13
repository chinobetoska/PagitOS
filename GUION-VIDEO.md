# Guion del video de PagitOS (2 a 3 minutos)

> Grábalo en el celular o en la pantalla de la computadora con el sitio real (`https://pagitos.chinobetoska.com`).
> Lo más importante para el jurado es el **cobro CoDi real** (escena 3): que se vea el QR, el pago desde la app
> del banco y cómo PagitOS lo marca pagado solo. Si pey no activó la cuenta a tiempo, graba esa escena en la demo
> y dilo claramente (ver "Plan B" al final).

## Antes de grabar
- [ ] Deploy hecho y `/diagnostico.php` en verde.
- [ ] Una deuda real chica preparada (por ejemplo $10 a nombre de alguien del equipo).
- [ ] Segundo celular con la app del banco abierta para pagar el QR.
- [ ] Claude conectado a PagitOS (Configuración → Conectores) en la cuenta con la que vas a grabar.
- [ ] Modo "No molestar" y notificaciones apagadas. Brillo al máximo.

## Escena 1 · El problema (15 s)
**En pantalla:** la portada del sitio.
**Di:** "En las tienditas de México se fía mucho: 'luego te pago'. Llevarlo en un cuaderno es fácil de perder,
y cobrar es incómodo. PagitOS anota lo que te deben y lo cobra con CoDi, sin comisión para el cliente."

## Escena 2 · Anotar y ver quién debe (25 s)
**En pantalla:** entrar, registrar una deuda ("Don Chuy · Despensa · $150", con fecha límite; requiere haber importado `mysql-clientes.sql`), ver el tablero:
"Por cobrar", la gráfica de 7 días y "Quién debe más".
**Di:** "Anoto la venta en segundos. El tablero me dice cuánto me deben, quién debe más y qué ya venció."

## Escena 3 · Cobro CoDi real (45 s) ← la más importante
**En pantalla:** en la deuda de $10 toca **Cobrar** → se ve el QR CoDi y el link de pago con la cuenta regresiva.
Con el otro celular escanea el QR desde la app del banco y paga. Regresa a PagitOS: la pantalla cambia sola a
**Pagado** y aparece el comprobante con folio.
**Di:** "Genero el cobro con la API de pey. El cliente paga desde la app de su banco, sin comisión. pey nos avisa
con un webhook firmado y PagitOS registra el pago solo: si el aviso llega dos veces, no se cobra doble."
**Muestra:** "Enviar comprobante por WhatsApp" y el recibo abierto (folio, monto, fecha).

## Escena 4 · Claude como asistente de cobranza (40 s)
**En pantalla:** Claude con el conector de PagitOS.
1. "¿Cómo voy hoy?" → contesta lo cobrado hoy y quién debe más.
2. "Anota que Mari me debe $85 de pan y leche" → registra la deuda.
3. "Prepara un recordatorio para Mari" → da el mensaje y el botón de WhatsApp.
4. "Cóbrale a Mari" → prepara el cobro y da el enlace para confirmarlo.
**Di:** "Con Claude llevo la cobranza platicando. Por seguridad, Claude prepara los cobros pero nunca los
confirma: yo los apruebo en la pantalla de PagitOS."

## Escena 5 · Lo demás, rápido (20 s)
**En pantalla, cortes de 3 segundos:** el estado de cuenta que recibe el cliente (desde la ficha: "Ver lo que ve el cliente")
y su botón "Pagar con CoDi" · pago en efectivo con comprobante · Recordatorios ("Recordar a todos") · Historial y
descarga para Excel · modo oscuro · instalar como app.
**Di:** "Al cliente le llega una liga con su cuenta y paga él solo con CoDi. También registra pagos en efectivo,
manda recordatorios a todos por WhatsApp, guarda el historial y lo baja a Excel. Cada negocio solo ve lo suyo."

## Escena 6 · Cierre (10 s)
**En pantalla:** el tablero con la deuda en $0 y el comprobante.
**Di:** "PagitOS: cobra lo que te deben, sin comisión. Hecho con pey, CoDi y Claude."

## Plan B (si pey no activó la cuenta a tiempo)
Graba la escena 3 en **Probar demo** y di: "Esto es la demo con pagos simulados. La integración con la API de
producción de pey ya está configurada y verificada; la cuenta CoDi está en registro con Banxico (5 días hábiles)."
Muestra 3 segundos de `/diagnostico.php` y de la solicitud a pey con su fecha. Usa la sección B de `ENTREGA.md`.
