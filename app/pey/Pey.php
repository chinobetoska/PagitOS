<?php
// CLIENTE DE PEY: crea QR CoDi y verifica webhooks (Standard Webhooks).
class Pey {
    public function __construct(private array $cfg) {}

    public function crearQr(int $centavos, string $concepto, int $cobroId, int $segundos): array {
        if (empty($this->cfg['api_key'])) throw new RuntimeException('Falta pey.api_key en config.php');
        preg_match('/^.{0,40}/u', str_replace(["\r", "\n"], ' ', $concepto), $c);
        $h = curl_init(rtrim($this->cfg['url'] ?? 'https://api.pey.mx', '/') . '/codi/qr');
        curl_setopt_array($h, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->cfg['api_key'], 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode([
                'amount' => round($centavos / 100, 2), 'concept' => $c[0] ?? 'Cobro',
                'expiration' => $segundos, 'numRef' => (string)($cobroId % 10000000),
                'generateImage' => true, 'metadata' => ['cobroId' => (string)$cobroId],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $cuerpo = curl_exec($h);
        $http = curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        $r = json_decode((string)$cuerpo, true);
        if ($http !== 201 || empty($r['id'])) {
            error_log("pey /codi/qr HTTP $http: " . substr((string)$cuerpo ?: curl_error($h), 0, 500));
            throw new ErrorNegocio("pey no generó el QR (HTTP $http)");
        }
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
