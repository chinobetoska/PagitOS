// Dibuja el QR CoDi en el navegador a partir del texto que devuelve pey (data-qr).
document.querySelectorAll('[data-qr]').forEach(function (img) {
  try {
    if (qrcode.stringToBytesFuncs && qrcode.stringToBytesFuncs['UTF-8']) qrcode.stringToBytes = qrcode.stringToBytesFuncs['UTF-8'];
    var q = qrcode(0, 'M');
    q.addData(img.getAttribute('data-qr'));
    q.make();
    img.src = q.createDataURL(8, 4); // 8 px por modulo, 4 de margen
  } catch (e) {
    img.alt = 'No se pudo dibujar el QR';
  }
});
