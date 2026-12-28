<?php
/**
 * Llegada del paciente a la clinica.
 *  GET  ?fecha=YYYY-MM-DD[&paciente_id=N]  -> llegadas vigentes del dia (cualquier rol clinico autenticado)
 *  POST {accion:'registrar', paciente_id, fecha?, origen?}  -> admin, recepcionista, enfermero, laboratorista
 *  POST {accion:'anular', paciente_id, fecha?, motivo}       -> admin, recepcionista
 */
require_once __DIR__ . '/init_api.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/LlegadasPaciente.php';
api_liberar_sesion_lectura();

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
$metodo = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($metodo === 'GET') {
    $fecha = trim((string)($_GET['fecha'] ?? $hoy));
    if (!LlegadasPaciente::fechaValida($fecha)) {
        ll_responder(400, ['success' => false, 'error' => 'Fecha invalida']);
    }
    if (!LlegadasPaciente::asegurarEsquema($conn)) {
        ll_responder(500, ['success' => false, 'error' => 'No se pudo preparar la tabla de llegadas']);
    }
    $pid = (int)($_GET['paciente_id'] ?? 0);
    $sql = 'SELECT paciente_id, llegada_en, origen, estimada FROM agenda_llegadas WHERE fecha = ? AND anulada_en IS NULL' . ($pid > 0 ? ' AND paciente_id = ?' : '');
    $st = $conn->prepare($sql);
    if ($pid > 0) { $st->bind_param('si', $fecha, $pid); } else { $st->bind_param('s', $fecha); }
    $st->execute();
    $res = $st->get_result();
    $llegadas = [];
    $ahora = date('Y-m-d H:i:s');
    while ($r = $res->fetch_assoc()) {
        $llegadas[] = [
            'paciente_id' => (int)$r['paciente_id'],
            'llegada_en' => $r['llegada_en'],
            'origen' => $r['origen'],
            'estimada' => (int)$r['estimada'],
            'espera_min' => LlegadasPaciente::esperaMinutos($r['llegada_en'], $ahora),
        ];
    }
    $st->close();
    ll_responder(200, ['success' => true, 'fecha' => $fecha, 'ahora' => $ahora, 'llegadas' => $llegadas]);
}

if ($metodo !== 'POST') {
    ll_responder(405, ['success' => false, 'error' => 'Metodo no permitido']);
}

$payload = json_decode(file_get_contents('php://input'), true);
if (!is_array($payload)) {
    ll_responder(400, ['success' => false, 'error' => 'JSON invalido']);
}
$accion = trim((string)($payload['accion'] ?? ''));
$pacienteId = (int)($payload['paciente_id'] ?? 0);
$fecha = trim((string)($payload['fecha'] ?? $hoy));
if ($pacienteId <= 0 || !LlegadasPaciente::fechaValida($fecha)) {
    ll_responder(400, ['success' => false, 'error' => 'Paciente o fecha invalidos']);
}

if ($accion === 'registrar') {
    if (!in_array($rol, ['administrador', 'recepcionista', 'enfermero', 'laboratorista'], true)) {
        ll_responder(403, ['success' => false, 'error' => 'No autorizado']);
    }
    // La llegada se registra en el momento: no se acepta una hora distinta a "ahora" ni de otro dia.
    if ($fecha !== $hoy) {
        ll_responder(400, ['success' => false, 'error' => 'Solo se puede registrar la llegada del dia de hoy']);
    }
    $ll = LlegadasPaciente::registrar($conn, $pacienteId, $fecha, $usuarioId, (string)($payload['origen'] ?? 'boton'));
    if ($ll === null) {
        ll_responder(500, ['success' => false, 'error' => 'No se pudo registrar la llegada']);
    }
    $ahora = date('Y-m-d H:i:s');
    ll_responder(200, ['success' => true, 'llegada' => $ll + ['espera_min' => LlegadasPaciente::esperaMinutos($ll['llegada_en'], $ahora)], 'ahora' => $ahora]);
}

if ($accion === 'anular') {
    if (!in_array($rol, ['administrador', 'recepcionista'], true)) {
        ll_responder(403, ['success' => false, 'error' => 'No autorizado']);
    }
    $motivo = trim((string)($payload['motivo'] ?? ''));
    if ($motivo === '') {
        ll_responder(400, ['success' => false, 'error' => 'Indique el motivo']);
    }
    $ok = LlegadasPaciente::anular($conn, $pacienteId, $fecha, $usuarioId, $motivo);
    ll_responder($ok ? 200 : 404, ['success' => $ok, 'error' => $ok ? null : 'No habia una llegada vigente']);
}

ll_responder(400, ['success' => false, 'error' => 'Accion no valida']);
