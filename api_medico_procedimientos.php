<?php
require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/CorrelativoOperativoModule.php';
require_once __DIR__ . '/modules/PermisoOperaciones.php';

function mp_table_exists(mysqli $conn, string $table): bool
{
    static $cache = [];
    if (array_key_exists($table, $cache)) {
        return $cache[$table];
    }

    $stmt = $conn->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
    if (!$stmt) {
        $cache[$table] = false;
        return false;
    }
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $res = $stmt->get_result();
    $exists = $res && $res->num_rows > 0;
    $stmt->close();

    $cache[$table] = $exists;
    return $exists;
}

function mp_column_exists(mysqli $conn, string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    $stmt = $conn->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
    if (!$stmt) {
        $cache[$key] = false;
        return false;
    }
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $res = $stmt->get_result();
    $exists = $res && $res->num_rows > 0;
    $stmt->close();

    $cache[$key] = $exists;
    return $exists;
}

function mp_ensure_schema(mysqli $conn): void
{
    if (!mp_table_exists($conn, 'procedimientos_atenciones')) {
        $conn->query("CREATE TABLE procedimientos_atenciones (
            id INT NOT NULL AUTO_INCREMENT,
            cotizacion_detalle_id INT NOT NULL,
            estado VARCHAR(20) NOT NULL DEFAULT 'pendiente',
            atendido_en DATETIME NULL,
            atendido_por INT NULL,
            observacion VARCHAR(500) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_pa_detalle (cotizacion_detalle_id),
            KEY idx_pa_estado (estado),
            KEY idx_pa_atendido_en (atendido_en)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    }
}

function mp_bool_param($raw, bool $default = false): bool
{
    if ($raw === null) return $default;
    $v = strtolower(trim((string)$raw));
    return in_array($v, ['1', 'true', 'yes', 'si', 'sí'], true);
}

function mp_normalize_estado_atencion(string $raw): string
{
    $v = strtolower(trim($raw));
    if (in_array($v, ['atendido', 'atendida', 'completado', 'completada'], true)) return 'atendido';
    if (in_array($v, ['en_proceso', 'proceso', 'iniciado'], true)) return 'en_proceso';
    if (in_array($v, ['no_realizado', 'no realizado', 'omitido'], true)) return 'no_realizado';
    return 'pendiente';
}

function mp_estado_cotizacion_es_pagado(string $estado): bool
{
    $st = strtolower(trim($estado));
    return in_array($st, ['pagado', 'pagada', 'completado', 'completada', 'control', 'contrato'], true);
}

function mp_resolver_cadena_cotizacion_ids(mysqli $conn, int $cotizacionId): array
{
    $cotizacionId = (int)$cotizacionId;
    if ($cotizacionId <= 0) {
        return [];
    }
    if (!mp_column_exists($conn, 'cotizaciones', 'cotizacion_padre_id')) {
        return [$cotizacionId];
    }

    $rootId = $cotizacionId;
    $vistos = [];
    while ($rootId > 0) {
        if (isset($vistos[$rootId])) break;
        $vistos[$rootId] = true;
        $stmtRoot = $conn->prepare('SELECT cotizacion_padre_id FROM cotizaciones WHERE id = ? LIMIT 1');
        if (!$stmtRoot) break;
        $stmtRoot->bind_param('i', $rootId);
        $stmtRoot->execute();
        $rowRoot = $stmtRoot->get_result()->fetch_assoc();
        $stmtRoot->close();
        $parentId = (int)($rowRoot['cotizacion_padre_id'] ?? 0);
        if ($parentId <= 0 || $parentId === $rootId) break;
        $rootId = $parentId;
    }

    $ids = [$rootId => true];
    $queue = [$rootId];
    while (!empty($queue)) {
        $current = (int)array_shift($queue);
        $stmtChildren = $conn->prepare('SELECT id FROM cotizaciones WHERE cotizacion_padre_id = ?');
        if (!$stmtChildren) continue;
        $stmtChildren->bind_param('i', $current);
        $stmtChildren->execute();
        $children = $stmtChildren->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmtChildren->close();
        foreach ($children as $child) {
            $childId = (int)($child['id'] ?? 0);
            if ($childId <= 0 || isset($ids[$childId])) continue;
            $ids[$childId] = true;
            $queue[] = $childId;
        }
    }

    $out = array_values(array_map('intval', array_keys($ids)));
    sort($out);
    return $out;
}

function mp_resolver_cotizacion_pago_comercial(mysqli $conn, int $cotizacionId): ?array
{
    static $cache = [];
    $cotizacionId = (int)$cotizacionId;
    if ($cotizacionId <= 0) return null;
    if (array_key_exists($cotizacionId, $cache)) {
        return $cache[$cotizacionId];
    }

    $ids = mp_resolver_cadena_cotizacion_ids($conn, $cotizacionId);
    if (empty($ids)) {
        $ids = [$cotizacionId];
    }

    $ph = implode(',', array_fill(0, count($ids), '?'));
    $sql = "SELECT id, estado, total, saldo_pendiente FROM cotizaciones WHERE id IN ({$ph})";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        $cache[$cotizacionId] = null;
        return null;
    }
    $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (empty($rows)) {
        $cache[$cotizacionId] = null;
        return null;
    }

    $byId = [];
    $paidIds = [];
    foreach ($rows as $row) {
        $rid = (int)($row['id'] ?? 0);
        if ($rid <= 0) continue;
        $byId[$rid] = $row;
        if (mp_estado_cotizacion_es_pagado((string)($row['estado'] ?? ''))) {
            $paidIds[] = $rid;
        }
    }
    if (empty($byId)) {
        $cache[$cotizacionId] = null;
        return null;
    }

    $selectedId = 0;
    if (!empty($paidIds)) {
        sort($paidIds, SORT_NUMERIC);
        $selectedId = (int)$paidIds[0];
    } elseif (isset($byId[$cotizacionId])) {
        $selectedId = $cotizacionId;
    } else {
        $keys = array_keys($byId);
        sort($keys, SORT_NUMERIC);
        $selectedId = (int)$keys[0];
    }

    $selected = $byId[$selectedId] ?? null;
    if (!is_array($selected)) {
        $cache[$cotizacionId] = null;
        return null;
    }

    $resolved = [
        'id' => (int)($selected['id'] ?? 0),
        'estado' => (string)($selected['estado'] ?? ''),
        'total' => round((float)($selected['total'] ?? 0), 2),
        'saldo_pendiente' => round((float)($selected['saldo_pendiente'] ?? 0), 2),
    ];
    $cache[$cotizacionId] = $resolved;
    return $resolved;
}

