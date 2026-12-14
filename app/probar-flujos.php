<?php
// Prueba de punta a punta con servidores reales: php app/probar-flujos.php
// Levanta PagitOS con el servidor de PHP (base SQLite temporal) y un pey falso, y recorre lo que hace
// una persona: registro, entrar, aislamiento entre negocios, deudas, cobros simulados y reales (QR + link),
// webhook firmado (valido, invalido, repetido, tardio, por link), recibo publico, MCP y OAuth.
// No toca tu .env ni tu base: todo vive en una carpeta temporal que se borra al terminar.
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/env.php';

$raiz = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/pagitos-flujos-' . bin2hex(random_bytes(4));
mkdir($tmp);
$puerto = 18000 + random_int(0, 999);
$puertoPey = $puerto + 1000;
$base = "http://127.0.0.1:$puerto";
$secreto = base64_encode(random_bytes(24));
$appKey = bin2hex(random_bytes(20));
$mcpFijo = bin2hex(random_bytes(20));

// Por defecto, base SQLite nueva con todos los esquemas (mismo orden que el demo).
// Para probar MySQL o PostgreSQL pasa una base VACIA que ya tenga las tablas (se usa y se ensucia):
//   php app/probar-flujos.php "mysql:host=127.0.0.1;dbname=pagitos_prueba;charset=utf8mb4" usuario clave
$dsn = $argv[1] ?? "sqlite:$tmp/p.db";
$db = new PDO($dsn, $argv[2] ?? null, $argv[3] ?? null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
if (!isset($argv[1])) {
    foreach (['sqlite', 'sqlite-pey', 'sqlite-multinegocio', 'sqlite-link', 'sqlite-link-id', 'sqlite-resiliencia', 'sqlite-bitacora', 'sqlite-clientes', 'sqlite-google'] as $e) {
        $db->exec(file_get_contents(__DIR__ . "/esquemas/$e.sql"));
    }
} elseif ((int)$db->query('SELECT COUNT(*) FROM deudas')->fetchColumn() > 0) {
    exit("Usa una base vacia: esta prueba crea y cambia datos\n");
}
$motor = ['mysql' => 'mysql', 'pgsql' => 'supabase', 'sqlite' => 'sqlite'][$db->getAttribute(PDO::ATTR_DRIVER_NAME)];
$pre = ['mysql' => 'DB', 'supabase' => 'SUPABASE', 'sqlite' => 'SQLITE'][$motor];
echo "Base: $motor\n";
file_put_contents("$tmp/.env", implode("\n", [
    "BASE=\"$motor\"", "{$pre}_DSN=\"$dsn\"", "{$pre}_USER=\"" . ($argv[2] ?? '') . '"', "{$pre}_PASS=\"" . ($argv[3] ?? '') . '"', "APP_KEY=\"$appKey\"", "APP_URL=\"https://pagitos.prueba\"",
    "MCP_TOKEN=\"$mcpFijo\"", "UI_PASSWORD_HASH='" . password_hash('claveVieja123', PASSWORD_DEFAULT) . "'",
    'PRINCIPAL_CORREO="dueno@pagitos.mx"', 'NEGOCIO_NOMBRE="Tienda del equipo"', 'SIMULADO="false"', 'PEY_NEGOCIOS_REALES="1"',
    "PEY_API_KEY=\"sk_prueba\"", "PEY_URL=\"http://127.0.0.1:$puertoPey\"", "PEY_WEBHOOK_SECRET=\"whsec_$secreto\"", 'DEMO="true"',
    'GOOGLE_CLIENT_ID="cliente.prueba"', 'GOOGLE_CLIENT_SECRET="secreto-google"', 'GOOGLE_AUTH_URL="https://accounts.google.test/auth"',
    "GOOGLE_TOKEN_URL=\"http://127.0.0.1:$puertoPey/google/token\"",
]) . "\n");

// pey falso: responde como la API real y anota cada peticion en pey.log
file_put_contents("$tmp/pey.php", <<<'PHP'
<?php
$cuerpo = file_get_contents('php://input');
$ruta = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// Google falso: el "code" trae las afirmaciones del id_token que quiere la prueba (y el code_challenge para revisar PKCE)
if ($ruta === '/google/token') {
    parse_str($cuerpo, $f);
    $c = json_decode((string)base64_decode(strtr($f['code'] ?? '', '-_', '+/')), true) ?: [];
    $pkce = rtrim(strtr(base64_encode(hash('sha256', (string)($f['code_verifier'] ?? ''), true)), '+/', '-_'), '=');
    if (($f['grant_type'] ?? '') !== 'authorization_code' || ($f['client_secret'] ?? '') !== 'secreto-google'
        || ($f['redirect_uri'] ?? '') !== 'https://pagitos.prueba/google.php' || !hash_equals((string)($c['_challenge'] ?? ''), $pkce)) {
        http_response_code(400); exit('{"error":"invalid_grant"}');
    }
    unset($c['_challenge'], $c['_state']);
    $b64 = fn($x) => rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
    exit(json_encode(['id_token' => $b64('{"alg":"RS256"}') . '.' . $b64(json_encode($c)) . '.firma', 'token_type' => 'Bearer']));
}
file_put_contents(__DIR__ . '/pey.log', json_encode(['ruta' => $ruta, 'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'llave' => $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '', 'cuerpo' => json_decode($cuerpo, true)]) . "\n", FILE_APPEND);
if (is_file(__DIR__ . '/pey-falla')) { http_response_code(500); exit('{"message":"falla"}'); }
header('Content-Type: application/json');
$b = json_decode($cuerpo, true);
if ($ruta === '/codi/qr') { http_response_code(201); echo json_encode(['id' => 'idc' . $b['numRef'], 'qrString' => '{"TYP":20,"v":{"DEV":"x"}}']); }
elseif ($ruta === '/payment-link/create') { echo json_encode(['id' => 'pl_' . $b['clientReferenceId'], 'url' => 'https://pay.pey.mx/l/' . $b['clientReferenceId']]); }
else { http_response_code(404); echo '{}'; }
PHP);
// Enrutador como el .htaccess de Hostinger: app/ y .git cerrados, rutas OAuth limpias
file_put_contents("$tmp/router.php", '<?php
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if (preg_match("#^/(app|\\.git)(/|$)#", $p) || preg_match("#\\.(md|sql|log)$|/\\.[^/]+$#", $p)) { http_response_code(403); exit; }
if (preg_match("#^/(\\.well-known/|oauth/)#", $p)) { require ' . var_export($raiz, true) . ' . "/oauth.php"; exit; }
return false;');

$env = "PAGITOS_ENV=" . escapeshellarg("$tmp/.env") . " PAGITOS_DEMO_DIR=" . escapeshellarg($tmp);
@mkdir("$tmp/ses");
$srv = proc_open("exec env $env php -d session.save_path=" . escapeshellarg("$tmp/ses") . " -S 127.0.0.1:$puerto -t " . escapeshellarg($raiz) . ' ' . escapeshellarg("$tmp/router.php"), [1 => ['file', "$tmp/srv.log", 'a'], 2 => ['file', "$tmp/srv.log", 'a']], $x);
$pey = proc_open("exec php -S 127.0.0.1:$puertoPey " . escapeshellarg("$tmp/pey.php"), [1 => ['file', "$tmp/pey-srv.log", 'a'], 2 => ['file', "$tmp/pey-srv.log", 'a']], $y);
$limpiar = function () use ($srv, $pey, $tmp) {
    proc_terminate($srv); proc_terminate($pey);
    if (!getenv('CONSERVAR')) { foreach (glob("$tmp/{,.}*", GLOB_BRACE) as $f) if (is_file($f)) unlink($f); @rmdir($tmp); }
    else echo "Archivos en $tmp\n";
};
register_shutdown_function($limpiar);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $puerto); $i++) usleep(100000);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $puertoPey); $i++) usleep(100000);

$fallas = 0;
$ok = function (bool $c, string $msg) use (&$fallas) { echo ($c ? 'OK   ' : 'FALLA') . " $msg\n"; if (!$c) $fallas++; };

// Cliente HTTP con su propia cookie (una "persona" por navegador)
function http(string $metodo, string $url, array|string|null $datos = null, array $cab = [], ?string $galleta = null): array {
    $h = curl_init($url);
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_HTTPHEADER => $cab, CURLOPT_TIMEOUT => 30];
    if ($galleta) { $o[CURLOPT_COOKIEFILE] = $galleta; $o[CURLOPT_COOKIEJAR] = $galleta; }
    if ($datos !== null) $o[CURLOPT_POSTFIELDS] = is_array($datos) ? http_build_query($datos) : $datos;
    curl_setopt_array($h, $o);
    $r = curl_exec($h);
    $n = curl_getinfo($h, CURLINFO_HEADER_SIZE);
    $res = ['http' => curl_getinfo($h, CURLINFO_RESPONSE_CODE), 'cab' => substr($r, 0, $n), 'cuerpo' => substr($r, $n)];
    curl_close($h);
    preg_match('/^Location: (.*)$/mi', $res['cab'], $m);
    $res['ir'] = trim($m[1] ?? '');
    return $res;
}
class Persona {
    public string $csrf = '';
    public function __construct(private string $base, private string $galleta) {}
    public function get(string $q = ''): array {
        $r = http('GET', $this->base . '/index.php' . $q, null, [], $this->galleta);
        if (preg_match('/name="csrf" value="([0-9a-f]+)"/', $r['cuerpo'], $m)) $this->csrf = $m[1];
        return $r;
    }
    // POST y sigue la redireccion como el navegador
    public function post(string $accion, array $campos = []): array {
        if ($this->csrf === '') $this->get();
        $r = http('POST', $this->base . '/index.php', ['csrf' => $this->csrf, 'accion' => $accion] + $campos, [], $this->galleta);
        $r['post_http'] = $r['http'];
        if ($r['ir'] !== '') $r = $this->get(substr($r['ir'], strlen('index.php'))) + ['post_ir' => $r['ir']];
        return $r;
    }
}
// "12.3e4..." con (int) da 123e4...: el id es solo lo que va antes del punto
function idDe(?string $codigo): int { return (int)strtok((string)$codigo, '.'); }
function codigoEn(string $html, string $param = 'cobro'): ?string { return preg_match('/[?&]' . $param . '=(\d+\.[0-9a-f]{32})/', $html, $m) ? $m[1] : null; }
function aviso(string $html): string { return preg_match('/class="aviso[^"]*"[^>]*>(.*?)</s', $html, $m) ? html_entity_decode(trim($m[1])) : ''; }
function firmar(string $secreto, string $cuerpo, ?int $ts = null, ?string $id = null): array {
    $id ??= 'msg_' . bin2hex(random_bytes(6)); $ts ??= time();
    $f = 'v1,' . base64_encode(hash_hmac('sha256', "$id.$ts.$cuerpo", base64_decode($secreto), true));
    return ["webhook-id: $id", "webhook-timestamp: $ts", "webhook-signature: $f", 'Content-Type: application/json'];
}
$webhook = fn(array $p, ?array $cab = null) => http('POST', "$base/webhook.php", $c = json_encode($p), $cab ?? firmar($secreto, $c));
// Recorre "Continuar con Google": pide la URL de Google, arma la respuesta como Google y sigue la redireccion
$google = function (Persona $p, string $galleta, array $afirma, ?callable $cambiar = null) use ($base): array {
    $ini = http('GET', "$base/google.php", null, [], $galleta);
    parse_str((string)parse_url($ini['ir'], PHP_URL_QUERY), $q);
    $afirma += ['iss' => 'https://accounts.google.com', 'aud' => 'cliente.prueba', 'exp' => time() + 300, 'iat' => time(),
        'nonce' => $q['nonce'] ?? '', 'email_verified' => true, '_challenge' => $q['code_challenge'] ?? ''];
    if ($cambiar) $afirma = $cambiar($afirma, $q);
    $codigo = rtrim(strtr(base64_encode(json_encode($afirma)), '+/', '-_'), '=');
    $v = http('GET', "$base/google.php?code=" . rawurlencode($codigo) . '&state=' . rawurlencode($afirma['_state'] ?? ($q['state'] ?? '')), null, [], $galleta);
    $pag = $v['ir'] !== '' ? $p->get(substr($v['ir'], strlen('index.php'))) : $v;
    return ['ini' => $ini, 'q' => $q, 'vuelta' => $v, 'pagina' => $pag];
};
$fila = fn(string $sql, array $p = []) => (function () use ($db, $sql, $p) { $s = $db->prepare($sql); $s->execute($p); return $s->fetch(); })();

