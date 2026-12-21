<?php
/**
 * API: imágenes de contenido de plantillas de imagenología (diagramas/esquemas; NO logos).
 * GET ?id=X          → sirve la imagen (usuarios con acceso a imagenología)
 * POST (multipart)   → sube una imagen: campos "imagen" y "nombre" (solo administradores)
 */
require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/modules/ImagenologiaAssetsModule.php';

$usuario = $_SESSION['usuario'] ?? $_SESSION['medico'] ?? null;
$rol = strtolower(trim((string)($usuario['rol'] ?? '')));
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (!$usuario) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Acceso denegado']);
    exit;
}

img_assets_asegurar_tabla($mysqli);

if ($method === 'GET') {
    $fila = img_assets_fila($mysqli, (int)($_GET['id'] ?? 0));
    $ruta = $fila ? img_assets_ruta_absoluta((string)$fila['archivo_path']) : '';
    if (!$fila || $ruta === '' || !is_file($ruta)) {
        http_response_code(404);
        exit;
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    header('Content-Type: ' . $fila['mime_type']);
    header('Content-Length: ' . filesize($ruta));
    header('Cache-Control: private, max-age=86400');
    readfile($ruta);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

if ($method === 'POST') {
    if ($rol !== 'administrador') {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Solo administradores pueden subir imágenes de plantillas']);
        exit;
    }
    $r = img_assets_guardar($mysqli, $_FILES['imagen'] ?? [], (string)($_POST['nombre'] ?? ''), (int)($usuario['id'] ?? 0));
    if (!$r['ok']) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $r['error']]);
        exit;
    }
    echo json_encode(['success' => true, 'asset' => $r], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => 'Método no permitido']);
