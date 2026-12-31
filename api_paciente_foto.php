<?php
// Foto del paciente (dato personal y de salud: se guarda solo con su autorizacion y no tiene enlace publico).
//   GET  ?paciente_id=N[&mini=1]      entrega la imagen (solo personal con sesion)
//   GET  ?accion=con_foto&ids=1,2,3   devuelve cuales de esos pacientes tienen foto
//   POST multipart (paciente_id, foto, consentimiento=1)  guarda o reemplaza la foto y registra quien y cuando se autorizo
//   DELETE ?paciente_id=N             quita la foto y el consentimiento
// Subir o quitar: administrador o recepcionista. Los archivos viven en uploads/pacientes (acceso directo bloqueado).
require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/auth_check.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/FotoPerfil.php';

function foto_pac_json(int $codigo, array $payload): void {
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function foto_pac_tiene_columnas(mysqli $conn): bool {
    $res = $conn->query("SHOW COLUMNS FROM pacientes LIKE 'foto'");
    return (bool)($res && $res->num_rows > 0);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$rol = $_SESSION['usuario']['rol'] ?? null;
$puedeEscribir = in_array($rol, ['administrador', 'recepcionista'], true);

if ($method === 'GET') {
    if (($_GET['accion'] ?? '') === 'con_foto') {
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? ''))), fn($v) => $v > 0)));
        $ids = array_slice($ids, 0, 300);
        if (!$ids || !foto_pac_tiene_columnas($conn)) {
            foto_pac_json(200, ['success' => true, 'con_foto' => []]);
        }
        $lista = implode(',', $ids);
        $res = $conn->query("SELECT id FROM pacientes WHERE id IN ($lista) AND foto IS NOT NULL AND foto <> ''");
        $con = [];
        while ($res && ($fila = $res->fetch_assoc())) {
            $con[] = (int)$fila['id'];
        }
        foto_pac_json(200, ['success' => true, 'con_foto' => $con]);
    }

    $pid = (int)($_GET['paciente_id'] ?? 0);
    if ($pid <= 0 || !foto_pac_tiene_columnas($conn)) {
        foto_pac_json(404, ['success' => false, 'error' => 'Sin foto']);
    }
    $stmt = $conn->prepare('SELECT foto FROM pacientes WHERE id = ?');
    $stmt->bind_param('i', $pid);
    $stmt->execute();
    $ruta = $stmt->get_result()->fetch_assoc()['foto'] ?? null;
    $stmt->close();
    if (!FotoPerfil::rutaValida($ruta, FotoPerfil::CARPETA_PACIENTES)) {
        foto_pac_json(404, ['success' => false, 'error' => 'Sin foto']);
    }
    if (!empty($_GET['mini'])) {
        $ruta = FotoPerfil::rutaMiniatura($ruta);
    }
    $archivo = __DIR__ . '/' . $ruta;
    if (!is_file($archivo)) {
        foto_pac_json(404, ['success' => false, 'error' => 'Sin foto']);
    }
    $tipo = str_ends_with($ruta, '.webp') ? 'image/webp' : 'image/jpeg';
    header('Content-Type: ' . $tipo);
    header('Content-Length: ' . filesize($archivo));
    header('Cache-Control: private, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    readfile($archivo);
    exit;
}

if (!in_array($method, ['POST', 'DELETE'], true)) {
    foto_pac_json(405, ['success' => false, 'error' => 'Metodo no permitido']);
}
if (!$puedeEscribir) {
    foto_pac_json(403, ['success' => false, 'error' => 'Solo recepcion o administracion pueden cambiar la foto del paciente']);
}
if (!FotoPerfil::asegurarColumnasPacientes($conn)) {
    foto_pac_json(409, ['success' => false, 'error' => 'No se pudo preparar la base de datos para guardar fotos de pacientes. Avise al soporte.']);
}

$pid = (int)($method === 'POST' ? ($_POST['paciente_id'] ?? 0) : ($_GET['paciente_id'] ?? 0));
if ($pid <= 0) {
    foto_pac_json(400, ['success' => false, 'error' => 'paciente_id requerido']);
}
$stmt = $conn->prepare('SELECT foto FROM pacientes WHERE id = ?');
$stmt->bind_param('i', $pid);
$stmt->execute();
$fila = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$fila) {
    foto_pac_json(404, ['success' => false, 'error' => 'Paciente no encontrado']);
}
$anterior = $fila['foto'] ?? null;

if ($method === 'DELETE') {
    $stmt = $conn->prepare('UPDATE pacientes SET foto = NULL, foto_consentimiento_en = NULL, foto_consentimiento_por = NULL WHERE id = ?');
    $stmt->bind_param('i', $pid);
    $stmt->execute();
    $stmt->close();
    FotoPerfil::eliminarArchivos($anterior, __DIR__, FotoPerfil::CARPETA_PACIENTES);
    foto_pac_json(200, ['success' => true]);
}

// La foto solo se guarda si el paciente la autorizo (queda registrado quien y cuando).
if (empty($_POST['consentimiento'])) {
    foto_pac_json(400, ['success' => false, 'error' => 'La foto solo se guarda si el paciente la autoriza.']);
}
$archivo = $_FILES['foto'] ?? null;
if (!$archivo || ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($archivo['tmp_name'])) {
    $excedido = in_array($archivo['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
    foto_pac_json(400, ['success' => false, 'error' => $excedido ? 'La imagen es demasiado grande (maximo 8 MB).' : 'Archivo requerido (campo: foto)']);
}

try {
    $ruta = FotoPerfil::guardar($archivo['tmp_name'], $pid, __DIR__, FotoPerfil::CARPETA_PACIENTES, true);
} catch (InvalidArgumentException $e) {
    foto_pac_json(400, ['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('api_paciente_foto: ' . $e->getMessage());
    foto_pac_json(500, ['success' => false, 'error' => 'No se pudo guardar la imagen']);
}

$usuarioId = (int)($_SESSION['usuario']['id'] ?? 0);
try {
    $stmt = $conn->prepare('UPDATE pacientes SET foto = ?, foto_consentimiento_en = NOW(), foto_consentimiento_por = ? WHERE id = ?');
    $stmt->bind_param('sii', $ruta, $usuarioId, $pid);
    $stmt->execute();
    $stmt->close();
} catch (Throwable $e) {
    FotoPerfil::eliminarArchivos($ruta, __DIR__, FotoPerfil::CARPETA_PACIENTES);
    error_log('api_paciente_foto: ' . $e->getMessage());
    foto_pac_json(500, ['success' => false, 'error' => 'No se pudo registrar la imagen']);
}
if ($anterior !== $ruta) {
    FotoPerfil::eliminarArchivos($anterior, __DIR__, FotoPerfil::CARPETA_PACIENTES);
}
foto_pac_json(200, ['success' => true]);