function mp_cumple_filtro_pago_panel(mysqli $conn, array $item, string $filtroPago): bool
{
    $filtro = strtolower(trim($filtroPago));
    if ($filtro === '' || $filtro === 'todas') {
        return true;
    }

    $cotizId = (int)($item['cotizacion_id'] ?? 0);
    if ($cotizId <= 0) {
        return true;
    }

    $pago = mp_resolver_cotizacion_pago_comercial($conn, $cotizId);
    $estado = strtolower(trim((string)($pago['estado'] ?? ($item['cotizacion_estado'] ?? ''))));
    $esPagada = mp_estado_cotizacion_es_pagado($estado);

    if (in_array($filtro, ['solo_pagadas', 'pagadas'], true)) {
        return $esPagada;
    }
    if (in_array($filtro, ['solo_no_pagadas', 'no_pagadas'], true)) {
        return !$esPagada;
    }

    return true;
}

function mp_attach_cola_medico(mysqli $conn, array &$items): void
{
    if (empty($items)) return;
    if (!mp_table_exists($conn, 'recordatorios_cola_medico')) return;

    $consultaIds = [];
    $cotizacionIds = [];
    foreach ($items as $it) {
        $cid = (int)($it['consulta_id'] ?? 0);
        $cot = (int)($it['cotizacion_id'] ?? 0);
        if ($cid > 0) $consultaIds[$cid] = $cid;
        if ($cot > 0) $cotizacionIds[$cot] = $cot;
    }

    $consultaIds = array_values($consultaIds);
    $cotizacionIds = array_values($cotizacionIds);
    if (empty($consultaIds) && empty($cotizacionIds)) return;

    $where = [];
    $types = '';
    $params = [];
    if (!empty($consultaIds)) {
        $where[] = 'consulta_id IN (' . implode(',', array_fill(0, count($consultaIds), '?')) . ')';
        $types .= str_repeat('i', count($consultaIds));
        foreach ($consultaIds as $id) $params[] = $id;
    }
    if (!empty($cotizacionIds)) {
        $where[] = 'cotizacion_id IN (' . implode(',', array_fill(0, count($cotizacionIds), '?')) . ')';
        $types .= str_repeat('i', count($cotizacionIds));
        foreach ($cotizacionIds as $id) $params[] = $id;
    }

    $sql = 'SELECT consulta_id, cotizacion_id, estado_cola, correlativo_cola, es_siguiente, prioridad_cola, prioridad_detalle'
        . ' FROM recordatorios_cola_medico WHERE ' . implode(' OR ', $where);
    $stmt = $conn->prepare($sql);
    if (!$stmt) return;
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();

    $byConsulta = [];
    $byCotizacion = [];
    while ($row = $res->fetch_assoc()) {
        $normalized = [
            'cola_estado' => (string)($row['estado_cola'] ?? 'pendiente'),
            'cola_correlativo' => (int)($row['correlativo_cola'] ?? 0),
            'cola_es_siguiente' => (int)($row['es_siguiente'] ?? 0),
            'cola_prioridad' => (string)($row['prioridad_cola'] ?? 'normal'),
            'cola_prioridad_detalle' => (string)($row['prioridad_detalle'] ?? ''),
        ];

        $cid = (int)($row['consulta_id'] ?? 0);
        $cot = (int)($row['cotizacion_id'] ?? 0);
        if ($cid > 0) $byConsulta[$cid] = $normalized;
        if ($cot > 0) $byCotizacion[$cot] = $normalized;
    }
    $stmt->close();

    foreach ($items as &$it) {
        $cid = (int)($it['consulta_id'] ?? 0);
        $cot = (int)($it['cotizacion_id'] ?? 0);
        $cola = null;
        if ($cid > 0 && isset($byConsulta[$cid])) {
            $cola = $byConsulta[$cid];
        } elseif ($cot > 0 && isset($byCotizacion[$cot])) {
            $cola = $byCotizacion[$cot];
        }

        $it['cola_estado'] = (string)($cola['cola_estado'] ?? 'pendiente');
        $it['cola_correlativo'] = (int)($cola['cola_correlativo'] ?? 0);
        $it['cola_es_siguiente'] = (int)($cola['cola_es_siguiente'] ?? 0);
        $it['cola_prioridad'] = (string)($cola['cola_prioridad'] ?? 'normal');
        $it['cola_prioridad_detalle'] = (string)($cola['cola_prioridad_detalle'] ?? '');
    }
    unset($it);
}

