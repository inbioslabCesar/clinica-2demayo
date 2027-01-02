<?php
/**
 * Hospitalización (módulo opcional 'hospitalizacion'): tablero de camas, ingreso, traslado y alta.
 *   GET  ?accion=tablero                 -> camas con su ocupante + médicos para elegir (administrador, recepción, enfermería, médico)
 *   GET  ?accion=buscar_paciente&q=...   -> pacientes por DNI, HC o nombre (para ingresar)
 *   POST accion=guardar_cama             -> solo administrador (crear/editar cama: id opcional)
 *   POST accion=ingresar | trasladar | alta -> administrador, recepción (con privilegio) y enfermería
 *   GET  ?accion=cuenta&hospitalizacion_id=N     -> cuenta (cargos de cama por día + adicionales), totales y otras cotizaciones (operadores)
 *   GET  ?accion=para_cotizar&hospitalizacion_id=N -> líneas listas para cotizar lo pendiente (administrador y recepción)
 *   POST accion=agregar_cargo | eliminar_cargo | marcar_cotizado
 *   GET  ?accion=estado_paciente&paciente_id=N  -> hospitalización activa del paciente (HC; todos los roles del módulo)
 *   GET  ?accion=saldos&hospitalizacion_id=N    -> revisión de saldos antes del alta (administrador, recepción, enfermería)
 *   POST accion=indicar | cancelar_indicacion | indicar_alta -> el médico (y el administrador) dan la orden
 *   POST accion=asignar_cama | alta             -> administración, recepción y enfermería ejecutan (el alta exige la orden del médico; el administrador puede darla directa)
 *   GET  ?accion=controles&hospitalizacion_id=N -> hoja de control (signos, oxigenación, balance, deposiciones, dieta); todos los roles del módulo
 *   POST accion=registrar_control | anular_control (enfermería, recepción, administrador y médico); indicar_controles (médico/administrador: frecuencia y dieta)
 *   GET  ?accion=evoluciones&hospitalizacion_id=N -> evoluciones médicas + indicaciones vigentes (médico, enfermería, administrador)
 *   GET  ?accion=mis_hospitalizados              -> hospitalizados en curso del médico (el administrador ve todos)
 *   POST accion=registrar_evolucion | anular_evolucion -> el médico (y el administrador)
 *   GET  ?accion=epicrisis&hospitalizacion_id=N  -> epicrisis vigente (médico, enfermería, administrador)
 *   GET  ?accion=egresos_recientes               -> egresos de los últimos 60 días (el médico ve los suyos)
 *   POST accion=guardar_epicrisis (médico/administrador; cada cambio crea una versión) | registrar_fuga (enfermería, administración)
 *   GET  ?accion=medicamentos&hospitalizacion_id=N | notas_enfermeria&hospitalizacion_id=N (médico, enfermería, administrador)
 *   POST accion=indicar_medicamento | suspender_medicamento (médico/administrador); registrar_administracion | registrar_nota | anular_nota (enfermería/administrador)
 *   GET  ?accion=consentimientos&hospitalizacion_id=N (médico, enfermería, administrador) | accesos&hospitalizacion_id=N (solo administrador)
 *   POST accion=emitir_consentimiento | anular_consentimiento (médico/administrador); registrar_decision_consentimiento (médico, enfermería, administrador)
 *   GET  ?accion=laboratorio&hospitalizacion_id=N | laboratorio_resultados&hospitalizacion_id=N&orden_id=M (médico, enfermería, administrador)
 *   (los pedidos se crean en api_ordenes_laboratorio.php, acción solicitar_hospitalizacion)
 *   GET  ?accion=estado_operaciones&ids=1,2,3    -> estado de la hospitalización vinculada a cada operación cotizada
 *   POST accion=indicar_desde_operacion          -> el médico de la operación (o el administrador) indica la hospitalización ya vinculada a ella
 * Los accesos a datos clínicos quedan registrados (quién, qué, cuándo). Recepción no ve diagnósticos.
 * Protegido en el servidor por el módulo (ModulosInstalacion::exigir).
 */
