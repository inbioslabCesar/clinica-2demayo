<?php
/**
 * Medicos de turno en una fecha (los que tienen horario cargado ese dia). Solo lectura, cualquier usuario con sesion.
 *   GET ?fecha=YYYY-MM-DD (por defecto hoy) -> {success, fecha, medicos:{ "<id>": [{inicio:"08:00",fin:"14:00"}, ...] }}
 */
require_once __DIR__ . '/init_api.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/MedicosDeTurno.php';

if (!isset($_SESSION['usuario']) || !is_array($_SESSION['usuario'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'No autenticado']);
    exit;
}
$fecha = trim((string)($_GET['fecha'] ?? ''));
if ($fecha === '') {
    $fecha = date('Y-m-d');
}
if (!MedicosDeTurno::fechaValida($fecha)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Fecha no valida']);
    exit;
}
try {
    echo json_encode(['success' => true, 'fecha' => $fecha, 'medicos' => (object)MedicosDeTurno::porFecha($conn, $fecha)]);
} catch (Throwable $e) {
    // Es una ayuda para ordenar: si falla, el asistente muestra la lista como siempre.
    error_log('api_medicos_de_turno: ' . $e->getMessage());
    echo json_encode(['success' => true, 'fecha' => $fecha, 'medicos' => (object)[]]);
}
