<?php

// Documento de un examen externo (convalidado / referido): subir, reemplazar y descargar. Solo personal autenticado;
// los archivos viven en uploads/ocupacional/externos (cerrada al acceso directo) y se sirven solo por este endpoint.
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}

require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_ocupacional.php';
require_once __DIR__ . '/modules/OcupacionalCacheEsquema.php';

function out_doc_externo($code, $payload)
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function require_permiso_doc_externo()
{
    $usuario = $_SESSION['usuario'] ?? null;
    if (!is_array($usuario)) {
        out_doc_externo(401, ['success' => false, 'error' => 'No autenticado']);
    }
    $rol = strtolower(trim((string)($usuario['rol'] ?? '')));
    if (in_array($rol, ['administrador', 'medico'], true)) {
        return;
    }
    $raw = $usuario['permisos'] ?? [];
    if (is_string($raw)) {
        $raw = json_decode($raw, true);
    }
    $permisos = is_array($raw) ? array_map('strval', $raw) : [];
    if (in_array('access_salud_ocupacional', $permisos, true)
        && (in_array('registrar_ordenes_ocupacional', $permisos, true) || in_array('ejecutar_ordenes_ocupacional', $permisos, true))) {
        return;
    }
    out_doc_externo(403, ['success' => false, 'error' => 'No autorizado para esta accion']);
}

require_permiso_doc_externo();

if (!OcupacionalCacheEsquema::tablaExiste($mysqliOcup, 'ocupacional_detalle_externo')) {
    out_doc_externo(409, ['success' => false, 'error' => 'Falta aplicar la migracion sql/2026-12-23']);
}

$baseRelativa = 'uploads/ocupacional/externos';
$baseAbsoluta = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $baseRelativa);

function cargar_externo_doc($conn, $detalleId)
{
    $stmt = $conn->prepare('SELECT x.id, x.tipo, x.documento_path, x.documento_nombre, x.documento_mime, d.orden_id
                            FROM ocupacional_detalle_externo x
                            INNER JOIN ocupacional_orden_detalle d ON d.id = x.orden_detalle_id
                            WHERE x.orden_detalle_id = ? LIMIT 1');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $detalleId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $detalleId = (int)($_GET['detalle_id'] ?? 0);
    $row = $detalleId > 0 ? cargar_externo_doc($mysqliOcup, $detalleId) : null;
    $path = $row ? trim((string)$row['documento_path']) : '';
    if ($path === '') {
        out_doc_externo(404, ['success' => false, 'error' => 'No hay documento para este examen']);
    }
    $absoluto = realpath($baseAbsoluta . DIRECTORY_SEPARATOR . basename($path));
    $baseReal = realpath($baseAbsoluta);
    if ($absoluto === false || $baseReal === false || strpos($absoluto, $baseReal) !== 0 || !is_file($absoluto)) {
        out_doc_externo(404, ['success' => false, 'error' => 'El archivo no existe']);
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $mime = trim((string)$row['documento_mime']) !== '' ? (string)$row['documento_mime'] : 'application/octet-stream';
    $nombre = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string)($row['documento_nombre'] ?: basename($path)));
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="' . $nombre . '"');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($absoluto));
    readfile($absoluto);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    out_doc_externo(405, ['success' => false, 'error' => 'Metodo no permitido']);
}

