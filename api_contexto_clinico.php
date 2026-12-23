<?php
// Contexto clínico del paciente para la Historia Clínica (alertas, signos recientes e historial de laboratorio / imagenología /
// procedimientos por paciente, sin depender de la consulta actual). Médico o administrador. Cada apertura queda registrada en
// seguimiento_clinico_accesos (si no se puede registrar, no se entrega). Ver modules/ContextoClinicoPaciente.php.
//   GET  ?accion=resumen&paciente_id=X
//   GET  ?accion=precarga&paciente_id=X&consulta_id=Y&claves=a,b   antecedentes sugeridos para una consulta nueva
//   GET  ?accion=laboratorio_dia&paciente_id=X&fecha=AAAA-MM-DD   todos los parámetros de los exámenes de ese día
//   GET  ?accion=informe_imagen|informe_pdf&paciente_id=X&informe_id=Y   informe de imagenologia emitido (solo lectura)
//   GET  ?accion=historial&paciente_id=X&categoria=laboratorio|imagenologia|procedimientos&pagina=1
//   POST ?accion=alerta_fijar   {paciente_id, texto, tipo, severidad, consulta_id}
//   POST ?accion=alerta_resolver {paciente_id, id}
//   GET  ?accion=claves                      campos de las plantillas y su rol (alergia/antecedente/ignorar/auto)
//   POST ?accion=claves_guardar {claves:{clave:rol}}
require_once __DIR__ . '/init_api.php';
// Este endpoint solo usa mysqli: no abre la segunda conexion (PDO), que duplicaba las conexiones por pagina de la HC.
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/SeguimientoClinico.php';
require_once __DIR__ . '/modules/ContextoClinicoPaciente.php';

header('Content-Type: application/json; charset=utf-8');

function cc_responder(int $codigo, array $payload): void {
    http_response_code($codigo);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}


/** Registra el acceso a datos clínicos; la misma persona y paciente no genera otro registro de la misma acción en 10 minutos. */
function cc_registrar_acceso(mysqli $conn, array $actor, int $pacienteId, ?int $consultaId, string $accion, string $ip): bool {
    if (!SeguimientoClinico::asegurarTablaAccesos($conn)) return false;
    $medId = (int)$actor['medico_id']; $usrId = (int)$actor['usuario_id'];
    $st = $conn->prepare("SELECT 1 FROM seguimiento_clinico_accesos WHERE paciente_id = ? AND accion = ? AND COALESCE(medico_id, 0) = ? AND COALESCE(usuario_id, 0) = ? AND fecha_hora >= (NOW() - INTERVAL 10 MINUTE) LIMIT 1");
    if ($st) {
        $st->bind_param('isii', $pacienteId, $accion, $medId, $usrId);
        $st->execute();
        $ya = (bool)$st->get_result()->fetch_assoc();
        $st->close();
        if ($ya) return true;
    }
    return SeguimientoClinico::registrarAcceso($conn, $actor, $pacienteId, $consultaId, $accion, $ip);
}

if (!isset($_SESSION['usuario']) && !isset($_SESSION['medico_id'])) {
    cc_responder(401, ['success' => false, 'error' => 'No autenticado']);
}
$actor = SeguimientoClinico::actorDesdeSesion($_SESSION);
if ($actor === null) {
    cc_responder(403, ['success' => false, 'error' => 'No autorizado']);
}
$conn = $mysqli ?? null;
if (!$conn instanceof mysqli) {
    cc_responder(500, ['success' => false, 'error' => 'Sin conexion a la base de datos']);
}

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$accion = (string)($_GET['accion'] ?? 'resumen');
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');

if ($metodo === 'GET') {
    api_liberar_sesion_lectura();
}

$entrada = [];
if ($metodo === 'POST') {
    $entrada = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($entrada)) cc_responder(400, ['success' => false, 'error' => 'Solicitud inválida']);
}

// Configuración de campos de la HC que generan alertas (de toda la clínica, no de un paciente).
if ($metodo === 'GET' && $accion === 'claves') {
    cc_responder(200, ['success' => true, 'campos' => ContextoClinicoPaciente::camposDePlantillas($conn)]);
}
if ($metodo === 'POST' && $accion === 'claves_guardar') {
    $r = ContextoClinicoPaciente::guardarMapaClaves($conn, $actor, is_array($entrada['claves'] ?? null) ? $entrada['claves'] : []);
    if (!$r['ok']) cc_responder(422, ['success' => false, 'error' => $r['error']]);
    cc_responder(200, ['success' => true, 'guardados' => $r['guardados'], 'campos' => ContextoClinicoPaciente::camposDePlantillas($conn)]);
}

$pacienteId = (int)($metodo === 'POST' ? ($entrada['paciente_id'] ?? 0) : ($_GET['paciente_id'] ?? 0));
if ($pacienteId <= 0 || ContextoClinicoPaciente::paciente($conn, $pacienteId) === null) {
    cc_responder(404, ['success' => false, 'error' => 'Paciente no encontrado']);
}

