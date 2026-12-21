<?php
// Protocolos de recomendaciones: textos guardados, personales, por especialidad o generales.
// Mismas reglas de alcance y permisos que api_receta_protocolos.php (modules/RecetaProtocolos.php).
require_once __DIR__ . '/init_api.php';
// Este endpoint solo usa mysqli: no abre la segunda conexion (PDO), que duplicaba las conexiones por pagina de la HC.
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/MedicoEspecialidadesModule.php';
require_once __DIR__ . '/modules/RecetaProtocolos.php';
api_liberar_sesion_lectura();

header('Content-Type: application/json; charset=utf-8');

function rcp_responder($codigo, array $payload) {
    http_response_code($codigo);
    echo json_encode($payload);
    exit;
}

function rcp_json_input() {
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || trim($raw) === '') return [];
    $parsed = json_decode($raw, true);
    return is_array($parsed) ? $parsed : [];
}

function rcp_lower($txt) {
    return RecetaProtocolos::minusculas($txt);
}

/** Quita las líneas en blanco del inicio y los espacios del final, sin tocar la sangría de la primera línea con texto. */
function rcp_recortar_texto($txt) {
    $txt = str_replace(["\r\n", "\r"], "\n", (string)$txt);
    $txt = preg_replace('/\A(?:[ \t\x{00A0}]*\n)+/u', '', $txt) ?? $txt;
    return rtrim($txt);
}

function rcp_ensure_table($conn) {
    $sql = "CREATE TABLE IF NOT EXISTS recomendaciones_protocolos (
        id INT AUTO_INCREMENT PRIMARY KEY,
        nombre VARCHAR(150) NOT NULL,
        contenido_texto TEXT NOT NULL,
        especialidad VARCHAR(120) NULL,
        medico_id INT NULL,
        activo TINYINT(1) NOT NULL DEFAULT 1,
        creado_por INT NULL,
        creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        autor_medico_id INT NULL,
        creado_por_nombre VARCHAR(150) NULL,
        actualizado_por_nombre VARCHAR(150) NULL,
        INDEX idx_rcp_activo (activo),
        INDEX idx_rcp_medico (medico_id),
        INDEX idx_rcp_especialidad (especialidad)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $conn->query($sql);
}

/** Columnas de autoria que existan en esta BD (clinicas sin el script de esquema siguen funcionando sin la marca). */
function rcp_columnas_autoria($conn) {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    $res = $conn->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'recomendaciones_protocolos' AND COLUMN_NAME IN ('autor_medico_id', 'creado_por_nombre', 'actualizado_por_nombre')");
    while ($res && ($r = $res->fetch_assoc())) {
        $cache[$r['COLUMN_NAME']] = true;
    }
    return $cache;
}

