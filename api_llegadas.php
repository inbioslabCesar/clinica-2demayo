<?php
/**
 * Llegada del paciente a una CITA (la marca solo recepcion con el boton "Llegó").
 *  POST {accion:'registrar', tipo:'consulta', consulta_id, paciente_id}
 *  POST {accion:'registrar', tipo:'servicio', cotizacion_id, servicio_tipo, fecha, paciente_id}
 *  POST {accion:'registrar_todo', paciente_id}      -> todas las citas de hoy del paciente que aun no tienen llegada
 *  POST {accion:'anular', (mismo descriptor), motivo}
 * Roles: registrar -> administrador, recepcionista, enfermero, laboratorista; el medico solo para estudios de imagen
 *        (tipo 'servicio' de area imagen, desde su panel de imagenologia); anular -> administrador, recepcionista.
 */
require_once __DIR__ . '/init_api.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/LlegadasPaciente.php';

function ll_responder(int $codigo, array $cuerpo): void {
    http_response_code($codigo);
    echo json_encode($cuerpo);
    exit;
}

if (!isset($_SESSION['usuario']) || !is_array($_SESSION['usuario'])) {
    ll_responder(401, ['success' => false, 'error' => 'No autenticado']);
}
$rol = trim((string)($_SESSION['usuario']['rol'] ?? ''));
$usuarioId = (int)($_SESSION['usuario']['id'] ?? 0);
$hoy = date('Y-m-d');

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    ll_responder(405, ['success' => false, 'error' => 'Metodo no permitido']);
}
$payload = json_decode(file_get_contents('php://input'), true);
if (!is_array($payload)) {
    ll_responder(400, ['success' => false, 'error' => 'JSON invalido']);
}
$accion = trim((string)($payload['accion'] ?? ''));
$pacienteId = (int)($payload['paciente_id'] ?? 0);
if ($pacienteId <= 0) {
    ll_responder(400, ['success' => false, 'error' => 'Paciente requerido']);
}

/** Clave y fecha de la cita descrita en el payload (o null si no es valida). */
function ll_resolver_cita(mysqli $conn, array $p, int $pacienteId): ?array {
    $tipo = trim((string)($p['tipo'] ?? ''));
    if ($tipo === 'consulta') {
        $cid = (int)($p['consulta_id'] ?? 0);
        $st = $conn->prepare('SELECT fecha FROM consultas WHERE id = ? AND paciente_id = ? LIMIT 1');
        if (!$st) return null;
        $st->bind_param('ii', $cid, $pacienteId);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$r) return null;
        $clave = LlegadasPaciente::claveConsulta($cid);
        return $clave !== '' ? ['clave' => $clave, 'fecha' => substr((string)$r['fecha'], 0, 10)] : null;
    }
    if ($tipo === 'servicio') {
        $fecha = substr(trim((string)($p['fecha'] ?? '')), 0, 10);
        $clave = LlegadasPaciente::claveServicio((int)($p['cotizacion_id'] ?? 0), (string)($p['servicio_tipo'] ?? ''), $fecha);
        return $clave !== '' ? ['clave' => $clave, 'fecha' => $fecha] : null;
    }
    return null;
}

if ($accion === 'registrar' || $accion === 'registrar_todo') {
    $esMedicoDeImagen = $rol === 'medico'
        && $accion === 'registrar'
        && trim((string)($payload['tipo'] ?? '')) === 'servicio'
        && LlegadasPaciente::areaDeServicio($payload['servicio_tipo'] ?? '') === 'imagen';
    if (!in_array($rol, ['administrador', 'recepcionista', 'enfermero', 'laboratorista'], true) && !$esMedicoDeImagen) {
        ll_responder(403, ['success' => false, 'error' => 'No autorizado']);
    }
    LlegadasPaciente::asegurarEsquema($conn);
    $ahora = date('Y-m-d H:i:s');
    $registradas = [];
    if ($accion === 'registrar_todo') {
        foreach (LlegadasPaciente::clavesPendientesDeHoy($conn, $pacienteId, $hoy) as $clave) {
            $ll = LlegadasPaciente::registrar($conn, $clave, $pacienteId, $hoy, $usuarioId);
            if ($ll !== null) $registradas[] = $ll + ['espera_min' => LlegadasPaciente::esperaMinutos($ll['llegada_en'], $ahora)];
        }
    } else {
        $cita = ll_resolver_cita($conn, $payload, $pacienteId);
        if ($cita === null) {
            ll_responder(400, ['success' => false, 'error' => 'Cita no valida']);
        }
        // La llegada se registra en el momento y solo para citas de hoy.
        if ($cita['fecha'] !== $hoy) {
            ll_responder(400, ['success' => false, 'error' => 'Solo se puede registrar la llegada a citas de hoy']);
        }
        $ll = LlegadasPaciente::registrar($conn, $cita['clave'], $pacienteId, $cita['fecha'], $usuarioId);
        if ($ll === null) {
            ll_responder(500, ['success' => false, 'error' => 'No se pudo registrar la llegada']);
        }
        $registradas[] = $ll + ['espera_min' => LlegadasPaciente::esperaMinutos($ll['llegada_en'], $ahora)];
    }
    ll_responder(200, ['success' => true, 'llegadas' => $registradas, 'ahora' => $ahora]);
}

if ($accion === 'anular') {
    if (!in_array($rol, ['administrador', 'recepcionista'], true)) {
        ll_responder(403, ['success' => false, 'error' => 'No autorizado']);
    }
    $motivo = trim((string)($payload['motivo'] ?? ''));
    if ($motivo === '') {
        ll_responder(400, ['success' => false, 'error' => 'Indique el motivo']);
    }
    $cita = ll_resolver_cita($conn, $payload, $pacienteId);
    if ($cita === null) {
        ll_responder(400, ['success' => false, 'error' => 'Cita no valida']);
    }
    $ok = LlegadasPaciente::anular($conn, $cita['clave'], $usuarioId, $motivo);
    ll_responder($ok ? 200 : 404, ['success' => $ok, 'clave' => $cita['clave'], 'error' => $ok ? null : 'No habia una llegada vigente']);
}

ll_responder(400, ['success' => false, 'error' => 'Accion no valida']);
