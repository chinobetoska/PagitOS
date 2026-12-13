<?php
// CAPA DE DATOS para MongoDB (Atlas o servidor propio).
// Usa solo la extension mongodb de PHP (ext-mongodb), sin Composer.
// Colecciones con los mismos nombres y campos que las tablas SQL (id -> _id entero),
// asi app/migrar.php puede copiar datos entre MongoDB y MySQL/Supabase/SQLite.
require_once __DIR__ . '/Repositorio.php';
require_once __DIR__ . '/Cuentas.php';

use MongoDB\BSON\Regex;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Command;
use MongoDB\Driver\Exception\RuntimeException as MongoError;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;
use MongoDB\Driver\ReadConcern;
use MongoDB\Driver\ReadPreference;
use MongoDB\Driver\Session;
use MongoDB\Driver\WriteConcern;

// Conexion y ayudantes comunes a RepositorioMongo y CuentasMongo
abstract class BaseMongo {
    public const COLECCIONES = ['negocios', 'deudas', 'cobros', 'pagos', 'tokens_mcp', 'bitacora'];
    // Campos que en SQL son enteros (PDO a veces los entrega como texto)
    public const ENTEROS = ['id', 'negocio_id', 'deuda_id', 'cobro_id', 'monto_centavos', 'saldo_centavos', 'expira', 'revocado', 'pago_tardio', 'momento'];

    protected Manager $m;
    protected ?Session $sesion = null; // abierta solo dentro de transaccion()

    public function __construct(string $uri, protected string $base = 'pagitos') {
        if (!extension_loaded('mongodb')) throw new RuntimeException('Falta la extension mongodb de PHP (en Hostinger: hPanel > Configuracion de PHP > Extensiones)');
        if ($uri === '') throw new RuntimeException('Falta MONGO_URI en el .env');
        $this->m = new Manager($uri, ['appname' => 'PagitOS']);
    }

    // ---------- ayudantes ----------
    protected function op(): array { return $this->sesion ? ['session' => $this->sesion] : []; }

    protected function buscar(string $col, array $filtro, array $opciones = []): array {
        $c = $this->m->executeQuery("$this->base.$col", new Query($filtro, $opciones), $this->op());
        $c->setTypeMap(['root' => 'array', 'document' => 'array', 'array' => 'array']);
        return $c->toArray();
    }
    protected function uno(string $col, array $filtro, array $proy = []): ?array {
        return $this->buscar($col, $filtro, ['limit' => 1] + ($proy ? ['projection' => $proy] : []))[0] ?? null;
    }
    protected function escribir(string $col, callable $fn): \MongoDB\Driver\WriteResult {
        $b = new BulkWrite(['ordered' => true]);
        $fn($b);
        return $this->m->executeBulkWrite("$this->base.$col", $b, $this->op());
    }
    protected function comando(array $cmd, bool $conSesion = true): array {
        $c = $this->m->executeCommand($this->base, new Command($cmd), $conSesion ? $this->op() : []);
        $c->setTypeMap(['root' => 'array', 'document' => 'array', 'array' => 'array']);
        return $c->toArray()[0] ?? [];
    }
    protected static function ahora(): string { return gmdate('Y-m-d H:i:s'); } // mismo formato UTC que SQL

    // Id entero autoincremental (como AUTO_INCREMENT). Va fuera de la transaccion: si esta se cancela queda un hueco, igual que en SQL.
    protected function siguienteId(string $col): int {
        $r = $this->comando(['findAndModify' => 'contadores', 'query' => ['_id' => $col],
            'update' => ['$inc' => ['n' => 1]], 'new' => true, 'upsert' => true], false);
        $n = (int)$r['value']['n'];
        if ($col === 'deudas' && $n === 1) $this->preparar(); // primera vez: crea indices
        return $n;
    }

    // Indices (incluye los unicos que hacen idempotente el webhook). Se puede llamar las veces que sea.
    public function preparar(): void {
        $idx = [
            'deudas' => [['key' => ['negocio_id' => 1], 'name' => 'deudas_negocio_idx']],
            'cobros' => [
                ['key' => ['deuda_id' => 1, 'estado' => 1], 'name' => 'cobros_deuda_idx'],
                ['key' => ['negocio_id' => 1], 'name' => 'cobros_negocio_idx'],
                ['key' => ['link_id' => 1], 'name' => 'cobros_link_idx'],
                ['key' => ['referencia' => 1], 'name' => 'cobros_referencia_uq', 'unique' => true,
                    'partialFilterExpression' => ['referencia' => ['$type' => 'string']]],
                ['key' => ['idempotency_key' => 1], 'name' => 'cobros_idempotency_uq', 'unique' => true,
                    'partialFilterExpression' => ['idempotency_key' => ['$type' => 'string']]],
                ['key' => ['estado' => 1, 'expira' => 1], 'name' => 'cobros_estado_expira_idx'],
            ],
            'bitacora' => [
                ['key' => ['negocio_id' => 1, '_id' => 1], 'name' => 'bitacora_negocio_idx'],
                ['key' => ['cobro_id' => 1, '_id' => 1], 'name' => 'bitacora_cobro_idx'],
                ['key' => ['deuda_id' => 1, '_id' => 1], 'name' => 'bitacora_deuda_idx'],
            ],
            'pagos' => [
                ['key' => ['transaccion_id' => 1], 'name' => 'pagos_transaccion_uq', 'unique' => true],
                ['key' => ['cobro_id' => 1], 'name' => 'pagos_cobro_idx'],
            ],
            'negocios' => [['key' => ['correo' => 1], 'name' => 'negocios_correo_uq', 'unique' => true]],
            'tokens_mcp' => [['key' => ['token_hash' => 1], 'name' => 'tokens_hash_uq', 'unique' => true]],
        ];
        foreach ($idx as $col => $lista) $this->comando(['createIndexes' => $col, 'indexes' => $lista], false);
    }

}