function mp_sync_agenda_estado_desde_atencion(mysqli $conn, int $detalleId, string $estadoAtencion, int $usuarioId): void
{
    if ($detalleId <= 0) return;
    if (!mp_table_exists($conn, 'agenda_servicios_cotizacion')) return;
    if (!mp_column_exists($conn, 'agenda_servicios_cotizacion', 'estado_evento')) return;

    $hasAgendaDetalleId = mp_column_exists($conn, 'agenda_servicios_cotizacion', 'cotizacion_detalle_id');
    $hasAgendaCotizacion = mp_column_exists($conn, 'agenda_servicios_cotizacion', 'cotizacion_id');
    $hasAgendaServicioId = mp_column_exists($conn, 'agenda_servicios_cotizacion', 'servicio_id');
    $hasAgendaServicioTipo = mp_column_exists($conn, 'agenda_servicios_cotizacion', 'servicio_tipo');
    $hasAgendaUpdatedBy = mp_column_exists($conn, 'agenda_servicios_cotizacion', 'updated_by');

    $stmtDet = $conn->prepare('SELECT cotizacion_id, servicio_id FROM cotizaciones_detalle WHERE id = ? LIMIT 1');
    if (!$stmtDet) return;
    $stmtDet->bind_param('i', $detalleId);
    $stmtDet->execute();
    $det = $stmtDet->get_result()->fetch_assoc();
    $stmtDet->close();
    if (!$det) return;

    $cotizacionId = (int)($det['cotizacion_id'] ?? 0);
    $servicioId = (int)($det['servicio_id'] ?? 0);
    if ($cotizacionId <= 0) return;

    $nuevoEstadoAgenda = $estadoAtencion === 'atendido' ? 'atendido' : 'confirmado';

    $sets = ['estado_evento = ?'];
    $types = 's';
    $params = [$nuevoEstadoAgenda];
    if ($hasAgendaUpdatedBy && $usuarioId > 0) {
        $sets[] = 'updated_by = ?';
        $types .= 'i';
        $params[] = $usuarioId;
    }

    $where = [];
    if ($hasAgendaDetalleId) {
        $where[] = '(cotizacion_detalle_id = ?)';
        $types .= 'i';
        $params[] = $detalleId;
    }

    if ($hasAgendaCotizacion) {
        $fallback = '(cotizacion_id = ?';
        $types .= 'i';
        $params[] = $cotizacionId;
        if ($hasAgendaServicioId && $servicioId > 0) {
            $fallback .= ' AND servicio_id = ?';
            $types .= 'i';
            $params[] = $servicioId;
        }
        if ($hasAgendaServicioTipo) {
            $fallback .= ' AND LOWER(TRIM(COALESCE(servicio_tipo, ""))) IN ("procedimiento", "procedimientos", "operacion", "operaciones")';
        }
        $fallback .= ')';
        $where[] = $fallback;
    }

    if (empty($where)) return;

    $sql = 'UPDATE agenda_servicios_cotizacion SET ' . implode(', ', $sets)
        . ' WHERE (' . implode(' OR ', $where) . ')'
        . ' AND LOWER(TRIM(COALESCE(estado_evento, ""))) IN ("pendiente", "confirmado", "atendido")';

    $stmtUp = $conn->prepare($sql);
    if (!$stmtUp) return;
    $stmtUp->bind_param($types, ...$params);
    $stmtUp->execute();
    $stmtUp->close();
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'PUT'], true)) {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Metodo no permitido']);
    exit;
}

$sessionUsuario = $_SESSION['usuario'] ?? null;
$rolSesion = strtolower(trim((string)($sessionUsuario['rol'] ?? '')));
$medicoSesionId = (int)($_SESSION['medico_id'] ?? ($sessionUsuario['medico_id'] ?? ($sessionUsuario['id'] ?? 0)));
$esSesionMedico = ($medicoSesionId > 0) && (
    $rolSesion === 'medico'
    || isset($_SESSION['medico_id'])
);

if (!isset($_SESSION['usuario']) && !isset($_SESSION['medico_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'No autenticado']);
    exit;
}

// Bandeja de operaciones de todos los médicos (solo lectura): administrador, o recepcionista con el privilegio 'ver_operaciones'.
$verTodasOperaciones = false;
if (!$esSesionMedico && $method === 'GET' && strtolower(trim((string)($_GET['tipo_servicio'] ?? ''))) === 'operacion') {
    PermisoAnulacion::refrescarSesion($conn);
    $verTodasOperaciones = PermisoOperaciones::permitido();
}

if (!$esSesionMedico && !$verTodasOperaciones) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'No autorizado']);
    exit;
}

mp_ensure_schema($conn);

