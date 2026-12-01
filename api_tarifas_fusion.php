<?php
/**
 * API: asistente de fusión de tarifas duplicadas por médico. Solo administrador.
 *
 * GET                                   -> { grupos, historial }
 * POST {accion:'fusionar', ids:[...]}   -> fusiona un grupo
 * POST {accion:'deshacer', log_id:N}    -> revierte una fusión
 */
require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/modules/FusionTarifasModule.php';

header('Content-Type: application/json; charset=utf-8');

$usuario = $_SESSION['usuario'] ?? null;
if (strtolower((string)($usuario['rol'] ?? '')) !== 'administrador') {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Solo el administrador puede fusionar tarifas']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET') {
    echo json_encode(['success' => true, 'grupos' => FusionTarifasModule::listarGrupos($mysqli), 'historial' => FusionTarifasModule::historial($mysqli)], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $accion = (string)($input['accion'] ?? '');
    if ($accion === 'fusionar') {
        $r = FusionTarifasModule::fusionar($mysqli, (array)($input['ids'] ?? []), (int)($usuario['id'] ?? 0), (string)($usuario['nombre'] ?? ''));
    } elseif ($accion === 'deshacer') {
        $r = FusionTarifasModule::deshacer($mysqli, (int)($input['log_id'] ?? 0));
    } else {
        $r = ['success' => false, 'error' => 'Acción no reconocida'];
    }
    if (!$r['success']) http_response_code(400);
    echo json_encode($r, JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => 'Método no permitido']);
