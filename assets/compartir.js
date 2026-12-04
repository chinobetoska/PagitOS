// Boton "Compartir QR": convierte el QR en imagen PNG y abre el menu de compartir (WhatsApp, etc.)
document.addEventListener('click', function (ev) {
  var b = ev.target.closest('[data-compartir-qr]');
  if (!b) return;
  var img = document.querySelector('.qrimg');
  if (!img || !img.complete || !img.naturalWidth) { alert('El QR todavia no se dibuja, intenta de nuevo.'); return; }
  var c = document.createElement('canvas'), n = 720, m = 40;
  c.width = n + 2 * m; c.height = n + 2 * m;
  var x = c.getContext('2d');
  x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height);
  x.imageSmoothingEnabled = false; x.drawImage(img, m, m, n, n);
  c.toBlob(function (blob) {
    var f = new File([blob], 'qr-cobro.png', { type: 'image/png' });
    var datos = { files: [f], text: b.getAttribute('data-texto') || '' };
    if (navigator.canShare && navigator.canShare(datos)) {
      navigator.share(datos).catch(function () {});
    } else { // sin menu de compartir: se descarga la imagen
      var a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = 'qr-cobro.png';
      document.body.appendChild(a); a.click(); document.body.removeChild(a);
    }
  }, 'image/png');
});