class RepositorioMongo extends BaseMongo implements Repositorio {
    private ?bool $replica = null;

    // Con $negocio cada consulta ve solo sus deudas y cobros; sin el (null) ve todo (webhook, recibo, migrar).
    public function __construct(string $uri, string $base = 'pagitos', private ?int $negocio = null) {
        parent::__construct($uri, $base);
    }
    // Agrega el filtro por negocio
    private function f(array $filtro): array {
        return $this->negocio === null ? $filtro : $filtro + ['negocio_id' => $this->negocio];
    }

    // ---------- contrato Repositorio ----------
    public function crearDeuda(string $cliente, string $concepto, int $centavos): int {
        $id = $this->siguienteId('deudas');
        $this->escribir('deudas', fn($b) => $b->insert(['_id' => $id, 'negocio_id' => $this->negocio ?? 1, 'cliente' => $cliente, 'concepto' => $concepto,
            'monto_centavos' => $centavos, 'saldo_centavos' => $centavos, 'creada' => self::ahora()]));
        return $id;
    }
    public function buscarDeudas(string $cliente): array {
        $r = $this->buscar('deudas', $this->f(['saldo_centavos' => ['$gt' => 0], 'cliente' => new Regex(preg_quote($cliente), 'i')]),
            ['sort' => ['_id' => 1], 'limit' => 20]);
        return array_map(fn($d) => ['deuda_id' => $d['_id'], 'cliente' => $d['cliente'], 'concepto' => $d['concepto'], 'saldo_centavos' => (int)$d['saldo_centavos']], $r);
    }
    // Cobros pendientes que aun apartan saldo (sin vencimiento o sin vencer)
    private static function vigente(int $ahora): array {
        return ['estado' => 'pendiente', '$or' => [['expira' => null], ['expira' => ['$gt' => $ahora]]]];
    }
    // Igual que en SQL: el minimo se compara con el saldo; en liquidadas, con el monto original.
    public function filtrarDeudas(string $cliente, string $estado, int $minimo, int $ahora, int $limite = 50): array {
        $donde = match ($estado) {
            'liquidadas' => ['saldo_centavos' => ['$lte' => 0], 'monto_centavos' => ['$gte' => $minimo]],
            'todas'      => ['saldo_centavos' => ['$gte' => $minimo]],
            default      => ['saldo_centavos' => ['$gt' => 0, '$gte' => $minimo]],
        };
        $ds = $this->buscar('deudas', $this->f($donde + ['cliente' => new Regex(preg_quote($cliente), 'i')]), ['sort' => ['_id' => -1], 'limit' => max(1, min(10000, $limite))]);
        $apartado = [];
        $ids = array_map(fn($d) => (int)$d['_id'], $ds);
        foreach ($ids ? $this->buscar('cobros', ['deuda_id' => ['$in' => $ids]] + self::vigente($ahora), ['projection' => ['deuda_id' => 1, 'monto_centavos' => 1]]) : [] as $c) {
            $apartado[(int)$c['deuda_id']] = ($apartado[(int)$c['deuda_id']] ?? 0) + (int)$c['monto_centavos'];
        }
        return array_map(fn($d) => ['deuda_id' => (int)$d['_id'], 'cliente' => $d['cliente'], 'concepto' => $d['concepto'],
            'monto_centavos' => (int)$d['monto_centavos'], 'saldo_centavos' => (int)$d['saldo_centavos'], 'creada' => $d['creada'] ?? null,
            'apartado_centavos' => $apartado[(int)$d['_id']] ?? 0, 'telefono' => $d['telefono'] ?? null, 'vence' => $d['vence'] ?? null], $ds);
    }
    public function totalesCobros(int $ahora): array {
        $grupo = fn(string $col, array $filtro, string $campo, $id) => $this->comando(['aggregate' => $col, 'cursor' => new stdClass(), 'pipeline' => [
            ['$match' => $this->f($filtro)],
            ['$group' => ['_id' => $id, 'cobros' => ['$sum' => 1], 'total_centavos' => ['$sum' => '$' . $campo]]],
        ]])['cursor']['firstBatch'] ?? [];
        $r = [];
        $filtro = ['$or' => [['estado' => ['$in' => ['pagado', 'preparado']]], self::vigente($ahora)]];
        foreach ($grupo('cobros', $filtro, 'monto_centavos', '$estado') as $g) $r[] = ['estado' => $g['_id'], 'cobros' => (int)$g['cobros'], 'total_centavos' => (int)$g['total_centavos']];
        $d = $grupo('deudas', ['saldo_centavos' => ['$gt' => 0]], 'saldo_centavos', null)[0] ?? null;
        $r[] = ['estado' => 'por_cobrar', 'cobros' => (int)($d['cobros'] ?? 0), 'total_centavos' => (int)($d['total_centavos'] ?? 0)];
        return $r;
    }
    public function saldo(int $deudaId, bool $bloquear = false): ?int {
        if ($bloquear && $this->sesion) {
            // Equivale a SELECT ... FOR UPDATE: escribir el documento dentro de la transaccion hace que
            // otra transaccion que lo toque choque (WriteConflict) y se reintente en transaccion().
            $this->escribir('deudas', fn($b) => $b->update($this->f(['_id' => $deudaId]), ['$inc' => ['_bloqueo' => 1]]));
        }
        $d = $this->uno('deudas', $this->f(['_id' => $deudaId]), ['saldo_centavos' => 1]);
        return $d === null ? null : (int)$d['saldo_centavos'];
    }
    public function pendiente(int $deudaId): int {
        $r = $this->buscar('cobros', $this->f(['deuda_id' => $deudaId, 'estado' => 'pendiente',
            '$or' => [['expira' => null], ['expira' => ['$gt' => time()]]]]), ['projection' => ['monto_centavos' => 1]]);
        return array_sum(array_map(fn($c) => (int)$c['monto_centavos'], $r));
    }
    // El cobro toma el negocio de su deuda y solo se crea si la deuda es de este negocio.
    public function crearCobro(int $deudaId, int $centavos, string $llave): int {
        $d = $this->uno('deudas', $this->f(['_id' => $deudaId]), ['negocio_id' => 1]) ?? throw new ErrorNegocio('Deuda no encontrada');
        $negocioDeuda = (int)($d['negocio_id'] ?? 1);
        $id = $this->siguienteId('cobros');
        $this->escribir('cobros', fn($b) => $b->insert(['_id' => $id, 'negocio_id' => $negocioDeuda, 'deuda_id' => $deudaId, 'monto_centavos' => $centavos,
            'estado' => 'preparado', 'referencia' => null, 'qr_imagen' => null, 'expira' => null, 'link_url' => null, 'link_id' => null,
            'idempotency_key' => $llave, 'pago_tardio' => 0, 'creado' => self::ahora()]));
        return $id;
    }
    public function cobro(int $id, bool $bloquear = false): ?array {
        if ($bloquear && $this->sesion) { // igual que en saldo(): equivale a FOR UPDATE
            $this->escribir('cobros', fn($b) => $b->update($this->f(['_id' => $id]), ['$inc' => ['_bloqueo' => 1]]));
        }
        $c = $this->uno('cobros', $this->f(['_id' => $id]));
        if (!$c) return null;
        $d = $this->uno('deudas', ['_id' => (int)$c['deuda_id']]);
        if (!$d) return null; // igual que el JOIN de SQL
        return ['cobro_id' => $c['_id'], 'deuda_id' => (int)$c['deuda_id'], 'monto_centavos' => (int)$c['monto_centavos'], 'estado' => $c['estado'],
            'referencia' => $c['referencia'] ?? null, 'link_url' => $c['link_url'] ?? null, 'link_id' => $c['link_id'] ?? null, 'expira' => $c['expira'] ?? null,
            'idempotency_key' => $c['idempotency_key'] ?? null, 'pago_tardio' => (int)($c['pago_tardio'] ?? 0),
            'cliente' => $d['cliente'], 'concepto' => $d['concepto'], 'saldo_centavos' => (int)$d['saldo_centavos']];
    }
    public function cobrosRecientes(): array {
        $cs = $this->buscar('cobros', $this->f([]), ['sort' => ['_id' => -1], 'limit' => 10, 'projection' => ['qr_imagen' => 0]]);
        $ids = array_values(array_unique(array_map(fn($c) => (int)$c['deuda_id'], $cs)));
        $ds = [];
        foreach ($ids ? $this->buscar('deudas', ['_id' => ['$in' => $ids]], ['projection' => ['cliente' => 1, 'concepto' => 1]]) : [] as $d) $ds[$d['_id']] = $d;
        $r = [];
        foreach ($cs as $c) {
            $d = $ds[(int)$c['deuda_id']] ?? null;
            if (!$d) continue;
            $r[] = ['cobro_id' => $c['_id'], 'monto_centavos' => (int)$c['monto_centavos'], 'estado' => $c['estado'], 'expira' => $c['expira'] ?? null,
                'link_url' => $c['link_url'] ?? null, 'link_id' => $c['link_id'] ?? null, 'cliente' => $d['cliente'], 'concepto' => $d['concepto']];
        }
        return $r;
    }
    public function cambiarEstado(int $id, string $de, string $a, ?string $referencia = null): bool {
        $set = ['estado' => $a] + ($referencia !== null ? ['referencia' => $referencia] : []);
        return $this->escribir('cobros', fn($b) => $b->update($this->f(['_id' => $id, 'estado' => $de]), ['$set' => $set]))->getModifiedCount() === 1;
    }
    public function guardarQr(int $id, string $referencia, ?string $imagen): void {
        $this->escribir('cobros', fn($b) => $b->update($this->f(['_id' => $id]), ['$set' => ['referencia' => $referencia, 'qr_imagen' => $imagen]]));
    }
    public function guardarLink(int $id, string $referencia, string $url): void {
        $this->escribir('cobros', fn($b) => $b->update($this->f(['_id' => $id]), ['$set' => ['link_id' => $referencia, 'link_url' => $url]]));
    }
    public function imagenQr(int $id): ?string {
        $c = $this->uno('cobros', $this->f(['_id' => $id]), ['qr_imagen' => 1]);
        return ($c['qr_imagen'] ?? null) ?: null;
    }
    public function cobroPorReferencia(string $referencia): ?array {
        $c = $this->uno('cobros', $this->f(['$or' => [['referencia' => $referencia], ['link_id' => $referencia]]]), ['deuda_id' => 1]);
        return $c ? ['cobro_id' => $c['_id'], 'deuda_id' => (int)$c['deuda_id']] : null;
    }
    public function pagoRegistrado(string $transaccionId): bool {
        return $this->uno('pagos', ['transaccion_id' => $transaccionId], ['_id' => 1]) !== null;
    }
    public function crearPago(int $cobroId, string $transaccionId, int $centavos): void {
        $id = $this->siguienteId('pagos');
        $this->escribir('pagos', fn($b) => $b->insert(['_id' => $id, 'cobro_id' => $cobroId, 'transaccion_id' => $transaccionId,
            'monto_centavos' => $centavos, 'creado' => self::ahora()]));
    }
    // tardio no se borra: un segundo pago a tiempo no oculta que antes llego uno tarde
    public function marcarPagado(int $cobroId, bool $tardio = false): void {
        $set = ['estado' => 'pagado'] + ($tardio ? ['pago_tardio' => 1] : []);
        $this->escribir('cobros', fn($b) => $b->update($this->f(['_id' => $cobroId]), ['$set' => $set]));
    }
    public function vencidos(int $ahora, ?int $deudaId = null): array {
        $filtro = ['estado' => 'pendiente', 'expira' => ['$ne' => null, '$lte' => $ahora]] + ($deudaId !== null ? ['deuda_id' => $deudaId] : []);
        return array_map(fn($c) => ['cobro_id' => (int)$c['_id'], 'deuda_id' => (int)$c['deuda_id'], 'monto_centavos' => (int)$c['monto_centavos']],
            $this->buscar('cobros', $this->f($filtro), ['sort' => ['_id' => 1], 'projection' => ['deuda_id' => 1, 'monto_centavos' => 1]]));
    }
    public function expirarVencido(int $cobroId, int $ahora): bool {
        return $this->escribir('cobros', fn($b) => $b->update($this->f(['_id' => $cobroId, 'estado' => 'pendiente', 'expira' => ['$ne' => null, '$lte' => $ahora]]),
            ['$set' => ['estado' => 'expirado']]))->getModifiedCount() === 1;
    }
    // Bitacora: el negocio es el del repositorio o, sin el (webhook de pey), el del cobro o la deuda.
    // Un webhook rechazado o sin cobro queda con negocio_id null: ningun negocio lo ve.
    public function registrarEvento(?int $cobroId, ?int $deudaId, string $evento, ?string $de, ?string $a, ?int $centavos, ?string $detalleJson, int $momento): void {
        $negocio = $this->negocio;
        if ($negocio === null && ($cobroId !== null || $deudaId !== null)) {
            $o = $cobroId !== null ? $this->uno('cobros', ['_id' => $cobroId], ['negocio_id' => 1]) : $this->uno('deudas', ['_id' => $deudaId], ['negocio_id' => 1]);
            $negocio = isset($o['negocio_id']) ? (int)$o['negocio_id'] : null;
        }
        $id = $this->siguienteId('bitacora');
        $this->escribir('bitacora', fn($b) => $b->insert(['_id' => $id, 'negocio_id' => $negocio, 'cobro_id' => $cobroId, 'deuda_id' => $deudaId,
            'evento' => $evento, 'estado_de' => $de, 'estado_a' => $a, 'monto_centavos' => $centavos, 'detalle' => $detalleJson, 'momento' => $momento]));
    }
    public function bitacora(?int $cobroId, ?int $deudaId = null): array {
        $filtro = $cobroId !== null ? ['cobro_id' => $cobroId] : ($deudaId !== null ? ['deuda_id' => $deudaId] : ['cobro_id' => null, 'deuda_id' => null]);
        $r = [];
        foreach ($this->buscar('bitacora', $this->f($filtro), ['sort' => ['_id' => -1], 'limit' => 500]) as $e) { // los 500 mas recientes
            $r[] = ['id' => (int)$e['_id'], 'cobro_id' => $e['cobro_id'] ?? null, 'deuda_id' => $e['deuda_id'] ?? null, 'evento' => $e['evento'],
                'estado_de' => $e['estado_de'] ?? null, 'estado_a' => $e['estado_a'] ?? null, 'monto_centavos' => $e['monto_centavos'] ?? null,
                'detalle' => $e['detalle'] ?? null, 'momento' => (int)$e['momento']];
        }
        return array_reverse($r); // en orden cronologico, como en SQL
    }
    public function expirar(int $cobroId, ?int $momento): void {
        $this->escribir('cobros', fn($b) => $b->update($this->f(['_id' => $cobroId]), ['$set' => ['expira' => $momento]]));
    }
    public function abonar(int $deudaId, int $centavos): void {
        $this->escribir('deudas', fn($b) => $b->update($this->f(['_id' => $deudaId]), ['$inc' => ['saldo_centavos' => -$centavos]]));
    }
    private function pagosDe(array $cobroIds): array {
        return $cobroIds ? $this->buscar('pagos', ['cobro_id' => ['$in' => array_values($cobroIds)]]) : [];
    }
    public function resumenDeuda(int $id): ?array {
        $d = $this->uno('deudas', $this->f(['_id' => $id]));
        if (!$d) return null;
        $cs = $this->buscar('cobros', ['deuda_id' => $id], ['projection' => ['estado' => 1]]);
        $ps = $this->pagosDe(array_map(fn($c) => $c['_id'], $cs));
        return ['deuda_id' => $d['_id'], 'cliente' => $d['cliente'], 'concepto' => $d['concepto'], 'monto_centavos' => (int)$d['monto_centavos'], 'saldo_centavos' => (int)$d['saldo_centavos'],
            'telefono' => $d['telefono'] ?? null, 'vence' => $d['vence'] ?? null,
            'pendientes' => count(array_filter($cs, fn($c) => $c['estado'] === 'pendiente')),
            'pagos' => count($ps), 'pagado_centavos' => array_sum(array_map(fn($p) => (int)$p['monto_centavos'], $ps))];
    }
    public function recibo(int $cobroId): ?array {
        $c = $this->uno('cobros', ['_id' => $cobroId], ['qr_imagen' => 0]);
        $d = $c ? $this->uno('deudas', ['_id' => (int)$c['deuda_id']]) : null;
        if (!$d) return null;
        $ps = $this->pagosDe([$cobroId]);
        $max = fn(string $k) => $ps ? max(array_column($ps, $k)) : null;
        $n = $this->uno('negocios', ['_id' => (int)($c['negocio_id'] ?? 1)], ['nombre' => 1]);
        return ['cobro_id' => $c['_id'], 'estado' => $c['estado'], 'monto_centavos' => (int)$c['monto_centavos'], 'negocio' => $n['nombre'] ?? null,
            'cliente' => $d['cliente'], 'concepto' => $d['concepto'], 'saldo_centavos' => (int)$d['saldo_centavos'],
            'pagado_centavos' => array_sum(array_map(fn($p) => (int)$p['monto_centavos'], $ps)),
            'pagado_en' => $max('creado'), 'transaccion' => $max('transaccion_id')];
    }
    public function editarDeuda(int $id, string $cliente, string $concepto, int $monto, int $saldo): void {
        $this->escribir('deudas', fn($b) => $b->update($this->f(['_id' => $id]), ['$set' => ['cliente' => $cliente, 'concepto' => $concepto, 'monto_centavos' => $monto, 'saldo_centavos' => $saldo]]));
    }
    public function extras(): bool { return true; } // MongoDB no necesita columnas nuevas
    public function guardarExtras(int $id, ?string $telefono, ?string $vence): void {
        $this->escribir('deudas', fn($b) => $b->update($this->f(['_id' => $id]), ['$set' => ['telefono' => $telefono, 'vence' => $vence]]));
    }
    public function borrarPagos(int $cobroId): void {
        if (!$this->uno('cobros', $this->f(['_id' => $cobroId]))) return; // no es de este negocio
        $this->escribir('pagos', fn($b) => $b->delete(['cobro_id' => $cobroId], ['limit' => 0]));
    }
    public function borrarDeuda(int $id): void {
        if ($this->saldo($id) === null) return; // no es de este negocio
        $cobros = array_map(fn($c) => $c['_id'], $this->buscar('cobros', ['deuda_id' => $id], ['projection' => ['_id' => 1]]));
        if ($cobros) $this->escribir('pagos', fn($b) => $b->delete(['cobro_id' => ['$in' => $cobros]], ['limit' => 0]));
        $this->escribir('cobros', fn($b) => $b->delete(['deuda_id' => $id], ['limit' => 0]));
        $this->escribir('deudas', fn($b) => $b->delete(['_id' => $id], ['limit' => 1]));
    }

