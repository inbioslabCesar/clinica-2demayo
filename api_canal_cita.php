<?php
/**
 * Canal de reserva de una cita. POST {tipo:'consulta', consulta_id, canal} | {tipo:'servicio', cotizacion_id, servicio_tipo, fecha, canal}
 * Roles: administrador, recepcionista.
 */
require_once __DIR__ . '/init_api.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/LlegadasPaciente.php';
require_once __DIR__ . '/modules/CanalCita.php';

function cc_responder(int $codigo, array $cuerpo): void {
    http_response_code($codigo);
    echo json_encode($cuerpo);
    exit;
}
if (!isset($_SESSION['usuario']) || !is_array($_SESSION['usuario'])) {
    cc_responder(401, ['success' => false, 'error' => 'No autenticado']);
}
if (!in_array(trim((string)($_SESSION['usuario']['rol'] ?? '')), ['administrador', 'recepcionista'], true)) {
    cc_responder(403, ['success' => false, 'error' => 'No autorizado']);
}
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    cc_responder(405, ['success' => false, 'error' => 'Metodo no permitido']);
}
$p = json_decode(file_get_contents('php://input'), true);
if (!is_array($p)) {
    cc_responder(400, ['success' => false, 'error' => 'JSON invalido']);
}
$tipo = trim((string)($p['tipo'] ?? ''));
$clave = $tipo === 'consulta'
    ? LlegadasPaciente::claveConsulta((int)($p['consulta_id'] ?? 0))
    : LlegadasPaciente::claveServicio((int)($p['cotizacion_id'] ?? 0), (string)($p['servicio_tipo'] ?? ''), (string)($p['fecha'] ?? ''));
if ($clave === '') {
    cc_responder(400, ['success' => false, 'error' => 'Cita no valida']);
}
if (!CanalCita::guardar($conn, $clave, (string)($p['canal'] ?? ''), (int)($_SESSION['usuario']['id'] ?? 0))) {
    cc_responder(400, ['success' => false, 'error' => 'Canal no valido']);
}
cc_responder(200, ['success' => true, 'clave' => $clave, 'canal' => strtolower(trim((string)$p['canal']))]);
