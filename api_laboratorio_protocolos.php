<?php
// Protocolos de laboratorio: listas guardadas de examenes, personales, por especialidad o generales.
// Mismas reglas de alcance/permisos que api_receta_protocolos.php (RecetaProtocolos); ver modules/LaboratorioProtocolos.php.
require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/auth_check.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/MedicoEspecialidadesModule.php';
require_once __DIR__ . '/modules/RecetaProtocolos.php';
require_once __DIR__ . '/modules/LaboratorioProtocolos.php';
api_liberar_sesion_lectura();

header('Content-Type: application/json; charset=utf-8');

function lp_responder($codigo, array $payload) {
    http_response_code($codigo);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function lp_json_input() {
    $raw = file_get_contents('php://input');
    $parsed = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : [];
    return is_array($parsed) ? $parsed : [];
}

function lp_load_context($conn, $consultaId) {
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
        $ctx['medico_id'] = (int)$row['medico_id'];
        $ctx['especialidad'] = trim((string)$row['especialidad']);
    }
    return $ctx;
}

function lp_especialidad_de_medico($conn, $medicoId) {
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

/** Quien opera: administrador o medico gestionan; otros roles solo consultan. */
function lp_actor() {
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

function lp_cargar($conn, $id) {
    $stmt = $conn->prepare('SELECT * FROM laboratorio_protocolos WHERE id = ? AND activo = 1 LIMIT 1');
    if (!$stmt) return null;
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** Protocolo existente, visible para el contexto y gestionable por el actor; responde el error y termina si no. */
function lp_cargar_gestionable($conn, $id, $ctx, $actor, $accion) {
    if ($id <= 0) lp_responder(400, ['success' => false, 'error' => 'ID de protocolo invalido']);
    if (empty($actor['gestiona'])) lp_responder(403, ['success' => false, 'error' => 'Solo el médico o el administrador pueden modificar protocolos']);

    $row = lp_cargar($conn, $id);
    if (!$row || (empty($actor['admin']) && !RecetaProtocolos::visibleEn($row, (int)$ctx['medico_id'], RecetaProtocolos::minusculas($ctx['especialidad'])))) {
        lp_responder(404, ['success' => false, 'error' => 'Protocolo no encontrado']);
    }
    $permitido = $accion === 'eliminar' ? RecetaProtocolos::puedeEliminar($row, $actor) : RecetaProtocolos::puedeEditar($row, $actor);
    if (!$permitido) {
        lp_responder(403, ['success' => false, 'error' => $accion === 'eliminar'
            ? 'Solo el autor o el administrador pueden eliminar este protocolo'
            : 'Este protocolo es personal de otro médico']);
    }
    return $row;
}

/** [medico_id, especialidad] a guardar segun el alcance elegido (null = vacio). */
function lp_campos_alcance($conn, $scope, $ctx, $actor) {
    $duenio = (int)$actor['medico_id'] > 0 ? (int)$actor['medico_id'] : (int)$ctx['medico_id'];
    $esp = $duenio > 0 ? lp_especialidad_de_medico($conn, $duenio) : '';
    if ($esp === '') $esp = trim((string)$ctx['especialidad']);

    if ($scope === 'general') return [null, null];
    if ($scope === 'especialidad') {
        if ($esp === '') lp_responder(400, ['success' => false, 'error' => 'No hay especialidad definida para compartir por especialidad']);
        return [null, $esp];
    }
    if ($duenio <= 0) lp_responder(400, ['success' => false, 'error' => 'No se pudo determinar el médico dueño del protocolo']);
    return [$duenio, $esp !== '' ? $esp : null];
}

/** Items a guardar desde los ids recibidos: solo examenes activos; responde el error si no queda ninguno. */
function lp_items_desde_body($conn, array $body) {
    $ids = LaboratorioProtocolos::limpiarIds($body['examenes'] ?? []);
    if (!$ids) lp_responder(400, ['success' => false, 'error' => 'Debe incluir al menos un examen']);
    $r = LaboratorioProtocolos::itemsParaGuardar($ids, LaboratorioProtocolos::cargarCatalogo($conn, $ids));
    if (!$r['items']) lp_responder(400, ['success' => false, 'error' => 'Ninguno de los exámenes está disponible en el catálogo']);
    return $r['items'];
}

$method = $_SERVER['REQUEST_METHOD'];
$tablaExiste = LaboratorioProtocolos::tablaExiste($conn);

if ($method === 'GET') {
    $consultaId = isset($_GET['consulta_id']) ? (int)$_GET['consulta_id'] : 0;
    $ctx = lp_load_context($conn, $consultaId);
    $actor = lp_actor();
    $contexto = [
        'consulta_id' => $consultaId,
        'medico_id' => (int)$ctx['medico_id'],
        'especialidad' => $ctx['especialidad'],
        'puede_gestionar' => !empty($actor['gestiona']),
    ];
    // Sin la tabla (clinica sin el script) la pantalla simplemente no muestra protocolos.
    if (!$tablaExiste) {
        echo json_encode(['success' => true, 'disponible' => false, 'contexto' => $contexto, 'data' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $medicoId = (int)$ctx['medico_id'];
    $espNorm = RecetaProtocolos::minusculas($ctx['especialidad']);
    $sql = 'SELECT * FROM laboratorio_protocolos WHERE activo = 1';
    $types = '';
    $params = [];
    if ($medicoId > 0 && $espNorm !== '') {
        $sql .= ' AND ((medico_id = ?) OR (medico_id IS NULL AND (LOWER(TRIM(COALESCE(especialidad, ""))) = ? OR COALESCE(especialidad, "") = "")))';
        $types = 'is';
        $params = [$medicoId, $espNorm];
    } elseif ($medicoId > 0) {
        $sql .= ' AND (medico_id = ? OR medico_id IS NULL)';
        $types = 'i';
        $params = [$medicoId];
    } elseif ($espNorm !== '') {
        $sql .= ' AND (LOWER(TRIM(COALESCE(especialidad, ""))) = ? OR COALESCE(especialidad, "") = "")';
        $types = 's';
        $params = [$espNorm];
    }
    $sql .= ' ORDER BY CASE WHEN medico_id IS NOT NULL THEN 0 ELSE 1 END,
                       CASE WHEN TRIM(COALESCE(especialidad, "")) <> "" THEN 0 ELSE 1 END,
                       nombre ASC, id DESC LIMIT 300';

    $stmt = $conn->prepare($sql);
    if (!$stmt) lp_responder(500, ['success' => false, 'error' => 'No se pudo consultar protocolos']);
    if ($types !== '') $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $filas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $decodificados = [];
    $todosIds = [];
    foreach ($filas as $i => $fila) {
        $items = is_string($fila['items_json'] ?? null) ? json_decode($fila['items_json'], true) : [];
        $decodificados[$i] = is_array($items) ? $items : [];
        foreach (LaboratorioProtocolos::limpiarIds($decodificados[$i]) as $id) $todosIds[] = $id;
    }
    $catalogo = LaboratorioProtocolos::cargarCatalogo($conn, $todosIds);

    $rows = [];
    foreach ($filas as $i => $row) {
        $rows[] = [
            'id' => (int)$row['id'],
            'nombre' => (string)$row['nombre'],
            'especialidad' => (string)($row['especialidad'] ?? ''),
            'medico_id' => isset($row['medico_id']) ? (int)$row['medico_id'] : null,
            'alcance' => RecetaProtocolos::alcance($row['medico_id'] ?? null, $row['especialidad'] ?? ''),
            'items' => LaboratorioProtocolos::itemsParaMostrar($decodificados[$i], $catalogo),
            'creado_en' => (string)($row['creado_en'] ?? ''),
            'actualizado_en' => (string)($row['actualizado_en'] ?? ''),
            'creado_por_nombre' => (string)($row['creado_por_nombre'] ?? ''),
            'actualizado_por_nombre' => (string)($row['actualizado_por_nombre'] ?? ''),
            'puede_editar' => RecetaProtocolos::puedeEditar($row, $actor),
            'puede_eliminar' => RecetaProtocolos::puedeEliminar($row, $actor),
            'puede_cambiar_alcance' => RecetaProtocolos::puedeCambiarAlcance($row, $actor),
        ];
    }

    echo json_encode(['success' => true, 'disponible' => true, 'contexto' => $contexto, 'data' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'POST') {
    if (!$tablaExiste) {
        lp_responder(503, ['success' => false, 'error' => 'Los protocolos de laboratorio aún no están habilitados en esta clínica']);
    }
    $body = lp_json_input();
    $action = trim((string)($body['action'] ?? 'save'));
    $ctx = lp_load_context($conn, (int)($body['consulta_id'] ?? 0));
    $actor = lp_actor();

    if ($action === 'delete') {
        $id = (int)($body['id'] ?? 0);
        lp_cargar_gestionable($conn, $id, $ctx, $actor, 'eliminar');
        $stmt = $conn->prepare('UPDATE laboratorio_protocolos SET activo = 0 WHERE id = ? LIMIT 1');
        if (!$stmt) lp_responder(500, ['success' => false, 'error' => 'No se pudo eliminar protocolo']);
        $stmt->bind_param('i', $id);
        $ok = $stmt->execute();
        $stmt->close();
        echo json_encode(['success' => (bool)$ok]);
        exit;
    }

    $nombre = trim((string)($body['nombre'] ?? ''));
    if ($nombre === '') lp_responder(400, ['success' => false, 'error' => 'Nombre de protocolo requerido']);
    $nombre = mb_substr($nombre, 0, 150, 'UTF-8');
    $itemsJson = json_encode(lp_items_desde_body($conn, $body), JSON_UNESCAPED_UNICODE);

    if ($action === 'update') {
        $id = (int)($body['id'] ?? 0);
        $row = lp_cargar_gestionable($conn, $id, $ctx, $actor, 'editar');
        $alcanceActual = RecetaProtocolos::alcance($row['medico_id'] ?? null, $row['especialidad'] ?? '');
        $scope = isset($body['scope']) ? RecetaProtocolos::normalizarAlcance($body['scope']) : $alcanceActual;

        $sets = ['nombre = ?', 'items_json = ?', 'actualizado_por_nombre = ?'];
        $types = 'sss';
        $vals = [$nombre, $itemsJson, $actor['nombre']];
        if ($scope !== $alcanceActual) {
            if (!RecetaProtocolos::puedeCambiarAlcance($row, $actor)) {
                lp_responder(403, ['success' => false, 'error' => 'Solo el autor o el administrador pueden cambiar quién ve este protocolo']);
            }
            [$storeMedicoId, $storeEspecialidad] = lp_campos_alcance($conn, $scope, $ctx, $actor);
            $sets[] = 'medico_id = ?';
            $sets[] = 'especialidad = ?';
            $types .= 'is';
            $vals[] = $storeMedicoId;
            $vals[] = $storeEspecialidad;
        }
        $types .= 'i';
        $vals[] = $id;

        $stmt = $conn->prepare('UPDATE laboratorio_protocolos SET ' . implode(', ', $sets) . ' WHERE id = ? LIMIT 1');
        if (!$stmt) lp_responder(500, ['success' => false, 'error' => 'No se pudo actualizar protocolo']);
        $stmt->bind_param($types, ...$vals);
        $ok = $stmt->execute();
        $stmt->close();
        echo json_encode(['success' => (bool)$ok, 'id' => $id]);
        exit;
    }

    if (empty($actor['gestiona'])) {
        lp_responder(403, ['success' => false, 'error' => 'Solo el médico o el administrador pueden crear protocolos']);
    }
    $scope = RecetaProtocolos::normalizarAlcance($body['scope'] ?? 'medico');
    [$storeMedicoId, $storeEspecialidad] = lp_campos_alcance($conn, $scope, $ctx, $actor);
    $autorMedicoId = (int)$actor['medico_id'] > 0 ? (int)$actor['medico_id'] : null;
    $usuarioId = (int)$actor['usuario_id'] > 0 ? (int)$actor['usuario_id'] : null;

    $stmt = $conn->prepare('INSERT INTO laboratorio_protocolos (nombre, especialidad, medico_id, activo, items_json, creado_por, autor_medico_id, creado_por_nombre) VALUES (?, ?, ?, 1, ?, ?, ?, ?)');
    if (!$stmt) lp_responder(500, ['success' => false, 'error' => 'No se pudo guardar protocolo']);
    $stmt->bind_param('ssisiis', $nombre, $storeEspecialidad, $storeMedicoId, $itemsJson, $usuarioId, $autorMedicoId, $actor['nombre']);
    $ok = $stmt->execute();
    $newId = $ok ? (int)$stmt->insert_id : 0;
    $stmt->close();

    echo json_encode(['success' => (bool)$ok, 'id' => $newId]);
    exit;
}

lp_responder(405, ['success' => false, 'error' => 'Metodo no permitido']);
