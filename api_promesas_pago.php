<?php
/**
 * Fecha prometida de pago de un saldo pendiente (recepcion pregunta "¿cuando pagaria?").
 *  POST {accion:'guardar', cotizacion_id, fecha_promesa:'YYYY-MM-DD', nota?}
 *  POST {accion:'quitar', cotizacion_id}
 * Roles: administrador, recepcionista.
 */
require_once __DIR__ . '/init_api.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/PromesasPago.php';

function pp_responder(int $codigo, array $cuerpo): void {
    http_response_code($codigo);
    echo json_encode($cuerpo);
    exit;
}

if (!isset($_SESSION['usuario']) || !is_array($_SESSION['usuario'])) {
    pp_responder(401, ['success' => false, 'error' => 'No autenticado']);
}
if (!in_array(trim((string)($_SESSION['usuario']['rol'] ?? '')), ['administrador', 'recepcionista'], true)) {
    pp_responder(403, ['success' => false, 'error' => 'No autorizado']);
}
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    pp_responder(405, ['success' => false, 'error' => 'Metodo no permitido']);
}
$p = json_decode(file_get_contents('php://input'), true);
if (!is_array($p)) {
    pp_responder(400, ['success' => false, 'error' => 'JSON invalido']);
}
$cotizacionId = (int)($p['cotizacion_id'] ?? 0);
$usuarioId = (int)($_SESSION['usuario']['id'] ?? 0);
if ($cotizacionId <= 0) {
    pp_responder(400, ['success' => false, 'error' => 'Cotizacion requerida']);
}
$st = $conn->prepare('SELECT COALESCE(saldo_pendiente, 0) AS saldo, estado FROM cotizaciones WHERE id = ? LIMIT 1');
$st->bind_param('i', $cotizacionId);
$st->execute();
$cot = $st->get_result()->fetch_assoc();
$st->close();
if (!$cot) {
    pp_responder(404, ['success' => false, 'error' => 'Cotizacion no encontrada']);
}

$accion = trim((string)($p['accion'] ?? ''));
if ($accion === 'guardar') {
    if ((float)$cot['saldo'] <= 0) {
        pp_responder(409, ['success' => false, 'error' => 'La cotizacion no tiene saldo pendiente']);
    }
    $fecha = trim((string)($p['fecha_promesa'] ?? ''));
    if (!PromesasPago::fechaValida($fecha)) {
        pp_responder(400, ['success' => false, 'error' => 'Fecha invalida']);
    }
    if ($fecha < date('Y-m-d')) {
        pp_responder(400, ['success' => false, 'error' => 'La fecha prometida no puede ser anterior a hoy']);
    }
    if (!PromesasPago::guardar($conn, $cotizacionId, $fecha, (string)($p['nota'] ?? ''), $usuarioId)) {
        pp_responder(500, ['success' => false, 'error' => 'No se pudo guardar']);
    }
    pp_responder(200, ['success' => true, 'cotizacion_id' => $cotizacionId, 'promesa_fecha' => $fecha, 'promesa_nota' => trim((string)($p['nota'] ?? ''))]);
}
if ($accion === 'quitar') {
    PromesasPago::quitar($conn, $cotizacionId);
    pp_responder(200, ['success' => true, 'cotizacion_id' => $cotizacionId]);
}
pp_responder(400, ['success' => false, 'error' => 'Accion no valida']);