if ($method === 'PUT') {
    $raw = json_decode(file_get_contents('php://input'), true);
    $detalleId = (int)($raw['detalle_id'] ?? 0);
    $estadoAtencion = mp_normalize_estado_atencion((string)($raw['estado_atencion'] ?? ''));
    $observacion = trim((string)($raw['observacion'] ?? ''));
    if ($detalleId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'detalle_id requerido']);
        exit;
    }

    $hasCdEstadoItem = mp_column_exists($conn, 'cotizaciones_detalle', 'estado_item');
    $hasCdMedicoId = mp_column_exists($conn, 'cotizaciones_detalle', 'medico_id');
    $hasCdConsultaId = mp_column_exists($conn, 'cotizaciones_detalle', 'consulta_id');

    $medicoSinConsultaAccesoExpr = $hasCdMedicoId
        ? 'COALESCE(cd.medico_id, 0)'
        : '0';
    $medicoResponsableAccesoExpr = $hasCdConsultaId
        ? ('CASE WHEN COALESCE(cd.consulta_id, 0) > 0 THEN COALESCE(c.medico_id, 0) ELSE ' . $medicoSinConsultaAccesoExpr . ' END')
        : $medicoSinConsultaAccesoExpr;

    $sqlAcceso = 'SELECT cd.id'
        . ' FROM cotizaciones_detalle cd'
        . ' INNER JOIN cotizaciones ct ON ct.id = cd.cotizacion_id'
        . ' LEFT JOIN consultas c ON c.id = ' . ($hasCdConsultaId ? 'cd.consulta_id' : 'NULL')
        . ' WHERE cd.id = ?'
        . '   AND LOWER(TRIM(COALESCE(cd.servicio_tipo, ""))) IN ("procedimiento", "procedimientos", "operacion", "operaciones")'
        . '   AND LOWER(TRIM(COALESCE(ct.estado, ""))) NOT IN ("anulado", "anulada")';
    if ($hasCdEstadoItem) {
        $sqlAcceso .= ' AND LOWER(TRIM(COALESCE(cd.estado_item, "activo"))) <> "eliminado"';
    }
    $sqlAcceso .= ' AND ' . $medicoResponsableAccesoExpr . ' = ?';
    $sqlAcceso .= ' LIMIT 1';

    $stmtAcceso = $conn->prepare($sqlAcceso);
    if (!$stmtAcceso) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'No se pudo validar acceso']);
        exit;
    }
    $stmtAcceso->bind_param('ii', $detalleId, $medicoSesionId);
    $stmtAcceso->execute();
    $okRow = $stmtAcceso->get_result()->fetch_assoc();
    $stmtAcceso->close();

    if (!$okRow) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'No autorizado para actualizar este procedimiento']);
        exit;
    }

    if ($observacion === '') {
        $observacion = null;
    } else {
        $observacion = function_exists('mb_substr') ? mb_substr($observacion, 0, 500) : substr($observacion, 0, 500);
    }
    $atendidoEn = $estadoAtencion === 'atendido' ? date('Y-m-d H:i:s') : null;
    $atendidoPor = $estadoAtencion === 'atendido' ? $medicoSesionId : null;

    $sqlUp = 'INSERT INTO procedimientos_atenciones (cotizacion_detalle_id, estado, atendido_en, atendido_por, observacion, updated_at)'
        . ' VALUES (?, ?, ?, ?, ?, NOW())'
        . ' ON DUPLICATE KEY UPDATE'
        . ' estado = VALUES(estado),'
        . ' atendido_en = VALUES(atendido_en),'
        . ' atendido_por = VALUES(atendido_por),'
        . ' observacion = VALUES(observacion),'
        . ' updated_at = NOW()';

    $stmtUp = $conn->prepare($sqlUp);
    if (!$stmtUp) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'No se pudo actualizar estado']);
        exit;
    }
    $stmtUp->bind_param('issis', $detalleId, $estadoAtencion, $atendidoEn, $atendidoPor, $observacion);
    $stmtUp->execute();
    $stmtUp->close();

    mp_sync_agenda_estado_desde_atencion($conn, $detalleId, $estadoAtencion, $medicoSesionId);

    echo json_encode([
        'success' => true,
        'detalle_id' => $detalleId,
        'estado_atencion' => $estadoAtencion,
        'atendido_en' => $atendidoEn,
    ]);
    exit;
}

