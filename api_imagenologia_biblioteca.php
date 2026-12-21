<?php
/**
 * API: Biblioteca de secciones reutilizables de plantillas de imagenología (solo administradores).
 * Una sección guardada aquí (datos de paciente, fetometría, checklist anatómico, nota legal,
 * recomendaciones…) se COPIA a la plantilla al insertarla; no queda enlazada, así los informes ya
 * emitidos y sus instantáneas no cambian si la biblioteca se edita después.
 *
 * GET                       → secciones activas
 * POST   {nombre, seccion}  → crea (o actualiza con id)
 * DELETE ?id=X              → desactiva
 */

require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth_check.php';

header('Content-Type: application/json; charset=utf-8');

$usuario = $_SESSION['usuario'] ?? $_SESSION['medico'] ?? null;
$rol = strtolower(trim((string)($usuario['rol'] ?? '')));
if (!$usuario || $rol !== 'administrador') {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Solo administradores pueden usar la biblioteca de secciones']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET' && session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// Tabla idempotente (misma definición que sql/2026-12-21_imagenologia_plantillas_v2_fase1.sql)
$mysqli->query("CREATE TABLE IF NOT EXISTS imagenologia_biblioteca_secciones (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(150) NOT NULL,
    descripcion VARCHAR(255) NULL,
    seccion_json LONGTEXT NOT NULL,
    es_activa TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_activa_nombre (es_activa, nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

if ($method === 'GET') {
    $res = $mysqli->query('SELECT id, nombre, descripcion, seccion_json FROM imagenologia_biblioteca_secciones WHERE es_activa = 1 ORDER BY nombre');
    $items = [];
    while ($res && ($row = $res->fetch_assoc())) {
        $row['id'] = (int)$row['id'];
        $row['seccion'] = json_decode((string)$row['seccion_json'], true);
        unset($row['seccion_json']);
        if (is_array($row['seccion'])) $items[] = $row;
    }
    echo json_encode(['success' => true, 'secciones' => $items], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true);
    $nombre = trim((string)($in['nombre'] ?? ''));
    $desc = trim((string)($in['descripcion'] ?? ''));
    $seccion = $in['seccion'] ?? null;
    $id = (int)($in['id'] ?? 0);
    if ($nombre === '' || !is_array($seccion) || !is_array($seccion['campos'] ?? null) || empty($seccion['campos'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Indica un nombre y una sección con al menos un campo']);
        exit;
    }
    $json = json_encode([
        'id' => (string)($seccion['id'] ?? ''),
        'nombre' => (string)($seccion['nombre'] ?? $nombre),
        'campos' => array_values($seccion['campos']),
    ], JSON_UNESCAPED_UNICODE);
    if ($json === false || strlen($json) > 400000) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'La sección es demasiado grande']);
        exit;
    }
    $nombre = mb_substr($nombre, 0, 150, 'UTF-8');
    $desc = mb_substr($desc, 0, 255, 'UTF-8');
    if ($id > 0) {
        $st = $mysqli->prepare('UPDATE imagenologia_biblioteca_secciones SET nombre = ?, descripcion = ?, seccion_json = ?, es_activa = 1 WHERE id = ?');
        $st->bind_param('sssi', $nombre, $desc, $json, $id);
        $st->execute();
        $st->close();
        echo json_encode(['success' => true, 'id' => $id, 'accion' => 'actualizado']);
    } else {
        $st = $mysqli->prepare('INSERT INTO imagenologia_biblioteca_secciones (nombre, descripcion, seccion_json) VALUES (?, ?, ?)');
        $st->bind_param('sss', $nombre, $desc, $json);
        $st->execute();
        $nuevo = (int)$mysqli->insert_id;
        $st->close();
        echo json_encode(['success' => true, 'id' => $nuevo, 'accion' => 'creado']);
    }
    exit;
}

if ($method === 'DELETE') {
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'id requerido']);
        exit;
    }
    $st = $mysqli->prepare('UPDATE imagenologia_biblioteca_secciones SET es_activa = 0 WHERE id = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $st->close();
    echo json_encode(['success' => true, 'accion' => 'desactivado']);
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => 'Método no permitido']);
