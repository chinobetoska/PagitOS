<?php
// CONTRATO DE DATOS: para una base no SQL (ej. MongoDB) se crea otra clase que lo cumpla.
interface Repositorio {
    public function crearDeuda(string $cliente, string $concepto, int $centavos): int;
    public function buscarDeudas(string $cliente): array;
    public function saldo(int $deudaId, bool $bloquear = false): ?int;
    public function pendiente(int $deudaId): int;
    public function crearCobro(int $deudaId, int $centavos): int;
    public function cobro(int $id): ?array;
    public function cobrosRecientes(): array;
    public function cambiarEstado(int $id, string $de, string $a, ?string $referencia = null): bool;
    public function guardarQr(int $id, string $referencia, ?string $imagen): void;
    public function guardarLink(int $id, string $referencia, string $url): void;
    public function imagenQr(int $id): ?string;
    public function cobroPorReferencia(string $referencia): ?array;
    public function pagoRegistrado(string $transaccionId): bool;
    public function crearPago(int $cobroId, string $transaccionId, int $centavos): void;
    public function marcarPagado(int $cobroId): void;
    public function expirar(int $cobroId, ?int $momento): void;
    public function abonar(int $deudaId, int $centavos): void;
    public function resumenDeuda(int $id): ?array;
    public function recibo(int $cobroId): ?array; // comprobante publico (busca sin negocio: llega con codigo firmado)
    public function borrarDeuda(int $id): void;
    public function transaccion(callable $fn): mixed;
    // Tablero del negocio: por cobrar, cobrado desde $desdeUtc ('Y-m-d H:i:s' UTC) y los clientes que mas deben.
    public function tablero(string $desdeUtc, int $top = 5): array;
}