$page = max(1, (int)($_GET['page'] ?? 1));
$limit = max(1, min(100, (int)($_GET['limit'] ?? 20)));
$offset = ($page - 1) * $limit;
$search = trim((string)($_GET['search'] ?? ''));
$filtroPagoPanel = strtolower(trim((string)($_GET['filtro_pago_panel'] ?? '')));
$filtroPagoLegacy = strtolower(trim((string)($_GET['filtro_pago'] ?? '')));
$filtroPago = $filtroPagoPanel !== '' ? $filtroPagoPanel : ($filtroPagoLegacy !== '' ? $filtroPagoLegacy : 'solo_pagadas');
$estadoPanel = strtolower(trim((string)($_GET['estado_panel'] ?? 'activas')));
$semaforoPanel = strtolower(trim((string)($_GET['semaforo_panel'] ?? 'todas')));
$vista = strtolower(trim((string)($_GET['vista'] ?? '')));
$soloHoy = mp_bool_param($_GET['solo_hoy'] ?? null, false);
if ($vista === '') {
    $vista = $soloHoy ? 'hoy' : 'pendientes';
}
$fechaRef = trim((string)($_GET['fecha_ref'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaRef)) {
    $fechaRef = date('Y-m-d');
}
$fechaDesde = trim((string)($_GET['fecha_desde'] ?? ''));
$fechaHasta = trim((string)($_GET['fecha_hasta'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaDesde)) {
    $fechaDesde = '';
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaHasta)) {
    $fechaHasta = '';
}

$hasCdEstadoItem = mp_column_exists($conn, 'cotizaciones_detalle', 'estado_item');
$hasCdMedicoId = mp_column_exists($conn, 'cotizaciones_detalle', 'medico_id');
$hasCdConsultaId = mp_column_exists($conn, 'cotizaciones_detalle', 'consulta_id');
$canJoinAgendaProgramada = mp_table_exists($conn, 'agenda_servicios_cotizacion')
    && mp_column_exists($conn, 'agenda_servicios_cotizacion', 'cotizacion_detalle_id')
    && mp_column_exists($conn, 'agenda_servicios_cotizacion', 'fecha_programada');
$agendaHasHoraProgramada = $canJoinAgendaProgramada
    && mp_column_exists($conn, 'agenda_servicios_cotizacion', 'hora_programada');
$canFilterByAgendaMedico = mp_table_exists($conn, 'agenda_servicios_cotizacion')
    && mp_column_exists($conn, 'agenda_servicios_cotizacion', 'cotizacion_detalle_id')
    && mp_column_exists($conn, 'agenda_servicios_cotizacion', 'medico_id');
$agendaHasEstadoEvento = $canFilterByAgendaMedico
    && mp_column_exists($conn, 'agenda_servicios_cotizacion', 'estado_evento');

$joinAgendaProgramada = '';
$fechaConsultaExpr = 'NULLIF(LEFT(TRIM(CAST(c.fecha AS CHAR)), 10), "")';
$horaConsultaExpr = 'NULLIF(LEFT(TRIM(CAST(c.hora AS CHAR)), 5), "")';
$fechaCotExpr = 'NULLIF(LEFT(TRIM(CAST(ct.fecha AS CHAR)), 10), "")';
$horaCotExpr = 'NULLIF(SUBSTRING(TRIM(CAST(ct.fecha AS CHAR)), 12, 5), "")';

$fechaOperativaExpr = "COALESCE({$fechaConsultaExpr}, {$fechaCotExpr})";
$horaOperativaExpr = "COALESCE({$horaConsultaExpr}, {$horaCotExpr})";
if ($canJoinAgendaProgramada) {
    $selectHoraAgenda = $agendaHasHoraProgramada
        ? ', MIN(COALESCE(ag.hora_programada, "")) AS hora_programada_agenda'
        : ', "" AS hora_programada_agenda';
    $joinAgendaProgramada = ' LEFT JOIN ('
        . ' SELECT ag.cotizacion_detalle_id, MIN(ag.fecha_programada) AS fecha_programada_agenda' . $selectHoraAgenda
        . ' FROM agenda_servicios_cotizacion ag'
        . ' WHERE ag.cotizacion_detalle_id IS NOT NULL'
        . '   AND ag.cotizacion_detalle_id > 0'
        . ' GROUP BY ag.cotizacion_detalle_id'
        . ' ) agp ON agp.cotizacion_detalle_id = cd.id';

    $fechaAgendaExpr = 'NULLIF(LEFT(TRIM(CAST(agp.fecha_programada_agenda AS CHAR)), 10), "")';
    $horaAgendaExpr = $agendaHasHoraProgramada
        ? 'NULLIF(LEFT(TRIM(CAST(agp.hora_programada_agenda AS CHAR)), 5), "")'
        : '""';

    $fechaOperativaExpr = "COALESCE({$fechaAgendaExpr}, {$fechaConsultaExpr}, {$fechaCotExpr})";
    $horaOperativaExpr = $agendaHasHoraProgramada
        ? "COALESCE({$horaAgendaExpr}, {$horaConsultaExpr}, {$horaCotExpr})"
        : "COALESCE({$horaConsultaExpr}, {$horaCotExpr})";
}
    $fechaOperativaKeyExpr = "NULLIF(LEFT(COALESCE({$fechaOperativaExpr}, ''), 10), '')";

$medicoSinConsultaExpr = $hasCdMedicoId
    ? 'COALESCE(cd.medico_id, 0)'
    : '0';
$medicoResponsableExpr = $hasCdConsultaId
    ? ('CASE WHEN COALESCE(cd.consulta_id, 0) > 0 THEN COALESCE(c.medico_id, 0) ELSE ' . $medicoSinConsultaExpr . ' END')
    : $medicoSinConsultaExpr;

$where = [];
$params = [];
$types = '';

// tipo_servicio (opcional): 'operacion' o 'procedimiento' separa las bandejas; sin el parametro se listan ambos (comportamiento anterior).
$tipoServicio = strtolower(trim((string)($_GET['tipo_servicio'] ?? '')));
if ($tipoServicio === 'operacion') {
    $where[] = "LOWER(TRIM(COALESCE(cd.servicio_tipo, ''))) IN ('operacion', 'operaciones')";
} elseif ($tipoServicio === 'procedimiento') {
    $where[] = "LOWER(TRIM(COALESCE(cd.servicio_tipo, ''))) IN ('procedimiento', 'procedimientos')";
} else {
    $where[] = "LOWER(TRIM(COALESCE(cd.servicio_tipo, ''))) IN ('procedimiento', 'procedimientos', 'operacion', 'operaciones')";
}
$where[] = "LOWER(TRIM(COALESCE(ct.estado, ''))) NOT IN ('anulado', 'anulada')";
// paciente_id (opcional): solo las lineas de ese paciente (bloque de la historia clinica).
$pacienteFiltroId = (int)($_GET['paciente_id'] ?? 0);
if ($pacienteFiltroId > 0) {
    $where[] = 'COALESCE(c.paciente_id, ct.paciente_id) = ?';
    $params[] = $pacienteFiltroId;
    $types .= 'i';
}
if ($hasCdEstadoItem) {
    $where[] = "LOWER(TRIM(COALESCE(cd.estado_item, 'activo'))) <> 'eliminado'";
}
$where[] = "LOWER(TRIM(COALESCE(pa.estado, 'pendiente'))) <> 'cancelado'";

// Un médico siempre ve solo lo suyo. Administrador/recepción ven todas, o las de un médico si piden medico_id (p. ej. la HC de su consulta).
$medicoFiltroId = $verTodasOperaciones ? (int)($_GET['medico_id'] ?? 0) : $medicoSesionId;
if ($medicoFiltroId > 0) {
    $whereMedicoResponsable = $medicoResponsableExpr . ' = ?';
    $params[] = $medicoFiltroId;
    $types .= 'i';
    if ($canFilterByAgendaMedico) {
        $whereAgendaEstado = $agendaHasEstadoEvento
            ? " AND LOWER(TRIM(COALESCE(agm.estado_evento, 'pendiente'))) NOT IN ('cancelado', 'anulada', 'no_asistio')"
            : '';
        $whereMedicoResponsable .= " OR EXISTS (
            SELECT 1
            FROM agenda_servicios_cotizacion agm
            WHERE agm.cotizacion_detalle_id = cd.id
              AND agm.medico_id = ?{$whereAgendaEstado}
        )";
        $params[] = $medicoFiltroId;
        $types .= 'i';
    }
    $where[] = '(' . $whereMedicoResponsable . ')';
}

