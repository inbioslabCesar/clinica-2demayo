<?php
/**
 * Preferencias del propio usuario (solo claves permitidas, ver modules/PreferenciasUsuario.php).
 *   GET  -> {success, preferencias:{clave:valor}}
 *   POST {clave, valor} -> guarda una preferencia
 * Cualquier usuario con sesion; cada uno solo ve y cambia las suyas.
 */
require_once __DIR__ . '/init_api.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/PreferenciasUsuario.php';

function pref_resp(int $codigo, array $cuerpo): void {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
}

$usuarioId = (int)($_SESSION['usuario']['id'] ?? 0);
if (!isset($_SESSION['usuario']) || $usuarioId <= 0) {
    pref_resp(401, ['success' => false, 'error' => 'No autenticado']);
}

$metodo = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($metodo === 'POST') {
    $p = json_decode(file_get_contents('php://input'), true);
    $clave = is_array($p) ? trim((string)($p['clave'] ?? '')) : '';
    $valor = is_array($p) ? trim((string)($p['valor'] ?? '')) : '';
    if (!PreferenciasUsuario::valida($clave, $valor)) {
        pref_resp(400, ['success' => false, 'error' => 'Preferencia no valida']);
    }
    if (!PreferenciasUsuario::guardar($conn, $usuarioId, $clave, $valor)) {
        pref_resp(500, ['success' => false, 'error' => 'No se pudo guardar']);
    }
} elseif ($metodo !== 'GET') {
    pref_resp(405, ['success' => false, 'error' => 'Metodo no permitido']);
}
pref_resp(200, ['success' => true, 'preferencias' => (object)PreferenciasUsuario::leer($conn, $usuarioId)]);
