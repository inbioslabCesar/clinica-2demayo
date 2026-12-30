<?php
/**
 * Ajustes del cobro (comprobante, metodo de pago por defecto y metodos visibles).
 *  GET  -> cualquier usuario autenticado (lo usan las pantallas de cobro)
 *  POST {ticket_modo, metodo_defecto, metodos_visibles[]} -> solo administrador
 */
require_once __DIR__ . '/init_api.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/ConfiguracionCobro.php';

function cc_resp(int $codigo, array $cuerpo): void {
    http_response_code($codigo);
    echo json_encode($cuerpo);
    exit;
}
if (!isset($_SESSION['usuario']) || !is_array($_SESSION['usuario'])) {
    cc_resp(401, ['success' => false, 'error' => 'No autenticado']);
}
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    if (trim((string)($_SESSION['usuario']['rol'] ?? '')) !== 'administrador') {
        cc_resp(403, ['success' => false, 'error' => 'Solo el administrador puede cambiar estos ajustes']);
    }
    $p = json_decode(file_get_contents('php://input'), true);
    if (!is_array($p)) {
        cc_resp(400, ['success' => false, 'error' => 'JSON invalido']);
    }
    $cfg = ConfiguracionCobro::guardar($conn, $p, (int)($_SESSION['usuario']['id'] ?? 0));
    cc_resp(200, ['success' => true, 'config' => $cfg]);
}
cc_resp(200, ['success' => true, 'config' => ConfiguracionCobro::obtener($conn)]);