switch ($estadoPanel) {
    case 'pendientes':
        $where[] = "LOWER(TRIM(COALESCE(pa.estado, 'pendiente'))) IN ('pendiente', 'en_proceso')";
        break;
    case 'completadas':
        $where[] = "LOWER(TRIM(COALESCE(pa.estado, 'pendiente'))) = 'atendido'";
        break;
    case 'canceladas_excluidas':
        $where[] = "LOWER(TRIM(COALESCE(pa.estado, 'pendiente'))) = 'no_realizado'";
        break;
    case 'todas':
        break;
    case 'activas':
    default:
        $where[] = "LOWER(TRIM(COALESCE(pa.estado, 'pendiente'))) IN ('pendiente', 'en_proceso')";
        break;
}

if ($vista === 'hoy') {
    $where[] = "{$fechaOperativaKeyExpr} = ?";
    $params[] = $fechaRef;
    $types .= 's';
} elseif ($vista === 'atendidos') {
    $where[] = "LOWER(TRIM(COALESCE(pa.estado, 'pendiente'))) = 'atendido'";
} elseif ($vista === 'pendientes') {
    $where[] = "LOWER(TRIM(COALESCE(pa.estado, 'pendiente'))) IN ('pendiente', 'en_proceso')";
}

if ($fechaDesde !== '') {
    $where[] = "{$fechaOperativaKeyExpr} >= ?";
    $params[] = $fechaDesde;
    $types .= 's';
}
if ($fechaHasta !== '') {
    $where[] = "{$fechaOperativaKeyExpr} <= ?";
    $params[] = $fechaHasta;
    $types .= 's';
}

if ($semaforoPanel === 'proxima' && mp_table_exists($conn, 'recordatorios_cola_medico')) {
    $condConsultaSemaforo = $hasCdConsultaId
        ? '(COALESCE(cd.consulta_id, 0) > 0 AND rcm.consulta_id = cd.consulta_id)'
        : '0';
    $where[] = "EXISTS (
        SELECT 1
        FROM recordatorios_cola_medico rcm
        WHERE rcm.es_siguiente = 1
          AND (
              {$condConsultaSemaforo}
              OR (COALESCE(cd.cotizacion_id, 0) > 0 AND rcm.cotizacion_id = cd.cotizacion_id)
          )
    )";
}

if ($search !== '') {
    $like = '%' . $search . '%';
    $where[] = '(p.nombre LIKE ? OR p.apellido LIKE ? OR p.dni LIKE ? OR p.historia_clinica LIKE ? OR cd.descripcion LIKE ? OR CAST(ct.id AS CHAR) LIKE ?)';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $types .= 'ssssss';
}

$whereSql = empty($where) ? '' : (' WHERE ' . implode(' AND ', $where));

$joinConsultaListado = $hasCdConsultaId
    ? 'LEFT JOIN consultas c ON c.id = cd.consulta_id '
    : 'LEFT JOIN consultas c ON 1=0 ';

$fromSql = ' FROM cotizaciones_detalle cd '
    . 'INNER JOIN cotizaciones ct ON ct.id = cd.cotizacion_id '
    . 'LEFT JOIN procedimientos_atenciones pa ON pa.cotizacion_detalle_id = cd.id '
    . $joinConsultaListado
    . 'LEFT JOIN pacientes p ON p.id = COALESCE(c.paciente_id, ct.paciente_id)'
    . ' LEFT JOIN medicos mres ON mres.id = (' . $medicoResponsableExpr . ')'
    . $joinAgendaProgramada;