require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/ModulosInstalacion.php';
require_once __DIR__ . '/modules/Hospitalizacion.php';
require_once __DIR__ . '/modules/HospitalizacionControles.php';
require_once __DIR__ . '/modules/HospitalizacionEvoluciones.php';
require_once __DIR__ . '/modules/HospitalizacionActor.php';

function hosp_resp(int $codigo, array $cuerpo): void {
    http_response_code($codigo);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
}

$usuario = $_SESSION['usuario'] ?? null;
// El médico inicia sesión con medico_id y puede no tener $_SESSION['usuario'] (igual que en api_medico_procedimientos.php).
if (!is_array($usuario) && (int)($_SESSION['medico_id'] ?? 0) > 0) {
    $usuario = ['id' => (int)$_SESSION['medico_id'], 'rol' => 'medico'];
}
if (!is_array($usuario)) {
    hosp_resp(401, ['success' => false, 'error' => 'No autenticado']);
}
$rol = strtolower(trim((string)($usuario['rol'] ?? '')));
if (!in_array($rol, ['administrador', 'recepcionista', 'enfermero', 'medico'], true)) {
    hosp_resp(403, ['success' => false, 'error' => 'No autorizado']);
}
ModulosInstalacion::exigir($conn, 'hospitalizacion');

// La recepcionista necesita el privilegio 'ver_hospitalizacion' (el administrador lo tiene siempre).
if ($rol === 'recepcionista') {
    require_once __DIR__ . '/modules/PermisoAnulacion.php';
    PermisoAnulacion::refrescarSesion($conn);
    $permisos = $_SESSION['usuario']['permisos'] ?? [];
    if (is_string($permisos)) {
        $dec = json_decode($permisos, true);
        $permisos = is_array($dec) ? $dec : explode(',', $permisos);
    }
    if (!in_array('ver_hospitalizacion', array_map('trim', (array)$permisos), true)) {
        hosp_resp(403, ['success' => false, 'error' => 'No autorizado']);
    }
}

if (!Hospitalizacion::asegurarEsquema($conn)) {
    hosp_resp(500, ['success' => false, 'error' => 'No se pudo preparar el módulo de hospitalización']);
}

$metodo = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$usuarioId = (int)($usuario['id'] ?? 0);
$puedeOperar = in_array($rol, ['administrador', 'recepcionista', 'enfermero'], true);
$puedeCobrar = in_array($rol, ['administrador', 'recepcionista'], true);
$puedeIndicar = in_array($rol, ['administrador', 'medico'], true);
// Id del médico que firma la orden (igual que api_medico_procedimientos.php).
$hospRegistrarAcceso = function (string $accion, int $hid) use ($conn, $usuario, $rol, &$medicoSesionId) {
    HospitalizacionAccesos::registrar($conn, $hid, $accion, ['id' => $rol === 'medico' ? (int)$medicoSesionId : (int)($usuario['id'] ?? 0), 'nombre' => (string)($usuario['nombre'] ?? ''), 'rol' => $rol], $_SERVER['REMOTE_ADDR'] ?? null);
};
$medicoSesionId = $rol === 'medico' ? (int)($_SESSION['medico_id'] ?? ($usuario['medico_id'] ?? ($usuario['id'] ?? 0))) : 0;

