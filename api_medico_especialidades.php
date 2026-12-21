<?php
/**
 * API: especialidades de los médicos (un médico puede tener varias; una es la principal y cada una lleva su R.N.E.).
 *
 * GET  ?accion=catalogo                                  -> catálogo de especialidades de la clínica
 * GET  ?medico_id=N                                      -> especialidades del médico
 * POST {accion:'agregar_a_medico', medico_id, especialidad, rne?}  -> agrega una especialidad a un médico ya registrado
 * POST {accion:'catalogo_agregar', nombre}               -> agrega una especialidad al catálogo
 *
 * Lectura: cualquier usuario con sesión. Escritura: solo administrador.
 * La especialidad principal sigue copiada en medicos.especialidad / medicos.rne (ver modules/MedicoEspecialidadesModule.php).
 */
require_once __DIR__ . '/init_api.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/MedicoEspecialidadesModule.php';

header('Content-Type: application/json; charset=utf-8');

function me_responder(int $codigo, array $payload): void {
    http_response_code($codigo);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isset($_SESSION['usuario']) && !isset($_SESSION['medico_id'])) {
    me_responder(401, ['success' => false, 'error' => 'No autenticado']);
}
$conn = $mysqli ?? null;
if (!$conn instanceof mysqli) {
    me_responder(500, ['success' => false, 'error' => 'Sin conexion a la base de datos']);
}

$rol = strtolower(trim((string)($_SESSION['usuario']['rol'] ?? '')));
$esAdmin = $rol === 'administrador';
$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';

MedicoEspecialidadesModule::sembrar($conn);

if ($metodo === 'GET') {
    api_liberar_sesion_lectura();
    if (($_GET['accion'] ?? '') === 'catalogo') {
        me_responder(200, ['success' => true, 'catalogo' => MedicoEspecialidadesModule::catalogo($conn)]);
    }
    $medicoId = (int)($_GET['medico_id'] ?? 0);
    if ($medicoId <= 0) me_responder(422, ['success' => false, 'error' => 'medico_id requerido']);
    me_responder(200, ['success' => true, 'especialidades' => MedicoEspecialidadesModule::listarPorMedicos($conn, [$medicoId])[$medicoId] ?? []]);
}

if ($metodo === 'POST') {
    if (!$esAdmin) me_responder(403, ['success' => false, 'error' => 'Solo el administrador puede cambiar las especialidades']);
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) me_responder(400, ['success' => false, 'error' => 'Solicitud inválida']);
    $accion = (string)($in['accion'] ?? '');

    if ($accion === 'catalogo_agregar') {
        $nombre = MedicoEspecialidadesModule::normalizarNombre($in['nombre'] ?? '');
        if (mb_strlen($nombre, 'UTF-8') < 3) me_responder(422, ['success' => false, 'error' => 'Escribe el nombre de la especialidad (mínimo 3 letras)']);
        MedicoEspecialidadesModule::agregarAlCatalogo($conn, $nombre);
        me_responder(200, ['success' => true, 'catalogo' => MedicoEspecialidadesModule::catalogo($conn)]);
    }

    if ($accion === 'agregar_a_medico') {
        $medicoId = (int)($in['medico_id'] ?? 0);
        $existe = $medicoId > 0 ? $conn->query('SELECT 1 FROM medicos WHERE id = ' . $medicoId . ' LIMIT 1') : false;
        if (!$existe || $existe->num_rows === 0) me_responder(404, ['success' => false, 'error' => 'Médico no encontrado']);
        $esp = MedicoEspecialidadesModule::normalizarNombre($in['especialidad'] ?? '');
        if ($esp === '') me_responder(422, ['success' => false, 'error' => 'Indica la especialidad']);
        $r = MedicoEspecialidadesModule::agregar($conn, $medicoId, $esp, isset($in['rne']) ? (string)$in['rne'] : null);
        if (!$r['ok']) me_responder(422, ['success' => false, 'error' => $r['error']]);
        me_responder(200, ['success' => true, 'especialidades' => MedicoEspecialidadesModule::listarPorMedicos($conn, [$medicoId])[$medicoId] ?? []]);
    }

    me_responder(404, ['success' => false, 'error' => 'Accion no soportada']);
}

me_responder(405, ['success' => false, 'error' => 'Método no permitido']);