    // Historial y reportes. Mismos filtros y campos que en SQL; los cruces se hacen en PHP.
    private static function limite(array $f, int $def): int { return max(1, min(5000, (int)($f['limite'] ?? $def))); }
    // Deudas del negocio por nombre exacto (sin distinguir mayusculas): [id => deuda]
    private function deudasDeCliente(string $cliente): array {
        $r = [];
        foreach ($this->buscar('deudas', $this->f(['cliente' => new Regex('^' . preg_quote($cliente) . '$', 'i')]), ['projection' => ['cliente' => 1, 'concepto' => 1]]) as $d) $r[(int)$d['_id']] = $d;
        return $r;
    }
    private function deudasPorId(array $ids): array {
        $r = [];
        foreach ($ids ? $this->buscar('deudas', ['_id' => ['$in' => array_values(array_unique($ids))]], ['projection' => ['cliente' => 1, 'concepto' => 1]]) : [] as $d) $r[(int)$d['_id']] = $d;
        return $r;
    }
    public function historialCobros(array $f = []): array {
        $filtro = [];
        if (!empty($f['desde'])) $filtro['creado'] = ['$gte' => (string)$f['desde']];
        if (!empty($f['estado'])) $filtro['estado'] = (string)$f['estado'];
        $ds = null;
        if (isset($f['cliente']) && $f['cliente'] !== '') {
            $ds = $this->deudasDeCliente((string)$f['cliente']);
            if (!$ds) return [];
            $filtro['deuda_id'] = ['$in' => array_keys($ds)];
        }
        $cs = $this->buscar('cobros', $this->f($filtro), ['sort' => ['creado' => -1, '_id' => -1], 'limit' => self::limite($f, 200), 'projection' => ['qr_imagen' => 0]]);
        $ds ??= $this->deudasPorId(array_map(fn($c) => (int)$c['deuda_id'], $cs));
        $pagos = [];
        foreach ($this->pagosDe(array_map(fn($c) => (int)$c['_id'], $cs)) as $p) $pagos[(int)$p['cobro_id']][] = $p;
        $r = [];
        foreach ($cs as $c) {
            $d = $ds[(int)$c['deuda_id']] ?? null;
            if (!$d) continue;
            $ps = $pagos[(int)$c['_id']] ?? [];
            $r[] = ['cobro_id' => (int)$c['_id'], 'deuda_id' => (int)$c['deuda_id'], 'monto_centavos' => (int)$c['monto_centavos'], 'estado' => $c['estado'],
                'expira' => $c['expira'] ?? null, 'link_url' => $c['link_url'] ?? null, 'link_id' => $c['link_id'] ?? null, 'referencia' => $c['referencia'] ?? null,
                'pago_tardio' => (int)($c['pago_tardio'] ?? 0), 'creado' => $c['creado'] ?? null, 'cliente' => $d['cliente'], 'concepto' => $d['concepto'],
                'pagado_centavos' => array_sum(array_map(fn($p) => (int)$p['monto_centavos'], $ps)),
                'pagado_en' => $ps ? max(array_column($ps, 'creado')) : null, 'transaccion' => $ps ? max(array_column($ps, 'transaccion_id')) : null];
        }
        return $r;
    }
    public function listarPagos(array $f = []): array {
        // Los pagos no guardan negocio: primero los cobros del negocio (y del cliente, si se pide)
        $filtroCobros = [];
        if (isset($f['cliente']) && $f['cliente'] !== '') {
            $ds = $this->deudasDeCliente((string)$f['cliente']);
            if (!$ds) return [];
            $filtroCobros['deuda_id'] = ['$in' => array_keys($ds)];
        }
        $cobros = [];
        foreach ($this->buscar('cobros', $this->f($filtroCobros), ['projection' => ['deuda_id' => 1]]) as $c) $cobros[(int)$c['_id']] = (int)$c['deuda_id'];
        if (!$cobros) return [];
        $filtro = ['cobro_id' => ['$in' => array_keys($cobros)]] + (!empty($f['desde']) ? ['creado' => ['$gte' => (string)$f['desde']]] : []);
        $ps = $this->buscar('pagos', $filtro, ['sort' => ['creado' => -1, '_id' => -1], 'limit' => self::limite($f, 500)]);
        $ds = $this->deudasPorId(array_map(fn($p) => $cobros[(int)$p['cobro_id']], $ps));
        $r = [];
        foreach ($ps as $p) {
            $d = $ds[$cobros[(int)$p['cobro_id']]] ?? null;
            if (!$d) continue;
            $r[] = ['pago_id' => (int)$p['_id'], 'cobro_id' => (int)$p['cobro_id'], 'deuda_id' => $cobros[(int)$p['cobro_id']], 'monto_centavos' => (int)$p['monto_centavos'],
                'transaccion_id' => $p['transaccion_id'], 'creado' => $p['creado'] ?? null, 'cliente' => $d['cliente'], 'concepto' => $d['concepto']];
        }
        return $r;
    }

