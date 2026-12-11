<?php
// CONTRATO DE CUENTAS: negocios, tokens MCP e intentos de entrada. Otra base (ej. MongoDB) crea otra clase que lo cumpla.
interface Cuentas {
    // Correo del negocio 1 mientras su dueno no lo reclama
    const PENDIENTE = 'pendiente@pagitos.local';

    public function negocio(int $id): ?array;
    public function negocioPorCorreo(string $correo): ?array;
    public function actualizarNegocio(int $id, string $nombre, string $correo, ?string $hash): void; // hash null = la clave no cambia
    public function crearNegocio(string $nombre, string $correo, string $hash): int;
    // El negocio 1 recibe los datos de antes de multinegocio; queda "pendiente" hasta que su dueno lo reclama.
    public function reclamarPrincipal(string $nombre, string $correo, string $hash): bool;
    public function intentos(string $clave, int $desde): int;
    public function registrarIntento(string $clave): void;
    public function borrarIntentos(string $clave): void;
    public function crearToken(int $negocioId, string $nombre, string $hash): int;
    public function negocioPorToken(string $hash): ?int;
    public function tokens(int $negocioId): array;
    public function revocarToken(int $negocioId, int $id): bool;
    // Entrar con Google: google_sub es el id permanente de la cuenta de Google
    public function googleDisponible(): bool; // false si falta la columna google_sub (no se importo *-google.sql)
    public function negocioPorGoogle(string $sub): ?array;
    public function googleDe(int $id): ?string;
    public function vincularGoogle(int $id, string $sub): bool; // solo si el negocio aun no tiene Google
    public function crearNegocioGoogle(string $nombre, string $correo, string $sub): int;
}