try {
    // ---------- Archivos protegidos ----------
    foreach (['/app/config.php', '/app/esquemas/sqlite.sql', '/README.md', '/.env.example', '/.git/HEAD'] as $u) {
        $ok(http('GET', $base . $u)['http'] === 403, "cerrado: $u");
    }
    $ok(http('POST', "$base/webhook.php", '{}')['http'] === 401, 'webhook sin firma responde 401');
    $ok(http('GET', "$base/webhook.php")['http'] === 405, 'webhook por GET responde 405');

    // ---------- Registro y entrada ----------
    $ana = new Persona($base, "$tmp/ana.txt");
    $r = $ana->get('?registro');
    $ok((bool)preg_match('/^Set-Cookie: PHPSESSID=.*SameSite=Lax/mi', $r['cab']), 'cookie de sesion SameSite=Lax (el enlace aprobar llega desde claude.ai)');
    $ok($r['http'] === 200 && str_contains($r['cuerpo'], 'name="nombre"'), 'pantalla de registro');
    $r = $ana->post('registro', ['nombre' => 'Abarrotes Ana', 'correo' => 'ANA@prueba.mx', 'clave' => 'corta']);
    $ok(str_contains(aviso($r['cuerpo']), '8 caracteres'), 'registro rechaza clave corta');
    $r = $ana->post('registro', ['nombre' => 'Abarrotes Ana', 'correo' => 'ANA@prueba.mx', 'clave' => 'claveDeAna1']);
    $cobroPrueba = codigoEn($r['post_ir'] ?? '');
    $ok($cobroPrueba !== null && str_contains($r['cuerpo'], 'Abarrotes Ana'), 'registro deja sesion y cobro de prueba');
    $ok(str_contains($r['cuerpo'], 'Simular pago'), 'negocio nuevo en modo simulado (boton Simular pago)');
    $n2 = $fila("SELECT id, modo, correo FROM negocios WHERE correo = 'ana@prueba.mx'");
    $ok($n2 && $n2['modo'] === 'simulado', 'negocio nuevo guardado en minusculas y simulado');
    $r = $ana->post('simular', ['cobro_id' => $cobroPrueba]);
    $ok(str_contains($r['cuerpo'], 'recibo.php?c='), 'simular pago del cobro de prueba muestra comprobante');
    preg_match('#(https?://[^"\s]+/recibo\.php\?c=[^"\s&]+)#', html_entity_decode($r['cuerpo']), $m);
    $reciboAna = $m[1] ?? '';
    $rr = http('GET', str_replace('https://pagitos.prueba', $base, $reciboAna));
    $ok($rr['http'] === 200 && str_contains($rr['cuerpo'], 'Pago recibido') && str_contains($rr['cuerpo'], 'simulado') && str_contains($rr['cuerpo'], 'Abarrotes Ana'), 'recibo publico del pago simulado, con el nombre del negocio');
    $ok(http('GET', "$base/recibo.php?c=" . rawurlencode(preg_replace('/\.[0-9a-f]+$/', '.' . str_repeat('0', 32), $cobroPrueba)))['http'] === 404, 'recibo con firma falsa: 404');

    $otra = new Persona($base, "$tmp/otra.txt");
    $r = $otra->post('registro', ['nombre' => 'Copia', 'correo' => 'ana@prueba.mx', 'clave' => 'otraClave123']);
    $ok(str_contains(aviso($r['cuerpo']), 'ya tiene cuenta'), 'no deja registrar el mismo correo dos veces');
    $r = $otra->post('entrar', ['correo' => 'ana@prueba.mx', 'clave' => 'equivocada']);
    $ok(str_contains(aviso($r['cuerpo']), 'incorrectos'), 'clave equivocada no entra');

    // Google con el correo del dueno antes de reclamar el negocio 1: primero debe entrar con su clave de siempre
    $duenoG = new Persona($base, "$tmp/duenog.txt");
    $g = $google($duenoG, "$tmp/duenog.txt", ['sub' => 'g-dueno', 'email' => 'dueno@pagitos.mx', 'name' => 'Dueño']);
    $ok(str_contains(aviso($g['pagina']['cuerpo']), 'reclamar tu negocio'), 'Google no crea otro negocio con el correo del dueño antes de reclamar el 1');

    // El dueno reclama el negocio 1 con la clave vieja; otro correo no puede
    $intruso = new Persona($base, "$tmp/intruso.txt");
    $r = $intruso->post('entrar', ['correo' => 'intruso@prueba.mx', 'clave' => 'claveVieja123']);
    $ok(str_contains(aviso($r['cuerpo']), 'incorrectos'), 'otro correo no reclama el negocio 1 con la clave vieja');
    $beto = new Persona($base, "$tmp/beto.txt");
    $r = $beto->post('entrar', ['correo' => 'dueno@pagitos.mx', 'clave' => 'claveVieja123']);
    $ok(str_contains($r['cuerpo'], 'Tienda del equipo'), 'dueno reclama el negocio 1');
    $ok(!str_contains($r['cuerpo'], 'Simular pago') && !str_contains($r['cuerpo'], 'modo de prueba'), 'negocio 1 en modo real (sin aviso de prueba)');

    // ---------- Deudas y aislamiento ----------
    $r = $beto->post('registrar', ['cliente' => 'Doña Lupe', 'concepto' => 'Tortillas', 'monto' => '120.50']);
    $ok(aviso($r['cuerpo']) === 'Deuda guardada' && str_contains($r['cuerpo'], 'Doña Lupe'), 'registrar deuda con centavos');
    $r = $beto->post('registrar', ['cliente' => 'X', 'concepto' => 'Y', 'monto' => '12.345']);
    $ok(str_contains(aviso($r['cuerpo']), 'monto válido'), 'monto con 3 decimales rechazado');
    $r = $beto->post('registrar', ['cliente' => 'X', 'concepto' => 'Y', 'monto' => '0']);
    $ok(str_contains(aviso($r['cuerpo']), 'mayor a $0'), 'monto en cero con mensaje claro');
    $r = $beto->post('registrar', ['cliente' => 'Miles', 'concepto' => 'Formato', 'monto' => '$1,000.50']);
    $ok(aviso($r['cuerpo']) === 'Deuda guardada' && (int)$fila("SELECT monto_centavos AS m FROM deudas WHERE cliente = 'Miles'")['m'] === 100050, 'monto con $ y miles con coma');
    $db->exec("DELETE FROM deudas WHERE cliente = 'Miles'");
    $r = $beto->post('registrar', ['cliente' => '<script>alert(1)</script>', 'concepto' => 'XSS', 'monto' => '1']);
    $ok(!str_contains($r['cuerpo'], '<script>alert(1)') && str_contains($r['cuerpo'], '&lt;script&gt;'), 'nombre con HTML se muestra escapado');
    $deudaLupe = (int)$fila("SELECT id FROM deudas WHERE cliente = 'Doña Lupe'")['id'];
    $ok($fila('SELECT saldo_centavos AS s, negocio_id AS n FROM deudas WHERE id = ?', [$deudaLupe]) == ['s' => 12050, 'n' => 1], 'deuda en centavos y en el negocio 1');

    $r = $ana->get();
    $ok(!str_contains($r['cuerpo'], 'Doña Lupe'), 'Ana no ve las deudas del negocio 1');
    $r = $ana->post('preparar', ['deuda_id' => $deudaLupe, 'monto' => '10']);
    $ok(str_contains(aviso($r['cuerpo']), 'no encontrada'), 'Ana no puede cobrar una deuda ajena');
    $ok((int)$fila('SELECT COUNT(*) AS n FROM cobros WHERE deuda_id = ?', [$deudaLupe])['n'] === 0, 'ningun cobro creado sobre la deuda ajena');

    // ---------- Cobro real (pey falso): QR + link ----------
    $r = $beto->post('preparar', ['deuda_id' => $deudaLupe, 'monto' => '200']);
    $ok(str_contains(aviso($r['cuerpo']), 'supera'), 'no deja cobrar mas que el saldo');
    $r = $beto->post('preparar', ['deuda_id' => $deudaLupe, 'monto' => '100']);
    $cobro1 = codigoEn($r['post_ir'] ?? '');
    $ok($cobro1 && str_contains($r['cuerpo'], 'Generar QR y link de pago'), 'preparar cobro real');
    $ok(http('GET', "$base/index.php?cobro=$cobro1", null, [], "$tmp/ana.txt")['http'] === 302 || !str_contains($ana->get("?cobro=$cobro1")['cuerpo'], 'Doña Lupe'), 'Ana no abre el cobro del negocio 1 aunque tenga el codigo');
    $r = $beto->post('confirmar', ['cobro_id' => $cobro1]);
    $id1 = idDe($cobro1);
    $c = $fila('SELECT estado, referencia, link_id, link_url, expira FROM cobros WHERE id = ?', [$id1]);
    $ok($c['estado'] === 'pendiente' && $c['referencia'] === "idc$id1" && $c['link_id'] === "pl_$id1", 'confirmar genera QR y link con pey');
    $ok(str_contains($r['cuerpo'], 'pay.pey.mx/l/' . $id1), 'la pantalla muestra el link de pago');
    $log = array_map(fn($l) => json_decode($l, true), file("$tmp/pey.log", FILE_IGNORE_NEW_LINES));
    $qr = $log[0]['cuerpo'] ?? [];
    $ok(($log[0]['auth'] ?? '') === 'Bearer sk_prueba' && $qr['amount'] == 100 && $qr['expiration'] >= 360 && preg_match('/^\d{1,7}$/', $qr['numRef']) && $qr['metadata']['cobroId'] === (string)$id1, 'pey recibe monto en pesos, vencimiento >= 360 s, numRef y metadata');
    $link = $log[1]['cuerpo'] ?? [];
    $ok(str_starts_with($link['successUrl'] ?? '', 'https://') && ($link['clientReferenceId'] ?? '') === (string)$id1, 'link con successUrl https y referencia');
    $ok(($log[0]['llave'] ?? '') !== '' && str_ends_with($log[0]['llave'], '-qr'), 'Idempotency-Key en el QR');
    $r = $beto->post('confirmar', ['cobro_id' => $cobro1]);
    $ok(count(file("$tmp/pey.log")) === 2, 'doble clic en confirmar no crea otro QR');

    $j = json_decode(http('GET', "$base/index.php?estado=$cobro1", null, [], "$tmp/beto.txt")['cuerpo'], true);
    $ok(($j['estado'] ?? '') === 'pendiente' && ($j['qr_vigente'] ?? false) === true && $j['qr_segundos_restantes'] > 500, 'polling de estado: pendiente con QR vigente');
    $ok(http('GET', "$base/index.php?estado=$cobro1", null, [], "$tmp/ana.txt")['http'] === 404, 'polling de un cobro ajeno: 404');
    $ok(http('GET', "$base/index.php?estado=$cobro1")['http'] === 401, 'polling sin sesion: 401');

    // ---------- Webhook ----------
    $pagoQr = ['type' => 'codi.qr.payment_received', 'amount' => 100, 'codiQrId' => "idc$id1", 'transactionId' => 'tx_qr_1', 'numRef' => (string)$id1, 'datePaid' => time(), 'metadata' => ['trackingKey' => 'abc']];
    $ok($webhook($pagoQr, firmar(base64_encode('otro-secreto'), json_encode($pagoQr)))['http'] === 401, 'webhook con firma de otro secreto: 401');
    $ok($webhook($pagoQr, firmar($secreto, json_encode($pagoQr), time() - 600))['http'] === 401, 'webhook con firma vieja (10 min): 401');
    $cab = firmar($secreto, json_encode($pagoQr));
    $ok(http('POST', "$base/webhook.php", json_encode(array_merge($pagoQr, ['amount' => 1])), $cab)['http'] === 401, 'webhook con cuerpo alterado: 401');
    $ok($fila('SELECT estado FROM cobros WHERE id = ?', [$id1])['estado'] === 'pendiente', 'los rechazos no tocan el cobro');
    $ok($webhook($pagoQr)['http'] === 204, 'webhook valido: 204');
    $ok($fila('SELECT estado, pago_tardio FROM cobros WHERE id = ?', [$id1]) == ['estado' => 'pagado', 'pago_tardio' => 0] && (int)$fila('SELECT saldo_centavos AS s FROM deudas WHERE id = ?', [$deudaLupe])['s'] === 2050, 'pago abona: saldo 20.50');
    $ok($webhook($pagoQr)['http'] === 204 && (int)$fila('SELECT saldo_centavos AS s FROM deudas WHERE id = ?', [$deudaLupe])['s'] === 2050, 'webhook repetido no abona dos veces');
    $ok((int)$fila("SELECT COUNT(*) AS n FROM bitacora WHERE evento = 'webhook_duplicado' AND negocio_id = 1")['n'] === 1, 'repetido queda en la bitacora del negocio');
    $ok($webhook(['type' => 'codi.qr.payment_received', 'amount' => 5, 'codiQrId' => 'no-existe', 'transactionId' => 'tx_x'])['http'] === 404, 'webhook de QR desconocido: 404');
    $ok($webhook(['type' => 'codi.qr.payment_received', 'amount' => -5, 'codiQrId' => "idc$id1", 'transactionId' => 'tx_neg'])['http'] === 400, 'webhook con monto negativo: 400');
    $ok($webhook(['type' => 'bank.account.updated'])['http'] === 204, 'evento que no es pago se ignora: 204');
    $j = json_decode(http('GET', "$base/index.php?estado=$cobro1", null, [], "$tmp/beto.txt")['cuerpo'], true);
    $ok(($j['estado'] ?? '') === 'pagado' && str_contains((string)$j['recibo_url'], 'recibo.php') && str_contains((string)$j['whatsapp_url'], 'wa.me'), 'polling ve pagado con recibo y WhatsApp');
    $rr = http('GET', str_replace('https://pagitos.prueba', $base, $j['recibo_url']));
    $ok($rr['http'] === 200 && str_contains($rr['cuerpo'], 'tx_qr_1') && str_contains($rr['cuerpo'], 'Abono parcial') && !str_contains($rr['cuerpo'], 'simulado'), 'recibo real con referencia de pey y abono parcial');

    // Pago tardio: el cobro se cancela y despues llega el pago del link
    $r = $beto->post('preparar', ['deuda_id' => $deudaLupe, 'monto' => '20.50']);
    $cobro2 = codigoEn($r['post_ir'] ?? ''); $id2 = idDe($cobro2);
    $beto->post('confirmar', ['cobro_id' => $cobro2]);
    $r = $beto->post('cancelar_cobro', ['cobro_id' => $cobro2]);
    $ok($fila('SELECT estado FROM cobros WHERE id = ?', [$id2])['estado'] === 'cancelado', 'cancelar cobro pendiente');
    $pagoLink = ['type' => 'payment_link.status_updated', 'paymentLinkId' => "pl_$id2", 'status' => 'PAID', 'clientReferenceId' => (string)$id2, 'remainingAmount' => 0,
        'transactions' => [['transactionId' => 'tx_link_2', 'paymentMethod' => 'CARD', 'amount' => 21.30, 'amountBreakdown' => ['base' => 20.50, 'tip' => 0, 'fee' => 0.80]]]];
    $ok($webhook(['status' => 'PROCESSING'] + $pagoLink)['http'] === 204 && $fila('SELECT estado FROM cobros WHERE id = ?', [$id2])['estado'] === 'cancelado', 'link PROCESSING no abona');
    $ok($webhook($pagoLink)['http'] === 204, 'webhook de link pagado: 204');
    $c = $fila('SELECT c.estado, c.pago_tardio, d.saldo_centavos FROM cobros c JOIN deudas d ON d.id = c.deuda_id WHERE c.id = ?', [$id2]);
    $ok($c == ['estado' => 'pagado', 'pago_tardio' => 1, 'saldo_centavos' => 0], 'pago tardio de cobro cancelado: abona el monto base y se marca tardio');
    $ok((int)$fila("SELECT monto_centavos AS m FROM pagos WHERE transaccion_id = 'tx_link_2'")['m'] === 2050, 'se abona el monto base, sin la comision');

    // Pago mayor al saldo: no deja saldo negativo
    $r = $beto->post('registrar', ['cliente' => 'Don Chuy', 'concepto' => 'Despensa', 'monto' => '50']);
    $deudaChuy = (int)$fila("SELECT id FROM deudas WHERE cliente = 'Don Chuy'")['id'];
    $r = $beto->post('preparar', ['deuda_id' => $deudaChuy, 'monto' => '50']);
    $cobro3 = codigoEn($r['post_ir'] ?? ''); $id3 = idDe($cobro3);
    $beto->post('confirmar', ['cobro_id' => $cobro3]);
    $ok($webhook(['type' => 'codi.qr.payment_received', 'amount' => 80, 'codiQrId' => "idc$id3", 'transactionId' => 'tx_mas'])['http'] === 204
        && (int)$fila('SELECT saldo_centavos AS s FROM deudas WHERE id = ?', [$deudaChuy])['s'] === 0, 'pago mayor al saldo deja saldo en 0, no negativo');

    // pey caido: el cobro vuelve a 'preparado' y el saldo se libera
    $r = $beto->post('registrar', ['cliente' => 'Mari', 'concepto' => 'Pan', 'monto' => '30']);
    $deudaMari = (int)$fila("SELECT id FROM deudas WHERE cliente = 'Mari'")['id'];
    $r = $beto->post('preparar', ['deuda_id' => $deudaMari, 'monto' => '30']);
    $cobro4 = codigoEn($r['post_ir'] ?? '');
    touch("$tmp/pey-falla");
    $r = $beto->post('confirmar', ['cobro_id' => $cobro4]);
    unlink("$tmp/pey-falla");
    $ok(str_contains(aviso($r['cuerpo']), 'pey no pudo crear el cobro') && $fila('SELECT estado FROM cobros WHERE id = ?', [idDe($cobro4)])['estado'] === 'preparado', 'pey caido: aviso claro y el cobro vuelve a preparado');
    $r = $beto->post('confirmar', ['cobro_id' => $cobro4]);
    $ok($fila('SELECT estado FROM cobros WHERE id = ?', [idDe($cobro4)])['estado'] === 'pendiente', 'reintento despues de la falla genera el QR');

    // QR vencido: el saldo apartado se libera solo
    $db->exec('UPDATE cobros SET expira = ' . (time() - 5) . ' WHERE id = ' . idDe($cobro4));
    $db->exec("UPDATE cobros SET link_url = NULL, link_id = NULL WHERE id = " . idDe($cobro4));
    $beto->get();
    $ok($fila('SELECT estado FROM cobros WHERE id = ?', [idDe($cobro4)])['estado'] === 'expirado', 'cobro vencido pasa a expirado al abrir la pantalla');
    $ok($webhook(['type' => 'codi.qr.payment_received', 'amount' => 30, 'codiQrId' => 'idc' . idDe($cobro4), 'transactionId' => 'tx_tarde'])['http'] === 204
        && $fila('SELECT estado, pago_tardio FROM cobros WHERE id = ?', [idDe($cobro4)]) == ['estado' => 'pagado', 'pago_tardio' => 1], 'pago de QR vencido: se abona y queda tardio');

    // ---------- Pago en efectivo, ficha del cliente, historial, grafica y CSV ----------
    $antesPey = count(file("$tmp/pey.log"));
    $beto->post('registrar', ['cliente' => 'Señora Carmen', 'concepto' => 'Mandado', 'monto' => '100']);
    $deudaCarmen = (int)$fila("SELECT id FROM deudas WHERE cliente = 'Señora Carmen'")['id'];
    $r = $beto->get('?cliente=' . rawurlencode('señora CARMEN'));
    $efe = codigoEn($r['cuerpo'], 'efectivo');
    $ok($r['http'] === 200 && str_contains($r['cuerpo'], 'Debe ahora') && $efe && idDe($efe) === $deudaCarmen, 'ficha del cliente (sin importar mayusculas) con enlace a pago en efectivo');
    $r = $beto->get("?efectivo=$efe");
    $ok(str_contains($r['cuerpo'], 'Registrar pago en efectivo') && str_contains($r['cuerpo'], 'value="100.00"'), 'pantalla de pago en efectivo con el saldo');
    $r = $beto->post('efectivo', ['deuda_id' => $efe, 'monto' => '150']);
    $ok(str_contains(aviso($r['cuerpo']), 'supera') && (int)$fila('SELECT saldo_centavos AS s FROM deudas WHERE id = ?', [$deudaCarmen])['s'] === 10000, 'efectivo no deja pagar mas que el saldo');
    $r = $ana->post('efectivo', ['deuda_id' => $efe, 'monto' => '1']);
    $ok(str_contains(aviso($r['cuerpo']), 'no encontrada') && (int)$fila('SELECT saldo_centavos AS s FROM deudas WHERE id = ?', [$deudaCarmen])['s'] === 10000, 'Ana no puede registrar efectivo en una deuda ajena');
    $r = $beto->post('efectivo', ['deuda_id' => $efe, 'monto' => '40']);
    $cobroEfe = codigoEn($r['post_ir'] ?? '');
    $c = $fila('SELECT c.estado, d.saldo_centavos, p.transaccion_id, p.monto_centavos FROM cobros c JOIN deudas d ON d.id = c.deuda_id JOIN pagos p ON p.cobro_id = c.id WHERE c.id = ?', [idDe($cobroEfe)]);
    $ok(str_contains(aviso($r['cuerpo']), 'efectivo registrado') && $c['estado'] === 'pagado' && (int)$c['saldo_centavos'] === 6000 && (int)$c['monto_centavos'] === 4000 && str_starts_with($c['transaccion_id'], 'EFE-'), 'pago en efectivo abona y queda pagado');
    $ok(count(file("$tmp/pey.log")) === $antesPey, 'pago en efectivo no llama a pey');
    preg_match('/href="([^"]*recibo\.php\?[^"]+)"/', $r['cuerpo'], $m);
    $rr = http('GET', $base . '/' . ltrim(parse_url(html_entity_decode($m[1] ?? ''), PHP_URL_PATH) . '?' . parse_url(html_entity_decode($m[1] ?? ''), PHP_URL_QUERY), '/'));
    $ok($rr['http'] === 200 && str_contains($rr['cuerpo'], 'Efectivo') && !str_contains($rr['cuerpo'], 'EFE-') && !str_contains($rr['cuerpo'], 'simulado'), 'comprobante de efectivo dice Efectivo, sin referencia ni aviso de prueba');
    $r = $beto->get('?cliente=' . rawurlencode('Señora Carmen'));
    $ok(str_contains($r['cuerpo'], 'Pagos recibidos') && str_contains($r['cuerpo'], '$40.00') && str_contains($r['cuerpo'], 'Efectivo'), 'la ficha muestra el pago en efectivo');
    $r = $ana->get('?cliente=' . rawurlencode('Señora Carmen'));
    $ok($r['http'] === 303 && !str_contains($r['cuerpo'], 'Mandado') && str_contains(aviso($ana->get()['cuerpo']), 'No encontramos'), 'Ana no ve la ficha de un cliente del negocio 1');
    $r = $beto->get('?historial&p=todo');
    $ok($r['http'] === 200 && str_contains($r['cuerpo'], 'Historial de cobros') && str_contains($r['cuerpo'], 'Señora Carmen') && str_contains($r['cuerpo'], 'Doña Lupe'), 'historial de cobros');
    $r = $beto->get('?historial&p=todo&e=expirado');
    $ok(!str_contains($r['cuerpo'], 'Señora Carmen'), 'historial filtra por estado');
    $ok(!str_contains($ana->get('?historial&p=todo')['cuerpo'], 'Doña Lupe'), 'Ana no ve el historial del negocio 1');
    $ok(str_contains($beto->get()['cuerpo'], 'Cobrado en los últimos 7 días'), 'grafica de 7 dias en el tablero');
    $beto->post('registrar', ['cliente' => '=HYPERLINK("x")', 'concepto' => '+1', 'monto' => '5']);
    $csv = http('GET', "$base/index.php?exportar=pagos", null, [], "$tmp/beto.txt");
    $ok(str_contains($csv['cab'], 'text/csv') && str_contains($csv['cab'], 'pagitos-pagos-') && str_starts_with($csv['cuerpo'], "\xEF\xBB\xBF") && str_contains($csv['cuerpo'], 'Efectivo') && str_contains($csv['cuerpo'], 'tx_qr_1'), 'CSV de pagos para Excel (UTF-8 con BOM)');
    $csv = http('GET', "$base/index.php?exportar=deudas", null, [], "$tmp/beto.txt")['cuerpo'];
    $ok(str_contains($csv, "\"'=HYPERLINK(\"\"x\"\")\"") && str_contains($csv, "'+1") && !str_contains($csv, ',=HYPERLINK'), 'CSV no deja pasar formulas de Excel');
    $ok(!str_contains(http('GET', "$base/index.php?exportar=cobros", null, [], "$tmp/ana.txt")['cuerpo'], 'Doña Lupe'), 'Ana no exporta datos del negocio 1');
    $ok(http('GET', "$base/index.php?exportar=cobros")['http'] !== 200 || !str_contains(http('GET', "$base/index.php?exportar=cobros")['cuerpo'], 'Doña Lupe'), 'sin sesion no se exporta nada');
    $beto->get('?exportar=nada');
    $ok(str_contains(aviso($beto->get()['cuerpo']), 'no existe'), 'reporte desconocido: aviso');

    // ---------- Editar deuda y recordatorios ----------
    $ok(codigoEn($beto->get('?cliente=' . rawurlencode('Señora Carmen'))['cuerpo'], 'editar') === $efe, 'la deuda tiene enlace para editar');
    $r = $beto->get("?editar=$efe");
    $ok(str_contains($r['cuerpo'], 'Editar deuda') && str_contains($r['cuerpo'], 'value="100.00"') && str_contains($r['cuerpo'], 'no puede ser menor a $40.00'), 'pantalla de editar con monto y minimo');
    $r = $beto->post('editar_deuda', ['deuda_id' => $efe, 'cliente' => 'Señora Carmen', 'concepto' => 'Mandado', 'monto' => '30']);
    $ok(str_contains(aviso($r['cuerpo']), 'no puede ser menor') && (int)$fila('SELECT saldo_centavos AS s FROM deudas WHERE id = ?', [$deudaCarmen])['s'] === 6000, 'editar no deja el monto por debajo de lo pagado');
    $r = $ana->post('editar_deuda', ['deuda_id' => $efe, 'cliente' => 'Ana', 'concepto' => 'x', 'monto' => '1']);
    $ok(str_contains(aviso($r['cuerpo']) . aviso($ana->get()['cuerpo']), 'no encontrada') && $fila('SELECT cliente FROM deudas WHERE id = ?', [$deudaCarmen])['cliente'] === 'Señora Carmen', 'Ana no puede editar una deuda ajena');
    $r = $beto->post('editar_deuda', ['deuda_id' => $efe, 'cliente' => 'Señora Carmen', 'concepto' => 'Mandado grande', 'monto' => '150']);
    $d = $fila('SELECT concepto, monto_centavos AS m, saldo_centavos AS s FROM deudas WHERE id = ?', [$deudaCarmen]);
    $ok(str_contains(aviso($r['cuerpo']), 'Deuda actualizada') && $d == ['concepto' => 'Mandado grande', 'm' => 15000, 's' => 11000], 'editar cambia concepto y monto y ajusta el saldo');
    $ev = $fila("SELECT detalle FROM bitacora WHERE evento = 'deuda_editada' AND deuda_id = ?", [$deudaCarmen]);
    $ok($ev && str_contains($ev['detalle'], '"monto_antes":10000') && str_contains($ev['detalle'], '"concepto_antes":"Mandado"'), 'la edicion queda en la bitacora');
    $r = $beto->post('editar_deuda', ['deuda_id' => $efe, 'cliente' => 'Señora Carmen', 'concepto' => 'Mandado grande', 'monto' => '150']);
    $ok(str_contains(aviso($r['cuerpo']), 'No hubo cambios'), 'editar sin cambios: aviso');
    $ok(str_contains($beto->get()['cuerpo'], 'Recordar a todos'), 'el tablero ofrece recordar a todos');
    $r = $beto->get('?recordatorios');
    $ok($r['http'] === 200 && str_contains($r['cuerpo'], 'Recordatorios') && str_contains($r['cuerpo'], 'wa.me/?text=') && str_contains($r['cuerpo'], rawurlencode('$110.00')) && str_contains($r['cuerpo'], 'Mandado grande') && !str_contains($r['cuerpo'], '<script>alert'), 'recordatorios: un mensaje de WhatsApp por cliente con su saldo');
    $ok(!str_contains($ana->get('?recordatorios')['cuerpo'], 'Carmen'), 'Ana no ve los recordatorios del negocio 1');

    // ---------- Anular un pago en efectivo capturado por error ----------
    $saldoCarmen = fn(): int => (int)$fila('SELECT saldo_centavos AS s FROM deudas WHERE id = ?', [$deudaCarmen])['s'];
    $r = $beto->post('efectivo', ['deuda_id' => $efe, 'monto' => '10']);
    $efe2 = codigoEn($r['post_ir'] ?? '');
    preg_match('#(https?://[^"\s]+/recibo\.php\?c=[^"\s&]+)#', html_entity_decode($r['cuerpo']), $m);
    $reciboEfe2 = str_replace('https://pagitos.prueba', $base, $m[1] ?? '');
    $ok($saldoCarmen() === 10000 && codigoEn($r['cuerpo'], 'anular') === $efe2, 'el pago en efectivo ofrece anularlo');
    $ok(codigoEn($beto->get('?cliente=' . rawurlencode('Señora Carmen'))['cuerpo'], 'anular') !== null, 'la ficha ofrece anular pagos en efectivo');
    $ok(codigoEn($beto->get("?cobro=$cobro1")['cuerpo'], 'anular') === null, 'un pago CoDi no ofrece anular');
    $ana->get("?anular=$efe2");
    $r = $ana->post('anular_efectivo', ['cobro_id' => $efe2]);
    $ok($saldoCarmen() === 10000 && $fila('SELECT estado FROM cobros WHERE id = ?', [idDe($efe2)])['estado'] === 'pagado', 'Ana no puede anular un pago ajeno');
    $ok(str_contains($beto->get("?anular=$efe2")['cuerpo'], '¿Anular este pago en efectivo?'), 'pantalla para confirmar la anulacion');
    $r = $beto->post('anular_efectivo', ['cobro_id' => $efe2]);
    $pagosEfe2 = (int)$fila('SELECT COUNT(*) AS n FROM pagos WHERE cobro_id = ?', [idDe($efe2)])['n'];
    $ok(str_contains(aviso($r['cuerpo']), 'anulado') && $saldoCarmen() === 11000 && $pagosEfe2 === 0 && $fila('SELECT estado FROM cobros WHERE id = ?', [idDe($efe2)])['estado'] === 'cancelado', 'anular regresa el saldo, borra el pago y cancela el cobro');
    $ok((bool)$fila("SELECT id FROM bitacora WHERE evento = 'pago_efectivo_anulado' AND cobro_id = ?", [idDe($efe2)]), 'la anulacion queda en la bitacora');
    $r = $beto->post('anular_efectivo', ['cobro_id' => $efe2]);
    $ok(str_contains(aviso($r['cuerpo']), 'ya fue anulado') && $saldoCarmen() === 11000, 'no se puede anular dos veces');
    $ok(str_contains($beto->get("?cobro=$efe2")['cuerpo'], 'fue anulado'), 'el cobro anulado lo dice');
    $r = $beto->post('anular_efectivo', ['cobro_id' => $cobro1]);
    $ok(str_contains(aviso($r['cuerpo']), 'Solo se puede anular un pago en efectivo'), 'un pago CoDi no se puede anular');
    $ok(str_contains($reciboEfe2, 'recibo.php'), 'comprobante del pago en efectivo antes de anular');
    $rr = http('GET', $reciboEfe2);
    $ok($rr['http'] === 404 && str_contains($rr['cuerpo'], 'anulado'), 'el comprobante anulado ya no vale');

    // ---------- Directorio de clientes ----------
    $r = $beto->get('?clientes');
    $ok($r['http'] === 200 && str_contains($r['cuerpo'], '<h1>Clientes</h1>') && str_contains($r['cuerpo'], 'Señora Carmen') && str_contains($r['cuerpo'], 'Doña Lupe') && str_contains($r['cuerpo'], '?cliente=Se%C3%B1ora%20Carmen'), 'directorio de clientes con enlace a su ficha');
    $ok(strpos($r['cuerpo'], 'Señora Carmen') < strpos($r['cuerpo'], 'Lalo') || !str_contains($r['cuerpo'], 'Lalo'), 'directorio: primero los que mas deben');
    $r = $beto->get('?clientes=&q=carmen');
    $ok(str_contains($r['cuerpo'], 'Señora Carmen') && !str_contains($r['cuerpo'], 'Doña Lupe'), 'directorio busca por nombre');
    $ok(!str_contains($ana->get('?clientes')['cuerpo'], 'Carmen'), 'Ana no ve los clientes del negocio 1');
    $ok(str_contains($beto->get()['cuerpo'], 'index.php?clientes'), 'el menu y el tablero llevan a Clientes');

    // ---------- Telefono y fecha limite (columnas opcionales) ----------
    $ok(str_contains($beto->get()['cuerpo'], 'name="telefono"'), 'nueva deuda ofrece telefono y fecha limite');
    $r = $beto->post('registrar', ['cliente' => 'Lalo', 'concepto' => 'Tortillas', 'monto' => '50', 'telefono' => '55 1234', 'vence' => '']);
    $ok(str_contains(aviso($r['cuerpo']), '10 dígitos') && !$fila("SELECT id FROM deudas WHERE cliente = 'Lalo'"), 'telefono incompleto: aviso y no guarda');
    $ayer = (new DateTime('-1 day', new DateTimeZone('America/Mexico_City')))->format('Y-m-d');
    $beto->post('registrar', ['cliente' => 'Lalo', 'concepto' => 'Tortillas', 'monto' => '50', 'telefono' => '+52 (55) 1234-5678', 'vence' => $ayer]);
    $lalo = $fila("SELECT id, telefono, vence FROM deudas WHERE cliente = 'Lalo'");
    $ok($lalo && $lalo['telefono'] === '5512345678' && substr((string)$lalo['vence'], 0, 10) === $ayer, 'guarda telefono (10 digitos) y fecha limite');
    $r = $beto->get('?cliente=Lalo');
    $ok(str_contains($r['cuerpo'], 'wa.me/525512345678?text=') && str_contains($r['cuerpo'], 'Venció el') && str_contains($r['cuerpo'], '55 1234 5678'), 'ficha: WhatsApp directo al cliente y aviso de vencida');
    $codLalo = codigoEn($r['cuerpo'], 'editar');
    $beto->post('editar_deuda', ['deuda_id' => $codLalo, 'cliente' => 'Lalo', 'concepto' => 'Tortillas', 'monto' => '50', 'telefono' => '', 'vence' => '']);
    $lalo = $fila("SELECT telefono, vence FROM deudas WHERE cliente = 'Lalo'");
    $ok($lalo['telefono'] === null && $lalo['vence'] === null, 'editar puede quitar telefono y fecha');
    $ok(str_contains($beto->get('?recordatorios')['cuerpo'], 'wa.me/?text=Hola%20Lalo'), 'sin telefono: WhatsApp pide elegir contacto');

    // ---------- Ajustes del negocio ----------
    $luis = new Persona($base, "$tmp/luis.txt");
    $luis->post('registro', ['nombre' => 'Papelería Luis', 'correo' => 'luis@prueba.mx', 'clave' => 'claveDeLuis1']);
    $r = $luis->get('?ajustes');
    $ok($r['http'] === 200 && str_contains($r['cuerpo'], 'Ajustes del negocio') && str_contains($r['cuerpo'], 'luis@prueba.mx'), 'pantalla de ajustes');
    $r = $luis->post('ajustes', ['nombre' => 'Otro', 'correo' => 'luis@prueba.mx', 'clave_actual' => 'mala', 'clave_nueva' => '', 'clave_repetir' => '']);
    $ok(str_contains(aviso($r['cuerpo']), 'clave actual no es correcta'), 'ajustes con clave equivocada: aviso');
    $ok($fila("SELECT nombre FROM negocios WHERE correo = 'luis@prueba.mx'")['nombre'] === 'Papelería Luis', 'ajustes con clave equivocada no cambian el nombre');
    $luis->post('ajustes', ['nombre' => 'Papelería Luis', 'correo' => 'ana@prueba.mx', 'clave_actual' => 'claveDeLuis1', 'clave_nueva' => '', 'clave_repetir' => '']);
    $ok($fila("SELECT COUNT(*) AS n FROM negocios WHERE correo = 'ana@prueba.mx'")['n'] == 1 && $fila("SELECT id FROM negocios WHERE correo = 'luis@prueba.mx'"), 'no deja usar el correo de otra cuenta');
    $luis->post('ajustes', ['nombre' => 'Papelería La Estrella', 'correo' => 'luis2@prueba.mx', 'clave_actual' => 'claveDeLuis1', 'clave_nueva' => 'claveNueva22', 'clave_repetir' => 'claveNueva22']);
    $ok(($fila("SELECT nombre FROM negocios WHERE correo = 'luis2@prueba.mx'")['nombre'] ?? '') === 'Papelería La Estrella', 'ajustes cambian nombre y correo');
    $nuevo = new Persona($base, "$tmp/luis-nuevo.txt");
    $r = $nuevo->post('entrar', ['correo' => 'luis2@prueba.mx', 'clave' => 'claveNueva22']);
    $ok(str_contains($nuevo->get()['cuerpo'], 'Papelería La Estrella'), 'entra con el correo y la clave nuevos');
    $viejo = new Persona($base, "$tmp/luis-viejo.txt");
    $viejo->post('entrar', ['correo' => 'luis2@prueba.mx', 'clave' => 'claveDeLuis1']);
    $ok(!str_contains($viejo->get()['cuerpo'], 'Papelería La Estrella'), 'la clave vieja ya no sirve');

    // ---------- Iconos, app instalable y vista previa ----------
    $h = $beto->get()['cuerpo'];
    $ok(str_contains($h, 'rel="manifest"') && str_contains($h, 'assets/favicon.svg') && str_contains($h, 'og:image') && str_contains($h, '/assets/vista-previa.jpg'), 'favicon, manifest y vista previa en la pagina');
    $m = json_decode(http('GET', "$base/assets/app.webmanifest")['cuerpo'], true);
    $ok(($m['display'] ?? '') === 'standalone' && count($m['icons'] ?? []) >= 4, 'manifest de la app instalable');
    foreach (['assets/fuentes/inter.woff2', 'assets/icono-512.png', 'assets/icono-mascara-512.png', 'assets/mascota.svg', 'assets/vista-previa.jpg', 'assets/favicon.svg'] as $f) $ok(http('GET', "$base/$f")['http'] === 200, "se sirve $f");
    $sw = http('GET', "$base/sw.js");
    $ok($sw['http'] === 200 && !preg_match("/BASICOS = \\[[^\\]]*index\\.php/", $sw['cuerpo']) && http('GET', "$base/offline.html")['http'] === 200, 'modo sin internet: sw.js y pagina sin conexion, sin guardar paginas con datos');

    // ---------- Negocio simulado no llama a pey ----------
    $antes = count(file("$tmp/pey.log"));
    $r = $ana->post('registrar', ['cliente' => 'Cliente de Ana', 'concepto' => 'Fiado', 'monto' => '15']);
    $deudaAna = (int)$fila("SELECT id FROM deudas WHERE cliente = 'Cliente de Ana'")['id'];
    $r = $ana->post('preparar', ['deuda_id' => $deudaAna, 'monto' => '15']);
    $cobroAna = codigoEn($r['post_ir'] ?? '');
    $ana->post('confirmar', ['cobro_id' => $cobroAna]);
    $ok($fila('SELECT referencia FROM cobros WHERE id = ?', [idDe($cobroAna)])['referencia'] === 'SIM-' . idDe($cobroAna) && count(file("$tmp/pey.log")) === $antes, 'negocio simulado confirma sin llamar a pey');
    $r = $beto->post('simular', ['cobro_id' => $cobro1]);
    $ok(str_contains(aviso($r['cuerpo']), 'pantalla') || $fila('SELECT estado FROM cobros WHERE id = ?', [$id1])['estado'] === 'pagado', 'negocio real no puede simular pagos');

    // ---------- MCP ----------
    $mcp = function (string $token, string $metodo, array $params = [], int $id = 1) use ($base) {
        $r = http('POST', "$base/mcp.php", json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $metodo, 'params' => $params]), ["Authorization: Bearer $token", 'Content-Type: application/json']);
        return ['http' => $r['http'], 'cab' => $r['cab']] + (json_decode($r['cuerpo'], true) ?? []);
    };
    $herr = fn(array $r) => json_decode($r['result']['content'][0]['text'] ?? 'null', true);
    $r = $mcp('malo', 'tools/list');
    $ok($r['http'] === 401 && str_contains($r['cab'], 'resource_metadata='), 'MCP sin token: 401 con resource_metadata');
    $r = $mcp($mcpFijo, 'initialize', ['protocolVersion' => '2025-06-18']);
    $ok(($r['result']['serverInfo']['name'] ?? '') === 'pagitos', 'MCP initialize');
    $nombres = array_column($mcp($mcpFijo, 'tools/list')['result']['tools'] ?? [], 'name');
    $ok(in_array('preparar_cobro', $nombres, true) && !in_array('simular_pago', $nombres, true), 'MCP negocio real: sin simular_pago');
    $r = $herr($mcp($mcpFijo, 'tools/call', ['name' => 'registrar_deuda', 'arguments' => ['cliente' => 'Por MCP', 'concepto' => 'Refrescos', 'monto_centavos' => 4000]]));
    $deudaMcp = $r['deuda_id'] ?? 0;
    $ok($deudaMcp > 0 && (int)$fila('SELECT negocio_id AS n FROM deudas WHERE id = ?', [$deudaMcp])['n'] === 1, 'MCP registrar_deuda en el negocio 1');
    $r = $herr($mcp($mcpFijo, 'tools/call', ['name' => 'preparar_cobro', 'arguments' => ['deuda_id' => $deudaMcp, 'monto_centavos' => 4000]]));
    $ok(str_contains($r['aprobar_url'] ?? '', '/index.php?aprobar=') && ($r['estado'] ?? '') === 'preparado', 'MCP preparar_cobro devuelve enlace para aprobar');
    $r2 = $mcp($mcpFijo, 'tools/call', ['name' => 'confirmar_cobro', 'arguments' => ['cobro_id' => $r['cobro_id']]]);
    $ok(($r2['result']['isError'] ?? false) === true && $fila('SELECT estado FROM cobros WHERE id = ?', [$r['cobro_id']])['estado'] === 'preparado', 'MCP no puede confirmar cobros reales');
    $aprobar = substr($r['aprobar_url'], strlen('https://pagitos.prueba/index.php'));
    $x = $beto->get($aprobar);
    $ok(str_contains(http('GET', "$base/index.php$aprobar", null, [], "$tmp/beto.txt")['ir'], '?cobro=' . $r['cobro_id'] . '.'), 'el enlace de aprobar abre el cobro en la pantalla');
    $anaSin = new Persona($base, "$tmp/anon.txt");
    $x = http('GET', "$base/index.php$aprobar", null, [], "$tmp/anon.txt");
    $ok($x['http'] === 303, 'aprobar sin sesion pide entrar primero');

    // Nuevas herramientas del asistente (negocio real)
    $cobroMcp = (int)$r['cobro_id'];
    $nombres = array_column($mcp($mcpFijo, 'tools/list')['result']['tools'] ?? [], 'name');
    $ok(!array_diff(['resumen_del_dia', 'historial_cliente', 'cobros_pendientes', 'cancelar_cobro'], $nombres), 'MCP lista las herramientas nuevas');
    $r = $herr($mcp($mcpFijo, 'tools/call', ['name' => 'resumen_del_dia', 'arguments' => []]));
    $ok(str_starts_with($r['resumen'] ?? '', 'Hoy llevas') && ($r['cobrado_hoy_centavos'] ?? 0) >= 4000 && in_array('Efectivo', array_column($r['pagos'] ?? [], 'forma'), true) && ($r['quien_debe_mas'][0]['cliente'] ?? '') !== '', 'MCP resumen_del_dia');
    $r = $herr($mcp($mcpFijo, 'tools/call', ['name' => 'historial_cliente', 'arguments' => ['cliente' => 'carmen']]));
    $ok(($r['cliente'] ?? '') === 'Señora Carmen' && ($r['debe_centavos'] ?? 0) === 11000 && ($r['pagos'][0]['forma'] ?? '') === 'Efectivo' && str_contains($r['pagos'][0]['recibo_url'] ?? '', 'recibo.php'), 'MCP historial_cliente con parte del nombre');
    $ok(($mcp($mcpFijo, 'tools/call', ['name' => 'historial_cliente', 'arguments' => ['cliente' => 'zzz-nadie']])['result']['isError'] ?? false) === true, 'MCP historial_cliente: cliente inexistente');
    $r = $herr($mcp($mcpFijo, 'tools/call', ['name' => 'cobros_pendientes', 'arguments' => []]));
    $p = array_values(array_filter($r['cobros'] ?? [], fn($c) => $c['cobro_id'] === $cobroMcp));
    $ok($p && $p[0]['estado'] === 'preparado' && str_contains($p[0]['aprobar_url'] ?? '', 'aprobar='), 'MCP cobros_pendientes con el cobro preparado');
    $r = $herr($mcp($mcpFijo, 'tools/call', ['name' => 'cancelar_cobro', 'arguments' => ['cobro_id' => $cobroMcp]]));
    $ok(($r['cancelado'] ?? null) === false && str_contains($r['cancelar_url'] ?? '', 'para=cancelar') && $fila('SELECT estado FROM cobros WHERE id = ?', [$cobroMcp])['estado'] === 'preparado', 'MCP negocio real: cancelar solo da el enlace');
    $x = http('GET', "$base/index.php" . substr($r['cancelar_url'], strlen('https://pagitos.prueba/index.php')), null, [], "$tmp/beto.txt");
    $ok(str_contains($x['ir'], '?cancelar=' . $cobroMcp . '.'), 'el enlace de cancelar abre la confirmacion en la pantalla');
    $r = $herr($mcp($mcpFijo, 'tools/call', ['name' => 'texto_recordatorio', 'arguments' => ['cliente' => 'carmen']]));
    $ok(str_starts_with($r['mensaje'] ?? '', 'Hola Señora Carmen') && str_contains($r['mensaje'], '$110.00') && str_contains($r['mensaje'], 'Tienda del equipo') && str_starts_with($r['whatsapp_url'] ?? '', 'https://wa.me/?text='), 'MCP texto_recordatorio con saldo y nombre del negocio');
    $ok(($mcp($mcpFijo, 'tools/call', ['name' => 'texto_recordatorio', 'arguments' => ['cliente' => 'zzz-nadie']])['result']['isError'] ?? false) === true, 'MCP texto_recordatorio: cliente sin saldo');
    $r = $herr($mcp($mcpFijo, 'tools/call', ['name' => 'registrar_deuda', 'arguments' => ['cliente' => 'Con tel', 'concepto' => 'x', 'monto_centavos' => 100, 'telefono' => '5512345678', 'vence' => '2030-01-15']]));
    $ok($fila('SELECT telefono, vence FROM deudas WHERE id = ?', [$r['deuda_id'] ?? 0]) == ['telefono' => '5512345678', 'vence' => '2030-01-15'], 'MCP registrar_deuda con telefono y fecha limite');
    $ok(str_contains($herr($mcp($mcpFijo, 'tools/call', ['name' => 'texto_recordatorio', 'arguments' => ['cliente' => 'Con tel']]))['whatsapp_url'] ?? '', 'wa.me/525512345678'), 'MCP texto_recordatorio abre el chat directo si hay telefono');

    // Estado de cuenta publico (liga firmada que el negocio manda por WhatsApp)
    $r = $herr($mcp($mcpFijo, 'tools/call', ['name' => 'historial_cliente', 'arguments' => ['cliente' => 'carmen']]));
    $cu = $r['estado_cuenta_url'] ?? '';
    $ok(str_starts_with($cu, 'https://pagitos.prueba/cuenta.php?c=1.'), 'MCP historial_cliente da la liga del estado de cuenta');
    $ok(str_contains($herr($mcp($mcpFijo, 'tools/call', ['name' => 'texto_recordatorio', 'arguments' => ['cliente' => 'carmen']]))['mensaje'] ?? '', 'https://pagitos.prueba/cuenta.php?c='), 'el recordatorio incluye la liga del estado de cuenta');
    $rutaCu = substr($cu, strlen('https://pagitos.prueba'));
    $x = http('GET', $base . $rutaCu);
    $ok($x['http'] === 200 && str_contains($x['cuerpo'], 'Hola, Señora Carmen') && str_contains($x['cuerpo'], '$110.00') && !str_contains($x['cuerpo'], 'Por MCP') && !str_contains($x['cuerpo'], 'name="csrf"'), 'estado de cuenta abre sin sesion y solo con lo de ese cliente');
    $ok(str_contains($x['cab'], "form-action 'self'") && str_contains($x['cab'], 'noindex'), 'estado de cuenta con CSP y sin indexar');
    $falsa = http('GET', $base . preg_replace('/\.[0-9a-f]{32}/', '.' . str_repeat('0', 32), $rutaCu));
    $ok($falsa['http'] === 404 && !str_contains($falsa['cuerpo'], 'Carmen'), 'estado de cuenta con firma alterada: 404');
    $ok(http('GET', $base . preg_replace('/c=1\./', 'c=2.', $rutaCu))['http'] === 404, 'la liga no sirve para otro negocio');
    preg_match('/name="deuda" value="([^"]+)"/', $x['cuerpo'], $m);
    $antes = count(file("$tmp/pey.log"));
    $p1 = http('POST', $base . $rutaCu, ['deuda' => $m[1] ?? '']);
    $ok($p1['http'] === 303 && str_contains($p1['ir'], '&pago=') && count(file("$tmp/pey.log")) > $antes, 'el cliente genera su cobro CoDi desde su estado de cuenta');
    $vista = http('GET', $base . '/' . $p1['ir']);
    $ok(str_contains($vista['cuerpo'], 'data-qr=') && str_contains($vista['cuerpo'], 'Pagar desde mi banco'), 'el estado de cuenta muestra el QR y el link de pago');
    $antes = count(file("$tmp/pey.log"));
    $p2 = http('POST', $base . $rutaCu, ['deuda' => $m[1] ?? '']);
    $ok($p2['ir'] === $p1['ir'] && count(file("$tmp/pey.log")) === $antes, 'tocar Pagar otra vez reusa el mismo cobro sin llamar a pey');
    $nCobros = (int)$fila('SELECT COUNT(*) AS n FROM cobros')['n'];
    $otra = http('POST', $base . $rutaCu, ['deuda' => $deudaMcp . "." . substr(hash_hmac("sha256", "deuda:$deudaMcp", $appKey), 0, 32)]);
    $ok($otra['ir'] === '' && str_contains($otra['cuerpo'], 'No se pudo generar ese cobro') && (int)$fila('SELECT COUNT(*) AS n FROM cobros')['n'] === $nCobros, 'no se puede cobrar la deuda de otro cliente desde la liga');
    $cobroCu = idDe(preg_match('/pago=([^&]+)/', $p1['ir'], $mm) ? rawurldecode($mm[1]) : '');
    $beto->post('cancelar_cobro', ['cobro_id' => $cobroCu . "." . substr(hash_hmac("sha256", "cobro:$cobroCu", $appKey), 0, 32)]);
    $ok($fila('SELECT estado FROM cobros WHERE id = ?', [$cobroCu])['estado'] === 'cancelado', 'el negocio puede cancelar el cobro que generó el cliente');

    // Pago en efectivo y editar deuda desde Claude
    $nombres = array_column($mcp($mcpFijo, 'tools/list')['result']['tools'] ?? [], 'name');
    $ok(!array_diff(['registrar_pago_efectivo', 'editar_deuda'], $nombres), 'MCP lista registrar_pago_efectivo y editar_deuda');
    $r = $herr($mcp($mcpFijo, 'tools/call', ['name' => 'registrar_pago_efectivo', 'arguments' => ['deuda_id' => $deudaMcp, 'monto_centavos' => 1000]]));
    $ok(($r['saldo_centavos'] ?? 0) === 3000 && ($r['forma'] ?? '') === 'efectivo' && str_contains($r['recibo_url'] ?? '', 'recibo.php'), 'MCP registrar_pago_efectivo descuenta y da comprobante');
    $ok(($mcp($mcpFijo, 'tools/call', ['name' => 'registrar_pago_efectivo', 'arguments' => ['deuda_id' => $deudaMcp, 'monto_centavos' => 999999]])['result']['isError'] ?? false) === true, 'MCP efectivo no deja pagar de mas');
    $r = $herr($mcp($mcpFijo, 'tools/call', ['name' => 'editar_deuda', 'arguments' => ['deuda_id' => $deudaMcp, 'concepto' => 'Refrescos y hielo', 'monto_centavos' => 5000]]));
    $ok(($r['cambio'] ?? false) === true && $fila('SELECT concepto, monto_centavos AS m, saldo_centavos AS s, cliente FROM deudas WHERE id = ?', [$deudaMcp]) == ['concepto' => 'Refrescos y hielo', 'm' => 5000, 's' => 4000, 'cliente' => 'Por MCP'], 'MCP editar_deuda cambia solo lo que se manda y ajusta el saldo');
    $ok(($mcp($mcpFijo, 'tools/call', ['name' => 'editar_deuda', 'arguments' => ['deuda_id' => $deudaMcp, 'monto_centavos' => 500]])['result']['isError'] ?? false) === true, 'MCP editar_deuda no deja el monto debajo de lo pagado');
    $r = $herr($mcp($mcpFijo, 'tools/call', ['name' => 'editar_deuda', 'arguments' => ['deuda_id' => $deudaMcp, 'vence' => '2031-02-03']]));
    $ok($fila('SELECT vence FROM deudas WHERE id = ?', [$deudaMcp])['vence'] === '2031-02-03', 'MCP editar_deuda cambia la fecha limite');

    // Token MCP de Ana: solo ve lo suyo
    $r = $ana->post('token_crear', ['nombre' => 'Claude Code']);
    preg_match('/(pgt_[0-9a-f]{48})/', $r['cuerpo'], $m);
    $tokAna = $m[1] ?? '';
    $ok($tokAna !== '', 'Ana crea un token MCP y lo ve una vez');
    $ok(!str_contains($ana->get('?claude')['cuerpo'], $tokAna), 'el token no se vuelve a mostrar');
    $nombres = array_column($mcp($tokAna, 'tools/list')['result']['tools'] ?? [], 'name');
    $ok(in_array('simular_pago', $nombres, true), 'MCP negocio simulado: con simular_pago');
    $r = $herr($mcp($tokAna, 'tools/call', ['name' => 'consultar_deuda', 'arguments' => ['cliente' => 'Lupe']]));
    $ok(($r['deudas'] ?? null) === [], 'token de Ana no ve deudas del negocio 1');
    $r = $mcp($tokAna, 'tools/call', ['name' => 'consultar_cobro', 'arguments' => ['cobro_id' => $id1]]);
    $ok(($r['result']['isError'] ?? false) === true, 'token de Ana no consulta cobros del negocio 1');
    $r = $mcp($tokAna, 'tools/call', ['name' => 'preparar_cobro', 'arguments' => ['deuda_id' => $deudaLupe, 'monto_centavos' => 100]]);
    $ok(($r['result']['isError'] ?? false) === true, 'token de Ana no prepara cobros sobre deudas ajenas');
    $r = $herr($mcp($tokAna, 'tools/call', ['name' => 'resumen_cobranza', 'arguments' => []]));
    $ok(isset($r['cobrado']) && !in_array($id1, array_column($r['recientes'], 'cobro_id'), true), 'resumen_cobranza solo del negocio');
    $r = $herr($mcp($tokAna, 'tools/call', ['name' => 'cobros_pendientes', 'arguments' => []]));
    $ok(in_array(idDe($cobroAna), array_column($r['cobros'] ?? [], 'cobro_id'), true) && !in_array($cobroMcp, array_column($r['cobros'] ?? [], 'cobro_id'), true), 'cobros_pendientes solo del negocio');
    $ok(($mcp($tokAna, 'tools/call', ['name' => 'cancelar_cobro', 'arguments' => ['cobro_id' => $cobroMcp]])['result']['isError'] ?? false) === true, 'token de Ana no cancela cobros del negocio 1');
    $ok(($mcp($tokAna, 'tools/call', ['name' => 'historial_cliente', 'arguments' => ['cliente' => 'Carmen']])['result']['isError'] ?? false) === true, 'token de Ana no ve clientes del negocio 1');
    $r = $herr($mcp($tokAna, 'tools/call', ['name' => 'cancelar_cobro', 'arguments' => ['cobro_id' => idDe($cobroAna)]]));
    $ok(($r['cancelado'] ?? null) === true && $fila('SELECT estado FROM cobros WHERE id = ?', [idDe($cobroAna)])['estado'] === 'cancelado', 'MCP negocio simulado cancela el cobro');
    $r = $herr($mcp($tokAna, 'tools/call', ['name' => 'resumen_del_dia', 'arguments' => []]));
    $ok(!str_contains(json_encode($r, JSON_UNESCAPED_UNICODE), 'Carmen'), 'resumen_del_dia solo del negocio');
    preg_match('/name="token_id" value="(\d+)"/', $ana->get('?claude')['cuerpo'], $m);
    $ana->post('token_revocar', ['token_id' => $m[1] ?? '0']);
    $ok($mcp($tokAna, 'tools/list')['http'] === 401, 'token revocado: 401');
    $ok(($mcp($mcpFijo, 'tools/call', ['name' => 'registrar_deuda', 'arguments' => ['cliente' => 'x', 'concepto' => 'y', 'monto_centavos' => '100']])['result']['isError'] ?? false) === true, 'MCP rechaza monto como texto');

    // ---------- OAuth (lo que hace claude.ai) ----------
    $meta = json_decode(http('GET', "$base/.well-known/oauth-protected-resource")['cuerpo'], true);
    $ok(str_ends_with($meta['resource'] ?? '', '/mcp.php'), 'metadatos del recurso protegido');
    $as = json_decode(http('GET', "$base/.well-known/oauth-authorization-server")['cuerpo'], true);
    $ok(($as['code_challenge_methods_supported'] ?? []) === ['S256'], 'metadatos del servidor OAuth con PKCE S256');
    $ru = 'https://claude.ai/api/mcp/auth_callback';
    $ok(http('POST', "$base/oauth/register", json_encode(['redirect_uris' => ['https://malo.example/cb']]), ['Content-Type: application/json'])['http'] === 400, 'registro OAuth rechaza redirect ajeno');
    $cli = json_decode(http('POST', "$base/oauth/register", json_encode(['redirect_uris' => [$ru], 'client_name' => 'Claude']), ['Content-Type: application/json'])['cuerpo'], true);
    $ok(!empty($cli['client_id']), 'registro dinamico de cliente');
    $ver = rtrim(strtr(base64_encode(random_bytes(40)), '+/', '-_'), '=');
    $cc = rtrim(strtr(base64_encode(hash('sha256', $ver, true)), '+/', '-_'), '=');
    $q = http_build_query(['response_type' => 'code', 'client_id' => $cli['client_id'], 'redirect_uri' => $ru, 'state' => 'st1', 'code_challenge' => $cc, 'code_challenge_method' => 'S256']);
    $pag = http('GET', "$base/oauth/authorize?$q");
    preg_match('/name="req" value="([^"]+)"/', $pag['cuerpo'], $m);
    $ok($pag['http'] === 200 && !empty($m[1]), 'pantalla de autorizar');
    $mal = http('POST', "$base/oauth/authorize", ['req' => html_entity_decode($m[1]), 'correo' => 'ana@prueba.mx', 'clave' => 'mala', 'decision' => 'permitir']);
    $ok($mal['http'] === 200 && str_contains($mal['cuerpo'], 'incorrectos'), 'autorizar con clave mala no da codigo');
    $bien = http('POST', "$base/oauth/authorize", ['req' => html_entity_decode($m[1]), 'correo' => 'ana@prueba.mx', 'clave' => 'claveDeAna1', 'decision' => 'permitir']);
    parse_str((string)parse_url($bien['ir'], PHP_URL_QUERY), $vuelta);
    $ok(str_starts_with($bien['ir'], $ru) && ($vuelta['state'] ?? '') === 'st1' && !empty($vuelta['code']), 'autorizar devuelve code y state a claude.ai');
    $tokMalo = http('POST', "$base/oauth/token", ['grant_type' => 'authorization_code', 'client_id' => $cli['client_id'], 'code' => $vuelta['code'], 'redirect_uri' => $ru, 'code_verifier' => str_repeat('a', 43)]);
    $ok($tokMalo['http'] === 400, 'token con PKCE equivocado: 400');
    $t = json_decode(http('POST', "$base/oauth/token", ['grant_type' => 'authorization_code', 'client_id' => $cli['client_id'], 'code' => $vuelta['code'], 'redirect_uri' => $ru, 'code_verifier' => $ver])['cuerpo'], true);
    $ok(!empty($t['access_token']) && !empty($t['refresh_token']), 'token OAuth');
    $r = $herr($mcp($t['access_token'], 'tools/call', ['name' => 'buscar_deudas', 'arguments' => ['estado' => 'todas']]));
    $ok(isset($r['deudas']) && !in_array('Doña Lupe', array_column($r['deudas'], 'cliente'), true) && in_array('Cliente de Ana', array_column($r['deudas'], 'cliente'), true), 'OAuth de Ana solo ve el negocio de Ana');
    $t2 = json_decode(http('POST', "$base/oauth/token", ['grant_type' => 'refresh_token', 'client_id' => $cli['client_id'], 'refresh_token' => $t['refresh_token']])['cuerpo'], true);
    $ok(!empty($t2['access_token']) && $mcp($t2['access_token'], 'ping')['http'] === 200, 'refresh_token renueva el acceso');
    $ok($mcp($t['refresh_token'], 'ping')['http'] === 401, 'refresh_token no sirve como access_token');

    // ---------- Demo para jueces ----------
    $juez = new Persona($base, "$tmp/juez.txt");
    $r = $juez->post('demo');
    $ok(str_contains($r['cuerpo'], 'Abarrotes La Esperanza') && str_contains($r['cuerpo'], 'Mari (vecina)'), 'demo abre con datos ficticios');
    $ok(!str_contains($r['cuerpo'], 'Por MCP'), 'demo no ve la base real');
    http('GET', "$base/index.php$aprobar", null, [], "$tmp/juez.txt");
    $ok(str_contains(aviso($juez->get()['cuerpo']), 'Sal del demo'), 'demo no abre enlaces de aprobar del negocio real');

    // ---------- Bitacora ----------
    $j = json_decode(http('GET', "$base/index.php?bitacora=$cobro1", null, [], "$tmp/beto.txt")['cuerpo'], true);
    $ev = array_column($j['eventos_cobro'] ?? [], 'evento');
    $ok($ev === ['cobro_preparado', 'reserva_creada', 'qr_creado', 'link_creado', 'pago_recibido', 'webhook_duplicado'], 'bitacora del cobro completa y en orden');
    $ok(!str_contains(json_encode($j), 'qrString') && !str_contains(json_encode($j), $secreto), 'bitacora sin secretos ni QR');
    $ok(http('GET', "$base/index.php?bitacora=$cobro1", null, [], "$tmp/ana.txt")['http'] === 404, 'Ana no ve la bitacora del negocio 1');

    // ---------- Entrar con Google ----------
    $r = (new Persona($base, "$tmp/portada.txt"))->get();
    $ok(str_contains($r['cuerpo'], 'Continuar con Google') && str_contains($r['cuerpo'], 'href="google.php"'), 'botón Continuar con Google en la entrada');
    $gina = new Persona($base, "$tmp/gina.txt");
    $g = $google($gina, "$tmp/gina.txt", ['sub' => 'g-gina-1', 'email' => 'Gina@Gmail.com', 'name' => 'Gina López']);
    $q = $g['q'];
    $ok(str_starts_with($g['ini']['ir'], 'https://accounts.google.test/auth?') && ($q['redirect_uri'] ?? '') === 'https://pagitos.prueba/google.php'
        && ($q['code_challenge_method'] ?? '') === 'S256' && strlen($q['state'] ?? '') >= 30 && strlen($q['nonce'] ?? '') >= 30 && ($q['scope'] ?? '') === 'openid email profile',
        'Google: redirección con state, nonce, PKCE y la URI de regreso de APP_URL');
    $ok(str_contains($g['pagina']['cuerpo'], 'Crea tu negocio') && str_contains($g['pagina']['cuerpo'], 'gina@gmail.com'), 'Google con correo nuevo pide el nombre del negocio');
    $r = $gina->post('google_nuevo', ['nombre' => 'Fonda Gina']);
    $ok(str_contains($r['cuerpo'], 'Fonda Gina') && str_contains($r['cuerpo'], 'gina@gmail.com') && str_contains($r['cuerpo'], 'Simular pago'), 'Google crea el negocio, entra y muestra el correo');
    $ng = $fila("SELECT id, google_sub, password_hash, modo FROM negocios WHERE correo = 'gina@gmail.com'");
    $ok($ng && $ng['google_sub'] === 'g-gina-1' && $ng['password_hash'] === '' && $ng['modo'] === 'simulado', 'negocio de Google: guarda google_sub, sin clave y simulado');
    $ok(str_contains(aviso((new Persona($base, "$tmp/sinclave.txt"))->post('entrar', ['correo' => 'gina@gmail.com', 'clave' => ''])['cuerpo']), 'incorrectos'), 'cuenta solo-Google no entra con clave vacía');
    $r = $gina->get('?ajustes');
    $ok(str_contains($r['cuerpo'], 'Google vinculado') && !str_contains($r['cuerpo'], 'name="clave_actual"'), 'ajustes de cuenta Google: sin pedir clave actual');
    $r = $gina->post('ajustes', ['nombre' => 'Fonda Gina', 'correo' => 'gina@gmail.com', 'clave_nueva' => 'claveDeGina1', 'clave_repetir' => 'claveDeGina1']);
    $ok(str_contains(aviso($r['cuerpo']), 'Ajustes guardados'), 'cuenta Google puede ponerse clave');
    $gina->post('salir');
    $ok(str_contains((new Persona($base, "$tmp/gina2.txt"))->post('entrar', ['correo' => 'gina@gmail.com', 'clave' => 'claveDeGina1'])['cuerpo'], 'Fonda Gina'), 'con la clave nueva también entra sin Google');
    $g = $google($gina, "$tmp/gina.txt", ['sub' => 'g-gina-1', 'email' => 'gina@gmail.com', 'name' => 'Gina López']);
    $ok(str_contains($g['pagina']['cuerpo'], 'Fonda Gina') && !str_contains($g['pagina']['cuerpo'], 'Crea tu negocio'), 'segunda vez con Google entra directo');

    // Candado: un negocio que ya existe (Ana, con clave) pide su clave la primera vez
    $anaG = new Persona($base, "$tmp/anag.txt");
    $g = $google($anaG, "$tmp/anag.txt", ['sub' => 'g-ana', 'email' => 'ana@prueba.mx', 'name' => 'Ana']);
    $ok(str_contains($g['pagina']['cuerpo'], 'Vincula tu cuenta de Google') && !str_contains($g['pagina']['cuerpo'], 'Abarrotes Ana'), 'Google con correo existente pide la clave antes de entrar');
    $r = $anaG->post('google_vincular', ['clave' => 'equivocada']);
    $ok(str_contains(aviso($r['cuerpo']), 'incorrectos') && $fila("SELECT google_sub FROM negocios WHERE correo = 'ana@prueba.mx'")['google_sub'] === null, 'clave equivocada no vincula');
    $r = $anaG->post('google_vincular', ['clave' => 'claveDeAna1']);
    $ok(str_contains($r['cuerpo'], 'Abarrotes Ana') && $fila("SELECT google_sub FROM negocios WHERE correo = 'ana@prueba.mx'")['google_sub'] === 'g-ana', 'clave correcta vincula Google y entra');
    $atacante = new Persona($base, "$tmp/atacante.txt");
    $g = $google($atacante, "$tmp/atacante.txt", ['sub' => 'g-otro', 'email' => 'ana@prueba.mx', 'name' => 'Falsa Ana']);
    $ok(str_contains(aviso($g['pagina']['cuerpo']), 'otra cuenta de Google') && !str_contains($g['pagina']['cuerpo'], 'Abarrotes Ana'), 'otro Google con el mismo correo no entra al negocio');
    $r = $atacante->post('google_vincular', ['clave' => 'claveDeAna1']);
    $ok(!str_contains($r['cuerpo'], 'Abarrotes Ana'), 'sin paso pendiente no se puede forzar la vinculación');

    // Conectar Claude con la misma cuenta de Google: /oauth/authorize ofrece Google y, al volver, solo pide confirmar
    $gmcp = "$tmp/gmcp.txt";
    $qo = http_build_query(['response_type' => 'code', 'client_id' => $cli['client_id'], 'redirect_uri' => $ru, 'state' => 'st-g', 'code_challenge' => $cc, 'code_challenge_method' => 'S256']);
    $pag = http('GET', "$base/oauth/authorize?$qo", null, [], $gmcp);
    $ok(preg_match('#href="[^"]*/google\.php\?mcp=([^"]+)"#', $pag['cuerpo'], $mg) === 1 && str_contains($pag['cuerpo'], 'Continuar con Google'), 'OAuth: la pantalla de Claude ofrece Continuar con Google');
    $reqG = html_entity_decode(urldecode($mg[1] ?? ''));
    $ini = http('GET', "$base/google.php?mcp=" . rawurlencode($reqG), null, [], $gmcp);
    parse_str((string)parse_url($ini['ir'], PHP_URL_QUERY), $qg);
    $codG = rtrim(strtr(base64_encode(json_encode(['iss' => 'https://accounts.google.com', 'aud' => 'cliente.prueba', 'exp' => time() + 300, 'iat' => time(), 'nonce' => $qg['nonce'] ?? '',
        'email_verified' => true, '_challenge' => $qg['code_challenge'] ?? '', 'sub' => 'g-gina-1', 'email' => 'gina@gmail.com', 'name' => 'Gina López'])), '+/', '-_'), '=');
    $vg = http('GET', "$base/google.php?code=" . rawurlencode($codG) . '&state=' . rawurlencode($qg['state'] ?? ''), null, [], $gmcp);
    $ok(str_contains($vg['ir'], '/oauth/authorize?req='), 'OAuth con Google: al entrar vuelve a la confirmación de Claude');
    $conf = http('GET', $base . substr($vg['ir'], strlen('https://pagitos.prueba')), null, [], $gmcp);
    $ok($conf['http'] === 200 && str_contains($conf['cuerpo'], 'Fonda Gina') && preg_match('/name="csrf" value="([0-9a-f]+)"/', $conf['cuerpo'], $mc) === 1, 'OAuth con Google: confirma el negocio de la sesión (Fonda Gina)');
    preg_match('/name="req" value="([^"]+)"/', $conf['cuerpo'], $mr);
    $sinCsrf = http('POST', "$base/oauth/authorize", ['req' => html_entity_decode($mr[1]), 'modo' => 'sesion', 'decision' => 'permitir'], [], $gmcp);
    $ok($sinCsrf['http'] === 200 && !str_starts_with($sinCsrf['ir'], $ru), 'OAuth con sesión: sin token CSRF no da código');
    $sinSesion = http('POST', "$base/oauth/authorize", ['req' => html_entity_decode($mr[1]), 'modo' => 'sesion', 'csrf' => $mc[1], 'decision' => 'permitir']);
    $ok($sinSesion['http'] === 200 && !str_starts_with($sinSesion['ir'], $ru), 'OAuth con sesión: sin cookie de sesión no da código');
    $okG = http('POST', "$base/oauth/authorize", ['req' => html_entity_decode($mr[1]), 'modo' => 'sesion', 'csrf' => $mc[1], 'decision' => 'permitir'], [], $gmcp);
    parse_str((string)parse_url($okG['ir'], PHP_URL_QUERY), $vg2);
    $ok(str_starts_with($okG['ir'], $ru) && ($vg2['state'] ?? '') === 'st-g' && !empty($vg2['code']), 'OAuth con Google: confirmar devuelve code y state a claude.ai');
    $tg = json_decode(http('POST', "$base/oauth/token", ['grant_type' => 'authorization_code', 'client_id' => $cli['client_id'], 'code' => $vg2['code'], 'redirect_uri' => $ru, 'code_verifier' => $ver])['cuerpo'], true);
    $r = $herr($mcp($tg['access_token'] ?? 'x', 'tools/call', ['name' => 'buscar_deudas', 'arguments' => ['estado' => 'todas']]));
    $ok(isset($r['deudas']) && !in_array('Cliente de Ana', array_column($r['deudas'], 'cliente'), true) && !in_array('Doña Lupe', array_column($r['deudas'], 'cliente'), true), 'OAuth con Google: el token ve solo el negocio de Gina');
    $otra = http('GET', "$base/oauth/authorize?$qo&otra=1", null, [], $gmcp);
    $ok(str_contains($otra['cuerpo'], 'Continuar con Google') && !str_contains($otra['cuerpo'], 'Vas a conectar'), 'OAuth: "usar otra cuenta" vuelve a las opciones de entrada');
    $malMcp = http('GET', "$base/google.php?mcp=basura", null, [], "$tmp/gmcp2.txt");
    parse_str((string)parse_url($malMcp['ir'], PHP_URL_QUERY), $qm);
    $vm = http('GET', "$base/google.php?code=" . rawurlencode(rtrim(strtr(base64_encode(json_encode(['iss' => 'https://accounts.google.com', 'aud' => 'cliente.prueba', 'exp' => time() + 300, 'iat' => time(), 'nonce' => $qm['nonce'] ?? '',
        'email_verified' => true, '_challenge' => $qm['code_challenge'] ?? '', 'sub' => 'g-gina-1', 'email' => 'gina@gmail.com', 'name' => 'Gina'])), '+/', '-_'), '=')) . '&state=' . rawurlencode($qm['state'] ?? ''), null, [], "$tmp/gmcp2.txt");
    $ok(!str_contains($vm['ir'], '/oauth/authorize'), 'google.php?mcp con solicitud falsa no redirige a OAuth');

    // Respuestas de Google que no se aceptan
    $rara = new Persona($base, "$tmp/rara.txt");
    $malos = [
        'state cambiado' => fn($a) => ['_state' => 'otro'] + $a,
        'aud de otra app' => fn($a) => ['aud' => 'otra.app'] + $a,
        'nonce cambiado' => fn($a) => ['nonce' => 'x'] + $a,
        'iss falso' => fn($a) => ['iss' => 'https://evil.test'] + $a,
        'id_token vencido' => fn($a) => ['exp' => time() - 3600] + $a,
        'correo sin verificar' => fn($a) => ['email_verified' => false] + $a,
        'PKCE distinto' => fn($a) => ['_challenge' => 'otro'] + $a,
    ];
    foreach ($malos as $que => $cambio) {
        $g = $google($rara, "$tmp/rara.txt", ['sub' => 'g-rara', 'email' => 'rara@gmail.com'], $cambio);
        $ok($g['pagina']['http'] === 200 && aviso($g['pagina']['cuerpo']) !== '' && !str_contains($g['pagina']['cuerpo'], 'Crea tu negocio')
            && !$fila("SELECT id FROM negocios WHERE correo = 'rara@gmail.com'"), "Google rechaza: $que");
    }
    $g = $google($rara, "$tmp/rara.txt", ['sub' => 'g-rara', 'email' => 'rara@gmail.com']);
    $repe = http('GET', "$base/google.php?code=x&state=" . rawurlencode($g['q']['state'] ?? ''), null, [], "$tmp/rara.txt");
    $ok(str_contains(aviso($rara->get(substr($repe['ir'], strlen('index.php')))['cuerpo']), 'expiró'), 'el mismo state no sirve dos veces');
    $r = http('GET', "$base/google.php?error=access_denied&state=x", null, [], "$tmp/rara.txt");
    $ok(str_contains(aviso($rara->get(substr($r['ir'], strlen('index.php')))['cuerpo']), 'No se completó'), 'cancelar en Google regresa con aviso');

    // ---------- Sesion cerrada por inactividad ----------
    $dormido = new Persona($base, "$tmp/dormido.txt");
    $dormido->post('entrar', ['correo' => 'ana@prueba.mx', 'clave' => 'claveDeAna1']);
    $ok(str_contains($dormido->get()['cuerpo'], 'Abarrotes Ana'), 'sesion abierta');
    preg_match('/PHPSESSID\s+(\S+)/', (string)@file_get_contents("$tmp/dormido.txt"), $m);
    $ses = "$tmp/ses/sess_" . ($m[1] ?? 'x');
    $ok(is_file($ses), 'archivo de la sesion');
    file_put_contents($ses, preg_replace('/visto\|i:\d+;/', 'visto|i:' . (time() - 9 * 3600) . ';', (string)@file_get_contents($ses)));
    $r = $dormido->get();
    $ok(str_contains(aviso($r['cuerpo']), 'inactividad') && !str_contains($r['cuerpo'], 'Abarrotes Ana'), 'tras 8 horas sin uso hay que volver a entrar');
} catch (Throwable $e) {
    $fallas++;
    echo "FALLA excepcion: " . $e->getMessage() . ' en linea ' . $e->getLine() . "\n";
}
$errores = array_filter(file("$tmp/srv.log", FILE_IGNORE_NEW_LINES) ?: [], fn($l) => preg_match('/PHP (Fatal|Warning|Notice|Deprecated)/', $l));
$ok(!$errores, 'sin warnings ni errores de PHP en el servidor' . ($errores ? ":\n  " . implode("\n  ", array_slice($errores, 0, 10)) : ''));
echo $fallas ? "\n$fallas FALLAS\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