    // Transacciones de MongoDB: requieren replica set (Atlas siempre lo es).
    // En un servidor suelto (standalone, solo pruebas locales) se ejecuta sin transaccion.
    // Totales del negocio para el tablero. Se suman en PHP: un negocio pequeno tiene pocas deudas abiertas.
    public function tablero(string $desdeUtc, int $top = 5): array {
        $ds = $this->buscar('deudas', $this->f(['saldo_centavos' => ['$gt' => 0]]), ['projection' => ['cliente' => 1, 'saldo_centavos' => 1]]);
        $por = [];
        foreach ($ds as $d) {
            $k = mb_strtolower((string)$d['cliente']);
            $por[$k] ??= ['cliente' => (string)$d['cliente'], 'saldo_centavos' => 0, 'deudas' => 0];
            $por[$k]['saldo_centavos'] += (int)$d['saldo_centavos'];
            $por[$k]['deudas']++;
        }
        usort($por, fn($a, $b) => [$b['saldo_centavos'], $a['cliente']] <=> [$a['saldo_centavos'], $b['cliente']]);
        // Los pagos no guardan negocio: se filtran por los cobros de este negocio
        $ps = $this->buscar('pagos', ['creado' => ['$gte' => $desdeUtc]], ['projection' => ['cobro_id' => 1, 'monto_centavos' => 1]]);
        $ids = array_values(array_unique(array_map(fn($p) => (int)$p['cobro_id'], $ps)));
        $mios = [];
        foreach ($ids ? $this->buscar('cobros', $this->f(['_id' => ['$in' => $ids]]), ['projection' => ['_id' => 1]]) : [] as $c) $mios[(int)$c['_id']] = true;
        $ps = array_filter($ps, fn($p) => isset($mios[(int)$p['cobro_id']]));
        return [
            'por_cobrar_centavos' => array_sum(array_column($por, 'saldo_centavos')), 'clientes' => count($por),
            'cobrado_hoy_centavos' => array_sum(array_map(fn($p) => (int)$p['monto_centavos'], $ps)), 'pagos_hoy' => count($ps),
            'top' => array_slice($por, 0, max(1, min(20, $top))),
        ];
    }
    public function transaccion(callable $fn): mixed {
        if ($this->sesion) return $fn(); // anidada: ya estamos dentro
        if (!$this->hayReplica()) return $fn();
        for ($intento = 1; ; $intento++) {
            $this->sesion = $this->m->startSession();
            $this->sesion->startTransaction([
                'readConcern' => new ReadConcern(ReadConcern::SNAPSHOT),
                'writeConcern' => new WriteConcern(WriteConcern::MAJORITY),
                'readPreference' => new ReadPreference(ReadPreference::PRIMARY),
            ]);
            try {
                $r = $fn();
                $this->confirmar($this->sesion);
                return $r;
            } catch (Throwable $e) {
                if ($this->sesion->isInTransaction()) {
                    try { $this->sesion->abortTransaction(); } catch (Throwable) {}
                }
                // Conflicto con otra transaccion (equivale a esperar el FOR UPDATE): se repite todo
                if ($e instanceof MongoError && $e->hasErrorLabel('TransientTransactionError') && $intento < 5) {
                    usleep(random_int(20, 100) * 1000 * $intento);
                    continue;
                }
                throw $e;
            } finally {
                $this->sesion->endSession();
                $this->sesion = null;
            }
        }
    }
    private function confirmar(Session $s): void {
        for ($i = 1; ; $i++) {
            try { $s->commitTransaction(); return; }
            catch (MongoError $e) {
                if ($e->hasErrorLabel('UnknownTransactionCommitResult') && $i < 3) continue;
                throw $e;
            }
        }
    }
    private function hayReplica(): bool {
        if ($this->replica === null) {
            $h = $this->m->executeCommand('admin', new Command(['hello' => 1]));
            $h->setTypeMap(['root' => 'array', 'document' => 'array', 'array' => 'array']);
            $h = $h->toArray()[0] ?? [];
            $this->replica = isset($h['setName']) || (($h['msg'] ?? '') === 'isdbgrid');
        }
        return $this->replica;
    }

