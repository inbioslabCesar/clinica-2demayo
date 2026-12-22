<?php

// Solo usa mysqli: se omite la conexión PDO para no gastar otra conexión por petición (límite de Hostinger por segundo).
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}

require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_ocupacional.php';
require_once __DIR__ . '/modules/OcupacionalCacheEsquema.php';
require_once __DIR__ . '/modules/OcupacionalTrabajadorIdentidad.php';
api_liberar_sesion_lectura();

function reply($code, $payload)
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload);
    exit;
}

function with_debug_sql_error_trab($payload, $conn)
{
    if (function_exists('api_debug_enabled') && api_debug_enabled() && $conn instanceof mysqli) {
        $payload['sql_error'] = (string)($conn->error ?? '');
        $payload['sql_errno'] = (int)($conn->errno ?? 0);
    }
    return $payload;
}

function bindParamsDynamic($stmt, $types, $params)
{
    if ($types === '' || empty($params)) {
        return;
    }
    $refs = [];
    foreach ($params as $k => $v) {
        $refs[$k] = &$params[$k];
    }
    array_unshift($refs, $types);
    call_user_func_array([$stmt, 'bind_param'], $refs);
}

function parseSessionPermisos()
{
    $raw = $_SESSION['usuario']['permisos'] ?? [];
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($raw)) {
        return [];
    }
    return array_values(array_filter(array_map('strval', $raw), function ($v) {
        return trim($v) !== '';
    }));
}

