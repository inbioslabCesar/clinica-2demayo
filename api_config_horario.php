<?php
/**
 * Horario de atencion de la clinica por dia de la semana (ver modules/ConfiguracionHorario.php).
 *   GET  -> cualquier usuario autenticado: {success, horario:{lunes:{abierto,inicio,fin},...}}
 *   POST {horario:{...}} -> solo administrador
 * No bloquea nada: solo sugiere horas.
 */
require_once __DIR__ . '/init_api.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/ConfiguracionHorario.php';

function ch_resp(int $codigo, array $cuerpo): void {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
}
if (!isset($_SESSION['usuario']) || !is_array($_SESSION['usuario'])) {
    ch_resp(401, ['success' => false, 'error' => 'No autenticado']);
}
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    if (trim((string)($_SESSION['usuario']['rol'] ?? '')) !== 'administrador') {
        ch_resp(403, ['success' => false, 'error' => 'Solo el administrador puede cambiar este ajuste']);
    }
    $p = json_decode(file_get_contents('php://input'), true);
    if (!is_array($p) || !isset($p['horario'])) {
        ch_resp(400, ['success' => false, 'error' => 'Dato requerido: horario']);
    }
    if (!ConfiguracionHorario::guardar($conn, $p['horario'], (int)($_SESSION['usuario']['id'] ?? 0))) {
        ch_resp(500, ['success' => false, 'error' => 'No se pudo guardar']);
    }
}
ch_resp(200, ['success' => true, 'horario' => ConfiguracionHorario::obtener($conn)]);
