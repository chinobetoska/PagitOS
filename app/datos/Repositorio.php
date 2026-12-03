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
    public function abonar(int $deudaId, int $centavos): void;
    public function transaccion(callable $fn): mixed;
}
