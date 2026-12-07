<?php
// TABLERO Y PRIMEROS PASOS: funciones separadas de index.php para que el resto de la app no cambie.
// Solo hablan con el contrato Repositorio, asi sirven igual en MySQL, Supabase, SQLite y MongoDB.
// Requiere tools.php (ejecutar, ErrorNegocio).

// Medianoche de hoy en la Ciudad de Mexico, escrita en UTC como la guardan las bases ('Y-m-d H:i:s').
function inicioDeHoyUtc(?int $ahora = null): string {
    $f = new DateTime('@' . ($ahora ?? time()));
    $f->setTimezone(new DateTimeZone('America/Mexico_City'));
    $f->setTime(0, 0);
    $f->setTimezone(new DateTimeZone('UTC'));
    return $f->format('Y-m-d H:i:s');
}

// Por cobrar, cobrado hoy y quien debe mas, solo del negocio del repositorio.
function tablero(Repositorio $repo, ?int $ahora = null): array {
    return $repo->tablero(inicioDeHoyUtc($ahora), 5);
}

// Registro rapido: deja al negocio nuevo con un cliente de ejemplo y un cobro de prueba listo para
// "Simular pago". Siempre simulado: nunca llama a pey aunque el servidor cobre de verdad.
const PRUEBA_CLIENTE = 'Cliente de prueba';
const PRUEBA_CENTAVOS = 1000; // $10

function primerosPasos(Repositorio $repo): int {
    $d = ejecutar($repo, true, 'registrar_deuda', ['cliente' => PRUEBA_CLIENTE, 'concepto' => 'Cobro de prueba (puedes borrarlo)', 'monto_centavos' => PRUEBA_CENTAVOS]);
    $c = ejecutar($repo, true, 'preparar_cobro', ['deuda_id' => $d['deuda_id'], 'monto_centavos' => PRUEBA_CENTAVOS]);
    ejecutar($repo, true, 'confirmar_cobro', ['cobro_id' => $c['cobro_id']]);
    return (int)$c['cobro_id'];
}