function rcp_load_context($conn, $consultaId) {
    $ctx = ['medico_id' => 0, 'especialidad' => ''];
    $consultaId = (int)$consultaId;
    if ($consultaId <= 0) return $ctx;

    $stmt = $conn->prepare('SELECT c.medico_id, ' . MedicoEspecialidadesModule::sqlEspecialidadConsulta($conn) . ' AS especialidad FROM consultas c LEFT JOIN medicos m ON m.id = c.medico_id WHERE c.id = ? LIMIT 1');
    if (!$stmt) return $ctx;
    $stmt->bind_param('i', $consultaId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($row) {
        $ctx['medico_id'] = (int)($row['medico_id'] ?? 0);
        $ctx['especialidad'] = trim((string)($row['especialidad'] ?? ''));
    }
    return $ctx;
}

function rcp_especialidad_de_medico($conn, $medicoId) {
    $medicoId = (int)$medicoId;
    if ($medicoId <= 0) return '';
    $stmt = $conn->prepare('SELECT COALESCE(especialidad, "") AS especialidad FROM medicos WHERE id = ? LIMIT 1');
    if (!$stmt) return '';
    $stmt->bind_param('i', $medicoId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return trim((string)($row['especialidad'] ?? ''));
}

/** Quien opera: administrador (sesion de usuario) o medico (login de medico). Otros roles solo consultan. */
function rcp_actor() {
    $admin = false;
    $medicoId = 0;
    $usuarioId = 0;
    $nombre = '';

    if (isset($_SESSION['usuario']) && is_array($_SESSION['usuario'])) {
        $rol = strtolower(trim((string)($_SESSION['usuario']['rol'] ?? '')));
        $admin = $rol === 'administrador';
        $usuarioId = (int)($_SESSION['usuario']['id'] ?? 0);
        $nombre = trim((string)($_SESSION['usuario']['nombre'] ?? ''));
        if ($rol === 'medico') {
            $medicoId = (int)($_SESSION['usuario']['medico_id'] ?? $usuarioId);
        }
    } elseif (!empty($_SESSION['medico_id'])) {
        $medicoId = (int)$_SESSION['medico_id'];
        $m = isset($_SESSION['medico']) && is_array($_SESSION['medico']) ? $_SESSION['medico'] : [];
        $nombre = trim(trim((string)($m['nombre'] ?? '')) . ' ' . trim((string)($m['apellido'] ?? '')));
    }
    if ($usuarioId <= 0) $usuarioId = (int)($_SESSION['usuario_id'] ?? ($_SESSION['id'] ?? 0));

    return [
        'admin' => $admin,
        'gestiona' => $admin || $medicoId > 0,
        'medico_id' => $medicoId,
        'usuario_id' => $usuarioId,
        'nombre' => $nombre !== '' ? $nombre : 'Usuario',
    ];
}

function rcp_cargar($conn, $id) {
    $stmt = $conn->prepare('SELECT * FROM recomendaciones_protocolos WHERE id = ? AND activo = 1 LIMIT 1');
    if (!$stmt) return null;
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** Protocolo existente, visible para el contexto y gestionable por el actor; responde el error y termina si no. */
function rcp_cargar_gestionable($conn, $id, $ctx, $actor, $accion) {
    if ($id <= 0) rcp_responder(400, ['success' => false, 'error' => 'ID de protocolo invalido']);
    if (empty($actor['gestiona'])) rcp_responder(403, ['success' => false, 'error' => 'Solo el médico o el administrador pueden modificar protocolos']);

    $row = rcp_cargar($conn, $id);
    if (!$row || (empty($actor['admin']) && !RecetaProtocolos::visibleEn($row, (int)$ctx['medico_id'], rcp_lower($ctx['especialidad'])))) {
        rcp_responder(404, ['success' => false, 'error' => 'Protocolo no encontrado']);
    }
    $permitido = $accion === 'eliminar' ? RecetaProtocolos::puedeEliminar($row, $actor) : RecetaProtocolos::puedeEditar($row, $actor);
    if (!$permitido) {
        rcp_responder(403, ['success' => false, 'error' => $accion === 'eliminar'
            ? 'Solo el autor o el administrador pueden eliminar este protocolo'
            : 'Este protocolo es personal de otro médico']);
    }
    return $row;
}

/** [medico_id, especialidad] a guardar segun el alcance elegido (null = vacio). */
function rcp_campos_alcance($conn, $scope, $ctx, $actor) {
    $duenio = (int)$actor['medico_id'] > 0 ? (int)$actor['medico_id'] : (int)$ctx['medico_id'];
    $esp = $duenio > 0 ? rcp_especialidad_de_medico($conn, $duenio) : '';
    if ($esp === '') $esp = trim((string)$ctx['especialidad']);

    if ($scope === 'general') return [null, null];
    if ($scope === 'especialidad') {
        if ($esp === '') rcp_responder(400, ['success' => false, 'error' => 'No hay especialidad definida para compartir por especialidad']);
        return [null, $esp];
    }
    if ($duenio <= 0) rcp_responder(400, ['success' => false, 'error' => 'No se pudo determinar el médico dueño del protocolo']);
    return [$duenio, $esp !== '' ? $esp : null];
}

$method = $_SERVER['REQUEST_METHOD'];
rcp_ensure_table($conn);

if ($method === 'GET') {
    $consultaId = isset($_GET['consulta_id']) ? (int)$_GET['consulta_id'] : 0;
    $ctx = rcp_load_context($conn, $consultaId);
    $medicoId = (int)$ctx['medico_id'];
    $especialidad = trim((string)$ctx['especialidad']);
    $especialidadNorm = rcp_lower($especialidad);
    $actor = rcp_actor();

    $sql = 'SELECT * FROM recomendaciones_protocolos WHERE activo = 1';

    $params = [];
    $types = '';

    if ($medicoId > 0 && $especialidadNorm !== '') {
        $sql .= ' AND ((medico_id = ?) OR (medico_id IS NULL AND (LOWER(TRIM(COALESCE(especialidad, ""))) = ? OR COALESCE(especialidad, "") = "")))';
        $types .= 'is';
        $params[] = $medicoId;
        $params[] = $especialidadNorm;
    } elseif ($medicoId > 0) {
        $sql .= ' AND (medico_id = ? OR medico_id IS NULL)';
        $types .= 'i';
        $params[] = $medicoId;
    } elseif ($especialidadNorm !== '') {
        $sql .= ' AND (LOWER(TRIM(COALESCE(especialidad, ""))) = ? OR COALESCE(especialidad, "") = "")';
        $types .= 's';
        $params[] = $especialidadNorm;
    }

    $sql .= ' ORDER BY
                CASE WHEN medico_id IS NOT NULL THEN 0 ELSE 1 END,
                CASE WHEN TRIM(COALESCE(especialidad, "")) <> "" THEN 0 ELSE 1 END,
                actualizado_en DESC,
                id DESC
              LIMIT 300';

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        rcp_responder(500, ['success' => false, 'error' => 'No se pudo consultar protocolos de recomendaciones']);
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];

    while ($row = $res->fetch_assoc()) {
        $rows[] = [
            'id' => (int)($row['id'] ?? 0),
            'nombre' => (string)($row['nombre'] ?? ''),
            'contenido' => rcp_recortar_texto((string)($row['contenido_texto'] ?? '')),
            'especialidad' => (string)($row['especialidad'] ?? ''),
            'medico_id' => isset($row['medico_id']) ? (int)$row['medico_id'] : null,
            'alcance' => RecetaProtocolos::alcance($row['medico_id'] ?? null, $row['especialidad'] ?? ''),
            'activo' => (int)($row['activo'] ?? 0) === 1,
            'creado_en' => (string)($row['creado_en'] ?? ''),
            'actualizado_en' => (string)($row['actualizado_en'] ?? ''),
            'creado_por_nombre' => (string)($row['creado_por_nombre'] ?? ''),
            'actualizado_por_nombre' => (string)($row['actualizado_por_nombre'] ?? ''),
            'puede_editar' => RecetaProtocolos::puedeEditar($row, $actor),
            'puede_eliminar' => RecetaProtocolos::puedeEliminar($row, $actor),
            'puede_cambiar_alcance' => RecetaProtocolos::puedeCambiarAlcance($row, $actor),
        ];
    }
    $stmt->close();

    echo json_encode([
        'success' => true,
        'contexto' => [
            'consulta_id' => $consultaId,
            'medico_id' => $medicoId,
            'especialidad' => $especialidad,
            'puede_gestionar' => !empty($actor['gestiona']),
        ],
        'data' => $rows,
    ]);
    exit;
}

if ($method === 'POST') {
    $body = rcp_json_input();
    $action = trim((string)($body['action'] ?? 'save'));
    $ctx = rcp_load_context($conn, (int)($body['consulta_id'] ?? 0));
    $actor = rcp_actor();
    $cols = rcp_columnas_autoria($conn);

    if ($action === 'delete') {
        $id = (int)($body['id'] ?? 0);
        rcp_cargar_gestionable($conn, $id, $ctx, $actor, 'eliminar');

        $stmt = $conn->prepare('UPDATE recomendaciones_protocolos SET activo = 0 WHERE id = ? LIMIT 1');
        if (!$stmt) rcp_responder(500, ['success' => false, 'error' => 'No se pudo eliminar el protocolo']);
        $stmt->bind_param('i', $id);
        $ok = $stmt->execute();
        $stmt->close();

        echo json_encode(['success' => (bool)$ok]);
        exit;
    }

    $nombre = trim((string)($body['nombre'] ?? ''));
    // Se conserva la sangría de la primera línea (pegado desde Word): solo se quitan líneas en blanco al inicio y espacios al final.
    $contenido = rcp_recortar_texto((string)($body['contenido'] ?? ''));
    if ($nombre === '') rcp_responder(400, ['success' => false, 'error' => 'Nombre de protocolo requerido']);
    if (trim($contenido) === '') rcp_responder(400, ['success' => false, 'error' => 'Contenido de recomendacion requerido']);
    $nombre = function_exists('mb_substr') ? mb_substr($nombre, 0, 150, 'UTF-8') : substr($nombre, 0, 150);

    if ($action === 'update') {
        $id = (int)($body['id'] ?? 0);
        $row = rcp_cargar_gestionable($conn, $id, $ctx, $actor, 'editar');

        $alcanceActual = RecetaProtocolos::alcance($row['medico_id'] ?? null, $row['especialidad'] ?? '');
        $scope = isset($body['scope']) ? RecetaProtocolos::normalizarAlcance($body['scope']) : $alcanceActual;

        $sets = ['nombre = ?', 'contenido_texto = ?'];
        $types = 'ss';
        $vals = [$nombre, $contenido];

        if ($scope !== $alcanceActual) {
            if (!RecetaProtocolos::puedeCambiarAlcance($row, $actor)) {
                rcp_responder(403, ['success' => false, 'error' => 'Solo el autor o el administrador pueden cambiar quién ve este protocolo']);
            }
            [$storeMedicoId, $storeEspecialidad] = rcp_campos_alcance($conn, $scope, $ctx, $actor);
            $sets[] = 'medico_id = ?';
            $sets[] = 'especialidad = ?';
            $types .= 'is';
            $vals[] = $storeMedicoId;
            $vals[] = $storeEspecialidad;
        }
        if (isset($cols['actualizado_por_nombre'])) {
            $sets[] = 'actualizado_por_nombre = ?';
            $types .= 's';
            $vals[] = $actor['nombre'];
        }
        $types .= 'i';
        $vals[] = $id;

        $stmt = $conn->prepare('UPDATE recomendaciones_protocolos SET ' . implode(', ', $sets) . ' WHERE id = ? LIMIT 1');
        if (!$stmt) rcp_responder(500, ['success' => false, 'error' => 'No se pudo actualizar el protocolo']);
        $stmt->bind_param($types, ...$vals);
        $ok = $stmt->execute();
        $stmt->close();

        echo json_encode(['success' => (bool)$ok, 'id' => $id]);
        exit;
    }

    if (empty($actor['gestiona'])) {
        rcp_responder(403, ['success' => false, 'error' => 'Solo el médico o el administrador pueden crear protocolos']);
    }
    $scope = RecetaProtocolos::normalizarAlcance($body['scope'] ?? 'medico');
    [$storeMedicoId, $storeEspecialidad] = rcp_campos_alcance($conn, $scope, $ctx, $actor);

    $columnas = ['nombre', 'contenido_texto', 'especialidad', 'medico_id', 'activo', 'creado_por'];
    $types = 'sssii';
    $vals = [$nombre, $contenido, $storeEspecialidad, $storeMedicoId, (int)$actor['usuario_id']];
    $marcas = '?, ?, ?, ?, 1, ?';
    if (isset($cols['autor_medico_id'])) {
        $columnas[] = 'autor_medico_id';
        $marcas .= ', ?';
        $types .= 'i';
        $vals[] = (int)$actor['medico_id'] > 0 ? (int)$actor['medico_id'] : null;
    }
    if (isset($cols['creado_por_nombre'])) {
        $columnas[] = 'creado_por_nombre';
        $marcas .= ', ?';
        $types .= 's';
        $vals[] = $actor['nombre'];
    }

    $stmt = $conn->prepare('INSERT INTO recomendaciones_protocolos (' . implode(', ', $columnas) . ') VALUES (' . $marcas . ')');
    if (!$stmt) rcp_responder(500, ['success' => false, 'error' => 'No se pudo guardar protocolo']);
    $stmt->bind_param($types, ...$vals);
    $ok = $stmt->execute();
    $newId = $ok ? (int)$stmt->insert_id : 0;
    $stmt->close();

    echo json_encode(['success' => (bool)$ok, 'id' => $newId]);
    exit;
}

rcp_responder(405, ['success' => false, 'error' => 'Metodo no permitido']);