function requireOcupPermiso($permiso)
{
    $usuario = $_SESSION['usuario'] ?? null;
    if (!is_array($usuario)) {
        reply(401, ['success' => false, 'error' => 'No autenticado']);
    }
    $rol = strtolower(trim((string) ($usuario['rol'] ?? '')));
    if ($rol === 'administrador') {
        return;
    }
    $permisos = parseSessionPermisos();
    if (!in_array('access_salud_ocupacional', $permisos, true) || !in_array($permiso, $permisos, true)) {
        reply(403, ['success' => false, 'error' => 'No autorizado para esta accion']);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    requireOcupPermiso('registrar_trabajadores_ocupacional');

    $estado = trim((string) ($_GET['estado'] ?? 'todos'));
    $q = trim((string) ($_GET['q'] ?? ''));
    $page = (int) ($_GET['page'] ?? 1);
    $perPage = (int) ($_GET['per_page'] ?? 20);
    $empresaIdFilter = (int) ($_GET['empresa_id'] ?? 0);
    $sortByRaw = trim((string) ($_GET['sort_by'] ?? 'fecha_ingreso'));
    $sortDirRaw = strtolower(trim((string) ($_GET['sort_dir'] ?? 'desc')));
    $page = max(1, $page);
    $perPage = max(1, min($perPage, 100));
    $offset = ($page - 1) * $perPage;

    $sortMap = [
        'fecha_ingreso' => 'p.fecha_ingreso',
        'documento_numero' => 'p.documento_numero',
        'empresa' => 'e.razon_social',
        'created_at' => 'p.created_at',
    ];
    $sortBy = $sortMap[$sortByRaw] ?? 'p.fecha_ingreso';
    $sortDir = $sortDirRaw === 'asc' ? 'ASC' : 'DESC';

    if (!in_array($estado, ['activo', 'retirado', 'anulado', 'todos'], true)) {
        reply(422, ['success' => false, 'error' => 'Filtro estado invalido']);
    }

    $where = [];
    $types = '';
    $params = [];

    if ($estado !== 'todos') {
        $where[] = 'p.estado_laboral = ?';
        $types .= 's';
        $params[] = $estado;
    }

    if ($empresaIdFilter > 0) {
        $where[] = 'p.empresa_id = ?';
        $types .= 'i';
        $params[] = $empresaIdFilter;
    }

    if ($q !== '') {
        $term = '%' . $q . '%';
        $identityIds = [];
        // El CONCAT solo hace falta cuando se busca "nombre apellido"; evita un LIKE extra sobre toda la tabla en búsquedas de una palabra.
        $buscaNombreCompleto = strpos($q, ' ') !== false;
        $sqlIdentitySearch = 'SELECT id FROM pacientes WHERE nombre LIKE ? OR apellido LIKE ?'
            . ($buscaNombreCompleto ? ' OR CONCAT(TRIM(nombre), " ", TRIM(apellido)) LIKE ? OR CONCAT(TRIM(apellido), " ", TRIM(nombre)) LIKE ?' : '')
            . ' LIMIT 500';
        $stmtIdentitySearch = $mysqli->prepare($sqlIdentitySearch);
        if ($stmtIdentitySearch) {
            if ($buscaNombreCompleto) {
                $stmtIdentitySearch->bind_param('ssss', $term, $term, $term, $term);
            } else {
                $stmtIdentitySearch->bind_param('ss', $term, $term);
            }
            $stmtIdentitySearch->execute();
            $resIdentitySearch = $stmtIdentitySearch->get_result();
            while ($identity = $resIdentitySearch->fetch_assoc()) {
                $identityIds[] = (int) $identity['id'];
            }
            $stmtIdentitySearch->close();
        }

        $qConditions = ['p.documento_numero LIKE ?', 'p.puesto_trabajo LIKE ?', 'e.razon_social LIKE ?'];
        $types .= 'sss';
        $params[] = $term;
        $params[] = $term;
        $params[] = $term;
        if (OcupacionalTrabajadorIdentidad::propiaDisponible($mysqliOcup)) {
            $qConditions[] = 'p.nombres LIKE ?';
            $qConditions[] = 'p.apellidos LIKE ?';
            $qConditions[] = 'CONCAT(TRIM(p.nombres), " ", TRIM(p.apellidos)) LIKE ?';
            $qConditions[] = 'CONCAT(TRIM(p.apellidos), " ", TRIM(p.nombres)) LIKE ?';
            $types .= 'ssss';
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }
        if (!empty($identityIds)) {
            $qConditions[] = 'p.external_patient_id IN (' . implode(',', array_fill(0, count($identityIds), '?')) . ')';
            $types .= str_repeat('i', count($identityIds));
            foreach ($identityIds as $identityId) {
                $params[] = $identityId;
            }
        }
        $where[] = '(' . implode(' OR ', $qConditions) . ')';
    }

    $whereSql = empty($where) ? '' : (' WHERE ' . implode(' AND ', $where));

    $sqlCount = 'SELECT COUNT(*) AS total FROM pacientes_ocupacionales p INNER JOIN empresas_ocupacionales e ON e.id = p.empresa_id' . $whereSql;
    $stmtCount = $mysqliOcup->prepare($sqlCount);
    if (!$stmtCount) {
        reply(500, with_debug_sql_error_trab(['success' => false, 'error' => 'No se pudo preparar conteo'], $mysqliOcup));
    }
    bindParamsDynamic($stmtCount, $types, $params);
    $stmtCount->execute();
    $resCount = $stmtCount->get_result();
    $rowCount = $resCount ? $resCount->fetch_assoc() : ['total' => 0];
    $total = (int) ($rowCount['total'] ?? 0);
    $stmtCount->close();

    $sql = 'SELECT p.id, p.empresa_id, p.external_patient_id, p.documento_tipo, p.documento_numero, p.puesto_trabajo, p.area_riesgo, p.tipo_contrato, p.estado_laboral, p.fecha_ingreso, p.created_at, p.updated_at, p.created_by, p.updated_by, e.razon_social FROM pacientes_ocupacionales p INNER JOIN empresas_ocupacionales e ON e.id = p.empresa_id' . $whereSql . ' ORDER BY ' . $sortBy . ' ' . $sortDir . ', p.id DESC LIMIT ? OFFSET ?';
    $stmtList = $mysqliOcup->prepare($sql);

    if (!$stmtList) {
        reply(500, with_debug_sql_error_trab(['success' => false, 'error' => 'No se pudo preparar listado'], $mysqliOcup));
    }

    $typesData = $types . 'ii';
    $paramsData = $params;
    $paramsData[] = $perPage;
    $paramsData[] = $offset;
    bindParamsDynamic($stmtList, $typesData, $paramsData);

    $stmtList->execute();
    $res = $stmtList->get_result();
    $rows = [];
    while ($row = $res->fetch_assoc()) {
        $rows[] = [
            'id' => (int) $row['id'],
            'empresa_id' => (int) $row['empresa_id'],
            'empresa' => (string) ($row['razon_social'] ?? ''),
            'external_patient_id' => (int) $row['external_patient_id'],
            'documento_tipo' => (string) ($row['documento_tipo'] ?? ''),
            'documento_numero' => (string) ($row['documento_numero'] ?? ''),
            'puesto_trabajo' => (string) ($row['puesto_trabajo'] ?? ''),
            'area_riesgo' => (string) ($row['area_riesgo'] ?? ''),
            'tipo_contrato' => (string) ($row['tipo_contrato'] ?? ''),
            'estado_laboral' => (string) ($row['estado_laboral'] ?? ''),
            'fecha_ingreso' => (string) ($row['fecha_ingreso'] ?? ''),
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
            'created_by' => isset($row['created_by']) ? (int) $row['created_by'] : null,
            'updated_by' => isset($row['updated_by']) ? (int) $row['updated_by'] : null,
        ];
    }
    $stmtList->close();

    $paresIdent = [];
    foreach ($rows as $rowIdent) {
        $paresIdent[(int) $rowIdent['id']] = (int) $rowIdent['external_patient_id'];
    }
    $identidades = OcupacionalTrabajadorIdentidad::mapa($mysqliOcup, $mysqli, $paresIdent);

    foreach ($rows as &$row) {
        $identidad = $identidades[(int) $row['id']] ?? OcupacionalTrabajadorIdentidad::vacia();
        $row['nombres'] = $identidad['nombres'];
        $row['apellidos'] = $identidad['apellidos'];
        $row['nombre_completo'] = OcupacionalTrabajadorIdentidad::nombreCompleto($identidad);
        $row['sexo'] = $identidad['sexo'];
        $row['fecha_nacimiento'] = $identidad['fecha_nacimiento'];
        $row['historia_clinica'] = $identidad['historia_clinica'];
    }
    unset($row);

    reply(200, [
        'success' => true,
        'data' => $rows,
        'meta' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $total > 0 ? (int) ceil($total / $perPage) : 0,
            'sort_by' => $sortByRaw,
            'sort_dir' => strtolower($sortDir),
        ],
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    reply(405, ['success' => false, 'error' => 'Metodo no permitido']);
}

requireOcupPermiso('registrar_trabajadores_ocupacional');

$raw = file_get_contents('php://input');
$payload = json_decode($raw, true);
if (!is_array($payload)) {
    $payload = $_POST;
}

$empresaId = (int) ($payload['empresa_id'] ?? 0);
$externalPatientId = (int) ($payload['external_patient_id'] ?? 0);
$documentoTipo = strtoupper(trim((string) ($payload['documento_tipo'] ?? 'DNI')));
$documentoNumero = strtoupper(trim((string) ($payload['documento_numero'] ?? '')));
$puestoTrabajo = trim((string) ($payload['puesto_trabajo'] ?? ''));
$areaRiesgo = trim((string) ($payload['area_riesgo'] ?? ''));
$tipoContrato = trim((string) ($payload['tipo_contrato'] ?? ''));
$fechaIngreso = trim((string) ($payload['fecha_ingreso'] ?? ''));
$estadoLaboral = trim((string) ($payload['estado_laboral'] ?? 'activo'));

if ($empresaId <= 0) {
    reply(422, ['success' => false, 'error' => 'empresa_id es obligatorio']);
}

$aislados = OcupacionalTrabajadorIdentidad::aislados($mysqliOcup);

if (!$aislados && $externalPatientId <= 0) {
    reply(422, ['success' => false, 'error' => 'external_patient_id es obligatorio']);
}

if (!preg_match('/^[A-Z0-9]{6,15}$/', $documentoNumero)) {
    reply(422, ['success' => false, 'error' => 'documento_numero invalido. Debe ser alfanumerico de 6 a 15 caracteres']);
}

if ($puestoTrabajo === '') {
    reply(422, ['success' => false, 'error' => 'puesto_trabajo es obligatorio']);
}

if ($fechaIngreso === '') {
    reply(422, ['success' => false, 'error' => 'fecha_ingreso es obligatoria']);
}

$fechaObj = DateTime::createFromFormat('Y-m-d', $fechaIngreso);
if (!$fechaObj || $fechaObj->format('Y-m-d') !== $fechaIngreso) {
    reply(422, ['success' => false, 'error' => 'fecha_ingreso debe tener formato YYYY-MM-DD']);
}

$hoy = new DateTime('now', new DateTimeZone('America/Lima'));
if ($fechaObj > $hoy) {
    reply(422, ['success' => false, 'error' => 'fecha_ingreso no puede ser futura']);
}

if ($estadoLaboral !== 'activo' && $estadoLaboral !== 'retirado') {
    reply(422, ['success' => false, 'error' => 'estado_laboral invalido']);
}

$empresaStmt = $mysqliOcup->prepare('SELECT id FROM empresas_ocupacionales WHERE id = ? AND estado = "activo" LIMIT 1');
$empresaStmt->bind_param('i', $empresaId);
$empresaStmt->execute();
$empresaRes = $empresaStmt->get_result();
$empresa = $empresaRes ? $empresaRes->fetch_assoc() : null;
$empresaStmt->close();

if (!$empresa) {
    reply(422, ['success' => false, 'error' => 'La empresa no existe o esta inactiva']);
}

if ($aislados) {
    // Trabajador aislado: la identidad se guarda en pacientes_ocupacionales y NO se crea ni se usa un paciente de la clínica.
    $nombres = trim((string) ($payload['nombres'] ?? ''));
    $apellidos = trim((string) ($payload['apellidos'] ?? ''));
    $sexo = strtoupper(trim((string) ($payload['sexo'] ?? '')));
    $fechaNacimiento = trim((string) ($payload['fecha_nacimiento'] ?? ''));
    if ($nombres === '' || $apellidos === '') {
        reply(422, ['success' => false, 'error' => 'nombres y apellidos son obligatorios']);
    }
    if (!in_array($sexo, ['M', 'F'], true)) {
        reply(422, ['success' => false, 'error' => 'sexo debe ser M o F']);
    }
    $nac = DateTime::createFromFormat('Y-m-d', $fechaNacimiento);
    if (!$nac || $nac->format('Y-m-d') !== $fechaNacimiento || $nac > $hoy) {
        reply(422, ['success' => false, 'error' => 'fecha_nacimiento debe tener formato YYYY-MM-DD y no ser futura']);
    }
    $usuarioIdAis = isset($_SESSION['usuario']['id']) ? (int) $_SESSION['usuario']['id'] : null;

    $stmtEx = $mysqliOcup->prepare('SELECT id, estado_laboral FROM pacientes_ocupacionales WHERE empresa_id = ? AND documento_tipo = ? AND documento_numero = ? ORDER BY id DESC LIMIT 1');
    $stmtEx->bind_param('iss', $empresaId, $documentoTipo, $documentoNumero);
    $stmtEx->execute();
    $existe = $stmtEx->get_result()->fetch_assoc();
    $stmtEx->close();
    if ($existe && (string) $existe['estado_laboral'] === 'activo') {
        reply(409, ['success' => false, 'error' => 'El trabajador ya está registrado como activo en esta empresa', 'data' => ['id' => (int) $existe['id']]]);
    }
    if ($existe) {
        $idEx = (int) $existe['id'];
        $up = $mysqliOcup->prepare('UPDATE pacientes_ocupacionales SET nombres = ?, apellidos = ?, sexo = ?, fecha_nacimiento = ?, puesto_trabajo = ?, area_riesgo = ?, tipo_contrato = ?,
                                    estado_laboral = "activo", fecha_ingreso = ?, anulacion_motivo = NULL, anulado_at = NULL, anulado_by = NULL, updated_by = ?, updated_at = NOW() WHERE id = ? LIMIT 1');
        $up->bind_param('ssssssssii', $nombres, $apellidos, $sexo, $fechaNacimiento, $puestoTrabajo, $areaRiesgo, $tipoContrato, $fechaIngreso, $usuarioIdAis, $idEx);
        $up->execute();
        $up->close();
        reply(200, ['success' => true, 'message' => 'Trabajador reactivado correctamente', 'data' => ['id' => $idEx, 'empresa_id' => $empresaId, 'documento_numero' => $documentoNumero, 'reactivado' => true]]);
    }

    $ins = $mysqliOcup->prepare('INSERT INTO pacientes_ocupacionales (empresa_id, external_patient_id, nombres, apellidos, sexo, fecha_nacimiento, documento_tipo, documento_numero, puesto_trabajo, area_riesgo, tipo_contrato, estado_laboral, fecha_ingreso, created_by, updated_by)
                                 VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, "activo", ?, ?, ?)');
    if (!$ins) {
        reply(500, ['success' => false, 'error' => 'No se pudo preparar la insercion']);
    }
    $ins->bind_param('issssssssssii', $empresaId, $nombres, $apellidos, $sexo, $fechaNacimiento, $documentoTipo, $documentoNumero, $puestoTrabajo, $areaRiesgo, $tipoContrato, $fechaIngreso, $usuarioIdAis, $usuarioIdAis);
    try {
        $ins->execute();
    } catch (mysqli_sql_exception $e) {
        $ins->close();
        reply(500, ['success' => false, 'error' => 'No se pudo registrar el trabajador']);
    }
    $nuevoId = (int) $ins->insert_id;
    $ins->close();
    $hc = OcupacionalTrabajadorIdentidad::codigoHistoria($nuevoId);
    $upHc = $mysqliOcup->prepare('UPDATE pacientes_ocupacionales SET historia_clinica = ? WHERE id = ? LIMIT 1');
    $upHc->bind_param('si', $hc, $nuevoId);
    $upHc->execute();
    $upHc->close();
    reply(201, ['success' => true, 'data' => ['id' => $nuevoId, 'empresa_id' => $empresaId, 'documento_numero' => $documentoNumero, 'puesto_trabajo' => $puestoTrabajo, 'estado_laboral' => 'activo', 'fecha_ingreso' => $fechaIngreso, 'historia_clinica' => $hc]]);
}

$pacStmt = $mysqli->prepare('SELECT id, dni FROM pacientes WHERE id = ? LIMIT 1');
$pacStmt->bind_param('i', $externalPatientId);
$pacStmt->execute();
$pacRes = $pacStmt->get_result();
$pacienteCore = $pacRes ? $pacRes->fetch_assoc() : null;
$pacStmt->close();

if (!$pacienteCore) {
    reply(422, ['success' => false, 'error' => 'El external_patient_id no existe en el sistema clinico']);
}

$coreDoc = strtoupper(trim((string) ($pacienteCore['dni'] ?? '')));
if ($coreDoc !== '' && $coreDoc !== $documentoNumero) {
    reply(422, ['success' => false, 'error' => 'El documento no coincide con el paciente del sistema clinico']);
}

$usuarioId = isset($_SESSION['usuario']['id']) ? (int) $_SESSION['usuario']['id'] : null;

$existingStmt = $mysqliOcup->prepare('SELECT id, documento_numero, puesto_trabajo, area_riesgo, estado_laboral, fecha_ingreso
                                      FROM pacientes_ocupacionales
                                      WHERE empresa_id = ? AND external_patient_id = ? LIMIT 1');
if (!$existingStmt) {
    reply(500, ['success' => false, 'error' => 'No se pudo validar si el trabajador ya existe']);
}
$existingStmt->bind_param('ii', $empresaId, $externalPatientId);
$existingStmt->execute();
$existing = $existingStmt->get_result()->fetch_assoc();
$existingStmt->close();

if ($existing && (string) $existing['estado_laboral'] === 'activo') {
    reply(409, [
        'success' => false,
        'error' => 'El paciente ya está registrado como trabajador activo en esta empresa',
        'data' => [
            'id' => (int) $existing['id'],
            'documento_numero' => (string) ($existing['documento_numero'] ?? ''),
            'puesto_trabajo' => (string) ($existing['puesto_trabajo'] ?? ''),
            'area_riesgo' => (string) ($existing['area_riesgo'] ?? ''),
            'estado_laboral' => 'activo',
            'fecha_ingreso' => (string) ($existing['fecha_ingreso'] ?? ''),
        ],
    ]);
}

if ($existing) {
    $existingId = (int) $existing['id'];
    $reactivate = $mysqliOcup->prepare('UPDATE pacientes_ocupacionales
                                       SET documento_tipo = ?, documento_numero = ?, puesto_trabajo = ?, area_riesgo = ?,
                                           tipo_contrato = ?, estado_laboral = "activo", fecha_ingreso = ?,
                                           anulacion_motivo = NULL, anulado_at = NULL, anulado_by = NULL,
                                           updated_by = ?, updated_at = NOW()
                                       WHERE id = ? LIMIT 1');
    if (!$reactivate) {
        reply(500, ['success' => false, 'error' => 'No se pudo preparar la reactivación del trabajador']);
    }
    $reactivate->bind_param(
        'ssssssii',
        $documentoTipo,
        $documentoNumero,
        $puestoTrabajo,
        $areaRiesgo,
        $tipoContrato,
        $fechaIngreso,
        $usuarioId,
        $existingId
    );
    try {
        $reactivate->execute();
    } catch (mysqli_sql_exception $e) {
        $reactivate->close();
        reply(500, ['success' => false, 'error' => 'No se pudo reactivar el trabajador']);
    }
    $reactivate->close();

    reply(200, [
        'success' => true,
        'message' => 'Trabajador reactivado correctamente',
        'data' => [
            'id' => $existingId,
            'empresa_id' => $empresaId,
            'external_patient_id' => $externalPatientId,
            'documento_numero' => $documentoNumero,
            'puesto_trabajo' => $puestoTrabajo,
            'area_riesgo' => $areaRiesgo,
            'estado_laboral' => 'activo',
            'fecha_ingreso' => $fechaIngreso,
            'reactivado' => true,
        ],
    ]);
}

$insert = $mysqliOcup->prepare('INSERT INTO pacientes_ocupacionales (empresa_id, external_patient_id, documento_tipo, documento_numero, puesto_trabajo, area_riesgo, tipo_contrato, estado_laboral, fecha_ingreso, created_by, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
if (!$insert) {
    reply(500, ['success' => false, 'error' => 'No se pudo preparar la insercion']);
}

$insert->bind_param(
    'iisssssssii',
    $empresaId,
    $externalPatientId,
    $documentoTipo,
    $documentoNumero,
    $puestoTrabajo,
    $areaRiesgo,
    $tipoContrato,
    $estadoLaboral,
    $fechaIngreso,
    $usuarioId,
    $usuarioId
);

$inserted = false;
try {
    $inserted = $insert->execute();
} catch (mysqli_sql_exception $e) {
    $errno = (int) $e->getCode();
    $insert->close();
    if ($errno === 1062) {
        reply(409, ['success' => false, 'error' => 'El trabajador ya esta registrado en esta empresa']);
    }
    reply(500, ['success' => false, 'error' => 'No se pudo registrar el trabajador']);
}

if (!$inserted) {
    $errno = (int) $insert->errno;
    $insert->close();
    if ($errno === 1062) {
        reply(409, ['success' => false, 'error' => 'El trabajador ya esta registrado en esta empresa']);
    }
    reply(500, ['success' => false, 'error' => 'No se pudo registrar el trabajador']);
}

$id = (int) $insert->insert_id;
$insert->close();

reply(201, [
    'success' => true,
    'data' => [
        'id' => $id,
        'empresa_id' => $empresaId,
        'external_patient_id' => $externalPatientId,
        'documento_numero' => $documentoNumero,
        'puesto_trabajo' => $puestoTrabajo,
        'estado_laboral' => $estadoLaboral,
        'fecha_ingreso' => $fechaIngreso
    ]
]);
