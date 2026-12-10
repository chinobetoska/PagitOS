<?php
// CONTRATO DE DATOS: para una base no SQL (ej. MongoDB) se crea otra clase que lo cumpla.
interface Repositorio {
    public function crearDeuda(string $cliente, string $concepto, int $centavos): int;
    public function buscarDeudas(string $cliente): array;
    public function filtrarDeudas(string $cliente, string $estado, int $minimo, int $ahora, int $limite = 50): array; // estado: con_saldo, liquidadas o todas
    public function totalesCobros(int $ahora): array; // por estado: pagado, pendiente vigente, preparado y 'por_cobrar' (deudas con saldo)
    public function saldo(int $deudaId, bool $bloquear = false): ?int;
    public function pendiente(int $deudaId): int;
    public function crearCobro(int $deudaId, int $centavos, string $llave): int;
    public function cobro(int $id, bool $bloquear = false): ?array;
    public function cobrosRecientes(): array;
    public function cambiarEstado(int $id, string $de, string $a, ?string $referencia = null): bool;
    public function guardarQr(int $id, string $referencia, ?string $imagen): void;
    public function guardarLink(int $id, string $referencia, string $url): void;
    public function imagenQr(int $id): ?string;
    public function cobroPorReferencia(string $referencia): ?array;
    public function pagoRegistrado(string $transaccionId): bool;
    public function crearPago(int $cobroId, string $transaccionId, int $centavos): void;
    public function marcarPagado(int $cobroId, bool $tardio = false): void;
    public function vencidos(int $ahora, ?int $deudaId = null): array; // pendientes ya vencidos: cobro_id, deuda_id, monto_centavos
    public function expirarVencido(int $cobroId, int $ahora): bool;    // solo si sigue pendiente y vencido
    // Bitacora de auditoria: se escribe dentro de la misma transaccion que el cambio que describe
    public function registrarEvento(?int $cobroId, ?int $deudaId, string $evento, ?string $de, ?string $a, ?int $centavos, ?string $detalleJson, int $momento): void;
    public function bitacora(?int $cobroId, ?int $deudaId = null): array; // por cobro, por deuda o (ambos null) eventos sin cobro
    public function expirar(int $cobroId, ?int $momento): void;
    public function abonar(int $deudaId, int $centavos): void;
    public function resumenDeuda(int $id): ?array;
    public function recibo(int $cobroId): ?array; // comprobante publico (busca sin negocio: llega con codigo firmado)
    public function borrarDeuda(int $id): void;
    public function borrarPagos(int $cobroId): void; // al anular un pago en efectivo capturado por error
    public function extras(): bool; // la base tiene telefono y vence en deudas (esquema *-clientes.sql)
    public function guardarExtras(int $id, ?string $telefono, ?string $vence): void; // sin extras no hace nada
    public function editarDeuda(int $id, string $cliente, string $concepto, int $monto, int $saldo): void;
    public function transaccion(callable $fn): mixed;
    // Tablero del negocio: por cobrar, cobrado desde $desdeUtc ('Y-m-d H:i:s' UTC) y los clientes que mas deben.
    public function tablero(string $desdeUtc, int $top = 5): array;
    // Historial y reportes (solo lectura). Filtros opcionales: desde (UTC 'Y-m-d H:i:s'), estado, cliente (nombre exacto, sin
    // distinguir mayusculas) y limite. Cada cobro trae cliente, concepto, pagado_centavos, pagado_en y transaccion.
    public function historialCobros(array $filtro = []): array;
    // Pagos registrados (pey, simulados y en efectivo) con cliente y concepto. Filtros: desde, cliente y limite.
    public function listarPagos(array $filtro = []): array;
}
