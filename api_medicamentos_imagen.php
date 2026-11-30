<?php
// Foto del medicamento (panel del quimico): POST multipart (medicamento_id + imagen) reemplaza la foto; DELETE ?medicamento_id= la quita.
// Procesamiento y archivos en modules/MedicamentoImagen.php. Requiere la columna medicamentos.imagen_url (sql/2026-11-30/011).
require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/auth_check.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/MedicamentoImagen.php';

header('Content-Type: application/json; charset=utf-8');

function med_img_responder(int $codigo, array $payload): void {
    http_response_code($codigo);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

$rol = $_SESSION['usuario']['rol'] ?? null;
if (!in_array($rol, ['administrador', 'quimico'], true)) {
    med_img_responder(403, ['success' => false, 'error' => 'Solo quimico o administrador pueden cambiar la foto del medicamento']);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['POST', 'DELETE'], true)) {
    med_img_responder(405, ['success' => false, 'error' => 'Metodo no permitido']);
}

$colRes = $conn->query("SHOW COLUMNS FROM medicamentos LIKE 'imagen_url'");
if (!$colRes || $colRes->num_rows === 0) {
    med_img_responder(409, ['success' => false, 'error' => 'Falta aplicar la actualizacion de base de datos (medicamentos.imagen_url).']);
}

$medId = (int)($method === 'POST' ? ($_POST['medicamento_id'] ?? 0) : ($_GET['medicamento_id'] ?? 0));
if ($medId <= 0) {
    med_img_responder(400, ['success' => false, 'error' => 'medicamento_id requerido']);
}

$stmt = $conn->prepare('SELECT imagen_url FROM medicamentos WHERE id = ?');
$stmt->bind_param('i', $medId);
$stmt->execute();
$fila = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$fila) {
    med_img_responder(404, ['success' => false, 'error' => 'Medicamento no encontrado']);
}
$anterior = $fila['imagen_url'] ?? null;

function med_img_guardar_ruta(mysqli $conn, int $medId, ?string $ruta): void {
    $stmt = $conn->prepare('UPDATE medicamentos SET imagen_url = ? WHERE id = ?');
    $stmt->bind_param('si', $ruta, $medId);
    $stmt->execute();
    $stmt->close();
}

if ($method === 'DELETE') {
    med_img_guardar_ruta($conn, $medId, null);
    MedicamentoImagen::eliminarArchivos($anterior, __DIR__);
    med_img_responder(200, ['success' => true, 'imagen_url' => null]);
}

$archivo = $_FILES['imagen'] ?? null;
if (!$archivo || ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($archivo['tmp_name'])) {
    $tamanoExcedido = in_array($archivo['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
    med_img_responder(400, ['success' => false, 'error' => $tamanoExcedido ? 'La imagen es demasiado grande (maximo 8 MB).' : 'Archivo requerido (campo: imagen)']);
}

try {
    $ruta = MedicamentoImagen::guardar($archivo['tmp_name'], $medId, __DIR__);
} catch (InvalidArgumentException $e) {
    med_img_responder(400, ['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('api_medicamentos_imagen: ' . $e->getMessage());
    med_img_responder(500, ['success' => false, 'error' => 'No se pudo guardar la imagen']);
}

try {
    med_img_guardar_ruta($conn, $medId, $ruta);
} catch (Throwable $e) {
    MedicamentoImagen::eliminarArchivos($ruta, __DIR__);
    error_log('api_medicamentos_imagen: ' . $e->getMessage());
    med_img_responder(500, ['success' => false, 'error' => 'No se pudo registrar la imagen']);
}
if ($anterior !== $ruta) {
    MedicamentoImagen::eliminarArchivos($anterior, __DIR__);
}
med_img_responder(200, ['success' => true, 'imagen_url' => $ruta]);
