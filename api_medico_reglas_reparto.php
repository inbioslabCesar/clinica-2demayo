<?php
/**
 * API: reglas de reparto médico/clínica por médico.
 *
 * GET    ?medico_id=N                 -> reglas del médico
 * POST   {medico_id, tarifa_id?, servicio_tipo?, modo, valor}   -> crea/actualiza una regla
 * POST   {accion:'copiar', desde_medico_id, hacia_medico_ids:[]} -> copia las reglas a otros médicos
 * DELETE ?id=N                        -> elimina la regla
 *
 * Solo administrador o recepcionista con el privilegio "ver_gestion_tarifas".
 */
require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/modules/ReglaRepartoMedicoModule.php';

header('Content-Type: application/json; charset=utf-8');

$usuario = $_SESSION['usuario'] ?? null;
$rol = strtolower(trim((string)($usuario['rol'] ?? '')));
$permitido = ($rol === 'administrador');
if ($rol === 'recepcionista') {
    $permisos = $usuario['permisos'] ?? [];
    if (is_string($permisos)) {
        $dec = json_decode($permisos, true);
        $permisos = is_array($dec) ? $dec : explode(',', $permisos);
    }
    $permitido = is_array($permisos) && in_array('ver_gestion_tarifas', array_map('trim', array_map('strval', $permisos)), true);
}
if (!$permitido) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'No autorizado']);
    exit;
}

ReglaRepartoMedicoModule::ensureTable($mysqli);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function rr_json($data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'GET') {
    $medicoId = (int)($_GET['medico_id'] ?? 0);
    if ($medicoId <= 0) rr_json(['success' => false, 'error' => 'medico_id requerido'], 400);

    $stmt = $mysqli->prepare("SELECT r.id, r.medico_id, r.tarifa_id, r.servicio_tipo, r.modo, r.valor, t.descripcion AS tarifa_descripcion
        FROM medico_reglas_reparto r
        LEFT JOIN tarifas t ON t.id = r.tarifa_id AND r.tarifa_id > 0
        WHERE r.medico_id = ? AND r.activo = 1
        ORDER BY (r.tarifa_id > 0) DESC, r.servicio_tipo ASC, t.descripcion ASC");
    $stmt->bind_param('i', $medicoId);
    $stmt->execute();
    $res = $stmt->get_result();
    $reglas = [];
    while ($row = $res->fetch_assoc()) {
        $row['id'] = (int)$row['id'];
        $row['medico_id'] = (int)$row['medico_id'];
        $row['tarifa_id'] = (int)$row['tarifa_id'];
        $row['valor'] = (float)$row['valor'];
        $reglas[] = $row;
    }
    $stmt->close();
    rr_json([
        'success' => true,
        'reglas' => $reglas,
        'por_hora' => ReglaRepartoMedicoModule::medicoEsPorHora($mysqli, $medicoId),
    ]);
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];

    if (($input['accion'] ?? '') === 'copiar') {
        $desde = (int)($input['desde_medico_id'] ?? 0);
        $destinos = array_values(array_unique(array_filter(array_map('intval', (array)($input['hacia_medico_ids'] ?? [])), fn($v) => $v > 0 && $v !== $desde)));
        if ($desde <= 0 || !$destinos) rr_json(['success' => false, 'error' => 'Datos de copia incompletos'], 400);

        $stmtIns = $mysqli->prepare("INSERT INTO medico_reglas_reparto (medico_id, tarifa_id, servicio_tipo, modo, valor, activo)
            SELECT ?, tarifa_id, servicio_tipo, modo, valor, 1 FROM medico_reglas_reparto WHERE medico_id = ? AND activo = 1
            ON DUPLICATE KEY UPDATE modo = VALUES(modo), valor = VALUES(valor), activo = 1");
        foreach ($destinos as $dest) {
            $stmtIns->bind_param('ii', $dest, $desde);
            $stmtIns->execute();
        }
        $stmtIns->close();
        rr_json(['success' => true, 'copiados_a' => count($destinos)]);
    }

    $medicoId = (int)($input['medico_id'] ?? 0);
    $tarifaId = (int)($input['tarifa_id'] ?? 0);
    $tipo = strtolower(trim((string)($input['servicio_tipo'] ?? '')));
    $modo = (string)($input['modo'] ?? '');
    $valor = round((float)($input['valor'] ?? 0), 2);

    if ($medicoId <= 0) rr_json(['success' => false, 'error' => 'medico_id requerido'], 400);
    if (!in_array($modo, ReglaRepartoMedicoModule::MODOS, true)) rr_json(['success' => false, 'error' => 'Modo de reparto inválido'], 400);
    if ($valor < 0) rr_json(['success' => false, 'error' => 'El valor no puede ser negativo'], 400);
    if ($modo === 'porcentaje_medico' && $valor > 100) rr_json(['success' => false, 'error' => 'El porcentaje no puede superar 100'], 400);
    if ($tarifaId > 0) {
        $tipo = ''; // la regla por tarifa no usa tipo
    } elseif ($tipo !== '' && !in_array($tipo, ReglaRepartoMedicoModule::TIPOS_SERVICIO, true)) {
        rr_json(['success' => false, 'error' => 'Tipo de servicio inválido'], 400);
    }

    if ($tarifaId > 0 && $modo === 'monto_fijo_clinica') {
        $stmtT = $mysqli->prepare('SELECT precio_particular FROM tarifas WHERE id = ? LIMIT 1');
        $stmtT->bind_param('i', $tarifaId);
        $stmtT->execute();
        $t = $stmtT->get_result()->fetch_assoc();
        $stmtT->close();
        if (!$t) rr_json(['success' => false, 'error' => 'Tarifa no encontrada'], 404);
        if ($valor > (float)$t['precio_particular']) {
            rr_json(['success' => false, 'error' => 'El monto para la clínica supera el precio de la tarifa'], 400);
        }
    }

    $stmt = $mysqli->prepare("INSERT INTO medico_reglas_reparto (medico_id, tarifa_id, servicio_tipo, modo, valor, activo)
        VALUES (?, ?, ?, ?, ?, 1)
        ON DUPLICATE KEY UPDATE modo = VALUES(modo), valor = VALUES(valor), activo = 1");
    $stmt->bind_param('iissd', $medicoId, $tarifaId, $tipo, $modo, $valor);
    $ok = $stmt->execute();
    $stmt->close();
    rr_json($ok ? ['success' => true] : ['success' => false, 'error' => 'No se pudo guardar la regla'], $ok ? 200 : 500);
}

if ($method === 'DELETE') {
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) rr_json(['success' => false, 'error' => 'id requerido'], 400);
    $stmt = $mysqli->prepare('DELETE FROM medico_reglas_reparto WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();
    rr_json(['success' => true]);
}

rr_json(['success' => false, 'error' => 'Método no permitido'], 405);
