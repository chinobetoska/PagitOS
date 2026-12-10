// Recuerda la pagina actual de esta pestaña para que el boton "Volver" del comprobante sepa si hay a donde regresar.
try { sessionStorage.setItem('pagitos-actual', location.href); } catch (e) {}
