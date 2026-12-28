<?php
/**
 * Plantillas de WhatsApp de Recordatorios.
 *  GET                                 -> plantillas vigentes (administrador y recepcionista)
 *  POST {accion:'guardar', clave, texto} | {accion:'restaurar', clave}   (solo administrador)
 */
require_once __DIR__ . '/init_api.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/PlantillasWhatsApp.php';

function pw_responder(int $codigo, array $cuerpo): void {
    http_response_code($codigo);
    echo json_encode($cuerpo);
    exit;
}

if (!isset($_SESSION['usuario']) || !is_array($_SESSION['usuario'])) {
    pw_responder(401, ['success' => false, 'error' => 'No autenticado']);
}
$rol = trim((string)($_SESSION['usuario']['rol'] ?? ''));
if (!in_array($rol, ['administrador', 'recepcionista'], true)) {
    pw_responder(403, ['success' => false, 'error' => 'No autorizado']);
}

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    if ($rol !== 'administrador') {
        pw_responder(403, ['success' => false, 'error' => 'Solo el administrador puede editar las plantillas']);
    }
    $p = json_decode(file_get_contents('php://input'), true);
    $accion = is_array($p) ? trim((string)($p['accion'] ?? '')) : '';
    $clave = is_array($p) ? trim((string)($p['clave'] ?? '')) : '';
    if ($accion === 'guardar') {
        if (!PlantillasWhatsApp::guardar($conn, $clave, (string)($p['texto'] ?? ''), (int)($_SESSION['usuario']['id'] ?? 0))) {
            pw_responder(400, ['success' => false, 'error' => 'Plantilla no valida (vacia, muy larga o clave desconocida)']);
        }
    } elseif ($accion === 'restaurar') {
        if (!PlantillasWhatsApp::restaurar($conn, $clave)) {
            pw_responder(400, ['success' => false, 'error' => 'Clave desconocida']);
        }
    } else {
        pw_responder(400, ['success' => false, 'error' => 'Accion no valida']);
    }
}

pw_responder(200, [
    'success' => true,
    'plantillas' => PlantillasWhatsApp::todas($conn),
    'por_defecto' => PlantillasWhatsApp::defaults(),
    'etiquetas' => PlantillasWhatsApp::etiquetas(),
    'puede_editar' => $rol === 'administrador',
]);