    // ---------- para app/migrar.php ----------
    // Devuelve los documentos como filas SQL (_id -> id, sin campos internos que empiezan con _).
    public function filas(string $col): iterable {
        foreach ($this->buscar($col, [], ['sort' => ['_id' => 1]]) as $d) {
            $f = ['id' => $d['_id']];
            foreach ($d as $k => $v) if ($k[0] !== '_') $f[$k] = $v;
            yield $f;
        }
    }
    public function cuenta(string $col): int {
        return (int)($this->comando(['count' => $col], false)['n'] ?? 0);
    }
    public function insertarFilas(string $col, array $filas): void {
        if (!$filas) return;
        $max = 0;
        $this->escribir($col, function ($b) use ($filas, &$max) {
            foreach ($filas as $f) {
                foreach (self::ENTEROS as $k) if (isset($f[$k])) $f[$k] = (int)$f[$k];
                $f = ['_id' => $f['id']] + $f;
                unset($f['id']);
                $max = max($max, $f['_id']);
                $b->insert($f);
            }
        });
        // El contador sigue despues del id mas alto copiado
        $this->comando(['findAndModify' => 'contadores', 'query' => ['_id' => $col],
            'update' => ['$max' => ['n' => $max]], 'upsert' => true], false);
    }
}

// CUENTAS para MongoDB: mismas colecciones y campos que las tablas de *-multinegocio.sql.
class CuentasMongo extends BaseMongo implements Cuentas {
    // El negocio 1 existe desde el principio, "pendiente" hasta que su dueno lo reclama (igual que en SQL)
    private static bool $listo = false;
    private function principal(): void {
        if (self::$listo) return;
        self::$listo = true;
        $this->preparar(); // indices unicos (correo, token) antes de la primera cuenta
        $this->escribir('negocios', fn($b) => $b->update(['_id' => 1], ['$setOnInsert' => ['nombre' => 'Negocio principal',
            'correo' => self::PENDIENTE, 'password_hash' => '', 'modo' => 'simulado', 'creado' => self::ahora()]], ['upsert' => true]));
        $this->comando(['findAndModify' => 'contadores', 'query' => ['_id' => 'negocios'],
            'update' => ['$max' => ['n' => 1]], 'upsert' => true], false);
    }
    private static function fila(?array $d, array $campos): ?array {
        if (!$d) return null;
        $r = ['id' => (int)$d['_id']];
        foreach ($campos as $k) $r[$k] = $d[$k] ?? null;
        return $r;
    }
    public function negocio(int $id): ?array {
        return self::fila($this->uno('negocios', ['_id' => $id]), ['nombre', 'correo', 'modo']);
    }
    public function negocioPorCorreo(string $correo): ?array {
        $this->principal();
        return self::fila($this->uno('negocios', ['correo' => $correo]), ['nombre', 'correo', 'modo', 'password_hash']);
    }
    public function crearNegocio(string $nombre, string $correo, string $hash): int {
        $this->principal();
        $id = $this->siguienteId('negocios');
        $this->escribir('negocios', fn($b) => $b->insert(['_id' => $id, 'nombre' => $nombre, 'correo' => $correo,
            'password_hash' => $hash, 'modo' => 'simulado', 'creado' => self::ahora()]));
        return $id;
    }
    public function reclamarPrincipal(string $nombre, string $correo, string $hash): bool {
        $this->principal();
        return $this->escribir('negocios', fn($b) => $b->update(['_id' => 1, 'correo' => self::PENDIENTE, 'password_hash' => ''],
            ['$set' => ['nombre' => $nombre, 'correo' => $correo, 'password_hash' => $hash, 'modo' => 'real']]))->getModifiedCount() === 1;
    }
    public function intentos(string $clave, int $desde): int {
        return (int)($this->comando(['count' => 'intentos_login', 'query' => ['clave' => $clave, 'momento' => ['$gt' => $desde]]], false)['n'] ?? 0);
    }
    public function registrarIntento(string $clave): void {
        $this->escribir('intentos_login', function ($b) use ($clave) {
            $b->delete(['momento' => ['$lt' => time() - 86400]], ['limit' => 0]);
            $b->insert(['clave' => $clave, 'momento' => time()]);
        });
    }
    public function borrarIntentos(string $clave): void {
        $this->escribir('intentos_login', fn($b) => $b->delete(['clave' => $clave], ['limit' => 0]));
    }
    public function crearToken(int $negocioId, string $nombre, string $hash): int {
        $id = $this->siguienteId('tokens_mcp');
        $this->escribir('tokens_mcp', fn($b) => $b->insert(['_id' => $id, 'negocio_id' => $negocioId, 'nombre' => $nombre,
            'token_hash' => $hash, 'creado' => self::ahora(), 'ultimo_uso' => null, 'revocado' => 0]));
        return $id;
    }
    public function negocioPorToken(string $hash): ?int {
        $t = $this->uno('tokens_mcp', ['token_hash' => $hash, 'revocado' => 0], ['negocio_id' => 1]);
        if (!$t) return null;
        $this->escribir('tokens_mcp', fn($b) => $b->update(['token_hash' => $hash], ['$set' => ['ultimo_uso' => self::ahora()]]));
        return (int)$t['negocio_id'];
    }
    public function tokens(int $negocioId): array {
        return array_map(fn($t) => ['id' => (int)$t['_id'], 'nombre' => $t['nombre'], 'creado' => $t['creado'], 'ultimo_uso' => $t['ultimo_uso'] ?? null],
            $this->buscar('tokens_mcp', ['negocio_id' => $negocioId, 'revocado' => 0], ['sort' => ['_id' => -1]]));
    }
    public function revocarToken(int $negocioId, int $id): bool {
        return $this->escribir('tokens_mcp', fn($b) => $b->update(['_id' => $id, 'negocio_id' => $negocioId, 'revocado' => 0],
            ['$set' => ['revocado' => 1]]))->getModifiedCount() === 1;
    }
    public function googleDisponible(): bool { return true; } // MongoDB no necesita columnas nuevas
    public function negocioPorGoogle(string $sub): ?array {
        return self::fila($this->uno('negocios', ['google_sub' => $sub]), ['nombre', 'correo', 'modo']);
    }
    public function googleDe(int $id): ?string {
        $s = $this->uno('negocios', ['_id' => $id])['google_sub'] ?? null;
        return is_string($s) && $s !== '' ? $s : null;
    }
    public function vincularGoogle(int $id, string $sub): bool {
        if ($this->negocioPorGoogle($sub)) return false; // un Google, un negocio
        return $this->escribir('negocios', fn($b) => $b->update(['_id' => $id, 'google_sub' => null],
            ['$set' => ['google_sub' => $sub]]))->getModifiedCount() === 1;
    }
    public function crearNegocioGoogle(string $nombre, string $correo, string $sub): int {
        $this->principal();
        if ($this->negocioPorGoogle($sub)) throw new ErrorNegocio('Esa cuenta de Google ya tiene un negocio');
        $id = $this->siguienteId('negocios');
        $this->escribir('negocios', fn($b) => $b->insert(['_id' => $id, 'nombre' => $nombre, 'correo' => $correo,
            'password_hash' => '', 'modo' => 'simulado', 'google_sub' => $sub, 'creado' => self::ahora()]));
        return $id;
    }
}