$detalleId = (int)($_POST['detalle_id'] ?? 0);
$row = $detalleId > 0 ? cargar_externo_doc($mysqliOcup, $detalleId) : null;
if (!$row) {
    out_doc_externo(422, ['success' => false, 'error' => 'Primero marque el examen como referido o convalidado y guarde sus datos']);
}
if (!in_array((string)$row['tipo'], ['referido', 'convalidado'], true)) {
    out_doc_externo(422, ['success' => false, 'error' => 'Solo los examenes referidos o convalidados llevan documento']);
}
$file = $_FILES['archivo'] ?? null;
if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    out_doc_externo(422, ['success' => false, 'error' => 'No se pudo recibir el archivo']);
}
$bytes = (int)($file['size'] ?? 0);
if ($bytes <= 0 || $bytes > 10 * 1024 * 1024) {
    out_doc_externo(422, ['success' => false, 'error' => 'El archivo debe pesar como maximo 10 MB']);
}
$permitidos = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
$mime = (new finfo(FILEINFO_MIME_TYPE))->file((string)$file['tmp_name']);
if (!isset($permitidos[$mime])) {
    out_doc_externo(422, ['success' => false, 'error' => 'Formato no permitido: use PDF, JPG o PNG']);
}
if (!is_dir($baseAbsoluta) && !mkdir($baseAbsoluta, 0775, true) && !is_dir($baseAbsoluta)) {
    out_doc_externo(500, ['success' => false, 'error' => 'No se pudo crear la carpeta de documentos']);
}
$htaccess = $baseAbsoluta . DIRECTORY_SEPARATOR . '.htaccess';
if (!is_file($htaccess)) {
    @file_put_contents($htaccess, "Require all denied\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
}
$nombreArchivo = 'externo_' . $detalleId . '_' . bin2hex(random_bytes(8)) . '.' . $permitidos[$mime];
if (!move_uploaded_file((string)$file['tmp_name'], $baseAbsoluta . DIRECTORY_SEPARATOR . $nombreArchivo)) {
    out_doc_externo(500, ['success' => false, 'error' => 'No se pudo guardar el archivo']);
}
$anterior = trim((string)$row['documento_path']);
$nombreOriginal = mb_substr(trim((string)($file['name'] ?? $nombreArchivo)), 0, 200, 'UTF-8');
$usuarioId = isset($_SESSION['usuario']['id']) ? (int)$_SESSION['usuario']['id'] : null;
$stmt = $mysqliOcup->prepare('UPDATE ocupacional_detalle_externo SET documento_path = ?, documento_nombre = ?, documento_mime = ?, documento_bytes = ?, updated_by = ? WHERE orden_detalle_id = ?');
if (!$stmt) {
    @unlink($baseAbsoluta . DIRECTORY_SEPARATOR . $nombreArchivo);
    out_doc_externo(500, ['success' => false, 'error' => 'No se pudo registrar el documento']);
}
$stmt->bind_param('sssiii', $nombreArchivo, $nombreOriginal, $mime, $bytes, $usuarioId, $detalleId);
$stmt->execute();
$stmt->close();
if ($anterior !== '') {
    @unlink($baseAbsoluta . DIRECTORY_SEPARATOR . basename($anterior));
}

// Con el documento cargado, un examen convalidado pasa a contar como resuelto: se recalcula el estado de la orden
// (mismo criterio que sync_estado_orden_por_detalle de api_ocupacional_ordenes.php; «observada», «cerrada» y «anulada» no cambian).
require_once __DIR__ . '/modules/OcupacionalReglaAptitud.php';
$ordenId = (int)$row['orden_id'];
$stmtDet = $mysqliOcup->prepare('SELECT d.id, d.examen_descripcion, d.estado_ejecucion,
        ' . (OcupacionalCacheEsquema::columnaExiste($mysqliOcup, 'ocupacional_orden_detalle', 'obligatorio') ? 'd.obligatorio' : '1') . ' AS obligatorio,
        (CASE WHEN d.estado_ejecucion = "realizado"
              THEN (CASE WHEN EXISTS (SELECT 1 FROM ocupacional_resultados_clinicos rc WHERE rc.orden_detalle_id = d.id AND rc.estado = "finalizado") THEN 1 ELSE 0 END)
              ELSE NULL END) AS resultado_finalizado,
        (CASE WHEN d.estado_ejecucion = "convalidado"
              THEN (CASE WHEN EXISTS (SELECT 1 FROM ocupacional_detalle_externo x WHERE x.orden_detalle_id = d.id AND COALESCE(x.documento_path, "") <> "") THEN 1 ELSE 0 END)
              ELSE NULL END) AS tiene_documento
    FROM ocupacional_orden_detalle d WHERE d.orden_id = ?');
if ($stmtDet) {
    $stmtDet->bind_param('i', $ordenId);
    $stmtDet->execute();
    $detalles = $stmtDet->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtDet->close();
    $nuevoEstado = OcupacionalReglaAptitud::estadoOrdenSugerido($detalles);
    $stmtUp = $mysqliOcup->prepare('UPDATE ocupacional_ordenes SET estado = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND estado NOT IN ("anulada", "cerrada", "observada") LIMIT 1');
    if ($stmtUp) {
        $stmtUp->bind_param('sii', $nuevoEstado, $usuarioId, $ordenId);
        $stmtUp->execute();
        $stmtUp->close();
    }
}
out_doc_externo(200, ['success' => true, 'data' => ['detalle_id' => $detalleId, 'documento_nombre' => $nombreOriginal, 'documento_bytes' => $bytes]]);