try {
    if ($metodo === 'GET') {
        $accion = (string)($_GET['accion'] ?? 'tablero');
        if ($accion === 'buscar_paciente') {
            if (!$puedeOperar) {
                hosp_resp(403, ['success' => false, 'error' => 'No autorizado']);
            }
            $q = trim((string)($_GET['q'] ?? ''));
            if (mb_strlen($q) < 2) {
                hosp_resp(200, ['success' => true, 'pacientes' => []]);
            }
            $like = '%' . $q . '%';
            $st = $conn->prepare('SELECT id, nombre, apellido, dni, historia_clinica FROM pacientes WHERE dni LIKE ? OR historia_clinica LIKE ? OR nombre LIKE ? OR apellido LIKE ? OR CONCAT(nombre, " ", apellido) LIKE ? ORDER BY apellido, nombre LIMIT 8');
            $st->bind_param('sssss', $like, $like, $like, $like, $like);
            $st->execute();
            hosp_resp(200, ['success' => true, 'pacientes' => $st->get_result()->fetch_all(MYSQLI_ASSOC)]);
        }
        if (in_array($accion, ['controles', 'evoluciones', 'mis_hospitalizados', 'epicrisis', 'egresos_recientes', 'medicamentos', 'notas_enfermeria', 'consentimientos', 'accesos', 'laboratorio', 'laboratorio_resultados'], true) && $rol === 'recepcionista') {
            hosp_resp(403, ['success' => false, 'error' => 'Los datos clínicos no están disponibles para este rol']);
        }
        if (in_array($accion, ['controles', 'evoluciones', 'medicamentos', 'notas_enfermeria', 'epicrisis', 'consentimientos', 'laboratorio', 'laboratorio_resultados'], true)) {
            $hospRegistrarAcceso($accion, (int)($_GET['hospitalizacion_id'] ?? 0));
        }
        if ($accion === 'laboratorio') {
            $hid = (int)($_GET['hospitalizacion_id'] ?? 0);
            $hh = $conn->query("SELECT h.diagnostico, c.codigo AS cama FROM hospitalizaciones h LEFT JOIN hospitalizacion_camas c ON c.id = h.cama_id WHERE h.id = $hid")->fetch_assoc();
            hosp_resp(200, ['success' => true, 'ordenes' => HospitalizacionLaboratorio::ordenes($conn, $hid), 'diagnostico' => (string)($hh['diagnostico'] ?? ''), 'cama' => (string)($hh['cama'] ?? ''), 'puede_pedir' => $puedeIndicar, 'puede_tomar_muestra' => in_array($rol, ['administrador', 'enfermero'], true)]);
        }
        if ($accion === 'laboratorio_resultados') {
            hosp_resp(200, ['success' => true, 'resultados' => HospitalizacionLaboratorio::resultados($conn, (int)($_GET['hospitalizacion_id'] ?? 0), (int)($_GET['orden_id'] ?? 0))]);
        }
        if ($accion === 'accesos') {
            if ($rol !== 'administrador') {
                hosp_resp(403, ['success' => false, 'error' => 'Solo el administrador consulta el registro de accesos']);
            }
            hosp_resp(200, ['success' => true, 'accesos' => HospitalizacionAccesos::lista($conn, (int)($_GET['hospitalizacion_id'] ?? 0))]);
        }
        if ($accion === 'consentimientos') {
            hosp_resp(200, ['success' => true] + HospitalizacionConsentimientos::lista($conn, (int)($_GET['hospitalizacion_id'] ?? 0)) + ['puede_indicar' => $puedeIndicar]);
        }
        if ($accion === 'medicamentos') {
            hosp_resp(200, ['success' => true] + HospitalizacionMedicacion::hoja($conn, (int)($_GET['hospitalizacion_id'] ?? 0)) + ['puede_indicar' => $puedeIndicar, 'puede_administrar' => in_array($rol, ['administrador', 'enfermero'], true)]);
        }
        if ($accion === 'notas_enfermeria') {
            hosp_resp(200, ['success' => true] + HospitalizacionNotas::lista($conn, (int)($_GET['hospitalizacion_id'] ?? 0)) + ['puede_escribir' => in_array($rol, ['administrador', 'enfermero'], true)]);
        }
        if ($accion === 'epicrisis') {
            $hid = (int)($_GET['hospitalizacion_id'] ?? 0);
            $d = HospitalizacionEgreso::datosDocumento($conn, $hid);
            hosp_resp(200, ['success' => true, 'epicrisis' => $d['epicrisis'], 'hospitalizacion' => ['id' => (int)$d['hospitalizacion']['id'], 'estado' => $d['hospitalizacion']['estado'], 'tipo_egreso' => $d['hospitalizacion']['tipo_egreso'], 'diagnostico' => (string)$d['hospitalizacion']['diagnostico'], 'alta_diagnostico' => (string)$d['hospitalizacion']['alta_diagnostico'], 'alta_indicaciones' => (string)$d['hospitalizacion']['alta_indicaciones'], 'condicion_egreso' => (string)$d['hospitalizacion']['condicion_egreso'], 'dias' => $d['dias']], 'puede_indicar' => $puedeIndicar]);
        }
        if ($accion === 'egresos_recientes') {
            hosp_resp(200, ['success' => true, 'egresos' => HospitalizacionEgreso::egresosRecientes($conn, $rol === 'medico' ? $medicoSesionId : null), 'puede_indicar' => $puedeIndicar]);
        }
        if ($accion === 'evoluciones') {
            $hid = (int)($_GET['hospitalizacion_id'] ?? 0);
            hosp_resp(200, ['success' => true] + HospitalizacionEvoluciones::lista($conn, $hid) + ['indicaciones_vigentes' => HospitalizacionEvoluciones::indicacionesVigentes($conn, $hid), 'puede_indicar' => $puedeIndicar]);
        }
        if ($accion === 'mis_hospitalizados') {
            hosp_resp(200, ['success' => true, 'hospitalizados' => HospitalizacionEvoluciones::misHospitalizados($conn, $rol === 'medico' ? $medicoSesionId : null), 'puede_indicar' => $puedeIndicar]);
        }
        if ($accion === 'controles') {
            hosp_resp(200, ['success' => true] + HospitalizacionControles::hoja($conn, (int)($_GET['hospitalizacion_id'] ?? 0)) + ['puede_indicar' => $puedeIndicar, 'indicaciones_vigentes' => HospitalizacionEvoluciones::indicacionesVigentes($conn, (int)($_GET['hospitalizacion_id'] ?? 0))]);
        }
        if ($accion === 'estado_operaciones') {
            $ids = array_map('intval', explode(',', (string)($_GET['ids'] ?? '')));
            hosp_resp(200, ['success' => true, 'estados' => (object)HospitalizacionOperaciones::estadoPorOperacion($conn, $ids), 'puede_indicar' => $puedeIndicar]);
        }
        if ($accion === 'estado_paciente') {
            hosp_resp(200, ['success' => true, 'hospitalizacion' => Hospitalizacion::estadoDePaciente($conn, (int)($_GET['paciente_id'] ?? 0)), 'puede_indicar' => $puedeIndicar]);
        }
        if ($accion === 'saldos') {
            if (!$puedeOperar) {
                hosp_resp(403, ['success' => false, 'error' => 'No autorizado']);
            }
            hosp_resp(200, ['success' => true] + Hospitalizacion::revisarSaldos($conn, (int)($_GET['hospitalizacion_id'] ?? 0)));
        }
        if ($accion === 'cuenta' || $accion === 'para_cotizar') {
            $hid = (int)($_GET['hospitalizacion_id'] ?? 0);
            if ($accion === 'cuenta' && !$puedeOperar) {
                hosp_resp(403, ['success' => false, 'error' => 'No autorizado']);
            }
            if ($accion === 'para_cotizar' && !$puedeCobrar) {
                hosp_resp(403, ['success' => false, 'error' => 'Solo administración y recepción pueden cotizar la cuenta']);
            }
            hosp_resp(200, ['success' => true] + ($accion === 'cuenta' ? Hospitalizacion::cuenta($conn, $hid) : Hospitalizacion::lineasParaCotizar($conn, $hid)));
        }
        $medicos = [];
        $rm = $conn->query('SELECT id, nombre, apellido, especialidad FROM medicos ORDER BY apellido, nombre');
        while ($rm && ($m = $rm->fetch_assoc())) {
            $medicos[] = ['id' => (int)$m['id'], 'nombre' => trim($m['nombre'] . ' ' . $m['apellido']), 'especialidad' => (string)($m['especialidad'] ?? '')];
        }
        $camasTablero = Hospitalizacion::tablero($conn);
        $colaTablero = Hospitalizacion::colaPorIngresar($conn);
        $altasTablero = Hospitalizacion::altasPorEjecutar($conn);
        if ($rol === 'recepcionista') {
            // Confidencialidad: recepción ve quién ocupa cada cama y el estado administrativo, no diagnósticos ni datos clínicos.
            foreach ($camasTablero as &$cm) {
                if ($cm['hospitalizacion']) {
                    foreach (['diagnostico', 'motivo', 'dieta', 'control', 'sin_evolucion_hoy', 'meds_atrasadas', 'consentimientos_pendientes', 'lab_muestras_pendientes'] as $k) { unset($cm['hospitalizacion'][$k]); }
                }
            }
            unset($cm);
            foreach ($colaTablero as &$q) { $q['diagnostico'] = ''; $q['motivo'] = ''; }
            unset($q);
            foreach ($altasTablero as &$al) { $al['diagnostico'] = ''; $al['indicaciones'] = ''; }
            unset($al);
        }
        hosp_resp(200, ['success' => true, 'camas' => $camasTablero, 'medicos' => $medicos, 'puede_operar' => $puedeOperar, 'puede_cobrar' => $puedeCobrar, 've_clinico' => $rol !== 'recepcionista', 'puede_fuga' => in_array($rol, ['administrador', 'enfermero'], true), 'es_admin' => $rol === 'administrador', 'puede_indicar' => $puedeIndicar, 'por_ingresar' => $colaTablero, 'altas_por_ejecutar' => $altasTablero, 'altas_pendientes' => $puedeCobrar ? Hospitalizacion::altasConCuentaPendiente($conn) : []]);
    }

    if ($metodo !== 'POST') {
        hosp_resp(405, ['success' => false, 'error' => 'Método no permitido']);
    }
    $p = json_decode(file_get_contents('php://input'), true);
    if (!is_array($p)) {
        hosp_resp(400, ['success' => false, 'error' => 'Datos inválidos']);
    }
    $accion = (string)($p['accion'] ?? '');

    if ($accion === 'guardar_cama') {
        if ($rol !== 'administrador') {
            hosp_resp(403, ['success' => false, 'error' => 'Solo el administrador puede configurar las camas']);
        }
        $id = (int)($p['id'] ?? 0);
        if ($id > 0 && empty($p['activa']) && Hospitalizacion::camaOcupada($conn, $id)) {
            hosp_resp(409, ['success' => false, 'error' => 'No se puede desactivar una cama con un paciente dentro']);
        }
        $nuevoId = Hospitalizacion::guardarCama($conn, $p, $id);
        hosp_resp(200, ['success' => true, 'id' => $nuevoId]);
    }

    if (in_array($accion, ['indicar', 'indicar_alta'], true)) {
        if (!$puedeIndicar) {
            hosp_resp(403, ['success' => false, 'error' => 'Solo el médico puede indicar la hospitalización o el alta']);
        }
        if ($accion === 'indicar') {
            $id = Hospitalizacion::indicar($conn, (int)($p['paciente_id'] ?? 0), $medicoSesionId ?: ((int)($p['medico_id'] ?? 0) ?: null), (int)($p['consulta_id'] ?? 0) ?: null,
                (string)($p['diagnostico'] ?? ''), (string)($p['prioridad'] ?? 'programada'), (string)($p['tipo_cama'] ?? ''), (string)($p['motivo'] ?? ''));
            hosp_resp(200, ['success' => true, 'id' => $id]);
        }
        Hospitalizacion::indicarAlta($conn, (int)($p['hospitalizacion_id'] ?? 0), $medicoSesionId ?: null, (string)($p['diagnostico_egreso'] ?? ''), (string)($p['indicaciones'] ?? ''), (string)($p['tipo_egreso'] ?? 'alta'), (string)($p['condicion_egreso'] ?? ''), (string)($p['destino'] ?? ''));
        hosp_resp(200, ['success' => true]);
    }
    if ($accion === 'indicar_desde_operacion') {
        if (!$puedeIndicar) {
            hosp_resp(403, ['success' => false, 'error' => 'Solo el médico de la operación indica la hospitalización']);
        }
        $id = HospitalizacionOperaciones::indicarDesdeOperacion($conn, (int)($p['detalle_id'] ?? 0), $rol === 'medico' ? (int)$medicoSesionId : 0, (string)($p['prioridad'] ?? 'programada'), (string)($p['tipo_cama'] ?? ''), (string)($p['motivo'] ?? ''));
        hosp_resp(200, ['success' => true, 'id' => $id]);
    }
    if (in_array($accion, ['emitir_consentimiento', 'anular_consentimiento', 'registrar_decision_consentimiento'], true)) {
        $actor = HospitalizacionActor::resolver($conn, $usuario, $rol, $medicoSesionId);
        $quien = trim($actor['nombre'] . ($actor['colegiatura'] !== '' ? ' · ' . $actor['colegiatura'] : '') . ' (' . $rol . ')');
        if ($accion === 'registrar_decision_consentimiento') {
            if (!in_array($rol, ['administrador', 'medico', 'enfermero'], true)) {
                hosp_resp(403, ['success' => false, 'error' => 'No autorizado']);
            }
            HospitalizacionConsentimientos::registrarDecision($conn, (int)($p['consentimiento_id'] ?? 0), (string)($p['decision'] ?? ''), (string)($p['firma_tipo'] ?? ''), (string)($p['motivo'] ?? ''), $quien);
            hosp_resp(200, ['success' => true]);
        }
        if (!$puedeIndicar) {
            hosp_resp(403, ['success' => false, 'error' => 'Solo el médico responsable emite o anula el consentimiento']);
        }
        if ($accion === 'anular_consentimiento') {
            HospitalizacionConsentimientos::anular($conn, (int)($p['consentimiento_id'] ?? 0), (string)($p['motivo'] ?? ''), $quien);
            hosp_resp(200, ['success' => true]);
        }
        hosp_resp(200, ['success' => true, 'id' => HospitalizacionConsentimientos::emitir($conn, (int)($p['hospitalizacion_id'] ?? 0), (array)($p['consentimiento'] ?? []), $actor)]);
    }
    if (in_array($accion, ['indicar_medicamento', 'suspender_medicamento'], true)) {
        if (!$puedeIndicar) {
            hosp_resp(403, ['success' => false, 'error' => 'Solo el médico indica o suspende medicamentos']);
        }
        if ($accion === 'suspender_medicamento') {
            HospitalizacionMedicacion::suspender($conn, (int)($p['medicamento_id'] ?? 0), (string)($p['motivo'] ?? ''));
            hosp_resp(200, ['success' => true]);
        }
        $actor = HospitalizacionActor::resolver($conn, $usuario, $rol, $medicoSesionId);
        hosp_resp(200, ['success' => true, 'id' => HospitalizacionMedicacion::indicar($conn, (int)($p['hospitalizacion_id'] ?? 0), (array)($p['medicamento'] ?? []), $actor)]);
    }
    if (in_array($accion, ['registrar_administracion', 'registrar_nota', 'anular_nota'], true)) {
        if (!in_array($rol, ['administrador', 'enfermero'], true)) {
            hosp_resp(403, ['success' => false, 'error' => 'Solo enfermería registra las dosis y las notas de enfermería']);
        }
        $actor = HospitalizacionActor::resolver($conn, $usuario, $rol, $medicoSesionId);
        if ($accion === 'registrar_administracion') {
            hosp_resp(200, ['success' => true, 'id' => HospitalizacionMedicacion::registrarAdministracion($conn, (int)($p['medicamento_id'] ?? 0), (string)($p['programada_en'] ?? ''), (string)($p['estado'] ?? ''), (string)($p['observacion'] ?? ''), $actor)]);
        }
        if ($accion === 'anular_nota') {
            HospitalizacionNotas::anular($conn, (int)($p['nota_id'] ?? 0), (string)($p['motivo'] ?? ''));
            hosp_resp(200, ['success' => true]);
        }
        hosp_resp(200, ['success' => true, 'id' => HospitalizacionNotas::registrar($conn, (int)($p['hospitalizacion_id'] ?? 0), (string)($p['tipo'] ?? 'evolucion'), (string)($p['texto'] ?? ''), (string)($p['forma_ingreso'] ?? ''), $actor, isset($p['registrado_en']) ? (string)$p['registrado_en'] : null)]);
    }
    if ($accion === 'guardar_epicrisis') {
        if (!$puedeIndicar) {
            hosp_resp(403, ['success' => false, 'error' => 'Solo el médico tratante elabora la epicrisis']);
        }
        $actor = HospitalizacionActor::resolver($conn, $usuario, $rol, $medicoSesionId);
        $id = HospitalizacionEgreso::guardarEpicrisis($conn, (int)($p['hospitalizacion_id'] ?? 0), (array)($p['epicrisis'] ?? []), $actor);
        hosp_resp(200, ['success' => true, 'id' => $id]);
    }
    if ($accion === 'registrar_fuga') {
        if (!$puedeOperar || $rol === 'recepcionista') {
            hosp_resp(403, ['success' => false, 'error' => 'Solo enfermería o administración registran una fuga']);
        }
        HospitalizacionEgreso::registrarFuga($conn, (int)($p['hospitalizacion_id'] ?? 0), (string)($p['observacion'] ?? ''), $usuarioId);
        hosp_resp(200, ['success' => true]);
    }
    if (in_array($accion, ['registrar_evolucion', 'anular_evolucion'], true)) {
        if (!$puedeIndicar) {
            hosp_resp(403, ['success' => false, 'error' => 'Solo el médico registra la evolución']);
        }
        if ($accion === 'anular_evolucion') {
            HospitalizacionEvoluciones::anular($conn, (int)($p['evolucion_id'] ?? 0), (string)($p['motivo'] ?? ''));
            hosp_resp(200, ['success' => true]);
        }
        $actor = HospitalizacionActor::resolver($conn, $usuario, $rol, $medicoSesionId);
        $id = HospitalizacionEvoluciones::registrar($conn, (int)($p['hospitalizacion_id'] ?? 0), (array)($p['evolucion'] ?? []), $actor, isset($p['registrado_en']) ? (string)$p['registrado_en'] : null);
        hosp_resp(200, ['success' => true, 'id' => $id]);
    }
    // La hoja de control la registra enfermería; el médico también puede registrar, corregir (anular) e indicar la frecuencia y la dieta.
    if (in_array($accion, ['registrar_control', 'anular_control', 'indicar_controles'], true)) {
        if ($accion === 'indicar_controles') {
            if (!$puedeIndicar) {
                hosp_resp(403, ['success' => false, 'error' => 'Solo el médico indica la frecuencia de controles y la dieta']);
            }
            HospitalizacionControles::indicar($conn, (int)($p['hospitalizacion_id'] ?? 0), (int)($p['frecuencia_h'] ?? 0), (string)($p['dieta'] ?? ''));
            hosp_resp(200, ['success' => true]);
        }
        if ($accion === 'anular_control') {
            HospitalizacionControles::anular($conn, (int)($p['control_id'] ?? 0), (string)($p['motivo'] ?? ''));
            hosp_resp(200, ['success' => true]);
        }
        $id = HospitalizacionControles::registrar($conn, (int)($p['hospitalizacion_id'] ?? 0), (array)($p['control'] ?? []), $usuarioId, isset($p['registrado_en']) ? (string)$p['registrado_en'] : null, HospitalizacionActor::resolver($conn, $usuario, $rol, $medicoSesionId));
        hosp_resp(200, ['success' => true, 'id' => $id]);
    }
    if ($accion === 'cancelar_indicacion' && $puedeIndicar) {
        Hospitalizacion::cancelarIndicacion($conn, (int)($p['hospitalizacion_id'] ?? 0));
        hosp_resp(200, ['success' => true]);
    }
    if (!$puedeOperar) {
        hosp_resp(403, ['success' => false, 'error' => 'No autorizado']);
    }
    if ($accion === 'cancelar_indicacion') {
        Hospitalizacion::cancelarIndicacion($conn, (int)($p['hospitalizacion_id'] ?? 0));
        hosp_resp(200, ['success' => true]);
    }
    if ($accion === 'asignar_cama') {
        Hospitalizacion::asignarCama($conn, (int)($p['hospitalizacion_id'] ?? 0), (int)($p['cama_id'] ?? 0), $usuarioId);
        hosp_resp(200, ['success' => true]);
    }
    if ($accion === 'agregar_cargo') {
        $id = Hospitalizacion::agregarCargo($conn, (int)($p['hospitalizacion_id'] ?? 0), (string)($p['descripcion'] ?? ''), (int)($p['cantidad'] ?? 1), $p['precio_unitario'] ?? 0, $usuarioId);
        hosp_resp(200, ['success' => true, 'id' => $id]);
    }
    if ($accion === 'eliminar_cargo' || $accion === 'marcar_cotizado') {
        if (!$puedeCobrar) {
            hosp_resp(403, ['success' => false, 'error' => 'Solo administración y recepción pueden hacerlo']);
        }
        if ($accion === 'eliminar_cargo') {
            Hospitalizacion::eliminarCargo($conn, (int)($p['cargo_id'] ?? 0));
            hosp_resp(200, ['success' => true]);
        }
        $n = Hospitalizacion::marcarCotizado($conn, (int)($p['hospitalizacion_id'] ?? 0), (array)($p['cargo_ids'] ?? []), (int)($p['cotizacion_id'] ?? 0));
        hosp_resp(200, ['success' => true, 'marcados' => $n]);
    }
    if ($accion === 'ingresar') {
        $id = Hospitalizacion::ingresar($conn, (int)($p['paciente_id'] ?? 0), (int)($p['cama_id'] ?? 0), (int)($p['medico_id'] ?? 0) ?: null, (string)($p['motivo'] ?? ''), $usuarioId);
        hosp_resp(200, ['success' => true, 'id' => $id]);
    }
    if ($accion === 'trasladar') {
        Hospitalizacion::trasladar($conn, (int)($p['hospitalizacion_id'] ?? 0), (int)($p['cama_id'] ?? 0));
        hosp_resp(200, ['success' => true]);
    }
    if ($accion === 'alta') {
        $hid = (int)($p['hospitalizacion_id'] ?? 0);
        $directo = $rol === 'administrador' && !empty($p['directo']);
        // Saldos pendientes: no bloquean, pero hay que confirmarlos (queda constancia en la hospitalización).
        $saldos = Hospitalizacion::revisarSaldos($conn, $hid);
        if ($saldos['hay_pendientes'] && empty($p['confirmar_saldos'])) {
            hosp_resp(409, ['success' => false, 'error' => 'Hay saldos pendientes', 'requiere_confirmar_saldos' => true, 'saldos' => $saldos]);
        }
        Hospitalizacion::darAlta($conn, $hid, (string)($p['observacion'] ?? ''), $usuarioId, $directo, (bool)$saldos['hay_pendientes']);
        hosp_resp(200, ['success' => true]);
    }
    hosp_resp(400, ['success' => false, 'error' => 'Acción desconocida']);
} catch (InvalidArgumentException $e) {
    hosp_resp(400, ['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('api_hospitalizacion: ' . $e->getMessage());
    hosp_resp(500, ['success' => false, 'error' => 'Error interno']);
}