$selectSql = 'SELECT '
    . 'cd.id AS detalle_id, '
    . 'cd.cotizacion_id, '
    . 'cd.servicio_id, '
    . 'cd.descripcion AS procedimiento_nombre, '
    . 'LOWER(TRIM(COALESCE(cd.servicio_tipo, ""))) AS servicio_tipo, '
    . 'cd.cantidad, '
    . 'cd.precio_unitario, '
    . 'cd.subtotal, '
    . ($hasCdConsultaId ? 'cd.consulta_id' : 'NULL AS consulta_id') . ', '
    . $medicoResponsableExpr . ' AS medico_id, '
    . ($hasCdEstadoItem ? 'COALESCE(cd.estado_item, "activo") AS estado_item' : '"activo" AS estado_item') . ', '
    . 'COALESCE(pa.estado, "pendiente") AS estado_atencion, '
    . 'pa.atendido_en AS atendido_en, '
    . 'pa.atendido_por AS atendido_por, '
    . 'pa.observacion AS atencion_observacion, '
    . 'ct.estado AS cotizacion_estado, '
    . 'COALESCE(ct.saldo_pendiente, 0) AS saldo_pendiente, '
    . 'ct.fecha AS fecha_cotizacion, '
    . 'c.fecha AS fecha_consulta, '
    . 'c.hora AS hora_consulta, '
    . ($canJoinAgendaProgramada ? 'COALESCE(agp.fecha_programada_agenda, "") AS fecha_programada, ' : '"" AS fecha_programada, ')
    . ($agendaHasHoraProgramada ? 'COALESCE(agp.hora_programada_agenda, "") AS hora_programada, ' : '"" AS hora_programada, ')
    . 'COALESCE(c.estado, "") AS estado_consulta, '
    . 'COALESCE(mres.nombre, "") AS medico_nombre, COALESCE(mres.apellido, "") AS medico_apellido, '
    . 'p.id AS paciente_id, p.nombre AS paciente_nombre, p.apellido AS paciente_apellido, p.dni, p.historia_clinica '
    . $fromSql
    . $whereSql
    . " ORDER BY {$fechaOperativaKeyExpr} DESC, {$horaOperativaExpr} DESC, cd.id DESC ";

$stmt = $conn->prepare($selectSql);
if (!$stmt) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'No se pudo preparar listado']);
    exit;
}

$paramsQuery = $params;
$typesQuery = $types;
if ($typesQuery !== '') {
    $stmt->bind_param($typesQuery, ...$paramsQuery);
}
$stmt->execute();
$res = $stmt->get_result();

$itemsFiltrados = [];
while ($row = $res->fetch_assoc()) {
    $item = [
        'detalle_id' => (int)($row['detalle_id'] ?? 0),
        'correlativo_atencion' => 0,
        'cotizacion_id' => (int)($row['cotizacion_id'] ?? 0),
        'servicio_id' => (int)($row['servicio_id'] ?? 0),
        'procedimiento_nombre' => (string)($row['procedimiento_nombre'] ?? ''),
        'servicio_tipo' => (string)($row['servicio_tipo'] ?? ''),
        'cantidad' => (int)($row['cantidad'] ?? 0),
        'precio_unitario' => round((float)($row['precio_unitario'] ?? 0), 2),
        'subtotal' => round((float)($row['subtotal'] ?? 0), 2),
        'consulta_id' => (int)($row['consulta_id'] ?? 0),
        'medico_id' => (int)($row['medico_id'] ?? 0),
        'medico_nombre' => trim((string)($row['medico_nombre'] ?? '') . ' ' . (string)($row['medico_apellido'] ?? '')),
        'estado_item' => (string)($row['estado_item'] ?? 'activo'),
        'estado_atencion' => mp_normalize_estado_atencion((string)($row['estado_atencion'] ?? 'pendiente')),
        'atendido_en' => (string)($row['atendido_en'] ?? ''),
        'atendido_por' => (int)($row['atendido_por'] ?? 0),
        'atencion_observacion' => (string)($row['atencion_observacion'] ?? ''),
        'cotizacion_estado' => (string)($row['cotizacion_estado'] ?? ''),
        'saldo_pendiente' => round((float)($row['saldo_pendiente'] ?? 0), 2),
        'fecha_cotizacion' => (string)($row['fecha_cotizacion'] ?? ''),
        'fecha_consulta' => (string)($row['fecha_consulta'] ?? ''),
        'hora_consulta' => (string)($row['hora_consulta'] ?? ''),
        'fecha_programada' => (string)($row['fecha_programada'] ?? ''),
        'hora_programada' => (string)($row['hora_programada'] ?? ''),
        'estado_consulta' => (string)($row['estado_consulta'] ?? ''),
        'paciente_id' => (int)($row['paciente_id'] ?? 0),
        'paciente_nombre' => (string)($row['paciente_nombre'] ?? ''),
        'paciente_apellido' => (string)($row['paciente_apellido'] ?? ''),
        'dni' => (string)($row['dni'] ?? ''),
        'historia_clinica' => (string)($row['historia_clinica'] ?? ''),
    ];

    $cotizacionIdItem = (int)($item['cotizacion_id'] ?? 0);
    if ($cotizacionIdItem > 0) {
        $pagoComercial = mp_resolver_cotizacion_pago_comercial($conn, $cotizacionIdItem);
        if (is_array($pagoComercial)) {
            $item['cotizacion_estado'] = (string)($pagoComercial['estado'] ?? $item['cotizacion_estado']);
            $item['saldo_pendiente'] = round((float)($pagoComercial['saldo_pendiente'] ?? $item['saldo_pendiente']), 2);
        }
    }

    if (!mp_cumple_filtro_pago_panel($conn, $item, $filtroPago)) {
        continue;
    }
    $itemsFiltrados[] = $item;
}
$stmt->close();

