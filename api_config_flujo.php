<?php
/**
 * Modo "Por orden de llegada". GET -> cualquier usuario autenticado. POST {orden_llegada: bool} -> solo administrador.
 */
require_once __DIR__ . '/init_api.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/ConfiguracionFlujo.php';

function cf_resp(int $codigo, array $cuerpo): void {
    http_response_code($codigo);
    echo json_encode($cuerpo);
    exit;
}
if (!isset($_SESSION['usuario']) || !is_array($_SESSION['usuario'])) {
    cf_resp(401, ['success' => false, 'error' => 'No autenticado']);
}
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    if (trim((string)($_SESSION['usuario']['rol'] ?? '')) !== 'administrador') {
        cf_resp(403, ['success' => false, 'error' => 'Solo el administrador puede cambiar este ajuste']);
    }
    $p = json_decode(file_get_contents('php://input'), true);
    if (!is_array($p) || !array_key_exists('orden_llegada', $p)) {
        cf_resp(400, ['success' => false, 'error' => 'Dato requerido: orden_llegada']);
    }
    if (!ConfiguracionFlujo::guardar($conn, (bool)$p['orden_llegada'], (int)($_SESSION['usuario']['id'] ?? 0))) {
        cf_resp(500, ['success' => false, 'error' => 'No se pudo guardar']);
    }
}
cf_resp(200, ['success' => true, 'orden_llegada' => ConfiguracionFlujo::ordenLlegadaActivo($conn)]);
