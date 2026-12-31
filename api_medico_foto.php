<?php
// Foto del médico: POST multipart (medico_id + foto) reemplaza la foto; DELETE ?medico_id= la quita.
// Procesamiento y archivos en modules/FotoPerfil.php. La columna medicos.foto se crea sola la primera vez.
require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/auth_check.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/FotoPerfil.php';

header('Content-Type: application/json; charset=utf-8');

function foto_medico_responder(int $codigo, array $payload): void {
    http_response_code($codigo);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

$rol = $_SESSION['usuario']['rol'] ?? null;
if (!in_array($rol, ['administrador', 'recepcionista'], true)) {
    foto_medico_responder(403, ['success' => false, 'error' => 'Solo administracion o recepcion pueden cambiar la foto del medico']);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['POST', 'DELETE'], true)) {
    foto_medico_responder(405, ['success' => false, 'error' => 'Metodo no permitido']);
}

if (!FotoPerfil::asegurarColumnaMedicos($conn)) {
    foto_medico_responder(409, ['success' => false, 'error' => 'No se pudo preparar la base de datos para guardar fotos (medicos.foto). Avise al soporte.']);
}

$medicoId = (int)($method === 'POST' ? ($_POST['medico_id'] ?? 0) : ($_GET['medico_id'] ?? 0));
if ($medicoId <= 0) {
    foto_medico_responder(400, ['success' => false, 'error' => 'medico_id requerido']);
}

$stmt = $conn->prepare('SELECT foto FROM medicos WHERE id = ?');
$stmt->bind_param('i', $medicoId);
$stmt->execute();
$fila = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$fila) {
    foto_medico_responder(404, ['success' => false, 'error' => 'Medico no encontrado']);
}
$anterior = $fila['foto'] ?? null;

function foto_medico_guardar_ruta(mysqli $conn, int $medicoId, ?string $ruta): void {
    $stmt = $conn->prepare('UPDATE medicos SET foto = ? WHERE id = ?');
    $stmt->bind_param('si', $ruta, $medicoId);
    $stmt->execute();
    $stmt->close();
}

if ($method === 'DELETE') {
    foto_medico_guardar_ruta($conn, $medicoId, null);
    FotoPerfil::eliminarArchivos($anterior, __DIR__);
    foto_medico_responder(200, ['success' => true, 'foto' => null]);
}

$archivo = $_FILES['foto'] ?? null;
if (!$archivo || ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($archivo['tmp_name'])) {
    $tamanoExcedido = in_array($archivo['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
    foto_medico_responder(400, ['success' => false, 'error' => $tamanoExcedido ? 'La imagen es demasiado grande (maximo 8 MB).' : 'Archivo requerido (campo: foto)']);
}

try {
    $ruta = FotoPerfil::guardar($archivo['tmp_name'], $medicoId, __DIR__);
} catch (InvalidArgumentException $e) {
    foto_medico_responder(400, ['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('api_medico_foto: ' . $e->getMessage());
    foto_medico_responder(500, ['success' => false, 'error' => 'No se pudo guardar la imagen']);
}

try {
    foto_medico_guardar_ruta($conn, $medicoId, $ruta);
} catch (Throwable $e) {
    FotoPerfil::eliminarArchivos($ruta, __DIR__);
    error_log('api_medico_foto: ' . $e->getMessage());
    foto_medico_responder(500, ['success' => false, 'error' => 'No se pudo registrar la imagen']);
}
if ($anterior !== $ruta) {
    FotoPerfil::eliminarArchivos($anterior, __DIR__);
}
foto_medico_responder(200, ['success' => true, 'foto' => $ruta]);
