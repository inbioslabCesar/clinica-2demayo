<?php
/**
 * API: asignar / reasignar el médico de un servicio de imagen o procedimiento.
 *
 * POST {orden_imagen_id?, cotizacion_detalle_id?, medico_id, confirmar_firma?}
 * GET  ?orden_imagen_id=N | ?cotizacion_detalle_id=N   -> historial de cambios del servicio
 *
 * Solo administrador o recepcionista con el privilegio "asignar_medico_servicios".
 */
require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/modules/AsignacionMedicoServicioModule.php';

header('Content-Type: application/json; charset=utf-8');

$usuario = $_SESSION['usuario'] ?? null;
$rol = strtolower(trim((string)($usuario['rol'] ?? '')));
$permitido = ($rol === 'administrador');
if ($rol === 'recepcionista') {
    $permisos = $usuario['permisos'] ?? [];
    if (is_string($permisos)) {
        $dec = json_decode($permisos, true);
        $permisos = is_array($dec) ? $dec : explode(',', $permisos);
    }
    $permitido = is_array($permisos) && in_array('asignar_medico_servicios', array_map('trim', array_map('strval', $permisos)), true);
}
if (!$permitido) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'No tienes el privilegio para asignar médicos a servicios']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
AsignacionMedicoServicioModule::ensureLogTable($mysqli);

if ($method === 'GET') {
    $ctx = AsignacionMedicoServicioModule::resolverContexto($mysqli, (int)($_GET['orden_imagen_id'] ?? 0), (int)($_GET['cotizacion_detalle_id'] ?? 0));
    $historial = [];
    if ($ctx['detalle_id'] > 0) {
        $stmt = $mysqli->prepare("SELECT l.id, l.medico_anterior_id, l.medico_nuevo_id, l.usuario_nombre, l.advertencias, l.created_at,
                CONCAT(COALESCE(ma.nombre,''), ' ', COALESCE(ma.apellido,'')) AS medico_anterior,
                CONCAT(COALESCE(mn.nombre,''), ' ', COALESCE(mn.apellido,'')) AS medico_nuevo
            FROM asignacion_medico_servicio_log l
            LEFT JOIN medicos ma ON ma.id = l.medico_anterior_id
            LEFT JOIN medicos mn ON mn.id = l.medico_nuevo_id
            WHERE l.cotizacion_detalle_id = ? ORDER BY l.id DESC");
        $stmt->bind_param('i', $ctx['detalle_id']);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) $historial[] = $row;
        $stmt->close();
    }
    echo json_encode(['success' => true, 'historial' => $historial], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Método no permitido']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$resultado = AsignacionMedicoServicioModule::asignar(
    $mysqli,
    (int)($input['orden_imagen_id'] ?? 0),
    (int)($input['cotizacion_detalle_id'] ?? 0),
    (int)($input['medico_id'] ?? 0),
    (int)($usuario['id'] ?? 0),
    trim((string)($usuario['nombre'] ?? '')),
    !empty($input['confirmar_firma'])
);

if (!$resultado['success']) {
    http_response_code(($resultado['codigo'] ?? '') === 'confirmar_firma' ? 409 : 400);
}
echo json_encode($resultado, JSON_UNESCAPED_UNICODE);
