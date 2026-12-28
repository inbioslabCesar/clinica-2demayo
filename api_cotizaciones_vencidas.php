<?php
/**
 * Limpieza de cotizaciones viejas sin pago (solo administrador).
 *  GET                      -> configuracion + simulacro (seguras / a revisar). No cambia nada.
 *  POST {accion:'guardar_config', dias_servicios, dias_farmacia}   (0 = apagado)
 * La anulacion en si usa api_cotizaciones.php (accion 'anular' con vencida=true), que vuelve a verificar cada cotizacion.
 */
require_once __DIR__ . '/init_api.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/VencimientoCotizaciones.php';

function cv_responder(int $codigo, array $cuerpo): void {
    http_response_code($codigo);
    echo json_encode($cuerpo);
    exit;
}

if (!isset($_SESSION['usuario']) || !is_array($_SESSION['usuario'])) {
    cv_responder(401, ['success' => false, 'error' => 'No autenticado']);
}
if (trim((string)($_SESSION['usuario']['rol'] ?? '')) !== 'administrador') {
    cv_responder(403, ['success' => false, 'error' => 'Solo el administrador puede usar esta herramienta']);
}
$metodo = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($metodo === 'POST') {
    $p = json_decode(file_get_contents('php://input'), true);
    if (!is_array($p) || trim((string)($p['accion'] ?? '')) !== 'guardar_config') {
        cv_responder(400, ['success' => false, 'error' => 'Accion no valida']);
    }
    $ok = VencimientoCotizaciones::guardarConfiguracion($conn, (int)($p['dias_servicios'] ?? 0), (int)($p['dias_farmacia'] ?? 0), (int)($_SESSION['usuario']['id'] ?? 0));
    if (!$ok) {
        cv_responder(500, ['success' => false, 'error' => 'No se pudo guardar']);
    }
    cv_responder(200, ['success' => true, 'config' => VencimientoCotizaciones::configuracion($conn)]);
}

$config = VencimientoCotizaciones::configuracion($conn);
$sim = VencimientoCotizaciones::simulacro($conn, $config);
cv_responder(200, [
    'success' => true,
    'config' => $config,
    'motivo' => VencimientoCotizaciones::MOTIVO,
    'seguras' => $sim['seguras'],
    'revisar' => $sim['revisar'],
    'total_seguras' => round($sim['total_seguras'], 2),
]);
