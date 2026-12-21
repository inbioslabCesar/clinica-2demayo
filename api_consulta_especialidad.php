<?php
/**
 * API: especialidad con la que se atiende una consulta (un médico puede tener varias).
 *
 * GET  ?consulta_id=N                          -> especialidad actual, opciones (las del médico) y si la HC ya se guardó
 * POST {consulta_id, especialidad}             -> cambia la especialidad (vacío = vuelve a la principal del médico)
 *
 * Solo el médico de la consulta o un administrador. La plantilla de una HC ya guardada queda fija (es la que se usó al guardarla);
 * la especialidad de la consulta rige la plantilla de una HC nueva, los protocolos y las sugerencias.
 */
require_once __DIR__ . '/init_api.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/SeguimientoClinico.php';
require_once __DIR__ . '/modules/MedicoEspecialidadesModule.php';

header('Content-Type: application/json; charset=utf-8');

function ce_responder(int $codigo, array $payload): void {
    http_response_code($codigo);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isset($_SESSION['usuario']) && !isset($_SESSION['medico_id'])) {
    ce_responder(401, ['success' => false, 'error' => 'No autenticado']);
}
$actor = SeguimientoClinico::actorDesdeSesion($_SESSION);
if ($actor === null) {
    ce_responder(403, ['success' => false, 'error' => 'No autorizado']);
}
$conn = $mysqli ?? null;
if (!$conn instanceof mysqli) {
    ce_responder(500, ['success' => false, 'error' => 'Sin conexion a la base de datos']);
}

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($metodo === 'GET') {
    api_liberar_sesion_lectura();
}
$entrada = [];
if ($metodo === 'POST') {
    $entrada = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($entrada)) $entrada = $_POST;
}
$consultaId = (int)($metodo === 'POST' ? ($entrada['consulta_id'] ?? 0) : ($_GET['consulta_id'] ?? 0));
$info = $consultaId > 0 ? MedicoEspecialidadesModule::opcionesConsulta($conn, $consultaId) : null;
if ($info === null) {
    ce_responder(404, ['success' => false, 'error' => 'Consulta no encontrada']);
}
// Solo el médico de la consulta (o un administrador) la ve y la cambia.
if (!$actor['admin'] && (int)$actor['medico_id'] !== (int)$info['medico_id']) {
    ce_responder(403, ['success' => false, 'error' => 'Esta consulta es de otro médico']);
}

if ($metodo === 'POST') {
    $r = MedicoEspecialidadesModule::fijarEnConsulta($conn, $consultaId, (string)($entrada['especialidad'] ?? ''));
    if (!$r['ok']) ce_responder(422, ['success' => false, 'error' => $r['error']]);
    $info = MedicoEspecialidadesModule::opcionesConsulta($conn, $consultaId);
} elseif ($metodo !== 'GET') {
    ce_responder(405, ['success' => false, 'error' => 'Método no permitido']);
}

$st = $conn->prepare('SELECT 1 FROM historia_clinica WHERE consulta_id = ? LIMIT 1');
$st->bind_param('i', $consultaId);
$st->execute();
$hcGuardada = (bool)$st->get_result()->fetch_assoc();
$st->close();

ce_responder(200, [
    'success' => true,
    'consulta_id' => $consultaId,
    'especialidad' => $info['actual'],
    'opciones' => $info['opciones'],
    'hc_guardada' => $hcGuardada,
]);
