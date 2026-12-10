<?php
// DEMO PARA JUECES: cada visitante recibe su propia base SQLite con datos ficticios, siempre en modo simulado.
// Nunca toca la base real ni la API de pey. Los archivos se borran solos despues de 2 horas sin uso.
class Demo {
    const VIDA = 7200;     // segundos sin uso antes de borrarse
    const MAXIMO = 300;    // demos vivos a la vez, para que nadie llene el disco
    const NEGOCIO = 'Abarrotes La Esperanza';

    private static function carpeta(): string {
        return rtrim(getenv('PAGITOS_DEMO_DIR') ?: sys_get_temp_dir(), '/\\');
    }
    private static function ruta(string $id): string { return self::carpeta() . "/pagitos-demo-$id.sqlite"; }
    private static function pdo(string $ruta): PDO {
        return new PDO("sqlite:$ruta", null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    public static function valido(?string $id): bool { return is_string($id) && preg_match('/^[0-9a-f]{16}$/', $id) === 1; }

    public static function limpiar(): int {
        $vivos = 0;
        foreach (glob(self::carpeta() . '/pagitos-demo-*.sqlite') ?: [] as $f) {
            if (time() - (int)@filemtime($f) > self::VIDA) @unlink($f); else $vivos++;
        }
        return $vivos;
    }

    public static function crear(): string {
        if (self::limpiar() >= self::MAXIMO) throw new ErrorNegocio('El demo está muy solicitado, intenta en unos minutos');
        $id = bin2hex(random_bytes(8));
        $db = self::pdo(self::ruta($id));
        foreach (['sqlite', 'sqlite-pey', 'sqlite-multinegocio', 'sqlite-link', 'sqlite-link-id', 'sqlite-resiliencia', 'sqlite-bitacora', 'sqlite-clientes'] as $e) {
            $db->exec(file_get_contents(__DIR__ . "/esquemas/$e.sql"));
        }
        $db->prepare("UPDATE negocios SET nombre = ?, correo = 'demo@pagitos.local' WHERE id = 1")->execute([self::NEGOCIO]);
        self::sembrar(new RepositorioSql($db, 1), $db);
        return $id;
    }

    public static function abrir(?string $id): ?RepositorioSql {
        if (!self::valido($id) || !is_file($r = self::ruta($id))) return null;
        @touch($r); // sigue vivo mientras se use
        return new RepositorioSql(self::pdo($r), 1);
    }

    public static function borrar(?string $id): void {
        if (self::valido($id)) @unlink(self::ruta($id));
    }

    // Datos ficticios de una tiendita. Pasan por la misma logica que la app real.
    private static function sembrar(RepositorioSql $repo, PDO $db): void {
        $deuda = fn(string $c, string $con, int $m): int => ejecutar($repo, true, 'registrar_deuda', ['cliente' => $c, 'concepto' => $con, 'monto_centavos' => $m])['deuda_id'];
        $cobrar = function (int $d, int $m, bool $pagar) use ($repo): void {
            $c = ejecutar($repo, true, 'preparar_cobro', ['deuda_id' => $d, 'monto_centavos' => $m])['cobro_id'];
            ejecutar($repo, true, 'confirmar_cobro', ['cobro_id' => $c]);
            if ($pagar) ejecutar($repo, true, 'simular_pago', ['cobro_id' => $c]);
        };
        $lupe  = $deuda('Doña Lupe', 'Pedido de la fonda: 12 refrescos y 5 kg de tortilla', 48000);
        $chuy  = $deuda('Don Chuy', 'Despensa de la quincena', 64000);
        $mari  = $deuda('Mari (vecina)', 'Pan, leche y huevo de la semana', 18550);
        $guero = $deuda('Taller El Güero', '10 garrafones de agua', 42000);
        $tono  = $deuda('Profe Toño', 'Anticipo de pastel para el sábado', 30000);
        // Fechas limite (sin telefonos: un numero inventado podria ser de alguien real)
        $dia = fn(int $n): string => (new DateTime("$n days", new DateTimeZone('America/Mexico_City')))->format('Y-m-d');
        $repo->guardarExtras($chuy, null, $dia(-2));
        $repo->guardarExtras($mari, null, $dia(1));
        $repo->guardarExtras($tono, null, $dia(6));
        $cobrar($lupe, 48000, true);   // liquidada: aparece en cobros recientes con su comprobante
        $cobrar($chuy, 20000, true);   // abono parcial
        $cobrar($guero, 42000, false); // cobro esperando pago
        // Pagos de días anteriores (uno en efectivo) para que la gráfica de 7 días tenga forma
        $carmen = $deuda('Señora Carmen', 'Mandado del lunes', 26000);
        $beto   = $deuda('Don Beto', 'Refrescos para la fiesta', 9500);
        $efe    = pagoEfectivo($repo, $carmen, 26000);
        $cobrar($beto, 9500, true);
        $chuyCobro = (int)$db->query("SELECT MIN(c.id) FROM cobros c WHERE c.deuda_id = $chuy")->fetchColumn();
        $betoCobro = (int)$db->query("SELECT MAX(c.id) FROM cobros c WHERE c.deuda_id = $beto")->fetchColumn();
        $hace = $db->prepare("UPDATE pagos SET creado = datetime('now', ?) WHERE cobro_id = ?");
        $haceCobro = $db->prepare("UPDATE cobros SET creado = datetime('now', ?) WHERE id = ?");
        foreach ([$chuyCobro => '-3 days', $efe => '-5 days', $betoCobro => '-1 days'] as $c => $cuando) { $hace->execute([$cuando, $c]); $haceCobro->execute([$cuando, $c]); }
        // Antigüedad creíble para la lista
        $dias = [$lupe => 9, $chuy => 15, $mari => 3, $guero => 6, $tono => 1, $carmen => 8, $beto => 4];
        $u = $db->prepare("UPDATE deudas SET creada = datetime('now', ?) WHERE id = ?");
        foreach ($dias as $id => $d) $u->execute(["-$d days", $id]);
    }
}