$total = count($itemsFiltrados);
$totalPaginas = max(1, (int)ceil($total / max(1, $limit)));
$page = min($page, $totalPaginas);
$offset = ($page - 1) * $limit;
$items = array_slice($itemsFiltrados, $offset, $limit);

// Paridad con Atenciones: correlativo operativo por agenda (mismo modulo compartido).
if (!empty($items)
    && mp_table_exists($conn, 'agenda_servicios_cotizacion')
    && mp_column_exists($conn, 'agenda_servicios_cotizacion', 'cotizacion_id')
    && mp_column_exists($conn, 'agenda_servicios_cotizacion', 'medico_id')
    && mp_column_exists($conn, 'agenda_servicios_cotizacion', 'fecha_programada')
) {
    $cotizacionIds = [];
    foreach ($items as $it) {
        $cid = (int)($it['cotizacion_id'] ?? 0);
        if ($cid > 0) $cotizacionIds[$cid] = $cid;
    }

    if (!empty($cotizacionIds)) {
        $ids = array_values($cotizacionIds);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sqlAgenda = 'SELECT id, cotizacion_id, medico_id, fecha_programada'
            . ' FROM agenda_servicios_cotizacion'
            . ' WHERE cotizacion_id IN (' . $placeholders . ')';
        $stmtAgenda = $conn->prepare($sqlAgenda);
        if ($stmtAgenda) {
            $stmtAgenda->bind_param(str_repeat('i', count($ids)), ...$ids);
            $stmtAgenda->execute();
            $rsAgenda = $stmtAgenda->get_result();

            $agendaRows = [];
            $pairs = [];
            while ($ag = $rsAgenda->fetch_assoc()) {
                $agendaRows[] = $ag;
                $medId = (int)($ag['medico_id'] ?? 0);
                $fechaYmd = trim((string)($ag['fecha_programada'] ?? ''));
                if ($medId > 0 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaYmd)) {
                    $pairs[$medId . '|' . $fechaYmd] = [
                        'medico_id' => $medId,
                        'fecha' => $fechaYmd,
                    ];
                }
            }
            $stmtAgenda->close();

            if (!empty($pairs)) {
                $maps = correlativo_operativo_rank_maps($conn, array_values($pairs));
                $agendaByCotizacion = [];
                foreach ($agendaRows as $ag) {
                    $cotId = (int)($ag['cotizacion_id'] ?? 0);
                    $agendaId = (int)($ag['id'] ?? 0);
                    if ($cotId <= 0 || $agendaId <= 0) continue;
                    $corr = (int)($maps['agenda'][$agendaId] ?? 0);
                    if ($corr <= 0) continue;
                    if (!isset($agendaByCotizacion[$cotId]) || $corr < (int)$agendaByCotizacion[$cotId]) {
                        $agendaByCotizacion[$cotId] = $corr;
                    }
                }

                foreach ($items as &$it) {
                    $cotId = (int)($it['cotizacion_id'] ?? 0);
                    $it['correlativo_atencion'] = (int)($agendaByCotizacion[$cotId] ?? 0);
                }
                unset($it);
            }
        }
    }
}

mp_attach_cola_medico($conn, $items);

$statsPagadas = 0;
$statsNoPagadas = 0;
$statsSinConsulta = 0;
$statsPendientes = 0;
$statsAtendidos = 0;
foreach ($items as $it) {
    $estadoCot = strtolower(trim((string)($it['cotizacion_estado'] ?? '')));
    if (in_array($estadoCot, ['pagado', 'pagada', 'control'], true)) {
        $statsPagadas++;
    } else {
        $statsNoPagadas++;
    }
    $estadoAt = mp_normalize_estado_atencion((string)($it['estado_atencion'] ?? 'pendiente'));
    if ($estadoAt === 'atendido') {
        $statsAtendidos++;
    } else {
        $statsPendientes++;
    }
    if ((int)($it['consulta_id'] ?? 0) <= 0) {
        $statsSinConsulta++;
    }
}

echo json_encode([
    'success' => true,
    'items' => $items,
    'pagination' => [
        'page' => $page,
        'limit' => $limit,
        'total' => $total,
        'total_pages' => max(1, (int)ceil($total / max(1, $limit))),
    ],
    'stats' => [
        'pagadas' => $statsPagadas,
        'no_pagadas' => $statsNoPagadas,
        'sin_consulta_asociada' => $statsSinConsulta,
        'pendientes' => $statsPendientes,
        'atendidos' => $statsAtendidos,
    ],
    'filtros' => [
        'vista' => $vista,
        'fecha_ref' => $fechaRef,
        'fecha_desde' => $fechaDesde,
        'fecha_hasta' => $fechaHasta,
        'estado_panel' => $estadoPanel,
        'filtro_pago_panel' => $filtroPago,
        'semaforo_panel' => $semaforoPanel,
    ],
]);
