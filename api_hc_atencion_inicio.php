<?php
// Registra la hora real de atencion de una consulta (apertura de la HC / primera edicion del medico).
require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/auth_check.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/AtencionInicio.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Metodo no permitido']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
$consultaId = (int)($data['consulta_id'] ?? 0);
$momento = (string)($data['momento'] ?? '');

$resultado = atencion_registrar($conn, $consultaId, $momento, atencion_medico_sesion_id());
if (!$resultado['success']) {
    http_response_code(400);
}
echo json_encode($resultado);