// Precarga de antecedentes (alergias, quirúrgicos, comorbilidades) en una consulta nueva. Solo lectura.
if ($metodo === 'GET' && $accion === 'precarga') {
    $consultaId = (int)($_GET['consulta_id'] ?? 0);
    if ($consultaId <= 0 || SeguimientoClinico::pacienteDeConsulta($conn, $consultaId) !== $pacienteId) {
        cc_responder(404, ['success' => false, 'error' => 'La consulta no corresponde al paciente']);
    }
    if (!cc_registrar_acceso($conn, $actor, $pacienteId, $consultaId, 'precarga_hc', $ip)) {
        cc_responder(500, ['success' => false, 'error' => 'No se pudo registrar el acceso; no se entrega la precarga']);
    }
    $claves = array_slice(array_filter(array_map('trim', explode(',', (string)($_GET['claves'] ?? '')))), 0, 60);
    cc_responder(200, ['success' => true, 'campos' => (object)ContextoClinicoPaciente::precarga($conn, $pacienteId, $consultaId, $claves)]);
}

if ($metodo === 'GET' && $accion === 'resumen') {
    // Una apertura de la HC = un registro de acceso (el historial por categoría ya no se vuelve a registrar).
    if (!cc_registrar_acceso($conn, $actor, $pacienteId, (int)($_GET['consulta_id'] ?? 0) ?: null, 'contexto_hc', $ip)) {
        cc_responder(500, ['success' => false, 'error' => 'No se pudo registrar el acceso; no se entrega el contexto clínico']);
    }
    cc_responder(200, ['success' => true] + ContextoClinicoPaciente::resumen($conn, $pacienteId));
}

// Resultados de laboratorio completos de un día (todos los parámetros). Cada apertura queda registrada.
if ($metodo === 'GET' && $accion === 'laboratorio_dia') {
    if (!cc_registrar_acceso($conn, $actor, $pacienteId, null, 'lab_dia', $ip)) {
        cc_responder(500, ['success' => false, 'error' => 'No se pudo registrar el acceso; no se entrega el detalle']);
    }
    $dia = ContextoClinicoPaciente::laboratorioDelDia($conn, $pacienteId, (string)($_GET['fecha'] ?? ''));
    if ($dia === null) cc_responder(422, ['success' => false, 'error' => 'Fecha no válida (use AAAA-MM-DD)']);
    cc_responder(200, ['success' => true] + $dia);
}

// Informe de imagenologia emitido (cualquier medico lo lee; solo lectura, no genera ni cambia nada). Cada apertura queda registrada.
if ($metodo === 'GET' && in_array($accion, ['informe_imagen', 'informe_pdf'], true)) {
    $informeId = (int)($_GET['informe_id'] ?? 0);
    $inf = $informeId > 0 ? ContextoClinicoPaciente::informeImagenLegible($conn, $pacienteId, $informeId) : null;
    if ($inf === null) {
        cc_responder(404, ['success' => false, 'error' => 'El informe no está disponible (no existe o aún está en elaboración)']);
    }
    if (!cc_registrar_acceso($conn, $actor, $pacienteId, null, 'informe_imagen', $ip)) {
        cc_responder(500, ['success' => false, 'error' => 'No se pudo registrar el acceso; no se entrega el informe']);
    }
    if ($accion === 'informe_pdf') {
        if (!$inf['tiene_pdf']) cc_responder(404, ['success' => false, 'error' => 'Este informe no tiene PDF emitido']);
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="informe_imagenologia_' . $informeId . '.pdf"');
        header('Content-Length: ' . filesize($inf['_pdf_ruta']));
        header('X-Content-Type-Options: nosniff');
        readfile($inf['_pdf_ruta']);
        exit;
    }
    unset($inf['_pdf_ruta']);
    cc_responder(200, ['success' => true] + $inf);
}

if ($metodo === 'GET' && $accion === 'historial') {
    $h = ContextoClinicoPaciente::historial($conn, $pacienteId, (string)($_GET['categoria'] ?? ''), $_GET['pagina'] ?? 1, $_GET['por_pagina'] ?? 0);
    if ($h === null) cc_responder(404, ['success' => false, 'error' => 'Categoría no soportada']);
    cc_responder(200, ['success' => true] + $h);
}

if ($metodo === 'POST' && $accion === 'alerta_fijar') {
    // Solo el médico (o el administrador) decide qué queda fijado en el paciente.
    $r = ContextoClinicoPaciente::fijarAlerta($conn, $actor, $pacienteId, $entrada);
    if (!$r['ok']) cc_responder(422, ['success' => false, 'error' => $r['error']]);
    cc_responder(200, ['success' => true, 'id' => $r['id'], 'fijadas' => ContextoClinicoPaciente::alertasFijadas($conn, $pacienteId)]);
}

if ($metodo === 'POST' && $accion === 'alerta_resolver') {
    $id = (int)($entrada['id'] ?? 0);
    if ($id <= 0 || !ContextoClinicoPaciente::resolverAlerta($conn, $actor, $id, $pacienteId)) {
        cc_responder(404, ['success' => false, 'error' => 'Alerta no encontrada o ya resuelta']);
    }
    cc_responder(200, ['success' => true, 'fijadas' => ContextoClinicoPaciente::alertasFijadas($conn, $pacienteId)]);
}

cc_responder(404, ['success' => false, 'error' => 'Accion no soportada']);
