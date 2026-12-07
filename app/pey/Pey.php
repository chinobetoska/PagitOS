<?php
// CLIENTE DE PEY: QR CoDi, links de pago y verificacion de webhooks (Standard Webhooks).
class Pey {
    public function __construct(private array $cfg) {}

    // Idempotency-Key va como cabecera: si pey la ignora no pasa nada; si la soporta, un reintento devuelve el mismo cobro.
    private function llamar(string $ruta, array $cuerpo, ?string $llave = null): array {
        if (empty($this->cfg['api_key'])) throw new RuntimeException('Falta PEY_API_KEY en el .env');
        $h = curl_init(rtrim($this->cfg['url'] ?? 'https://api.pey.mx', '/') . $ruta);
        curl_setopt_array($h, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => array_merge(['Authorization: Bearer ' . $this->cfg['api_key'], 'Content-Type: application/json'],
                $llave !== null ? ["Idempotency-Key: $llave"] : []),
            CURLOPT_POSTFIELDS => json_encode($cuerpo, JSON_UNESCAPED_UNICODE),
        ]);
        $texto = curl_exec($h);
        $http = curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        $r = json_decode((string)$texto, true);
        if ($http < 200 || $http > 201 || !is_array($r) || empty($r['id'])) {
            error_log("pey $ruta HTTP $http: " . substr((string)$texto ?: curl_error($h), 0, 500));
            throw new ErrorNegocio("pey no pudo crear el cobro (HTTP $http)");
        }
        return $r;
    }

    public function crearQr(int $centavos, string $concepto, int $cobroId, int $segundos, ?string $llave = null): array {
        preg_match('/^.{0,40}/u', str_replace(["\r", "\n"], ' ', $concepto), $c);
        return $this->llamar('/codi/qr', [
            'amount' => round($centavos / 100, 2), 'concept' => $c[0] ?? 'Cobro',
            'expiration' => $segundos, 'numRef' => (string)($cobroId % 10000000),
            'generateImage' => false, // el QR se dibuja en el navegador con qrString
            'metadata' => ['cobroId' => (string)$cobroId], // se habia quedado dentro del comentario de arriba (commit 04e68d0)
        ], $llave !== null ? "$llave-qr" : null);
    }

    // Link de pago: el cliente puede pagarlo desde cualquier navegador (CoDi o tarjeta, segun pey)
    public function crearLink(int $centavos, int $cobroId, ?string $llave = null): array {
        $appUrl = (string)($this->cfg['app_url'] ?? '');
        if (!str_starts_with($appUrl, 'https://')) throw new ErrorNegocio('Falta APP_URL con https:// en el .env');
        $vuelta = rtrim($appUrl, '/') . '/index.php?cobro=' . codigoCobro($cobroId, (string)($this->cfg['app_key'] ?? ''));
        $r = $this->llamar('/payment-link/create', [
            'amount' => round($centavos / 100, 2), 'successUrl' => $vuelta, 'backUrl' => $vuelta,
            'clientReferenceId' => (string)$cobroId, 'metadata' => ['cobroId' => (string)$cobroId],
        ], $llave !== null ? "$llave-link" : null);
        if (!is_string($r['url'] ?? null) || !str_starts_with($r['url'], 'https://')) throw new ErrorNegocio('pey no devolvio el link de pago');
        return $r;
    }

    public static function firmaValida(string $secreto, string $id, string $ts, string $firmas, string $cuerpo): bool {
        if ($secreto === '' || $id === '' || !ctype_digit($ts) || abs(time() - (int)$ts) > 300) return false;
        $llave = base64_decode(preg_replace('/^whsec_/', '', $secreto), true);
        if (!$llave) return false;
        $buena = 'v1,' . base64_encode(hash_hmac('sha256', "$id.$ts.$cuerpo", $llave, true));
        foreach (explode(' ', $firmas) as $f) if (hash_equals($buena, $f)) return true;
        return false;
    }
}
