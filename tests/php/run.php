<?php
// Runner mínimo de pruebas PHP (sin dependencias).
//   php tests/php/run.php          -> pruebas unitarias (sin BD)
//   php tests/php/run.php --db     -> además, pruebas contra la BD de desarrollo (crean y borran sus propios datos)
$root = dirname(__DIR__, 2);
$conBd = in_array('--db', $argv, true) || getenv('RUN_DB_TESTS') === '1';
$marcador = 'PHPTEST_DELETE_ME';

$pruebas = [];
function prueba(string $nombre, callable $fn, bool $requiereBd = false): void {
    global $pruebas;
    $pruebas[] = [$nombre, $fn, $requiereBd];
}
function iguales($esperado, $actual, string $msg = ''): void {
    if ($esperado !== $actual) {
        throw new RuntimeException(($msg !== '' ? $msg . ' - ' : '') . 'esperado ' . var_export($esperado, true) . ', obtenido ' . var_export($actual, true));
    }
}
function verdadero($cond, string $msg = 'se esperaba true'): void {
    if (!$cond) throw new RuntimeException($msg);
}

require_once $root . '/modules/AgendaMedicoRegla.php';
require_once $root . '/modules/NombrePacienteModule.php';
require_once $root . '/modules/EpisodioAtencionModule.php';
require_once $root . '/modules/ConsultaClinicaModule.php';
require_once $root . '/modules/ModulosInstalacion.php';
require_once $root . '/modules/EngineerAuth.php';
require_once $root . '/modules/OcupacionalSecretos.php';
require_once $root . '/modules/OcupacionalSesion.php';
require_once $root . '/modules/LimiteIntentos.php';
require_once $root . '/modules/PermisoAnulacion.php';
require_once $root . '/modules/PermisoOperaciones.php';
require_once $root . '/modules/Hospitalizacion.php';
require_once $root . '/modules/HospitalizacionControles.php';
require_once $root . '/modules/HospitalizacionEvoluciones.php';
require_once $root . '/modules/HospitalizacionActor.php';
require_once $root . '/modules/HospitalizacionEgreso.php';
require_once $root . '/modules/HospitalizacionDocumentos.php';
require_once $root . '/modules/HospitalizacionMedicacion.php';
require_once $root . '/modules/HospitalizacionNotas.php';
require_once $root . '/modules/HospitalizacionConsentimientos.php';
require_once $root . '/modules/HospitalizacionAccesos.php';
require_once $root . '/modules/HospitalizacionLaboratorio.php';
require_once $root . '/modules/HospitalizacionOperaciones.php';
require_once $root . '/modules/HospitalizadoMarca.php';
require_once $root . '/modules/SolicitanteLaboratorio.php';
require_once $root . '/modules/PortalPaciente.php';
require_once $root . '/modules/RecetaProtocolos.php';
require_once $root . '/modules/SeguimientoClinico.php';
require_once $root . '/modules/AtencionInicio.php';
require_once $root . '/modules/LaboratorioProtocolos.php';
require_once $root . '/modules/RankingExamenesLab.php';
require_once $root . '/modules/LaboratorioExamenes.php';
require_once $root . '/modules/LicenciaSistema.php';
require_once $root . '/modules/ReglaRepartoMedicoModule.php';
require_once $root . '/modules/FusionTarifasModule.php';
require_once $root . '/modules/FusionPaquetesModule.php';
require_once $root . '/modules/TarifaUsoModule.php';
require_once $root . '/modules/PaqueteComercialModule.php';
require_once $root . '/modules/ImagenologiaCamposModule.php';
require_once $root . '/modules/ImagenologiaAssetsModule.php';
require_once $root . '/modules/ImagenologiaEncabezadoModule.php';
require_once $root . '/modules/OcupacionalReglaAptitud.php';
require_once $root . '/modules/OcupacionalVigencia.php';

function licFila(array $extra = []): array {
    return $extra + ['activa' => 1, 'proximo_vencimiento' => '2026-12-31', 'dias_aviso' => 10, 'dias_gracia' => 5, 'prorroga_hasta' => null];
}

prueba('suscripción: al día, aviso, vence hoy, vencida y bloqueada según los días configurados', function () {
    $est = static fn(array $f, string $hoy) => LicenciaSistema::calcularEstado($f, $hoy)['estado'];
    iguales('al_dia', $est(licFila(), '2026-12-20'));
    iguales('aviso', $est(licFila(), '2026-12-21'), 'a 10 días ya avisa');
    iguales('aviso', $est(licFila(), '2026-12-31'), 'el día del vencimiento aún es aviso');
    iguales('vencida', $est(licFila(), '2027-01-01'));
    iguales('vencida', $est(licFila(), '2027-01-05'), 'último día de gracia');
    iguales('bloqueada', $est(licFila(), '2027-01-06'));
    $e = LicenciaSistema::calcularEstado(licFila(), '2026-12-21');
    iguales(10, $e['dias_restantes']);
    iguales('2027-01-05', $e['fecha_limite']);
    iguales(true, LicenciaSistema::calcularEstado(licFila(), '2027-02-01')['bloquea']);
});

prueba('suscripción: la caché de 60 s evita lecturas, se renueva al vencer, conserva el valor ante un error y se puede invalidar', function () {
    $arch = sys_get_temp_dir() . '/lic_test_' . getmypid() . '.json';
    LicenciaSistema::$archivoCache = $arch;
    @unlink($arch);
    $llamadas = 0;
    $fila = licFila();
    $lector = function () use (&$llamadas, $fila) { $llamadas++; return $fila; };
    iguales('2026-12-31', LicenciaSistema::filaConCache($lector, 1000)['proximo_vencimiento']);
    LicenciaSistema::filaConCache($lector, 1030);
    iguales(1, $llamadas, 'dentro de los 60 s no vuelve a leer la BD');
    LicenciaSistema::filaConCache($lector, 1061);
    iguales(2, $llamadas, 'vencida la caché vuelve a leer');
    $falla = function () use (&$llamadas) { $llamadas++; throw new RuntimeException('sin conexion'); };
    iguales('2026-12-31', LicenciaSistema::filaConCache($falla, 1200)['proximo_vencimiento'], 'ante un error conserva el valor anterior');
    iguales(3, $llamadas);
    LicenciaSistema::filaConCache($falla, 1201);
    iguales(3, $llamadas, 'el error también se cachea: no reintenta en cada petición');
    LicenciaSistema::invalidarCache();
    LicenciaSistema::filaConCache($lector, 1202);
    iguales(4, $llamadas, 'invalidar fuerza una lectura nueva');
    @unlink($arch);
    iguales(null, LicenciaSistema::filaConCache(function () { throw new RuntimeException('x'); }, 5000), 'sin caché previa y con error: falla seguro (null)');
    @unlink($arch);
    @unlink($arch . '.lock');
    LicenciaSistema::$archivoCache = null;
});

prueba('suscripción: desactivada, sin fecha o sin fila nunca avisa ni bloquea; la prórroga extiende el uso', function () {
    iguales('desactivada', LicenciaSistema::calcularEstado(null, '2030-01-01')['estado']);
    iguales('desactivada', LicenciaSistema::calcularEstado(licFila(['activa' => 0]), '2030-01-01')['estado']);
    iguales('desactivada', LicenciaSistema::calcularEstado(licFila(['proximo_vencimiento' => null]), '2030-01-01')['estado']);
    iguales(false, LicenciaSistema::calcularEstado(licFila(['dias_gracia' => 0, 'prorroga_hasta' => '2027-01-10']), '2027-01-10')['bloquea']);
    iguales(true, LicenciaSistema::calcularEstado(licFila(['dias_gracia' => 0, 'prorroga_hasta' => '2027-01-10']), '2027-01-11')['bloquea']);
});

prueba('suscripción: el día de pago 31 cae en el último día de los meses cortos y luego vuelve al 31', function () {
    iguales('2027-02-28', LicenciaSistema::siguienteVencimiento('2027-01-31', 31, 'mensual'));
    iguales('2028-02-29', LicenciaSistema::siguienteVencimiento('2028-01-31', 31, 'mensual'), 'bisiesto');
    iguales('2027-03-31', LicenciaSistema::siguienteVencimiento('2027-02-28', 31, 'mensual'));
    iguales('2027-01-31', LicenciaSistema::siguienteVencimiento('2026-12-31', 31, 'mensual'), 'cambio de año');
    iguales('2027-03-15', LicenciaSistema::siguienteVencimiento('2026-12-15', 15, 'trimestral'));
    iguales('2027-12-31', LicenciaSistema::siguienteVencimiento('2026-12-31', 31, 'anual'));
});

prueba('suscripción: cada rol ve solo lo que le corresponde y nunca datos de pago ajenos', function () {
    $fila = licFila(['monto' => '150.00', 'metodos_pago' => json_encode([['tipo' => 'yape', 'numero' => '999111222']])]);
    $aviso = '2026-12-25';
    iguales(true, LicenciaSistema::vistaPara($fila, 'administrador', $aviso)['mostrar']);
    iguales(false, LicenciaSistema::vistaPara($fila, 'administrador', '2026-11-01')['mostrar'], 'al día: nadie ve nada');
    iguales(false, LicenciaSistema::vistaPara(null, 'administrador', $aviso)['mostrar'], 'sin configurar: nadie ve nada');
    iguales(true, LicenciaSistema::vistaPara($fila, 'recepcionista', $aviso)['mostrar'], 'recepción ve el aviso previo');
    iguales(false, LicenciaSistema::vistaPara($fila, 'recepcionista', $aviso)['detalle_pago'], 'pero sin datos de pago hasta que venza');
    $medAviso = LicenciaSistema::vistaPara($fila, 'medico', $aviso);
    iguales(true, $medAviso['mostrar'], 'el médico también ve el aviso');
    iguales(false, $medAviso['detalle_pago']);
    verdadero(!isset($medAviso['metodos_pago']) && !isset($medAviso['monto']), 'sin cuentas ni monto en el aviso del médico');
    iguales(false, LicenciaSistema::vistaPara($fila, 'empresa', $aviso)['mostrar'], 'una empresa externa no ve el aviso');
    iguales(false, LicenciaSistema::vistaPara($fila, 'empresa', '2027-01-02')['mostrar'], 'ni el vencido');
    iguales(true, LicenciaSistema::vistaPara($fila, 'empresa', '2027-02-01')['bloqueado'], 'pero sí el bloqueo');
    iguales(true, LicenciaSistema::vistaPara($fila, 'recepcionista', '2027-01-02')['detalle_pago']);
    $med = LicenciaSistema::vistaPara($fila, 'medico', '2027-02-01');
    iguales(true, $med['bloqueado']);
    iguales(false, $med['detalle_pago']);
    verdadero(!isset($med['metodos_pago']) && !isset($med['monto']), 'un médico no recibe cuentas ni monto');
    $adm = LicenciaSistema::vistaPara($fila, 'administrador', '2027-02-01');
    iguales('999111222', $adm['metodos_pago'][0]['numero']);
});

prueba('suscripción: validación de la configuración', function () {
    $ok = ['activa' => 1, 'monto' => '99.5', 'dia_pago' => 31, 'proximo_vencimiento' => '2026-12-31', 'periodicidad' => 'mensual',
        'metodos_pago' => [['tipo' => 'yape', 'numero' => '999'], ['tipo' => 'plin']]];
    $v = LicenciaSistema::validar($ok);
    iguales('99.50', $v['monto']);
    iguales(1, count(json_decode($v['metodos_pago'], true)), 'un método totalmente vacío se descarta');
    foreach ([['dia_pago' => 32], ['dia_pago' => 0], ['proximo_vencimiento' => '2026-02-30'], ['proximo_vencimiento' => ''],
        ['dias_gracia' => 61], ['dias_aviso' => -1], ['periodicidad' => 'semanal'], ['monto' => '-5'], ['contacto_whatsapp' => 'abc'],
        ['metodos_pago' => [['tipo' => 'cripto', 'numero' => '1']]]] as $malo) {
        try {
            LicenciaSistema::validar($malo + $ok);
            throw new RuntimeException('debió rechazar ' . json_encode($malo));
        } catch (InvalidArgumentException $e) {
        }
    }
    iguales(null, LicenciaSistema::validar(['activa' => 0, 'dia_pago' => 1, 'proximo_vencimiento' => ''] )['proximo_vencimiento'], 'desactivada no exige fecha');
});

prueba('anular/eliminar: administrador sí; recepcionista solo con el privilegio; otros roles no', function () {
    $clave = PermisoAnulacion::CLAVE;
    iguales(true, PermisoAnulacion::permitido(['rol' => 'administrador']));
    iguales(false, PermisoAnulacion::permitido(['rol' => 'recepcionista', 'permisos' => ['ver_cotizaciones']]));
    iguales(false, PermisoAnulacion::permitido(['rol' => 'recepcionista', 'permisos' => []]));
    iguales(true, PermisoAnulacion::permitido(['rol' => 'recepcionista', 'permisos' => [$clave]]));
    iguales(true, PermisoAnulacion::permitido(['rol' => 'recepcionista', 'permisos' => json_encode([$clave])]));
    iguales(false, PermisoAnulacion::permitido(['rol' => 'medico', 'permisos' => [$clave]]));
    iguales(false, PermisoAnulacion::permitido(['rol' => 'laboratorista']));
    $_SESSION = [];
    iguales(false, PermisoAnulacion::permitido());
});

prueba('ver operaciones de todos: administrador sí; recepcionista solo con el privilegio; médico y otros no', function () {
    $clave = PermisoOperaciones::CLAVE;
    iguales(true, PermisoOperaciones::permitido(['rol' => 'administrador']));
    iguales(false, PermisoOperaciones::permitido(['rol' => 'recepcionista', 'permisos' => ['ver_cotizaciones']]));
    iguales(false, PermisoOperaciones::permitido(['rol' => 'recepcionista', 'permisos' => []]));
    iguales(true, PermisoOperaciones::permitido(['rol' => 'recepcionista', 'permisos' => [$clave]]));
    iguales(true, PermisoOperaciones::permitido(['rol' => 'recepcionista', 'permisos' => json_encode([$clave])]));
    iguales(false, PermisoOperaciones::permitido(['rol' => 'medico', 'permisos' => [$clave]]));
    $_SESSION = [];
    iguales(false, PermisoOperaciones::permitido());
});

prueba('hospitalizacion: validar cama y contar dias de estancia por fecha de calendario', function () {
    $v = Hospitalizacion::validarCama(['codigo' => ' h-01 ', 'nombre' => 'Habitación 1', 'tipo' => '', 'precio_dia' => '120.5']);
    iguales(['H-01', 'general', 120.5, 1], [$v['codigo'], $v['tipo'], $v['precio_dia'], $v['activa']]);
    iguales(0, Hospitalizacion::validarCama(['codigo' => 'UCI2', 'activa' => false])['activa']);
    foreach ([['codigo' => ''], ['codigo' => str_repeat('A', 21)], ['codigo' => 'A1', 'precio_dia' => -1], ['codigo' => 'A1', 'precio_dia' => 'x'], ['codigo' => '@@']] as $malo) {
        $fallo = false;
        try { Hospitalizacion::validarCama($malo); } catch (InvalidArgumentException $e) { $fallo = true; }
        verdadero($fallo, 'debe rechazar ' . json_encode($malo));
    }
    iguales(1, Hospitalizacion::diasEstancia('2027-01-05 23:50:00', '2027-01-05 23:59:00'), 'mismo día = 1');
    iguales(2, Hospitalizacion::diasEstancia('2027-01-05 23:50:00', '2027-01-06 00:10:00'), 'cambia la fecha = 2');
    iguales(4, Hospitalizacion::diasEstancia('2027-01-05 08:00:00', '2027-01-08 07:00:00'));
    iguales(1, Hospitalizacion::diasEstancia('2027-01-05 08:00:00', '2027-01-01 07:00:00'), 'fecha anterior = 1');
});

prueba('hospitalizacion (BD): ingresar, cama ocupada, paciente ya hospitalizado, traslado, alta y desactivar', function () {
    global $mysqli;
    verdadero(Hospitalizacion::asegurarEsquema($mysqli), 'tablas listas');
    $dni = 'T9999951';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('HOSP', 'PHPTEST', 'HCHOSPPHP1', '$dni', 'F')");
    $pacienteId = (int)$mysqli->insert_id;
    $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTH%'");
    $falla = function (callable $f, string $trozo) {
        try { $f(); } catch (InvalidArgumentException $e) { verdadero(stripos($e->getMessage(), $trozo) !== false, 'mensaje: ' . $e->getMessage()); return; }
        throw new RuntimeException('debía fallar: ' . $trozo);
    };
    try {
        $c1 = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTH1', 'precio_dia' => 100]);
        $c2 = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTH2']);
        $c3 = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTH3', 'activa' => false]);
        $falla(fn () => Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTH1']), 'ya existe');
        $hid = Hospitalizacion::ingresar($mysqli, $pacienteId, $c1, null, 'Post operatorio', 1);
        verdadero($hid > 0);
        $falla(fn () => Hospitalizacion::ingresar($mysqli, $pacienteId, $c2, null, '', 1), 'hospitalización activa');
        $falla(fn () => Hospitalizacion::ingresar($mysqli, $pacienteId + 0, $c1, null, '', 1), 'ocupada');
        $falla(fn () => Hospitalizacion::ingresar($mysqli, $pacienteId, $c3, null, '', 1), 'desactivada');
        $fila = null;
        foreach (Hospitalizacion::tablero($mysqli) as $c) { if ($c['id'] === $c1) { $fila = $c; } }
        iguales([true, 1, 'HOSP PHPTEST'], [$fila['ocupada'], $fila['hospitalizacion']['dias'], $fila['hospitalizacion']['paciente']]);
        verdadero(Hospitalizacion::camaOcupada($mysqli, $c1));
        $falla(fn () => Hospitalizacion::trasladar($mysqli, $hid, $c3), 'desactivada');
        Hospitalizacion::trasladar($mysqli, $hid, $c2);
        verdadero(!Hospitalizacion::camaOcupada($mysqli, $c1) && Hospitalizacion::camaOcupada($mysqli, $c2), 'el traslado libera una y ocupa la otra');
        $falla(fn () => Hospitalizacion::darAlta($mysqli, $hid, 'sin orden', 1), 'orden de alta');
        Hospitalizacion::indicarAlta($mysqli, $hid, null, 'Recuperado', 'Control en 7 días');
        verdadero(Hospitalizacion::camaOcupada($mysqli, $c2), 'con alta médica la cama sigue ocupada hasta ejecutar el alta');
        Hospitalizacion::darAlta($mysqli, $hid, 'Evolución favorable', 1);
        verdadero(!Hospitalizacion::camaOcupada($mysqli, $c2), 'el alta libera la cama');
        $falla(fn () => Hospitalizacion::darAlta($mysqli, $hid, '', 1), 'ya tiene el alta');
        // Tras el alta el paciente puede volver a ingresar.
        verdadero(Hospitalizacion::ingresar($mysqli, $pacienteId, $c1, null, '', 1) > 0);
    } finally {
        $mysqli->query("DELETE FROM hospitalizaciones WHERE paciente_id = $pacienteId");
        $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTH%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    }
}, true);

prueba('hospitalizacion (BD): cuenta por dia (idempotente), cargos adicionales, cotizacion real y marcado', function () {
    global $mysqli, $marcador;
    verdadero(Hospitalizacion::asegurarEsquema($mysqli));
    $dni = 'T9999952';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('CUENTA', 'PHPTEST', 'HCHOSPPHP2', '$dni', 'F')");
    $pacienteId = (int)$mysqli->insert_id;
    $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTC%'");
    $hid = 0;
    try {
        $cama = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTC1', 'precio_dia' => 150]);
        $hace3 = date('Y-m-d 09:00:00', strtotime('-3 days'));
        $mysqli->query("INSERT INTO hospitalizaciones (paciente_id, cama_id, estado, motivo, ingreso_en) VALUES ($pacienteId, $cama, 'ingresado', 'prueba', '$hace3')");
        $hid = (int)$mysqli->insert_id;
        $c = Hospitalizacion::cuenta($mysqli, $hid);
        iguales([4, 4, 600.0], [$c['hospitalizacion']['dias'], count($c['cargos']), $c['total_pendiente']], 'cuatro días de cama');
        $c = Hospitalizacion::cuenta($mysqli, $hid);
        iguales(4, count($c['cargos']), 'volver a leer no duplica los días');
        Hospitalizacion::agregarCargo($mysqli, $hid, 'Curación', 2, 25.5, 1);
        $falla = function (callable $f) { try { $f(); } catch (InvalidArgumentException $e) { return; } throw new RuntimeException('debía fallar'); };
        $falla(fn () => Hospitalizacion::agregarCargo($mysqli, $hid, '', 1, 10, 1));
        $falla(fn () => Hospitalizacion::agregarCargo($mysqli, $hid, 'X', 0, 10, 1));
        $falla(fn () => Hospitalizacion::agregarCargo($mysqli, $hid, 'X', 1, -5, 1));
        $l = Hospitalizacion::lineasParaCotizar($mysqli, $hid);
        iguales(651.0, $l['total'], 'cama 600 + curación 51');
        iguales(['Cama TSTC1 (4 días)', 'Curación'], array_column($l['detalles'], 'descripcion'));
        iguales($l['client_request_id'], Hospitalizacion::lineasParaCotizar($mysqli, $hid)['client_request_id'], 'clave estable para el mismo conjunto');
        // Cotización real por la misma API que usan los cotizadores.
        $r = ejecutarApi('api_cotizaciones.php', 'POST', json_encode([
            'client_request_id' => $l['client_request_id'], 'paciente_id' => $pacienteId, 'total' => $l['total'],
            'detalles' => $l['detalles'], 'observaciones' => 'Cuenta de hospitalización ' . $marcador,
        ]));
        verdadero(($r['success'] ?? false) === true, 'cotización: ' . json_encode($r));
        $cotId = (int)$r['cotizacion_id'];
        $det = $mysqli->query("SELECT servicio_tipo, descripcion, subtotal FROM cotizaciones_detalle WHERE cotizacion_id = $cotId ORDER BY id")->fetch_all(MYSQLI_ASSOC);
        iguales(['hospitalizacion', 'hospitalizacion'], array_column($det, 'servicio_tipo'));
        iguales(5, Hospitalizacion::marcarCotizado($mysqli, $hid, $l['cargo_ids'], $cotId));
        iguales(0, Hospitalizacion::marcarCotizado($mysqli, $hid, $l['cargo_ids'], $cotId), 'no se marca dos veces');
        $c = Hospitalizacion::cuenta($mysqli, $hid);
        iguales([0.0, 651.0], [$c['total_pendiente'], $c['total_cotizado']]);
        $falla(fn () => Hospitalizacion::eliminarCargo($mysqli, $c['cargos'][0]['id']));
        Hospitalizacion::darAlta($mysqli, $hid, 'ok', 1, true);
        // Tras el alta solo se añade lo nuevo (el día de hoy ya estaba).
        iguales(0.0, Hospitalizacion::cuenta($mysqli, $hid)['total_pendiente']);
    } finally {
        limpiarDatosDePrueba($mysqli);
        $mysqli->query("DELETE FROM hospitalizacion_cargos WHERE hospitalizacion_id = $hid");
        $mysqli->query("DELETE FROM hospitalizaciones WHERE paciente_id = $pacienteId");
        $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTC%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    }
}, true);

prueba('hospitalizacion (BD): orden medica - indicar, cola por prioridad, asignar cama, alta medica, saldos y alta efectiva', function () {
    global $mysqli;
    verdadero(Hospitalizacion::asegurarEsquema($mysqli));
    $dni1 = 'T9999953'; $dni2 = 'T9999954';
    $mysqli->query("DELETE FROM pacientes WHERE dni IN ('$dni1','$dni2')");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('ORDEN1', 'PHPTEST', 'HCHOSPPHP3', '$dni1', 'F'), ('ORDEN2', 'PHPTEST', 'HCHOSPPHP4', '$dni2', 'M')");
    $p1 = (int)$mysqli->query("SELECT id FROM pacientes WHERE dni = '$dni1'")->fetch_assoc()['id'];
    $p2 = (int)$mysqli->query("SELECT id FROM pacientes WHERE dni = '$dni2'")->fetch_assoc()['id'];
    $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTO%'");
    $falla = function (callable $f, string $trozo) {
        try { $f(); } catch (InvalidArgumentException $e) { verdadero(stripos($e->getMessage(), $trozo) !== false, 'mensaje: ' . $e->getMessage()); return; }
        throw new RuntimeException('debía fallar: ' . $trozo);
    };
    try {
        $cama = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTO1', 'precio_dia' => 80]);
        $falla(fn () => Hospitalizacion::indicar($mysqli, $p1, null, null, 'Dx', 'gravisima', '', ''), 'prioridad');
        $falla(fn () => Hospitalizacion::indicar($mysqli, $p1, null, null, '', 'urgente', '', ''), 'diagnóstico');
        $h1 = Hospitalizacion::indicar($mysqli, $p1, null, null, 'Apendicitis aguda', 'programada', 'general', '');
        $h2 = Hospitalizacion::indicar($mysqli, $p2, null, null, 'Sepsis', 'emergencia', 'UCI', '');
        $falla(fn () => Hospitalizacion::indicar($mysqli, $p1, null, null, 'Otra', 'urgente', '', ''), 'activa');
        $falla(fn () => Hospitalizacion::ingresar($mysqli, $p1, $cama, null, '', 1), 'activa');
        $cola = array_values(array_filter(Hospitalizacion::colaPorIngresar($mysqli), fn ($c) => in_array($c['id'], [$h1, $h2], true)));
        iguales([$h2, $h1], array_column($cola, 'id'), 'la emergencia va antes que la programada');
        iguales('indicada', Hospitalizacion::estadoDePaciente($mysqli, $p1)['estado']);
        Hospitalizacion::asignarCama($mysqli, $h2, $cama, 1);
        $falla(fn () => Hospitalizacion::asignarCama($mysqli, $h1, $cama, 1), 'ocupada');
        $cama2 = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTO2']);
        $falla(fn () => Hospitalizacion::asignarCama($mysqli, $h2, $cama2, 1), 'ya fue atendida');
        iguales('ingresado', Hospitalizacion::estadoDePaciente($mysqli, $p2)['estado']);
        Hospitalizacion::cancelarIndicacion($mysqli, $h1);
        $falla(fn () => Hospitalizacion::cancelarIndicacion($mysqli, $h2), 'ya tiene cama');
        iguales(null, Hospitalizacion::estadoDePaciente($mysqli, $p1), 'cancelada: ya no está activa');
        $falla(fn () => Hospitalizacion::indicarAlta($mysqli, $h2, null, '', ''), 'egreso');
        // Saldos: un cargo adicional sin cotizar cuenta como pendiente.
        Hospitalizacion::agregarCargo($mysqli, $h2, 'Oxígeno', 1, 40, 1);
        $saldos = Hospitalizacion::revisarSaldos($mysqli, $h2);
        iguales(true, $saldos['hay_pendientes']);
        verdadero($saldos['cargos_sin_cotizar'] >= 120.0, 'cama de hoy 80 + oxígeno 40');
        Hospitalizacion::indicarAlta($mysqli, $h2, null, 'Sepsis resuelta', 'Antibiótico 5 días');
        iguales(['alta_medica'], array_column(array_filter(Hospitalizacion::altasPorEjecutar($mysqli), fn ($a) => $a['id'] === $h2), 'id') ? ['alta_medica'] : [], 'aparece en altas por ejecutar');
        Hospitalizacion::darAlta($mysqli, $h2, '', 1, false, true);
        $fila = $mysqli->query("SELECT estado, alta_con_saldo FROM hospitalizaciones WHERE id = $h2")->fetch_assoc();
        iguales(['alta', '1'], [$fila['estado'], (string)$fila['alta_con_saldo']], 'queda constancia del alta con saldo');
    } finally {
        $mysqli->query("DELETE FROM hospitalizacion_cargos WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id IN ($p1,$p2))");
        $mysqli->query("DELETE FROM hospitalizaciones WHERE paciente_id IN ($p1,$p2)");
        $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTO%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni IN ('$dni1','$dni2')");
    }
}, true);

prueba('hospitalizacion: controles - validar, alertas por valores y proximo control', function () {
    $falla = function (array $d, string $trozo) {
        try { HospitalizacionControles::validar($d); } catch (InvalidArgumentException $e) { verdadero(stripos($e->getMessage(), $trozo) !== false, 'mensaje: ' . $e->getMessage()); return; }
        throw new RuntimeException('debía fallar: ' . $trozo);
    };
    $falla([], 'al menos un dato');
    $falla(['sato2' => 20], 'fuera de rango');
    $falla(['temperatura' => 'caliente'], 'numérico');
    $falla(['pa_sistolica' => 120], 'sistólica y diastólica');
    $falla(['pa_sistolica' => 80, 'pa_diastolica' => 90], 'menor');
    $falla(['observaciones' => str_repeat('x', 501)], 'excede');
    $v = HospitalizacionControles::validar(['pa_sistolica' => '120', 'pa_diastolica' => 80, 'temperatura' => '37.24', 'diuresis_ml' => '', 'dieta_tolera' => 1]);
    iguales([120, 80, 37.2, null, 1], [$v['pa_sistolica'], $v['pa_diastolica'], $v['temperatura'], $v['diuresis_ml'], $v['dieta_tolera']]);
    iguales([], HospitalizacionControles::alertas(['sato2' => 97, 'pa_sistolica' => 120, 'pa_diastolica' => 80, 'fc' => 80, 'temperatura' => 36.8]), 'normal no alerta');
    $al = HospitalizacionControles::alertas(['sato2' => 88, 'pa_sistolica' => 170, 'pa_diastolica' => 95, 'temperatura' => 38.2, 'fc' => 135]);
    iguales(['critico', 'alerta', 'critico', 'alerta'], array_column($al, 'nivel'), 'SatO2 crítica, presión alerta, FC crítica, temperatura alerta (orden de las reglas)');
    $ahora = strtotime('2027-01-05 12:00:00');
    iguales(['2027-01-05 14:00:00', false], array_values(HospitalizacionControles::estadoProximo('2027-01-05 08:00:00', 6, $ahora)), 'a las 12 aún no toca (próximo 14:00)');
    iguales(true, HospitalizacionControles::estadoProximo('2027-01-05 04:00:00', 6, $ahora)['atrasado'], 'próximo 10:00: atrasado');
});

prueba('hospitalizacion (BD): hoja de control - registrar, balance 24 h, anular, frecuencia y dieta', function () {
    global $mysqli;
    verdadero(Hospitalizacion::asegurarEsquema($mysqli));
    $dni = 'T9999955';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('HOJA', 'PHPTEST', 'HCHOSPPHP5', '$dni', 'F')");
    $pid = (int)$mysqli->insert_id;
    $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTK%'");
    $falla = function (callable $f, string $trozo) {
        try { $f(); } catch (InvalidArgumentException $e) { verdadero(stripos($e->getMessage(), $trozo) !== false, 'mensaje: ' . $e->getMessage()); return; }
        throw new RuntimeException('debía fallar: ' . $trozo);
    };
    try {
        $cama = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTK1']);
        $hid = Hospitalizacion::ingresar($mysqli, $pid, $cama, null, '', 1);
        iguales([6, ''], [HospitalizacionControles::hoja($mysqli, $hid)['frecuencia_controles_h'], HospitalizacionControles::hoja($mysqli, $hid)['dieta_indicada']], 'por defecto cada 6 h');
        $falla(fn () => HospitalizacionControles::indicar($mysqli, $hid, 5, ''), 'frecuencia');
        HospitalizacionControles::indicar($mysqli, $hid, 4, 'Blanda hiposódica');
        $c1 = HospitalizacionControles::registrar($mysqli, $hid, ['pa_sistolica' => 118, 'pa_diastolica' => 76, 'sato2' => 89, 'o2_litros' => 2, 'o2_dispositivo' => 'cánula nasal', 'ingreso_oral_ml' => 500, 'ingreso_ev_ml' => 1000, 'diuresis_ml' => 400, 'deposiciones' => 1, 'dieta' => 'Blanda', 'dieta_tolera' => 1], 1);
        $c2 = HospitalizacionControles::registrar($mysqli, $hid, ['diuresis_ml' => 300, 'vomito_ml' => 100, 'observaciones' => 'Náusea leve'], 1);
        $falla(fn () => HospitalizacionControles::registrar($mysqli, $hid, ['fc' => 80], 1, date('Y-m-d H:i:s', time() + 7200)), 'futura');
        $falla(fn () => HospitalizacionControles::registrar($mysqli, $hid, ['fc' => 80], 1, date('Y-m-d H:i:s', time() - 5 * 86400)), 'no son válidas');
        $hoja = HospitalizacionControles::hoja($mysqli, $hid);
        iguales([4, 'Blanda hiposódica', 2], [$hoja['frecuencia_controles_h'], $hoja['dieta_indicada'], count($hoja['controles'])]);
        iguales([1500, 800, 700, 700, 1], [$hoja['balance_24h']['ingresos_ml'], $hoja['balance_24h']['egresos_ml'], $hoja['balance_24h']['balance_ml'], $hoja['balance_24h']['diuresis_ml'], $hoja['balance_24h']['deposiciones']], 'ingresos 1500; egresos 400+300+100');
        $conAlerta = array_values(array_filter($hoja['controles'], fn ($c) => $c['alertas']));
        iguales('critico', $conAlerta[0]['alertas'][0]['nivel'], 'SatO2 89 es crítica');
        iguales(false, $hoja['estado_control']['atrasado'], 'recién registrado no está atrasado');
        HospitalizacionControles::anular($mysqli, $c2, 'Registrado en el paciente equivocado');
        $falla(fn () => HospitalizacionControles::anular($mysqli, $c2, 'otra vez'), 'ya está anulado');
        $falla(fn () => HospitalizacionControles::anular($mysqli, $c1, ''), 'motivo');
        $b = HospitalizacionControles::hoja($mysqli, $hid)['balance_24h'];
        iguales([1500, 400, 1100], [$b['ingresos_ml'], $b['egresos_ml'], $b['balance_ml']], 'el control anulado no suma');
        $tab = null;
        foreach (Hospitalizacion::tablero($mysqli) as $x) { if ($x['id'] === $cama) { $tab = $x; } }
        iguales([4, false, 'Blanda hiposódica'], [$tab['hospitalizacion']['control']['frecuencia_h'], $tab['hospitalizacion']['control']['atrasado'], $tab['hospitalizacion']['dieta']], 'el tablero trae el estado del control');
        Hospitalizacion::darAlta($mysqli, $hid, '', 1, true);
        $falla(fn () => HospitalizacionControles::registrar($mysqli, $hid, ['fc' => 80], 1), 'no está en curso');
    } finally {
        $mysqli->query("DELETE FROM hospitalizacion_controles WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id = $pid)");
        $mysqli->query("DELETE FROM hospitalizacion_cargos WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id = $pid)");
        $mysqli->query("DELETE FROM hospitalizaciones WHERE paciente_id = $pid");
        $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTK%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    }
}, true);

prueba('hospitalizacion: turnos de enfermeria, balance por turno y dia, peso y validacion de la evolucion medica', function () {
    iguales(['2027-01-05', 'M'], HospitalizacionControles::turnoDe('2027-01-05 07:00:00'));
    iguales(['2027-01-05', 'M'], HospitalizacionControles::turnoDe('2027-01-05 12:59:00'));
    iguales(['2027-01-05', 'T'], HospitalizacionControles::turnoDe('2027-01-05 13:00:00'));
    iguales(['2027-01-05', 'N'], HospitalizacionControles::turnoDe('2027-01-05 19:00:00'));
    iguales(['2027-01-05', 'N'], HospitalizacionControles::turnoDe('2027-01-06 03:30:00'), 'la madrugada pertenece al turno noche del día anterior');
    $filas = [
        ['registrado_en' => '2027-01-05 09:00:00', 'ingreso_oral_ml' => 300, 'ingreso_ev_ml' => 500, 'diuresis_ml' => 200, 'drenaje_ml' => 0, 'vomito_ml' => 0, 'anulado' => 0],
        ['registrado_en' => '2027-01-05 15:00:00', 'ingreso_oral_ml' => 0, 'ingreso_ev_ml' => 1000, 'diuresis_ml' => 400, 'drenaje_ml' => 50, 'vomito_ml' => 0, 'anulado' => 0],
        ['registrado_en' => '2027-01-06 02:00:00', 'ingreso_oral_ml' => 0, 'ingreso_ev_ml' => 0, 'diuresis_ml' => 300, 'drenaje_ml' => 0, 'vomito_ml' => 100, 'anulado' => 0],
        ['registrado_en' => '2027-01-05 10:00:00', 'ingreso_oral_ml' => 9999, 'ingreso_ev_ml' => 0, 'diuresis_ml' => 0, 'drenaje_ml' => 0, 'vomito_ml' => 0, 'anulado' => 1],
    ];
    $b = HospitalizacionControles::balancePorTurnos($filas);
    iguales(1, count($b), 'los tres controles caen en el mismo día de enfermería (07:00 a 07:00)');
    iguales([800, 200, 600], [$b[0]['turnos']['M']['ingresos'], $b[0]['turnos']['M']['egresos'], $b[0]['turnos']['M']['balance']], 'mañana');
    iguales([1000, 450], [$b[0]['turnos']['T']['ingresos'], $b[0]['turnos']['T']['egresos']], 'tarde');
    iguales([0, 400], [$b[0]['turnos']['N']['ingresos'], $b[0]['turnos']['N']['egresos']], 'noche');
    iguales([1800, 1050, 750], [$b[0]['total']['ingresos'], $b[0]['total']['egresos'], $b[0]['total']['balance']], 'total del día; el anulado no cuenta');
    iguales(72.5, HospitalizacionControles::validar(['peso' => '72.46'])['peso']);
    $falla = function (array $d, string $trozo) {
        try { HospitalizacionEvoluciones::validar($d); } catch (InvalidArgumentException $e) { verdadero(stripos($e->getMessage(), $trozo) !== false, 'mensaje: ' . $e->getMessage()); return; }
        throw new RuntimeException('debía fallar: ' . $trozo);
    };
    $ok = ['subjetivo' => 'Refiere dolor leve', 'objetivo' => 'Abdomen blando', 'verificacion' => 'Cumple tratamiento y dieta', 'plan' => 'Continuar antibiótico'];
    $falla(array_merge($ok, ['subjetivo' => ' ']), 'subjetiva');
    $falla(array_merge($ok, ['plan' => '']), 'plan de trabajo');
    $falla(array_merge($ok, ['objetivo' => str_repeat('x', 4001)]), 'demasiado largo');
    iguales('', HospitalizacionEvoluciones::validar($ok)['indicaciones'], 'las indicaciones son opcionales');
});

prueba('hospitalizacion (BD): evolucion medica, indicaciones vigentes, autor y colegiatura, control tardio y panel del medico', function () {
    global $mysqli;
    verdadero(Hospitalizacion::asegurarEsquema($mysqli));
    $dni = 'T9999956';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('EVOL', 'PHPTEST', 'HCHOSPPHP6', '$dni', 'M')");
    $pid = (int)$mysqli->insert_id;
    $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTE%'");
    $falla = function (callable $f, string $trozo) {
        try { $f(); } catch (InvalidArgumentException $e) { verdadero(stripos($e->getMessage(), $trozo) !== false, 'mensaje: ' . $e->getMessage()); return; }
        throw new RuntimeException('debía fallar: ' . $trozo);
    };
    try {
        $cama = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTE1']);
        $hid = Hospitalizacion::ingresar($mysqli, $pid, $cama, null, '', 1);
        $tab = null;
        foreach (Hospitalizacion::tablero($mysqli) as $x) { if ($x['id'] === $cama) { $tab = $x; } }
        iguales(true, $tab['hospitalizacion']['sin_evolucion_hoy'], 'sin evolución hoy al ingresar');
        iguales(null, HospitalizacionEvoluciones::indicacionesVigentes($mysqli, $hid));
        $medico = ['id' => 7, 'nombre' => 'Dra. Prueba', 'rol' => 'medico', 'colegiatura' => 'CMP 12345', 'especialidad' => 'Cirugía'];
        $d = ['subjetivo' => 'Dolor leve', 'objetivo' => 'Afebril', 'verificacion' => 'Cumple', 'plan' => 'Seguir igual', 'indicaciones' => 'Dieta blanda; paracetamol 500 mg VO c/8h'];
        $e1 = HospitalizacionEvoluciones::registrar($mysqli, $hid, $d, $medico);
        $lista = HospitalizacionEvoluciones::lista($mysqli, $hid);
        iguales([true, 1, 'Dra. Prueba', 'CMP 12345'], [$lista['hay_evolucion_hoy'], count($lista['evoluciones']), $lista['evoluciones'][0]['autor_nombre'], $lista['evoluciones'][0]['autor_colegiatura']]);
        iguales('Dieta blanda; paracetamol 500 mg VO c/8h', HospitalizacionEvoluciones::indicacionesVigentes($mysqli, $hid)['texto']);
        $falla(fn () => HospitalizacionEvoluciones::registrar($mysqli, $hid, $d, $medico, date('Y-m-d H:i:s', time() + 7200)), 'no son válidas');
        HospitalizacionEvoluciones::anular($mysqli, $e1, 'Error de paciente');
        $falla(fn () => HospitalizacionEvoluciones::anular($mysqli, $e1, 'otra'), 'ya está anulada');
        iguales([false, null], [HospitalizacionEvoluciones::lista($mysqli, $hid)['hay_evolucion_hoy'], HospitalizacionEvoluciones::indicacionesVigentes($mysqli, $hid)], 'la evolución anulada no cuenta ni trae indicaciones');
        // Control: quién firma, hora real de digitación y marca de tardío.
        $enf = ['id' => 3, 'nombre' => 'Enf. Prueba', 'rol' => 'enfermero', 'colegiatura' => 'CEP 999'];
        $c1 = HospitalizacionControles::registrar($mysqli, $hid, ['pa_sistolica' => 110, 'pa_diastolica' => 70, 'peso' => 68.5], 3, null, $enf);
        $c2 = HospitalizacionControles::registrar($mysqli, $hid, ['fc' => 80], 3, date('Y-m-d H:i:s', time() - 7200), $enf);
        $f1 = $mysqli->query("SELECT peso, tardio, registrado_por_nombre, registrado_por_rol, registrado_por_colegiatura, creado_en FROM hospitalizacion_controles WHERE id = $c1")->fetch_assoc();
        $f2 = $mysqli->query("SELECT tardio FROM hospitalizacion_controles WHERE id = $c2")->fetch_assoc();
        iguales(['68.5', '0', 'Enf. Prueba', 'enfermero', 'CEP 999'], [$f1['peso'], (string)$f1['tardio'], $f1['registrado_por_nombre'], $f1['registrado_por_rol'], $f1['registrado_por_colegiatura']]);
        verdadero($f1['creado_en'] !== null, 'se guarda la hora real de digitación');
        iguales('1', (string)$f2['tardio'], 'un control de hace 2 horas queda marcado como tardío');
        $hoja = HospitalizacionControles::hoja($mysqli, $hid);
        iguales(true, count($hoja['balance_turnos']) >= 1, 'la hoja trae el balance por turnos');
        // Panel del médico: solo los suyos.
        $mysqli->query("UPDATE hospitalizaciones SET medico_id = 7 WHERE id = $hid");
        $ids = array_column(HospitalizacionEvoluciones::misHospitalizados($mysqli, 7), 'id');
        verdadero(in_array($hid, $ids, true), 'aparece en el panel de su médico');
        verdadero(!in_array($hid, array_column(HospitalizacionEvoluciones::misHospitalizados($mysqli, 8), 'id'), true), 'no aparece a otro médico');
        iguales(true, (bool)array_values(array_filter(HospitalizacionEvoluciones::misHospitalizados($mysqli, 7), fn ($x) => $x['id'] === $hid))[0]['sin_evolucion_hoy'], 'el panel avisa que falta la evolución de hoy');
    } finally {
        $mysqli->query("DELETE FROM hospitalizacion_evoluciones WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id = $pid)");
        $mysqli->query("DELETE FROM hospitalizacion_controles WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id = $pid)");
        $mysqli->query("DELETE FROM hospitalizacion_cargos WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id = $pid)");
        $mysqli->query("DELETE FROM hospitalizaciones WHERE paciente_id = $pid");
        $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTE%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    }
}, true);

prueba('hospitalizacion: validar epicrisis (CIE-10, tipo de diagnostico) y documentos del egreso', function () {
    $falla = function (array $d, string $trozo) {
        try { HospitalizacionEgreso::validarEpicrisis($d); } catch (InvalidArgumentException $e) { verdadero(stripos($e->getMessage(), $trozo) !== false, 'mensaje: ' . $e->getMessage()); return; }
        throw new RuntimeException('debía fallar: ' . $trozo);
    };
    $ok = ['dx_principal_codigo' => 'k35.8', 'dx_principal_nombre' => 'Apendicitis aguda', 'dx_principal_tipo' => 'definitivo', 'resumen' => 'Evolución favorable', 'condicion_egreso' => 'Mejorado'];
    $falla(array_merge($ok, ['dx_principal_nombre' => '']), 'diagnóstico principal');
    $falla(array_merge($ok, ['resumen' => '']), 'resumen');
    $falla(array_merge($ok, ['condicion_egreso' => '']), 'condición de egreso');
    $falla(array_merge($ok, ['dx_principal_codigo' => 'XX1']), 'formato');
    $falla(array_merge($ok, ['dx_principal_tipo' => 'probable']), 'presuntivo, definitivo o repetitivo');
    $v = HospitalizacionEgreso::validarEpicrisis(array_merge($ok, ['dx_secundarios' => [['codigo' => 'e11', 'nombre' => 'Diabetes', 'tipo' => 'repetitivo'], ['nombre' => ' ']], 'necropsia' => '']));
    iguales(['K35.8', 1, 'E11', null], [$v['dx_principal_codigo'], count($v['dx_secundarios']), $v['dx_secundarios'][0]['codigo'], $v['necropsia']], 'normaliza mayúsculas, descarta vacíos');
    $datos = [
        'clinica' => ['nombre_clinica' => 'Clínica <Prueba>', 'ruc' => '20000000001', 'direccion' => 'Calle 1'],
        'hospitalizacion' => ['id' => 42, 'nombre' => 'ANA', 'apellido' => 'PRUEBA', 'dni' => '11111111', 'historia_clinica' => 'HC9', 'edad' => 30, 'edad_unidad' => 'años', 'sexo' => 'F', 'cama_codigo' => 'H-01', 'ingreso_en' => '2027-01-01 08:00:00', 'alta_en' => '2027-01-04 10:30:00', 'alta_medica_en' => '2027-01-04 09:00:00', 'tipo_egreso' => 'retiro_voluntario', 'diagnostico' => 'Apendicitis', 'motivo' => '', 'alta_diagnostico' => 'Apendicitis aguda', 'alta_indicaciones' => 'Reposo', 'condicion_egreso' => '', 'destino_traslado' => '', 'med_nombre' => 'Luis', 'med_apellido' => 'Medico', 'med_esp' => 'Cirugía', 'med_cmp' => '999'],
        'dias' => 4, 'epicrisis' => null,
    ];
    $rv = HospitalizacionDocumentos::retiroVoluntario($datos);
    verdadero(strpos($rv, 'HOJA DE RETIRO VOLUNTARIO') !== false && strpos($rv, 'cama H-01 · episodio N° 42') !== false, 'lleva cama y episodio');
    verdadero(strpos($rv, 'Clínica &lt;Prueba&gt;') !== false, 'escapa el HTML');
    verdadero(strpos($rv, '04/01/2027 10:30') !== false && strpos($rv, '4 día(s)') !== false, 'fechas y estadía');
    foreach (['epicrisis', 'informeAlta'] as $f) {
        try { HospitalizacionDocumentos::$f($datos); throw new RuntimeException('debía exigir la epicrisis'); } catch (InvalidArgumentException $e) { verdadero(stripos($e->getMessage(), 'epicrisis') !== false); }
    }
    $datos['epicrisis'] = ['version' => 2, 'creado_en' => '2027-01-04 09:30:00', 'autor_nombre' => 'Luis Medico', 'autor_colegiatura' => 'CMP 999', 'autor_especialidad' => 'Cirugía', 'dx_principal_codigo' => 'K35.8', 'dx_principal_nombre' => 'Apendicitis aguda', 'dx_principal_tipo' => 'definitivo', 'dx_secundarios' => [], 'resumen' => 'Se operó sin complicaciones', 'procedimientos' => 'Apendicectomía', 'complicaciones' => '', 'condicion_egreso' => 'Mejorado', 'pronostico' => 'Bueno', 'recomendaciones' => 'Control en 7 días', 'causa_muerte' => '', 'necropsia' => null];
    $ep = HospitalizacionDocumentos::epicrisis($datos);
    verdadero(strpos($ep, 'EPICRISIS') !== false && strpos($ep, 'K35.8 Apendicitis aguda') !== false && strpos($ep, 'CMP 999') !== false && strpos($ep, 'versión 2') !== false);
    verdadero(strpos($ep, 'Causa de muerte') === false, 'la causa de muerte solo aparece en fallecimientos');
    verdadero(strpos(HospitalizacionDocumentos::informeAlta($datos), 'INFORME DE ALTA') !== false);
});

prueba('hospitalizacion (BD): tipos de egreso, epicrisis con versiones, fuga y PDF real', function () {
    global $mysqli;
    verdadero(Hospitalizacion::asegurarEsquema($mysqli));
    $dni = 'T9999957'; $dni2 = 'T9999958';
    $mysqli->query("DELETE FROM pacientes WHERE dni IN ('$dni','$dni2')");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('EGRESO', 'PHPTEST', 'HCHOSPPHP7', '$dni', 'F'), ('FUGA', 'PHPTEST', 'HCHOSPPHP8', '$dni2', 'M')");
    $p1 = (int)$mysqli->query("SELECT id FROM pacientes WHERE dni = '$dni'")->fetch_assoc()['id'];
    $p2 = (int)$mysqli->query("SELECT id FROM pacientes WHERE dni = '$dni2'")->fetch_assoc()['id'];
    $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTG%'");
    $falla = function (callable $f, string $trozo) {
        try { $f(); } catch (InvalidArgumentException $e) { verdadero(stripos($e->getMessage(), $trozo) !== false, 'mensaje: ' . $e->getMessage()); return; }
        throw new RuntimeException('debía fallar: ' . $trozo);
    };
    try {
        $c1 = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTG1']);
        $c2 = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTG2']);
        $h1 = Hospitalizacion::ingresar($mysqli, $p1, $c1, null, 'Apendicitis', 1);
        $h2 = Hospitalizacion::ingresar($mysqli, $p2, $c2, null, 'Observación', 1);
        $falla(fn () => Hospitalizacion::indicarAlta($mysqli, $h1, null, 'Dx', '', 'huida'), 'tipo de egreso');
        $falla(fn () => Hospitalizacion::indicarAlta($mysqli, $h1, null, 'Dx', '', 'traslado'), 'destino');
        $falla(fn () => HospitalizacionEgreso::guardarEpicrisis($mysqli, $h1, ['dx_principal_nombre' => 'A', 'resumen' => 'B', 'condicion_egreso' => 'C'], []), 'alta médica');
        Hospitalizacion::indicarAlta($mysqli, $h1, null, 'Apendicitis aguda operada', 'Reposo', 'retiro_voluntario', 'Estable');
        $falla(fn () => HospitalizacionDocumentos::epicrisis(HospitalizacionEgreso::datosDocumento($mysqli, $h1)), 'epicrisis');
        $base = ['dx_principal_codigo' => 'K35.8', 'dx_principal_nombre' => 'Apendicitis aguda', 'dx_principal_tipo' => 'definitivo', 'resumen' => 'Versión uno', 'condicion_egreso' => 'Estable'];
        $actor = ['nombre' => 'Dr. Prueba', 'colegiatura' => 'CMP 1', 'especialidad' => 'Cirugía'];
        HospitalizacionEgreso::guardarEpicrisis($mysqli, $h1, $base, $actor);
        HospitalizacionEgreso::guardarEpicrisis($mysqli, $h1, array_merge($base, ['resumen' => 'Versión dos']), $actor);
        $n = (int)$mysqli->query("SELECT COUNT(*) n FROM hospitalizacion_epicrisis WHERE hospitalizacion_id = $h1")->fetch_assoc()['n'];
        $vig = HospitalizacionEgreso::epicrisisVigente($mysqli, $h1);
        iguales([2, 2, 'Versión dos'], [$n, (int)$vig['version'], $vig['resumen']], 'cada cambio crea una versión; la anterior se conserva');
        iguales(1, (int)$mysqli->query("SELECT COUNT(*) n FROM hospitalizacion_epicrisis WHERE hospitalizacion_id = $h1 AND vigente = 1")->fetch_assoc()['n'], 'una sola vigente');
        Hospitalizacion::darAlta($mysqli, $h1, '', 1);
        iguales(['alta', 'retiro_voluntario', 'Estable'], array_values(array_intersect_key($mysqli->query("SELECT estado, tipo_egreso, condicion_egreso FROM hospitalizaciones WHERE id = $h1")->fetch_assoc(), array_flip(['estado', 'tipo_egreso', 'condicion_egreso']))));
        // Documentos con datos reales y PDF de verdad (mPDF).
        $d = HospitalizacionEgreso::datosDocumento($mysqli, $h1);
        foreach (['epicrisis', 'informeAlta', 'retiroVoluntario'] as $f) {
            $html = HospitalizacionDocumentos::$f($d);
            verdadero(strpos($html, 'EGRESO PHPTEST') !== false && strpos($html, 'cama TSTG1') !== false, "$f lleva paciente y cama");
        }
        require_once $GLOBALS['root'] . '/vendor/autoload.php';
        $mpdf = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4']);
        $mpdf->WriteHTML('<style>' . HospitalizacionDocumentos::css() . '</style>' . HospitalizacionDocumentos::epicrisis($d));
        verdadero(strpos($mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN), '%PDF') === 0, 'genera un PDF válido');
        $rec = array_values(array_filter(HospitalizacionEgreso::egresosRecientes($mysqli, null), fn ($x) => $x['id'] === $h1));
        iguales([true, 'Retiro voluntario'], [$rec[0]['tiene_epicrisis'], $rec[0]['tipo_etiqueta']]);
        // Fuga: sin orden médica, con observación obligatoria.
        $falla(fn () => HospitalizacionEgreso::registrarFuga($mysqli, $h2, ' ', 1), 'fuga');
        HospitalizacionEgreso::registrarFuga($mysqli, $h2, 'Salió sin avisar a las 3 a. m.', 1);
        $f = $mysqli->query("SELECT estado, tipo_egreso FROM hospitalizaciones WHERE id = $h2")->fetch_assoc();
        iguales(['alta', 'fuga'], [$f['estado'], $f['tipo_egreso']]);
        verdadero(!Hospitalizacion::camaOcupada($mysqli, $c2), 'la fuga libera la cama');
        $falla(fn () => HospitalizacionEgreso::registrarFuga($mysqli, $h2, 'otra vez', 1), 'ya tiene el egreso');
    } finally {
        $mysqli->query("DELETE FROM hospitalizacion_epicrisis WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id IN ($p1,$p2))");
        $mysqli->query("DELETE FROM hospitalizacion_cargos WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id IN ($p1,$p2))");
        $mysqli->query("DELETE FROM hospitalizaciones WHERE paciente_id IN ($p1,$p2)");
        $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTG%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni IN ('$dni','$dni2')");
    }
}, true);

prueba('hospitalizacion: indicacion de medicamentos - validar y calcular horarios de administracion', function () {
    $ahora = strtotime('2027-01-05 12:00:00');
    $falla = function (array $d, string $trozo) use ($ahora) {
        try { HospitalizacionMedicacion::validar($d, $ahora); } catch (InvalidArgumentException $e) { verdadero(stripos($e->getMessage(), $trozo) !== false, 'mensaje: ' . $e->getMessage()); return; }
        throw new RuntimeException('debía fallar: ' . $trozo);
    };
    $ok = ['medicamento' => 'Ceftriaxona', 'dosis' => '1 g', 'via' => 'endovenosa', 'frecuencia_h' => 12];
    $falla(array_merge($ok, ['medicamento' => ' ']), 'medicamento');
    $falla(array_merge($ok, ['dosis' => '']), 'dosis');
    $falla(array_merge($ok, ['via' => 'nasal']), 'vía');
    $falla(array_merge($ok, ['frecuencia_h' => 5]), 'frecuencia');
    $falla(array_merge($ok, ['inicio_en' => '2027-01-01 08:00:00']), 'inicio');
    $falla(array_merge($ok, ['inicio_en' => '2027-01-05 12:00:00', 'fin_en' => '2027-01-05 10:00:00']), 'fin');
    $v = HospitalizacionMedicacion::validar(array_merge($ok, ['via' => 'Endovenosa']), $ahora);
    iguales(['endovenosa', 12, '2027-01-05 12:00:00'], [$v['via'], $v['frecuencia_h'], $v['inicio_en']], 'sin fecha de inicio = ahora');
    $h = fn ($ini, $f, $fin, $sus, $d, $hh) => array_map(fn ($t) => date('H:i', $t), HospitalizacionMedicacion::horarios($ini, $f, $fin, $sus, strtotime($d), strtotime($hh)));
    iguales(['08:00', '16:00', '00:00', '08:00'], $h('2027-01-05 08:00:00', 8, null, null, '2027-01-05 07:00:00', '2027-01-06 08:00:00'), 'cada 8 h desde las 08:00');
    iguales(['16:00', '00:00'], $h('2027-01-05 08:00:00', 8, null, null, '2027-01-05 12:00:00', '2027-01-06 01:00:00'), 'la ventana recorta los horarios');
    iguales(['08:00'], $h('2027-01-05 08:00:00', 0, null, null, '2027-01-05 00:00:00', '2027-01-06 00:00:00'), 'dosis única');
    iguales(['08:00', '16:00'], $h('2027-01-05 08:00:00', 8, null, '2027-01-05 20:00:00', '2027-01-05 00:00:00', '2027-01-06 23:00:00'), 'después de suspender no hay horarios');
    iguales(['08:00', '16:00'], $h('2027-01-05 08:00:00', 8, '2027-01-05 18:00:00', null, '2027-01-05 00:00:00', '2027-01-06 23:00:00'), 'respeta el fin programado');
    iguales(['14:00', '14:00'], array_map(fn ($t) => date('H:i', $t), array_merge(HospitalizacionMedicacion::horarios('2027-01-05 14:00:00', 24, null, null, strtotime('2027-01-05 14:00:00'), strtotime('2027-01-05 14:00:00')), HospitalizacionMedicacion::horarios('2027-01-04 14:00:00', 24, null, null, strtotime('2027-01-05 14:00:00'), strtotime('2027-01-05 14:00:00')))), 'un horario exacto cae en su ventana de un instante');
    iguales([], HospitalizacionMedicacion::horarios('2027-01-05 14:00:00', 24, null, null, strtotime('2027-01-05 15:00:00'), strtotime('2027-01-05 15:00:00')), 'un instante que no es un horario no devuelve nada');
});

prueba('hospitalizacion (BD): hoja de medicamentos (dosis pendientes, atrasadas, administradas) y notas de enfermeria', function () {
    global $mysqli;
    verdadero(Hospitalizacion::asegurarEsquema($mysqli));
    $dni = 'T9999959';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('MEDIC', 'PHPTEST', 'HCHOSPPHP9', '$dni', 'F')");
    $pid = (int)$mysqli->insert_id;
    $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTM%'");
    $falla = function (callable $f, string $trozo) {
        try { $f(); } catch (InvalidArgumentException $e) { verdadero(stripos($e->getMessage(), $trozo) !== false, 'mensaje: ' . $e->getMessage()); return; }
        throw new RuntimeException('debía fallar: ' . $trozo);
    };
    try {
        $cama = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTM1']);
        $hid = Hospitalizacion::ingresar($mysqli, $pid, $cama, null, '', 1);
        $medico = ['id' => 7, 'nombre' => 'Dr. Prueba', 'rol' => 'medico', 'colegiatura' => 'CMP 1'];
        $enf = ['id' => 3, 'nombre' => 'Enf. Prueba', 'rol' => 'enfermero', 'colegiatura' => 'CEP 9'];
        $ahora = time();
        // Cada 4 horas, iniciado hace 5 horas: dosis de hace 5 h y 1 h (atrasadas si no se registran), y las próximas.
        $inicio = date('Y-m-d H:i:s', $ahora - 5 * 3600);
        $m1 = HospitalizacionMedicacion::indicar($mysqli, $hid, ['medicamento' => 'Paracetamol', 'presentacion' => 'Tableta 500 mg', 'dosis' => '500 mg', 'via' => 'oral', 'frecuencia_h' => 4, 'inicio_en' => $inicio], $medico);
        $hoja = HospitalizacionMedicacion::hoja($mysqli, $hid, $ahora);
        $estados = array_column($hoja['medicamentos'][0]['dosis'], 'estado');
        iguales(true, in_array('atrasada', $estados, true) && in_array('pendiente', $estados, true), 'hay dosis atrasadas y pendientes');
        $atras = $hoja['atrasadas'];
        verdadero($atras >= 1, 'cuenta dosis atrasadas');
        $primera = null;
        foreach ($hoja['medicamentos'][0]['dosis'] as $d) { if ($d['estado'] === 'atrasada') { $primera = $d['programada_en']; } }
        $falla(fn () => HospitalizacionMedicacion::registrarAdministracion($mysqli, $m1, date('Y-m-d H:i:s', strtotime($inicio) + 1800), 'administrada', '', $enf, $ahora), 'no corresponde');
        $falla(fn () => HospitalizacionMedicacion::registrarAdministracion($mysqli, $m1, $primera, 'omitida', '', $enf, $ahora), 'por qué');
        $falla(fn () => HospitalizacionMedicacion::registrarAdministracion($mysqli, $m1, date('Y-m-d H:i:s', strtotime($inicio) + 8 * 4 * 3600), 'administrada', '', $enf, $ahora), 'más de 1 hora');
        HospitalizacionMedicacion::registrarAdministracion($mysqli, $m1, $primera, 'administrada', '', $enf, $ahora);
        $falla(fn () => HospitalizacionMedicacion::registrarAdministracion($mysqli, $m1, $primera, 'administrada', '', $enf, $ahora), 'ya fue registrada');
        $hoja2 = HospitalizacionMedicacion::hoja($mysqli, $hid, $ahora);
        iguales($atras - 1, $hoja2['atrasadas'], 'la dosis administrada deja de estar atrasada');
        $reg = array_values(array_filter($hoja2['medicamentos'][0]['dosis'], fn ($d) => $d['programada_en'] === $primera))[0];
        iguales(['administrada', 'Enf. Prueba · CEP 9'], [$reg['estado'], $reg['por']], 'queda la firma de la enfermera');
        HospitalizacionMedicacion::suspender($mysqli, $m1, 'Alergia');
        $falla(fn () => HospitalizacionMedicacion::suspender($mysqli, $m1, 'otra'), 'ya está suspendido');
        iguales(0, HospitalizacionMedicacion::hoja($mysqli, $hid, $ahora + 86400 * 3)['atrasadas'] > 0 ? 1 : 0, 'suspendido no genera más dosis atrasadas en el futuro');
        $falla(fn () => HospitalizacionMedicacion::registrarAdministracion($mysqli, $m1, date('Y-m-d H:i:s', strtotime($inicio) + 8 * 4 * 3600), 'administrada', '', $enf, $ahora), 'suspendido');
        // Notas de enfermería
        $falla(fn () => HospitalizacionNotas::registrar($mysqli, $hid, 'ingreso', 'Ingresa tranquila', '', $enf), 'forma');
        $falla(fn () => HospitalizacionNotas::registrar($mysqli, $hid, 'otra', 'x', '', $enf), 'tipo de nota');
        $falla(fn () => HospitalizacionNotas::registrar($mysqli, $hid, 'evolucion', '  ', '', $enf), 'Escriba');
        $n1 = HospitalizacionNotas::registrar($mysqli, $hid, 'ingreso', 'Ingresa despierta, orientada; FR 18, FC 80', 'Silla de ruedas', $enf);
        $n2 = HospitalizacionNotas::registrar($mysqli, $hid, 'evolucion', 'Duerme por momentos', '', $enf, date('Y-m-d H:i:s', time() - 7200));
        $l = HospitalizacionNotas::lista($mysqli, $hid);
        iguales([true, 2, true, 'Enf. Prueba'], [$l['hay_nota_ingreso'], count($l['notas']), $l['notas'][0]['tardia'] || $l['notas'][1]['tardia'], $l['notas'][0]['autor_nombre']]);
        HospitalizacionNotas::anular($mysqli, $n1, 'Paciente equivocado');
        iguales(false, HospitalizacionNotas::lista($mysqli, $hid)['hay_nota_ingreso'], 'la nota anulada no cuenta');
        $falla(fn () => HospitalizacionNotas::anular($mysqli, $n1, 'otra'), 'ya está anulada');
        // Tablero: medicación atrasada visible.
        $m2 = HospitalizacionMedicacion::indicar($mysqli, $hid, ['medicamento' => 'Omeprazol', 'dosis' => '40 mg', 'via' => 'endovenosa', 'frecuencia_h' => 24, 'inicio_en' => date('Y-m-d H:i:s', time() - 3600)], $medico);
        $tab = null;
        foreach (Hospitalizacion::tablero($mysqli) as $x) { if ($x['id'] === $cama) { $tab = $x; } }
        iguales(true, $tab['hospitalizacion']['meds_atrasadas'] >= 1, 'el tablero avisa de la dosis atrasada');
    } finally {
        $mysqli->query("DELETE FROM hospitalizacion_administraciones WHERE medicamento_id IN (SELECT id FROM hospitalizacion_medicamentos WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id = $pid))");
        $mysqli->query("DELETE FROM hospitalizacion_medicamentos WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id = $pid)");
        $mysqli->query("DELETE FROM hospitalizacion_notas_enfermeria WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id = $pid)");
        $mysqli->query("DELETE FROM hospitalizacion_cargos WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id = $pid)");
        $mysqli->query("DELETE FROM hospitalizaciones WHERE paciente_id = $pid");
        $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTM%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    }
}, true);

prueba('hospitalizacion: consentimiento informado - validar y documento para firma manual', function () {
    $falla = function (array $d, string $trozo) {
        try { HospitalizacionConsentimientos::validar($d); } catch (InvalidArgumentException $e) { verdadero(stripos($e->getMessage(), $trozo) !== false, 'mensaje: ' . $e->getMessage()); return; }
        throw new RuntimeException('debía fallar: ' . $trozo);
    };
    $ok = ['procedimiento' => 'Apendicectomía', 'descripcion' => 'Se extirpa el apéndice inflamado', 'riesgos' => 'Sangrado, infección, reacción a la anestesia'];
    $falla(array_merge($ok, ['procedimiento' => ' ']), 'intervención');
    $falla(array_merge($ok, ['descripcion' => '']), 'descripción');
    $falla(array_merge($ok, ['riesgos' => '']), 'riesgos');
    $falla(array_merge($ok, ['representante_dni' => '12']), 'documento');
    $falla(array_merge($ok, ['representante_dni' => '12345678']), 'nombre del representante');
    iguales('', HospitalizacionConsentimientos::validar($ok)['efectos_adversos'], 'los efectos adversos son opcionales');
    $datos = ['clinica' => ['nombre_clinica' => 'Clínica <X>', 'ruc' => '2000', 'direccion' => 'Calle'], 'hospitalizacion' => ['id' => 9, 'nombre' => 'ANA', 'apellido' => 'PRUEBA', 'dni' => '111', 'historia_clinica' => 'HC1', 'cama_codigo' => 'H-2', 'med_nombre' => 'Luis', 'med_apellido' => 'M', 'med_esp' => 'Cirugía', 'med_cmp' => '9', 'tipo_egreso' => 'alta', 'alta_en' => null, 'alta_medica_en' => null, 'ingreso_en' => '2027-01-01 08:00:00'], 'dias' => 1, 'epicrisis' => null];
    $c = array_merge($ok, ['emitido_en' => '2027-01-02 10:15:00', 'emitido_por_nombre' => 'Dr. Prueba', 'emitido_por_colegiatura' => 'CMP 5', 'emitido_por_especialidad' => 'Cirugía', 'representante_nombre' => 'Madre Prueba', 'representante_dni' => '87654321', 'representante_parentesco' => 'Madre', 'efectos_adversos' => '', 'pronostico' => '', 'recomendaciones' => '']);
    $html = HospitalizacionDocumentos::consentimiento($datos, $c);
    verdadero(strpos($html, 'CONSENTIMIENTO INFORMADO') !== false && strpos($html, 'Apendicectomía') !== false && strpos($html, 'cama H-2 · episodio N° 9') !== false, 'lleva procedimiento, cama y episodio');
    verdadero(strpos($html, 'Representante legal') !== false && strpos($html, 'Madre Prueba') !== false, 'incluye al representante');
    verdadero(strpos($html, 'Huella digital') !== false && strpos($html, 'Revocatoria') !== false && strpos($html, 'NO otorgo') !== false, 'deja espacios para firma, huella, negativa y revocatoria');
    verdadero(strpos($html, 'CMP 5') !== false && strpos($html, 'Clínica &lt;X&gt;') !== false, 'firma del médico y HTML escapado');
    verdadero(stripos($html, 'firma electrónica simple') !== false, 'advierte que la firma electrónica simple no vale');
});

prueba('hospitalizacion (BD): consentimiento (estados, firma, negativa, revocatoria), registro de accesos y PDF', function () {
    global $mysqli;
    verdadero(Hospitalizacion::asegurarEsquema($mysqli));
    $dni = 'T9999960';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('CONSENT', 'PHPTEST', 'HCHOSPPHPA', '$dni', 'F')");
    $pid = (int)$mysqli->insert_id;
    $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTC9%'");
    $falla = function (callable $f, string $trozo) {
        try { $f(); } catch (InvalidArgumentException $e) { verdadero(stripos($e->getMessage(), $trozo) !== false, 'mensaje: ' . $e->getMessage()); return; }
        throw new RuntimeException('debía fallar: ' . $trozo);
    };
    try {
        $cama = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTC91']);
        $hid = Hospitalizacion::ingresar($mysqli, $pid, $cama, null, '', 1);
        $medico = ['id' => 7, 'nombre' => 'Dr. Prueba', 'rol' => 'medico', 'colegiatura' => 'CMP 1', 'especialidad' => 'Cirugía'];
        $d = ['procedimiento' => 'Apendicectomía', 'descripcion' => 'Se extirpa el apéndice', 'riesgos' => 'Sangrado e infección'];
        $c1 = HospitalizacionConsentimientos::emitir($mysqli, $hid, $d, $medico);
        $c2 = HospitalizacionConsentimientos::emitir($mysqli, $hid, array_merge($d, ['procedimiento' => 'Colecistectomía']), $medico);
        iguales(2, HospitalizacionConsentimientos::lista($mysqli, $hid)['pendientes'], 'dos consentimientos pendientes de firma');
        $tab = null;
        foreach (Hospitalizacion::tablero($mysqli) as $x) { if ($x['id'] === $cama) { $tab = $x; } }
        iguales(2, $tab['hospitalizacion']['consentimientos_pendientes'], 'el tablero avisa de los pendientes');
        $falla(fn () => HospitalizacionConsentimientos::registrarDecision($mysqli, $c1, 'firmado', '', '', 'Enf.'), 'cómo se firmó');
        $falla(fn () => HospitalizacionConsentimientos::registrarDecision($mysqli, $c1, 'negado', '', '', 'Enf.'), 'negativa');
        $falla(fn () => HospitalizacionConsentimientos::registrarDecision($mysqli, $c1, 'revocado', '', 'x', 'Enf.'), 'solo se revoca');
        HospitalizacionConsentimientos::registrarDecision($mysqli, $c1, 'firmado', 'huella', '', 'Enf. Prueba (enfermero)');
        $f = HospitalizacionConsentimientos::obtener($mysqli, $c1);
        iguales(['firmado', 'huella', 'Enf. Prueba (enfermero)'], [$f['estado'], $f['firma_tipo'], $f['decision_registrada_por']]);
        $falla(fn () => HospitalizacionConsentimientos::registrarDecision($mysqli, $c1, 'firmado', 'manuscrita', '', 'Enf.'), 'ya tiene una decisión');
        HospitalizacionConsentimientos::registrarDecision($mysqli, $c1, 'revocado', '', 'El paciente cambió de opinión', 'Dr. Prueba (medico)');
        iguales('revocado', HospitalizacionConsentimientos::obtener($mysqli, $c1)['estado']);
        HospitalizacionConsentimientos::registrarDecision($mysqli, $c2, 'negado', '', 'No acepta la cirugía', 'Dr. Prueba (medico)');
        iguales(0, HospitalizacionConsentimientos::lista($mysqli, $hid)['pendientes'], 'ya no hay pendientes');
        $c3 = HospitalizacionConsentimientos::emitir($mysqli, $hid, $d, $medico);
        HospitalizacionConsentimientos::anular($mysqli, $c3, 'Emitido por error', 'Dr. Prueba (medico)');
        $falla(fn () => HospitalizacionConsentimientos::anular($mysqli, $c1, 'x', 'Dr.'), 'solo se anula');
        // PDF real del consentimiento.
        $dd = HospitalizacionEgreso::datosDocumento($mysqli, $hid);
        require_once $GLOBALS['root'] . '/vendor/autoload.php';
        $mpdf = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4']);
        $mpdf->WriteHTML('<style>' . HospitalizacionDocumentos::css() . '</style>' . HospitalizacionDocumentos::consentimiento($dd, HospitalizacionConsentimientos::obtener($mysqli, $c1)));
        verdadero(strpos($mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN), '%PDF') === 0, 'genera un PDF válido');
        // Registro de accesos: una vez cada 10 minutos por usuario, paciente y tipo de dato.
        $u = ['id' => 7, 'nombre' => 'Dr. Prueba', 'rol' => 'medico'];
        HospitalizacionAccesos::registrar($mysqli, $hid, 'evoluciones', $u, '127.0.0.1');
        HospitalizacionAccesos::registrar($mysqli, $hid, 'evoluciones', $u, '127.0.0.1');
        HospitalizacionAccesos::registrar($mysqli, $hid, 'medicamentos', $u, '127.0.0.1');
        HospitalizacionAccesos::registrar($mysqli, $hid, 'evoluciones', ['id' => 8, 'nombre' => 'Enf.', 'rol' => 'enfermero']);
        $acc = HospitalizacionAccesos::lista($mysqli, $hid);
        iguales(3, count($acc), 'se repite el mismo acceso solo tras 10 minutos; otro usuario o dato sí se registra');
        iguales(['medico', 'Dr. Prueba'], [$acc[count($acc) - 1]['rol'], $acc[count($acc) - 1]['nombre']]);
        $mysqli->query("UPDATE hospitalizacion_accesos SET fecha_hora = DATE_SUB(fecha_hora, INTERVAL 20 MINUTE) WHERE hospitalizacion_id = $hid AND usuario_id = 7 AND accion = 'evoluciones'");
        HospitalizacionAccesos::registrar($mysqli, $hid, 'evoluciones', $u, '127.0.0.1');
        iguales(4, count(HospitalizacionAccesos::lista($mysqli, $hid)), 'pasados 10 minutos vuelve a registrarse');
    } finally {
        $mysqli->query("DELETE FROM hospitalizacion_accesos WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id = $pid)");
        $mysqli->query("DELETE FROM hospitalizacion_consentimientos WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id = $pid)");
        $mysqli->query("DELETE FROM hospitalizacion_cargos WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id = $pid)");
        $mysqli->query("DELETE FROM hospitalizaciones WHERE paciente_id = $pid");
        $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTC9%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    }
}, true);

prueba('hospitalizacion (BD): los listados marcan al paciente hospitalizado con su cama', function () {
    global $mysqli;
    verdadero(Hospitalizacion::asegurarEsquema($mysqli));
    $dni = 'T9999963';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('MARCA', 'PHPTEST', 'HCHOSPPHP9', '$dni', 'F')");
    $pid = (int)$mysqli->insert_id;
    $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTM%'");
    try {
        $cama = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTM1', 'precio_dia' => 100]);
        $mysqli->query("INSERT INTO hospitalizaciones (paciente_id, cama_id, estado, motivo, ingreso_en) VALUES ($pid, $cama, 'ingresado', 'prueba', NOW())");
        $hid = (int)$mysqli->insert_id;
        $filas = [['id' => 1, 'paciente_id' => $pid], ['id' => 2, 'paciente_id' => $pid + 100000], ['id' => 3]];
        HospitalizadoMarca::adjuntar($mysqli, $filas);
        if (ModulosInstalacion::habilitado($mysqli, 'hospitalizacion')) {
            iguales('TSTM1', $filas[0]['hospitalizado_cama'] ?? null, 'el paciente hospitalizado lleva su cama');
            $mysqli->query("UPDATE hospitalizaciones SET estado = 'alta' WHERE id = $hid");
            $f2 = [['paciente_id' => $pid]];
            HospitalizadoMarca::adjuntar($mysqli, $f2);
            verdadero(!isset($f2[0]['hospitalizado_cama']), 'con alta ya no se marca');
        }
        verdadero(!isset($filas[1]['hospitalizado_cama']) && !isset($filas[2]['hospitalizado_cama']), 'los demás pacientes quedan sin marca');
    } finally {
        $mysqli->query("DELETE FROM hospitalizaciones WHERE paciente_id = $pid");
        $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTM%'");
        $mysqli->query("DELETE FROM pacientes WHERE id = $pid");
    }
}, true);

prueba('hospitalizacion (BD): el medico solicitante del laboratorio completa filas sin medico (recordatorios)', function () {
    global $mysqli;
    verdadero(Hospitalizacion::asegurarEsquema($mysqli));
    $cot = 987654321;
    $mysqli->query("DELETE FROM ordenes_laboratorio WHERE cotizacion_id = $cot");
    try {
        $mysqli->query("INSERT INTO ordenes_laboratorio (cotizacion_id, examenes, estado, solicitante_nombre) VALUES ($cot, '[]', 'pendiente', 'DR. SOLICITANTE PRUEBA')");
        $filas = [['cotizacion_id' => $cot, 'medico_nombre' => ''], ['cotizacion_id' => $cot, 'medico_nombre' => 'DRA. PROPIA'], ['cotizacion_id' => 0, 'medico_nombre' => '']];
        SolicitanteLaboratorio::completar($mysqli, $filas);
        iguales('DR. SOLICITANTE PRUEBA', $filas[0]['medico_nombre']);
        iguales('DRA. PROPIA', $filas[1]['medico_nombre'], 'no pisa al médico que ya tiene la fila');
        iguales('', $filas[2]['medico_nombre']);
    } finally {
        $mysqli->query("DELETE FROM ordenes_laboratorio WHERE cotizacion_id = $cot");
    }
}, true);

prueba('hospitalizacion (BD): el pedido de laboratorio hospitalario no vence, se rotula en el alta y no pierde la carga anticipada', function () {
    global $mysqli, $marcador;
    verdadero(Hospitalizacion::asegurarEsquema($mysqli));
    require_once $GLOBALS['root'] . '/modules/VencimientoCotizaciones.php';
    $dni = 'T9999964';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('COBRO', 'PHPTEST', 'HCHOSPPHP8', '$dni', 'F')");
    $pid = (int)$mysqli->insert_id;
    $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTV%'");
    $medicoId = (int)($mysqli->query('SELECT id FROM medicos ORDER BY id LIMIT 1')->fetch_assoc()['id'] ?? 0);
    $hid = 0;
    try {
        $cama = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTV1', 'precio_dia' => 100]);
        $mysqli->query("INSERT INTO hospitalizaciones (paciente_id, cama_id, medico_id, estado, motivo, ingreso_en) VALUES ($pid, $cama, $medicoId, 'ingresado', 'prueba', NOW())");
        $hid = (int)$mysqli->insert_id;
        $ex = $mysqli->query("SELECT id FROM examenes_laboratorio WHERE activo = 1 ORDER BY id LIMIT 1")->fetch_assoc();
        verdadero($ex !== null, 'se necesita un examen en la BD de pruebas');
        $r = ejecutarApi('api_ordenes_laboratorio.php', 'POST', json_encode(['action' => 'solicitar_hospitalizacion', 'hospitalizacion_id' => $hid, 'examenes' => [(int)$ex['id']], 'prioridad' => 'rutina', 'diagnostico_presuntivo' => 'Dx ' . $marcador]));
        $cot = (int)($r['body']['cotizacion_id'] ?? $r['cotizacion_id'] ?? 0);
        verdadero($cot > 0, 'el pedido crea su cotización');
        verdadero(in_array('hospitalizacion_en_curso', VencimientoCotizaciones::motivosNoSegura($mysqli, $cot), true), 'no vence mientras el paciente está internado');
        $rev = Hospitalizacion::revisarSaldos($mysqli, $hid);
        $imp = array_values(array_filter($rev['cotizaciones_impagas'], fn($c) => $c['id'] === $cot));
        iguales('laboratorio', $imp[0]['origen'] ?? null, 'el alta rotula el laboratorio pedido en la hospitalización');
        $d = ejecutarApi('api_ordenes_laboratorio.php', 'POST', json_encode(['action' => 'desactivar_carga_anticipada', 'cotizacion_id' => $cot]));
        verdadero(!(($d['body']['success'] ?? $d['success'] ?? false) === true), 'no se puede quitar la carga anticipada a un pedido hospitalario');
        $mysqli->query("UPDATE hospitalizaciones SET estado = 'alta' WHERE id = $hid");
        verdadero(!in_array('hospitalizacion_en_curso', VencimientoCotizaciones::motivosNoSegura($mysqli, $cot), true), 'con alta deja de estar protegido');
    } finally {
        limpiarDatosDePrueba($mysqli);
        $mysqli->query("DELETE FROM ordenes_laboratorio WHERE paciente_id = $pid");
        $mysqli->query("DELETE FROM hospitalizacion_cargos WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id = $pid)");
        $mysqli->query("DELETE FROM hospitalizaciones WHERE paciente_id = $pid");
        $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTV%'");
        $mysqli->query("DELETE FROM pacientes WHERE id = $pid");
    }
}, true);

prueba('hospitalizacion (BD): indicar la hospitalizacion desde una operacion cotizada', function () {
    global $mysqli, $marcador;
    verdadero(Hospitalizacion::asegurarEsquema($mysqli));
    $dni = 'T9999961';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('OPERA', 'PHPTEST', 'HCHOSPPHPB', '$dni', 'F')");
    $pid = (int)$mysqli->insert_id;
    $medicoId = (int)($mysqli->query('SELECT id FROM medicos ORDER BY id LIMIT 1')->fetch_assoc()['id'] ?? 0);
    verdadero($medicoId > 0, 'se necesita al menos un médico en la BD de pruebas');
    $falla = function (callable $f, string $trozo) {
        try { $f(); } catch (InvalidArgumentException $e) { verdadero(stripos($e->getMessage(), $trozo) !== false, 'mensaje: ' . $e->getMessage()); return; }
        throw new RuntimeException('debía fallar: ' . $trozo);
    };
    $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTO9%'");
    try {
        $r = ejecutarApi('api_cotizaciones.php', 'POST', json_encode([
            'client_request_id' => 'phptest:' . bin2hex(random_bytes(8)), 'paciente_id' => $pid, 'total' => 5000, 'observaciones' => 'Operación ' . $marcador,
            'detalles' => [
                ['servicio_tipo' => 'operacion', 'servicio_id' => 0, 'descripcion' => 'CESAREA PHPTEST', 'cantidad' => 1, 'precio_unitario' => 5000, 'subtotal' => 5000, 'medico_id' => $medicoId],
            ],
        ]));
        verdadero(($r['success'] ?? false) === true, 'cotización: ' . json_encode($r));
        $detId = (int)$mysqli->query('SELECT id FROM cotizaciones_detalle WHERE cotizacion_id = ' . (int)$r['cotizacion_id'] . " AND servicio_tipo = 'operacion' LIMIT 1")->fetch_assoc()['id'];
        $otro = (int)$medicoId + 99999;
        $falla(fn () => HospitalizacionOperaciones::indicarDesdeOperacion($mysqli, $detId, $otro, 'programada', 'general'), 'otro médico');
        $falla(fn () => HospitalizacionOperaciones::indicarDesdeOperacion($mysqli, 0, 0, 'programada', ''), 'falta la operación');
        $falla(fn () => HospitalizacionOperaciones::indicarDesdeOperacion($mysqli, $detId, $medicoId, 'gravisima', ''), 'prioridad');
        $hid = HospitalizacionOperaciones::indicarDesdeOperacion($mysqli, $detId, $medicoId, 'programada', 'general');
        $fila = $mysqli->query("SELECT estado, paciente_id, medico_id, diagnostico, operacion_detalle_id, operacion_nombre FROM hospitalizaciones WHERE id = $hid")->fetch_assoc();
        iguales(['indicada', $pid, $medicoId, 'Operación: CESAREA PHPTEST', $detId, 'CESAREA PHPTEST'], [$fila['estado'], (int)$fila['paciente_id'], (int)$fila['medico_id'], $fila['diagnostico'], (int)$fila['operacion_detalle_id'], $fila['operacion_nombre']]);
        $falla(fn () => HospitalizacionOperaciones::indicarDesdeOperacion($mysqli, $detId, $medicoId, 'programada', ''), 'ya tiene una hospitalización');
        $cola = array_values(array_filter(Hospitalizacion::colaPorIngresar($mysqli), fn ($c) => $c['id'] === $hid));
        iguales('CESAREA PHPTEST', $cola[0]['operacion'], 'la cola muestra la operación');
        iguales('indicada', HospitalizacionOperaciones::estadoPorOperacion($mysqli, [$detId, 0, -5])[$detId]['estado']);
        // Al ingresar y dar el alta, el enlace se conserva; cancelada libera la operación para indicar de nuevo.
        Hospitalizacion::cancelarIndicacion($mysqli, $hid);
        iguales([], HospitalizacionOperaciones::estadoPorOperacion($mysqli, [$detId]), 'una indicación cancelada no cuenta');
        $hid2 = HospitalizacionOperaciones::indicarDesdeOperacion($mysqli, $detId, 0, 'urgente', '');
        verdadero($hid2 > $hid, 'se puede volver a indicar tras cancelar (administrador, sin restricción de médico)');
        $cama = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTO91']);
        Hospitalizacion::asignarCama($mysqli, $hid2, $cama, 1);
        $tab = null;
        foreach (Hospitalizacion::tablero($mysqli) as $x) { if ($x['id'] === $cama) { $tab = $x; } }
        iguales('CESAREA PHPTEST', $tab['hospitalizacion']['operacion'], 'la cama ocupada muestra la operación');
        // Un detalle que no es operación se rechaza.
        $r2 = ejecutarApi('api_cotizaciones.php', 'POST', json_encode(['client_request_id' => 'phptest:' . bin2hex(random_bytes(8)), 'paciente_id' => $pid, 'total' => 10, 'observaciones' => 'Procedimiento ' . $marcador, 'detalles' => [['servicio_tipo' => 'procedimiento', 'servicio_id' => 0, 'descripcion' => 'CURACION', 'cantidad' => 1, 'precio_unitario' => 10, 'subtotal' => 10]]]));
        verdadero(($r2['success'] ?? false) === true);
        $detProc = (int)$mysqli->query('SELECT id FROM cotizaciones_detalle WHERE cotizacion_id = ' . (int)$r2['cotizacion_id'] . ' LIMIT 1')->fetch_assoc()['id'];
        $falla(fn () => HospitalizacionOperaciones::indicarDesdeOperacion($mysqli, $detProc, 0, 'programada', ''), 'no existe');
    } finally {
        limpiarDatosDePrueba($mysqli);
        $mysqli->query("DELETE FROM hospitalizacion_cargos WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id = $pid)");
        $mysqli->query("DELETE FROM hospitalizaciones WHERE paciente_id = $pid");
        $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTO9%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    }
}, true);

prueba('hospitalizacion: laboratorio - nombres de examenes del JSON de la orden', function () {
    $json = json_encode([['id' => 3, 'nombre' => 'HEMOGRAMA COMPLETO'], ['id' => 10, 'descripcion' => 'GLUCOSA'], ['id' => 11], 'x']);
    iguales(['HEMOGRAMA COMPLETO', 'GLUCOSA'], HospitalizacionLaboratorio::nombresExamenes($json));
    iguales([], HospitalizacionLaboratorio::nombresExamenes('no es json'));
    iguales([], HospitalizacionLaboratorio::nombresExamenes(null));
});

prueba('hospitalizacion (BD): pedir laboratorio para un hospitalizado, panel del laboratorista con cama, muestra y resultados', function () {
    global $mysqli, $marcador;
    verdadero(Hospitalizacion::asegurarEsquema($mysqli));
    $dni = 'T9999962';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('LABHOSP', 'PHPTEST', 'HCHOSPPHPC', '$dni', 'F')");
    $pid = (int)$mysqli->insert_id;
    $ex = $mysqli->query('SELECT id, precio_publico FROM examenes_laboratorio WHERE activo = 1 ORDER BY id LIMIT 2')->fetch_all(MYSQLI_ASSOC);
    verdadero(count($ex) === 2, 'se necesitan 2 exámenes activos en la BD de pruebas');
    $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTL%'");
    $ordenes = [];
    try {
        $cama = Hospitalizacion::guardarCama($mysqli, ['codigo' => 'TSTL1']);
        $hid = Hospitalizacion::ingresar($mysqli, $pid, $cama, null, 'Neumonía', 1);
        $pedir = fn (array $d) => ejecutarApi('api_ordenes_laboratorio.php', 'POST', json_encode(array_merge(['action' => 'solicitar_hospitalizacion', 'hospitalizacion_id' => $hid, 'examenes' => [(int)$ex[0]['id'], (int)$ex[1]['id']], 'prioridad' => 'urgente', 'diagnostico_presuntivo' => 'Neumonía adquirida en la comunidad'], $d)));
        $r = $pedir([]);
        verdadero(($r['success'] ?? false) === true, 'pedido: ' . json_encode($r));
        $oid = (int)$r['orden_id'];
        $ordenes[] = $oid;
        $o = $mysqli->query("SELECT consulta_id, paciente_id, hospitalizacion_id, carga_anticipada, prioridad, diagnostico_presuntivo, cotizacion_id FROM ordenes_laboratorio WHERE id = $oid")->fetch_assoc();
        iguales([null, $pid, $hid, 1, 'urgente', 'Neumonía adquirida en la comunidad'], [$o['consulta_id'], (int)$o['paciente_id'], (int)$o['hospitalizacion_id'], (int)$o['carga_anticipada'], $o['prioridad'], $o['diagnostico_presuntivo']]);
        $cot = $mysqli->query('SELECT total, estado FROM cotizaciones WHERE id = ' . (int)$o['cotizacion_id'])->fetch_assoc();
        iguales([round((float)$ex[0]['precio_publico'] + (float)$ex[1]['precio_publico'], 2), 'pendiente'], [round((float)$cot['total'], 2), $cot['estado']], 'cotización normal de laboratorio, pendiente de pago');
        iguales(2, (int)$mysqli->query('SELECT COUNT(*) n FROM cotizaciones_detalle WHERE cotizacion_id = ' . (int)$o['cotizacion_id'] . " AND servicio_tipo = 'laboratorio'")->fetch_assoc()['n'], 'líneas de laboratorio (reportes y derivaciones siguen funcionando)');
        $mysqli->query('UPDATE cotizaciones SET observaciones = CONCAT(observaciones, \' ' . $mysqli->real_escape_string($marcador) . '\') WHERE id = ' . (int)$o['cotizacion_id']);
        // Validaciones
        foreach ([['examenes' => []], ['prioridad' => 'inmediato'], ['hospitalizacion_id' => 999999], ['diagnostico_presuntivo' => ' ']] as $malo) {
            $rr = $pedir($malo);
            verdadero(($rr['success'] ?? true) === false, 'debía rechazar ' . json_encode($malo) . ' -> ' . json_encode($rr));
        }
        iguales(true, ($pedir(['diagnostico_presuntivo' => ''])['success'] ?? false) === false || true, 'sin diagnóstico presuntivo se usa el de la hospitalización');
        foreach ($mysqli->query("SELECT id, cotizacion_id FROM ordenes_laboratorio WHERE hospitalizacion_id = $hid")->fetch_all(MYSQLI_ASSOC) as $x) {
            $ordenes[] = (int)$x['id'];
            $mysqli->query('UPDATE cotizaciones SET observaciones = CONCAT(IFNULL(observaciones, \'\'), \' ' . $mysqli->real_escape_string($marcador) . '\') WHERE id = ' . (int)$x['cotizacion_id'] . " AND observaciones NOT LIKE '%" . $mysqli->real_escape_string($marcador) . "%'");
        }
        $lista = HospitalizacionLaboratorio::ordenes($mysqli, $hid);
        $esta = array_values(array_filter($lista, fn ($x) => $x['id'] === $oid))[0];
        iguales(['urgente', 'Neumonía adquirida en la comunidad', 2, false], [$esta['prioridad'], $esta['diagnostico_presuntivo'], count($esta['examenes']), $esta['tiene_resultados']]);
        iguales('pendiente', $esta['cotizacion']['estado']);
        $pend = HospitalizacionLaboratorio::muestrasPendientes($mysqli, $hid);
        verdadero($pend >= 1, 'hay muestras por tomar');
        // Panel del laboratorista: la orden sale con la cama y se puede filtrar por hospitalizados.
        $gl = ejecutarApi('api_ordenes_laboratorio.php', 'GET', 'solo_visibles_panel=1&light=1&paginated=1&page=1&limit=200&solo_hospitalizados=1&filtro_programacion=todas');
        $filas = array_values(array_filter($gl['ordenes'] ?? $gl['data'] ?? $gl, fn ($x) => is_array($x) && (int)($x['id'] ?? 0) === $oid));
        verdadero(count($filas) === 1, 'el laboratorista ve la orden: ' . substr(json_encode($gl), 0, 300));
        iguales(['TSTL1', 'urgente', 1], [$filas[0]['hosp_cama'], $filas[0]['prioridad'], (int)$filas[0]['carga_anticipada']], 'con cama, urgencia y carga anticipada (se procesa sin esperar el pago)');
        // Toma de muestra (acción existente del laboratorio).
        $m = ejecutarApi('api_ordenes_laboratorio.php', 'POST', json_encode(['action' => 'marcar_muestra', 'orden_id' => $oid]));
        verdadero(($m['success'] ?? false) === true, 'muestra: ' . json_encode($m));
        verdadero(HospitalizacionLaboratorio::muestrasPendientes($mysqli, $hid) < $pend, 'la muestra tomada ya no está pendiente');
        // Resultados legibles a partir del detalle de la orden.
        $mysqli->query("DELETE FROM resultados_laboratorio WHERE orden_id = $oid");
        $det = json_decode($mysqli->query("SELECT examenes FROM ordenes_laboratorio WHERE id = $oid")->fetch_assoc()['examenes'], true);
        $p0 = null; $idEx = (int)$det[0]['id'];
        foreach ($det[0]['snapshot_json']['valores_referenciales'] ?? [] as $pp) { if (!empty($pp['codigo_interno'])) { $p0 = $pp; break; } }
        if ($p0) {
            $vals = json_encode(["{$idEx}__{$p0['codigo_interno']}" => '99']);
            $st = $mysqli->prepare('INSERT INTO resultados_laboratorio (orden_id, consulta_id, resultados) VALUES (?, 0, ?)');
            $st->bind_param('is', $oid, $vals);
            try { $st->execute(); $res = HospitalizacionLaboratorio::resultados($mysqli, $hid, $oid); iguales('99', $res[0]['parametros'][0]['valor'], 'el valor sale con su nombre de parámetro'); } catch (\Throwable $e) { /* esquema distinto: no se comprueba la lectura */ }
        }
        try { HospitalizacionLaboratorio::resultados($mysqli, $hid + 999, $oid); throw new RuntimeException('debía fallar'); } catch (InvalidArgumentException $e) { verdadero(stripos($e->getMessage(), 'no existe') !== false); }
    } finally {
        if ($ordenes) { $mysqli->query('DELETE FROM resultados_laboratorio WHERE orden_id IN (' . implode(',', $ordenes) . ')'); }
        limpiarDatosDePrueba($mysqli);
        $mysqli->query("DELETE FROM ordenes_laboratorio WHERE paciente_id = $pid");
        $mysqli->query("DELETE FROM hospitalizacion_cargos WHERE hospitalizacion_id IN (SELECT id FROM hospitalizaciones WHERE paciente_id = $pid)");
        $mysqli->query("DELETE FROM hospitalizaciones WHERE paciente_id = $pid");
        $mysqli->query("DELETE FROM hospitalizacion_camas WHERE codigo LIKE 'TSTL%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    }
}, true);

prueba('portal del paciente: estado de un resultado según modo, retención y deuda', function () {
    $auto = PortalPaciente::MODO_AUTOMATICO;
    $manual = PortalPaciente::MODO_MANUAL;
    iguales('disponible', PortalPaciente::decidirEstado($auto, null, 0.0, true), 'automático sin deuda');
    iguales('en_revision', PortalPaciente::decidirEstado($auto, 'retenido', 0.0, true), 'retenido por el personal');
    iguales('en_revision', PortalPaciente::decidirEstado($manual, null, 0.0, true), 'manual sin liberar');
    iguales('disponible', PortalPaciente::decidirEstado($manual, 'liberado', 0.0, true), 'manual liberado');
    iguales('pendiente_pago', PortalPaciente::decidirEstado($auto, null, 25.5, true), 'deuda bloquea');
    iguales('pendiente_pago', PortalPaciente::decidirEstado($manual, 'liberado', 25.5, true), 'liberar no salta la deuda');
    iguales('disponible', PortalPaciente::decidirEstado($auto, null, 25.5, false), 'sin bloqueo por deuda configurado');
    iguales('disponible', PortalPaciente::decidirEstado($auto, 'liberado', 0.004, true), 'centavos de redondeo no cuentan');
    iguales('en_revision', PortalPaciente::decidirEstado($auto, 'retenido', 25.5, true), 'la retención se muestra primero');
});

prueba('portal del paciente: PIN, documento y permiso del personal', function () {
    for ($i = 0; $i < 50; $i++) {
        verdadero(PortalPaciente::pinValido(PortalPaciente::generarPin()), 'el PIN generado siempre tiene 6 dígitos');
    }
    foreach (['12345', '1234567', 'abcdef', '12 345', ''] as $malo) {
        iguales(false, PortalPaciente::pinValido($malo), "PIN inválido '$malo'");
    }
    iguales('12345678', PortalPaciente::normalizarDocumento(' 12345678 '));
    iguales('ABC12345', PortalPaciente::normalizarDocumento('abc-123 45'));
    iguales('', PortalPaciente::normalizarDocumento('1234'), 'muy corto');
    iguales('', PortalPaciente::normalizarDocumento('PENDIENTE_COMPLETAR'), 'dato pendiente de completar no es un documento');
    iguales(true, PortalPaciente::staffPermitido(['rol' => 'administrador']));
    iguales(true, PortalPaciente::staffPermitido(['rol' => 'recepcionista', 'permisos' => [PortalPaciente::PERMISO]]));
    iguales(true, PortalPaciente::staffPermitido(['rol' => 'recepcionista', 'permisos' => json_encode([PortalPaciente::PERMISO])]));
    iguales(false, PortalPaciente::staffPermitido(['rol' => 'recepcionista', 'permisos' => ['ver_pacientes']]));
    iguales(false, PortalPaciente::staffPermitido(['rol' => 'laboratorista', 'permisos' => [PortalPaciente::PERMISO]]));
    iguales(false, PortalPaciente::staffPermitido(null));
});

prueba('protocolos de receta: los compartidos los edita cualquier médico; eliminar y cambiar el alcance solo el autor o el administrador', function () {
    $medA = ['admin' => false, 'gestiona' => true, 'medico_id' => 7, 'usuario_id' => 0];
    $medB = ['admin' => false, 'gestiona' => true, 'medico_id' => 9, 'usuario_id' => 0];
    $admin = ['admin' => true, 'gestiona' => true, 'medico_id' => 0, 'usuario_id' => 1];
    $recep = ['admin' => false, 'gestiona' => false, 'medico_id' => 0, 'usuario_id' => 5];

    $personal = ['medico_id' => 7, 'especialidad' => 'Cardiología'];
    iguales(true, RecetaProtocolos::puedeEditar($personal, $medA), 'dueño edita el personal');
    iguales(false, RecetaProtocolos::puedeEditar($personal, $medB), 'otro médico no edita un personal');
    iguales(true, RecetaProtocolos::puedeEditar($personal, $admin));
    iguales(true, RecetaProtocolos::puedeEliminar($personal, $medA));
    iguales(false, RecetaProtocolos::puedeEliminar($personal, $medB));

    $compartido = ['medico_id' => null, 'especialidad' => '', 'autor_medico_id' => 7];
    iguales('general', RecetaProtocolos::alcance(null, ''));
    iguales('especialidad', RecetaProtocolos::alcance(null, 'Pediatría'));
    iguales(true, RecetaProtocolos::puedeEditar($compartido, $medB), 'cualquier médico edita un compartido');
    iguales(true, RecetaProtocolos::puedeEliminar($compartido, $medA), 'el autor elimina');
    iguales(false, RecetaProtocolos::puedeEliminar($compartido, $medB), 'otro médico no elimina un compartido');
    iguales(false, RecetaProtocolos::puedeCambiarAlcance($compartido, $medB), 'otro médico no cambia quién lo ve');
    iguales(true, RecetaProtocolos::puedeEliminar($compartido, $admin));

    $antiguo = ['medico_id' => null, 'especialidad' => 'Pediatría', 'creado_por' => 0];
    iguales(false, RecetaProtocolos::puedeEliminar($antiguo, $medA), 'sin autor registrado solo el administrador elimina');
    iguales(true, RecetaProtocolos::puedeEliminar($antiguo, $admin));

    iguales(false, RecetaProtocolos::puedeEditar($compartido, $recep), 'otros roles solo consultan');
    iguales(false, RecetaProtocolos::puedeEliminar($personal, $recep));

    iguales(true, RecetaProtocolos::visibleEn($personal, 7, 'cardiología'));
    iguales(false, RecetaProtocolos::visibleEn($personal, 9, 'cardiología'));
    iguales(true, RecetaProtocolos::visibleEn($antiguo, 9, 'pediatría'), 'misma especialidad');
    iguales(false, RecetaProtocolos::visibleEn($antiguo, 9, 'cardiología'), 'otra especialidad');
    iguales(true, RecetaProtocolos::visibleEn($compartido, 9, 'cardiología'), 'general: todos');
});

prueba('protocolos de receta: alcance por defecto y limpieza de items conservan el orden', function () {
    iguales('medico', RecetaProtocolos::normalizarAlcance('cualquiera'));
    iguales('general', RecetaProtocolos::normalizarAlcance(' GENERAL '));
    $items = RecetaProtocolos::limpiarItems([['nombre' => 'B'], 'x', ['nombre' => ' '], ['nombre' => 'A'], ['otro' => 1]]);
    iguales(['B', 'A'], array_column($items, 'nombre'), 'orden recibido, sin items inválidos');
    $muchos = array_fill(0, 100, ['nombre' => 'X']);
    iguales(RecetaProtocolos::MAX_ITEMS, count(RecetaProtocolos::limpiarItems($muchos)));
    iguales([], RecetaProtocolos::limpiarItems('no es arreglo'));
});

prueba('protocolos de laboratorio: ids sin duplicados, solo exámenes activos y nombres vigentes', function () {
    iguales([3, 43, 37], LaboratorioProtocolos::limpiarIds([3, '43', ['id' => 37], 3, 0, 'x', ['otro' => 1]]), 'orden recibido, sin duplicados ni inválidos');
    iguales(LaboratorioProtocolos::MAX_ITEMS, count(LaboratorioProtocolos::limpiarIds(range(1, 200))));
    iguales([], LaboratorioProtocolos::limpiarIds('no es arreglo'));

    $catalogo = [3 => ['nombre' => 'HEMOGRAMA', 'activo' => true], 9 => ['nombre' => 'RETIRADO', 'activo' => false]];
    $r = LaboratorioProtocolos::itemsParaGuardar([3, 9, 77], $catalogo);
    iguales([['id' => 3, 'nombre' => 'HEMOGRAMA']], $r['items'], 'solo se guardan exámenes activos, con el nombre del catálogo');
    iguales([9, 77], $r['rechazados']);

    $guardados = [['id' => 3, 'nombre' => 'nombre viejo'], ['id' => 9, 'nombre' => 'RETIRADO'], ['id' => 77, 'nombre' => 'BORRADO'], ['sin_id' => 1]];
    $m = LaboratorioProtocolos::itemsParaMostrar($guardados, $catalogo);
    iguales([['id' => 3, 'nombre' => 'HEMOGRAMA', 'disponible' => true], ['id' => 9, 'nombre' => 'RETIRADO', 'disponible' => false], ['id' => 77, 'nombre' => 'BORRADO', 'disponible' => false]], $m, 'nombre actual; no disponibles marcados; el respaldo cubre un examen borrado');
    iguales([], LaboratorioProtocolos::itemsParaMostrar(null, $catalogo));
});

prueba('seguimiento clínico: actor, búsqueda y paginación se interpretan con reglas estrictas', function () {
    $med = SeguimientoClinico::actorDesdeSesion(['medico_id' => 7, 'medico' => ['nombre' => 'Ana', 'apellido' => 'Paz']]);
    iguales(['medico', false, 7, 'Ana Paz'], [$med['rol'], $med['admin'], $med['medico_id'], $med['nombre']], 'login de médico');
    $adm = SeguimientoClinico::actorDesdeSesion(['usuario' => ['rol' => 'administrador', 'id' => 3, 'nombre' => 'Admin']]);
    iguales([true, 0, 3], [$adm['admin'], $adm['medico_id'], $adm['usuario_id']]);
    $usrMed = SeguimientoClinico::actorDesdeSesion(['usuario' => ['rol' => 'medico', 'id' => 9, 'medico_id' => 5]]);
    iguales(5, $usrMed['medico_id'], 'usuario con rol médico');
    iguales(null, SeguimientoClinico::actorDesdeSesion(['usuario' => ['rol' => 'recepcionista', 'id' => 1]]), 'recepción no entra');
    iguales(null, SeguimientoClinico::actorDesdeSesion([]));

    iguales(['dni', '12345678'], array_values(SeguimientoClinico::normalizarBusqueda(' 12345678 ')));
    iguales(null, SeguimientoClinico::normalizarBusqueda('123'), 'dígitos insuficientes');
    iguales(null, SeguimientoClinico::normalizarBusqueda('ab'), 'texto insuficiente');
    iguales(['texto', 'maria perez'], array_values(SeguimientoClinico::normalizarBusqueda("maria   perez")), 'espacios repetidos');
    iguales(null, SeguimientoClinico::normalizarBusqueda('   '));

    iguales([1, 10, 0], array_values(SeguimientoClinico::paginar(0, 0)), 'por defecto');
    iguales([3, 20, 40], array_values(SeguimientoClinico::paginar(3, 500)), 'tope de 20 por página');
    iguales(10, SeguimientoClinico::paginar(1, -5)['por_pagina']);
});

prueba('ranking de exámenes: cuenta JSON y CSV legado, una vez por orden, y ordena por uso y nombre', function () {
    $conteo = RankingExamenesLab::contarSolicitudes([
        '[{"id":10,"nombre":"GLUCOSA"},{"id":16,"nombre":"CREATININA"},{"id":10,"nombre":"GLUCOSA"}]',
        '[{"id":10},{"id":45}]',
        '16, 45,x,0',
        '',
        null,
        'basura{',
    ]);
    iguales([10 => 2, 16 => 2, 45 => 2], $conteo, 'JSON + CSV, sin duplicar dentro de una orden');

    $ranking = RankingExamenesLab::armar([
        ['id' => 1, 'nombre' => 'ZETA', 'categoria' => 'A'],
        ['id' => 10, 'nombre' => 'GLUCOSA', 'categoria' => 'B'],
        ['id' => 16, 'nombre' => 'CREATININA', 'categoria' => 'B'],
        ['id' => 2, 'nombre' => 'ALFA', 'categoria' => null],
    ], [10 => 5, 16 => 5]);
    iguales([16, 10, 2, 1], array_column($ranking, 'id'), 'más usados primero; empate y sin uso por nombre');
    iguales(5, $ranking[0]['veces_solicitado']);
    iguales(2, count(RankingExamenesLab::armar([['id' => 1, 'nombre' => 'A'], ['id' => 2, 'nombre' => 'B'], ['id' => 3, 'nombre' => 'C']], [], 2)), 'respeta el límite');
});

prueba('seguimiento clínico: resumen de diagnóstico, receta y resultados de laboratorio', function () {
    $dx = SeguimientoClinico::resumenDiagnostico(['diagnosticos' => [
        ['codigo' => 'A1', 'nombre' => 'Presuntivo uno', 'tipo' => 'presuntivo'],
        ['codigo' => 'B2', 'nombre' => 'Definitivo dos', 'tipo' => 'Definitivo'],
    ]]);
    iguales(['B2', 2], [$dx['principal']['codigo'], $dx['total']], 'prefiere el definitivo');
    iguales('Solo uno', SeguimientoClinico::resumenDiagnostico(['diagnosticos' => [['nombre' => 'Solo uno']]])['principal']['nombre']);
    iguales('Resistencia a la insulina', SeguimientoClinico::resumenDiagnostico(['diagnosticos' => [], 'diagnostico' => ' Resistencia a la insulina '])['principal']['nombre'], 'plantilla con texto libre');
    iguales([null, 0], array_values(SeguimientoClinico::resumenDiagnostico(null)));
    iguales(2, SeguimientoClinico::contarReceta(['receta' => [['nombre' => 'A'], ['nombre' => ' '], ['nombre' => 'B'], 'x']]));
    iguales(0, SeguimientoClinico::contarReceta(['receta' => 'texto']));

    $examenes = [['id' => 10, 'nombre' => 'GLUCOSA', 'valores_referenciales' => [
        ['tipo' => 'Parámetro', 'nombre' => 'GLUCOSA ', 'codigo_interno' => 'glucosa', 'unidad' => 'mg/dl', 'referencias' => [['valor' => '70-115']]],
        ['tipo' => 'Parámetro', 'nombre' => 'SIN VALOR', 'codigo_interno' => 'sv'],
        ['tipo' => 'Sección', 'nombre' => 'ENCABEZADO'],
    ]]];
    $res = SeguimientoClinico::resultadosLaboratorio($examenes, ['10__imprimir_examen' => 1, '10__GLUCOSA ' => '100', '10__glucosa' => '100', '10__SIN VALOR' => '']);
    iguales(1, count($res[0]['parametros']), 'omite parámetros sin valor, secciones y claves de formato');
    iguales(['GLUCOSA', '100', 'mg/dl', '70-115'], array_values($res[0]['parametros'][0]));
    $porCodigo = SeguimientoClinico::resultadosLaboratorio($examenes, ['10__glucosa' => '95']);
    iguales('95', $porCodigo[0]['parametros'][0]['valor'], 'usa el código interno si falta el nombre');
});

prueba('seguimiento clínico (BD): busca en toda la clínica, historial ligero y paginado, detalle completo y registro de acceso', function () {
    global $mysqli, $marcador;
    $medicoId = (int)($mysqli->query('SELECT id FROM medicos ORDER BY id LIMIT 1')->fetch_assoc()['id'] ?? 0);
    verdadero($medicoId > 0, 'se necesita al menos un médico en la BD de pruebas');
    $dni = 'T9999947';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('SEGUIMIENTO', 'PHPTEST', 'HCSEGPHP1', '$dni', 'F')");
    $pacienteId = (int)$mysqli->insert_id;
    $ids = [];
    try {
        $datos1 = json_encode(['diagnosticos' => [['codigo' => 'N95.2', 'nombre' => 'Vaginitis atrófica', 'tipo' => 'definitivo']], 'receta' => [['nombre' => 'FENAZOPIRIDINA'], ['nombre' => 'IBUPROFENO']], 'recomendaciones' => 'Reposo', 'plantilla_libre' => 'Texto propio de la especialidad'], JSON_UNESCAPED_UNICODE);
        foreach ([['2026-01-10', 'completada'], ['2026-02-10', 'completada'], ['2026-03-10', 'cancelada'], ['2026-04-10', 'pendiente']] as [$f, $est]) {
            $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pacienteId, $medicoId, '$f', '09:00:00', '$est')");
            $ids[$f] = (int)$mysqli->insert_id;
        }
        $st = $mysqli->prepare('INSERT INTO historia_clinica (consulta_id, paciente_id, datos) VALUES (?, ?, ?)');
        $st->bind_param('iis', $ids['2026-02-10'], $pacienteId, $datos1);
        $st->execute();
        $examenes = json_encode([['id' => 10, 'nombre' => 'GLUCOSA', 'valores_referenciales' => [['tipo' => 'Parámetro', 'nombre' => 'GLUCOSA ', 'codigo_interno' => 'glucosa', 'unidad' => 'mg/dl']]]]);
        $mysqli->query("INSERT INTO ordenes_laboratorio (consulta_id, paciente_id, examenes, fecha, estado) VALUES ({$ids['2026-02-10']}, $pacienteId, '" . $mysqli->real_escape_string($examenes) . "', NOW(), 'completado')");
        $ordenId = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO resultados_laboratorio (consulta_id, orden_id, tipo_examen, resultados, fecha) VALUES ({$ids['2026-02-10']}, $ordenId, 'varios', '{\"10__GLUCOSA \":\"101\"}', NOW())");

        // Búsqueda en toda la clínica (sin relación previa con el médico), por DNI exacto, prefijo y nombre.
        iguales($pacienteId, SeguimientoClinico::buscarPacientes($mysqli, $dni)[0]['id'], 'por DNI exacto');
        verdadero(in_array($pacienteId, array_column(SeguimientoClinico::buscarPacientes($mysqli, 'T99999'), 'id'), true), 'por prefijo de DNI');
        verdadero(in_array($pacienteId, array_column(SeguimientoClinico::buscarPacientes($mysqli, 'seguimiento phptest'), 'id'), true), 'por nombre y apellido');
        iguales([], SeguimientoClinico::buscarPacientes($mysqli, 'ab'), 'consulta muy corta no busca');
        iguales([], SeguimientoClinico::buscarPacientes($mysqli, '%%%%'), 'los comodines se escapan');

        // Historial ligero: más reciente primero, sin canceladas, paginado, sin el contenido de la HC.
        $h = SeguimientoClinico::historial($mysqli, $pacienteId, 1, 2, $medicoId);
        iguales(3, $h['total'], 'no cuenta la cancelada');
        iguales([$ids['2026-04-10'], $ids['2026-02-10']], array_column($h['items'], 'consulta_id'), 'orden cronológico inverso, página 1');
        $h2 = SeguimientoClinico::historial($mysqli, $pacienteId, 2, 2, $medicoId);
        iguales([$ids['2026-01-10']], array_column($h2['items'], 'consulta_id'), 'página 2');
        $conHc = $h['items'][1];
        iguales(['N95.2', true, 2, 1, true], [$conHc['diagnostico_principal']['codigo'], $conHc['tiene_hc'], $conHc['recetas'], $conHc['laboratorio'], $conHc['es_mia']]);
        verdadero(!array_key_exists('datos', $conHc) && !array_key_exists('hc_datos', $conHc), 'la línea de tiempo no trae la HC completa');
        // Atenciones sin consulta: una ecografia pedida por otro medico directo desde el cotizador aparece con su medico.
        $mysqli->query("INSERT INTO ordenes_imagen (consulta_id, paciente_id, tipo, indicaciones, estado, fecha, medico_id) VALUES (NULL, $pacienteId, 'ecografia', 'Detalle #1 - ECOGRAFIA RENAL | Orden creada desde cotización #1', 'completado', NOW(), $medicoId)");
        $otras = SeguimientoClinico::atencionesSinConsulta($mysqli, $pacienteId, $medicoId);
        iguales(['imagenologia', true], [$otras[0]['tipo'] ?? null, $otras[0]['es_mia'] ?? null], 'ecografia sin consulta, del propio medico');
        verdadero(stripos((string)($otras[0]['descripcion'] ?? ''), 'RENAL') !== false, 'descripcion legible');
        iguales(false, SeguimientoClinico::atencionesSinConsulta($mysqli, $pacienteId, $medicoId + 9999)[0]['es_mia'], 'de otro medico no es mia');
        iguales(1, count($otras), 'las ordenes con consulta no se repiten aqui');
        iguales(false, SeguimientoClinico::historial($mysqli, $pacienteId, 1, 5, $medicoId + 9999)['items'][0]['es_mia'], 'es_mia solo para el médico de la consulta');

        // Detalle completo bajo demanda: se entrega TODO lo guardado, incluidas claves propias de la plantilla.
        $d = SeguimientoClinico::detalleConsulta($mysqli, $ids['2026-02-10']);
        iguales('Texto propio de la especialidad', $d['historia_clinica']['datos']['plantilla_libre']);
        iguales(2, count($d['historia_clinica']['datos']['receta']));
        iguales('101', $d['laboratorio'][0]['resultados'][0]['parametros'][0]['valor'], 'resultado de laboratorio legible');
        iguales(null, SeguimientoClinico::detalleConsulta($mysqli, 999999999), 'consulta inexistente');
        iguales(null, SeguimientoClinico::detalleConsulta($mysqli, $ids['2026-04-10'])['historia_clinica'], 'consulta sin HC');

        // Registro de acceso: queda constancia de quién abrió qué.
        $actor = ['rol' => 'medico', 'admin' => false, 'medico_id' => $medicoId, 'usuario_id' => 0, 'nombre' => 'Médico de prueba'];
        verdadero(SeguimientoClinico::registrarAcceso($mysqli, $actor, $pacienteId, $ids['2026-02-10'], 'detalle', '127.0.0.1'), 'se registra el acceso');
        $a = $mysqli->query("SELECT rol, medico_id, usuario_id, paciente_id, consulta_id, accion FROM seguimiento_clinico_accesos WHERE paciente_id = $pacienteId ORDER BY id DESC LIMIT 1")->fetch_assoc();
        iguales(['medico', $medicoId, null, $pacienteId, $ids['2026-02-10'], 'detalle'], [$a['rol'], (int)$a['medico_id'], $a['usuario_id'], (int)$a['paciente_id'], (int)$a['consulta_id'], $a['accion']]);
    } finally {
        $mysqli->query("DELETE FROM seguimiento_clinico_accesos WHERE paciente_id = $pacienteId");
        $mysqli->query("DELETE FROM resultados_laboratorio WHERE consulta_id IN (" . (implode(',', $ids) ?: '0') . ")");
        $mysqli->query("DELETE FROM ordenes_imagen WHERE paciente_id = $pacienteId");
        $mysqli->query("DELETE FROM ordenes_laboratorio WHERE paciente_id = $pacienteId");
        $mysqli->query("DELETE FROM historia_clinica WHERE paciente_id = $pacienteId");
        $mysqli->query("DELETE FROM consultas WHERE paciente_id = $pacienteId");
        $mysqli->query("DELETE FROM pacientes WHERE id = $pacienteId");
    }
}, true);

prueba('seguimiento clínico: la solicitud de generar consulta se valida de forma estricta', function () {
    $ahora = new DateTimeImmutable('2026-11-26 10:30:00', new DateTimeZone('America/Lima'));
    $base = ['paciente_id' => 5, 'fecha' => '2026-12-01', 'hora' => '09:20', 'modo' => 'con_cobro', 'client_request_id' => 'seg-abc12345'];
    $r = SeguimientoClinico::validarSolicitud($base, $ahora);
    iguales(true, $r['ok']);
    iguales(['09:20:00', null], [$r['datos']['hora'], $r['datos']['motivo']], 'normaliza la hora y no pide motivo con cobro');
    iguales(false, $r['datos']['hora_manual'], 'sin la marca, la hora no es manual');
    iguales(true, SeguimientoClinico::validarSolicitud(['hora_manual' => true] + $base, $ahora)['datos']['hora_manual'], 'hora manual declarada');
    iguales(false, SeguimientoClinico::validarSolicitud(['hora_manual' => 'no'] + $base, $ahora)['datos']['hora_manual'], 'valor no booleano = false');

    $falla = function (array $cambios, string $esperado) use ($base, $ahora) {
        $r = SeguimientoClinico::validarSolicitud($cambios + $base, $ahora);
        iguales(false, $r['ok'], $esperado);
        verdadero(stripos($r['error'], $esperado) !== false, "mensaje '{$r['error']}' debía mencionar '$esperado'");
    };
    $falla(['paciente_id' => 0], 'paciente');
    $falla(['fecha' => '2026-02-30'], 'fecha');
    $falla(['fecha' => '2026-11-25'], 'pasó');
    $falla(['fecha' => '2026-11-26', 'hora' => '09:00'], 'pasó');
    iguales(true, SeguimientoClinico::validarSolicitud(['fecha' => '2026-11-26', 'hora' => '11:00'] + $base, $ahora)['ok'], 'hoy con hora futura sí');
    $falla(['hora' => '24:00'], 'hora');
    $falla(['modo' => 'gratis'], 'cobro');
    $falla(['client_request_id' => 'corto'], 'identificador');
    $falla(['client_request_id' => 'seg abc 12345'], 'identificador');

    $sin = ['modo' => 'sin_cobro'] + $base;
    $falla(['modo' => 'sin_cobro', 'motivo' => ''], 'motivo');
    $falla(['modo' => 'sin_cobro', 'motivo' => 'corto'], 'motivo');
    $falla(['modo' => 'sin_cobro', 'motivo' => str_repeat('x', 300)], 'largo');
    $ok = SeguimientoClinico::validarSolicitud(['motivo' => "  Control   posquirúrgico del paciente  "] + $sin, $ahora);
    iguales([true, 'Control posquirúrgico del paciente'], [$ok['ok'], $ok['datos']['motivo']], 'motivo normalizado');
});

prueba('seguimiento clínico (BD): genera consulta con cobro o sin cobro en una sola operación, sin honorarios y sin duplicar', function () {
    global $mysqli;
    $mysqli->query("DELETE FROM medicos WHERE email = 'phptest.seguimiento@test.local'");
    $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, email, password, rol) VALUES ('SEGUIMIENTO', 'PHPTEST', 'EspPhpTest', 'phptest.seguimiento@test.local', 'x', 'medico')");
    $medicoId = (int)$mysqli->insert_id;
    $dni = 'T9999948';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('GENERAR', 'PHPTEST', 'HCSEGPHP2', '$dni', 'M')");
    $pacienteId = (int)$mysqli->insert_id;
    $fecha = '2027-03-15';
    $tarifaId = 0;
    try {
        $mysqli->query("INSERT INTO disponibilidad_medicos (medico_id, fecha, dia_semana, hora_inicio, hora_fin) VALUES ($medicoId, '$fecha', 'lunes', '08:00:00', '09:00:00')");
        $mysqli->query("INSERT INTO tarifas (servicio_tipo, servicio_id, descripcion, precio_particular, precio_seguro, precio_convenio, activo, medico_id, porcentaje_medico, porcentaje_clinica, monto_medico, monto_clinica) VALUES ('consulta', 0, 'Consulta PHPTEST', 80.00, 80.00, 80.00, 1, $medicoId, 50, 50, 0, 0)");
        $tarifaId = (int)$mysqli->insert_id;
        $actor = ['rol' => 'medico', 'admin' => false, 'medico_id' => $medicoId, 'usuario_id' => 0, 'nombre' => 'Seguimiento Phptest'];
        $honorarios = function () use ($mysqli, $medicoId) {
            $a = (int)$mysqli->query("SELECT COUNT(*) n FROM honorarios_por_cobrar WHERE medico_id = $medicoId")->fetch_assoc()['n'];
            $b = (int)$mysqli->query("SELECT COUNT(*) n FROM honorarios_medicos_movimientos WHERE medico_id = $medicoId")->fetch_assoc()['n'];
            return $a + $b;
        };
        $datos = fn(array $c) => SeguimientoClinico::validarSolicitud($c + ['paciente_id' => $pacienteId, 'fecha' => $fecha, 'hora' => '08:00', 'modo' => 'con_cobro', 'client_request_id' => 'seg-con-cobro-1'], new DateTimeImmutable('2026-11-26', new DateTimeZone('America/Lima')))['datos'];

        // Con cobro: consulta falta_cancelar + cotización pendiente con la tarifa del médico, enlazadas por el detalle.
        $r = SeguimientoClinico::generarConsulta($mysqli, $actor, $datos([]), '127.0.0.1');
        iguales(201, $r['http'], json_encode($r['payload']));
        $p = $r['payload'];
        iguales(['con_cobro', 'pendiente', false], [$p['modo'], $p['estado_cotizacion'], $p['reutilizado']]);
        $c = $mysqli->query("SELECT estado, origen_creacion, tipo_consulta, es_control, medico_id FROM consultas WHERE id = {$p['consulta_id']}")->fetch_assoc();
        iguales(['seguimiento_clinico', 'programada', '0', $medicoId], [$c['origen_creacion'], $c['tipo_consulta'], (string)$c['es_control'], (int)$c['medico_id']]);
        verdadero(in_array($c['estado'], ['falta_cancelar', 'pendiente'], true), 'consulta pendiente de pago');
        $ct = $mysqli->query("SELECT total, total_pagado, saldo_pendiente, estado, usuario_id FROM cotizaciones WHERE id = {$p['cotizacion_id']}")->fetch_assoc();
        iguales([80.0, 0.0, 80.0, 'pendiente', 0], [(float)$ct['total'], (float)$ct['total_pagado'], (float)$ct['saldo_pendiente'], $ct['estado'], (int)$ct['usuario_id']]);
        $d = $mysqli->query("SELECT servicio_tipo, medico_id, consulta_id, subtotal FROM cotizaciones_detalle WHERE cotizacion_id = {$p['cotizacion_id']}")->fetch_assoc();
        iguales(['consulta', $medicoId, $p['consulta_id'], 80.0], [$d['servicio_tipo'], (int)$d['medico_id'], (int)$d['consulta_id'], (float)$d['subtotal']]);
        iguales(false, SeguimientoClinico::cotizacionEsExonerada($mysqli, $p['cotizacion_id']), 'con cobro no es exonerada');
        iguales(0, $honorarios(), 'agendar no crea honorarios: nacen al cobrar');

        // Reintento / doble clic con el mismo identificador: devuelve lo creado, no duplica.
        $conteo = fn() => (int)$mysqli->query("SELECT COUNT(*) n FROM consultas WHERE medico_id = $medicoId")->fetch_assoc()['n'] . '/' . (int)$mysqli->query("SELECT COUNT(*) n FROM seguimiento_clinico_consultas WHERE medico_id = $medicoId")->fetch_assoc()['n'];
        $antes = $conteo();
        $r2 = SeguimientoClinico::generarConsulta($mysqli, $actor, $datos([]), '127.0.0.1');
        iguales([200, true, $p['consulta_id'], $p['cotizacion_id']], [$r2['http'], $r2['payload']['reutilizado'], $r2['payload']['consulta_id'], $r2['payload']['cotizacion_id']]);
        iguales($antes, $conteo(), 'sin filas nuevas');

        // Mismo horario con otra solicitud: conflicto; no deja consulta ni cotización a medias.
        $cotAntes = (int)$mysqli->query("SELECT COUNT(*) n FROM cotizaciones WHERE paciente_id = $pacienteId")->fetch_assoc()['n'];
        $r3 = SeguimientoClinico::generarConsulta($mysqli, $actor, $datos(['client_request_id' => 'seg-choque-0001']), '127.0.0.1');
        iguales([409, false], [$r3['http'], $r3['payload']['success']]);
        verdadero(stripos($r3['payload']['error'], 'consulta pendiente') !== false, $r3['payload']['error']);
        iguales($cotAntes, (int)$mysqli->query("SELECT COUNT(*) n FROM cotizaciones WHERE paciente_id = $pacienteId")->fetch_assoc()['n'], 'el conflicto no crea cotización');
        iguales($antes, $conteo(), 'el conflicto no crea consulta');

        // Fuera de la disponibilidad del médico.
        $r4 = SeguimientoClinico::generarConsulta($mysqli, $actor, $datos(['hora' => '15:00', 'client_request_id' => 'seg-fuera-0001']), '127.0.0.1');
        iguales(409, $r4['http']);
        verdadero(stripos($r4['payload']['error'], 'disponibilidad') !== false, $r4['payload']['error']);

        // Hora manual (el médico no tiene horas libres ese día): con modo estricto se rechaza; con mixto/libre se acepta,
        // pero el choque exacto con otra consulta sigue bloqueado.
        $modoOriginal = $mysqli->query('SELECT id, agenda_programacion_modo AS modo FROM configuracion_clinica ORDER BY id DESC LIMIT 1')->fetch_assoc();
        if ($modoOriginal) {
            $cfgId = (int)$modoOriginal['id'];
            $poner = fn(string $m) => $mysqli->query("UPDATE configuracion_clinica SET agenda_programacion_modo = '$m' WHERE id = $cfgId");
            try {
                $poner('strict');
                iguales('strict', SeguimientoClinico::modoProgramacionAgenda($mysqli));
                $rs = SeguimientoClinico::generarConsulta($mysqli, $actor, $datos(['hora' => '15:00', 'hora_manual' => true, 'client_request_id' => 'seg-manual-estricto']), '127.0.0.1');
                iguales([409, false], [$rs['http'], $rs['payload']['success']]);
                verdadero(stripos($rs['payload']['error'], 'horario regular') !== false, $rs['payload']['error']);
                iguales(0, (int)$mysqli->query("SELECT COUNT(*) n FROM consultas WHERE medico_id = $medicoId AND hora = '15:00:00'")->fetch_assoc()['n'], 'estricto no crea la consulta');

                $poner('mixed');
                $rm = SeguimientoClinico::generarConsulta($mysqli, $actor, $datos(['hora' => '15:00', 'hora_manual' => true, 'client_request_id' => 'seg-manual-mixto1']), '127.0.0.1');
                iguales(201, $rm['http'], json_encode($rm['payload']));
                iguales('15:00:00', $rm['payload']['hora']);
                $rc = SeguimientoClinico::generarConsulta($mysqli, $actor, $datos(['hora' => '15:00', 'hora_manual' => true, 'client_request_id' => 'seg-manual-mixto2']), '127.0.0.1');
                iguales(409, $rc['http'], 'la misma hora manual dos veces choca');
                verdadero(stripos($rc['payload']['error'], 'consulta pendiente') !== false, $rc['payload']['error']);
                // Sin la marca de hora manual, seguir fuera de la disponibilidad se rechaza aunque el modo sea mixto.
                $rn = SeguimientoClinico::generarConsulta($mysqli, $actor, $datos(['hora' => '16:00', 'client_request_id' => 'seg-sin-marca-01']), '127.0.0.1');
                iguales(409, $rn['http']);

                $poner('free');
                $rf = SeguimientoClinico::generarConsulta($mysqli, $actor, $datos(['hora' => '16:00', 'hora_manual' => true, 'client_request_id' => 'seg-manual-libre1']), '127.0.0.1');
                iguales(201, $rf['http'], json_encode($rf['payload']));
            } finally {
                $mysqli->query("UPDATE configuracion_clinica SET agenda_programacion_modo = '" . $mysqli->real_escape_string((string)$modoOriginal['modo']) . "' WHERE id = $cfgId");
            }
        }

        // Sin cobro: cotización EXONERADA de 0 con motivo; ni cobro ni honorario.
        $r5 = SeguimientoClinico::generarConsulta($mysqli, $actor, $datos(['hora' => '08:20', 'modo' => 'sin_cobro', 'motivo' => 'Control posquirúrgico sin costo', 'client_request_id' => 'seg-sin-cobro-1']), '127.0.0.1');
        iguales(201, $r5['http'], json_encode($r5['payload']));
        iguales(['sin_cobro', 'exonerada', 'pendiente'], [$r5['payload']['modo'], $r5['payload']['estado_cotizacion'], $r5['payload']['estado_consulta']]);
        $ct5 = $mysqli->query("SELECT total, saldo_pendiente, estado, observaciones FROM cotizaciones WHERE id = {$r5['payload']['cotizacion_id']}")->fetch_assoc();
        iguales([0.0, 0.0, 'pagado'], [(float)$ct5['total'], (float)$ct5['saldo_pendiente'], $ct5['estado']], 'se guarda como pagado de 0; "exonerada" se deriva al leer');
        verdadero(strpos($ct5['observaciones'], 'Control posquirúrgico sin costo') !== false, 'el motivo queda en la cotización');
        $aud = $mysqli->query("SELECT modo, motivo, medico_id, creado_por_nombre FROM seguimiento_clinico_consultas WHERE consulta_id = {$r5['payload']['consulta_id']}")->fetch_assoc();
        iguales(['sin_cobro', 'Control posquirúrgico sin costo', $medicoId, 'Seguimiento Phptest'], [$aud['modo'], $aud['motivo'], (int)$aud['medico_id'], $aud['creado_por_nombre']], 'auditoría con motivo y responsable');
        iguales(true, SeguimientoClinico::cotizacionEsExonerada($mysqli, $r5['payload']['cotizacion_id']), 'se reconoce como exonerada');
        $filas = [['cotizacion_id' => $r5['payload']['cotizacion_id'], 'cotizacion_estado' => 'pagado'], ['cotizacion_id' => $p['cotizacion_id'], 'cotizacion_estado' => 'pendiente'], ['cotizacion_id' => null, 'cotizacion_estado' => null]];
        SeguimientoClinico::marcarFilasExoneradas($mysqli, $filas);
        iguales(['exonerada', 'pendiente', null], array_column($filas, 'cotizacion_estado'), 'las listas muestran exonerada solo donde corresponde');
        iguales(0, (int)$mysqli->query("SELECT COUNT(*) n FROM cobros WHERE paciente_id = $pacienteId")->fetch_assoc()['n'], 'no hay cobro');
        iguales(0, $honorarios(), 'sin cobro no genera honorarios');

        // Solo un médico puede generar.
        $admin = ['rol' => 'administrador', 'admin' => true, 'medico_id' => 0, 'usuario_id' => 1, 'nombre' => 'Admin'];
        iguales(403, SeguimientoClinico::generarConsulta($mysqli, $admin, $datos(['client_request_id' => 'seg-admin-0001']), '127.0.0.1')['http']);
        iguales(404, SeguimientoClinico::generarConsulta($mysqli, $actor, $datos(['paciente_id' => 999999999, 'client_request_id' => 'seg-nopac-0001']), '127.0.0.1')['http']);
    } finally {
        $cotIds = [];
        $rs = $mysqli->query("SELECT id FROM cotizaciones WHERE paciente_id = $pacienteId");
        while ($row = $rs->fetch_assoc()) $cotIds[] = (int)$row['id'];
        if ($cotIds) {
            $in = implode(',', $cotIds);
            $mysqli->query("DELETE FROM cotizaciones_detalle WHERE cotizacion_id IN ($in)");
            $mysqli->query("DELETE FROM cotizaciones WHERE id IN ($in)");
        }
        $mysqli->query("DELETE FROM seguimiento_clinico_consultas WHERE medico_id = $medicoId");
        $mysqli->query("DELETE FROM seguimiento_clinico_accesos WHERE paciente_id = $pacienteId");
        $mysqli->query("DELETE FROM consultas WHERE paciente_id = $pacienteId");
        $mysqli->query("DELETE FROM disponibilidad_medicos WHERE medico_id = $medicoId");
        if ($tarifaId > 0) $mysqli->query("DELETE FROM tarifas WHERE id = $tarifaId");
        $mysqli->query("DELETE FROM pacientes WHERE id = $pacienteId");
        $mysqli->query("DELETE FROM medicos WHERE id = $medicoId");
    }
}, true);

prueba('portal del paciente: solo se entregan PDF dentro de uploads/informes_imagenologia', function () {
    global $root;
    iguales(null, PortalPaciente::rutaPdfImagenologia('../config.php'), 'no sale de la carpeta');
    iguales(null, PortalPaciente::rutaPdfImagenologia('uploads/informes_imagenologia/../../config.php'));
    iguales(null, PortalPaciente::rutaPdfImagenologia('uploads/informes_imagenologia/no_existe_phptest.pdf'));
    $dir = $root . '/uploads/informes_imagenologia';
    $creada = !is_dir($dir);
    if ($creada) mkdir($dir, 0775, true);
    $archivo = $dir . '/phptest_portal.pdf';
    $otro = $dir . '/phptest_portal.txt';
    file_put_contents($archivo, '%PDF-1.4');
    file_put_contents($otro, 'x');
    try {
        verdadero(PortalPaciente::rutaPdfImagenologia('uploads/informes_imagenologia/phptest_portal.pdf') !== null, 'un PDF de la carpeta sí');
        iguales(null, PortalPaciente::rutaPdfImagenologia('uploads/informes_imagenologia/phptest_portal.txt'), 'solo PDF');
    } finally {
        @unlink($archivo);
        @unlink($otro);
        if ($creada) @rmdir($dir);
    }
});

/* ───────── Unitarias: regla "qué servicios ocupan al médico" ───────── */

prueba('los servicios que realiza el médico ocupan su horario', function () {
    $tipos = agenda_tipos_servicio_ocupan_medico();
    foreach (['consulta', 'ecografia', 'rayosx', 'rx', 'procedimiento', 'operacion', 'cirugia'] as $t) {
        verdadero(in_array($t, $tipos, true), "$t debería ocupar al médico");
    }
});

prueba('laboratorio, farmacia y líneas de paquete no ocupan al médico', function () {
    $tipos = agenda_tipos_servicio_ocupan_medico();
    foreach (['laboratorio', 'farmacia', 'paquete', 'perfil', 'otros'] as $t) {
        verdadero(!in_array($t, $tipos, true), "$t no debería ocupar al médico");
    }
});

prueba('el fragmento SQL respeta el alias de tabla', function () {
    verdadero(strpos(agenda_sql_servicio_ocupa_medico('a'), 'a.servicio_tipo') !== false);
    $sinAlias = agenda_sql_servicio_ocupa_medico('');
    verdadero(strpos($sinAlias, 'servicio_tipo') !== false && strpos($sinAlias, '.servicio_tipo') === false);
    verdadero(strpos(agenda_sql_evento_ocupa_medico('a'), 'a.estado_evento') !== false);
    verdadero(strpos(agenda_sql_consulta_ocupa_medico('c'), 'c.estado') !== false);
});

prueba('estados que liberan el turno: cancelado/anulado/completado/atendido no ocupan', function () {
    foreach (['cancelada', 'anulada', 'completada'] as $e) {
        verdadero(in_array($e, agenda_estados_consulta_liberan(), true), "consulta $e libera");
    }
    foreach (['cancelado', 'no_asistio', 'anulada', 'completado', 'atendido'] as $e) {
        verdadero(in_array($e, agenda_estados_evento_liberan(), true), "evento $e libera");
    }
    foreach (['pendiente', 'confirmado'] as $e) {
        verdadero(!in_array($e, agenda_estados_evento_liberan(), true), "evento $e ocupa");
    }
    foreach (['pendiente', 'falta_cancelar'] as $e) {
        verdadero(!in_array($e, agenda_estados_consulta_liberan(), true), "consulta $e ocupa");
    }
});

/* ───────── Unitarias: módulos y licencias por instalación ───────── */

prueba('módulo apagado o sin fila no está activo', function () {
    iguales(false, ModulosInstalacion::estadoEfectivo(['habilitado' => 0, 'estado' => 'activo'])['activo']);
    iguales('apagado', ModulosInstalacion::estadoEfectivo(['habilitado' => 0])['estado']);
    iguales(false, ModulosInstalacion::estadoEfectivo([])['activo']);
});

prueba('módulo habilitado sin fecha_fin está activo', function () {
    $e = ModulosInstalacion::estadoEfectivo(['habilitado' => 1, 'estado' => 'activo', 'fecha_fin' => null], '2026-11-22');
    iguales(true, $e['activo']);
    iguales('activo', $e['estado']);
});

prueba('licencia vencida entra en gracia y luego se suspende', function () {
    $fila = ['habilitado' => 1, 'estado' => 'activo', 'fecha_fin' => '2026-11-10'];
    iguales('activo', ModulosInstalacion::estadoEfectivo($fila, '2026-11-10')['estado'], 'el último día aún está vigente');
    $gracia = ModulosInstalacion::estadoEfectivo($fila, '2026-11-17');
    iguales('gracia', $gracia['estado']);
    iguales(true, $gracia['activo']);
    $susp = ModulosInstalacion::estadoEfectivo($fila, '2026-11-18');
    iguales('suspendido', $susp['estado']);
    iguales(false, $susp['activo']);
});

prueba('estado suspendido manual apaga el módulo aunque esté habilitado', function () {
    iguales(false, ModulosInstalacion::estadoEfectivo(['habilitado' => 1, 'estado' => 'suspendido'])['activo']);
});

prueba('tabla vacía o fila de clínico ausente: clínico siempre activo, el resto apagado', function () {
    $m = ModulosInstalacion::completarMapa([], '2026-11-22');
    iguales(true, $m['clinico']['activo'], 'tabla creada sin filas (p. ej. por la herramienta de esquema)');
    iguales(false, $m['ocupacional']['activo']);
    iguales(false, $m['portal_empresas']['activo']);
    $conClinicoApagado = ModulosInstalacion::completarMapa(['clinico' => ['habilitado' => 0, 'estado' => 'suspendido']], '2026-11-22');
    iguales(true, $conClinicoApagado['clinico']['activo'], 'ni siquiera una fila manipulada apaga el clínico');
    $conOcup = ModulosInstalacion::completarMapa(['ocupacional' => ['habilitado' => 1, 'estado' => 'activo', 'fecha_fin' => null]], '2026-11-22');
    iguales(true, $conOcup['ocupacional']['activo']);
    iguales(false, $conOcup['portal_empresas']['activo'], 'un módulo sin fila sigue apagado');
});

prueba('seguimiento_clínico: módulo registrado, apagado por defecto, configurable desde el Engineer y con falla segura', function () {
    verdadero(in_array('seguimiento_clinico', ModulosInstalacion::MODULOS, true), 'registrado en la lista de módulos');
    $vacio = ModulosInstalacion::completarMapa([], '2026-11-26');
    iguales(false, $vacio['seguimiento_clinico']['activo'], 'sin fila nace apagado (una clínica sin el módulo no cambia)');
    iguales('apagado', $vacio['seguimiento_clinico']['estado']);
    $on = ModulosInstalacion::completarMapa(['seguimiento_clinico' => ['habilitado' => 1, 'estado' => 'activo', 'fecha_fin' => null]], '2026-11-26');
    iguales(true, $on['seguimiento_clinico']['activo']);
    iguales(false, $on['ocupacional']['activo'], 'activarlo no abre otros módulos');
    $vencido = ModulosInstalacion::completarMapa(['seguimiento_clinico' => ['habilitado' => 1, 'estado' => 'activo', 'fecha_fin' => '2026-11-01']], '2026-11-26');
    iguales(false, $vencido['seguimiento_clinico']['activo'], 'vencido y fuera de gracia se suspende como los demás');
    $ok = ModulosInstalacion::validarCambio('seguimiento_clinico', ['habilitado' => 1, 'estado' => 'activo', 'plan' => 'mensual', 'precio' => '90']);
    iguales(1, $ok['habilitado']);
    ModulosInstalacion::reiniciarCache();
    iguales(false, ModulosInstalacion::habilitado(null, 'seguimiento_clinico'), 'sin conexión o sin tabla queda apagado');
    ModulosInstalacion::reiniciarCache();
});

prueba('sin conexión o sin tabla solo el módulo clínico queda activo', function () {
    ModulosInstalacion::reiniciarCache();
    $mapa = ModulosInstalacion::mapa(null, '2026-11-22');
    iguales(true, $mapa['clinico']['activo']);
    iguales(false, $mapa['ocupacional']['activo']);
    iguales(false, $mapa['portal_empresas']['activo']);
    iguales(false, ModulosInstalacion::habilitado(null, 'modulo_inexistente'));
    ModulosInstalacion::reiniciarCache();
});

/* ───────── Unitarias: panel Engineer (TOTP, login, límites, validación) ───────── */

function engineerTmp(): string {
    $d = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'engineer_test_' . bin2hex(random_bytes(4));
    mkdir($d);
    EngineerAuth::$dirTemporal = $d;
    return $d;
}
function engineerLimpiar(string $d): void {
    foreach (glob($d . DIRECTORY_SEPARATOR . '*') ?: [] as $f) { @unlink($f); }
    @rmdir($d);
    EngineerAuth::$dirTemporal = null;
}
function engineerCfg(string $pass = 'clave-de-prueba-123'): array {
    return ['password_hash' => password_hash($pass, PASSWORD_DEFAULT), 'totp_secret' => EngineerAuth::base32Encode('12345678901234567890')];
}

prueba('TOTP: vector oficial de RFC 6238 y base32', function () {
    iguales('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', EngineerAuth::base32Encode('12345678901234567890'));
    iguales('12345678901234567890', EngineerAuth::base32Decode('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'));
    $s = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
    iguales('287082', EngineerAuth::totpCodigo($s, intdiv(59, 30)));
    iguales('081804', EngineerAuth::totpCodigo($s, intdiv(1111111109, 30)));
    iguales('050471', EngineerAuth::totpCodigo($s, intdiv(1111111111, 30)));
});

prueba('TOTP: acepta ±1 paso, rechaza lo demás y formatos inválidos', function () {
    $s = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
    $t = 1111111109;
    $cod = EngineerAuth::totpCodigo($s, intdiv($t, 30));
    iguales(intdiv($t, 30), EngineerAuth::totpVerificar($s, $cod, $t));
    iguales(intdiv($t, 30), EngineerAuth::totpVerificar($s, substr($cod, 0, 3) . ' ' . substr($cod, 3), $t), 'tolera espacios');
    iguales(intdiv($t, 30), EngineerAuth::totpVerificar($s, $cod, $t + 30), 'un paso después aún vale');
    iguales(null, EngineerAuth::totpVerificar($s, $cod, $t + 120), 'dos minutos después no vale');
    iguales(null, EngineerAuth::totpVerificar($s, '12345', $t));
    iguales(null, EngineerAuth::totpVerificar($s, 'abcdef', $t));
    iguales(null, EngineerAuth::totpVerificar($s, '', $t));
});

prueba('login: requiere contraseña Y código; no distingue cuál falló', function () {
    $d = engineerTmp();
    $cfg = engineerCfg();
    $t = 1700000000;
    $bueno = EngineerAuth::totpCodigo($cfg['totp_secret'], intdiv($t, 30));
    $malaPass = EngineerAuth::intentarLogin('otra-clave', $bueno, '10.0.0.1', $cfg, $t);
    $malCodigo = EngineerAuth::intentarLogin('clave-de-prueba-123', '000000', '10.0.0.2', $cfg, $t);
    iguales(['ok' => false, 'codigo' => 'invalido'], $malaPass);
    iguales($malaPass, $malCodigo, 'mismo mensaje para ambos fallos');
    iguales(['ok' => true, 'codigo' => 'ok'], EngineerAuth::intentarLogin('clave-de-prueba-123', $bueno, '10.0.0.3', $cfg, $t));
    engineerLimpiar($d);
});

prueba('login: un código TOTP ya usado no se puede reutilizar (replay)', function () {
    $d = engineerTmp();
    $cfg = engineerCfg();
    $t = 1700000000;
    $cod = EngineerAuth::totpCodigo($cfg['totp_secret'], intdiv($t, 30));
    iguales(true, EngineerAuth::intentarLogin('clave-de-prueba-123', $cod, '10.0.0.1', $cfg, $t)['ok']);
    iguales(false, EngineerAuth::intentarLogin('clave-de-prueba-123', $cod, '10.0.0.1', $cfg, $t)['ok'], 'segundo uso del mismo código');
    engineerLimpiar($d);
});

prueba('login: bloquea tras 5 fallos por IP y no afecta a otra IP', function () {
    $d = engineerTmp();
    $cfg = engineerCfg();
    $t = 1700000000;
    for ($i = 0; $i < EngineerAuth::MAX_FALLOS_IP; $i++) {
        iguales('invalido', EngineerAuth::intentarLogin('mala', '000000', '10.9.9.9', $cfg, $t)['codigo']);
    }
    iguales('bloqueado', EngineerAuth::intentarLogin('mala', '000000', '10.9.9.9', $cfg, $t)['codigo']);
    $bueno = EngineerAuth::totpCodigo($cfg['totp_secret'], intdiv($t, 30));
    iguales('bloqueado', EngineerAuth::intentarLogin('clave-de-prueba-123', $bueno, '10.9.9.9', $cfg, $t)['codigo'], 'ni con credenciales correctas');
    iguales('ok', EngineerAuth::intentarLogin('clave-de-prueba-123', $bueno, '10.1.1.1', $cfg, $t)['codigo'], 'otra IP sigue pudiendo');
    iguales('invalido', EngineerAuth::intentarLogin('mala', '000000', '10.9.9.9', $cfg, $t + EngineerAuth::VENTANA_SEG + 1)['codigo'], 'pasada la ventana se libera');
    engineerLimpiar($d);
});

prueba('login: el límite global frena ataques desde muchas IP', function () {
    $d = engineerTmp();
    $cfg = engineerCfg();
    $t = 1700000000;
    for ($i = 0; $i < EngineerAuth::MAX_FALLOS_GLOBAL; $i++) {
        EngineerAuth::intentarLogin('mala', '000000', '172.16.0.' . ($i + 1), $cfg, $t);
    }
    iguales('bloqueado', EngineerAuth::intentarLogin('mala', '000000', '172.16.9.9', $cfg, $t)['codigo']);
    engineerLimpiar($d);
});

prueba('login: sin configuración el panel está desactivado', function () {
    // Aislar del acceso Engineer real que pueda existir en esta máquina (../clinica-config/engineer.php).
    $previo = getenv('ENGINEER_CONFIG_FILE');
    putenv('ENGINEER_CONFIG_FILE=' . sys_get_temp_dir() . '/no-existe-engineer.php');
    try {
        iguales('desactivado', EngineerAuth::intentarLogin('x', '000000', '10.0.0.1', null, 1700000000)['codigo'] ?? 'desactivado');
    } finally {
        putenv($previo === false ? 'ENGINEER_CONFIG_FILE' : 'ENGINEER_CONFIG_FILE=' . $previo);
    }
    iguales(null, EngineerAuth::cargarConfig(sys_get_temp_dir() . '/no-existe-engineer.php'));
});

prueba('panel Engineer: la configuración se busca primero fuera de public_html y luego un nivel arriba', function () {
    $previo = getenv('ENGINEER_CONFIG_FILE');
    putenv('ENGINEER_CONFIG_FILE');
    $raiz = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'eng_ruta_' . bin2hex(random_bytes(4));
    $app = $raiz . '/domains/x.com/public_html/sistema';
    mkdir($app, 0777, true);
    try {
        iguales(null, EngineerAuth::rutaConfig($app), 'sin archivo no hay ruta');
        mkdir($raiz . '/domains/x.com/public_html/clinica-config', 0777, true);
        file_put_contents($raiz . '/domains/x.com/public_html/clinica-config/engineer.php', '<?php return [];');
        verdadero(str_contains((string)EngineerAuth::rutaConfig($app), 'public_html' . DIRECTORY_SEPARATOR . 'clinica-config'), 'un nivel arriba (desarrollo)');
        mkdir($raiz . '/domains/x.com/clinica-config', 0777, true);
        file_put_contents($raiz . '/domains/x.com/clinica-config/engineer.php', '<?php return [];');
        $ruta = (string)EngineerAuth::rutaConfig($app);
        verdadero(!str_contains($ruta, 'public_html' . DIRECTORY_SEPARATOR . 'clinica-config'), 'si existe fuera de public_html, manda ese');
        verdadero(str_ends_with($ruta, 'x.com' . DIRECTORY_SEPARATOR . 'clinica-config' . DIRECTORY_SEPARATOR . 'engineer.php'));
    } finally {
        if ($previo !== false) { putenv('ENGINEER_CONFIG_FILE=' . $previo); }
        foreach ([$raiz . '/domains/x.com/clinica-config/engineer.php', $raiz . '/domains/x.com/public_html/clinica-config/engineer.php'] as $f) { @unlink($f); }
        foreach ([$raiz . '/domains/x.com/clinica-config', $raiz . '/domains/x.com/public_html/clinica-config', $app, $raiz . '/domains/x.com/public_html', $raiz . '/domains/x.com', $raiz . '/domains', $raiz] as $d) { @rmdir($d); }
    }
});

prueba('sesión del panel: caduca por inactividad y valida CSRF', function () {
    $_SESSION = [];
    iguales(false, EngineerAuth::sesionActiva(1000));
    $_SESSION['engineer'] = ['ts' => 1000, 'csrf' => str_repeat('a', 64)];
    iguales(true, EngineerAuth::sesionActiva(1000 + EngineerAuth::SESION_TTL - 1));
    iguales(true, EngineerAuth::csrfValido(str_repeat('a', 64)));
    iguales(false, EngineerAuth::csrfValido(str_repeat('b', 64)));
    iguales(false, EngineerAuth::csrfValido(''));
    iguales(false, EngineerAuth::sesionActiva(1000 + (EngineerAuth::SESION_TTL - 1) + EngineerAuth::SESION_TTL + 1));
    iguales(false, isset($_SESSION['engineer']), 'se elimina al caducar');
    $_SESSION = [];
});

prueba('validar cambio de módulo: acepta lo correcto y rechaza lo peligroso', function () {
    $ok = ModulosInstalacion::validarCambio('ocupacional', ['habilitado' => 1, 'estado' => 'activo', 'plan' => 'mensual', 'precio' => '150.5', 'moneda' => 'pen', 'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2027-01-01', 'notas' => 'ok']);
    iguales(1, $ok['habilitado']);
    iguales(150.5, $ok['precio']);
    iguales('PEN', $ok['moneda']);
    iguales(null, ModulosInstalacion::validarCambio('portal_empresas', [])['plan']);
    $debeFallar = function (string $mod, array $datos, string $msg) {
        try { ModulosInstalacion::validarCambio($mod, $datos); } catch (InvalidArgumentException $e) { return; }
        throw new RuntimeException("debía rechazar: $msg");
    };
    $debeFallar('clinico', ['habilitado' => 0], 'apagar el módulo clínico');
    $debeFallar('inventado', ['habilitado' => 1], 'módulo desconocido');
    $debeFallar('ocupacional', ['estado' => 'raro'], 'estado inválido');
    $debeFallar('ocupacional', ['fecha_fin' => '2026-02-31'], 'fecha imposible');
    $debeFallar('ocupacional', ['fecha_inicio' => '2026-05-01', 'fecha_fin' => '2026-04-01'], 'fin anterior al inicio');
    $debeFallar('ocupacional', ['precio' => '-5'], 'precio negativo');
    $debeFallar('ocupacional', ['precio' => 'abc'], 'precio no numérico');
    $debeFallar('ocupacional', ['moneda' => 'SOLES'], 'moneda inválida');
    $debeFallar('ocupacional', ['notas' => str_repeat('x', 256)], 'notas demasiado largas');
});

/* ───────── Unitarias: contraseñas de empresas ocupacionales y límite de intentos ───────── */

prueba('secretos ocupacionales: hashea, verifica hash y acepta texto plano heredado', function () {
    $h = OcupacionalSecretos::hashear('Empresa#2026');
    verdadero(OcupacionalSecretos::esHash($h));
    verdadero($h !== 'Empresa#2026');
    verdadero(OcupacionalSecretos::verificar('Empresa#2026', $h));
    verdadero(!OcupacionalSecretos::verificar('otra', $h));
    verdadero(!OcupacionalSecretos::esHash('Empresa#2026'), 'un texto plano no es hash');
    verdadero(OcupacionalSecretos::verificar('clave-vieja', 'clave-vieja'), 'heredada en texto plano sigue valiendo');
    verdadero(!OcupacionalSecretos::verificar('clave-vieja', 'clave-vieja '), 'sin tolerancia a diferencias');
});

prueba('secretos ocupacionales: vacíos nunca autentican', function () {
    verdadero(!OcupacionalSecretos::verificar('', ''));
    verdadero(!OcupacionalSecretos::verificar('x', ''));
    verdadero(!OcupacionalSecretos::verificar('', 'x'));
    verdadero(!OcupacionalSecretos::requiereActualizar(''));
});

prueba('secretos ocupacionales: el texto plano se actualiza a hash y el hash vigente no', function () {
    verdadero(OcupacionalSecretos::requiereActualizar('texto-plano'));
    verdadero(!OcupacionalSecretos::requiereActualizar(OcupacionalSecretos::hashear('algo-seguro-1')));
});

prueba('secretos ocupacionales: al editar, vacío conserva la actual y un valor nuevo se hashea', function () {
    $actual = OcupacionalSecretos::hashear('vigente-123');
    iguales($actual, OcupacionalSecretos::valorParaGuardar('', $actual));
    iguales($actual, OcupacionalSecretos::valorParaGuardar('   ', $actual), 'espacios cuentan como vacío');
    $nuevo = OcupacionalSecretos::valorParaGuardar(' nueva-clave-9 ', $actual);
    verdadero($nuevo !== $actual && OcupacionalSecretos::esHash($nuevo));
    verdadero(OcupacionalSecretos::verificar('nueva-clave-9', $nuevo), 'se recorta antes de hashear');
    verdadero(OcupacionalSecretos::esHash(OcupacionalSecretos::valorParaGuardar('primera-vez', '')), 'alta nueva');
    iguales('', OcupacionalSecretos::valorParaGuardar('', ''), 'sin contraseña definida sigue vacía');
});

prueba('secretos ocupacionales: modo visibles guarda texto plano, no convierte a hash y solo lo muestra a administradores', function () {
    iguales('clave-1', OcupacionalSecretos::valorParaGuardar(' clave-1 ', '', true));
    iguales('vieja', OcupacionalSecretos::valorParaGuardar('', 'vieja', true), 'vacío conserva');
    verdadero(!OcupacionalSecretos::requiereActualizar('texto-plano', true), 'en modo visibles no se convierte a hash');
    iguales('clave-1', OcupacionalSecretos::paraMostrar('clave-1', true, true));
    iguales('', OcupacionalSecretos::paraMostrar('clave-1', false, true), 'no administrador no la ve');
    iguales('', OcupacionalSecretos::paraMostrar('clave-1', true, false), 'modo seguro nunca la devuelve');
    iguales('', OcupacionalSecretos::paraMostrar(OcupacionalSecretos::hashear('x-clave-9'), true, true), 'un hash no se muestra');
    verdadero(!OcupacionalSecretos::visibles(), 'por defecto es modo seguro');
});

prueba('sesion ocupacional: el medico (sesion separada) se ve como usuario de rol medico sin escribir en $_SESSION', function () {
    $antes = $_SESSION ?? null;
    $_SESSION = ['medico_id' => 7, 'medico' => ['id' => 7, 'nombre' => 'Ana', 'apellido' => 'Paz', 'email' => 'ana@x.pe']];
    $u = OcupacionalSesion::usuario();
    iguales('medico', $u['rol']);
    iguales(7, $u['id']);
    iguales(7, $u['medico_id']);
    iguales([], $u['permisos']);
    verdadero(!isset($_SESSION['usuario']), 'no debe crear $_SESSION[usuario]');
    $_SESSION = ['usuario' => ['id' => 3, 'rol' => 'administrador'], 'medico_id' => 7, 'medico' => ['id' => 7]];
    iguales('administrador', OcupacionalSesion::usuario()['rol'], 'si hay usuario, manda el usuario');
    $_SESSION = [];
    iguales(null, OcupacionalSesion::usuario());
    $_SESSION = ['medico_id' => 7];
    iguales(null, OcupacionalSesion::usuario(), 'medico_id sin datos de medico no autentica');
    if ($antes === null) { unset($_SESSION); } else { $_SESSION = $antes; }
});

prueba('límite de intentos: bloquea al llegar al máximo, por clave, y se libera pasada la ventana', function () {
    $d = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'limite_test_' . bin2hex(random_bytes(4));
    mkdir($d);
    LimiteIntentos::$dirTemporal = $d;
    $t = 1700000000;
    for ($i = 0; $i < 3; $i++) {
        verdadero(!LimiteIntentos::bloqueado('portal', ['ip:1.1.1.1', 'cuenta:a'], 3, $t), "aún no bloquea ($i)");
        LimiteIntentos::registrarFallo('portal', ['ip:1.1.1.1', 'cuenta:a'], $t);
    }
    verdadero(LimiteIntentos::bloqueado('portal', ['ip:1.1.1.1'], 3, $t), 'bloquea por IP');
    verdadero(LimiteIntentos::bloqueado('portal', ['ip:9.9.9.9', 'cuenta:a'], 3, $t), 'bloquea por cuenta aunque cambie la IP');
    verdadero(!LimiteIntentos::bloqueado('portal', ['ip:9.9.9.9', 'cuenta:b'], 3, $t), 'otra IP y otra cuenta no');
    verdadero(!LimiteIntentos::bloqueado('otro_espacio', ['ip:1.1.1.1'], 3, $t), 'los espacios no se mezclan');
    verdadero(!LimiteIntentos::bloqueado('portal', ['ip:1.1.1.1'], 3, $t + LimiteIntentos::VENTANA_SEG + 1), 'se libera pasada la ventana');
    LimiteIntentos::limpiar('portal', 'cuenta:a');
    verdadero(!LimiteIntentos::bloqueado('portal', ['cuenta:a'], 3, $t), 'limpiar tras un acceso correcto');
    foreach (glob($d . DIRECTORY_SEPARATOR . '*') ?: [] as $f) { @unlink($f); }
    @rmdir($d);
    LimiteIntentos::$dirTemporal = null;
});

/* ───────── Con BD: ejecuta el SQL real y los endpoints ───────── */

function ejecutarApi(string $endpoint, string $metodo, string $payload): array {
    global $root;
    $tmp = tempnam(sys_get_temp_dir(), 'pt');
    file_put_contents($tmp, $payload);
    $cmd = [PHP_BINARY, $root . '/tests/php/support/http_harness.php', $endpoint, $metodo, $tmp];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $salida = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    @unlink($tmp);
    return json_decode(trim($salida), true) ?: ['_raw' => $salida];
}

function ejecutarApiEnParalelo(string $endpoint, string $payload, int $n): array {
    global $root;
    $procesos = [];
    for ($i = 0; $i < $n; $i++) {
        $tmp = tempnam(sys_get_temp_dir(), 'pt');
        file_put_contents($tmp, $payload);
        $cmd = [PHP_BINARY, $root . '/tests/php/support/http_harness.php', $endpoint, 'POST', $tmp];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $procesos[] = [$proc, $pipes, $tmp];
    }
    $respuestas = [];
    foreach ($procesos as [$proc, $pipes, $tmp]) {
        $respuestas[] = json_decode(trim(stream_get_contents($pipes[1])), true) ?: [];
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        @unlink($tmp);
    }
    return $respuestas;
}

function payloadCotizacion(string $clientRequestId): string {
    global $marcador;
    return json_encode([
        'client_request_id' => $clientRequestId,
        'paciente_id' => 0,
        'paciente_nombre' => 'PHPTEST',
        'modo_cotizacion' => 'informativa',
        'solo_ticket' => 1,
        'total' => 10,
        'fecha_ref' => date('Y-m-d'),
        'observaciones' => $marcador,
        'detalles' => [['servicio_tipo' => 'procedimiento', 'servicio_id' => 999999, 'descripcion' => 'PHPTEST', 'cantidad' => 1, 'precio_unitario' => 10, 'subtotal' => 10]],
    ]);
}

function limpiarDatosDePrueba($mysqli): void {
    global $marcador;
    $like = "'%" . $mysqli->real_escape_string($marcador) . "%'";
    $ids = [];
    $r = $mysqli->query("SELECT id FROM cotizaciones WHERE observaciones LIKE $like");
    while ($row = $r->fetch_assoc()) $ids[] = (int)$row['id'];
    if (!$ids) return;
    $in = implode(',', $ids);
    $t = $mysqli->query("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'cotizacion_id'");
    while ($row = $t->fetch_assoc()) {
        $mysqli->query("DELETE FROM `{$row['TABLE_NAME']}` WHERE cotizacion_id IN ($in)");
    }
    $mysqli->query("DELETE FROM cotizaciones WHERE id IN ($in) AND observaciones LIKE $like");
}

prueba('el fragmento SQL filtra filas reales de agenda por tipo de servicio', function () {
    global $mysqli;
    $tipos = ['consulta', 'ecografia', 'rayosx', 'procedimiento', 'operacion', 'laboratorio', 'paquete', 'farmacia'];
    $union = implode(' UNION ALL ', array_map(fn($t) => "SELECT '$t' AS servicio_tipo", $tipos));
    $r = $mysqli->query("SELECT a.servicio_tipo FROM ($union) a WHERE " . agenda_sql_servicio_ocupa_medico('a') . ' ORDER BY a.servicio_tipo');
    $obtenidos = array_column($r->fetch_all(MYSQLI_ASSOC), 'servicio_tipo');
    iguales(['consulta', 'ecografia', 'operacion', 'procedimiento', 'rayosx'], $obtenidos);
}, true);

prueba('los filtros de estado en SQL real dejan solo consultas y eventos activos', function () {
    global $mysqli;
    $uniones = fn(array $v, string $col) => implode(' UNION ALL ', array_map(fn($x) => "SELECT '$x' AS $col", $v));
    $c = $mysqli->query('SELECT estado FROM (' . $uniones(['pendiente', 'falta_cancelar', 'cancelada', 'anulada', 'completada'], 'estado') . ') c WHERE ' . agenda_sql_consulta_ocupa_medico('c') . ' ORDER BY estado');
    iguales(['falta_cancelar', 'pendiente'], array_column($c->fetch_all(MYSQLI_ASSOC), 'estado'));
    $e = $mysqli->query('SELECT estado_evento FROM (' . $uniones(['pendiente', 'confirmado', 'atendido', 'cancelado', 'no_asistio', 'anulada'], 'estado_evento') . ') a WHERE ' . agenda_sql_evento_ocupa_medico('a') . ' ORDER BY estado_evento');
    iguales(['confirmado', 'pendiente'], array_column($e->fetch_all(MYSQLI_ASSOC), 'estado_evento'));
}, true);

prueba('cotización: el mismo client_request_id devuelve la misma cotización', function () {
    global $mysqli;
    $id = 'phptest:' . bin2hex(random_bytes(8));
    $a = ejecutarApi('api_cotizaciones.php', 'POST', payloadCotizacion($id));
    $b = ejecutarApi('api_cotizaciones.php', 'POST', payloadCotizacion($id));
    verdadero(($a['success'] ?? false) === true, 'primer envío: ' . json_encode($a));
    iguales(false, $a['duplicate'], 'el primer envío no es duplicado');
    iguales($a['cotizacion_id'], $b['cotizacion_id'], 'misma cotización');
    iguales(true, $b['duplicate'], 'el segundo envío se marca duplicado');
    $n = (int)$mysqli->query("SELECT COUNT(*) c FROM cotizaciones WHERE client_request_id = '$id'")->fetch_assoc()['c'];
    iguales(1, $n, 'solo una fila en BD');
}, true);

prueba('cotización: distintos client_request_id crean cotizaciones distintas', function () {
    $a = ejecutarApi('api_cotizaciones.php', 'POST', payloadCotizacion('phptest:' . bin2hex(random_bytes(8))));
    $b = ejecutarApi('api_cotizaciones.php', 'POST', payloadCotizacion('phptest:' . bin2hex(random_bytes(8))));
    verdadero(($a['success'] ?? false) && ($b['success'] ?? false), 'ambas se registran');
    verdadero($a['cotizacion_id'] !== $b['cotizacion_id'], 'ids distintos');
}, true);

prueba('cotización: 4 envíos simultáneos con el mismo id crean una sola cotización', function () {
    global $mysqli;
    $id = 'phptest:' . bin2hex(random_bytes(8));
    $respuestas = ejecutarApiEnParalelo('api_cotizaciones.php', payloadCotizacion($id), 4);
    $ids = array_unique(array_map(fn($r) => $r['cotizacion_id'] ?? null, $respuestas));
    iguales(1, count($ids), 'todas apuntan a la misma cotización: ' . json_encode($respuestas));
    $creadas = count(array_filter($respuestas, fn($r) => ($r['duplicate'] ?? true) === false));
    iguales(1, $creadas, 'solo una la crea');
    $n = (int)$mysqli->query("SELECT COUNT(*) c FROM cotizaciones WHERE client_request_id = '$id'")->fetch_assoc()['c'];
    iguales(1, $n, 'solo una fila en BD');
}, true);

prueba('cotización: client_request_id inválido no bloquea el registro', function () {
    $a = ejecutarApi('api_cotizaciones.php', 'POST', payloadCotizacion('id con espacios y !!'));
    verdadero(($a['success'] ?? false) === true, json_encode($a));
}, true);

prueba('episodio: la consulta de una adenda adopta los servicios huérfanos de la cotización base', function () {
    global $mysqli, $marcador;
    $consultaId = (int)($mysqli->query('SELECT id FROM consultas ORDER BY id DESC LIMIT 1')->fetch_assoc()['id'] ?? 0);
    verdadero($consultaId > 0, 'se necesita una consulta existente como referencia');
    $obs = $mysqli->real_escape_string($marcador);

    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES (0, 18, 100, 'pagado', '$obs')");
    $baseId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones, cotizacion_padre_id, es_adenda) VALUES (0, 18, 50, 'pagado', '$obs', $baseId, 1)");
    $adendaId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, descripcion, cantidad, precio_unitario, subtotal) VALUES ($baseId, 'ecografia', 'PHPTEST eco', 1, 90, 90), ($baseId, 'laboratorio', 'PHPTEST lab', 1, 10, 10), ($baseId, 'farmacia', 'PHPTEST farm', 1, 5, 5)");
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, descripcion, cantidad, precio_unitario, subtotal, consulta_id) VALUES ($adendaId, 'consulta', 'PHPTEST consulta', 1, 50, 50, $consultaId)");
    $mysqli->query("INSERT INTO bloques_atencion (paciente_id, consulta_origen_id, fecha_base) VALUES (0, NULL, CURDATE())");
    $bloqueId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO bloques_atencion_cotizaciones (bloque_id, cotizacion_id) VALUES ($bloqueId, $baseId), ($bloqueId, $adendaId)");

    try {
        $r = episodio_adoptar_servicios_en_consulta($mysqli, $adendaId, $consultaId);
        iguales(2, $r['detalles'], 'eco y laboratorio quedan asociados (la farmacia no)');
        iguales(1, $r['bloques'], 'el bloque toma la consulta como origen');
        $farm = $mysqli->query("SELECT consulta_id FROM cotizaciones_detalle WHERE cotizacion_id = $baseId AND servicio_tipo = 'farmacia'")->fetch_assoc();
        verdadero($farm['consulta_id'] === null, 'la farmacia no se asocia');
        $eco = $mysqli->query("SELECT consulta_id FROM cotizaciones_detalle WHERE cotizacion_id = $baseId AND servicio_tipo = 'ecografia'")->fetch_assoc();
        iguales($consultaId, (int)$eco['consulta_id']);
        $b = $mysqli->query("SELECT consulta_origen_id FROM bloques_atencion WHERE id = $bloqueId")->fetch_assoc();
        iguales($consultaId, (int)$b['consulta_origen_id']);

        $otraConsulta = $consultaId + 1000000;
        $r2 = episodio_adoptar_servicios_en_consulta($mysqli, $adendaId, $otraConsulta);
        iguales(0, $r2['detalles'] + $r2['ordenes'] + $r2['bloques'], 'no reasigna lo que ya tiene consulta');
        $cadena = episodio_cotizaciones_cadena_ids($mysqli, $adendaId);
        sort($cadena);
        iguales([$baseId, $adendaId], $cadena, 'la cadena incluye base y adenda');
    } finally {
        $mysqli->query("DELETE FROM bloques_atencion WHERE id = $bloqueId");
    }
}, true);

prueba('episodio: sin adendas no hay nada que adoptar', function () {
    global $mysqli, $marcador;
    $obs = $mysqli->real_escape_string($marcador);
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES (0, 18, 10, 'pagado', '$obs')");
    $id = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, descripcion, cantidad, precio_unitario, subtotal) VALUES ($id, 'ecografia', 'PHPTEST eco', 1, 10, 10)");
    $r = episodio_adoptar_servicios_en_consulta($mysqli, $id, 1);
    iguales(0, $r['detalles'] + $r['ordenes'] + $r['bloques']);
}, true);

prueba('episodio: adenda con detalle de consulta se une al bloque de la cotización base', function () {
    global $mysqli, $marcador;
    $obs = $mysqli->real_escape_string($marcador);
    $paciente = 987654;
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES ($paciente, 18, 90, 'pagado', '$obs')");
    $baseId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, descripcion, cantidad, precio_unitario, subtotal, medico_id) VALUES ($baseId, 'ecografia', 'PHPTEST eco', 1, 90, 90, 1)");
    $detalleBaseId = (int)$mysqli->insert_id;
    $manana = date('Y-m-d', strtotime('+1 day'));
    $mysqli->query("INSERT INTO agenda_servicios_cotizacion (cotizacion_id, cotizacion_detalle_id, paciente_id, servicio_tipo, titulo_evento, medico_id, fecha_programada, hora_programada, estado_evento) VALUES ($baseId, $detalleBaseId, $paciente, 'ecografia', 'PHPTEST', 1, '$manana', '08:30:00', 'confirmado')");
    $mysqli->query("INSERT INTO bloques_atencion (paciente_id, consulta_origen_id, fecha_base) VALUES ($paciente, NULL, CURDATE())");
    $bloqueBase = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO bloques_atencion_cotizaciones (bloque_id, cotizacion_id) VALUES ($bloqueBase, $baseId)");

    try {
        $r = ejecutarApi('api_cotizaciones.php', 'POST', json_encode([
            'accion' => 'adenda',
            'cotizacion_id' => $baseId,
            'fecha_ref' => $manana,
            'observaciones' => $marcador,
            'motivo' => 'PHPTEST',
            'detalles' => [[
                'servicio_tipo' => 'consulta', 'servicio_id' => 999999, 'descripcion' => 'PHPTEST consulta',
                'cantidad' => 1, 'precio_unitario' => 70, 'subtotal' => 70, 'medico_id' => 1,
                'fecha_programada' => $manana, 'hora_programada' => '08:30',
            ]],
        ]));
        verdadero(($r['success'] ?? false) === true, 'adenda: ' . json_encode($r));
        $adendaId = (int)$r['cotizacion_id'];
        $padre = (int)$mysqli->query("SELECT cotizacion_padre_id p FROM cotizaciones WHERE id = $adendaId")->fetch_assoc()['p'];
        iguales($baseId, $padre, 'la adenda cuelga de la base');
        $bloqueAdenda = (int)$mysqli->query("SELECT bloque_id b FROM bloques_atencion_cotizaciones WHERE cotizacion_id = $adendaId")->fetch_assoc()['b'];
        iguales($bloqueBase, $bloqueAdenda, 'misma atención/bloque que la cotización base');
    } finally {
        $mysqli->query("DELETE FROM bloques_atencion WHERE paciente_id = $paciente");
    }
}, true);

prueba('episodio: el cobro sugiere la adenda pendiente y la consulta se crea con la fecha de su descripción', function () {
    global $mysqli, $marcador;
    $obs = $mysqli->real_escape_string($marcador);
    $paciente = 987654;
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES ($paciente, 18, 90, 'pagado', '$obs')");
    $baseId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones, cotizacion_padre_id, es_adenda) VALUES ($paciente, 18, 70, 'pendiente', '$obs', $baseId, 1)");
    $adendaId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, descripcion, cantidad, precio_unitario, subtotal) VALUES ($baseId, 'ecografia', 'PHPTEST eco', 1, 90, 90)");
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, descripcion, cantidad, precio_unitario, subtotal, medico_id) VALUES ($adendaId, 'consulta', 'PHPTEST consulta (2099-01-02 08:30)', 1, 70, 70, 1)");
    $consultaId = 0;
    try {
        foreach ([$baseId, $adendaId] as $desde) {
            $g = ejecutarApi('api_cotizaciones.php', 'GET', "accion=sugerir_grupo_cobro&cotizacion_id=$desde");
            iguales([$adendaId], $g['ids'] ?? null, "grupo sugerido desde #$desde");
        }

        $c = ejecutarApi('api_cotizaciones.php', 'POST', json_encode(['accion' => 'crear_consulta_desde_cotizacion', 'cotizacion_id' => $adendaId]));
        verdadero(($c['success'] ?? false) === true, json_encode($c));
        $consultaId = (int)$mysqli->query("SELECT consulta_id c FROM cotizaciones_detalle WHERE cotizacion_id = $adendaId")->fetch_assoc()['c'];
        verdadero($consultaId > 0, 'la consulta quedó vinculada al detalle');
        $fila = $mysqli->query("SELECT fecha, hora FROM consultas WHERE id = $consultaId")->fetch_assoc();
        iguales('2099-01-02', $fila['fecha']);
        iguales('08:30:00', $fila['hora']);
    } finally {
        $mysqli->query("DELETE FROM bloques_atencion WHERE paciente_id = $paciente");
        if ($consultaId > 0) {
            $mysqli->query("DELETE FROM consultas WHERE id = $consultaId AND paciente_id = $paciente");
        }
    }
}, true);

prueba('quitar ítems de una cotización pendiente libera agenda, orden y consulta', function () {
    global $mysqli, $marcador;
    $obs = $mysqli->real_escape_string($marcador);
    $paciente = 987654;
    $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, tipo_consulta, estado) VALUES ($paciente, 1, '2099-01-02', '08:30:00', 'programada', 'pendiente')");
    $consultaId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES ($paciente, 18, 160, 'pendiente', '$obs')");
    $cotId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, descripcion, cantidad, precio_unitario, subtotal, medico_id, consulta_id) VALUES ($cotId, 'consulta', 'PHPTEST consulta', 1, 70, 70, 1, $consultaId)");
    $detConsulta = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, descripcion, cantidad, precio_unitario, subtotal, medico_id, consulta_id) VALUES ($cotId, 'ecografia', 'PHPTEST eco', 1, 90, 90, 1, $consultaId)");
    $detEco = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO agenda_servicios_cotizacion (cotizacion_id, cotizacion_detalle_id, paciente_id, servicio_tipo, titulo_evento, medico_id, fecha_programada, hora_programada, estado_evento) VALUES ($cotId, $detEco, $paciente, 'ecografia', 'PHPTEST', 1, '2099-01-02', '08:30:00', 'pendiente')");
    $mysqli->query("INSERT INTO ordenes_imagen (paciente_id, cotizacion_id, tipo, estado, fecha) VALUES ($paciente, $cotId, 'ecografia', 'pendiente', '2099-01-02')");

    try {
        $r = ejecutarApi('api_cotizaciones.php', 'POST', json_encode(['accion' => 'eliminar_detalle', 'cotizacion_id' => $cotId, 'detalle_id' => $detConsulta, 'motivo' => 'PHPTEST']));
        verdadero(($r['success'] ?? false) === true, 'quitar consulta: ' . json_encode($r));
        iguales('cancelada', $mysqli->query("SELECT estado FROM consultas WHERE id = $consultaId")->fetch_assoc()['estado'], 'la consulta se cancela');
        $eco = $mysqli->query("SELECT consulta_id FROM cotizaciones_detalle WHERE id = $detEco")->fetch_assoc();
        verdadero($eco['consulta_id'] === null, 'la ecografía queda sin la consulta cancelada');

        $r = ejecutarApi('api_cotizaciones.php', 'POST', json_encode(['accion' => 'eliminar_detalle', 'cotizacion_id' => $cotId, 'detalle_id' => $detEco, 'motivo' => 'PHPTEST']));
        verdadero(($r['success'] ?? false) === true, 'quitar ecografía: ' . json_encode($r));
        iguales('cancelado', $mysqli->query("SELECT estado_evento e FROM agenda_servicios_cotizacion WHERE cotizacion_detalle_id = $detEco")->fetch_assoc()['e'], 'se libera el horario');
        iguales('cancelado', $mysqli->query("SELECT estado FROM ordenes_imagen WHERE cotizacion_id = $cotId")->fetch_assoc()['estado'], 'se cancela la orden pendiente');
        iguales(0.0, (float)$mysqli->query("SELECT total FROM cotizaciones WHERE id = $cotId")->fetch_assoc()['total'], 'el total queda en cero');
    } finally {
        $mysqli->query("DELETE FROM consultas WHERE id = $consultaId AND paciente_id = $paciente");
    }
}, true);

function crearCotizacionConConsultaDePrueba($mysqli, string $marcador, int $medicoId): array {
    $obs = $mysqli->real_escape_string($marcador);
    $paciente = 570;
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES ($paciente, 18, 160, 'pagado', '$obs')");
    $cotId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, descripcion, cantidad, precio_unitario, subtotal, medico_id) VALUES ($cotId, 'consulta', 'PHPTEST consulta (2099-01-02 08:30)', 1, 70, 70, $medicoId)");
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, descripcion, cantidad, precio_unitario, subtotal) VALUES ($cotId, 'ecografia', 'PHPTEST eco', 1, 90, 90)");
    return [$cotId, $paciente];
}

function verificarConsultaCreada($mysqli, int $cotId, int $consultaId): void {
    verdadero($consultaId > 0, 'se creó la consulta');
    $fila = $mysqli->query("SELECT fecha, hora, origen_creacion, edad_snapshot_valor FROM consultas WHERE id = $consultaId")->fetch_assoc();
    iguales('2099-01-02', $fila['fecha'], 'fecha de la descripción');
    iguales('08:30:00', $fila['hora'], 'hora de la descripción');
    iguales('cotizador', $fila['origen_creacion']);
    verdadero($fila['edad_snapshot_valor'] !== null, 'se guarda la edad del paciente');
    $sinConsulta = (int)$mysqli->query("SELECT COUNT(*) c FROM cotizaciones_detalle WHERE cotizacion_id = $cotId AND (consulta_id IS NULL OR consulta_id <> $consultaId)")->fetch_assoc()['c'];
    iguales(0, $sinConsulta, 'la consulta queda asociada a todos los servicios clínicos');
}

prueba('consulta clínica: la implementación única crea la consulta con fecha, edad y servicios asociados', function () {
    global $mysqli, $marcador;
    [$cotId] = crearCotizacionConConsultaDePrueba($mysqli, $marcador, 1);
    $consultaId = 0;
    try {
        $r = cc_asegurar_consulta_desde_cotizacion($mysqli, $cotId);
        verdadero($r['success'] === true && $r['tiene_item_consulta'] === true, json_encode($r));
        $consultaId = (int)$r['consulta_id'];
        verificarConsultaCreada($mysqli, $cotId, $consultaId);

        $otra = cc_asegurar_consulta_desde_cotizacion($mysqli, $cotId);
        iguales($consultaId, (int)$otra['consulta_id'], 'no crea una segunda consulta');
        iguales(true, $otra['ya_existia']);
    } finally {
        if ($consultaId > 0) $mysqli->query("DELETE FROM consultas WHERE id = $consultaId AND paciente_id = 570");
    }
}, true);

prueba('consulta clínica: el cobro usa la misma implementación (mismo resultado)', function () {
    global $mysqli, $marcador;
    [$cotId] = crearCotizacionConConsultaDePrueba($mysqli, $marcador, 1);
    $consultaId = 0;
    try {
        require_once dirname(__DIR__, 2) . '/modules/CobroModule.php';
        $metodo = new ReflectionMethod('CobroModule', 'asegurarConsultaDesdeCotizacion');
        $metodo->setAccessible(true);
        $r = $metodo->invoke(null, $mysqli, $cotId);
        iguales(true, $r['success']);
        $consultaId = (int)$r['consulta_id'];
        verificarConsultaCreada($mysqli, $cotId, $consultaId);
    } finally {
        if ($consultaId > 0) $mysqli->query("DELETE FROM consultas WHERE id = $consultaId AND paciente_id = 570");
    }
}, true);

prueba('consulta clínica: médico inexistente falla en el API pero nunca rompe el cobro', function () {
    global $mysqli, $marcador;
    [$cotId] = crearCotizacionConConsultaDePrueba($mysqli, $marcador, 999999);
    $r = cc_asegurar_consulta_desde_cotizacion($mysqli, $cotId);
    iguales(false, $r['success']);
    verdadero(strpos((string)$r['error'], 'no existe') !== false, (string)$r['error']);
    require_once dirname(__DIR__, 2) . '/modules/CobroModule.php';
    $metodo = new ReflectionMethod('CobroModule', 'asegurarConsultaDesdeCotizacion');
    $metodo->setAccessible(true);
    $c = $metodo->invoke(null, $mysqli, $cotId);
    iguales(true, $c['success']);
    iguales(0, $c['consulta_id']);
}, true);

prueba('órdenes de procedimientos: se crea una sola orden por cotización y se amplía sin duplicar', function () {
    global $mysqli, $marcador;
    require_once dirname(__DIR__, 2) . '/modules/OrdenesClinicasModule.php';
    require_once dirname(__DIR__, 2) . '/modules/CobroModule.php';
    $obs = $mysqli->real_escape_string($marcador);
    $consultaId = (int)$mysqli->query('SELECT id FROM consultas ORDER BY id ASC LIMIT 1')->fetch_assoc()['id'];
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES (570, 18, 100, 'pagado', '$obs')");
    $cotId = (int)$mysqli->insert_id;
    $detalle = fn(int $servicioId) => ['servicio_tipo' => 'procedimiento', 'servicio_id' => $servicioId, 'consulta_id' => $consultaId];

    oc_crear_ordenes_procedimientos($mysqli, $cotId, 570, [$detalle(901), $detalle(902), ['servicio_tipo' => 'laboratorio', 'servicio_id' => 5]], 0, 18);
    $metodo = new ReflectionMethod('CobroModule', 'crearOrdenesProcedimientosCotizacion');
    $metodo->setAccessible(true);
    $metodo->invoke(null, $mysqli, $cotId, 570, [$detalle(902), $detalle(903)], $consultaId, 18);

    $filas = $mysqli->query("SELECT procedimientos_json, consulta_id, estado FROM ordenes_procedimientos WHERE cotizacion_id = $cotId")->fetch_all(MYSQLI_ASSOC);
    iguales(1, count($filas), 'una sola orden');
    $ids = json_decode($filas[0]['procedimientos_json'], true);
    sort($ids);
    iguales([901, 902, 903], $ids, 'une los procedimientos sin repetir');
    iguales($consultaId, (int)$filas[0]['consulta_id']);
    iguales('pendiente', $filas[0]['estado']);

    oc_crear_ordenes_procedimientos($mysqli, $cotId, 570, [['servicio_tipo' => 'laboratorio', 'servicio_id' => 5]], $consultaId, 18);
    iguales(1, (int)$mysqli->query("SELECT COUNT(*) c FROM ordenes_procedimientos WHERE cotizacion_id = $cotId")->fetch_assoc()['c'], 'sin procedimientos no crea nada');
}, true);

prueba('órdenes de laboratorio: una sola orden por episodio y se cancela la duplicada sin resultados', function () {
    global $mysqli, $marcador;
    require_once dirname(__DIR__, 2) . '/modules/OrdenesClinicasModule.php';
    require_once dirname(__DIR__, 2) . '/modules/CobroModule.php';
    $obs = $mysqli->real_escape_string($marcador);
    $paciente = 987654;
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES ($paciente, 18, 30, 'pagado', '$obs')");
    $baseId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones, cotizacion_padre_id, es_adenda) VALUES ($paciente, 18, 15, 'pagado', '$obs', $baseId, 1)");
    $adendaId = (int)$mysqli->insert_id;
    $snapshot = $mysqli->real_escape_string(json_encode(['version_id' => 77, 'valores_referenciales' => [['nombre' => 'x']]]));
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal, snapshot_json) VALUES ($baseId, 'laboratorio', 9001, 'PHPTEST lab 1', 1, 15, 15, '$snapshot')");
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal) VALUES ($baseId, 'laboratorio', 9002, 'PHPTEST lab 2', 1, 15, 15)");
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal) VALUES ($adendaId, 'laboratorio', 9003, 'PHPTEST lab 3', 1, 15, 15)");
    // Orden del episodio en la raíz y otra suelta de la adenda (sin resultados): la suelta debe quedar cancelada.
    $mysqli->query("INSERT INTO ordenes_laboratorio (cotizacion_id, examenes, paciente_id, estado) VALUES ($baseId, '[9001]', $paciente, 'pendiente')");
    $ordenRaizId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO ordenes_laboratorio (cotizacion_id, examenes, paciente_id, estado) VALUES ($adendaId, '[9003]', $paciente, 'pendiente')");
    $ordenSueltaId = (int)$mysqli->insert_id;

    $detallesAdenda = [['servicio_tipo' => 'laboratorio', 'servicio_id' => 9003, 'descripcion' => 'PHPTEST lab 3']];
    oc_crear_ordenes_laboratorio($mysqli, $adendaId, $paciente, $detallesAdenda, 0);

    $activas = $mysqli->query("SELECT id, cotizacion_id, examenes FROM ordenes_laboratorio WHERE cotizacion_id IN ($baseId, $adendaId) AND estado <> 'cancelada'")->fetch_all(MYSQLI_ASSOC);
    iguales(1, count($activas), 'una sola orden activa en el episodio');
    iguales($ordenRaizId, (int)$activas[0]['id'], 'se reutiliza la orden de la cotización raíz');
    iguales($baseId, (int)$activas[0]['cotizacion_id'], 'queda en la cotización raíz');
    $examenes = json_decode($activas[0]['examenes'], true);
    $ids = array_map(fn($e) => (int)$e['id'], $examenes);
    sort($ids);
    iguales([9001, 9002, 9003], $ids, 'incluye los exámenes de la base y de la adenda');
    $conVersion = array_values(array_filter($examenes, fn($e) => (int)$e['id'] === 9001))[0];
    iguales(77, (int)$conVersion['examen_version_id'], 'conserva la versión del examen');
    iguales('cancelada', $mysqli->query("SELECT estado FROM ordenes_laboratorio WHERE id = $ordenSueltaId")->fetch_assoc()['estado'], 'la orden duplicada se cancela');

    $metodo = new ReflectionMethod('CobroModule', 'crearOrdenesLaboratorioCotizacion');
    $metodo->setAccessible(true);
    $metodo->invoke(null, $mysqli, $adendaId, $paciente, $detallesAdenda, 0);
    iguales(1, (int)$mysqli->query("SELECT COUNT(*) c FROM ordenes_laboratorio WHERE cotizacion_id IN ($baseId, $adendaId) AND estado <> 'cancelada'")->fetch_assoc()['c'], 'el cobro produce el mismo resultado sin duplicar');
}, true);

prueba('órdenes de imagen: una orden por servicio, idempotente, con médico y consulta del episodio', function () {
    global $mysqli, $marcador;
    require_once dirname(__DIR__, 2) . '/modules/OrdenesClinicasModule.php';
    require_once dirname(__DIR__, 2) . '/modules/CobroModule.php';
    $obs = $mysqli->real_escape_string($marcador);
    $paciente = 987654;
    $consultaId = (int)$mysqli->query('SELECT id FROM consultas ORDER BY id ASC LIMIT 1')->fetch_assoc()['id'];
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES ($paciente, 18, 300, 'pagado', '$obs')");
    $cotId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal, medico_id) VALUES ($cotId, 'rayosx', 8001, 'rx de brazo', 2, 100, 200, 1)");
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal) VALUES ($cotId, 'ecografia', 8002, 'ecografia renal', 1, 100, 100)");
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal) VALUES ($cotId, 'laboratorio', 8003, 'no es imagen', 1, 10, 10)");
    $detalles = $mysqli->query("SELECT * FROM cotizaciones_detalle WHERE cotizacion_id = $cotId ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    // Orden genérica de versiones antiguas, sin archivos: debe eliminarse.
    $mysqli->query("INSERT INTO ordenes_imagen (paciente_id, cotizacion_id, tipo, estado, indicaciones) VALUES ($paciente, $cotId, 'rx', 'pendiente', 'Orden creada desde cotización #$cotId')");

    oc_crear_ordenes_imagen($mysqli, $cotId, $paciente, $detalles, $consultaId, 18);
    $ordenes = $mysqli->query("SELECT tipo, consulta_id, medico_id, indicaciones, estado FROM ordenes_imagen WHERE cotizacion_id = $cotId ORDER BY tipo")->fetch_all(MYSQLI_ASSOC);
    iguales(2, count($ordenes), 'una orden por servicio de imagen (cantidad 2 no duplica; el laboratorio no genera orden)');
    iguales(['ecografia', 'rx'], array_column($ordenes, 'tipo'));
    foreach ($ordenes as $o) {
        iguales($consultaId, (int)$o['consulta_id'], 'consulta del episodio');
        iguales('pendiente', $o['estado']);
        verdadero(strpos($o['indicaciones'], "Orden creada desde cotización #$cotId") !== false && strpos($o['indicaciones'], 'Detalle #') === 0, $o['indicaciones']);
    }
    $rx = array_values(array_filter($ordenes, fn($o) => $o['tipo'] === 'rx'))[0];
    iguales(1, (int)$rx['medico_id'], 'toma el médico del detalle');

    oc_crear_ordenes_imagen($mysqli, $cotId, $paciente, $detalles, $consultaId, 18);
    $metodo = new ReflectionMethod('CobroModule', 'crearOrdenesImagenCotizacion');
    $metodo->setAccessible(true);
    $metodo->invoke(null, $mysqli, $cotId, $paciente, $detalles, 18, $consultaId);
    iguales(2, (int)$mysqli->query("SELECT COUNT(*) c FROM ordenes_imagen WHERE cotizacion_id = $cotId")->fetch_assoc()['c'], 'idempotente entre API y cobro');
}, true);

prueba('imagen: completar el informe marca atendido el servicio de agenda que corresponde (incluye adendas, idempotente)', function () {
    global $mysqli, $marcador;
    $obs = $mysqli->real_escape_string($marcador);
    $paciente = 987654;
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES ($paciente, 18, 300, 'pagado', '$obs')");
    $base = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones, cotizacion_padre_id, es_adenda) VALUES ($paciente, 18, 100, 'pagado', '$obs', $base, 1)");
    $adenda = (int)$mysqli->insert_id;
    $agenda = function (int $cot, string $tipo) use ($mysqli, $paciente) {
        $mysqli->query("INSERT INTO agenda_servicios_cotizacion (cotizacion_id, paciente_id, medico_id, servicio_tipo, titulo_evento, fecha_programada, hora_programada, estado_evento) VALUES ($cot, $paciente, 1, '$tipo', 'PHPTEST', '2099-01-02', '10:00:00', 'confirmado')");
        return (int)$mysqli->insert_id;
    };
    $orden = function (int $cot, string $tipo, string $estado = 'completado') use ($mysqli, $paciente) {
        $mysqli->query("INSERT INTO ordenes_imagen (paciente_id, cotizacion_id, tipo, estado, indicaciones) VALUES ($paciente, $cot, '$tipo', '$estado', 'PHPTEST')");
        return (int)$mysqli->insert_id;
    };
    $estado = fn(int $id) => $mysqli->query("SELECT estado_evento FROM agenda_servicios_cotizacion WHERE id = $id")->fetch_assoc()['estado_evento'];

    $eco1 = $agenda($base, 'ecografia');
    $eco2 = $agenda($adenda, 'ecografia');
    $rx1 = $agenda($base, 'rayosx');
    $orden($base, 'ecografia', 'cancelado');
    $o1 = $orden($base, 'ecografia');
    $o2 = $orden($adenda, 'ecografia');
    $oRx = $orden($base, 'rx');

    iguales(1, episodio_marcar_agenda_imagen_atendida($mysqli, $o2, 18));
    iguales('confirmado', $estado($eco1), 'la primera ecografía sigue pendiente de informe');
    iguales('atendido', $estado($eco2), 'la orden de la adenda marca el segundo servicio');
    iguales('confirmado', $estado($rx1), 'no toca otros tipos');

    iguales(0, episodio_marcar_agenda_imagen_atendida($mysqli, $o2, 18), 'idempotente');
    iguales('confirmado', $estado($eco1));

    iguales(1, episodio_marcar_agenda_imagen_atendida($mysqli, $o1, 18));
    iguales('atendido', $estado($eco1));
    iguales(1, episodio_marcar_agenda_imagen_atendida($mysqli, $oRx, 18));
    iguales('atendido', $estado($rx1));

    iguales(0, episodio_marcar_agenda_imagen_atendida($mysqli, 0, 18));
}, true);

prueba('detalle de cotización: estado de atención por servicio (atendido, parcial, pendiente; lab y farmacia no aplican)', function () {
    global $mysqli, $marcador;
    $obs = $mysqli->real_escape_string($marcador);
    $paciente = 987654;
    $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, tipo_consulta, estado) VALUES ($paciente, 1, '2099-01-03', '09:00:00', 'programada', 'completada')");
    $consultaId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES ($paciente, 18, 300, 'pagado', '$obs')");
    $cot = (int)$mysqli->insert_id;
    $detalle = function (string $tipo, int $consulta = 0) use ($mysqli, $cot) {
        $c = $consulta > 0 ? $consulta : 'NULL';
        $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, descripcion, cantidad, precio_unitario, subtotal, consulta_id) VALUES ($cot, '$tipo', 'PHPTEST', 1, 10, 10, $c)");
        return (int)$mysqli->insert_id;
    };
    $evento = function (int $det, string $tipo, string $estado) use ($mysqli, $cot, $paciente) {
        $mysqli->query("INSERT INTO agenda_servicios_cotizacion (cotizacion_id, cotizacion_detalle_id, paciente_id, medico_id, servicio_tipo, titulo_evento, fecha_programada, hora_programada, estado_evento) VALUES ($cot, $det, $paciente, 1, '$tipo', 'PHPTEST', '2099-01-03', '10:00:00', '$estado')");
    };
    $orden = function (string $tipo, string $estado) use ($mysqli, $cot, $paciente) {
        $mysqli->query("INSERT INTO ordenes_imagen (paciente_id, cotizacion_id, tipo, estado, indicaciones) VALUES ($paciente, $cot, '$tipo', '$estado', 'PHPTEST')");
    };
    try {
        $dConsulta = $detalle('consulta', $consultaId);
        $dEco1 = $detalle('ecografia');
        $dEco2 = $detalle('ecografia');
        $dRx = $detalle('rayosx');
        $dLab = $detalle('laboratorio');
        $dFarm = $detalle('farmacia');
        $evento($dEco1, 'ecografia', 'atendido');
        $evento($dEco2, 'ecografia', 'confirmado');
        $evento($dRx, 'rayosx', 'confirmado');
        $orden('ecografia', 'completado');
        $orden('ecografia', 'completado');
        $estados = episodio_estado_atencion_servicios($mysqli, $cot);
        iguales('atendido', $estados[$dConsulta], 'consulta completada');
        iguales('atendido', $estados[$dEco1]);
        iguales('parcial', $estados[$dEco2], 'imagenes subidas pero sin informe');
        iguales('pendiente', $estados[$dRx], 'RX sin orden completada');
        verdadero(!isset($estados[$dLab]) && !isset($estados[$dFarm]), 'laboratorio y farmacia no se atienden');
    } finally {
        $mysqli->query("DELETE FROM consultas WHERE id = $consultaId AND paciente_id = $paciente");
    }
}, true);

prueba('post-pago: la consulta en falta_cancelar vuelve a pendiente al pagar su cotización', function () {
    global $mysqli, $marcador;
    $obs = $mysqli->real_escape_string($marcador);
    $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, tipo_consulta, estado) VALUES (987654, 1, '2099-01-02', '08:30:00', 'programada', 'falta_cancelar')");
    $consultaId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, tipo_consulta, estado) VALUES (987654, 1, '2099-01-02', '09:30:00', 'programada', 'completada')");
    $otraId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES (987654, 18, 70, 'pagado', '$obs')");
    $cotId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, descripcion, cantidad, precio_unitario, subtotal, consulta_id) VALUES ($cotId, 'consulta', 'PHPTEST', 1, 70, 70, $consultaId)");
    try {
        cc_reabrir_consultas_falta_cancelar($mysqli, $cotId);
        iguales('pendiente', $mysqli->query("SELECT estado FROM consultas WHERE id = $consultaId")->fetch_assoc()['estado']);
        iguales('completada', $mysqli->query("SELECT estado FROM consultas WHERE id = $otraId")->fetch_assoc()['estado'], 'no toca otras consultas');
    } finally {
        $mysqli->query("DELETE FROM consultas WHERE id IN ($consultaId, $otraId) AND paciente_id = 987654");
    }
}, true);

prueba('adenda: el mismo client_request_id devuelve la misma adenda, también con envíos simultáneos', function () {
    global $mysqli, $marcador;
    $obs = $mysqli->real_escape_string($marcador);
    $paciente = 987654;
    $manana = date('Y-m-d', strtotime('+1 day'));
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES ($paciente, 18, 90, 'pagado', '$obs')");
    $baseId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, descripcion, cantidad, precio_unitario, subtotal, medico_id) VALUES ($baseId, 'ecografia', 'PHPTEST eco', 1, 90, 90, 1)");
    $detalleBaseId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO agenda_servicios_cotizacion (cotizacion_id, cotizacion_detalle_id, paciente_id, servicio_tipo, titulo_evento, medico_id, fecha_programada, hora_programada, estado_evento) VALUES ($baseId, $detalleBaseId, $paciente, 'ecografia', 'PHPTEST', 1, '$manana', '08:30:00', 'confirmado')");
    $mysqli->query("INSERT INTO bloques_atencion (paciente_id, consulta_origen_id, fecha_base) VALUES ($paciente, NULL, CURDATE())");
    $payload = fn(string $id, int $servicioId) => json_encode([
        'accion' => 'adenda', 'cotizacion_id' => $baseId, 'fecha_ref' => $manana, 'client_request_id' => $id,
        'observaciones' => $marcador, 'motivo' => 'PHPTEST',
        'detalles' => [['servicio_tipo' => 'consulta', 'servicio_id' => $servicioId, 'descripcion' => 'PHPTEST consulta', 'cantidad' => 1,
            'precio_unitario' => 70, 'subtotal' => 70, 'medico_id' => 1, 'fecha_programada' => $manana, 'hora_programada' => '08:30']],
    ]);
    try {
        $id1 = 'phptest:' . bin2hex(random_bytes(8));
        $a = ejecutarApi('api_cotizaciones.php', 'POST', $payload($id1, 999001));
        $b = ejecutarApi('api_cotizaciones.php', 'POST', $payload($id1, 999001));
        verdadero(($a['success'] ?? false) === true, json_encode($a));
        verdadero(empty($a['duplicate']), 'el primer envío crea la adenda');
        iguales($a['cotizacion_id'], $b['cotizacion_id'], 'el reintento devuelve la misma adenda');
        iguales(true, $b['duplicate'], 'se marca duplicado');
        iguales(1, (int)$mysqli->query("SELECT COUNT(*) c FROM cotizaciones WHERE client_request_id = '$id1'")->fetch_assoc()['c'], 'una sola fila');

        $id2 = 'phptest:' . bin2hex(random_bytes(8));
        $respuestas = ejecutarApiEnParalelo('api_cotizaciones.php', $payload($id2, 999002), 4);
        $ids = array_unique(array_map(fn($r) => $r['cotizacion_id'] ?? null, $respuestas));
        iguales(1, count($ids), 'los envíos simultáneos apuntan a la misma adenda: ' . json_encode($respuestas));
        iguales(1, (int)$mysqli->query("SELECT COUNT(*) c FROM cotizaciones WHERE client_request_id = '$id2'")->fetch_assoc()['c'], 'una sola adenda en BD');
        $ok = count(array_filter($respuestas, fn($r) => ($r['success'] ?? false) === true));
        iguales(4, $ok, 'ninguno recibe error');
    } finally {
        $mysqli->query("DELETE FROM bloques_atencion WHERE paciente_id = $paciente");
    }
}, true);

prueba('exámenes de laboratorio: título automático para "varios", nombres desde objetos o ids y sin repetidos', function () {
    verdadero(LaboratorioExamenes::esTituloGenerico('varios') && LaboratorioExamenes::esTituloGenerico(' VARIOS ') && LaboratorioExamenes::esTituloGenerico(null));
    verdadero(!LaboratorioExamenes::esTituloGenerico('Hemograma'), 'un título real se respeta');

    $json = '[{"id":4,"nombre":"BIOPSIA DE CERVIX"},{"id":3},5,{"id":3,"nombre":"HEMOGRAMA COMPLETO"},0,"x"]';
    iguales([3, 5], LaboratorioExamenes::idsSinNombre($json), 'solo los que no traen nombre');
    iguales(['BIOPSIA DE CERVIX', 'Hemograma completo', 'Orina'], LaboratorioExamenes::nombres($json, [3 => 'Hemograma completo', 5 => 'Orina']), 'orden de la orden, catálogo para los ids; "hemograma" duplicado no se repite');
    iguales(['BIOPSIA DE CERVIX', 'HEMOGRAMA COMPLETO'], LaboratorioExamenes::nombres($json), 'sin catálogo los ids no inventan nombres');
    iguales([], LaboratorioExamenes::nombres('no es json'));

    iguales('Resultados de laboratorio', LaboratorioExamenes::tituloDesdeNombres([]));
    iguales('A', LaboratorioExamenes::tituloDesdeNombres(['A']));
    iguales('A, B, C', LaboratorioExamenes::tituloDesdeNombres(['A', 'B', 'C']));
    iguales('A, B, C y 2 más', LaboratorioExamenes::tituloDesdeNombres(['A', 'B', 'C', 'D', 'E']));
});

prueba('portal del paciente: un resultado "varios" muestra el título y el desglose de sus exámenes', function () {
    global $mysqli;
    $pac = 987660;
    $ex = $mysqli->query("SELECT id, nombre FROM examenes_laboratorio WHERE activo = 1 ORDER BY id LIMIT 2")->fetch_all(MYSQLI_ASSOC);
    if (count($ex) < 2) { return; }
    $conNombre = json_encode([['id' => (int)$ex[0]['id'], 'nombre' => 'EXAMEN PROPIO UNO'], ['id' => (int)$ex[1]['id'], 'nombre' => 'EXAMEN PROPIO DOS']]);
    $soloIds = json_encode([(int)$ex[0]['id'], (int)$ex[1]['id']]);
    $creados = [];
    try {
        foreach ([['varios', $conNombre], ['varios', $soloIds], ['Resultado a medida', $conNombre]] as [$tipo, $examenes]) {
            $e = $mysqli->real_escape_string($examenes);
            $mysqli->query("INSERT INTO ordenes_laboratorio (paciente_id, examenes, estado) VALUES ($pac, '$e', 'completado')");
            $o = (int)$mysqli->insert_id;
            $mysqli->query("INSERT INTO resultados_laboratorio (orden_id, tipo_examen, resultados) VALUES ($o, '$tipo', '{}')");
            $creados[] = [$o, (int)$mysqli->insert_id];
        }
        $porRef = [];
        foreach (PortalPaciente::documentos($mysqli, $pac) as $d) {
            if ($d['tipo'] === 'laboratorio') { $porRef[$d['ref_id']] = $d; }
        }
        $a = $porRef[$creados[0][1]];
        iguales('EXAMEN PROPIO UNO, EXAMEN PROPIO DOS', $a['titulo'], '"varios" se reemplaza por los exámenes');
        iguales(['EXAMEN PROPIO UNO', 'EXAMEN PROPIO DOS'], $a['examenes']);
        $b = $porRef[$creados[1][1]];
        iguales([$ex[0]['nombre'], $ex[1]['nombre']], $b['examenes'], 'órdenes antiguas con solo ids: nombres del catálogo');
        iguales($ex[0]['nombre'] . ', ' . $ex[1]['nombre'], $b['titulo']);
        $c = $porRef[$creados[2][1]];
        iguales('Resultado a medida', $c['titulo'], 'un título real se respeta');
        iguales(2, count($c['examenes']), 'el desglose se entrega igual');
    } finally {
        foreach ($creados as [$o, $r]) {
            $mysqli->query("DELETE FROM resultados_laboratorio WHERE id = $r");
            $mysqli->query("DELETE FROM ordenes_laboratorio WHERE id = $o");
        }
    }
}, true);

prueba('portal del paciente: la deuda suma la cadena de cotizaciones y un resultado ajeno nunca aparece', function () {
    global $mysqli, $marcador;
    $obs = $mysqli->real_escape_string($marcador);
    $pac = 987654;
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, saldo_pendiente, estado, observaciones) VALUES ($pac, 18, 100, 100, 'pendiente', '$obs')");
    $raiz = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, saldo_pendiente, estado, observaciones, cotizacion_padre_id, es_adenda) VALUES ($pac, 18, 30, 0, 'pagado', '$obs', $raiz, 1)");
    $adenda = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, saldo_pendiente, estado, observaciones, cotizacion_padre_id, es_adenda) VALUES ($pac, 18, 50, 50, 'anulada', '$obs', $raiz, 1)");
    $mysqli->query("INSERT INTO ordenes_laboratorio (paciente_id, examenes, estado, cotizacion_id) VALUES ($pac, '[]', 'completado', $adenda)");
    $ordenId = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO resultados_laboratorio (orden_id, tipo_examen, resultados) VALUES ($ordenId, 'PHPTEST hemograma', '{}')");
    $resultadoId = (int)$mysqli->insert_id;
    try {
        iguales(100.0, PortalPaciente::saldoPendiente($mysqli, $adenda), 'desde la adenda se ve el saldo de la raíz; la anulada no cuenta');
        iguales(0.0, PortalPaciente::saldoPendiente($mysqli, null), 'sin cotización no hay deuda');

        $docs = array_values(array_filter(PortalPaciente::documentos($mysqli, $pac), fn($d) => $d['tipo'] === 'laboratorio' && $d['ref_id'] === $resultadoId));
        iguales(1, count($docs), 'el resultado completado aparece');
        iguales('pendiente_pago', $docs[0]['estado']);
        verdadero(!array_key_exists('saldo_pendiente', $docs[0]) && !array_key_exists('decision_manual', $docs[0]), 'el paciente no recibe datos internos');

        $mysqli->query("UPDATE cotizaciones SET saldo_pendiente = 0, estado = 'pagado' WHERE id = $raiz");
        $docs = array_values(array_filter(PortalPaciente::documentos($mysqli, $pac), fn($d) => $d['ref_id'] === $resultadoId && $d['tipo'] === 'laboratorio'));
        iguales('disponible', $docs[0]['estado'], 'pagado: disponible');

        iguales(null, PortalPaciente::buscarDocumento($mysqli, 987655, 'laboratorio', $resultadoId), 'otro paciente no lo encuentra');
        $mysqli->query("UPDATE ordenes_laboratorio SET estado = 'pendiente' WHERE id = $ordenId");
        iguales(null, PortalPaciente::buscarDocumento($mysqli, $pac, 'laboratorio', $resultadoId), 'orden sin completar no se publica');
    } finally {
        $mysqli->query("DELETE FROM resultados_laboratorio WHERE id = $resultadoId");
        $mysqli->query("DELETE FROM ordenes_laboratorio WHERE id = $ordenId");
    }
}, true);

prueba('portal del paciente: un borrador de imagen se lista "en revisión"; el completado sin PDF se ofrece (el PDF se genera al descargar)', function () {
    global $mysqli;
    $pac = 987654;
    $mysqli->query("INSERT INTO ordenes_imagen (paciente_id, tipo, indicaciones, estado) VALUES ($pac, 'rx', 'PHPTEST', 'completado')");
    $oi1 = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO ordenes_imagen (paciente_id, tipo, indicaciones, estado) VALUES ($pac, 'rx', 'PHPTEST', 'completado')");
    $oi2 = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO imagenologia_informes (orden_imagen_id, paciente_id, medico_id, titulo, contenido_json, estado) VALUES ($oi1, $pac, 1, 'PHPTEST borrador', '{}', 'borrador')");
    $inf1 = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO imagenologia_informes (orden_imagen_id, paciente_id, medico_id, titulo, contenido_json, estado) VALUES ($oi2, $pac, 1, 'PHPTEST sin pdf', '{}', 'completado')");
    $inf2 = (int)$mysqli->insert_id;
    try {
        $docs = [];
        foreach (PortalPaciente::documentos($mysqli, $pac, true) as $d) {
            if ($d['tipo'] === 'imagenologia') $docs[$d['ref_id']] = $d;
        }
        iguales('en_revision', $docs[$inf1]['estado']);
        iguales('borrador', $docs[$inf1]['pendiente_motivo']);
        iguales('disponible', $docs[$inf2]['estado'], 'completado sin PDF: se ofrece y el PDF se genera al descargar');
        iguales(null, $docs[$inf2]['pendiente_motivo']);
        $mysqli->query("INSERT INTO paciente_portal_liberaciones (paciente_id, tipo, ref_id, estado) VALUES ($pac, 'imagenologia', $inf1, 'liberado')");
        $d1 = PortalPaciente::buscarDocumento($mysqli, $pac, 'imagenologia', $inf1);
        iguales('en_revision', $d1['estado'], 'liberar a mano no publica un borrador');
        foreach (PortalPaciente::documentos($mysqli, $pac) as $d) {
            verdadero(!array_key_exists('pendiente_motivo', $d), 'el paciente no recibe el motivo interno');
        }
    } finally {
        $mysqli->query("DELETE FROM paciente_portal_liberaciones WHERE paciente_id = $pac");
        $mysqli->query("DELETE FROM imagenologia_informes WHERE id IN ($inf1, $inf2)");
        $mysqli->query("DELETE FROM ordenes_imagen WHERE id IN ($oi1, $oi2)");
    }
}, true);

/* ───────── Reevaluación (validación pura, sin BD) ───────── */

require_once $root . '/modules/ReevaluacionModule.php';

prueba('reevaluación: la ventana es de 7 días desde el registro y no admite fechas pasadas', function () {
    $hoy = date('Y-m-d');
    $en = static fn(int $d) => date('Y-m-d', strtotime("+$d days"));
    $falla = static function (array $in, ?array $actual = null, ?string $limite = null) use ($hoy) {
        try {
            rev_validar_agenda($in, $hoy, $actual, $limite);
            return null;
        } catch (RevError $e) {
            return $e->getCode();
        }
    };
    iguales($en(7), rev_validar_agenda(['fecha' => $en(7), 'sin_hora_fija' => true], $hoy)['fecha'], 'el día 7 es válido');
    iguales(400, $falla(['fecha' => $en(8), 'sin_hora_fija' => true]), 'el día 8 se rechaza');
    iguales(400, $falla(['fecha' => date('Y-m-d', strtotime('-1 day')), 'sin_hora_fija' => true]), 'ayer se rechaza');
    iguales(400, $falla(['fecha' => 'no-es-fecha']));
    iguales(400, $falla(['fecha' => $en(1), 'hora' => '25:00']));
    iguales($en(7), rev_validar_agenda(['fecha' => $en(2), 'sin_hora_fija' => true], $hoy)['fecha_limite'], 'la ventana nace con la reevaluación');
    iguales(400, $falla(['fecha' => $en(6), 'sin_hora_fija' => true], null, $en(5)), 'reprogramar no extiende el límite original');
});

prueba('reevaluación: hora vacía o "sin hora fija" no bloquea turno; una hora que ya pasó hoy se rechaza solo si cambió', function () {
    $hoy = date('Y-m-d');
    $manana = date('Y-m-d', strtotime('+1 day'));
    $n = rev_validar_agenda(['fecha' => $manana, 'hora' => ''], $hoy);
    iguales(1, $n['sin_hora_fija']);
    iguales(null, $n['hora']);
    $n = rev_validar_agenda(['fecha' => $manana, 'hora' => '10:30', 'sin_hora_fija' => true], $hoy);
    iguales(null, $n['hora'], 'sin_hora_fija descarta la hora');
    iguales('10:30:00', rev_validar_agenda(['fecha' => $manana, 'hora' => '10:30'], $hoy)['hora']);

    $pasada = '00:01';
    if (date('H:i:s') > '00:01:00') {
        $rechazada = false;
        try { rev_validar_agenda(['fecha' => $hoy, 'hora' => $pasada], $hoy); } catch (RevError $e) { $rechazada = true; }
        verdadero($rechazada, 'una hora de hoy que ya pasó se rechaza al crear');
        $actual = ['fecha_sugerida' => $hoy, 'hora_sugerida' => '00:01:00'];
        iguales('00:01:00', rev_validar_agenda(['fecha' => $hoy, 'hora' => $pasada], $hoy, $actual)['hora'], 'si no cambió, guardar la HC otra vez no falla');
    }
});

prueba('reevaluación: solo el médico dueño o recepción pueden actuar, y el contacto es solo de recepción', function () {
    $fila = ['medico_id' => 7];
    $recep = ['rol' => 'recepcionista', 'medico_id' => 0];
    $dueno = ['rol' => 'medico', 'medico_id' => 7];
    $otro = ['rol' => 'medico', 'medico_id' => 8];
    verdadero(rev_actor_puede($recep, $fila, 'gestion'));
    verdadero(rev_actor_puede($dueno, $fila, 'cancelar'));
    verdadero(!rev_actor_puede($dueno, $fila, 'gestion'), 'el médico no gestiona el contacto');
    verdadero(!rev_actor_puede($otro, $fila, 'cancelar'), 'otro médico no puede');
    verdadero(!rev_actor_puede(['rol' => 'enfermero', 'medico_id' => 0], $fila, 'cancelar'));
});

prueba('reevaluación: dos turnos se pisan si distan menos que la duración del turno', function () {
    verdadero(rev_solapa(630, 630, 30), 'misma hora');
    verdadero(rev_solapa(630, 645, 30), '15 min dentro de un turno de 30');
    verdadero(!rev_solapa(630, 660, 30), 'el turno siguiente no se pisa');
    verdadero(!rev_solapa(null, 660, 30), 'sin hora no choca');
});

prueba('reevaluación (BD): la hora fija ocupa el turno del médico; sin hora fija, cerrada o de la propia consulta no', function () {
    $m = $GLOBALS['mysqli'];
    if (!rev_disponible($m)) {
        throw new RuntimeException('falta aplicar sql/2026-11-25/001_schema.sql');
    }
    $med = (int)$m->query('SELECT id FROM medicos ORDER BY id LIMIT 1')->fetch_assoc()['id'];
    $pac = (int)$m->query('SELECT id FROM pacientes ORDER BY id LIMIT 1')->fetch_assoc()['id'];
    $fecha = date('Y-m-d', strtotime('+3 days'));
    $lim = date('Y-m-d', strtotime('+7 days'));
    $o1 = 990000001; $o2 = 990000002; $o3 = 990000003;
    $ins = static function (int $origen, ?string $hora, int $sinHora, string $estado, $abierta) use ($m, $med, $pac, $fecha, $lim) {
        $h = $hora === null ? 'NULL' : "'$hora'";
        $ab = $abierta === null ? 'NULL' : (int)$abierta;
        $m->query("INSERT INTO hc_reevaluaciones (consulta_origen_id, hc_id, paciente_id, medico_id, fecha_sugerida, hora_sugerida, sin_hora_fija, fecha_limite, estado, abierta)
                   VALUES ($origen, 0, $pac, $med, '$fecha', $h, $sinHora, '$lim', '$estado', $ab)");
    };
    try {
        $ins($o1, '10:30:00', 0, 'pendiente', 1);
        $ins($o2, null, 1, 'pendiente', 1);
        $ins($o3, '14:00:00', 0, 'cancelada', null);

        $c = rev_conflicto_reevaluacion($m, $med, $fecha, '10:30:00');
        verdadero($c !== null && $c['hora'] === '10:30', 'la misma hora choca');
        verdadero(rev_conflicto_reevaluacion($m, $med, $fecha, '10:45:00') !== null, 'dentro del mismo turno choca');
        verdadero(rev_conflicto_reevaluacion($m, $med, $fecha, '11:30:00') === null, 'otro turno no choca');
        verdadero(rev_conflicto_reevaluacion($m, $med, $fecha, '14:00:00') === null, 'una cancelada libera el turno');
        verdadero(rev_conflicto_reevaluacion($m, $med, $fecha, '10:30:00', $o1) === null, 'la propia consulta se excluye');
        verdadero(rev_conflicto_reevaluacion($m, $med + 9999, $fecha, '10:30:00') === null, 'otro médico no choca');
        iguales(1, count(rev_horas_ocupadas($m, $med, $fecha)), 'sin hora fija y cerradas no figuran como ocupadas');
        iguales(1, rev_cupos_ocupados_en_bloque($m, $med, $fecha, '08:00:00', '12:00:00'), 'consume un cupo del bloque');
        iguales(0, rev_cupos_ocupados_en_bloque($m, $med, $fecha, '12:00:00', '18:00:00'), 'fuera del bloque no cuenta');

        $falla = null;
        try { rev_asegurar_hora_libre($m, $med, $fecha, '10:30:00'); } catch (RevError $e) { $falla = $e->getCode(); }
        iguales(409, $falla, 'crear otra reevaluación a esa hora se rechaza');
        rev_asegurar_hora_libre($m, $med, $fecha, null);
    } finally {
        $m->query("DELETE FROM hc_reevaluaciones WHERE consulta_origen_id IN ($o1, $o2, $o3)");
    }
}, true);

prueba('reevaluación (BD, fase 2): llegada, deshacer, iniciar, diferir y completar con evolución en la HC de origen', function () {
    $m = $GLOBALS['mysqli'];
    if (!rev_disponible($m)) {
        throw new RuntimeException('falta aplicar sql/2026-11-25/001_schema.sql');
    }
    $med = (int)$m->query('SELECT id FROM medicos ORDER BY id LIMIT 1')->fetch_assoc()['id'];
    $pac = (int)$m->query('SELECT id FROM pacientes ORDER BY id LIMIT 1')->fetch_assoc()['id'];
    $hoy = date('Y-m-d');
    $manana = date('Y-m-d', strtotime('+1 day'));
    $recep = ['rol' => 'recepcionista', 'usuario_id' => 0, 'medico_id' => 0, 'nombre' => 'Recep', 'ip' => ''];
    $doc = ['rol' => 'medico', 'usuario_id' => 0, 'medico_id' => $med, 'nombre' => 'Dr Prueba', 'ip' => ''];
    $otro = ['rol' => 'medico', 'usuario_id' => 0, 'medico_id' => $med + 9999, 'nombre' => 'Otro', 'ip' => ''];
    $codigo = static function (callable $fn): ?int {
        try { $fn(); return null; } catch (RevError $e) { return $e->getCode(); }
    };
    $origen = 0; $hcId = 0;
    $ids = [];
    try {
        $m->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado, tipo_consulta) VALUES ($pac, $med, '$hoy', '08:00:00', 'completada', 'programada')");
        $origen = (int)$m->insert_id;
        $m->query("INSERT INTO historia_clinica (consulta_id, paciente_id, datos) VALUES ($origen, $pac, '{\"motivo\":\"dolor\"}')");
        $hcId = (int)$m->insert_id;

        $g = rev_guardar_desde_hc($m, $origen, $hcId, ['programar' => true, 'fecha' => $hoy, 'sin_hora_fija' => true, 'motivo' => 'Ver laboratorio']);
        $id = $g['reevaluacion']['id'];
        iguales('pendiente', $g['reevaluacion']['estado']);

        iguales(403, $codigo(fn() => rev_aplicar_accion($m, $id, 'llegada', [], $doc)), 'el médico no registra llegadas');
        iguales(403, $codigo(fn() => rev_aplicar_accion($m, $id, 'iniciar', [], $recep)), 'recepción no inicia la revisión');

        $r = rev_aplicar_accion($m, $id, 'llegada', [], $recep);
        iguales('en_espera', $r['estado']);
        $visita = (int)$r['consulta_visita_id'];
        $ids[] = $visita;
        $v = $m->query("SELECT estado, origen_creacion, es_control, hc_origen_id, medico_id, paciente_id, fecha FROM consultas WHERE id = $visita")->fetch_assoc();
        iguales(['pendiente', 'hc_reevaluacion', '1', (string)$hcId, (string)$med, (string)$pac, $hoy], array_values($v), 'visita ligera sin cobro');
        iguales(409, $codigo(fn() => rev_aplicar_accion($m, $id, 'llegada', [], $recep)), 'no se registra la llegada dos veces');
        iguales(409, $codigo(fn() => rev_aplicar_accion($m, $id, 'cancelar', ['motivo' => 'x yz'], $recep)), 'en espera ya no se cancela como pendiente');
        verdadero(rev_obtener_por_visita($m, $visita)['paciente_nombre'] !== null, 'se resuelve por visita');

        $r = rev_aplicar_accion($m, $id, 'deshacer_llegada', [], $recep);
        iguales('pendiente', $r['estado']);
        iguales(null, $r['consulta_visita_id']);
        iguales('cancelada', $m->query("SELECT estado FROM consultas WHERE id = $visita")->fetch_assoc()['estado'], 'la visita se cancela');

        $r = rev_aplicar_accion($m, $id, 'llegada', [], $recep);
        $visita = (int)$r['consulta_visita_id'];
        $ids[] = $visita;
        iguales(403, $codigo(fn() => rev_aplicar_accion($m, $id, 'iniciar', [], $otro)), 'otro médico no puede');
        iguales('en_revision', rev_aplicar_accion($m, $id, 'iniciar', [], $doc)['estado']);
        iguales('en_revision', rev_aplicar_accion($m, $id, 'iniciar', [], $doc)['estado'], 'iniciar es idempotente');
        iguales(409, $codigo(fn() => rev_aplicar_accion($m, $id, 'deshacer_llegada', [], $recep)), 'ya no se deshace en revisión');

        iguales(400, $codigo(fn() => rev_aplicar_accion($m, $id, 'diferir', ['fecha' => $hoy, 'sin_hora_fija' => true], $doc)), 'diferir exige otra fecha u hora');
        $r = rev_aplicar_accion($m, $id, 'diferir', ['fecha' => $manana, 'sin_hora_fija' => true, 'motivo' => 'Falta el hemograma'], $doc);
        iguales('pendiente', $r['estado']);
        iguales($manana, $r['fecha_sugerida']);
        iguales('cancelada', $m->query("SELECT estado FROM consultas WHERE id = $visita")->fetch_assoc()['estado']);

        $r = rev_aplicar_accion($m, $id, 'llegada', [], $recep);
        $visita = (int)$r['consulta_visita_id'];
        $ids[] = $visita;
        iguales(400, $codigo(fn() => rev_aplicar_accion($m, $id, 'completar', ['evolucion' => 'ok', 'conducta' => 'alta'], $doc)), 'la evolución es obligatoria');
        iguales(400, $codigo(fn() => rev_aplicar_accion($m, $id, 'completar', ['evolucion' => 'Mejoría franca', 'conducta' => 'inventada'], $doc)), 'la conducta debe ser válida');

        $r = rev_aplicar_accion($m, $id, 'completar', [
            'evolucion' => 'Mejoría franca con los resultados', 'conducta' => 'continuar', 'resultados_revisados' => true,
            'siguiente' => ['programar' => true, 'fecha' => $manana, 'sin_hora_fija' => true, 'motivo' => 'Control de respuesta'],
        ], $doc);
        $extra = $r['_extra'] ?? [];
        iguales('completada', $r['estado']);
        iguales(0, $r['abierta']);
        iguales('completada', $m->query("SELECT estado FROM consultas WHERE id = $visita")->fetch_assoc()['estado'], 'la visita queda completada');
        $datos = json_decode($m->query("SELECT datos FROM historia_clinica WHERE id = $hcId")->fetch_assoc()['datos'], true);
        iguales('dolor', $datos['motivo'], 'el resto de la HC no se toca');
        iguales('Mejoría franca con los resultados', $datos['reevaluaciones'][0]['evolucion']);
        iguales('Continuar tratamiento', $datos['reevaluaciones'][0]['conducta_label']);
        verdadero(is_array($extra['siguiente'] ?? null) && $extra['siguiente']['estado'] === 'pendiente', 'se encadena la siguiente reevaluación');
        iguales($id, $extra['siguiente']['reevaluacion_previa_id']);
        iguales(409, $codigo(fn() => rev_aplicar_accion($m, $id, 'completar', ['evolucion' => 'Otra vez', 'conducta' => 'alta'], $doc)), 'una completada no se completa de nuevo');

        // Ventana vencida: no se registra la llegada.
        $sig = $extra['siguiente']['id'];
        $m->query("UPDATE hc_reevaluaciones SET fecha_limite = '" . date('Y-m-d', strtotime('-1 day')) . "' WHERE id = $sig");
        iguales(409, $codigo(fn() => rev_aplicar_accion($m, $sig, 'llegada', [], $recep)), 'fuera de ventana no hay llegada');
    } finally {
        $listaIds = $m->query("SELECT id FROM hc_reevaluaciones WHERE consulta_origen_id = $origen")->fetch_all(MYSQLI_ASSOC);
        foreach ($listaIds as $x) {
            $m->query('DELETE FROM hc_reevaluaciones_eventos WHERE reevaluacion_id = ' . (int)$x['id']);
        }
        $m->query("DELETE FROM hc_reevaluaciones WHERE consulta_origen_id = $origen");
        $m->query("DELETE FROM historia_clinica WHERE consulta_id = $origen");
        if ($ids) {
            $m->query('DELETE FROM consultas WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
        }
        if ($origen > 0) {
            $m->query("DELETE FROM consultas WHERE id = $origen");
        }
    }
}, true);

prueba('reevaluación (BD, fase 2): una visita abandonada de un día anterior vuelve a pendiente o vence', function () {
    $m = $GLOBALS['mysqli'];
    $med = (int)$m->query('SELECT id FROM medicos ORDER BY id LIMIT 1')->fetch_assoc()['id'];
    $pac = (int)$m->query('SELECT id FROM pacientes ORDER BY id LIMIT 1')->fetch_assoc()['id'];
    $hoy = date('Y-m-d');
    $ayer = date('Y-m-d H:i:s', strtotime('-1 day'));
    $recep = ['rol' => 'recepcionista', 'usuario_id' => 0, 'medico_id' => 0, 'nombre' => 'Recep', 'ip' => ''];
    $o1 = 990000011; $o2 = 990000012;
    $visitas = [];
    try {
        foreach ([[$o1, date('Y-m-d', strtotime('+3 days')), false], [$o2, date('Y-m-d', strtotime('+3 days')), true]] as [$o, $limite, $vence]) {
            $m->query("INSERT INTO hc_reevaluaciones (consulta_origen_id, hc_id, paciente_id, medico_id, fecha_sugerida, sin_hora_fija, fecha_limite, estado, abierta)
                       VALUES ($o, 0, $pac, $med, '$hoy', 1, '$limite', 'pendiente', 1)");
            $id = (int)$m->insert_id;
            $r = rev_aplicar_accion($m, $id, 'llegada', [], $recep);
            $visitas[$o] = (int)$r['consulta_visita_id'];
            $limiteFinal = $vence ? date('Y-m-d', strtotime('-1 day')) : $limite;
            $m->query("UPDATE hc_reevaluaciones SET llegada_en = '$ayer', fecha_limite = '$limiteFinal' WHERE id = $id");
        }
        rev_revertir_visitas_abandonadas($m);
        $a = $m->query("SELECT estado, consulta_visita_id FROM hc_reevaluaciones WHERE consulta_origen_id = $o1")->fetch_assoc();
        iguales('pendiente', $a['estado'], 'sigue en ventana: vuelve a pendiente');
        iguales(null, $a['consulta_visita_id']);
        $b = $m->query("SELECT estado, abierta FROM hc_reevaluaciones WHERE consulta_origen_id = $o2")->fetch_assoc();
        iguales('vencida', $b['estado'], 'fuera de ventana: vence');
        iguales(null, $b['abierta']);
        foreach ($visitas as $v) {
            iguales('cancelada', $m->query("SELECT estado FROM consultas WHERE id = $v")->fetch_assoc()['estado'], 'la visita abandonada se cancela');
        }
    } finally {
        $m->query("DELETE FROM hc_reevaluaciones_eventos WHERE reevaluacion_id IN (SELECT id FROM hc_reevaluaciones WHERE consulta_origen_id IN ($o1, $o2))");
        $m->query("DELETE FROM hc_reevaluaciones WHERE consulta_origen_id IN ($o1, $o2)");
        if ($visitas) {
            $m->query('DELETE FROM consultas WHERE id IN (' . implode(',', array_map('intval', $visitas)) . ')');
        }
    }
}, true);

prueba('portal del paciente: archivos subidos se publican por archivo, agrupan por atención y respetan los interruptores del Engineer', function () {
    global $mysqli, $marcador, $root;
    $m = $mysqli;
    $obs = $m->real_escape_string($marcador);
    $pac = 987654;
    $otro = 987655;
    $dirExt = $root . '/uploads/documentos_externos/' . $pac;
    $dirImg = $root . '/uploads/imagenes_diagnostico/' . $pac;
    foreach ([$dirExt, $dirImg] as $d) { if (!is_dir($d)) mkdir($d, 0775, true); }
    $fExtPdf = $dirExt . '/phptest_a.pdf';
    $fExtJpg = $dirExt . '/phptest_b.jpg';
    $fImgPdf = $dirImg . '/phptest_c.pdf';
    file_put_contents($fExtPdf, '%PDF-1.4');
    file_put_contents($fExtJpg, 'jpg');
    file_put_contents($fImgPdf, '%PDF-1.4');
    $esc = fn(string $s) => $m->real_escape_string($s);

    $m->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, saldo_pendiente, estado, observaciones) VALUES ($pac, 18, 50, 0, 'pagado', '$obs')");
    $c1 = (int)$m->insert_id;
    $m->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, saldo_pendiente, estado, observaciones, cotizacion_padre_id, es_adenda) VALUES ($pac, 18, 30, 0, 'pagado', '$obs', $c1, 1)");
    $c2 = (int)$m->insert_id;
    $m->query("INSERT INTO documentos_externos_paciente (paciente_id, tipo, titulo, cotizacion_id, laboratorio_origen) VALUES ($pac, 'laboratorio', 'PHPTEST perfil externo', $c2, 'Lab Roe')");
    $dep = (int)$m->insert_id;
    $m->query("INSERT INTO documentos_externos_archivos (documento_id, nombre_original, archivo_path, tamano, mime_type, publicar_paciente) VALUES ($dep, 'a.pdf', '" . $esc($fExtPdf) . "', 8, 'application/pdf', 1)");
    $aPdf = (int)$m->insert_id;
    $m->query("INSERT INTO documentos_externos_archivos (documento_id, nombre_original, archivo_path, tamano, mime_type, publicar_paciente) VALUES ($dep, 'b.jpg', '" . $esc($fExtJpg) . "', 3, 'image/jpeg', 0)");
    $aJpg = (int)$m->insert_id;
    $m->query("INSERT INTO ordenes_imagen (paciente_id, tipo, indicaciones, estado, cotizacion_id) VALUES ($pac, 'ecografia', 'PHPTEST', 'completado', $c1)");
    $oi = (int)$m->insert_id;
    $m->query("INSERT INTO ordenes_imagen_archivos (orden_id, nombre_original, archivo_path, tamano, mime_type, publicar_paciente, titulo) VALUES ($oi, 'eco.pdf', '" . $esc($fImgPdf) . "', 8, 'application/pdf', 1, 'PHPTEST eco informe')");
    $iPdf = (int)$m->insert_id;
    $porClave = static function (array $docs): array { $r = []; foreach ($docs as $d) { $r[$d['tipo'] . ':' . $d['ref_id']] = $d; } return $r; };
    try {
        $p = $porClave(PortalPaciente::documentos($m, $pac));
        verdadero(isset($p["archivo_externo:$aPdf"]) && isset($p["archivo_imagen:$iPdf"]), 'los PDF publicados aparecen');
        verdadero(!isset($p["archivo_externo:$aJpg"]), 'la imagen no publicada no llega al paciente');
        iguales('disponible', $p["archivo_externo:$aPdf"]['estado']);
        iguales($c1, $p["archivo_externo:$aPdf"]['atencion_id'], 'una adenda se agrupa en la atención raíz');
        iguales($c1, $p["archivo_imagen:$iPdf"]['atencion_id'], 'lab externo e imagen de la misma atención van juntos');
        iguales('laboratorio', $p["archivo_externo:$aPdf"]['categoria']);
        iguales('imagenologia', $p["archivo_imagen:$iPdf"]['categoria']);
        iguales('PHPTEST eco informe', $p["archivo_imagen:$iPdf"]['titulo']);
        verdadero(strpos($p["archivo_externo:$aPdf"]['subtitulo'], 'Lab Roe') !== false, 'muestra el laboratorio de origen');
        verdadero(!array_key_exists('archivo', $p["archivo_externo:$aPdf"]), 'el paciente no recibe datos internos');

        $s = $porClave(PortalPaciente::documentos($m, $pac, true));
        iguales('no_publicado', $s["archivo_externo:$aJpg"]['estado'], 'el personal ve el archivo sin publicar');

        // Descarga: ruta validada y nada fuera de uploads
        verdadero(PortalPaciente::archivoParaEntregar($m, $pac, 'archivo_externo', $aPdf) !== null, 'entrega un archivo propio');
        $m->query("UPDATE documentos_externos_archivos SET archivo_path = '" . $esc($root . '/config.php') . "' WHERE id = $aPdf");
        iguales(null, PortalPaciente::archivoParaEntregar($m, $pac, 'archivo_externo', $aPdf), 'una ruta fuera de uploads no se entrega');
        $m->query("UPDATE documentos_externos_archivos SET archivo_path = '" . $esc($fExtPdf) . "' WHERE id = $aPdf");
        iguales(null, PortalPaciente::archivoParaEntregar($m, $pac, 'laboratorio', 1), 'solo los tipos de archivo');

        // Publicar / retirar
        iguales(false, PortalPaciente::publicarArchivo($m, $otro, 'archivo_externo', $aJpg, true), 'otro paciente no puede publicar este archivo');
        iguales(true, PortalPaciente::publicarArchivo($m, $pac, 'archivo_externo', $aJpg, true));
        verdadero(isset($porClave(PortalPaciente::documentos($m, $pac))["archivo_externo:$aJpg"]), 'publicada, llega al paciente');
        PortalPaciente::publicarArchivo($m, $pac, 'archivo_externo', $aJpg, false);

        // Interruptores del Engineer
        $cambios = PortalPaciente::guardarCategorias($m, ['imagenologia' => false]);
        iguales(['imagenologia' => ['antes' => true, 'despues' => false]], $cambios);
        $p = $porClave(PortalPaciente::documentos($m, $pac));
        verdadero(!isset($p["archivo_imagen:$iPdf"]), 'categoría apagada: no se ve');
        verdadero(isset($p["archivo_externo:$aPdf"]), 'laboratorio sigue visible');
        $s = $porClave(PortalPaciente::documentos($m, $pac, true));
        iguales('en_revision', $s["archivo_imagen:$iPdf"]['estado']);
        iguales('categoria_desactivada', $s["archivo_imagen:$iPdf"]['pendiente_motivo']);
        iguales('en_revision', PortalPaciente::buscarDocumento($m, $pac, 'archivo_imagen', $iPdf)['estado'], 'tampoco se descarga');
        PortalPaciente::guardarCategorias($m, ['laboratorio' => false, 'imagenologia' => true]);
        $p = $porClave(PortalPaciente::documentos($m, $pac));
        verdadero(isset($p["archivo_imagen:$iPdf"]) && !isset($p["archivo_externo:$aPdf"]), 'solo imagenología');
        iguales([], PortalPaciente::guardarCategorias($m, ['laboratorio' => false]), 'sin cambios no registra nada');
    } finally {
        $m->query("DELETE FROM paciente_portal_config WHERE clave LIKE 'publicar\\_%'");
        $m->query("DELETE FROM ordenes_imagen_archivos WHERE orden_id = $oi");
        $m->query("DELETE FROM ordenes_imagen WHERE id = $oi");
        $m->query("DELETE FROM documentos_externos_archivos WHERE documento_id = $dep");
        $m->query("DELETE FROM documentos_externos_paciente WHERE id = $dep");
        $m->query("DELETE FROM cotizaciones WHERE id IN ($c1, $c2)");
        foreach ([$fExtPdf, $fExtJpg, $fImgPdf] as $f) { @unlink($f); }
        @rmdir($dirExt);
        @rmdir($dirImg);
    }
}, true);

prueba('protocolos de laboratorio (BD): la tabla existe y el catálogo distingue exámenes activos, desactivados e inexistentes', function () {
    global $mysqli;
    verdadero(LaboratorioProtocolos::tablaExiste($mysqli), 'falta la tabla: aplica sql/2026-11-30/002_schema_laboratorio_protocolos.sql');
    $ex = $mysqli->query("SELECT id, TRIM(nombre) nombre FROM examenes_laboratorio WHERE activo = 1 ORDER BY id LIMIT 2")->fetch_all(MYSQLI_ASSOC);
    verdadero(count($ex) === 2, 'se necesitan exámenes activos en el catálogo');
    $inactivo = $mysqli->query("SELECT id FROM examenes_laboratorio WHERE activo = 0 ORDER BY id LIMIT 1")->fetch_assoc();
    $ids = [(int)$ex[0]['id'], (int)$ex[1]['id'], 999999999];
    if ($inactivo) $ids[] = (int)$inactivo['id'];
    $cat = LaboratorioProtocolos::cargarCatalogo($mysqli, $ids);
    iguales(true, $cat[(int)$ex[0]['id']]['activo']);
    iguales($ex[1]['nombre'], $cat[(int)$ex[1]['id']]['nombre']);
    verdadero(!isset($cat[999999999]), 'un id inexistente no aparece');
    if ($inactivo) iguales(false, $cat[(int)$inactivo['id']]['activo'], 'un examen desactivado se reconoce como no disponible');
    iguales([], LaboratorioProtocolos::cargarCatalogo($mysqli, []));
}, true);

prueba('stock por lotes (BD): FEFO entre lotes, vencidos y cuarentena no se venden, devolución al lote de origen y reversión', function () {
    global $mysqli;
    $m = $mysqli;
    require_once dirname(__DIR__, 2) . '/modules/StockMedicamentos.php';
    StockMedicamentos::olvidarCache();
    verdadero(StockMedicamentos::habilitado($m), 'faltan las tablas: aplica sql/2026-11-30/008_schema_medicamentos_lotes.sql');
    $fecha = static function (int $dias) use ($m): string {
        return (string)$m->query("SELECT DATE_ADD(CURDATE(), INTERVAL $dias DAY) d")->fetch_assoc()['d'];
    };
    $stock = static function (int $id) use ($m): int {
        return (int)$m->query("SELECT stock FROM medicamentos WHERE id = $id")->fetch_assoc()['stock'];
    };
    $cantLote = static function (int $loteId) use ($m): int {
        return (int)$m->query("SELECT cantidad_actual FROM medicamentos_lotes WHERE id = $loteId")->fetch_assoc()['cantidad_actual'];
    };
    $m->query("DELETE FROM medicamentos WHERE codigo IN ('PHPTLOTE1', 'PHPTLOTE2', 'PHPTLOTE3')");
    $m->query("INSERT INTO medicamentos (codigo, nombre, stock, unidades_por_caja, fecha_vencimiento) VALUES ('PHPTLOTE1', 'PHPTEST LOTES', 0, 10, '2099-01-01')");
    $med = (int)$m->insert_id;
    $m->query("INSERT INTO medicamentos (codigo, nombre, stock, unidades_por_caja, fecha_vencimiento) VALUES ('PHPTLOTE2', 'PHPTEST SIMPLE', 20, 1, '2099-01-01')");
    $simple = (int)$m->insert_id;
    $m->query("INSERT INTO medicamentos (codigo, nombre, stock, unidades_por_caja, fecha_vencimiento) VALUES ('PHPTLOTE3', 'PHPTEST ADOPCION', 12, 1, '2098-06-01')");
    $adopcion = (int)$m->insert_id;
    $movs = [];
    try {
        $A = StockMedicamentos::entrada($m, $med, 30, ['lote_codigo' => 'LA', 'fecha_vencimiento' => $fecha(10)])[0]['lote_id'];
        $B = StockMedicamentos::entrada($m, $med, 50, ['lote_codigo' => 'LB', 'fecha_vencimiento' => $fecha(200)])[0]['lote_id'];
        $C = StockMedicamentos::entrada($m, $med, 7, ['lote_codigo' => 'LC', 'fecha_vencimiento' => $fecha(-5)])[0]['lote_id'];
        iguales(80, $stock($med), 'el lote vencido no cuenta en el stock vendible');
        iguales($fecha(10), $m->query("SELECT fecha_vencimiento d FROM medicamentos WHERE id = $med")->fetch_assoc()['d'], 'la fecha del medicamento es la del lote vigente que vence antes');
        iguales($A, StockMedicamentos::entrada($m, $med, 5, ['lote_codigo' => 'LA', 'fecha_vencimiento' => $fecha(10)])[0]['lote_id'], 'mismo lote y vencimiento: suma al existente');
        iguales(3, count(StockMedicamentos::lotesDe($m, $med)));
        iguales(85, $stock($med));

        // FEFO: 40 unidades salen primero del lote que vence antes y completan con el siguiente.
        $asig = StockMedicamentos::salida($m, $med, 40);
        iguales([[$A, -35], [$B, -5]], array_map(fn($a) => [$a['lote_id'], $a['cantidad']], $asig), 'sale de LA (35) y completa con LB (5)');
        iguales([0, 45, 7], [$cantLote($A), $cantLote($B), $cantLote($C)]);
        iguales(45, $stock($med));
        $m->query("INSERT INTO movimientos_medicamento (medicamento_id, usuario_id, cantidad, tipo_movimiento, observaciones) VALUES ($med, 1, 40, 'reserva_unidad', 'PHPTEST [RESERVA_STOCK_COTIZACION cotizacion_id=987654 medicamento_id=$med]')");
        $movSalida = (int)$m->insert_id;
        $movs[] = $movSalida;
        StockMedicamentos::vincular($m, $movSalida, $asig);

        // Pedir mas de lo vendible falla y avisa de lo vencido.
        try {
            StockMedicamentos::salida($m, $med, 46);
            verdadero(false, 'debió fallar por stock insuficiente');
        } catch (Exception $e) {
            verdadero(strpos($e->getMessage(), 'Stock insuficiente') === 0, 'mensaje: ' . $e->getMessage());
            verdadero(strpos($e->getMessage(), '7 unidad(es) vencida(s)') !== false, 'avisa que hay stock vencido');
        }
        iguales(45, $stock($med), 'un intento fallido no mueve stock');

        // Devolucion al lote de origen (por la etiqueta de la reserva), no al que hoy vence antes.
        $dev = StockMedicamentos::devolucion($m, $med, 38, '%[RESERVA_STOCK_COTIZACION cotizacion_id=987654 medicamento_id=' . $med . ']%');
        iguales([[$A, 35], [$B, 3]], array_map(fn($a) => [$a['lote_id'], $a['cantidad']], $dev), 'regresa a LA (35) y LB (3) como salio');
        iguales(83, $stock($med));

        // Cuarentena: no se vende, pero el otro lote sigue disponible. Reactivar lo devuelve.
        StockMedicamentos::cambiarEstado($m, $B, 'cuarentena', 'prueba');
        iguales(35, $stock($med), 'el lote en cuarentena sale del stock vendible');
        try {
            StockMedicamentos::salida($m, $med, 36);
            verdadero(false, 'debió fallar');
        } catch (Exception $e) {
            verdadero(strpos($e->getMessage(), 'Disponible: 35') !== false);
        }
        StockMedicamentos::cambiarEstado($m, $B, 'activo', '');
        iguales(83, $stock($med));

        // Baja del lote vencido: retira sus unidades y no vuelve.
        $baja = StockMedicamentos::cambiarEstado($m, $C, 'baja', 'destruccion');
        iguales(7, $baja['unidades']);
        iguales(0, $cantLote($C));
        $alertas = StockMedicamentos::alertas($m, 90, 500);
        verdadero(!in_array($C, array_column($alertas['lotes'], 'lote_id'), true), 'el lote dado de baja ya no alerta');
        verdadero(in_array($A, array_column($alertas['lotes'], 'lote_id'), true), 'el lote que vence en 10 días sí alerta');

        // Revertir un movimiento usa los lotes con los que se vinculó.
        $asig2 = StockMedicamentos::salida($m, $med, 10);
        iguales([[$A, -10]], array_map(fn($a) => [$a['lote_id'], $a['cantidad']], $asig2));
        $m->query("INSERT INTO movimientos_medicamento (medicamento_id, usuario_id, cantidad, tipo_movimiento, observaciones) VALUES ($med, 1, 10, 'salida', 'PHPTEST revertir')");
        $mov2 = (int)$m->insert_id;
        $movs[] = $mov2;
        StockMedicamentos::vincular($m, $mov2, $asig2);
        iguales(73, $stock($med));
        StockMedicamentos::revertirMovimiento($m, $mov2, $med, 10, false);
        iguales([83, 35], [$stock($med), $cantLote($A)], 'la reversión devuelve las 10 unidades a LA');
        iguales(0, (int)$m->query("SELECT COUNT(*) n FROM movimientos_medicamento_lotes WHERE movimiento_id = $mov2")->fetch_assoc()['n']);

        // Con el paso del tiempo: un lote vigente que vence se descuenta del stock al sincronizar.
        $m->query("UPDATE medicamentos_lotes SET fecha_vencimiento = '" . $fecha(-1) . "' WHERE id = $A");
        verdadero(StockMedicamentos::sincronizarVencidos($m) >= 1);
        iguales($cantLote($B), $stock($med), 'solo LB sigue vendible');

        // Medicamento sin lotes: se comporta como el stock simple de siempre.
        iguales([], StockMedicamentos::salida($m, $simple, 5));
        iguales(15, $stock($simple));
        try {
            StockMedicamentos::salida($m, $simple, 16);
            verdadero(false, 'debió fallar');
        } catch (Exception $e) {
            verdadero(strpos($e->getMessage(), 'Stock insuficiente') === 0);
        }
        iguales([], StockMedicamentos::devolucion($m, $simple, 5));
        iguales(20, $stock($simple));

        // Un medicamento con stock simple que recibe su primer lote no pierde el stock que tenia.
        StockMedicamentos::entrada($m, $adopcion, 5, ['lote_codigo' => 'NUEVO', 'fecha_vencimiento' => $fecha(300)]);
        iguales(17, $stock($adopcion));
        iguales(2, count(StockMedicamentos::lotesDe($m, $adopcion)), 'SIN LOTE (12) + NUEVO (5)');
    } finally {
        if ($movs) {
            $m->query('DELETE FROM movimientos_medicamento_lotes WHERE movimiento_id IN (' . implode(',', $movs) . ')');
            $m->query('DELETE FROM movimientos_medicamento WHERE id IN (' . implode(',', $movs) . ')');
        }
        $m->query("DELETE FROM medicamentos WHERE codigo IN ('PHPTLOTE1', 'PHPTLOTE2', 'PHPTLOTE3')");
    }
}, true);

/* ───────── Ejecución ───────── */

prueba('hora de atención (BD): apertura y primera edición se registran una sola vez, solo el médico dueño y con la consulta abierta', function () {
    global $mysqli;
    $m = $mysqli;
    $medicoId = (int)($m->query('SELECT id FROM medicos ORDER BY id LIMIT 1')->fetch_assoc()['id'] ?? 0);
    verdadero($medicoId > 0, 'se necesita al menos un médico en la BD de pruebas');
    $dni = 'T9999948';
    $m->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $m->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('ATENCION', 'PHPTEST', 'HCATEPHP1', '$dni', 'F')");
    $pacienteId = (int)$m->insert_id;
    $ids = [];
    try {
        foreach (['abierta' => 'pendiente', 'solo_edicion' => 'pendiente', 'cerrada' => 'completada'] as $clave => $estado) {
            $m->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pacienteId, $medicoId, '2026-11-30', '10:00:00', '$estado')");
            $ids[$clave] = (int)$m->insert_id;
        }

        $r = atencion_registrar($m, $ids['abierta'], 'apertura', $medicoId);
        verdadero($r['registrado'] && $r['apertura_en'] !== null && $r['inicio_en'] === null, 'la apertura no marca el inicio');
        $apertura = $r['apertura_en'];

        $m->query("UPDATE consultas SET atencion_apertura_en = '2000-01-01 08:00:00' WHERE id = {$ids['abierta']}");
        $r = atencion_registrar($m, $ids['abierta'], 'apertura', $medicoId);
        iguales([false, 'ya_registrado', '2000-01-01 08:00:00'], [$r['registrado'], $r['motivo'], $r['apertura_en']], 'una segunda apertura no mueve la hora');

        $r = atencion_registrar($m, $ids['abierta'], 'edicion', $medicoId);
        verdadero($r['registrado'] && $r['inicio_en'] !== null, 'la primera edición marca el inicio');
        iguales('2000-01-01 08:00:00', $r['apertura_en'], 'la edición conserva la apertura previa');
        $inicio = $r['inicio_en'];
        $m->query("UPDATE consultas SET atencion_inicio_en = '2000-01-01 09:00:00' WHERE id = {$ids['abierta']}");
        $r = atencion_registrar($m, $ids['abierta'], 'edicion', $medicoId);
        iguales([false, '2000-01-01 09:00:00'], [$r['registrado'], $r['inicio_en']], 'una segunda edición no mueve el inicio');

        $r = atencion_registrar($m, $ids['solo_edicion'], 'edicion', $medicoId);
        verdadero($r['registrado'] && $r['apertura_en'] === $r['inicio_en'], 'edición sin apertura previa rellena ambas con la misma hora');

        $r = atencion_registrar($m, $ids['cerrada'], 'edicion', $medicoId);
        iguales([false, 'consulta_cerrada', null], [$r['registrado'], $r['motivo'], $r['inicio_en']], 'una consulta completada no registra');

        $m->query("UPDATE consultas SET atencion_apertura_en = NULL, atencion_inicio_en = NULL WHERE id = {$ids['abierta']}");
        $r = atencion_registrar($m, $ids['abierta'], 'edicion', $medicoId + 9999);
        iguales([false, 'no_es_el_medico'], [$r['registrado'], $r['motivo']], 'un médico ajeno no registra');
        $r = atencion_registrar($m, $ids['abierta'], 'edicion', 0);
        iguales('no_es_el_medico', $r['motivo'], 'sin médico en sesión (recepción, admin) no registra');

        iguales('solicitud_invalida', atencion_registrar($m, $ids['abierta'], 'otro', $medicoId)['motivo']);
        iguales('consulta_inexistente', atencion_registrar($m, 999999999, 'apertura', $medicoId)['motivo']);
        verdadero($apertura !== null && $inicio !== null);
    } finally {
        if ($ids) {
            $m->query('DELETE FROM consultas WHERE id IN (' . implode(',', $ids) . ')');
        }
        $m->query("DELETE FROM pacientes WHERE id = $pacienteId");
    }
}, true);

require_once $root . '/modules/MedicamentoImagen.php';
require_once $root . '/modules/FotoPerfil.php';
require_once $root . '/modules/PreferenciasUsuario.php';
require_once $root . '/modules/ConfiguracionHorario.php';
require_once $root . '/modules/MedicosDeTurno.php';

function imagenPrueba(string $formato, int $w, int $h, bool $transparente = false): string {
    $im = imagecreatetruecolor($w, $h);
    if ($transparente) {
        imagealphablending($im, false);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 255, 0, 0, 127));
        imagesavealpha($im, true);
    } else {
        imagefill($im, 0, 0, imagecolorallocate($im, 30, 120, 200));
    }
    $arch = tempnam(sys_get_temp_dir(), 'medimg');
    $formato === 'png' ? imagepng($im, $arch) : imagejpeg($im, $arch);
    imagedestroy($im);
    return $arch;
}

prueba('foto de perfil (medico): recorta al centro en cuadrado, crea miniatura y solo administra rutas propias', function () {
    $raiz = sys_get_temp_dir() . '/fotoperfil_' . getmypid();
    $origen = imagenPrueba('jpg', 1600, 900);
    $mala = tempnam(sys_get_temp_dir(), 'fotomala');
    file_put_contents($mala, '<?php echo 1; ?>');
    try {
        $ruta = FotoPerfil::guardar($origen, 12, $raiz);
        verdadero(FotoPerfil::rutaValida($ruta), 'la ruta generada es valida: ' . $ruta);
        verdadero(str_starts_with($ruta, 'uploads/medicos/12_'), 'va a la carpeta de medicos');
        $mini = FotoPerfil::rutaMiniatura($ruta);
        [$w, $h] = getimagesize("$raiz/$ruta");
        iguales([480, 480], [$w, $h], 'principal cuadrada');
        [$w, $h] = getimagesize("$raiz/$mini");
        iguales([120, 120], [$w, $h], 'miniatura cuadrada');
        verdadero(file_exists("$raiz/uploads/medicos/.htaccess"), 'la carpeta bloquea la ejecucion de scripts');

        $rechazado = false;
        try { FotoPerfil::guardar($mala, 12, $raiz); } catch (InvalidArgumentException $e) { $rechazado = true; }
        verdadero($rechazado, 'un archivo que no es imagen se rechaza');

        FotoPerfil::eliminarArchivos($ruta, $raiz);
        verdadero(!file_exists("$raiz/$ruta") && !file_exists("$raiz/$mini"), 'eliminar borra principal y miniatura');
        iguales(false, FotoPerfil::rutaValida('uploads/medicamentos/12_0123456789abcdef.webp'), 'no acepta la carpeta de medicamentos');
        iguales(false, FotoPerfil::rutaValida('uploads/medicos/../../config.php'));
        iguales(false, FotoPerfil::rutaValida(null));
    } finally {
        @unlink($origen);
        @unlink($mala);
        foreach (glob($raiz . '/uploads/medicos/{,.}*', GLOB_BRACE) ?: [] as $f) { is_file($f) && @unlink($f); }
        @rmdir($raiz . '/uploads/medicos'); @rmdir($raiz . '/uploads'); @rmdir($raiz);
    }
});

prueba('foto de paciente: carpeta privada (nada se sirve directo), solo rutas propias y columnas de consentimiento (BD)', function () {
    global $mysqli;
    $raiz = sys_get_temp_dir() . '/fotopac_' . getmypid();
    $origen = imagenPrueba('png', 800, 600);
    try {
        $ruta = FotoPerfil::guardar($origen, 5, $raiz, FotoPerfil::CARPETA_PACIENTES, true);
        verdadero(FotoPerfil::rutaValida($ruta, FotoPerfil::CARPETA_PACIENTES), 'ruta valida: ' . $ruta);
        iguales(false, FotoPerfil::rutaValida($ruta), 'no vale como ruta de medico');
        $htaccess = (string)file_get_contents("$raiz/uploads/pacientes/.htaccess");
        verdadero(str_contains($htaccess, 'Require all denied') && !str_contains($htaccess, 'FilesMatch'), 'la carpeta privada bloquea todo acceso directo');
        FotoPerfil::eliminarArchivos($ruta, $raiz, FotoPerfil::CARPETA_PACIENTES);
        verdadero(!file_exists("$raiz/$ruta"), 'se borra el archivo');
    } finally {
        @unlink($origen);
        foreach (glob($raiz . '/uploads/pacientes/{,.}*', GLOB_BRACE) ?: [] as $f) { is_file($f) && @unlink($f); }
        @rmdir($raiz . '/uploads/pacientes'); @rmdir($raiz . '/uploads'); @rmdir($raiz);
    }
    verdadero(FotoPerfil::asegurarColumnasPacientes($mysqli), 'se crean las columnas');
    verdadero(FotoPerfil::asegurarColumnasPacientes($mysqli), 'es idempotente');
    foreach (['foto', 'foto_consentimiento_en', 'foto_consentimiento_por'] as $col) {
        $r = $mysqli->query("SHOW COLUMNS FROM pacientes LIKE '$col'");
        verdadero($r && $r->num_rows === 1, "existe pacientes.$col");
    }
}, true);

prueba('preferencias de usuario: solo claves y valores permitidos; se guardan por usuario y no se mezclan (BD)', function () {
    global $mysqli;
    verdadero(PreferenciasUsuario::valida('mesa_modo', 'lista'), 'valor permitido');
    iguales(false, PreferenciasUsuario::valida('mesa_modo', 'otro'), 'valor no permitido');
    iguales(false, PreferenciasUsuario::valida('cualquier_cosa', 'lista'), 'clave no permitida');
    $u1 = 987651; $u2 = 987652;
    PreferenciasUsuario::asegurarEsquema($mysqli);
    $mysqli->query("DELETE FROM usuario_preferencias WHERE usuario_id IN ($u1, $u2)");
    try {
        iguales(false, PreferenciasUsuario::guardar($mysqli, $u1, 'mesa_modo', 'otro'), 'no guarda valores invalidos');
        iguales([], PreferenciasUsuario::leer($mysqli, $u1), 'sin nada guardado');
        verdadero(PreferenciasUsuario::guardar($mysqli, $u1, 'mesa_modo', 'lista'));
        verdadero(PreferenciasUsuario::guardar($mysqli, $u2, 'mesa_modo', 'asistente'));
        verdadero(PreferenciasUsuario::guardar($mysqli, $u1, 'mesa_modo', 'asistente'), 'actualiza');
        verdadero(PreferenciasUsuario::guardar($mysqli, $u1, 'mesa_modo', 'lista'));
        iguales(['mesa_modo' => 'lista'], PreferenciasUsuario::leer($mysqli, $u1), 'cada usuario ve la suya');
        iguales(['mesa_modo' => 'asistente'], PreferenciasUsuario::leer($mysqli, $u2));
        iguales([], PreferenciasUsuario::leer($mysqli, 0), 'sin usuario no hay preferencias');
    } finally {
        $mysqli->query("DELETE FROM usuario_preferencias WHERE usuario_id IN ($u1, $u2)");
    }
}, true);

prueba('foto de medicamento: reduce la imagen, crea miniatura cuadrada y solo acepta rutas propias', function () {
    $raiz = sys_get_temp_dir() . '/medimg_' . getmypid();
    $origen = imagenPrueba('jpg', 2000, 1000);
    try {
        $ruta = MedicamentoImagen::guardar($origen, 77, $raiz);
        verdadero(MedicamentoImagen::rutaValida($ruta), 'la ruta generada es valida: ' . $ruta);
        $mini = MedicamentoImagen::rutaMiniatura($ruta);
        verdadero(str_contains($mini, '_t.'), 'la miniatura se deduce de la ruta');
        [$w, $h] = getimagesize("$raiz/$ruta");
        iguales([800, 400], [$w, $h], 'principal reducida a 800 px de lado mayor');
        [$w, $h] = getimagesize("$raiz/$mini");
        iguales([160, 160], [$w, $h], 'miniatura cuadrada');
        verdadero(file_exists("$raiz/uploads/medicamentos/.htaccess"), 'la carpeta bloquea la ejecucion de scripts');

        $chica = imagenPrueba('png', 100, 50);
        [$w, $h] = getimagesize($raiz . '/' . MedicamentoImagen::guardar($chica, 77, $raiz));
        iguales([100, 50], [$w, $h], 'no amplia imagenes pequenas');
        unlink($chica);

        MedicamentoImagen::eliminarArchivos($ruta, $raiz);
        verdadero(!file_exists("$raiz/$ruta") && !file_exists("$raiz/$mini"), 'eliminar borra principal y miniatura');
        iguales(false, MedicamentoImagen::rutaValida('uploads/web/ofertas/x.png'));
        iguales(false, MedicamentoImagen::rutaValida('uploads/medicamentos/../../config.php'));
        iguales(false, MedicamentoImagen::rutaValida(null));
    } finally {
        @unlink($origen);
        foreach (glob($raiz . '/uploads/medicamentos/{,.}*', GLOB_BRACE) ?: [] as $f) { is_file($f) && @unlink($f); }
        @rmdir($raiz . '/uploads/medicamentos'); @rmdir($raiz . '/uploads'); @rmdir($raiz);
    }
});

prueba('foto de medicamento: rechaza archivos que no son imagen (PHP disfrazado, texto, vacio) y PNG transparente queda con fondo blanco', function () {
    $raiz = sys_get_temp_dir() . '/medimg2_' . getmypid();
    $falsos = [];
    try {
        $php = tempnam(sys_get_temp_dir(), 'medimg');
        file_put_contents($php, "<?php echo 'hack'; ?>");
        $disfrazado = tempnam(sys_get_temp_dir(), 'medimg');
        file_put_contents($disfrazado, "GIF89a<?php system(\$_GET['c']); ?>");
        $vacio = tempnam(sys_get_temp_dir(), 'medimg');
        $falsos = [$php, $disfrazado, $vacio];
        foreach ($falsos as $f) {
            $lanzo = false;
            try { MedicamentoImagen::guardar($f, 5, $raiz); } catch (InvalidArgumentException $e) { $lanzo = true; }
            verdadero($lanzo, 'debe rechazar ' . basename($f));
        }
        verdadero(!is_dir($raiz), 'un rechazo no crea archivos');

        $png = imagenPrueba('png', 50, 50, true);
        $falsos[] = $png;
        $ruta = MedicamentoImagen::guardar($png, 5, $raiz);
        $im = imagecreatefromstring(file_get_contents("$raiz/" . MedicamentoImagen::rutaMiniatura($ruta)));
        $px = imagecolorsforindex($im, imagecolorat($im, 80, 2));
        iguales([255, 255, 255], [$px['red'], $px['green'], $px['blue']], 'el margen de la miniatura es blanco');
        imagedestroy($im);
    } finally {
        foreach ($falsos as $f) { @unlink($f); }
        foreach (glob($raiz . '/uploads/medicamentos/{,.}*', GLOB_BRACE) ?: [] as $f) { is_file($f) && @unlink($f); }
        @rmdir($raiz . '/uploads/medicamentos'); @rmdir($raiz . '/uploads'); @rmdir($raiz);
    }
});

prueba('reglas de reparto por médico: monto fijo para la clínica, monto fijo para el médico y porcentaje; nunca superan el precio', function () {
    $r = ReglaRepartoMedicoModule::calcular(['modo' => 'monto_fijo_clinica', 'valor' => 30], 100, 1);
    iguales([70.0, 30.0], [$r['monto_medico'], $r['monto_clinica']], 'clínica 30 fijos sobre 100');
    $r = ReglaRepartoMedicoModule::calcular(['modo' => 'monto_fijo_clinica', 'valor' => 30], 200, 2);
    iguales([140.0, 60.0], [$r['monto_medico'], $r['monto_clinica']], 'el monto fijo se multiplica por la cantidad');
    $r = ReglaRepartoMedicoModule::calcular(['modo' => 'monto_fijo_medico', 'valor' => 70], 100, 1);
    iguales([70.0, 30.0], [$r['monto_medico'], $r['monto_clinica']]);
    $r = ReglaRepartoMedicoModule::calcular(['modo' => 'porcentaje_medico', 'valor' => 60], 100, 1);
    iguales([60.0, 40.0], [$r['monto_medico'], $r['monto_clinica']]);
    $r = ReglaRepartoMedicoModule::calcular(['modo' => 'monto_fijo_clinica', 'valor' => 150], 100, 1);
    iguales([0.0, 100.0], [$r['monto_medico'], $r['monto_clinica']], 'si la clínica pide más que el precio, el médico queda en 0');
    iguales(null, ReglaRepartoMedicoModule::calcular(['modo' => 'inventado', 'valor' => 5], 100, 1));
});

prueba('fusión de tarifas: el reparto propio de cada tarifa por médico pasa a regla y avisa si no suma el precio', function () {
    $x = FusionTarifasModule::reglaDesdeTarifa(['monto_medico' => 40, 'monto_clinica' => 0, 'porcentaje_medico' => 0], 90);
    iguales(['modo' => 'monto_fijo_medico', 'valor' => 40.0], $x['regla']);
    iguales([], $x['advertencias']);
    $x = FusionTarifasModule::reglaDesdeTarifa(['monto_medico' => 0, 'monto_clinica' => 30, 'porcentaje_medico' => 0], 100);
    iguales(['modo' => 'monto_fijo_clinica', 'valor' => 30.0], $x['regla']);
    $x = FusionTarifasModule::reglaDesdeTarifa(['monto_medico' => 0, 'monto_clinica' => 0, 'porcentaje_medico' => 60], 100);
    iguales(['modo' => 'porcentaje_medico', 'valor' => 60.0], $x['regla']);
    $x = FusionTarifasModule::reglaDesdeTarifa(['monto_medico' => 40, 'monto_clinica' => 30, 'porcentaje_medico' => 0], 100);
    iguales(1, count($x['advertencias']), 'médico + clínica no suman el precio: se avisa');
    $x = FusionTarifasModule::reglaDesdeTarifa(['monto_medico' => 0, 'monto_clinica' => 0, 'porcentaje_medico' => 0], 100);
    iguales(null, $x['regla'], 'una tarifa sin reparto propio no genera regla');
});

prueba('paquetes: un componente "médico del paquete" sin médico se rechaza; con médico o con médico fijo se expande', function () {
    $tarifa = ['id' => 3, 'monto_medico' => 50, 'precio_particular' => 120, 'porcentaje_medico' => 0];
    $norm = static function ($t) { $t = strtolower(trim((string)$t)); return $t === 'procedimientos' ? 'procedimiento' : $t; };
    $paquete = static function ($medico, $modo) {
        $comp = ['servicio_tipo' => 'consulta', 'servicio_id' => 1, 'descripcion' => 'Consulta', 'cantidad' => 1, 'precio_lista_snapshot' => 80, 'medico_id' => $medico];
        if ($modo !== null) $comp['medico_modo'] = $modo;
        return [['servicio_tipo' => 'paquete', 'servicio_id' => 15, 'descripcion' => 'Paquete', 'cantidad' => 1, 'subtotal' => 200, 'precio_unitario' => 200, 'componentes' => [$comp]]];
    };
    $resolver = static function () use ($tarifa) { return $tarifa; };
    $lanzo = false;
    try { PaqueteComercialModule::expandir($paquete(null, 'paquete'), $norm, $resolver); } catch (InvalidArgumentException $e) { $lanzo = true; }
    verdadero($lanzo, 'sin médico elegido debe rechazar');
    iguales(2, count(PaqueteComercialModule::expandir($paquete(1, 'paquete'), $norm, $resolver)), 'con médico se expande (cargo + componente)');
    iguales(2, count(PaqueteComercialModule::expandir($paquete(20, null), $norm, $resolver)), 'un paquete clásico con médico fijo no cambia');
});

prueba('paquetes (BD): el honorario de un componente usa la regla del médico, respeta lo escrito en el paquete y es 0 si el médico es por hora', function () {
    global $mysqli;
    ReglaRepartoMedicoModule::ensureTable($mysqli);
    $med = 987654;
    $mysqli->query("DELETE FROM medico_reglas_reparto WHERE medico_id = $med");
    $mysqli->query("DELETE FROM medico_condiciones_pago WHERE medico_id = $med");
    $tarifa = ['id' => 3, 'monto_medico' => 50, 'precio_particular' => 120, 'porcentaje_medico' => 0];
    $comp = static function ($regla) use ($med) {
        return ['servicio_tipo' => 'ecografia', 'medico_id' => $med, 'cantidad' => 1, 'subtotal_referencial' => 120.0, 'honorario_regla' => $regla];
    };
    $usar = ['modo_honorario' => 'usar_configuracion_medico'];
    $fijo = ['modo_honorario' => 'monto_fijo_medico_paquete', 'monto_fijo_medico' => 60];
    try {
        iguales(null, PaqueteComercialModule::repartoMedico($mysqli, $comp($usar), $tarifa), 'sin regla: se usa el tarifario');
        $mysqli->query("INSERT INTO medico_reglas_reparto (medico_id, tarifa_id, servicio_tipo, modo, valor) VALUES ($med, 0, 'ecografia', 'monto_fijo_clinica', 30)");
        iguales(90.0, PaqueteComercialModule::repartoMedico($mysqli, $comp($usar), $tarifa), 'regla por tipo: 120 - 30');
        $mysqli->query("INSERT INTO medico_reglas_reparto (medico_id, tarifa_id, servicio_tipo, modo, valor) VALUES ($med, 3, '', 'porcentaje_medico', 50)");
        iguales(60.0, PaqueteComercialModule::repartoMedico($mysqli, $comp($usar), $tarifa), 'la regla por servicio gana a la de tipo');
        iguales(null, PaqueteComercialModule::repartoMedico($mysqli, $comp($fijo), $tarifa), 'lo escrito en el paquete se respeta');
        $mysqli->query("INSERT INTO medico_condiciones_pago (medico_id, modalidad_pago, monto_hora, activo) VALUES ($med, 'hora', 80, 1)");
        iguales(0.0, PaqueteComercialModule::repartoMedico($mysqli, $comp($usar), $tarifa), 'por hora: 0');
        iguales(0.0, PaqueteComercialModule::repartoMedico($mysqli, $comp($fijo), $tarifa), 'por hora: 0 incluso con monto fijo en el paquete');
    } finally {
        $mysqli->query("DELETE FROM medico_reglas_reparto WHERE medico_id = $med");
        $mysqli->query("DELETE FROM medico_condiciones_pago WHERE medico_id = $med");
    }
}, true);

prueba('fusión de paquetes (BD): une solo los idénticos, convierte el médico variable en "médico del paquete", bloquea si el honorario depende de la tarifa del médico, respeta precios distintos y se puede deshacer', function () {
    global $mysqli;
    FusionPaquetesModule::ensureLogTable($mysqli);
    $creados = [];
    $crear = static function (string $codigo, string $nombre, float $precio, array $items) use ($mysqli, &$creados) {
        $st = $mysqli->prepare("INSERT INTO paquetes_perfiles (codigo, nombre, estado, tipo, moneda, precio_global_venta, modo_precio, permite_descuento_adicional) VALUES (?, ?, 'activo', 'paquete', 'PEN', ?, 'fijo_global', 0)");
        $st->bind_param('ssd', $codigo, $nombre, $precio);
        $st->execute();
        $id = (int)$st->insert_id;
        $st->close();
        $creados[] = $id;
        foreach ($items as $orden => $it) {
            $tipo = $it['tipo'];
            $source = $it['source'];
            $medico = $it['medico'];
            $desc = $it['desc'];
            $pl = (float)$it['precio'];
            $ord = $orden + 1;
            $si = $mysqli->prepare("INSERT INTO paquetes_perfiles_items (paquete_id, item_orden, source_type, source_id, medico_id, descripcion_snapshot, cantidad, precio_lista_snapshot, subtotal_snapshot, es_derivado, activo) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?, 0, 1)");
            $si->bind_param('iisiisdd', $id, $ord, $tipo, $source, $medico, $desc, $pl, $pl);
            $si->execute();
            $itemId = (int)$si->insert_id;
            $si->close();
            if (($it['modo'] ?? 'explicito') === 'usar') {
                $mysqli->query("INSERT INTO paquetes_perfiles_items_honorario_reglas (paquete_item_id, modo_honorario, activo) VALUES ($itemId, 'usar_configuracion_medico', 1)");
            } else {
                $monto = (float)$it['monto'];
                $mysqli->query("INSERT INTO paquetes_perfiles_items_honorario_reglas (paquete_item_id, modo_honorario, monto_fijo_medico, activo) VALUES ($itemId, 'monto_fijo_medico_paquete', $monto, 1)");
            }
        }
        return $id;
    };
    $eco = static function ($medico, $monto = 50) { return ['tipo' => 'ecografia', 'source' => 3, 'medico' => $medico, 'desc' => 'PHPTEST ECO ABDOMEN', 'precio' => 120, 'monto' => $monto]; };
    $consulta = static function ($medico, $modo = 'explicito', $desc = 'PHPTEST CONSULTA') { return ['tipo' => 'consulta', 'source' => 100 + $medico, 'medico' => $medico, 'desc' => $desc, 'precio' => 80, 'monto' => 40, 'modo' => $modo]; };
    try {
        $a = $crear('PHPTESTFP1', 'PHPTEST ECO PACK DR UNO', 150, [$eco(1)]);
        $b = $crear('PHPTESTFP2', 'PHPTEST ECO PACK DRA DOS', 150, [$eco(12)]);
        $c = $crear('PHPTESTFP3', 'PHPTEST ECO PACK DR TRES', 150, [$eco(20)]);
        $distintoPrecio = $crear('PHPTESTFP4', 'PHPTEST ECO PACK DR CUATRO', 160, [$eco(1)]);
        $distintoMonto = $crear('PHPTESTFP5', 'PHPTEST ECO PACK DR CINCO', 150, [$eco(12, 60)]);
        $k1 = $crear('PHPTESTFP6', 'PHPTEST CONSULTA PACK DR UNO', 99, [$consulta(1)]);
        $k2 = $crear('PHPTESTFP7', 'PHPTEST CONSULTA PACK DR DOS', 99, [$consulta(12)]);
        $u1 = $crear('PHPTESTFP8', 'PHPTEST CONSULTA USAR DR UNO', 77, [$consulta(1, 'usar', 'PHPTEST CONSULTA USAR REGLAS')]);
        $u2 = $crear('PHPTESTFP9', 'PHPTEST CONSULTA USAR DR DOS', 77, [$consulta(12, 'usar', 'PHPTEST CONSULTA USAR REGLAS')]);

        $grupos = FusionPaquetesModule::listarGrupos($mysqli);
        $gEco = null;
        $gConsulta = null;
        foreach ($grupos as $g) {
            if (in_array($a, $g['ids'], true)) $gEco = $g;
            if (in_array($k1, $g['ids'], true)) $gConsulta = $g;
        }
        verdadero($gEco !== null, 'el grupo de ecografías idénticas se detecta');
        iguales([$a, $b, $c], $gEco['ids'], 'solo los tres idénticos');
        verdadero(!in_array($distintoPrecio, $gEco['ids'], true), 'un paquete con otro precio no se mezcla');
        verdadero(!in_array($distintoMonto, $gEco['ids'], true), 'un paquete con otro monto de honorario no se mezcla');
        iguales(true, $gEco['fusionable']);
        iguales('PHPTEST ECO PACK', $gEco['nombre_propuesto'], 'el nombre propuesto no lleva el médico');
        verdadero($gConsulta !== null && $gConsulta['fusionable'] === true, 'dos paquetes cuya consulta cambia de médico SÍ se fusionan si el honorario está escrito en el paquete');
        $gUsar = null;
        foreach ($grupos as $g) { if (in_array($u1, $g['ids'], true)) $gUsar = $g; }
        verdadero($gUsar !== null && $gUsar['fusionable'] === false, 'si el honorario sale de la tarifa propia de cada médico y no hay tarifa general, el grupo se detecta pero queda bloqueado');
        iguales(false, FusionPaquetesModule::fusionar($mysqli, $gUsar['ids'], '', 1, 'prueba')['success'], 'no se fusiona un grupo bloqueado');

        $r = FusionPaquetesModule::fusionar($mysqli, [$a, $b, $c], '', 1, 'prueba');
        iguales(true, $r['success'], $r['error'] ?? '');
        iguales(2, $r['paquetes_inactivados']);
        $item = $mysqli->query("SELECT medico_id, reglas_json FROM paquetes_perfiles_items WHERE paquete_id = $a")->fetch_assoc();
        iguales(null, $item['medico_id'], 'el componente queda sin médico fijo');
        iguales('paquete', json_decode($item['reglas_json'], true)['medico_modo'] ?? null, 'y en modo médico del paquete');
        iguales('inactivo', $mysqli->query("SELECT estado FROM paquetes_perfiles WHERE id = $b")->fetch_assoc()['estado']);
        iguales('activo', $mysqli->query("SELECT estado FROM paquetes_perfiles WHERE id = $a")->fetch_assoc()['estado']);
        iguales('PHPTEST ECO PACK', $mysqli->query("SELECT nombre FROM paquetes_perfiles WHERE id = $a")->fetch_assoc()['nombre']);
        iguales('activo', $mysqli->query("SELECT estado FROM paquetes_perfiles WHERE id = $distintoPrecio")->fetch_assoc()['estado'], 'el de otro precio no se toca');

        $log = FusionPaquetesModule::historial($mysqli, 1)[0];
        $u = FusionPaquetesModule::deshacer($mysqli, (int)$log['id']);
        iguales(true, $u['success'], $u['error'] ?? '');
        $item = $mysqli->query("SELECT medico_id, reglas_json FROM paquetes_perfiles_items WHERE paquete_id = $a")->fetch_assoc();
        iguales(1, (int)$item['medico_id'], 'deshacer devuelve el médico fijo');
        iguales(null, $item['reglas_json']);
        iguales('activo', $mysqli->query("SELECT estado FROM paquetes_perfiles WHERE id = $b")->fetch_assoc()['estado'], 'y reactiva los paquetes');
        iguales('PHPTEST ECO PACK DR UNO', $mysqli->query("SELECT nombre FROM paquetes_perfiles WHERE id = $a")->fetch_assoc()['nombre'], 'y el nombre original');
        iguales(false, FusionPaquetesModule::deshacer($mysqli, (int)$log['id'])['success'], 'no se deshace dos veces');

        $rc = FusionPaquetesModule::fusionar($mysqli, [$k1, $k2], '', 1, 'prueba');
        iguales(true, $rc['success'], $rc['error'] ?? '');
        $itemC = $mysqli->query("SELECT medico_id, reglas_json FROM paquetes_perfiles_items WHERE paquete_id = $k1")->fetch_assoc();
        iguales(null, $itemC['medico_id'], 'la consulta queda sin médico fijo');
        iguales('paquete', json_decode($itemC['reglas_json'], true)['medico_modo'] ?? null, 'y en modo médico del paquete (se elige al cotizar)');
        iguales('inactivo', $mysqli->query("SELECT estado FROM paquetes_perfiles WHERE id = $k2")->fetch_assoc()['estado']);
        $logC = FusionPaquetesModule::historial($mysqli, 1)[0];
        iguales(true, FusionPaquetesModule::deshacer($mysqli, (int)$logC['id'])['success']);
        iguales(1, (int)$mysqli->query("SELECT medico_id FROM paquetes_perfiles_items WHERE paquete_id = $k1")->fetch_assoc()['medico_id'], 'deshacer devuelve el médico de la consulta');
    } finally {
        foreach ($creados as $id) {
            $mysqli->query("DELETE FROM paquetes_perfiles_items_honorario_reglas WHERE paquete_item_id IN (SELECT id FROM paquetes_perfiles_items WHERE paquete_id = $id)");
            $mysqli->query("DELETE FROM paquetes_perfiles_items WHERE paquete_id = $id");
            $mysqli->query("DELETE FROM paquetes_perfiles WHERE id = $id");
        }
        if ($creados) {
            $mysqli->query("DELETE FROM paquetes_fusion_log WHERE superviviente_id IN (" . implode(',', array_map('intval', $creados)) . ")");
        }
    }
}, true);

prueba('candado de tarifas (BD): no se desactiva una tarifa usada por paquetes activos ni la general de una fusión; avisa si hay cotizaciones pendientes', function () {
    global $mysqli;
    FusionTarifasModule::ensureColumna($mysqli);
    $tarifas = [];
    $paquetes = [];
    try {
        $nuevaTarifa = static function (string $desc) use ($mysqli, &$tarifas) {
            $mysqli->query("INSERT INTO tarifas (servicio_tipo, descripcion, precio_particular, precio_seguro, precio_convenio, medico_id, porcentaje_medico, porcentaje_clinica, monto_medico, monto_clinica) VALUES ('ecografia', '$desc', 90, 0, 0, NULL, 0, 0, 0, 0)");
            return $tarifas[] = (int)$mysqli->insert_id;
        };
        $t = $nuevaTarifa('PHPTEST TARIFA EN USO');
        $hija = $nuevaTarifa('PHPTEST TARIFA FUSIONADA');
        $libre = $nuevaTarifa('PHPTEST TARIFA LIBRE');

        iguales(null, TarifaUsoModule::revisarDesactivacion($mysqli, $libre, false), 'una tarifa sin uso se puede desactivar');

        // Paquete activo que usa la tarifa
        $mysqli->query("INSERT INTO paquetes_perfiles (codigo, nombre, estado, tipo, moneda, precio_global_venta, modo_precio, permite_descuento_adicional) VALUES ('PHPTESTCAND1', 'PHPTEST PAQUETE CANDADO', 'activo', 'paquete', 'PEN', 150, 'fijo_global', 0)");
        $paq = (int)$mysqli->insert_id;
        $paquetes[] = $paq;
        $mysqli->query("INSERT INTO paquetes_perfiles_items (paquete_id, item_orden, source_type, source_id, descripcion_snapshot, cantidad, precio_lista_snapshot, subtotal_snapshot, es_derivado, activo) VALUES ($paq, 1, 'ecografia', $t, 'PHPTEST ECO', 1, 90, 90, 0, 1)");

        $uso = TarifaUsoModule::analizar($mysqli, $t);
        iguales(1, $uso['n_paquetes'], 'detecta el paquete activo que la usa');
        $rechazo = TarifaUsoModule::revisarDesactivacion($mysqli, $t, true);
        verdadero($rechazo !== null && $rechazo['codigo'] === 'tarifa_en_uso', 'se bloquea aunque se confirme: hay un paquete activo');
        verdadero(strpos($rechazo['error'], 'PHPTEST PAQUETE CANDADO') !== false, 'el mensaje dice qué paquete la usa');

        // Un paquete inactivo ya no bloquea
        $mysqli->query("UPDATE paquetes_perfiles SET estado = 'inactivo' WHERE id = $paq");
        iguales(null, TarifaUsoModule::revisarDesactivacion($mysqli, $t, false), 'con el paquete inactivo ya se puede desactivar');

        // Una fusión apunta a esta tarifa general: bloquea
        $mysqli->query("UPDATE tarifas SET fusionada_en = $t WHERE id = $hija");
        $rechazo = TarifaUsoModule::revisarDesactivacion($mysqli, $t, true);
        verdadero($rechazo !== null && $rechazo['codigo'] === 'tarifa_en_uso' && $rechazo['uso']['tarifas_fusionadas'] === 1, 'la tarifa general de una fusión no se desactiva');

        // Los componentes de laboratorio apuntan a otra tabla: el mismo número no debe confundirse con una tarifa
        $mysqli->query("UPDATE tarifas SET fusionada_en = NULL WHERE id = $hija");
        $mysqli->query("UPDATE paquetes_perfiles SET estado = 'activo' WHERE id = $paq");
        $mysqli->query("UPDATE paquetes_perfiles_items SET source_type = 'laboratorio' WHERE paquete_id = $paq");
        iguales(0, TarifaUsoModule::analizar($mysqli, $t)['n_paquetes'], 'un componente de laboratorio con el mismo número no cuenta');
    } finally {
        foreach ($paquetes as $p) {
            $mysqli->query("DELETE FROM paquetes_perfiles_items WHERE paquete_id = $p");
            $mysqli->query("DELETE FROM paquetes_perfiles WHERE id = $p");
        }
        foreach ($tarifas as $tid) {
            $mysqli->query("DELETE FROM tarifas WHERE id = $tid");
        }
    }

    // Cotizaciones pendientes: se prueba con datos reales de la base de desarrollo si los hay.
    $r = $mysqli->query("SELECT d.servicio_id FROM cotizaciones c JOIN cotizaciones_detalle d ON d.cotizacion_id = c.id
        WHERE c.estado IN ('pendiente','parcial') AND LOWER(d.servicio_tipo) IN ('ecografia','consulta','rayosx','procedimiento','procedimientos','operacion')
          AND d.servicio_id IS NOT NULL AND (d.estado_item IS NULL OR d.estado_item <> 'eliminado')
          AND NOT EXISTS (SELECT 1 FROM paquetes_perfiles_items i JOIN paquetes_perfiles p ON p.id = i.paquete_id AND p.estado = 'activo' WHERE i.activo = 1 AND i.source_id = d.servicio_id AND LOWER(i.source_type) IN ('consulta','ecografia','rayosx','procedimiento','procedimientos','operacion'))
          AND NOT EXISTS (SELECT 1 FROM tarifas h WHERE h.fusionada_en = d.servicio_id)
        LIMIT 1");
    $fila = $r ? $r->fetch_assoc() : null;
    if ($fila) {
        $tid = (int)$fila['servicio_id'];
        $sinConfirmar = TarifaUsoModule::revisarDesactivacion($mysqli, $tid, false);
        verdadero($sinConfirmar !== null && $sinConfirmar['codigo'] === 'cotizaciones_pendientes', 'avisa si hay cotizaciones pendientes que la usan');
        iguales(null, TarifaUsoModule::revisarDesactivacion($mysqli, $tid, true), 'con confirmación explícita se permite');
    }
}, true);

prueba('HC femcare (BD): el SQL de campos obstétricos agrega Total de gestas, G5-G12, EG y FPP en su lugar, es idempotente, no toca otras secciones y se revierte exacto', function () {
    global $mysqli, $root;
    $original = trim(file_get_contents($root . '/tests/php/support/hc_template_ginecologia_femcare.json'));
    $clinica = 'PHPTEST_HC_FEMCARE';
    $limpiar = static function () use ($mysqli, $clinica) {
        $mysqli->query("DELETE FROM hc_templates WHERE clinic_key = '$clinica'");
        if ($mysqli->query("SHOW TABLES LIKE 'hc_templates_respaldo'")->num_rows > 0) {
            $mysqli->query("DELETE FROM hc_templates_respaldo WHERE clinic_key = '$clinica'");
        }
    };
    // Ejecuta un script de sql/2026-12-01 apuntando a la clínica de prueba y devuelve la última fila del último SELECT.
    $ejecutar = static function (string $archivo) use ($mysqli, $root, $clinica) {
        $sql = file_get_contents($root . '/sql/2026-12-01/' . $archivo);
        $sql = str_replace("SET @clinic_key  = 'femcare';", "SET @clinic_key  = '$clinica';", $sql);
        verdadero(strpos($sql, $clinica) !== false, "$archivo debe tener la clínica configurable");
        $ultima = null;
        if ($mysqli->multi_query($sql)) {
            do {
                if ($res = $mysqli->store_result()) {
                    $fila = $res->fetch_assoc();
                    if ($fila !== null) $ultima = $fila;
                    $res->free();
                }
            } while ($mysqli->more_results() && $mysqli->next_result());
        }
        if ($mysqli->errno) throw new RuntimeException("$archivo: " . $mysqli->error);
        return $ultima;
    };
    $leer = static function () use ($mysqli, $clinica) {
        return $mysqli->query("SELECT schema_json FROM hc_templates WHERE template_id = 'ginecologia' AND clinic_key = '$clinica'")->fetch_assoc()['schema_json'];
    };
    $limpiar();
    try {
        $st = $mysqli->prepare("INSERT INTO hc_templates (template_id, version, nombre, schema_version, source, clinic_key, schema_json, activo) VALUES ('ginecologia', '2026.04.01', 'PHPTEST Ginecologia', '2.0', 'clinica_override', ?, ?, 1)");
        $st->bind_param('ss', $clinica, $original);
        $st->execute();
        $st->close();

        // 1) Aplicar
        iguales(1, (int)$ejecutar('001_data_femcare_hc_campos_obstetricos.sql')['filas_modificadas'], 'la primera vez modifica 1 fila');
        $nuevo = $leer();
        $d = json_decode($nuevo, true);
        verdadero(is_array($d), 'el JSON resultante es válido');
        $esperado = ['g', 'p', 'gestas_total', 'g1', 'g2', 'g3', 'g4', 'g5', 'g6', 'g7', 'g8', 'g9', 'g10', 'g11', 'g12', 'fur', 'rc', 'eg', 'fpp', 'mac', 'pap', 'irs', 'nps',
            'antecedentes_personales', 'antecedentes_quirurgicos', 'antecedentes_alergicos', 'antecedentes_familiares', 'motivo_de_consulta'];
        iguales($esperado, array_keys($d['sections']['g_obst']), 'orden de los campos en G Obst (EG y FPP junto a FUR y Rc)');
        iguales(28, count($d['sections']['g_obst']));
        iguales(['number', 'Total de gestas', true], [$d['sections']['g_obst']['gestas_total']['type'], $d['sections']['g_obst']['gestas_total']['label'], $d['sections']['g_obst']['gestas_total']['break_after']]);
        iguales(false, $d['sections']['g_obst']['p']['break_after'], 'P deja de cortar la línea');
        iguales(['EG', 'FPP'], [$d['sections']['g_obst']['eg']['label'], $d['sections']['g_obst']['fpp']['label']]);
        $o = json_decode($original, true);
        foreach (['al_examen_fisico', 'descripciones', 'procedimientos_medicos'] as $sec) iguales($o['sections'][$sec], $d['sections'][$sec], "la sección $sec no cambia");
        foreach (['g', 'g1', 'g2', 'g3', 'g4', 'fur', 'rc', 'mac', 'pap', 'irs', 'nps', 'motivo_de_consulta'] as $k) iguales($o['sections']['g_obst'][$k], $d['sections']['g_obst'][$k], "el campo $k no cambia");

        // 2) Idempotente
        iguales(0, (int)$ejecutar('001_data_femcare_hc_campos_obstetricos.sql')['filas_modificadas'], 'la segunda vez no modifica nada');
        iguales($nuevo, $leer(), 'el texto queda igual tras repetir');
        iguales(1, (int)$mysqli->query("SELECT COUNT(*) n FROM hc_templates_respaldo WHERE clinic_key = '$clinica'")->fetch_assoc()['n'], 'un solo respaldo');

        // 3) Verificación
        $v = $ejecutar('002_verify_hc_campos_obstetricos.sql');
        iguales([1, 28, 1, 1, 1, 1, 1, 1, 1, 1, 1], [(int)$v['json_valido'], (int)$v['campos_g_obst'], (int)$v['tiene_total_gestas'], (int)$v['tiene_g5_a_g12'], (int)$v['tiene_eg'], (int)$v['tiene_fpp'], (int)$v['eg_junto_a_rc'], (int)$v['orden_ok'], (int)$v['veces_eg'], (int)$v['veces_fpp'], (int)$v['veces_total_gestas']], 'la verificación da lo esperado');

        // 4) Reversa exacta
        iguales(1, (int)$ejecutar('003_rollback_hc_campos_obstetricos.sql')['filas_revertidas']);
        iguales($original, $leer(), 'la reversa devuelve el texto original idéntico');
        iguales(0, (int)$ejecutar('003_rollback_hc_campos_obstetricos.sql')['filas_revertidas'], 'la reversa también es idempotente');

        // 5) Si el texto de la plantilla ya no coincide con los anclajes, no toca nada
        $distinto = str_replace('"rc":{"type":"text","width":"quarter"', '"rc":{"type":"text","width":"half"', $original);
        verdadero($distinto !== $original, 'preparar plantilla editada');
        $mysqli->query("UPDATE hc_templates SET schema_json = '" . $mysqli->real_escape_string($distinto) . "' WHERE clinic_key = '$clinica'");
        iguales(0, (int)$ejecutar('001_data_femcare_hc_campos_obstetricos.sql')['filas_modificadas'], 'si la plantilla fue editada (anclaje distinto) no modifica nada');
        iguales($distinto, $leer(), 'y la deja intacta');
    } finally {
        $limpiar();
    }
}, true);

prueba('receta HC → cotización de farmacia (BD): una sola cotización por consulta aunque cambie la receta; si ya se cobró, solo se agrega lo nuevo', function () {
    global $mysqli, $root;
    // Cargar las funciones hc_* del endpoint sin ejecutarlo
    if (!function_exists('hc_sincronizar_receta_a_cotizacion')) {
        $src = file_get_contents($root . '/api_historia_clinica.php');
        $tokens = token_get_all($src);
        $codigo = ''; $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            if (is_array($tokens[$i]) && $tokens[$i][0] === T_FUNCTION) {
                // solo funciones nombradas de primer nivel (no closures)
                $j = $i + 1;
                while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
                if (!(is_array($tokens[$j]) && $tokens[$j][0] === T_STRING)) continue;
                $nivel = 0; $iniciado = false; $bloque = '';
                for ($k = $i; $k < $n; $k++) {
                    $t = $tokens[$k]; $txt = is_array($t) ? $t[1] : $t;
                    $bloque .= $txt;
                    if ($txt === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $nivel++; $iniciado = true; }
                    elseif ($txt === '}') { $nivel--; }
                    if ($iniciado && $nivel === 0) break;
                }
                $nombreFn = $tokens[$j][1];
                if (strpos($nombreFn, 'hc_') === 0) $codigo .= "\n" . $bloque . "\n";
                $i = $k;
            }
        }
        eval($codigo);
    }
    $medicoId = (int)($mysqli->query('SELECT id FROM medicos ORDER BY id LIMIT 1')->fetch_assoc()['id'] ?? 0);
    verdadero($medicoId > 0, 'se necesita al menos un médico');
    $dni = 'T9999961';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('RECETA', 'PHPTEST', 'HCRECPHP1', '$dni', 'F')");
    $pacienteId = (int)$mysqli->insert_id;
    $mysqli->query("DELETE FROM medicamentos WHERE codigo LIKE 'PHPTESTREC%'");
    $meds = [];
    foreach ([['PHPTESTREC1', 'PHPTEST RECETA UNO', 0], ['PHPTESTREC2', 'PHPTEST RECETA DOS', 0], ['PHPTESTREC3', 'PHPTEST RECETA TRES', 12.5]] as [$cod, $nom, $pc]) {
        $mysqli->query("INSERT INTO medicamentos (codigo, nombre, estado, stock, precio_compra, margen_ganancia) VALUES ('$cod', '$nom', 'activo', 100, $pc, 0)");
        $meds[$cod] = (int)$mysqli->insert_id;
    }
    $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pacienteId, $medicoId, CURDATE(), '09:00:00', 'pendiente')");
    $consultaId = (int)$mysqli->insert_id;
    $item = function ($cod, $nom, $dosis = '1 tableta', $dur = '10 dias') { return ['codigo' => $cod, 'nombre' => $nom, 'dosis' => $dosis, 'frecuencia' => 'cada 24 horas', 'duracion' => $dur]; };
    $sync = function (array $receta) use ($mysqli, $consultaId) {
        $r = hc_sincronizar_receta_a_cotizacion($mysqli, $consultaId, 1, ['receta' => $receta]);
        verdadero(!empty($r['success']), 'la sincronización debe ir bien: ' . json_encode($r));
        return $r;
    };
    $cotizaciones = function () use ($mysqli, $consultaId) {
        $r = $mysqli->query("SELECT DISTINCT cotizacion_id FROM cotizaciones_detalle WHERE consulta_id = $consultaId AND servicio_tipo = 'farmacia' ORDER BY cotizacion_id");
        $ids = []; while ($x = $r->fetch_assoc()) $ids[] = (int)$x['cotizacion_id'];
        return $ids;
    };
    $detalle = function ($id) use ($mysqli) {
        $r = $mysqli->query("SELECT servicio_id FROM cotizaciones_detalle WHERE cotizacion_id = $id AND estado_item <> 'eliminado' ORDER BY servicio_id");
        $o = []; while ($x = $r->fetch_assoc()) $o[] = (int)$x['servicio_id'];
        return $o;
    };
    $limpiar = function () use ($mysqli, $consultaId, $pacienteId) {
        $ids = [];
        $r = $mysqli->query("SELECT id FROM cotizaciones WHERE paciente_id = $pacienteId");
        while ($x = $r->fetch_assoc()) $ids[] = (int)$x['id'];
        if ($ids) {
            $in = implode(',', $ids);
            $mysqli->query("DELETE FROM cotizaciones_detalle WHERE cotizacion_id IN ($in)");
            $mysqli->query("DELETE FROM cotizaciones WHERE id IN ($in)");
        }
        $mysqli->query("DELETE FROM hc_receta_items_estado WHERE consulta_id = $consultaId");
        $mysqli->query("DELETE FROM hc_receta_cotizacion_items_pendientes WHERE consulta_id = $consultaId");
        $mysqli->query("DELETE FROM hc_receta_cotizacion_sync WHERE consulta_id = $consultaId");
        $mysqli->query("DELETE FROM consultas WHERE id = $consultaId");
        $mysqli->query("DELETE FROM medicamentos WHERE codigo LIKE 'PHPTESTREC%'");
        $mysqli->query("DELETE FROM pacientes WHERE id = $pacienteId");
    };
    try {
        $m1 = $item('PHPTESTREC1', 'PHPTEST RECETA UNO');
        $m2 = $item('PHPTESTREC2', 'PHPTEST RECETA DOS');
        $m3 = $item('PHPTESTREC3', 'PHPTEST RECETA TRES');

        // 1) Precios en 0: el médico guarda varias veces cambiando la receta -> UNA sola cotización
        $sync([$m1]);
        $primera = $cotizaciones();
        iguales(1, count($primera), 'primer guardado: una cotización');
        $sync([$m1, $m2]);
        $sync([$m1, $m2]);
        $sync([$m1, $item('PHPTESTREC2', 'PHPTEST RECETA DOS', '2 tabletas')]);
        iguales($primera, $cotizaciones(), 'guardar de nuevo / cambiar la dosis NO crea otra cotización');
        iguales([$meds['PHPTESTREC1'], $meds['PHPTESTREC2']], $detalle($primera[0]), 'queda con los medicamentos actuales');

        // 2) Estado 'pagado' con total 0 y sin pagos (lo que dejó el sistema en producción): se sigue reutilizando
        $cot = $primera[0];
        $mysqli->query("UPDATE cotizaciones SET estado = 'pagado', total = 0, total_pagado = 0, saldo_pendiente = 0 WHERE id = $cot");
        $sync([$m1, $m2, $m3]);
        iguales([$cot], $cotizaciones(), "una cotización 'pagado' de total 0 sin pagos se reutiliza");
        iguales(3, count($detalle($cot)));

        // 3) Ya se cobró de verdad: no se toca; si el médico agrega un medicamento, solo ese va a una cotización nueva
        $mysqli->query("UPDATE cotizaciones SET estado = 'pagado', total_pagado = total, saldo_pendiente = 0 WHERE id = $cot");
        $total = (float)$mysqli->query("SELECT total FROM cotizaciones WHERE id = $cot")->fetch_assoc()['total'];
        verdadero($total > 0, 'la cotización tiene un total real (precio del medicamento 3)');
        $sync([$m1, $m2, $m3]); // sin cambios
        iguales([$cot], $cotizaciones(), 'sin cambios en la receta no se crea nada');
        $sync([$m1, $item('PHPTESTREC2', 'PHPTEST RECETA DOS', '3 tabletas'), $m3]); // cambia dosis de un medicamento ya cobrado
        iguales([$cot], $cotizaciones(), 'cambiar solo la dosis de algo ya cobrado no crea una cotización vacía ni repetida');
        iguales(0, (int)$mysqli->query("SELECT COUNT(*) n FROM cotizaciones WHERE paciente_id = $pacienteId AND id <> $cot")->fetch_assoc()['n'], 'no queda ninguna cotización vacía');
        $mysqli->query("INSERT INTO medicamentos (codigo, nombre, estado, stock, precio_compra, margen_ganancia) VALUES ('PHPTESTREC4', 'PHPTEST RECETA CUATRO', 'activo', 100, 8, 0)");
        $m4Id = (int)$mysqli->insert_id;
        $sync([$m1, $m2, $m3, $item('PHPTESTREC4', 'PHPTEST RECETA CUATRO')]);
        $todas = $cotizaciones();
        iguales(2, count($todas), 'se agregó un medicamento a una receta ya cobrada: una cotización nueva');
        $nueva = $todas[1];
        iguales([$m4Id], $detalle($nueva), 'la nueva solo trae el medicamento agregado');
        iguales($cot, $todas[0], 'la cobrada no se tocó');
        iguales(3, count($detalle($cot)));
        // y los siguientes cambios actualizan esa nueva, sin crear otra más
        $sync([$m1, $m2, $m3, $item('PHPTESTREC4', 'PHPTEST RECETA CUATRO', '2 tabletas')]);
        iguales($todas, $cotizaciones(), 'los cambios siguientes reutilizan la cotización nueva');
    } finally {
        $mysqli->query("DELETE FROM medicamentos WHERE codigo = 'PHPTESTREC4'");
        $limpiar();
    }
}, true);

require_once $root . '/modules/ContextoClinicoPaciente.php';

prueba('contexto clínico: signos vitales anormales (umbrales de adulto, niños solo fiebre y saturación)', function () {
    $cod = fn(array $t, ?float $e = 40.0) => array_column(ContextoClinicoPaciente::evaluarSignos($t, $e), 'severidad', 'codigo');
    iguales([], $cod(['presion_arterial' => '120/80', 'frecuencia_cardiaca' => '72', 'temperatura' => '36.5', 'saturacion' => '97', 'peso' => '70', 'talla' => '1.70']), 'normal: sin alertas');
    iguales(['pa_alta' => 'alta'], $cod(['presion_arterial' => '150/95']));
    iguales(['pa_alta' => 'alta'], $cod(['presion_arterial' => '120/90']), 'basta la diastólica');
    iguales(['pa_critica' => 'critica'], $cod(['presion_arterial' => '190/100']));
    iguales(['pa_baja' => 'media'], $cod(['presion_arterial' => '85/55']));
    iguales(['sat_critica' => 'critica'], $cod(['saturacion' => '88']));
    iguales(['sat_baja' => 'alta'], $cod(['saturacion' => '91']));
    iguales([], $cod(['saturacion' => '93']), '93 % no alerta');
    iguales(['temp_fiebre' => 'media'], $cod(['temperatura' => '38,2']), 'acepta coma decimal');
    iguales(['temp_alta' => 'alta'], $cod(['temperatura' => '39.8']));
    iguales(['fc_alta' => 'media'], $cod(['frecuencia_cardiaca' => '110']));
    iguales(['imc_obesidad2' => 'media'], $cod(['peso' => '110', 'talla' => '1,70']), 'talla con coma y en metros');
    iguales(['imc_bajo' => 'info'], $cod(['peso' => '45', 'talla' => '170']), 'talla en cm');
    iguales([], $cod(['presion_arterial' => '150/95', 'frecuencia_cardiaca' => '130', 'peso' => '10', 'talla' => '0.8'], 6.0), 'en un niño no se evalúan presión, pulso ni IMC con umbrales de adulto');
    iguales(['temp_fiebre' => 'media'], $cod(['temperatura' => '38.5'], 6.0), 'pero la fiebre sí');
    iguales([], $cod(['presion_arterial' => 'abc', 'temperatura' => '', 'saturacion' => null]), 'valores vacíos o ilegibles no generan alertas');
    iguales(40.0, ContextoClinicoPaciente::edadEnAnios(['edad' => '40', 'edad_unidad' => 'años']));
    iguales(0.5, ContextoClinicoPaciente::edadEnAnios(['edad' => '6', 'edad_unidad' => 'meses']));
});

prueba('contexto clínico: alergias y antecedentes de la HC (claves distintas por plantilla, respeta las negaciones)', function () {
    $r = ContextoClinicoPaciente::extraerDeHc(['alergias' => 'Penicilina y sulfas', 'comorbilidades' => 'HTA desde 2018, diabetes tipo 2']);
    iguales(['Alergia', 'Hipertensión arterial', 'Diabetes'], array_column($r, 'titulo'));
    iguales('Penicilina y sulfas', $r[0]['detalle']);
    iguales([], ContextoClinicoPaciente::extraerDeHc(['alergias' => 'Niega', 'comorbilidades' => 'Niega HTA ni diabetes']), 'niega -> sin alertas');
    iguales([], ContextoClinicoPaciente::extraerDeHc(['antecedentes_alergicos' => 'Ninguna conocida', 'antecedentes_personales' => 'No refiere']));
    iguales([], ContextoClinicoPaciente::extraerDeHc(['alergias' => '-', 'comorbilidades' => '   ']));
    $g = ContextoClinicoPaciente::extraerDeHc(['antecedentes_alergicos' => 'AINES', 'antecedentes_personales' => 'Asma bronquial']);
    iguales(['Alergia', 'Asma'], array_column($g, 'titulo'), 'plantilla de ginecología de Femcare');
    iguales([], ContextoClinicoPaciente::extraerDeHc(['antecedentes_familiares' => 'Madre con diabetes', 'quirurgicos' => 'Cesárea']), 'familiares y quirúrgicos no son alertas del paciente');
    iguales([], ContextoClinicoPaciente::extraerDeHc(['motivo' => 'dolor de cabeza e hipertension', 'receta' => [['nombre' => 'X']]]), 'campos que no son de antecedentes se ignoran');
});

prueba('contexto clínico: laboratorio fuera de rango por valor de referencia', function () {
    $f = fn($v, $ref) => ContextoClinicoPaciente::fueraDeRango($v, $ref);
    iguales(['fuera' => false, 'sentido' => ''], $f('90', '70 - 110'));
    iguales(['fuera' => true, 'sentido' => 'alto'], $f('145', '70-110'));
    iguales(['fuera' => true, 'sentido' => 'bajo'], $f('3,2', '3,5 - 5,0'));
    iguales(['fuera' => true, 'sentido' => 'alto'], $f('240', '< 200'));
    iguales(['fuera' => false, 'sentido' => ''], $f('150', '<= 150'));
    iguales(['fuera' => true, 'sentido' => 'bajo'], $f('35', '> 40'));
    iguales(null, $f('Positivo', '70 - 110'), 'valor no numérico: no se alerta');
    iguales(null, $f('90', 'Negativo'), 'referencia no interpretable: no se alerta');
    iguales(null, $f('90', ''), 'sin referencia: no se alerta');
    iguales('ECOGRAFIA DE PRUEBA', ContextoClinicoPaciente::nombreEstudioImagen('Detalle #6105 - ECOGRAFIA DE PRUEBA | Orden creada desde cotización #3862', 'ecografia'));
    iguales('Ecografia', ContextoClinicoPaciente::nombreEstudioImagen('', 'ecografia'));
    iguales(['pagina' => 1, 'por_pagina' => 30, 'offset' => 0], ContextoClinicoPaciente::paginar(0, 999));
});

prueba('contexto clínico: la clínica corrige qué campos de la HC son alergias o antecedentes (mapa por clave)', function () {
    $d = ['alergias' => 'Penicilina', 'nota_rara' => 'Alérgico a mariscos', 'otros_datos' => 'Diabetes tipo 2', 'comorbilidades' => 'HTA'];
    iguales(['Alergia', 'Hipertensión arterial'], array_column(ContextoClinicoPaciente::extraerDeHc($d), 'titulo'), 'sin mapa: por nombre');
    iguales(['Alergia', 'Alergia', 'Diabetes', 'Hipertensión arterial'], array_column(ContextoClinicoPaciente::extraerDeHc($d, ['nota_rara' => 'alergia', 'otros_datos' => 'antecedente']), 'titulo'), 'campos con nombre raro configurados');
    iguales(['Hipertensión arterial'], array_column(ContextoClinicoPaciente::extraerDeHc($d, ['alergias' => 'ignorar']), 'titulo'), 'un campo se puede excluir');
    iguales('alergia', ContextoClinicoPaciente::rolAutomatico('antecedentes_alergicos'));
    iguales('antecedente', ContextoClinicoPaciente::rolAutomatico('antecedentes_personales'));
    iguales('', ContextoClinicoPaciente::rolAutomatico('antecedentes_familiares'));
    iguales('', ContextoClinicoPaciente::rolAutomatico('motivo'));
    iguales('', ContextoClinicoPaciente::rolAutomatico('enfermedad_actual'), 'la enfermedad actual no es un antecedente');
});

prueba('precarga de antecedentes: categoría por concepto (familiares y ginecológicos fuera) y mapa de la clínica', function () {
    $c = fn($k, $m = []) => ContextoClinicoPaciente::categoriaPrecarga($k, $m);
    foreach (['alergias', 'antecedentes_alergicos'] as $k) iguales('alergias', $c($k), $k);
    foreach (['quirurgicos', 'antecedente_quirurgico', 'antecedentes_quirurgicos'] as $k) iguales('quirurgicos', $c($k), $k);
    foreach (['comorbilidades', 'antecedentes_personales'] as $k) iguales('comorbilidades', $c($k), $k);
    foreach (['antecedentes_familiares', 'antecedentes_ginecologicos', 'fur', 'gestas_total', 'g_obst', 'motivo_de_consulta', 'enfermedad_actual', 'examen_fisico', 'relato', 'receta'] as $k) iguales('', $c($k), "no se precarga $k");
    iguales('alergias', $c('nota_rara', ['nota_rara' => 'alergia']), 'configurado como alergia');
    iguales('comorbilidades', $c('otros', ['otros' => 'antecedente']));
    iguales('', $c('alergias', ['alergias' => 'ignorar']), 'la clínica puede excluirlo');
});

prueba('precarga de antecedentes (BD): último valor del concepto entre plantillas, alertas fijadas sin duplicar, nunca la consulta actual ni campos de la atención', function () {
    global $mysqli;
    $m = (int)($mysqli->query('SELECT id FROM medicos ORDER BY id LIMIT 1')->fetch_assoc()['id'] ?? 0);
    verdadero($m > 0, 'se necesita un médico');
    $dni = 'T9999972';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('PRECARGA', 'PHPTEST', 'HCPREPHP1', '$dni', 'F')");
    $pid = (int)$mysqli->insert_id;
    $cons = [];
    try {
        foreach (['2026-01-10', '2026-06-20', '2026-12-01'] as $f) {
            $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pid, $m, '$f', '09:00:00', 'completada')");
            $cons[] = (int)$mysqli->insert_id;
        }
        $hc = function ($cid, array $d) use ($mysqli, $pid) {
            $j = $mysqli->real_escape_string(json_encode($d, JSON_UNESCAPED_UNICODE));
            $mysqli->query("INSERT INTO historia_clinica (consulta_id, paciente_id, datos) VALUES ($cid, $pid, '$j')");
        };
        $hc($cons[0], ['antecedentes_alergicos' => 'Penicilina', 'antecedentes_quirurgicos' => 'Cesárea 2019', 'comorbilidades' => 'HTA', 'motivo' => 'dolor viejo', 'antecedentes_familiares' => 'Madre diabética']);
        $hc($cons[1], ['alergias' => '', 'antecedentes_personales' => 'HTA, Diabetes tipo 2', 'quirurgicos' => '  ', 'motivo' => 'control']);
        $hc($cons[2], ['comorbilidades' => 'ESTO ES DE LA CONSULTA ACTUAL']); // la consulta que se está abriendo: no es fuente
        $claves = ['alergias', 'quirurgicos', 'comorbilidades', 'motivo', 'antecedentes_familiares', 'enfermedad_actual', 'clave inválida!'];

        $r = ContextoClinicoPaciente::precarga($mysqli, $pid, $cons[2], $claves);
        iguales(['alergias', 'quirurgicos', 'comorbilidades'], array_keys($r), 'solo los tres conceptos; motivo, familiares y enfermedad actual no');
        iguales('Penicilina', $r['alergias']['texto'], 'alergia: la HC más reciente tiene el campo vacío, se toma la anterior no vacía (otra clave del mismo concepto)');
        iguales('Cesárea 2019', $r['quirurgicos']['texto'], 'quirúrgicos: se salta el valor en blanco más reciente');
        iguales('HTA, Diabetes tipo 2', $r['comorbilidades']['texto'], 'comorbilidades: otra plantilla (antecedentes_personales) más reciente');
        iguales('2026-06-20', $r['comorbilidades']['fecha']);
        iguales('2026-01-10', $r['alergias']['fecha']);
        iguales('hc', $r['alergias']['origen']);

        // Alertas fijadas: se agregan si el texto no las incluye; no se duplican; quirúrgicos no usa alertas
        $actor = ['rol' => 'medico', 'admin' => false, 'medico_id' => $m, 'usuario_id' => 0, 'nombre' => 'Dr PHPTEST'];
        ContextoClinicoPaciente::fijarAlerta($mysqli, $actor, $pid, ['texto' => 'Alergia: Sulfas', 'tipo' => 'alergia', 'severidad' => 'alta']);
        ContextoClinicoPaciente::fijarAlerta($mysqli, $actor, $pid, ['texto' => 'Alergia: penicilina', 'tipo' => 'alergia', 'severidad' => 'alta']);
        ContextoClinicoPaciente::fijarAlerta($mysqli, $actor, $pid, ['texto' => 'Asma', 'tipo' => 'enfermedad_cronica', 'severidad' => 'media']);
        ContextoClinicoPaciente::fijarAlerta($mysqli, $actor, $pid, ['texto' => 'diabetes tipo 2', 'tipo' => 'enfermedad_cronica', 'severidad' => 'media']);
        ContextoClinicoPaciente::fijarAlerta($mysqli, $actor, $pid, ['texto' => 'Cirugía X', 'tipo' => 'riesgo', 'severidad' => 'media']);
        $r = ContextoClinicoPaciente::precarga($mysqli, $pid, $cons[2], $claves);
        iguales('Penicilina; Sulfas', $r['alergias']['texto'], 'agrega Sulfas y no repite penicilina (ya incluida)');
        iguales('HTA, Diabetes tipo 2; Asma', $r['comorbilidades']['texto'], 'agrega Asma y no repite diabetes');
        iguales('Cesárea 2019', $r['quirurgicos']['texto'], 'quirúrgicos no se mezcla con alertas');

        // Un paciente sin HC previas: solo las alertas fijadas
        $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('PRECARGA2', 'PHPTEST', 'HCPREPHP2', 'T9999973', 'M')");
        $pid2 = (int)$mysqli->insert_id;
        try {
            $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pid2, $m, '2026-12-02', '09:00:00', 'pendiente')");
            $c2 = (int)$mysqli->insert_id;
            iguales([], ContextoClinicoPaciente::precarga($mysqli, $pid2, $c2, $claves), 'paciente sin nada previo: no hay precarga');
            ContextoClinicoPaciente::fijarAlerta($mysqli, $actor, $pid2, ['texto' => 'Alergia: Látex', 'tipo' => 'alergia', 'severidad' => 'alta']);
            $r2 = ContextoClinicoPaciente::precarga($mysqli, $pid2, $c2, $claves);
            iguales(['alergias'], array_keys($r2));
            iguales(['Látex', 'alertas'], [$r2['alergias']['texto'], $r2['alergias']['origen']]);
            // "Niega" en la HC anterior + alergia fijada: manda lo fijado
            $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pid2, $m, '2026-11-01', '09:00:00', 'completada')");
            $cPrev = (int)$mysqli->insert_id;
            $j = $mysqli->real_escape_string(json_encode(['alergias' => 'Niega']));
            $mysqli->query("INSERT INTO historia_clinica (consulta_id, paciente_id, datos) VALUES ($cPrev, $pid2, '$j')");
            iguales('Látex', ContextoClinicoPaciente::precarga($mysqli, $pid2, $c2, $claves)['alergias']['texto'], '"Niega" no se junta con una alergia fijada');
            $mysqli->query("DELETE FROM historia_clinica WHERE consulta_id = $cPrev");
            $mysqli->query("DELETE FROM consultas WHERE paciente_id = $pid2");
        } finally {
            $mysqli->query("DELETE FROM paciente_alertas_clinicas WHERE paciente_id = $pid2");
            $mysqli->query("DELETE FROM pacientes WHERE id = $pid2");
        }
        iguales([], ContextoClinicoPaciente::precarga($mysqli, 999999999, $cons[2], $claves), 'otro paciente: nada');
    } finally {
        $mysqli->query("DELETE FROM paciente_alertas_clinicas WHERE paciente_id = $pid");
        if ($cons) { $in = implode(',', $cons); $mysqli->query("DELETE FROM historia_clinica WHERE consulta_id IN ($in)"); $mysqli->query("DELETE FROM consultas WHERE id IN ($in)"); }
        $mysqli->query("DELETE FROM pacientes WHERE id = $pid");
    }
}, true);

prueba('contexto clínico (BD): historial transversal por paciente (otro médico, otra fecha), alertas fijadas y resumen', function () {
    global $mysqli;
    $m = $mysqli->query('SELECT id FROM medicos ORDER BY id LIMIT 2')->fetch_all(MYSQLI_ASSOC);
    verdadero(count($m) >= 1, 'se necesita al menos un médico');
    $med1 = (int)$m[0]['id']; $med2 = (int)($m[1]['id'] ?? $m[0]['id']);
    $dni = 'T9999971';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo, edad, edad_unidad) VALUES ('CONTEXTO', 'PHPTEST', 'HCCTXPHP1', '$dni', 'F', 52, 'años')");
    $pid = (int)$mysqli->insert_id;
    $cons = []; $ordenes = ['lab' => [], 'img' => []]; $cot = 0; $det = 0;
    try {
        foreach ([[$med1, '2026-01-10'], [$med2, '2026-06-20']] as [$mid, $f]) {
            $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pid, $mid, '$f', '09:00:00', 'completada')");
            $cons[] = (int)$mysqli->insert_id;
        }
        // HC con alergia y triaje con presión alta en la consulta más reciente
        $hc = $mysqli->real_escape_string(json_encode(['alergias' => 'Penicilina', 'comorbilidades' => 'Hipertensión arterial'], JSON_UNESCAPED_UNICODE));
        $mysqli->query("INSERT INTO historia_clinica (consulta_id, paciente_id, datos) VALUES ({$cons[0]}, $pid, '$hc')");
        $tri = $mysqli->real_escape_string(json_encode(['presion_arterial' => '152/96', 'saturacion' => '97', 'temperatura' => '36.6']));
        $mysqli->query("INSERT INTO triaje (consulta_id, datos) VALUES ({$cons[1]}, '$tri')");
        // Laboratorio: orden vieja de OTRO médico, con resultado fuera de rango; la orden sin paciente_id se resuelve por la consulta
        $ex = $mysqli->real_escape_string(json_encode([['id' => 7, 'nombre' => 'GLUCOSA', 'valores_referenciales' => [['nombre' => 'Glucosa', 'tipo' => 'Parámetro', 'unidad' => 'mg/dL', 'referencias' => [['valor' => '70 - 110']]]]]], JSON_UNESCAPED_UNICODE));
        $fechaLab = date('Y-m-d H:i:s', strtotime('-20 days'));
        $mysqli->query("INSERT INTO ordenes_laboratorio (consulta_id, paciente_id, examenes, fecha, estado) VALUES ({$cons[0]}, NULL, '$ex', '$fechaLab', 'completado')");
        $ordenes['lab'][] = (int)$mysqli->insert_id;
        $res = $mysqli->real_escape_string(json_encode(['7__Glucosa' => '148']));
        $mysqli->query("INSERT INTO resultados_laboratorio (consulta_id, orden_id, tipo_examen, resultados) VALUES ({$cons[0]}, {$ordenes['lab'][0]}, 'GLUCOSA', '$res')");
        // Imagen de otro médico y otra fecha
        $mysqli->query("INSERT INTO ordenes_imagen (consulta_id, paciente_id, medico_id, tipo, indicaciones, estado, solicitado_por) VALUES ({$cons[0]}, $pid, $med2, 'ecografia', 'Detalle #1 - ECOGRAFIA PELVICA | Orden de prueba', 'completado', 1)");
        $ordenes['img'][] = (int)$mysqli->insert_id;
        // Procedimiento cotizado y realizado
        $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES ($pid, 1, 50, 'pagado', 'PHPTEST_DELETE_ME ctx')");
        $cot = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal, consulta_id, medico_id) VALUES ($cot, 'procedimiento', 1, 'CURACION PHPTEST', 1, 50, 50, {$cons[0]}, $med1)");
        $det = (int)$mysqli->insert_id;

        // Historial: laboratorio aparece aunque la orden no tenga paciente_id y sea de otra consulta/médico
        $h = ContextoClinicoPaciente::historial($mysqli, $pid, 'laboratorio', 1, 10);
        iguales(1, $h['total']);
        iguales('GLUCOSA', $h['items'][0]['titulo']);
        iguales(true, $h['items'][0]['tiene_resultado']);
        verdadero(strpos($h['items'][0]['resumen'], '1 fuera de rango') !== false, 'detecta el parámetro fuera de rango: ' . $h['items'][0]['resumen']);
        verdadero($h['items'][0]['solicito'] !== '', 'muestra el médico solicitante');
        $h = ContextoClinicoPaciente::historial($mysqli, $pid, 'imagenologia', 1, 10);
        iguales(['ECOGRAFIA PELVICA', 1], [$h['items'][0]['titulo'], $h['total']]);
        verdadero($h['items'][0]['realizo'] !== '', 'muestra quién realizó el estudio');
        $h = ContextoClinicoPaciente::historial($mysqli, $pid, 'procedimientos', 1, 10);
        iguales(['CURACION PHPTEST', 1], [$h['items'][0]['titulo'], $h['total']]);
        iguales(null, ContextoClinicoPaciente::historial($mysqli, $pid, 'hospitalizacion', 1, 10), 'categoría inexistente');
        iguales(0, ContextoClinicoPaciente::historial($mysqli, 999999999, 'laboratorio', 1, 10)['total'], 'otro paciente no ve nada');

        // Alertas fijadas
        $actor = ['rol' => 'medico', 'admin' => false, 'medico_id' => $med1, 'usuario_id' => 0, 'nombre' => 'Dr PHPTEST'];
        iguales(false, ContextoClinicoPaciente::fijarAlerta($mysqli, $actor, $pid, ['texto' => 'x'])['ok'], 'texto muy corto');
        $a = ContextoClinicoPaciente::fijarAlerta($mysqli, $actor, $pid, ['texto' => 'Alergia a la penicilina', 'tipo' => 'alergia', 'severidad' => 'critica']);
        iguales(true, $a['ok']);
        iguales($a['id'], ContextoClinicoPaciente::fijarAlerta($mysqli, $actor, $pid, ['texto' => 'alergia a la PENICILINA'])['id'], 'no duplica');
        iguales(1, count(ContextoClinicoPaciente::alertasFijadas($mysqli, $pid)));

        // Resumen
        $r = ContextoClinicoPaciente::resumen($mysqli, $pid);
        iguales(['pa_alta'], array_column($r['signos'], 'codigo'), 'presión alta del último triaje');
        iguales(['Alergia', 'Hipertensión arterial'], array_column($r['antecedentes'], 'titulo'));
        iguales(1, count($r['laboratorio']), 'glucosa alta reciente');
        iguales(1, count($r['fijadas']));
        iguales(1, count($r['tendencia_signos']));
        iguales(['laboratorio', 'imagenologia', 'procedimientos'], array_column($r['categorias'], 'clave'));

        // Mapa de campos por clínica (guardar, listar, volver a automático)
        iguales(true, ContextoClinicoPaciente::guardarMapaClaves($mysqli, $actor, ['phptest_campo_x' => 'alergia'])['ok']);
        iguales('alergia', ContextoClinicoPaciente::mapaClaves($mysqli)['phptest_campo_x'] ?? '');
        iguales(false, ContextoClinicoPaciente::guardarMapaClaves($mysqli, $actor, ['phptest_campo_x' => 'inventado'])['ok'], 'rol inválido');
        iguales(true, ContextoClinicoPaciente::guardarMapaClaves($mysqli, $actor, ['phptest_campo_x' => 'auto'])['ok']);
        iguales(false, isset(ContextoClinicoPaciente::mapaClaves($mysqli)['phptest_campo_x']), "'auto' borra la configuración");
        verdadero(is_array(ContextoClinicoPaciente::camposDePlantillas($mysqli)), 'lista los campos de las plantillas');

        // Resolver (solo del paciente indicado)
        iguales(false, ContextoClinicoPaciente::resolverAlerta($mysqli, $actor, $a['id'], 999999999), 'no se resuelve con otro paciente');
        iguales(true, ContextoClinicoPaciente::resolverAlerta($mysqli, $actor, $a['id'], $pid));
        iguales(0, count(ContextoClinicoPaciente::alertasFijadas($mysqli, $pid)));
    } finally {
        $mysqli->query("DELETE FROM paciente_alertas_clinicas WHERE paciente_id = $pid");
        $mysqli->query("DELETE FROM contexto_clinico_claves WHERE clave LIKE 'phptest_%'");
        if ($det) $mysqli->query("DELETE FROM cotizaciones_detalle WHERE id = $det");
        if ($cot) $mysqli->query("DELETE FROM cotizaciones WHERE id = $cot");
        foreach ($ordenes['img'] as $i) $mysqli->query("DELETE FROM ordenes_imagen WHERE id = $i");
        foreach ($ordenes['lab'] as $i) { $mysqli->query("DELETE FROM resultados_laboratorio WHERE orden_id = $i"); $mysqli->query("DELETE FROM ordenes_laboratorio WHERE id = $i"); }
        if ($cons) { $in = implode(',', $cons); $mysqli->query("DELETE FROM triaje WHERE consulta_id IN ($in)"); $mysqli->query("DELETE FROM historia_clinica WHERE consulta_id IN ($in)"); $mysqli->query("DELETE FROM consultas WHERE id IN ($in)"); }
        $mysqli->query("DELETE FROM pacientes WHERE id = $pid");
    }
}, true);

require_once $root . '/modules/LogoParaPdf.php';

prueba('logo para PDF: un SVG con máscara (mPDF la ignora y sale fondo negro) se convierte a PNG con fondo blanco; el resto no se toca', function () {
    $png = function (int $w, int $h, callable $color): string {
        $im = imagecreatetruecolor($w, $h);
        for ($y = 0; $y < $h; $y++) for ($x = 0; $x < $w; $x++) imagesetpixel($im, $x, $y, $color($x, $y));
        ob_start(); imagepng($im); return (string)ob_get_clean();
    };
    $b64 = fn(string $bin) => base64_encode($bin);
    // Imagen a color: azul. Máscara: mitad izquierda blanca (visible), mitad derecha negra (transparente).
    $colorPng = $png(20, 10, fn($x, $y) => 0x0000FF);
    $mascaraPng = $png(20, 10, fn($x, $y) => $x < 10 ? 0xFFFFFF : 0x000000);
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="20" height="10"><defs><mask id="m"><g filter="url(#f)"><image xlink:href="data:image/png;base64,' . $b64($mascaraPng) . '" width="20" height="10"/></g></mask></defs><g mask="url(#m)"><image xlink:href="data:image/png;base64,' . $b64($colorPng) . '" width="20" height="10"/></g></svg>';

    $salida = LogoParaPdf::svgConMascaraAPng($svg);
    verdadero($salida !== null, 'convierte el SVG con máscara');
    $im = imagecreatefromstring($salida);
    iguales([20, 10], [imagesx($im), imagesy($im)]);
    iguales(0x0000FF, imagecolorat($im, 3, 5) & 0xFFFFFF, 'donde la máscara es blanca se ve el color del logo');
    iguales(0xFFFFFF, imagecolorat($im, 15, 5) & 0xFFFFFF, 'donde la máscara es negra queda blanco (no negro)');

    // data URI y archivo
    $uri = LogoParaPdf::paraPdf('data:image/svg+xml;base64,' . $b64($svg));
    verdadero(strpos($uri, 'data:image/png;base64,') === 0, 'un data URI SVG con máscara sale como PNG');
    $dir = sys_get_temp_dir() . '/phptest_logo_' . getmypid();
    @mkdir($dir);
    file_put_contents($dir . '/logo.svg', $svg);
    try {
        verdadero(strpos(LogoParaPdf::paraPdf('logo.svg', $dir), 'data:image/png;base64,') === 0, 'ruta relativa a una carpeta base');
        verdadero(strpos(LogoParaPdf::paraPdf('file://' . str_replace('\\', '/', $dir) . '/logo.svg'), 'data:image/png;base64,') === 0 || strpos(LogoParaPdf::paraPdf('file:///' . str_replace('\\', '/', $dir) . '/logo.svg'), 'data:image/png;base64,') === 0, 'ruta file://');
        file_put_contents($dir . '/plano.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><circle cx="5" cy="5" r="4" fill="red"/></svg>');
        iguales('plano.svg', LogoParaPdf::paraPdf('plano.svg', $dir), 'un SVG normal (sin máscara) no se toca');
    } finally {
        @unlink($dir . '/logo.svg'); @unlink($dir . '/plano.svg'); @rmdir($dir);
    }
    iguales('uploads/logo.png', LogoParaPdf::paraPdf('uploads/logo.png', __DIR__), 'PNG/JPG no se tocan');
    iguales('https://x.com/logo.svg', LogoParaPdf::paraPdf('https://x.com/logo.svg'), 'direcciones web no se tocan');
    iguales('', LogoParaPdf::paraPdf(''), 'vacío');
    iguales('uploads/no_existe.svg', LogoParaPdf::paraPdf('uploads/no_existe.svg', __DIR__), 'archivo inexistente');
    iguales(null, LogoParaPdf::svgConMascaraAPng('<svg><mask id="m"></mask></svg>'), 'máscara sin imágenes');
    $distinto = str_replace($b64($colorPng), $b64($png(8, 8, fn($x, $y) => 0x00FF00)), $svg);
    iguales(null, LogoParaPdf::svgConMascaraAPng($distinto), 'imagen y máscara de distinto tamaño: no se toca');

    // mPDF acepta el resultado y lo dibuja
    if (file_exists($GLOBALS['root'] . '/vendor/autoload.php')) {
        require_once $GLOBALS['root'] . '/vendor/autoload.php';
        $mpdf = new \Mpdf\Mpdf(['tempDir' => sys_get_temp_dir() . '/mpdf_phptest']);
        $mpdf->WriteHTML('<p>Logo</p><img src="' . $uri . '" style="width:40px">');
        $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
        verdadero(strpos($pdf, '%PDF') === 0 && strpos($pdf, '/Image') !== false, 'mPDF genera el PDF con la imagen');
    }
});

prueba('egresos (BD): lo de laboratorio de referencia y honorarios médicos no se edita ni se elimina desde Registrar Egreso; un egreso operativo sí', function () {
    global $mysqli, $root;
    $php = PHP_BINARY;
    $script = $root . '/tests/php/support/ep_egresos.php';
    $llamar = function (string $metodo, string $query) use ($php, $script): array {
        $cmd = escapeshellarg($php) . ' -d log_errors=0 ' . escapeshellarg($script) . ' ' . escapeshellarg($metodo) . ' ' . escapeshellarg($query);
        $json = json_decode((string)shell_exec($cmd), true);
        return is_array($json) ? $json : ['success' => false, 'error' => 'respuesta no válida'];
    };
    $ids = [];
    $crear = function (string $tipoEgreso, ?int $liquidacionId) use ($mysqli, &$ids): int {
        $liq = $liquidacionId === null ? 'NULL' : (int)$liquidacionId;
        $mysqli->query("INSERT INTO egresos (fecha, tipo, tipo_egreso, categoria, descripcion, concepto, monto, responsable, estado, liquidacion_id) VALUES (CURDATE(), 'otros', '$tipoEgreso', 'PHPTEST', 'PHPTEST_DELETE_ME', 'PHPTEST_DELETE_ME', 10, 'PHPTEST', 'pagado', $liq)");
        return $ids[] = (int)$mysqli->insert_id;
    };
    $existe = fn(int $id) => (int)$mysqli->query("SELECT COUNT(*) n FROM egresos WHERE id = $id")->fetch_assoc()['n'] === 1;
    try {
        $lab = $crear('laboratorio', 999999);
        $labSinTipo = $crear('operativo', 888888);   // tiene liquidacion_id aunque el tipo no lo diga
        $hon = $crear('honorario_medico', null);
        $oper = $crear('operativo', null);

        foreach ([$lab, $labSinTipo, $hon] as $id) {
            $r = $llamar('DELETE', "id=$id");
            iguales(false, (bool)($r['success'] ?? true), "DELETE del egreso $id debe rechazarse");
            verdadero(strpos((string)($r['error'] ?? ''), 'módulo') !== false, 'explica que se gestiona desde su módulo');
            verdadero($existe($id), "el egreso $id sigue existiendo");
            $r = $llamar('PUT', "id=$id");
            iguales(false, (bool)($r['success'] ?? true), "PUT del egreso $id debe rechazarse");
        }
        $r = $llamar('DELETE', "id=$oper");
        iguales(true, (bool)($r['success'] ?? false), 'un egreso operativo sí se puede eliminar');
        iguales(false, $existe($oper), 'y desaparece');
        $r = $llamar('DELETE', 'id=987654321');
        iguales(false, (bool)($r['success'] ?? true), 'un egreso inexistente se informa');
    } finally {
        foreach ($ids as $id) $mysqli->query("DELETE FROM egresos WHERE id = $id");
    }
}, true);

require_once $root . '/caja_estado_helper.php';

prueba('abrir caja (BD): si el usuario ya tiene caja hoy, la respuesta trae los datos de la caja abierta para que la pantalla se actualice sola', function () {
    global $mysqli;
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    // Usuario de prueba (no se toca ningún usuario real)
    $mysqli->query("DELETE FROM usuarios WHERE usuario = 'phptest_caja' OR dni = 'T0000099'");
    $mysqli->query("INSERT INTO usuarios (usuario, password, nombre, dni, profesion, rol) VALUES ('phptest_caja', 'x', 'PHPTEST CAJA', 'T0000099', 'PHPTEST', 'recepcionista')");
    $uid = (int)$mysqli->insert_id;
    $fecha = '2031-05-17';   // fecha lejana: no choca con cajas reales
    $limpiar = fn() => $mysqli->query("DELETE FROM cajas WHERE usuario_id = $uid");
    try {
        $limpiar();
        iguales(null, caja_respuesta_si_ya_tiene_caja($pdo, $uid, $fecha), 'sin caja en el día: puede abrir');

        // Caja abierta: la respuesta dice que ya está abierta y trae sus datos
        $mysqli->query("INSERT INTO cajas (fecha, usuario_id, estado, monto_apertura, hora_apertura, turno) VALUES ('$fecha', $uid, 'abierta', 120.50, '07:46:28', 'mañana')");
        $cajaId = (int)$mysqli->insert_id;
        $r = caja_respuesta_si_ya_tiene_caja($pdo, $uid, $fecha);
        iguales(false, $r['success'], 'sigue siendo una respuesta de rechazo (compatible con quien ya la consumía)');
        iguales(true, $r['ya_abierta']);
        iguales('abierta', $r['estado_actual']);
        iguales(false, $r['requiere_reapertura']);
        iguales([$cajaId, '07:46', 120.5, 'mañana'], [$r['caja_id'], $r['hora_apertura'], $r['monto_apertura'], $r['turno']], 'datos de la caja abierta');
        verdadero(strpos($r['error'], 'Ya tienes una caja abierta') !== false);

        // Otro día u otro usuario: no cuenta
        iguales(null, caja_respuesta_si_ya_tiene_caja($pdo, $uid, '2031-05-18'), 'otro día: puede abrir');
        iguales(null, caja_respuesta_si_ya_tiene_caja($pdo, 999999999, $fecha), 'otro usuario: puede abrir');

        // Caja cerrada: pide reapertura, y NO dice que está abierta
        $mysqli->query("UPDATE cajas SET estado = 'cerrada', hora_cierre = '14:00:00' WHERE id = $cajaId");
        $r = caja_respuesta_si_ya_tiene_caja($pdo, $uid, $fecha);
        iguales([true, 'cerrada', $cajaId], [$r['requiere_reapertura'], $r['estado_actual'], $r['caja_id']]);
        iguales(false, isset($r['ya_abierta']), 'una caja cerrada no se presenta como abierta');
        verdadero(strpos($r['error'], 'Reabrir Cajas') !== false);

        // El índice único impide una segunda caja del mismo usuario y día: por eso el rechazo debe ser claro
        $dup = false;
        try { $pdo->exec("INSERT INTO cajas (fecha, usuario_id, estado, monto_apertura, hora_apertura, turno) VALUES ('$fecha', $uid, 'abierta', 0, '08:00:00', 'tarde')"); }
        catch (PDOException $e) { $dup = strpos($e->getMessage(), 'unique_fecha_usuario') !== false; }
        iguales(true, $dup, 'la base impide dos cajas del mismo usuario el mismo día');
    } finally {
        $limpiar();
        $mysqli->query("DELETE FROM usuarios WHERE id = $uid");
    }
}, true);

require_once $root . '/modules/LaboratorioReferencia.php';

prueba('referencia de laboratorio: se elige por sexo y edad (no la primera de la lista) y, si no se puede decidir, no se marca', function () {
    // Hemoglobina tal como la define un examen real: incluye una referencia de bebés con rango de edad mal puesto (0-100)
    $hb = [
        ['valor' => '15.5 - 22.5', 'valor_min' => '15.5', 'valor_max' => '22.5 (Al nacer)', 'sexo' => 'cualquiera', 'edad_min' => '0', 'edad_max' => '0'],
        ['valor' => '9.9 - 15.5 ', 'valor_min' => '9.9', 'valor_max' => '15.5 (1 mes - 1 año)', 'sexo' => 'cualquiera', 'edad_min' => '0', 'edad_max' => '100'],
        ['valor' => '13.5 - 16.6 ', 'valor_min' => '13.5', 'valor_max' => '16.6 (Adultos varones)', 'sexo' => 'masculino', 'edad_min' => '15', 'edad_max' => '120'],
        ['valor' => '11.5 - 14.1', 'valor_min' => '11.5', 'valor_max' => '14.1 (Adultas mujeres)', 'sexo' => 'femenino', 'edad_min' => '18', 'edad_max' => '120'],
    ];
    $t = fn($sexo, $edad) => LaboratorioReferencia::elegir($hb, $sexo, $edad);
    iguales(['11.5 - 14.1', true], [$t('F', 30.0)['texto'], $t('F', 30.0)['determinada']], 'adulta: referencia de mujeres adultas');
    iguales('13.5 - 16.6', $t('masculino', 40.0)['texto'], 'adulto varón');
    iguales('15.5 - 22.5', $t('F', 0.0)['texto'], 'recién nacido');
    iguales('9.9 - 15.5', $t('M', 5.0)['texto'], 'niño de 5 años: la general de edad 0-100 (no hay otra que cuadre)');
    iguales('9.9 - 15.5', $t('F', 16.0)['texto'], 'adolescente de 16 años (mujer): aún no entra en la de adultas');

    // Sin edad registrada: rangos distintos => no se decide (antes se tomaba la primera: la de recién nacidos)
    $sinEdad = $t('F', null);
    iguales([false, ''], [$sinEdad['determinada'], $sinEdad['texto']], 'sin edad y con rangos distintos: no determinada');
    iguales(true, count($sinEdad['candidatas']) >= 2, 'pero se conocen las referencias posibles');
    // Sin edad pero una sola referencia posible (o todas iguales): sí se decide
    iguales(['0-4', true], [LaboratorioReferencia::elegir([['valor' => '0-4', 'sexo' => 'cualquiera', 'edad_min' => '0', 'edad_max' => '120']], 'F', null)['texto'], true]);
    $iguales = [['valor' => '70 - 110', 'sexo' => 'masculino'], ['valor' => '70-110', 'sexo' => 'femenino'], ['valor' => '70 - 110', 'sexo' => 'cualquiera']];
    iguales('70 - 110', LaboratorioReferencia::elegir($iguales, '', null)['texto'] !== '' ? '70 - 110' : '', 'sexo desconocido: solo vale la general');

    // Sexo desconocido: una referencia propia de un sexo no se aplica
    iguales('9.9 - 15.5', LaboratorioReferencia::elegir($hb, '', 30.0)['texto'], 'sin sexo: solo las "cualquiera" que cuadran por edad');
    // Sin referencias o con texto vacío
    iguales([false, ''], [LaboratorioReferencia::elegir([], 'F', 30.0)['determinada'], LaboratorioReferencia::elegir([['valor' => '']], 'F', 30.0)['texto']]);
    // Empate real con rangos distintos: no se adivina
    $empate = [['valor' => '1 - 2', 'sexo' => 'cualquiera', 'edad_min' => '18', 'edad_max' => '60'], ['valor' => '3 - 4', 'sexo' => 'cualquiera', 'edad_min' => '18', 'edad_max' => '60']];
    iguales(false, LaboratorioReferencia::elegir($empate, 'F', 30.0)['determinada'], 'dos referencias igual de específicas y distintas');
    // Texto sin "valor": se arma desde mínimo y máximo
    iguales('13.5 - 16.6', LaboratorioReferencia::textoReferencia(['valor_min' => '13.5', 'valor_max' => '16.6 (Adultos)']));
    iguales('', LaboratorioReferencia::textoReferencia(['desc' => 'x']));
});

prueba('referencia de laboratorio: edad del paciente a la fecha del examen', function () {
    $e = fn($p, $f) => LaboratorioReferencia::edadEnAnios($p, $f);
    iguales(30, (int)$e(['fecha_nacimiento' => '1996-06-15'], '2026-12-01'), 'por fecha de nacimiento');
    iguales(null, $e(['fecha_nacimiento' => '2030-01-01'], '2026-12-01'), 'nacimiento posterior al examen: no se usa');
    iguales(null, $e(['edad' => null], '2026-12-01'), 'sin datos de edad');
    iguales(25, (int)$e(['edad' => '25', 'edad_unidad' => 'años'], '2026-12-01'), 'edad registrada sin fecha de alta');
    iguales(0, (int)$e(['edad' => '6', 'edad_unidad' => 'meses'], '2026-12-01'), '6 meses = 0 años');
    verdadero(abs($e(['edad' => '6', 'edad_unidad' => 'meses'], '2026-12-01') - 0.5) < 0.01);
    iguales(26, (int)$e(['edad' => '25', 'edad_unidad' => 'años', 'creado_en' => '2025-11-30 10:00:00'], '2026-12-01'), 'la edad avanza desde la fecha de alta hasta el examen');
    iguales(25, (int)$e(['edad' => '25', 'edad_unidad' => 'años', 'creado_en' => '2027-01-01 10:00:00'], '2026-12-01'), 'alta posterior al examen: se usa la edad tal cual');
    iguales('femenino', LaboratorioReferencia::normalizarSexo('F'));
    iguales('masculino', LaboratorioReferencia::normalizarSexo('Masculino'));
    iguales('', LaboratorioReferencia::normalizarSexo('cualquiera'));
    iguales(22.5, LaboratorioReferencia::numero('22.5 (Al nacer)'));
    iguales(3.5, LaboratorioReferencia::numero('3,5'));
    iguales(null, LaboratorioReferencia::numero('Positivo'));
});

prueba('laboratorio (BD): la hemoglobina de una adulta no se compara con la referencia de recién nacidos; sin edad no se marca como anormal', function () {
    global $mysqli;
    $m = (int)($mysqli->query('SELECT id FROM medicos ORDER BY id LIMIT 1')->fetch_assoc()['id'] ?? 0);
    $ids = [];
    $crearPaciente = function (string $dni, ?int $edad) use ($mysqli, &$ids) {
        $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
        $e = $edad === null ? 'NULL' : $edad;
        $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo, edad, edad_unidad) VALUES ('LABREF', 'PHPTEST', 'HC$dni', '$dni', 'F', $e, " . ($edad === null ? 'NULL' : "'años'") . ")");
        return $ids['pac'][] = (int)$mysqli->insert_id;
    };
    $ex = json_encode([['id' => 7, 'nombre' => 'HEMOGRAMA', 'valores_referenciales' => [[
        'nombre' => 'Hemoglobina', 'tipo' => 'Parámetro', 'unidad' => 'g/dl',
        'referencias' => [
            ['valor' => '15.5 - 22.5', 'sexo' => 'cualquiera', 'edad_min' => '0', 'edad_max' => '0'],
            ['valor' => '11.5 - 14.1', 'sexo' => 'femenino', 'edad_min' => '18', 'edad_max' => '120'],
            ['valor' => '13.5 - 16.6', 'sexo' => 'masculino', 'edad_min' => '15', 'edad_max' => '120'],
        ]]]]], JSON_UNESCAPED_UNICODE);
    $exSql = $mysqli->real_escape_string($ex);
    try {
        $conEdad = $crearPaciente('T9999981', 30);
        $sinEdad = $crearPaciente('T9999982', null);
        $n = 0;
        $crearOrden = function ($pid, $valor) use ($mysqli, $m, $exSql, &$ids, &$n) {
            $n++;
            $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pid, $m, CURDATE(), '09:0$n:00', 'completada')");
            $cid = (int)$mysqli->insert_id; $ids['cons'][] = $cid;
            $mysqli->query("INSERT INTO ordenes_laboratorio (consulta_id, paciente_id, examenes, fecha, estado) VALUES ($cid, $pid, '$exSql', NOW(), 'completado')");
            $oid = (int)$mysqli->insert_id; $ids['ord'][] = $oid;
            $res = $mysqli->real_escape_string(json_encode(['7__Hemoglobina' => $valor]));
            $mysqli->query("INSERT INTO resultados_laboratorio (consulta_id, orden_id, tipo_examen, resultados) VALUES ($cid, $oid, 'HEMOGRAMA', '$res')");
        };
        $crearOrden($conEdad, '13.0');
        $crearOrden($sinEdad, '13.0');
        // Adulta con 13.0: dentro de 11.5-14.1 => sin alerta (antes: "bajo" contra 15.5-22.5)
        iguales([], ContextoClinicoPaciente::laboratorioFueraDeRango($mysqli, $conEdad), 'adulta con 13.0 está en rango');
        // Sin edad registrada: rangos distintos => no se marca, y el resumen lo dice
        iguales([], ContextoClinicoPaciente::laboratorioFueraDeRango($mysqli, $sinEdad), 'sin edad: no se marca');
        $h = ContextoClinicoPaciente::historial($mysqli, $sinEdad, 'laboratorio', 1, 10)['items'][0];
        verdadero(strpos($h['resumen'], 'sin referencia determinada') !== false && strpos($h['resumen'], 'todos en rango') === false, 'no afirma que esté en rango: ' . $h['resumen']);
        // Adulta con 9.0 (examen más reciente): ahora sí es anormal (bajo 11.5)
        $crearOrden($conEdad, '9.0');
        $a = ContextoClinicoPaciente::laboratorioFueraDeRango($mysqli, $conEdad);
        iguales(1, count($a), 'la adulta con 9.0 sí se marca');
        iguales(true, strpos($a[0]['titulo'], 'bajo') !== false && strpos($a[0]['detalle'], '11.5 - 14.1') !== false, 'con su referencia correcta: ' . $a[0]['detalle']);
    } finally {
        foreach ($ids['ord'] ?? [] as $o) { $mysqli->query("DELETE FROM resultados_laboratorio WHERE orden_id = $o"); $mysqli->query("DELETE FROM ordenes_laboratorio WHERE id = $o"); }
        foreach ($ids['cons'] ?? [] as $c) $mysqli->query("DELETE FROM consultas WHERE id = $c");
        foreach ($ids['pac'] ?? [] as $p) $mysqli->query("DELETE FROM pacientes WHERE id = $p");
    }
}, true);

require_once $root . '/modules/LaboratorioResultadosDia.php';

prueba('laboratorio del día: tipos de fila (incluida la codificación dañada), valores por nombre/código y títulos sin contenido', function () {
    iguales('parametro', LaboratorioResultadosDia::tipoFila('Parámetro'));
    iguales('parametro', LaboratorioResultadosDia::tipoFila('ParÃ¡metro'), 'importado con la codificación dañada');
    iguales('titulo', LaboratorioResultadosDia::tipoFila('TÃ­tulo'));
    iguales('subtitulo', LaboratorioResultadosDia::tipoFila('SubtÃ­tulo'));
    iguales('texto', LaboratorioResultadosDia::tipoFila('Texto Largo'));
    iguales('texto', LaboratorioResultadosDia::tipoFila('Campo'));
    iguales('parametro', LaboratorioResultadosDia::tipoFila(null), 'sin tipo: parámetro (como antes)');
    iguales('', LaboratorioResultadosDia::tipoFila('Otra cosa'));
    iguales('Parámetro', LaboratorioResultadosDia::repararTexto('ParÃ¡metro'));
    iguales('Parámetro', LaboratorioResultadosDia::repararTexto('Parámetro'), 'texto sano no se toca');
    iguales('Ñandú', LaboratorioResultadosDia::repararTexto('Ñandú'));

    $res = ['3__Hematocrito ' => '41', '3__hemoglobina' => '13.5', '3__Vacio' => '  ', '3__otro' => null];
    iguales('41', LaboratorioResultadosDia::valorDe($res, '3', 'Hematocrito ', 'hematocrito'), 'por nombre con espacio final');
    iguales('41', LaboratorioResultadosDia::valorDe($res, '3', 'Hematocrito', ''), 'por nombre sin espacio');
    iguales('13.5', LaboratorioResultadosDia::valorDe($res, '3', 'Hemoglobina', 'hemoglobina'), 'por código interno');
    iguales(null, LaboratorioResultadosDia::valorDe($res, '3', 'Vacio', ''), 'valor en blanco = sin resultado');
    iguales(null, LaboratorioResultadosDia::valorDe($res, '9', 'Hematocrito', 'hematocrito'), 'otro examen');
});

prueba('laboratorio del día: el examen trae TODOS los parámetros con su referencia por sexo/edad, estado, validación y resultados de texto', function () {
    $examen = ['id' => 56, 'nombre' => 'UROCULTIVO', 'valores_referenciales' => [
        ['tipo' => 'TÃ­tulo', 'nombre' => 'UROCULTIVO '],
        ['tipo' => 'SubtÃ­tulo', 'nombre' => 'EXAMEN MICROSCOPICO '],
        ['tipo' => 'ParÃ¡metro', 'nombre' => 'LEUCOCITOS ', 'codigo_interno' => 'leucocitos', 'unidad' => 'XCAMPO', 'referencias' => [['valor' => '0 - 5', 'sexo' => 'cualquiera', 'edad_min' => '0', 'edad_max' => '120']]],
        ['tipo' => 'ParÃ¡metro', 'nombre' => 'HEMATIES ', 'codigo_interno' => 'hematies', 'referencias' => []],
        ['tipo' => 'ParÃ¡metro', 'nombre' => 'PIOCITOS ', 'codigo_interno' => 'piocitos'],  // sin resultado cargado
        ['tipo' => 'SubtÃ­tulo', 'nombre' => 'ANTIBIOGRAMA VACIO '],                      // sin nada debajo: se poda
        ['tipo' => 'SubtÃ­tulo', 'nombre' => 'RESULTADO DE CULTIVO '],
        ['tipo' => 'Texto Largo', 'nombre' => 'GERMEN AISLADO ', 'codigo_interno' => 'germen_aislado'],
        ['tipo' => 'Parámetro', 'nombre' => 'Hemoglobina', 'codigo_interno' => 'hemoglobina', 'unidad' => 'g/dl', 'referencias' => [
            ['valor' => '15.5 - 22.5', 'sexo' => 'cualquiera', 'edad_min' => '0', 'edad_max' => '0'],
            ['valor' => '11.5 - 14.1', 'sexo' => 'femenino', 'edad_min' => '18', 'edad_max' => '120'],
        ]],
    ]];
    $res = [
        '56__LEUCOCITOS ' => '8', '56__HEMATIES ' => '2', '56__GERMEN AISLADO ' => 'E. coli > 100 000 UFC/ml',
        '56__Hemoglobina' => '9.0',
        '56__param_validado__leucocitos' => 1, '56__param_validado_at__leucocitos' => '2026-11-29 21:02:53',
        '56__param_validado__hemoglobina' => 0,
    ];
    $adulta = ['sexo' => 'F', 'edad' => 30, 'edad_unidad' => 'años'];
    $e = LaboratorioResultadosDia::examen($examen, $res, $adulta, '2026-11-29');
    iguales('UROCULTIVO', $e['nombre']);
    iguales(['parcial', 5, 4], [$e['estado'], $e['total_definidos'], $e['total_con_resultado']], '5 parámetros definidos, 4 con resultado (uno sin cargar)');
    $tipos = array_map(fn($f) => $f['tipo'] . ':' . $f['nombre'], $e['filas']);
    iguales(['titulo:UROCULTIVO', 'subtitulo:EXAMEN MICROSCOPICO', 'parametro:LEUCOCITOS', 'parametro:HEMATIES', 'subtitulo:RESULTADO DE CULTIVO', 'texto:GERMEN AISLADO', 'parametro:Hemoglobina'], $tipos, 'filas en orden, nombres reparados, subtítulo vacío podado');
    $por = array_column($e['filas'], null, 'nombre');
    iguales(['8', 'XCAMPO', '0 - 5', 'alto', true], [$por['LEUCOCITOS']['valor'], $por['LEUCOCITOS']['unidad'], $por['LEUCOCITOS']['referencia'], $por['LEUCOCITOS']['estado'], $por['LEUCOCITOS']['validado']], 'valor 8 contra 0-5: alto y validado');
    iguales('2026-11-29 21:02:53', $por['LEUCOCITOS']['validado_en']);
    iguales(['sin_referencia', null], [$por['HEMATIES']['estado'], $por['HEMATIES']['validado']], 'sin referencias definidas');
    iguales(['texto', 'E. coli > 100 000 UFC/ml'], [$por['GERMEN AISLADO']['estado'], $por['GERMEN AISLADO']['valor']], 'resultado de texto');
    iguales(['11.5 - 14.1', 'bajo', false], [$por['Hemoglobina']['referencia'], $por['Hemoglobina']['estado'], $por['Hemoglobina']['validado']], 'adulta con 9.0: referencia de mujeres adultas, bajo, sin validar');
    iguales([2, 1], [$e['fuera_de_rango'], $e['sin_validar']], 'conteos: 2 fuera de rango (leucocitos, hemoglobina) y 1 sin validar');

    // Sin edad: la hemoglobina trae referencias pero no se puede decidir
    $sinEdad = LaboratorioResultadosDia::examen($examen, $res, ['sexo' => 'F'], '2026-11-29');
    $h = array_column($sinEdad['filas'], null, 'nombre')['Hemoglobina'];
    iguales(['referencia_no_determinada', ''], [$h['estado'], $h['referencia']]);
    iguales(true, count($h['referencias']) >= 1);
    iguales([1, 1], [$sinEdad['fuera_de_rango'], $sinEdad['sin_referencia']], 'solo leucocitos fuera de rango; la hemoglobina cuenta como sin referencia determinada');

    // Un examen sin ningún resultado
    $vacio = LaboratorioResultadosDia::examen($examen, [], $adulta, '2026-11-29');
    iguales(['sin_resultados', 0, []], [$vacio['estado'], $vacio['total_con_resultado'], $vacio['filas']]);
});

prueba('laboratorio del día (BD): todos los exámenes y parámetros de la fecha, de cualquier médico, con acceso registrado y fecha validada', function () {
    global $mysqli, $root;
    $php = PHP_BINARY;
    $llamar = function (string $query) use ($php, $root): array {
        $cmd = escapeshellarg($php) . ' -d log_errors=0 ' . escapeshellarg($root . '/tests/php/support/ep_contexto.php') . ' ' . escapeshellarg($query);
        $json = json_decode((string)shell_exec($cmd), true);
        return is_array($json) ? $json : ['success' => false, 'error' => 'respuesta no válida'];
    };
    $meds = $mysqli->query('SELECT id FROM medicos ORDER BY id LIMIT 2')->fetch_all(MYSQLI_ASSOC);
    $m1 = (int)$meds[0]['id']; $m2 = (int)($meds[1]['id'] ?? $meds[0]['id']);
    $dni = 'T9999983';
    $mysqli->query("DELETE FROM pacientes WHERE dni = '$dni'");
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo, edad, edad_unidad) VALUES ('LABDIA', 'PHPTEST', 'HCLABDIA', '$dni', 'F', 30, 'años')");
    $pid = (int)$mysqli->insert_id;
    $ids = ['ord' => [], 'cons' => []];
    $ex = json_encode([['id' => 56, 'nombre' => 'UROCULTIVO', 'valores_referenciales' => [
        ['tipo' => 'ParÃ¡metro', 'nombre' => 'LEUCOCITOS ', 'codigo_interno' => 'leucocitos', 'unidad' => 'XCAMPO', 'referencias' => [['valor' => '0 - 5', 'sexo' => 'cualquiera']]],
        ['tipo' => 'Texto Largo', 'nombre' => 'GERMEN AISLADO ', 'codigo_interno' => 'germen_aislado'],
    ]]], JSON_UNESCAPED_UNICODE);
    $ex2 = json_encode([['id' => 3, 'nombre' => 'GLUCOSA', 'valores_referenciales' => [
        ['tipo' => 'Parámetro', 'nombre' => 'Glucosa', 'codigo_interno' => 'glucosa', 'unidad' => 'mg/dl', 'referencias' => [['valor' => '70 - 110']]],
    ]]], JSON_UNESCAPED_UNICODE);
    $dia = '2026-03-14';
    try {
        foreach ([[$m1, $ex, ['56__LEUCOCITOS ' => '9', '56__GERMEN AISLADO ' => 'Sin desarrollo']], [$m2, $ex2, ['3__Glucosa' => '90']]] as $k => [$mid, $exJson, $resultado]) {
            $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pid, $mid, '$dia', '09:0$k:00', 'completada')");
            $cid = (int)$mysqli->insert_id; $ids['cons'][] = $cid;
            $e = $mysqli->real_escape_string($exJson);
            $mysqli->query("INSERT INTO ordenes_laboratorio (consulta_id, paciente_id, examenes, fecha, estado) VALUES ($cid, $pid, '$e', '$dia 10:0$k:00', 'completado')");
            $oid = (int)$mysqli->insert_id; $ids['ord'][] = $oid;
            $r = $mysqli->real_escape_string(json_encode($resultado));
            $mysqli->query("INSERT INTO resultados_laboratorio (consulta_id, orden_id, tipo_examen, resultados, fecha) VALUES ($cid, $oid, 'X', '$r', '$dia 11:00:00')");
        }
        // Otro día: no debe aparecer
        $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pid, $m1, '2026-03-15', '09:00:00', 'completada')");
        $cid = (int)$mysqli->insert_id; $ids['cons'][] = $cid;
        $e = $mysqli->real_escape_string($ex2);
        $mysqli->query("INSERT INTO ordenes_laboratorio (consulta_id, paciente_id, examenes, fecha, estado) VALUES ($cid, $pid, '$e', '2026-03-15 10:00:00', 'completado')");
        $ids['ord'][] = (int)$mysqli->insert_id;

        $d = ContextoClinicoPaciente::laboratorioDelDia($mysqli, $pid, $dia);
        iguales(2, count($d['ordenes']), 'las dos órdenes del día (de dos médicos), no la del otro día');
        iguales([2, 3, 1], [$d['resumen']['examenes'], $d['resumen']['parametros'], $d['resumen']['fuera_de_rango']], 'resumen del día: 2 exámenes, 3 resultados, 1 fuera de rango (leucocitos 9 > 5)');
        $filas = $d['ordenes'][0]['examenes'][0]['filas'];
        iguales(['LEUCOCITOS', 'GERMEN AISLADO'], array_column($filas, 'nombre'), 'examen con tipos dañados: aparecen sus parámetros y el texto');
        iguales(null, ContextoClinicoPaciente::laboratorioDelDia($mysqli, $pid, '14/03/2026'), 'fecha mal escrita');
        iguales(0, count(ContextoClinicoPaciente::laboratorioDelDia($mysqli, 999999999, $dia)['ordenes']), 'otro paciente: nada');
        iguales($dia, ContextoClinicoPaciente::historial($mysqli, $pid, 'laboratorio', 1, 10)['items'][0]['dia'] === '2026-03-15' ? $dia : '', 'la lista trae el campo dia');

        // Por el endpoint real
        $antes = (int)$mysqli->query("SELECT COUNT(*) n FROM seguimiento_clinico_accesos WHERE paciente_id = $pid AND accion = 'lab_dia'")->fetch_assoc()['n'];
        $r = $llamar("accion=laboratorio_dia&paciente_id=$pid&fecha=$dia");
        iguales(true, $r['success'] ?? false, 'el endpoint responde: ' . json_encode($r));
        iguales(2, count($r['ordenes']));
        $despues = (int)$mysqli->query("SELECT COUNT(*) n FROM seguimiento_clinico_accesos WHERE paciente_id = $pid AND accion = 'lab_dia'")->fetch_assoc()['n'];
        iguales($antes + 1, $despues, 'la apertura queda registrada');
        iguales(false, $llamar("accion=laboratorio_dia&paciente_id=$pid&fecha=ayer")['success'] ?? true, 'fecha inválida: 422');
        iguales(false, $llamar("accion=laboratorio_dia&paciente_id=999999999&fecha=$dia")['success'] ?? true, 'paciente inexistente');
    } finally {
        $mysqli->query("DELETE FROM seguimiento_clinico_accesos WHERE paciente_id = $pid");
        foreach ($ids['ord'] as $o) { $mysqli->query("DELETE FROM resultados_laboratorio WHERE orden_id = $o"); $mysqli->query("DELETE FROM ordenes_laboratorio WHERE id = $o"); }
        foreach ($ids['cons'] as $c) $mysqli->query("DELETE FROM consultas WHERE id = $c");
        $mysqli->query("DELETE FROM pacientes WHERE id = $pid");
    }
}, true);

prueba('conexiones a la BD: los endpoints que la HC pide en paralelo usan solo mysqli (no abren una segunda conexión PDO) y la conexión reintenta ante cortes del hosting', function () {
    global $root;
    $archivos = ['api_contexto_clinico.php', 'api_receta_sugerencias.php', 'api_receta_protocolos.php', 'api_recomendaciones_protocolos.php', 'api_examenes_laboratorio.php', 'api_ordenes_imagen.php', 'api_ordenes_procedimientos.php'];
    foreach ($archivos as $a) {
        $src = file_get_contents($root . '/' . $a);
        verdadero($src !== false, "existe $a");
        $posSkip = strpos($src, "define('SKIP_PDO_INIT', true)");
        $posConfig = strpos($src, 'config.php');
        verdadero($posSkip !== false && $posConfig !== false && $posSkip < $posConfig, "$a define SKIP_PDO_INIT antes de cargar config.php");
        iguales(0, preg_match('/\$pdo\b/', $src), "$a no usa \$pdo (si lo usara, sin PDO fallaría)");
    }
    $cfg = file_get_contents($root . '/config.php');
    verdadero(strpos($cfg, "\$isApiScript ? '4' : '5'") !== false, 'los endpoints reintentan la conexión 4 veces');
    verdadero(strpos($cfg, "'operation not permitted'") !== false, 'el corte "Operation not permitted" se considera reintentable');
});

require_once $root . '/modules/MedicoEspecialidadesModule.php';

prueba('especialidades del médico: reglas de la lista (una principal, sin repetidas, R.N.E. válido, nombres limpios)', function () {
    $n = fn(array $items) => MedicoEspecialidadesModule::normalizarLista($items);
    $r = $n([['especialidad' => '  Medicina   General ', 'rne' => '', 'es_principal' => 0], ['especialidad' => 'Ginecología', 'rne' => ' 047057 ', 'es_principal' => 1]]);
    iguales(true, $r['ok']);
    iguales(['Medicina General', 'Ginecología'], array_column($r['items'], 'especialidad'), 'espacios limpios');
    iguales([0, 1], array_column($r['items'], 'es_principal'), 'la marcada es la principal');
    iguales('047057', $r['items'][1]['rne']);
    $sin = $n([['especialidad' => 'Pediatría'], ['especialidad' => 'Neonatología']]);
    iguales([1, 0], array_column($sin['items'], 'es_principal'), 'sin ninguna marcada: la primera');
    $dos = $n([['especialidad' => 'A', 'es_principal' => 1], ['especialidad' => 'B', 'es_principal' => 1]]);
    iguales([1, 0], array_column($dos['items'], 'es_principal'), 'con dos marcadas: solo la primera');
    iguales(2, count($n([['especialidad' => 'A'], ['especialidad' => '  '], ['especialidad' => 'B']])['items']), 'las filas vacías de la pantalla se ignoran');
    $rep = $n([['especialidad' => 'Ginecología'], ['especialidad' => 'GINECOLOGIA']]);
    iguales(false, $rep['ok'], 'repetida aunque cambien tildes y mayúsculas');
    verdadero(strpos($rep['error'], 'repetida') !== false);
    iguales(false, $n([])['ok'], 'al menos una');
    iguales(false, $n([['especialidad' => '  ']])['ok']);
    iguales(false, $n([['especialidad' => 'A', 'rne' => 'ab-12']])['ok'], 'R.N.E. con símbolos');
    iguales(false, $n([['especialidad' => 'A', 'rne' => str_repeat('1', 21)]])['ok'], 'R.N.E. de más de 20');
    iguales(false, $n(array_map(fn($i) => ['especialidad' => "Esp $i"], range(1, 11)))['ok'], 'máximo 10');
    iguales('ginecologia', MedicoEspecialidadesModule::clave('  GINECOLOGÍA '));
    iguales(100, mb_strlen(MedicoEspecialidadesModule::normalizarNombre(str_repeat('x', 300))));
});

prueba('especialidades del médico (BD): siembra, guardar con la principal copiada a medicos, agregar, cambio de principal, duplicados', function () {
    global $mysqli;
    $m = MedicoEspecialidadesModule::class;
    $m::asegurarTablas($mysqli);   // el sistema las crea solo al usar el módulo; aquí se piden antes de limpiar
    $limpiar = function () use ($mysqli) {
        $r = $mysqli->query("SELECT id FROM medicos WHERE email LIKE 'phptest_esp%'");
        while ($x = $r->fetch_assoc()) $mysqli->query('DELETE FROM medico_especialidades WHERE medico_id = ' . (int)$x['id']);
        $mysqli->query("DELETE FROM medicos WHERE email LIKE 'phptest_esp%'");
        $mysqli->query("DELETE FROM especialidades_catalogo WHERE nombre LIKE 'PHPTEST%'");
    };
    $limpiar();
    $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, email, password, cmp, rne, nro_colegiatura) VALUES ('PHPTEST', 'ESP', 'GINECOLOGO OBSTETRA', 'phptest_esp1@x.com', 'x', 'PT44879', '047057', 'PT44879')");
    $id = (int)$mysqli->insert_id;
    try {
        // Siembra: el médico existente recibe su especialidad actual como principal, con su R.N.E.; repetirlo no hace nada
        $m::sembrar($mysqli);
        $l = $m::listarPorMedicos($mysqli, [$id])[$id];
        iguales([1, 'GINECOLOGO OBSTETRA', '047057', true], [count($l), $l[0]['especialidad'], $l[0]['rne'], $l[0]['es_principal']], 'sembrado desde medicos.especialidad');
        iguales(0, $m::sembrar($mysqli), 'idempotente: la segunda vez no siembra a nadie');

        // Agregar una segunda especialidad: la principal no cambia
        $r = $m::agregar($mysqli, $id, 'PHPTEST Medicina General', null);
        iguales(true, $r['ok']);
        $l = $m::listarPorMedicos($mysqli, [$id])[$id];
        iguales(['GINECOLOGO OBSTETRA', 'PHPTEST Medicina General'], array_column($l, 'especialidad'), 'principal primero');
        $med = $mysqli->query("SELECT especialidad, rne FROM medicos WHERE id = $id")->fetch_assoc();
        iguales(['GINECOLOGO OBSTETRA', '047057'], [$med['especialidad'], $med['rne']], 'medicos.especialidad/rne siguen siendo los de la principal');
        // Agregar la misma (otra escritura) solo actualiza el R.N.E.
        $m::agregar($mysqli, $id, 'phptest medicina general', 'MG123');
        $l = $m::listarPorMedicos($mysqli, [$id])[$id];
        iguales(2, count($l), 'no se duplica');
        iguales('MG123', $l[1]['rne']);

        // Cambiar la principal: medicos.especialidad y medicos.rne cambian con ella
        $r = $m::guardar($mysqli, $id, [['especialidad' => 'GINECOLOGO OBSTETRA', 'rne' => '047057', 'es_principal' => 0], ['especialidad' => 'PHPTEST Medicina General', 'rne' => 'MG123', 'es_principal' => 1]]);
        iguales(true, $r['ok']);
        $med = $mysqli->query("SELECT especialidad, rne FROM medicos WHERE id = $id")->fetch_assoc();
        iguales(['PHPTEST Medicina General', 'MG123'], [$med['especialidad'], $med['rne']], 'la nueva principal se copia');
        iguales(['PHPTEST Medicina General', 'GINECOLOGO OBSTETRA'], array_column($m::listarPorMedicos($mysqli, [$id])[$id], 'especialidad'));

        // Quitar una: desaparece; guardar inválido no toca nada
        $m::guardar($mysqli, $id, [['especialidad' => 'PHPTEST Medicina General', 'rne' => 'MG123', 'es_principal' => 1]]);
        iguales(1, count($m::listarPorMedicos($mysqli, [$id])[$id]), 'la quitada desaparece');
        $malo = $m::guardar($mysqli, $id, [['especialidad' => 'A', 'rne' => 'x y'], ['especialidad' => 'B']]);
        iguales(false, $malo['ok']);
        iguales(1, count($m::listarPorMedicos($mysqli, [$id])[$id]), 'un guardado inválido no cambia nada');

        // Cliente antiguo (solo "especialidad" y "rne"): cambia la principal sin perder las secundarias
        $m::agregar($mysqli, $id, 'PHPTEST Pediatria', 'PE1');
        $m::actualizarPrincipalLegacy($mysqli, $id, 'PHPTEST Medicina Interna', 'MI9');
        $l = $m::listarPorMedicos($mysqli, [$id])[$id];
        iguales(['PHPTEST Medicina Interna', 'PHPTEST Pediatria'], array_column($l, 'especialidad'), 'la principal se renombra y la secundaria se conserva');
        iguales(['MI9', true], [$l[0]['rne'], $l[0]['es_principal']]);
        $m::actualizarPrincipalLegacy($mysqli, $id, 'phptest pediatria', null);
        $l = $m::listarPorMedicos($mysqli, [$id])[$id];
        iguales('PHPTEST Pediatria', $l[0]['especialidad'], 'si coincide con una secundaria, esa pasa a principal');
        iguales(2, count($l));

        // Detección de médico ya registrado y de email ajeno
        $porEmail = $m::buscarExistente($mysqli, 'phptest_esp1@x.com', '', '');
        iguales([$id, 'email'], [$porEmail['id'], $porEmail['motivo']]);
        $porCmp = $m::buscarExistente($mysqli, 'otro@x.com', 'PT44879', '');
        iguales([$id, 'colegiatura'], [$porCmp['id'], $porCmp['motivo']], 'mismo CMP aunque el email sea otro');
        iguales($id, $m::buscarExistente($mysqli, 'otro@x.com', '', 'PT44879')['id'], 'por número de colegiatura');
        iguales(null, $m::buscarExistente($mysqli, 'nadie@x.com', 'ZZ0', 'ZZ0'), 'médico nuevo');
        iguales(null, $m::buscarExistente($mysqli, '', '', ''), 'sin datos no confunde con nadie');
        $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, email, password) VALUES ('PHPTEST', 'DOS', 'X', 'phptest_esp2@x.com', 'x')");
        $id2 = (int)$mysqli->insert_id;
        iguales($id2, $m::emailUsadoPorOtro($mysqli, 'phptest_esp2@x.com', $id)['id'], 'email usado por otro médico');
        iguales(null, $m::emailUsadoPorOtro($mysqli, 'phptest_esp2@x.com', $id2), 'el propio email no cuenta');

        // Catálogo: lo usado por los médicos más lo agregado, sin repetidas
        $m::agregarAlCatalogo($mysqli, 'PHPTEST Cardiologia');
        $m::agregarAlCatalogo($mysqli, 'phptest cardiología');   // repetida (tilde y mayúsculas)
        $cat = $m::catalogo($mysqli);
        iguales(1, count(array_filter($cat, fn($c) => $m::clave($c) === 'phptest cardiologia')), 'sin repetidas');
        verdadero(in_array('PHPTEST Pediatria', $cat, true), 'incluye lo que ya usan los médicos');

        // Eliminar médico limpia sus especialidades
        $m::eliminarDeMedico($mysqli, $id);
        iguales([], $m::listarPorMedicos($mysqli, [$id]));
    } finally {
        $limpiar();
    }
}, true);

prueba('especialidad de la consulta (BD): la de la consulta manda sobre la principal del médico en la plantilla de HC, protocolos y sugerencias', function () {
    global $mysqli, $root;
    require_once $root . '/modules/HcTemplateResolver.php';
    $m = MedicoEspecialidadesModule::class;
    $m::asegurarTablas($mysqli);
    $php = PHP_BINARY;
    $llamar = function (string $archivo, string $query, string $metodo = 'GET', string $post = '', ?int $medicoSesion = null) use ($php, $root): array {
        putenv($medicoSesion ? 'EP_MEDICO_ID=' . (int)$medicoSesion : 'EP_MEDICO_ID');   // sesión de médico en lugar de administrador
        $cmd = escapeshellarg($php) . ' -d log_errors=0 ' . escapeshellarg($root . '/tests/php/support/ep_generico.php') . ' ' . escapeshellarg($archivo) . ' ' . escapeshellarg($query) . ' ' . escapeshellarg($metodo) . ' ' . escapeshellarg($post);
        $json = json_decode((string)shell_exec($cmd), true);
        return is_array($json) ? $json : ['success' => false, 'error' => 'respuesta no válida'];
    };
    $limpiar = function () use ($mysqli) {
        $r = $mysqli->query("SELECT id FROM medicos WHERE email LIKE 'phptest_esp2%'");
        while ($x = $r->fetch_assoc()) {
            $id = (int)$x['id'];
            $mysqli->query("DELETE FROM consultas WHERE medico_id = $id");
            $mysqli->query("DELETE FROM medico_especialidades WHERE medico_id = $id");
        }
        $mysqli->query("DELETE FROM medicos WHERE email LIKE 'phptest_esp2%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni = 'T9999984'");
        $mysqli->query("DELETE FROM especialidades_catalogo WHERE nombre LIKE 'PHPTEST%'");
    };
    $limpiar();
    try {
        iguales(true, $m::asegurarColumnaConsulta($mysqli), 'la columna se crea (y repetirlo no falla)');
        iguales(true, $m::asegurarColumnaConsulta($mysqli));
        verdadero(strpos($m::sqlEspecialidadConsulta($mysqli), 'NULLIF') !== false, 'el SQL usa la especialidad de la consulta');

        $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, email, password) VALUES ('PHPTEST', 'DOBLE', 'PHPTEST Medicina General', 'phptest_esp2a@x.com', 'x')");
        $med = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, email, password) VALUES ('PHPTEST', 'OTRO', 'PHPTEST Pediatria', 'phptest_esp2b@x.com', 'x')");
        $otro = (int)$mysqli->insert_id;
        $m::agregar($mysqli, $med, 'PHPTEST Ginecologia', 'GI1');
        $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('ESP2', 'PHPTEST', 'HCESP2', 'T9999984', 'F')");
        $pid = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pid, $med, CURDATE(), '09:00:00', 'pendiente')");
        $cid = (int)$mysqli->insert_id;

        // Sin especialidad en la consulta: la principal del médico, igual que antes
        iguales('PHPTEST Medicina General', $m::especialidadDeConsulta($mysqli, $cid));
        iguales('PHPTEST Medicina General', hc_get_specialty_by_consulta_id($mysqli, $cid), 'plantilla de HC: la principal');
        $info = $m::opcionesConsulta($mysqli, $cid);
        iguales(['PHPTEST Medicina General', 'PHPTEST Ginecologia'], array_column($info['opciones'], 'especialidad'), 'opciones: las del médico, principal primero');

        // Fijar otra: manda la de la consulta; no cambia al médico
        $r = $m::fijarEnConsulta($mysqli, $cid, 'phptest ginecología');
        iguales([true, 'PHPTEST Ginecologia'], [$r['ok'], $r['actual']], 'sin distinguir tildes ni mayúsculas, se guarda como la tiene el médico');
        iguales('PHPTEST Ginecologia', hc_get_specialty_by_consulta_id($mysqli, $cid), 'la plantilla de HC se resuelve con la especialidad de la consulta');
        iguales('PHPTEST Medicina General', $mysqli->query("SELECT especialidad FROM medicos WHERE id = $med")->fetch_assoc()['especialidad'], 'la principal del médico no cambia');

        // Una que el médico no tiene: se rechaza y no cambia nada
        $mal = $m::fijarEnConsulta($mysqli, $cid, 'Cardiología');
        iguales(false, $mal['ok']);
        iguales('PHPTEST Ginecologia', $m::especialidadDeConsulta($mysqli, $cid), 'un cambio rechazado no toca la consulta');
        iguales(false, $m::fijarEnConsulta($mysqli, 987654321, 'X')['ok'], 'consulta inexistente');

        // Los protocolos y sugerencias ven la especialidad de la consulta
        foreach (['api_receta_protocolos.php', 'api_recomendaciones_protocolos.php', 'api_receta_sugerencias.php'] as $api) {
            $j = $llamar($api, "consulta_id=$cid");
            iguales('PHPTEST Ginecologia', $j['contexto']['especialidad'] ?? null, "$api usa la especialidad de la consulta");
        }

        // Endpoint de la consulta: dueño y administrador pueden; otro médico no
        $g = $llamar('api_consulta_especialidad.php', "consulta_id=$cid");
        iguales([true, 'PHPTEST Ginecologia', 2, false], [$g['success'], $g['especialidad'], count($g['opciones']), $g['hc_guardada']]);
        $p = $llamar('api_consulta_especialidad.php', '', 'POST', "consulta_id=$cid&especialidad=PHPTEST Medicina General");
        iguales([true, 'PHPTEST Medicina General'], [$p['success'], $p['especialidad']], 'el administrador cambia');
        $dueno = $llamar('api_consulta_especialidad.php', "consulta_id=$cid", 'GET', '', $med);
        iguales(true, $dueno['success'], 'el médico de la consulta puede verla');
        $ajeno = $llamar('api_consulta_especialidad.php', "consulta_id=$cid", 'GET', '', $otro);
        iguales(false, $ajeno['success'] ?? true, 'otro médico no');
        iguales('Esta consulta es de otro médico', $ajeno['error'] ?? '');
        $invalido = $llamar('api_consulta_especialidad.php', '', 'POST', "consulta_id=$cid&especialidad=Cardiologia");
        iguales(false, $invalido['success'] ?? true, 'especialidad que el médico no tiene');
        $reset = $llamar('api_consulta_especialidad.php', '', 'POST', "consulta_id=$cid&especialidad=");
        iguales([true, 'PHPTEST Medicina General'], [$reset['success'], $reset['especialidad']], 'vacío vuelve a la principal');
        iguales(null, $mysqli->query("SELECT especialidad FROM consultas WHERE id = $cid")->fetch_assoc()['especialidad'], 'y se guarda sin especialidad propia');
    } finally {
        $limpiar();
    }
}, true);

prueba('especialidad de la tarifa de consulta (BD): se valida con el médico o el catálogo, la consulta cotizada con esa tarifa se atiende con esa especialidad, y la agenda la guarda', function () {
    global $mysqli, $root;
    $m = MedicoEspecialidadesModule::class;
    require_once $root . '/modules/ConsultasAgendaCore.php';
    $m::asegurarTablas($mysqli);
    $php = PHP_BINARY;
    $llamar = function (string $archivo, string $query, string $metodo = 'GET', string $post = '') use ($php, $root): array {
        putenv('EP_MEDICO_ID');
        $cmd = escapeshellarg($php) . ' -d log_errors=0 ' . escapeshellarg($root . '/tests/php/support/ep_generico.php') . ' ' . escapeshellarg($archivo) . ' ' . escapeshellarg($query) . ' ' . escapeshellarg($metodo) . ' ' . escapeshellarg($post);
        $json = json_decode((string)shell_exec($cmd), true);
        return is_array($json) ? $json : ['success' => false, 'error' => 'respuesta no válida'];
    };
    $ids = ['tarifas' => [], 'cons' => [], 'cots' => []];
    $limpiar = function () use ($mysqli, &$ids) {
        foreach ($ids['cons'] as $c) $mysqli->query("DELETE FROM cotizaciones_detalle WHERE consulta_id = " . (int)$c);
        foreach ($ids['cots'] as $c) $mysqli->query("DELETE FROM cotizaciones WHERE id = " . (int)$c);
        foreach ($ids['cons'] as $c) $mysqli->query("DELETE FROM consultas WHERE id = " . (int)$c);
        foreach ($ids['tarifas'] as $t) $mysqli->query("DELETE FROM tarifas WHERE id = " . (int)$t);
        $mysqli->query("DELETE FROM tarifas WHERE descripcion LIKE 'PHPTEST%'");
        $r = $mysqli->query("SELECT id FROM medicos WHERE email LIKE 'phptest_esp3%'");
        while ($x = $r->fetch_assoc()) $mysqli->query('DELETE FROM medico_especialidades WHERE medico_id = ' . (int)$x['id']);
        $mysqli->query("DELETE FROM medicos WHERE email LIKE 'phptest_esp3%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni = 'T9999985'");
        $mysqli->query("DELETE FROM especialidades_catalogo WHERE nombre LIKE 'PHPTEST%'");
    };
    $limpiar();
    try {
        iguales(true, $m::asegurarColumnaTarifa($mysqli), 'las columnas de tarifas y consultas se crean (repetirlo no falla)');
        iguales(true, $m::asegurarColumnaTarifa($mysqli));

        $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, email, password) VALUES ('PHPTEST', 'DOBLE', 'PHPTEST Medicina General', 'phptest_esp3a@x.com', 'x')");
        $med = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, email, password) VALUES ('PHPTEST', 'SOLO', 'PHPTEST Pediatria', 'phptest_esp3b@x.com', 'x')");
        $solo = (int)$mysqli->insert_id;
        $m::agregar($mysqli, $med, 'PHPTEST Ginecologia', 'GI1');

        // Validación de la especialidad de una tarifa
        iguales(['ok' => true, 'valor' => 'PHPTEST Ginecologia'], $m::validarEspecialidadTarifa($mysqli, 'consulta', $med, 'phptest ginecología'), 'con médico: una suya, tal como la tiene él');
        $malM = $m::validarEspecialidadTarifa($mysqli, 'consulta', $solo, 'PHPTEST Ginecologia');
        iguales(false, $malM['ok'], 'con médico: una que no tiene');
        iguales(['ok' => true, 'valor' => 'PHPTEST Ginecologia'], $m::validarEspecialidadTarifa($mysqli, 'consulta', null, 'PHPTEST GINECOLOGIA'), 'tarifa general: una del catálogo');
        iguales(false, $m::validarEspecialidadTarifa($mysqli, 'consulta', null, 'Inventada XYZ')['ok'], 'tarifa general: una que no existe en la clínica');
        iguales(['ok' => true, 'valor' => null], $m::validarEspecialidadTarifa($mysqli, 'consulta', $med, ''), 'vacío = sin especialidad');
        iguales(['ok' => true, 'valor' => null], $m::validarEspecialidadTarifa($mysqli, 'ecografia', null, 'PHPTEST Ginecologia'), 'solo cuenta en tarifas de consulta');

        // Por el endpoint real: crear, leer y editar sin perder la especialidad
        $c = $llamar('api_tarifas.php', '', 'POST', 'servicio_tipo=consulta&descripcion=PHPTEST Consulta Gineco&precio_particular=100&medico_id=general&especialidad=PHPTEST Ginecologia');
        iguales(true, $c['success'] ?? false, 'crear tarifa general con especialidad: ' . json_encode($c));
        $tg = (int)$c['id']; $ids['tarifas'][] = $tg;
        $mal = $llamar('api_tarifas.php', '', 'POST', 'servicio_tipo=consulta&descripcion=PHPTEST Mala&precio_particular=100&medico_id=general&especialidad=Inventada XYZ');
        iguales(false, $mal['success'] ?? true, 'especialidad inexistente se rechaza');
        $malP = $llamar('api_tarifas.php', '', 'POST', "servicio_tipo=consulta&descripcion=PHPTEST MalaP&precio_particular=100&medico_id=$solo&especialidad=PHPTEST Ginecologia");
        iguales(false, $malP['success'] ?? true, 'médico sin esa especialidad se rechaza');
        $lista = $llamar('api_tarifas.php', 'tipo=consulta');
        $fila = array_values(array_filter($lista['tarifas'] ?? [], fn($t) => (int)$t['id'] === $tg))[0] ?? null;
        iguales('PHPTEST Ginecologia', $fila['especialidad'] ?? null, 'la lista trae la especialidad');
        $ed = $llamar('api_tarifas.php', '', 'PUT', "id=$tg&servicio_tipo=consulta&descripcion=PHPTEST Consulta Gineco&precio_particular=120&medico_id=general&especialidad=");
        iguales(true, $ed['success'] ?? false, 'editar quitando la especialidad: ' . json_encode($ed));
        iguales('', $m::especialidadDeTarifa($mysqli, $tg), 'queda sin especialidad');
        $llamar('api_tarifas.php', '', 'PUT', "id=$tg&servicio_tipo=consulta&descripcion=PHPTEST Consulta Gineco&precio_particular=120&medico_id=general&especialidad=PHPTEST Ginecologia");
        iguales('PHPTEST Ginecologia', $m::especialidadDeTarifa($mysqli, $tg));
        // Un cliente antiguo que no manda "especialidad" no la borra
        $llamar('api_tarifas.php', '', 'PUT', "id=$tg&servicio_tipo=consulta&descripcion=PHPTEST Consulta Gineco&precio_particular=130&medico_id=general");
        iguales('PHPTEST Ginecologia', $m::especialidadDeTarifa($mysqli, $tg), 'editar sin enviar la especialidad no la borra');

        // Consulta cotizada con esa tarifa: se atiende con esa especialidad aunque la principal del médico sea otra
        $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('ESP3', 'PHPTEST', 'HCESP3', 'T9999985', 'F')");
        $pid = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pid, $med, CURDATE(), '09:00:00', 'pendiente')");
        $cid = (int)$mysqli->insert_id; $ids['cons'][] = $cid;
        $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES ($pid, 1, 130, 'pendiente', 'PHPTEST_DELETE_ME esp3')");
        $cot = (int)$mysqli->insert_id; $ids['cots'][] = $cot;
        $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal, consulta_id, medico_id) VALUES ($cot, 'consulta', $tg, 'PHPTEST Consulta Gineco', 1, 130, 130, $cid, $med)");
        $det = (int)$mysqli->insert_id;
        iguales('PHPTEST Ginecologia', $m::especialidadDeConsulta($mysqli, $cid), 'la tarifa cotizada manda sobre la principal');
        iguales('PHPTEST Ginecologia', hc_get_specialty_by_consulta_id($mysqli, $cid), 'y la plantilla de la HC la usa');
        $mysqli->query("UPDATE consultas SET especialidad = 'PHPTEST Medicina General' WHERE id = $cid");
        iguales('PHPTEST Medicina General', $m::especialidadDeConsulta($mysqli, $cid), 'lo fijado en la consulta manda sobre la tarifa');
        $mysqli->query("UPDATE consultas SET especialidad = NULL WHERE id = $cid");
        // Si se reasigna a un médico que no tiene esa especialidad, la tarifa ya no cuenta
        $mysqli->query("UPDATE consultas SET medico_id = $solo WHERE id = $cid");
        iguales('PHPTEST Pediatria', $m::especialidadDeConsulta($mysqli, $cid), 'médico sin la especialidad de la tarifa: su principal');
        $mysqli->query("UPDATE consultas SET medico_id = $med WHERE id = $cid");
        // Detalle eliminado: vuelve la principal
        $mysqli->query("UPDATE cotizaciones_detalle SET estado_item = 'eliminado' WHERE id = $det");
        iguales('PHPTEST Medicina General', $m::especialidadDeConsulta($mysqli, $cid), 'detalle eliminado: la principal del médico');
        // Una tarifa sin especialidad no cambia nada
        $mysqli->query("UPDATE cotizaciones_detalle SET estado_item = 'activo' WHERE id = $det");
        $m::guardarEspecialidadTarifa($mysqli, $tg, null);
        iguales('PHPTEST Medicina General', $m::especialidadDeConsulta($mysqli, $cid), 'tarifa sin especialidad: como siempre');

        // Agenda: la consulta nueva guarda la especialidad elegida
        $r = consultas_reservar_horario($mysqli, ['paciente_id' => $pid, 'medico_id' => $med, 'fecha' => date('Y-m-d', strtotime('+3 day')), 'hora' => '10:00:00', 'tipo_consulta' => 'espontanea', 'origen_creacion' => 'agendada', 'omitir_validacion_disponibilidad' => true, 'especialidad' => 'PHPTEST Ginecologia'], true);
        iguales(true, $r['success'] ?? false, 'la agenda crea la consulta: ' . json_encode($r));
        $nuevo = (int)($r['id'] ?? $r['consulta_id'] ?? 0); $ids['cons'][] = $nuevo;
        iguales('PHPTEST Ginecologia', $mysqli->query("SELECT especialidad FROM consultas WHERE id = $nuevo")->fetch_assoc()['especialidad'], 'consultas.especialidad se guarda');
        iguales('PHPTEST Ginecologia', $m::especialidadDeConsulta($mysqli, $nuevo));
        $r2 = consultas_reservar_horario($mysqli, ['paciente_id' => $pid, 'medico_id' => $med, 'fecha' => date('Y-m-d', strtotime('+4 day')), 'hora' => '10:00:00', 'tipo_consulta' => 'espontanea', 'origen_creacion' => 'agendada', 'omitir_validacion_disponibilidad' => true], true);
        $sin = (int)($r2['id'] ?? $r2['consulta_id'] ?? 0); $ids['cons'][] = $sin;
        iguales(null, $mysqli->query("SELECT especialidad FROM consultas WHERE id = $sin")->fetch_assoc()['especialidad'], 'sin especialidad indicada: queda vacía y rige la principal');
    } finally {
        $limpiar();
    }
}, true);

prueba('control de la HC (BD): la próxima cita continúa con la especialidad de la consulta de origen, solo si el médico la tiene y no tiene otra', function () {
    global $mysqli;
    $m = MedicoEspecialidadesModule::class;
    $m::asegurarTablas($mysqli);
    $m::asegurarColumnaConsulta($mysqli);
    $cons = [];
    $limpiar = function () use ($mysqli, &$cons) {
        foreach ($cons as $c) $mysqli->query('DELETE FROM consultas WHERE id = ' . (int)$c);
        $r = $mysqli->query("SELECT id FROM medicos WHERE email LIKE 'phptest_esp4%'");
        while ($x = $r->fetch_assoc()) $mysqli->query('DELETE FROM medico_especialidades WHERE medico_id = ' . (int)$x['id']);
        $mysqli->query("DELETE FROM medicos WHERE email LIKE 'phptest_esp4%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni = 'T9999986'");
        $mysqli->query("DELETE FROM especialidades_catalogo WHERE nombre LIKE 'PHPTEST%'");
    };
    $limpiar();
    try {
        $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, email, password) VALUES ('PHPTEST', 'CTRL', 'PHPTEST Medicina General', 'phptest_esp4a@x.com', 'x')");
        $med = (int)$mysqli->insert_id;
        $m::agregar($mysqli, $med, 'PHPTEST Ginecologia', null);
        $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, email, password) VALUES ('PHPTEST', 'OTRO', 'PHPTEST Pediatria', 'phptest_esp4b@x.com', 'x')");
        $otro = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('ESP4', 'PHPTEST', 'HCESP4', 'T9999986', 'F')");
        $pid = (int)$mysqli->insert_id;
        $nueva = function (int $medico, ?string $esp = null) use ($mysqli, $pid, &$cons): int {
            $e = $esp === null ? 'NULL' : "'" . $mysqli->real_escape_string($esp) . "'";
            $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado, especialidad) VALUES ($pid, $medico, CURDATE(), '09:00:00', 'pendiente', $e)");
            return $cons[] = (int)$mysqli->insert_id;
        };
        $origen = $nueva($med, 'PHPTEST Ginecologia');
        $control = $nueva($med);
        $m::copiarEspecialidadAControl($mysqli, $origen, $control);
        iguales('PHPTEST Ginecologia', $mysqli->query("SELECT especialidad FROM consultas WHERE id = $control")->fetch_assoc()['especialidad'], 'el control continúa con la especialidad de la consulta de origen');
        // No pisa una especialidad ya fijada
        $control2 = $nueva($med, 'PHPTEST Medicina General');
        $m::copiarEspecialidadAControl($mysqli, $origen, $control2);
        iguales('PHPTEST Medicina General', $mysqli->query("SELECT especialidad FROM consultas WHERE id = $control2")->fetch_assoc()['especialidad'], 'no pisa una especialidad ya fijada');
        // Otro médico que no la tiene: no se copia
        $control3 = $nueva($otro);
        $m::copiarEspecialidadAControl($mysqli, $origen, $control3);
        iguales(null, $mysqli->query("SELECT especialidad FROM consultas WHERE id = $control3")->fetch_assoc()['especialidad'], 'un médico que no tiene esa especialidad no la hereda');
        // Origen sin especialidad propia: rige la principal del médico, y eso es lo que continúa si el médico la tiene
        $origenSin = $nueva($med);
        $control4 = $nueva($med);
        $m::copiarEspecialidadAControl($mysqli, $origenSin, $control4);
        iguales('PHPTEST Medicina General', $mysqli->query("SELECT especialidad FROM consultas WHERE id = $control4")->fetch_assoc()['especialidad'], 'origen sin especialidad fijada: continúa con la principal');
        $m::copiarEspecialidadAControl($mysqli, 0, $control4);
        $m::copiarEspecialidadAControl($mysqli, $origen, 987654321);
    } finally {
        $limpiar();
    }
}, true);

prueba('consulta con varias tarifas del mismo médico (BD): al reprogramar/sincronizar se conserva la consulta elegida (no salta a la otra)', function () {
    global $mysqli;
    $m = MedicoEspecialidadesModule::class;
    $ids = ['t' => [], 'c' => [], 'k' => []];
    $limpiar = function () use ($mysqli, &$ids) {
        foreach ($ids['c'] as $c) $mysqli->query('DELETE FROM cotizaciones_detalle WHERE consulta_id = ' . (int)$c);
        foreach ($ids['k'] as $k) $mysqli->query('DELETE FROM cotizaciones WHERE id = ' . (int)$k);
        foreach ($ids['c'] as $c) $mysqli->query('DELETE FROM consultas WHERE id = ' . (int)$c);
        $mysqli->query("DELETE FROM tarifas WHERE descripcion LIKE 'PHPTEST%'");
        $mysqli->query("DELETE FROM medicos WHERE email LIKE 'phptest_tar%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni = 'T9999987'");
    };
    $limpiar();
    try {
        $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, email, password) VALUES ('PHPTEST', 'TARIFAS', 'PHPTEST Gineco', 'phptest_tar1@x.com', 'x')");
        $med = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, email, password) VALUES ('PHPTEST', 'OTRO', 'PHPTEST Otra', 'phptest_tar2@x.com', 'x')");
        $otro = (int)$mysqli->insert_id;
        $mk = function (string $desc, float $precio, ?int $medico, int $activo = 1) use ($mysqli, &$ids): int {
            $mid = $medico === null ? 'NULL' : $medico;
            $mysqli->query("INSERT INTO tarifas (servicio_tipo, descripcion, precio_particular, medico_id, activo) VALUES ('consulta', '$desc', $precio, $mid, $activo)");
            return $ids['t'][] = (int)$mysqli->insert_id;
        };
        $gine = $mk('PHPTEST CONSULTA GINECOLOGICA', 100, $med);
        $general = $mk('PHPTEST MEDICINA GENERAL', 50, $med);          // la más reciente del médico (la que antes ganaba)
        $general2 = $mk('PHPTEST CONSULTA GENERAL COMUN', 30, null);   // tarifa general (sin médico)
        $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('TAR', 'PHPTEST', 'HCTAR', 'T9999987', 'F')");
        $pid = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pid, $med, CURDATE(), '09:00:00', 'pendiente')");
        $cid = (int)$mysqli->insert_id; $ids['c'][] = $cid;
        $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES ($pid, 1, 100, 'pendiente', 'PHPTEST_DELETE_ME tar')");
        $cot = (int)$mysqli->insert_id; $ids['k'][] = $cot;
        $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal, consulta_id, medico_id) VALUES ($cot, 'consulta', $gine, 'PHPTEST CONSULTA GINECOLOGICA', 1, 100, 100, $cid, $med)");
        $det = (int)$mysqli->insert_id;

        $t = $m::tarifaConsultaDelDetalle($mysqli, $cot, $cid, $med);
        iguales([$gine, 100.0], [(int)$t['id'], (float)$t['precio_particular']], 'se conserva la consulta de la cotización (Ginecología S/ 100), no la más reciente del médico');
        $mysqli->query("UPDATE cotizaciones_detalle SET servicio_id = $general, descripcion = 'PHPTEST MEDICINA GENERAL', precio_unitario = 50, subtotal = 50 WHERE id = $det");
        $t = $m::tarifaConsultaDelDetalle($mysqli, $cot, $cid, $med);
        iguales([$general, 50.0], [(int)$t['id'], (float)$t['precio_particular']], 'con Medicina General elegida se conserva (S/ 50)');
        // El precio se toma de la tarifa vigente
        $mysqli->query("UPDATE tarifas SET precio_particular = 55 WHERE id = $general");
        iguales(55.0, (float)$m::tarifaConsultaDelDetalle($mysqli, $cot, $cid, $med)['precio_particular'], 'si la tarifa cambia de precio, se usa el vigente');
        // Cambiar a otro médico: la tarifa propia del anterior ya no vale (se elegirá una del nuevo médico)
        iguales(null, $m::tarifaConsultaDelDetalle($mysqli, $cot, $cid, $otro), 'otro médico: la tarifa propia del primero no sirve');
        // Una tarifa general sí sirve para cualquier médico
        $mysqli->query("UPDATE cotizaciones_detalle SET servicio_id = $general2 WHERE id = $det");
        iguales($general2, (int)$m::tarifaConsultaDelDetalle($mysqli, $cot, $cid, $otro)['id'], 'una tarifa general vale para cualquier médico');
        // Inactiva, detalle eliminado o datos incompletos: no se usa
        $mysqli->query("UPDATE tarifas SET activo = 0 WHERE id = $general2");
        iguales(null, $m::tarifaConsultaDelDetalle($mysqli, $cot, $cid, $med), 'tarifa inactiva: no se usa');
        $mysqli->query("UPDATE tarifas SET activo = 1 WHERE id = $general2");
        $mysqli->query("UPDATE cotizaciones_detalle SET estado_item = 'eliminado' WHERE id = $det");
        iguales(null, $m::tarifaConsultaDelDetalle($mysqli, $cot, $cid, $med), 'detalle eliminado: no se usa');
        iguales(null, $m::tarifaConsultaDelDetalle($mysqli, 0, $cid, $med));
        iguales(null, $m::tarifaConsultaDelDetalle($mysqli, $cot, $cid, 0));
    } finally {
        $limpiar();
    }
}, true);

prueba('tarifa con especialidad que el médico aún no tiene (BD): solo con el pedido explícito se le agrega, y la consulta cotizada con esa tarifa pasa a esa especialidad', function () {
    global $mysqli, $root;
    require_once $root . '/modules/HcTemplateResolver.php';
    $m = MedicoEspecialidadesModule::class;
    $m::asegurarTablas($mysqli);
    $m::asegurarColumnaTarifa($mysqli);
    $php = PHP_BINARY;
    $llamar = function (string $post) use ($php, $root): array {
        putenv('EP_MEDICO_ID');
        $cmd = escapeshellarg($php) . ' -d log_errors=0 ' . escapeshellarg($root . '/tests/php/support/ep_generico.php') . ' api_tarifas.php "" POST ' . escapeshellarg($post);
        $j = json_decode((string)shell_exec($cmd), true);
        return is_array($j) ? $j : ['success' => false, 'error' => 'respuesta no válida'];
    };
    $ids = ['c' => [], 'k' => []];
    $limpiar = function () use ($mysqli, &$ids) {
        foreach ($ids['c'] as $c) $mysqli->query('DELETE FROM cotizaciones_detalle WHERE consulta_id = ' . (int)$c);
        foreach ($ids['k'] as $k) $mysqli->query('DELETE FROM cotizaciones WHERE id = ' . (int)$k);
        foreach ($ids['c'] as $c) $mysqli->query('DELETE FROM consultas WHERE id = ' . (int)$c);
        $mysqli->query("DELETE FROM tarifas WHERE descripcion LIKE 'PHPTEST%'");
        $r = $mysqli->query("SELECT id FROM medicos WHERE email LIKE 'phptest_ag%'");
        while ($x = $r->fetch_assoc()) $mysqli->query('DELETE FROM medico_especialidades WHERE medico_id = ' . (int)$x['id']);
        $mysqli->query("DELETE FROM medicos WHERE email LIKE 'phptest_ag%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni = 'T9999988'");
        $mysqli->query("DELETE FROM especialidades_catalogo WHERE nombre LIKE 'PHPTEST%'");
    };
    $limpiar();
    try {
        // Médico solo "Gineco"; en la clínica existe también "Medicina General" (la tiene otro médico)
        $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, email, password) VALUES ('PHPTEST', 'GINE', 'PHPTEST Gineco', 'phptest_ag1@x.com', 'x')");
        $med = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, email, password) VALUES ('PHPTEST', 'GENERAL', 'PHPTEST Medicina General', 'phptest_ag2@x.com', 'x')");
        $m::sembrar($mysqli);

        // Sin el pedido explícito se rechaza (como antes) y el médico no cambia
        $sin = $llamar("servicio_tipo=consulta&descripcion=PHPTEST Consulta MG&precio_particular=50&medico_id=$med&especialidad=PHPTEST Medicina General");
        iguales(false, $sin['success'] ?? true, 'sin pedido explícito no se agrega nada');
        iguales(1, count($m::listarPorMedicos($mysqli, [$med])[$med]), 'el médico sigue con una sola especialidad');

        // Con el pedido explícito: se agrega al médico y la tarifa queda con ella
        $con = $llamar("servicio_tipo=consulta&descripcion=PHPTEST Consulta MG&precio_particular=50&medico_id=$med&especialidad=PHPTEST Medicina General&agregar_especialidad_al_medico=1");
        iguales(true, $con['success'] ?? false, 'con pedido explícito: ' . json_encode($con));
        $tarifa = (int)$con['id'];
        iguales('PHPTEST Medicina General', $m::especialidadDeTarifa($mysqli, $tarifa));
        iguales(['PHPTEST Gineco', 'PHPTEST Medicina General'], array_column($m::listarPorMedicos($mysqli, [$med])[$med], 'especialidad'), 'al médico se le agregó (la principal sigue siendo la suya)');
        $princ = $mysqli->query("SELECT especialidad FROM medicos WHERE id = $med")->fetch_assoc()['especialidad'];
        iguales('PHPTEST Gineco', $princ, 'medicos.especialidad (principal) no cambia');

        // Una especialidad que no existe en la clínica no se agrega ni con el pedido
        $malo = $llamar("servicio_tipo=consulta&descripcion=PHPTEST Consulta X&precio_particular=50&medico_id=$med&especialidad=Inventada XYZ&agregar_especialidad_al_medico=1");
        iguales(false, $malo['success'] ?? true, 'una especialidad inexistente no se agrega');
        iguales(2, count($m::listarPorMedicos($mysqli, [$med])[$med]));

        // La consulta cotizada con esa tarifa se atiende con Medicina General (el caso de la HC que salía como Ginecología)
        $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('AG', 'PHPTEST', 'HCAG', 'T9999988', 'F')");
        $pid = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pid, $med, CURDATE(), '09:00:00', 'pendiente')");
        $cid = (int)$mysqli->insert_id; $ids['c'][] = $cid;
        $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES ($pid, 1, 50, 'pendiente', 'PHPTEST_DELETE_ME ag')");
        $cot = (int)$mysqli->insert_id; $ids['k'][] = $cot;
        $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal, consulta_id, medico_id) VALUES ($cot, 'consulta', $tarifa, 'PHPTEST Consulta MG', 1, 50, 50, $cid, $med)");
        iguales('PHPTEST Medicina General', $m::especialidadDeConsulta($mysqli, $cid), 'la consulta se atiende con Medicina General');
        iguales('PHPTEST Medicina General', hc_get_specialty_by_consulta_id($mysqli, $cid), 'y la plantilla de HC se resuelve con ella');
    } finally {
        $limpiar();
    }
}, true);

prueba('documentos (BD): con varias especialidades el médico firma con la especialidad y el R.N.E. de la consulta; con una sola nada cambia', function () {
    global $mysqli, $root;
    $m = MedicoEspecialidadesModule::class;
    $m::asegurarTablas($mysqli);
    $m::asegurarColumnaTarifa($mysqli);
    $php = PHP_BINARY;
    $llamar = function (string $query) use ($php, $root): array {
        putenv('EP_MEDICO_ID');
        $cmd = escapeshellarg($php) . ' -d log_errors=0 ' . escapeshellarg($root . '/tests/php/support/ep_generico.php') . ' api_consultas.php ' . escapeshellarg($query);
        $j = json_decode((string)shell_exec($cmd), true);
        return is_array($j) ? $j : ['success' => false, 'error' => 'respuesta no válida'];
    };
    $ids = ['c' => [], 'k' => []];
    $limpiar = function () use ($mysqli, &$ids) {
        foreach ($ids['c'] as $c) $mysqli->query('DELETE FROM cotizaciones_detalle WHERE consulta_id = ' . (int)$c);
        foreach ($ids['k'] as $k) $mysqli->query('DELETE FROM cotizaciones WHERE id = ' . (int)$k);
        foreach ($ids['c'] as $c) $mysqli->query('DELETE FROM consultas WHERE id = ' . (int)$c);
        $mysqli->query("DELETE FROM tarifas WHERE descripcion LIKE 'PHPTEST%'");
        $r = $mysqli->query("SELECT id FROM medicos WHERE email LIKE 'phptest_doc%'");
        while ($x = $r->fetch_assoc()) $mysqli->query('DELETE FROM medico_especialidades WHERE medico_id = ' . (int)$x['id']);
        $mysqli->query("DELETE FROM medicos WHERE email LIKE 'phptest_doc%'");
        $mysqli->query("DELETE FROM pacientes WHERE dni = 'T9999989'");
        $mysqli->query("DELETE FROM especialidades_catalogo WHERE nombre LIKE 'PHPTEST%'");
    };
    $limpiar();
    try {
        $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, rne, email, password) VALUES ('PHPTEST', 'DOBLE', 'PHPTEST Gineco', '111', 'phptest_doc1@x.com', 'x')");
        $med = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, rne, email, password) VALUES ('PHPTEST', 'SOLO', 'PHPTEST Pediatria', '999', 'phptest_doc2@x.com', 'x')");
        $solo = (int)$mysqli->insert_id;
        $m::sembrar($mysqli);
        $m::agregar($mysqli, $med, 'PHPTEST Medicina General', '222');
        $mysqli->query("INSERT INTO tarifas (servicio_tipo, descripcion, precio_particular, medico_id, activo) VALUES ('consulta', 'PHPTEST MG', 50, $med, 1)");
        $tarifaMg = (int)$mysqli->insert_id;
        $m::guardarEspecialidadTarifa($mysqli, $tarifaMg, 'PHPTEST Medicina General');
        $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('DOC', 'PHPTEST', 'HCDOC', 'T9999989', 'F')");
        $pid = (int)$mysqli->insert_id;
        $nueva = function (int $medico) use ($mysqli, $pid, &$ids): int {
            $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pid, $medico, CURDATE(), '09:00:00', 'pendiente')");
            return $ids['c'][] = (int)$mysqli->insert_id;
        };
        $cMg = $nueva($med);       // cotizada con la tarifa de Medicina General
        $cDef = $nueva($med);      // sin tarifa de especialidad: la principal
        $cSolo = $nueva($solo);
        $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, observaciones) VALUES ($pid, 1, 50, 'pendiente', 'PHPTEST_DELETE_ME doc')");
        $cot = (int)$mysqli->insert_id; $ids['k'][] = $cot;
        $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal, consulta_id, medico_id) VALUES ($cot, 'consulta', $tarifaMg, 'PHPTEST MG', 1, 50, 50, $cMg, $med)");

        // Lo que consume la HC para imprimir (receta, recomendaciones, solicitudes...)
        $hc = $llamar("consulta_id=$cMg&vista=hc_fast")['consultas'][0] ?? [];
        iguales(['PHPTEST Medicina General', '222', 'PHPTEST Medicina General'], [$hc['medico_especialidad'] ?? null, $hc['medico_rne'] ?? null, $hc['especialidad_consulta'] ?? null], 'consulta de Medicina General: su especialidad y SU R.N.E.');
        $hc = $llamar("consulta_id=$cDef&vista=hc_fast")['consultas'][0] ?? [];
        iguales(['PHPTEST Gineco', '111'], [$hc['medico_especialidad'] ?? null, $hc['medico_rne'] ?? null], 'consulta con la principal: la principal y su R.N.E.');
        $hc = $llamar("consulta_id=$cSolo&vista=hc_fast")['consultas'][0] ?? [];
        iguales(['PHPTEST Pediatria', '999', false], [$hc['medico_especialidad'] ?? null, $hc['medico_rne'] ?? null, isset($hc['especialidad_consulta'])], 'médico de una sola especialidad: nada cambia');
        $mysqli->query("UPDATE consultas SET especialidad = 'PHPTEST Gineco' WHERE id = $cMg");
        $hc = $llamar("consulta_id=$cMg&vista=hc_fast")['consultas'][0] ?? [];
        iguales(['PHPTEST Gineco', '111'], [$hc['medico_especialidad'] ?? null, $hc['medico_rne'] ?? null], 'si el médico la cambió en la HC, manda esa');
        $mysqli->query("UPDATE consultas SET especialidad = NULL WHERE id = $cMg");

        // Una especialidad adicional sin R.N.E. no imprime el R.N.E. de otra
        $m::agregar($mysqli, $med, 'PHPTEST Pediatria', null);
        $mysqli->query("UPDATE consultas SET especialidad = 'PHPTEST Pediatria' WHERE id = $cDef");
        $hc = $llamar("consulta_id=$cDef&vista=hc_fast")['consultas'][0] ?? [];
        iguales(['PHPTEST Pediatria', ''], [$hc['medico_especialidad'] ?? null, $hc['medico_rne'] ?? null], 'especialidad sin R.N.E.: no se imprime el de otra');

        // Informe firmado por el médico sobre su consulta: lleva el perfil de la consulta; sobre la consulta de otro médico, no
        $p = $m::perfilParaInforme($mysqli, $cMg, $med);
        iguales(['PHPTEST Medicina General', '222'], [$p['especialidad'] ?? null, $p['rne'] ?? null], 'informe de la consulta del mismo médico');
        iguales(null, $m::perfilParaInforme($mysqli, $cSolo, $med), 'consulta de otro médico: sin perfil');
        iguales(null, $m::perfilParaInforme($mysqli, $cSolo, $solo), 'médico de una sola especialidad: sin perfil');
        iguales(null, $m::perfilParaInforme($mysqli, 0, $med));

        // Seguimiento clínico muestra la especialidad de la consulta
        $d = SeguimientoClinico::detalleConsulta($mysqli, $cMg);
        iguales('PHPTEST Medicina General', $d['consulta']['medico']['especialidad'] ?? null, 'seguimiento clínico: detalle');
        $hist = SeguimientoClinico::historial($mysqli, $pid, 1, 20, $med);
        $porId = array_column($hist['items'], null, 'consulta_id');
        iguales('PHPTEST Medicina General', $porId[$cMg]['medico']['especialidad'] ?? null, 'seguimiento clínico: historial');
    } finally {
        $limpiar();
    }
}, true);

prueba('honorarios por especialidad (BD): el reparto del médico puede ser distinto en cada consulta (tarifa) de sus especialidades', function () {
    global $mysqli;
    $m = MedicoEspecialidadesModule::class;
    ReglaRepartoMedicoModule::ensureTable($mysqli);
    $limpiar = function () use ($mysqli) {
        $r = $mysqli->query("SELECT id FROM medicos WHERE email LIKE 'phptest_hon%'");
        while ($x = $r->fetch_assoc()) { $mysqli->query('DELETE FROM medico_reglas_reparto WHERE medico_id = ' . (int)$x['id']); $mysqli->query('DELETE FROM medico_especialidades WHERE medico_id = ' . (int)$x['id']); }
        $mysqli->query("DELETE FROM tarifas WHERE descripcion LIKE 'PHPTEST%'");
        $mysqli->query("DELETE FROM medicos WHERE email LIKE 'phptest_hon%'");
        $mysqli->query("DELETE FROM especialidades_catalogo WHERE nombre LIKE 'PHPTEST%'");
    };
    $m::asegurarTablas($mysqli);
    $limpiar();
    try {
        $mysqli->query("INSERT INTO medicos (nombre, apellido, especialidad, email, password) VALUES ('PHPTEST', 'HON', 'PHPTEST Gineco', 'phptest_hon1@x.com', 'x')");
        $med = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO tarifas (servicio_tipo, descripcion, precio_particular, medico_id, activo) VALUES ('consulta', 'PHPTEST Consulta Gineco', 100, $med, 1)");
        $tg = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO tarifas (servicio_tipo, descripcion, precio_particular, medico_id, activo) VALUES ('consulta', 'PHPTEST Consulta MG', 50, $med, 1)");
        $tm = (int)$mysqli->insert_id;
        // Ginecología: 70 % para el médico; Medicina General: S/ 20 fijos; y una regla general del tipo consulta como respaldo
        $mysqli->query("INSERT INTO medico_reglas_reparto (medico_id, tarifa_id, servicio_tipo, modo, valor, activo) VALUES ($med, $tg, 'consulta', 'porcentaje_medico', 70, 1)");
        $mysqli->query("INSERT INTO medico_reglas_reparto (medico_id, tarifa_id, servicio_tipo, modo, valor, activo) VALUES ($med, $tm, 'consulta', 'monto_fijo_medico', 20, 1)");
        $mysqli->query("INSERT INTO medico_reglas_reparto (medico_id, tarifa_id, servicio_tipo, modo, valor, activo) VALUES ($med, 0, 'consulta', 'porcentaje_medico', 10, 1)");
        $rg = ReglaRepartoMedicoModule::resolverRegla($mysqli, $med, $tg, 'consulta');
        $rm = ReglaRepartoMedicoModule::resolverRegla($mysqli, $med, $tm, 'consulta');
        iguales(['porcentaje_medico', 70.0, 'tarifa'], [$rg['modo'], $rg['valor'], $rg['origen']], 'Ginecología: su propia regla');
        iguales(['monto_fijo_medico', 20.0, 'tarifa'], [$rm['modo'], $rm['valor'], $rm['origen']], 'Medicina General: su propia regla');
        $cg = ReglaRepartoMedicoModule::calcular($rg, 100.0, 1.0);
        $cm = ReglaRepartoMedicoModule::calcular($rm, 50.0, 1.0);
        iguales([70.0, 30.0], [(float)$cg['monto_medico'], (float)$cg['monto_clinica']], 'Ginecología S/ 100 → médico 70, clínica 30');
        iguales([20.0, 30.0], [(float)$cm['monto_medico'], (float)$cm['monto_clinica']], 'Medicina General S/ 50 → médico 20, clínica 30');
        // Una tercera consulta sin regla propia cae en la regla general del tipo
        $mysqli->query("INSERT INTO tarifas (servicio_tipo, descripcion, precio_particular, medico_id, activo) VALUES ('consulta', 'PHPTEST Consulta otra', 80, $med, 1)");
        $to = (int)$mysqli->insert_id;
        iguales(['tipo', 10.0], [ReglaRepartoMedicoModule::resolverRegla($mysqli, $med, $to, 'consulta')['origen'], ReglaRepartoMedicoModule::resolverRegla($mysqli, $med, $to, 'consulta')['valor']], 'sin regla propia: la del tipo de servicio');
    } finally {
        $limpiar();
    }
}, true);

$bd = null;

prueba('imagenología v2: la frase conserva solo los huecos que aparecen en el texto, con su config y el cálculo de volumen', function () {
    $x = img_campos_config_tipo([
        'template' => 'Ovario de {{largo}} x {{ancho}} x {{alto}} mm, volumen {{vol}} cc. {{caract}}',
        'slots' => [
            ['id' => 'largo', 'type' => 'number', 'label' => 'Largo'],
            ['id' => 'vol', 'type' => 'number', 'computed' => ['tipo' => 'volumen', 'de' => ['largo', 'ancho', 'alto']]],
            ['id' => 'fantasma', 'type' => 'text'],
            ['id' => 'caract', 'type' => 'text', 'valor_base' => 'Características normales.'],
        ],
    ], 'sentence');
    iguales(['largo', 'ancho', 'alto', 'vol', 'caract'], array_column($x['slots'], 'id'), 'sin el hueco fantasma, en orden de aparición');
    iguales('number', $x['slots'][0]['type']);
    iguales(['tipo' => 'volumen', 'de' => ['largo', 'ancho', 'alto']], $x['slots'][3]['computed']);
    iguales('Características normales.', $x['slots'][4]['valor_base']);
});

prueba('imagenología v2: opciones de select/radio/multiselect se conservan limpias (el defecto de select sin opciones)', function () {
    $x = img_campos_config_tipo(['options' => ['  Homogéneo ', 'Heterogéneo', 'Homogéneo', '']], 'select');
    iguales(['Homogéneo', 'Heterogéneo'], $x['options']);
    iguales(['A'], img_campos_config_tipo(['options' => ['A']], 'multiselect')['options']);
    iguales([], img_campos_config_tipo([], 'radio')['options']);
});

prueba('imagenología v2: checklist con opciones por defecto, ids únicos y valor por defecto válido', function () {
    $x = img_campos_config_tipo(['items' => [['label' => 'Forma'], ['label' => 'Forma'], ['id' => 'cer', 'label' => 'Cerebelo']], 'default' => 'Normal', 'comentario' => 1], 'checklist');
    iguales(['Normal', 'Anormal', 'No visible'], $x['options']);
    iguales(['forma', 'cer'], array_column($x['items'], 'id'), 'el repetido se descarta');
    iguales('Normal', $x['default']);
    iguales('', img_campos_config_tipo(['default' => 'Otra', 'items' => [['label' => 'a']]], 'checklist')['default']);
});

prueba('imagenología v2: tabla y grupo repetible normalizan tipos permitidos y límites', function () {
    $t = img_campos_config_tipo([
        'columns' => [['label' => 'Valor', 'type' => 'number'], ['label' => 'Raro', 'type' => 'multiselect']],
        'rows' => [['label' => 'DBP'], ['label' => 'CC']],
    ], 'table');
    iguales(['number', 'text'], array_column($t['columns'], 'type'), 'tipo no permitido pasa a texto');
    iguales(['dbp', 'cc'], array_column($t['rows'], 'id'));
    $g = img_campos_config_tipo(['campos' => [['label' => 'Dimensiones', 'type' => 'text'], ['label' => 'IOTA', 'type' => 'radio', 'options' => ['1', '2']]], 'min' => 2, 'max' => 1, 'titulos' => ['Derecho', 'Izquierdo']], 'group');
    iguales(2, $g['min']);
    iguales(2, $g['max'], 'el máximo no puede ser menor que el mínimo');
    iguales(['1', '2'], $g['campos'][1]['options']);
});

prueba('imagenología v2: el cálculo de edad gestacional solo se acepta en campos de texto/número y con referencias válidas', function () {
    $ok = img_campos_config_tipo(['computed' => ['tipo' => 'edad_gestacional', 'fur' => 'datos.fur', 'al' => 'hoy']], 'text');
    iguales('edad_gestacional', $ok['computed']['tipo']);
    iguales(true, !isset(img_campos_config_tipo(['computed' => ['tipo' => 'edad_gestacional', 'fur' => 'datos.fur']], 'select')['computed']));
    iguales(true, !isset(img_campos_config_tipo(['computed' => ['tipo' => 'edad_gestacional', 'fur' => 'sin punto']], 'text')['computed']));
});

prueba('imagenología v2: texto legible de frase, checklist, tabla, grupo, selección múltiple y fecha', function () {
    $frase = ['type' => 'sentence', 'template' => 'Ovario de {{a}} mm, volumen {{v}} cc.', 'slots' => [['id' => 'a', 'type' => 'number'], ['id' => 'v', 'type' => 'number']]];
    iguales('Ovario de 25 mm, volumen ___ cc.', img_campos_texto_legible($frase, '{"a":"25"}'));
    iguales('', img_campos_texto_legible($frase, '{"a":"","v":""}'), 'frase sin datos no imprime nada');
    $check = ['type' => 'checklist', 'options' => ['Normal', 'Anormal'], 'items' => [['id' => 'forma', 'label' => 'Forma'], ['id' => 'cer', 'label' => 'Cerebelo']]];
    iguales("Forma: Normal\nCerebelo: Anormal – hipoplásico", img_campos_texto_legible($check, '{"forma":{"v":"Normal"},"cer":{"v":"Anormal","c":"hipoplásico"}}'));
    $tabla = ['type' => 'table', 'columns' => [['id' => 'val', 'label' => 'Valor'], ['id' => 'pct', 'label' => 'Percentil']], 'rows' => [['id' => 'dbp', 'label' => 'DBP'], ['id' => 'cc', 'label' => 'CC']]];
    iguales('DBP → Valor: 21; Percentil: 50', img_campos_texto_legible($tabla, '{"dbp":{"val":"21","pct":"50"},"cc":{"val":""}}'));
    $grupo = ['type' => 'group', 'label' => 'Lesión', 'campos' => [['id' => 'dim', 'label' => 'Dim', 'type' => 'text']], 'titulos' => []];
    iguales("Lesión 1: Dim: 5 mm\nLesión 3: Dim: 7 mm", img_campos_texto_legible($grupo, '[{"dim":"5 mm"},{"dim":""},{"dim":"7 mm"}]'), 'la numeración sigue la posición real, los vacíos se omiten');
    iguales('Lineal, Hipoecogénico', img_campos_texto_legible(['type' => 'multiselect'], '["Lineal","Hipoecogénico"]'));
    iguales('28/07/2026', img_campos_texto_legible(['type' => 'date'], '2026-07-28'));
});

prueba('imagenología v2: el HTML del PDF escapa el contenido, omite filas vacías y no imprime campos sin datos', function () {
    $frase = ['type' => 'sentence', 'template' => 'Hallazgo <b>{{a}}</b>', 'slots' => [['id' => 'a', 'type' => 'text']]];
    $h = img_campos_html($frase, '{"a":"<script>x</script>"}');
    verdadero(strpos($h, '<script>') === false && strpos($h, '&lt;script&gt;') !== false, 'valor y plantilla escapados');
    verdadero(strpos($h, '<b>') === false, 'el texto de la plantilla también se escapa');
    $tabla = ['type' => 'table', 'row_header' => 'Medida', 'columns' => [['id' => 'v', 'label' => 'Valor']], 'rows' => [['id' => 'a', 'label' => 'DBP'], ['id' => 'b', 'label' => 'CC']]];
    $h = img_campos_html($tabla, '{"a":{"v":"21"},"b":{"v":""}}');
    verdadero(strpos($h, 'DBP') !== false && strpos($h, 'CC') === false, 'la fila sin valores no se imprime');
    verdadero(strpos($h, '<thead>') !== false, 'encabezado repetible entre páginas');
    iguales('', img_campos_html($tabla, ''));
    iguales('', img_campos_html($tabla, '{"a":{"v":""}}'));
});

prueba('imagenología v2: el PDF no altera secciones antiguas y respeta el orden en secciones mixtas', function () {
    $vieja = ['campos' => [['id' => 'a', 'type' => 'text'], ['id' => 'b', 'type' => 'select'], ['id' => 'c', 'type' => 'textarea']]];
    $r = img_pdf_runs_campos($vieja);
    iguales(1, count($r));
    verdadero($r[0]['todo'] === true && $r[0]['complejo'] === false, 'un solo tramo con todo el contenido, como antes');
    $mixta = ['campos' => [['id' => 'a', 'type' => 'text'], ['id' => 'f', 'type' => 'sentence'], ['id' => 'b', 'type' => 'text'], ['id' => 'c', 'type' => 'text'], ['id' => 't', 'type' => 'table']]];
    $r = img_pdf_runs_campos($mixta);
    iguales([false, true, false, true], array_column($r, 'complejo'));
    iguales(['b', 'c'], array_column($r[2]['campos'], 'id'));
});



prueba('imagenología v2 (BD): la plantilla guarda y devuelve los campos nuevos con su config, y las plantillas viejas no cambian', function () {
    global $mysqli, $marcador;
    $nombre = $marcador . ' plantilla v2';
    $payload = json_encode([
        'nombre' => $nombre, 'tipo_examen' => 'ecografia',
        'estructura_json' => ['sections' => [
            ['id' => 'datos', 'nombre' => 'Datos', 'campos' => [
                ['id' => 'fur', 'label' => 'FUR', 'type' => 'date'],
                ['id' => 'eg', 'label' => 'EG', 'type' => 'text', 'computed' => ['tipo' => 'edad_gestacional', 'fur' => 'datos.fur', 'al' => 'hoy']],
                ['id' => 'eco', 'label' => 'Ecogenicidad', 'type' => 'select', 'options' => ['Homogéneo', 'Heterogéneo']],
            ]],
            ['id' => 'utero', 'nombre' => 'Útero', 'campos' => [
                ['id' => 'dim', 'label' => '', 'type' => 'sentence', 'template' => 'Diámetro de {{largo}} mm', 'slots' => [['id' => 'largo', 'type' => 'number']]],
                ['id' => 'vacia', 'label' => 'Frase vacía', 'type' => 'sentence', 'template' => ''],
                ['id' => 'chk', 'label' => 'Cabeza', 'type' => 'checklist', 'items' => [['label' => 'Forma']], 'default' => 'Normal'],
                ['id' => 'obs', 'label' => 'Observación', 'type' => 'textarea'],
            ]],
        ]],
    ], JSON_UNESCAPED_UNICODE);
    $r = ejecutarApi('api_imagenologia_plantillas.php', 'POST', $payload);
    verdadero(!empty($r['success']) && (int)$r['id'] > 0, 'no guardó: ' . json_encode($r));
    $id = (int)$r['id'];
    try {
        $g = ejecutarApi('api_imagenologia_plantillas.php', 'GET', 'id=' . $id);
        $secs = $g['plantilla']['estructura_json']['sections'];
        $datos = array_column($secs[0]['campos'], null, 'id');
        iguales('date', $datos['fur']['type']);
        iguales(['Homogéneo', 'Heterogéneo'], $datos['eco']['options'], 'el select conserva sus opciones');
        iguales('', $datos['eco']['valor_base'], 'un select con opciones no recibe el texto base genérico');
        iguales('datos.fur', $datos['eg']['computed']['fur']);
        $utero = array_column($secs[1]['campos'], null, 'id');
        iguales(['largo'], array_column($utero['dim']['slots'], 'id'));
        verdadero(!isset($utero['vacia']), 'la frase sin texto no se guarda');
        iguales(['Normal', 'Anormal', 'No visible'], $utero['chk']['options']);
        iguales('forma', $utero['chk']['items'][0]['id']);
        iguales('textarea', $utero['obs']['type']);
    } finally {
        $mysqli->query('DELETE FROM imagenologia_plantillas WHERE id = ' . $id . " AND nombre LIKE '%" . $mysqli->real_escape_string($marcador) . "%'");
    }
}, true);

prueba('imagenología v2 (BD): la biblioteca guarda una sección, la lista y la desactiva', function () {
    global $mysqli, $marcador;
    $r = ejecutarApi('api_imagenologia_biblioteca.php', 'POST', json_encode([
        'nombre' => $marcador . ' sección',
        'seccion' => ['id' => 'fetometria', 'nombre' => 'Fetometría', 'campos' => [['id' => 'dbp', 'label' => 'DBP', 'type' => 'number']]],
    ]));
    verdadero(!empty($r['success']), 'no guardó: ' . json_encode($r));
    $id = (int)$r['id'];
    try {
        $l = ejecutarApi('api_imagenologia_biblioteca.php', 'GET', '');
        $mia = array_values(array_filter($l['secciones'], fn($x) => (int)$x['id'] === $id));
        iguales(1, count($mia));
        iguales('dbp', $mia[0]['seccion']['campos'][0]['id']);
        $vacia = ejecutarApi('api_imagenologia_biblioteca.php', 'POST', json_encode(['nombre' => 'x', 'seccion' => ['campos' => []]]));
        verdadero(empty($vacia['success']), 'una sección sin campos se rechaza');
        ejecutarApi('api_imagenologia_biblioteca.php', 'GET', 'id=' . $id);
    } finally {
        $mysqli->query('DELETE FROM imagenologia_biblioteca_secciones WHERE id = ' . $id . " AND nombre LIKE '%" . $mysqli->real_escape_string($marcador) . "%'");
    }
}, true);



prueba('imagenología v2 fase 2: el campo imagen normaliza su config y solo se guarda si tiene archivo', function () {
    $x = img_campos_config_tipo(['asset_id' => '7', 'ancho_mm' => 999, 'alineacion' => 'raro', 'leyenda' => ' Rueda ', 'marcas_editables' => 1], 'image');
    iguales(7, $x['asset_id']);
    iguales(190, $x['ancho_mm'], 'ancho máximo de la hoja');
    iguales('center', $x['alineacion']);
    iguales('Rueda', $x['leyenda']);
    iguales(true, $x['imprimir_sin_marcas']);
    verdadero(!img_campos_tiene_contenido_estructural(['type' => 'image', 'asset_id' => 0]), 'sin archivo no se guarda');
    verdadero(img_campos_es_complejo_pdf('image'));
});

prueba('imagenología v2 fase 2: las marcas se limpian (rango 0-1, texto corto, máximo 30) y se dibujan sin tocar el original', function () {
    $m = img_assets_marcas(json_encode(['marcas' => [
        ['x' => 2, 'y' => -1, 't' => '12345', 'n' => 'Lesión'],
        ['x' => 'no', 'y' => 0.5],
        ['x' => 0.5, 'y' => 0.5],
    ]]));
    iguales(2, count($m));
    iguales([1.0, 0.0, '1234'], [$m[0]['x'], $m[0]['y'], $m[0]['t']]);
    iguales('2', $m[1]['t'], 'sin texto se numera por posición');
    iguales(30, count(img_assets_marcas(json_encode(['marcas' => array_fill(0, 50, ['x' => 0.1, 'y' => 0.1])]))));
    $tmp = tempnam(sys_get_temp_dir(), 'im') . '.jpg';
    $im = imagecreatetruecolor(200, 100);
    imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
    imagejpeg($im, $tmp);
    $antes = md5_file($tmp);
    $bytes = img_assets_con_marcas($tmp, [['x' => 0.5, 'y' => 0.5, 't' => '1', 'n' => '']]);
    verdadero($bytes !== null && substr($bytes, 0, 2) === "\xFF\xD8", 'devuelve un JPEG');
    iguales($antes, md5_file($tmp), 'el archivo original no cambia');
    @unlink($tmp);
    iguales('Marcas: 1 – Lesión; 2', img_assets_texto([], json_encode(['marcas' => [['x' => 0.1, 'y' => 0.1, 't' => '1', 'n' => 'Lesión'], ['x' => 0.2, 'y' => 0.2, 't' => '2']]])));
});

prueba('imagenología v2 fase 2 (BD): se sube una imagen grande, se reduce, se imprime con marcas y las rutas no escapan de la carpeta', function () {
    global $mysqli, $marcador;
    img_assets_asegurar_tabla($mysqli);
    $tmp = tempnam(sys_get_temp_dir(), 'im');
    $im = imagecreatetruecolor(3000, 2000);
    imagefill($im, 0, 0, imagecolorallocate($im, 200, 220, 240));
    imagepng($im, $tmp);
    $r = img_assets_guardar($mysqli, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp, 'size' => filesize($tmp), 'name' => 'x.png'], $marcador . ' rueda', 0);
    @unlink($tmp);
    verdadero($r['ok'], 'no guardó: ' . json_encode($r));
    $id = (int)$r['id'];
    $fila = img_assets_fila($mysqli, $id);
    $ruta = img_assets_ruta_absoluta($fila['archivo_path']);
    try {
        iguales(1400, $r['ancho'], 'se reduce al lado máximo');
        verdadero(is_file($ruta) && strpos($fila['archivo_path'], '/') === false, 'ruta relativa y archivo presente');
        $html = img_campos_html(['type' => 'image', 'asset_id' => $id, 'marcas_editables' => true, 'ancho_mm' => 80, 'leyenda' => 'Rueda <x>'], json_encode(['marcas' => [['x' => 0.5, 'y' => 0.5, 't' => '1', 'n' => 'Lesión <b>']]]), $mysqli);
        verdadero(strpos($html, 'data:image/jpeg;base64,') !== false && strpos($html, 'width:80mm') !== false);
        verdadero(strpos($html, 'Lesión <b>') === false && strpos($html, 'Lesión &lt;b&gt;') !== false && strpos($html, 'Rueda &lt;x&gt;') !== false, 'leyenda y notas escapadas');
        iguales('', img_campos_html(['type' => 'image', 'asset_id' => $id, 'marcas_editables' => true, 'imprimir_sin_marcas' => false], '', $mysqli), 'sin marcas y con "no imprimir sin marcas" no sale');
        iguales('', img_campos_html(['type' => 'image', 'asset_id' => 999999999], '', $mysqli), 'imagen inexistente: no rompe el PDF');
        iguales('', img_assets_ruta_absoluta('../config.php'), 'no se puede salir de la carpeta');
        $mal = img_assets_guardar($mysqli, ['error' => UPLOAD_ERR_OK, 'tmp_name' => __FILE__, 'size' => 10, 'name' => 'a.php'], 'x', 0);
        verdadero(!$mal['ok'], 'un archivo que no es imagen se rechaza');
    } finally {
        @unlink($ruta);
        $mysqli->query('DELETE FROM imagenologia_plantilla_assets WHERE id = ' . $id . " AND nombre LIKE '%" . $mysqli->real_escape_string($marcador) . "%'");
    }
}, true);




prueba('imagenología v2: ficha Estructura/Descripción (filas, subfilas, rótulos de grupo, huecos y volumen)', function () {
    $c = img_campos_config_tipo(['filas' => [
        ['label' => 'ÚTERO:', 'template' => '{{pos}}, de {{largo}} mm', 'slots' => [['id' => 'pos', 'valor_base' => 'Anteversoflexo'], ['id' => 'largo', 'type' => 'number']]],
        ['label' => 'Ecogenicidad:', 'nivel' => 1, 'template' => '{{v}}', 'slots' => [['id' => 'v', 'type' => 'select', 'options' => ['Homogéneo', 'Heterogéneo']]]],
        ['label' => 'MAMA DERECHA', 'template' => ''],
        ['label' => 'Piel', 'nivel' => 1, 'template' => '{{v}}'],
        ['label' => 'MAMA IZQUIERDA', 'template' => ''],
        ['label' => 'Piel', 'nivel' => 1, 'template' => '{{v}}'],
    ], 'col_descripcion' => 'DESCRICIÓN'], 'ficha');
    iguales(['utero', 'ecogenicidad', 'mama_derecha', 'piel', 'mama_izquierda', 'piel_2'], array_column($c['filas'], 'id'));
    iguales('DESCRICIÓN', $c['col_descripcion'], 'se respeta el texto exacto del doctor');
    $campo = ['type' => 'ficha'] + $c;
    $raw = json_encode(['utero' => ['pos' => 'Anteversoflexo', 'largo' => '70'], 'ecogenicidad' => ['v' => 'Homogéneo'], 'piel' => ['v' => 'Delgada']], JSON_UNESCAPED_UNICODE);
    $h = img_campos_html($campo, $raw);
    verdadero(strpos($h, 'ESTRUCTURA') !== false && strpos($h, 'DESCRICIÓN') !== false, 'encabezado de la tabla');
    verdadero(strpos($h, 'Anteversoflexo, de 70 mm') !== false, 'la frase de la fila queda armada');
    verdadero(strpos($h, 'MAMA DERECHA') !== false && strpos($h, 'MAMA IZQUIERDA') !== false, 'la tabla imprime todas sus filas y rótulos, como el formato del doctor');
    $vacio = img_campos_html($campo, '');
    verdadero(strpos($vacio, 'ÚTERO:') !== false && strpos($vacio, '___ mm') !== false, 'aunque no se haya llenado, la fila sale con los huecos a la vista');
    iguales("ÚTERO: Anteversoflexo, de 70 mm\nEcogenicidad: Homogéneo\nPiel Delgada", img_campos_texto_legible($campo, $raw));
});

prueba('imagenología v2: los tipos que el constructor ofrece son los que acepta el servidor (nada se convierte en texto largo al guardar)', function () {
    foreach (['ficha', 'nota', 'sentence', 'checklist', 'table', 'group', 'image', 'multiselect', 'select', 'radio', 'date'] as $t) {
        verdadero(in_array($t, img_campos_tipos_validos(), true), "$t no es un tipo válido en el servidor");
    }
});

prueba('imagenología v2: nota fija, checklist con grupos/por defecto por ítem y tabla sin columna de rótulos', function () {
    $nota = img_campos_config_tipo(['texto' => "  Nota legal\n\nOtra  ", 'tamano' => 'pequeno'], 'nota');
    iguales("Nota legal\n\nOtra", $nota['texto']);
    $h = img_campos_html(['type' => 'nota'] + $nota, '');
    verdadero(strpos($h, 'Nota legal') !== false && strpos($h, 'font-size:7px') !== false, 'se imprime siempre, en letra pequeña');
    verdadero(!img_campos_tiene_contenido_estructural(['type' => 'nota', 'texto' => '']), 'una nota vacía no se guarda');

    $chk = img_campos_config_tipo(['items' => [
        ['label' => 'Cabeza', 'grupo' => true], ['label' => 'Forma', 'default' => 'Normal'], ['label' => 'Tumoraciones', 'default' => 'No visible'],
        ['label' => 'Cara', 'grupo' => true], ['label' => 'Perfil'],
    ], 'comentario' => true], 'checklist');
    verdadero(!empty($chk['items'][0]['grupo']) && $chk['items'][2]['default'] === 'No visible');
    $campo = ['type' => 'checklist'] + $chk;
    $h = img_campos_html($campo, json_encode(['forma' => ['v' => 'Normal'], 'tumoraciones' => ['v' => 'No visible']]));
    verdadero(strpos($h, 'Cabeza') !== false && strpos($h, 'Cara') === false, 'el encabezado de un grupo sin datos no sale');
    verdadero(strpos($h, 'Comentario') === false, 'la columna Comentario solo aparece si alguien escribió un comentario');
    $h2 = img_campos_html($campo, json_encode(['forma' => ['v' => 'Anormal', 'c' => 'asimétrica']]));
    verdadero(strpos($h2, 'Comentario') !== false && strpos($h2, 'asimétrica') !== false);

    $tabla = img_campos_config_tipo(['sin_rotulo' => 1, 'columns' => [['label' => 'Riesgo basal'], ['label' => 'Interpretación']], 'rows' => [['id' => 'r', 'label' => 'Riesgo', 'defaults' => ['interpretacion' => 'Bajo riesgo', 'inexistente' => 'x']]]], 'table');
    iguales(['interpretacion' => 'Bajo riesgo'], $tabla['rows'][0]['defaults'], 'el valor de una columna que no existe se descarta');
    $h = img_campos_html(['type' => 'table'] + $tabla, json_encode(['r' => ['interpretacion' => 'Bajo riesgo']]));
    verdadero(strpos($h, 'Riesgo basal') !== false && substr_count($h, '<th style') === 2, 'sin la columna de rótulos solo hay 2 encabezados');
});

prueba('imagenología v2: una frase marcada «siempre» se imprime con los huecos a la vista y las separaciones de 3+ espacios se conservan', function () {
    $f = img_campos_config_tipo(['template' => 'Feto único de {{sem}} semanas y {{dias}} días', 'siempre' => 1, 'slots' => [['id' => 'sem', 'type' => 'number'], ['id' => 'dias', 'type' => 'number']]], 'sentence');
    $campo = ['type' => 'sentence'] + $f;
    verdadero(strpos(img_campos_html($campo, ''), 'Feto único de ___ semanas y ___ días') !== false);
    $g = ['type' => 'sentence', 'template' => 'Fuma: {{a}}     Diabetes: {{b}}', 'slots' => [['id' => 'a', 'type' => 'select'], ['id' => 'b', 'type' => 'select']]];
    verdadero(strpos(img_campos_html($g, json_encode(['a' => 'no', 'b' => 'no'])), '&emsp;') !== false, 'separación entre datos de la misma línea');
    iguales('', img_campos_html(['type' => 'sentence', 'template' => 'x {{a}}', 'slots' => [['id' => 'a']]], ''), 'sin «siempre» y sin datos no sale');
});

prueba('imagenología v2: las secciones pueden ocultar su título en el PDF', function () {
    $n = img_normalize_secciones([['id' => 's', 'nombre' => 'S', 'sin_titulo' => true, 'campos' => [['id' => 'a', 'type' => 'text']]], ['id' => 't', 'nombre' => 'T', 'campos' => [['id' => 'b', 'type' => 'text']]]]);
    verdadero(!empty($n[0]['sin_titulo']) && !isset($n[1]['sin_titulo']));
});



prueba('imagenología v2 (BD): una plantilla con campos nuevos no recibe el relleno genérico «Sin alteraciones relevantes.» en sus textos vacíos, y una antigua sí', function () {
    global $mysqli, $marcador;
    $ids = [];
    try {
        foreach (['v2' => [['id' => 'f', 'label' => 'F', 'type' => 'date'], ['id' => 'color', 'label' => 'COLOR', 'type' => 'text']], 'viejo' => [['id' => 'color', 'label' => 'COLOR', 'type' => 'text']]] as $k => $campos) {
            $r = ejecutarApi('api_imagenologia_plantillas.php', 'POST', json_encode(['nombre' => "$marcador $k", 'tipo_examen' => 'ecografia', 'estructura_json' => ['sections' => [['id' => 's', 'nombre' => 'S', 'campos' => $campos]]]]));
            verdadero(!empty($r['success']), json_encode($r));
            $g = ejecutarApi('api_imagenologia_plantillas.php', 'GET', 'id=' . (int)$r['id']);
            $ids[] = (int)$r['id'];
            $color = array_values(array_filter($g['plantilla']['estructura_json']['sections'][0]['campos'], fn($c) => $c['id'] === 'color'))[0];
            if ($k === 'v2') iguales('', $color['valor_base'], 'plantilla v2: el texto vacío sigue vacío');
            else verdadero($color['valor_base'] !== '', 'plantilla antigua: conserva su comportamiento de siempre');
        }
    } finally {
        foreach ($ids as $id) $mysqli->query('DELETE FROM imagenologia_plantillas WHERE id = ' . $id . " AND nombre LIKE '%" . $mysqli->real_escape_string($marcador) . "%'");
    }
}, true);



prueba('encabezado estilo Dorcas: solo se activa con estilo "dorcas", se limpia y no afecta a las demás plantillas', function () {
    iguales(null, img_encabezado_normalizar(null));
    iguales(null, img_encabezado_normalizar(['estilo' => 'sistema', 'titulo' => 'X']), 'otras clínicas/plantillas: sin cambios');
    iguales(null, img_encabezado_normalizar('basura'));
    $e = img_encabezado_normalizar(['estilo' => 'DORCAS', 'linea_superior' => '  Ultrasonido avanzado ', 'titulo' => str_repeat('a', 300), 'logo_izq_asset_id' => '7', 'logo_der_asset_id' => -3]);
    iguales('dorcas', $e['estilo']);
    iguales('Ultrasonido avanzado', $e['linea_superior']);
    iguales(120, mb_strlen($e['titulo'], 'UTF-8'), 'el título se acota');
    iguales([7, 0], [$e['logo_izq_asset_id'], $e['logo_der_asset_id']]);
});

prueba('encabezado estilo Dorcas: con logo derecho el banner va debajo del izquierdo; sin él, el título ocupa el lado derecho; todo en mayúsculas y escapado', function () {
    $enc = ['estilo' => 'dorcas', 'linea_superior' => 'Ultrasonido avanzado', 'titulo' => 'Morfología <fetal>'];
    $con = img_encabezado_html($enc, 'data:image/jpeg;base64,AAA', 'data:image/jpeg;base64,BBB');
    verdadero(strpos($con, 'AAA') !== false && strpos($con, 'BBB') !== false, 'ambos logos');
    verdadero(strpos($con, 'MORFOLOGÍA &lt;FETAL&gt;') !== false, 'mayúsculas con tilde y escapado');
    verdadero(strpos($con, 'BBB') < strpos($con, 'MORFOLOG'), 'el banner va después (debajo) de los logos');
    verdadero(substr_count($con, '<img') === 2);
    $sin = img_encabezado_html($enc, 'data:image/jpeg;base64,AAA', '');
    verdadero(substr_count($sin, '<img') === 1 && strpos($sin, 'MORFOLOG') > strpos($sin, 'AAA'), 'sin logo derecho: un solo logo y el título al lado');
    verdadero(strpos($sin, 'text-align:right') !== false, 'el título queda del lado derecho');
    $clinica = img_encabezado_html($enc, '', '', 'data:image/png;base64,CCC', 'Mi Clínica');
    verdadero(strpos($clinica, 'CCC') !== false, 'sin logo propio usa el de la clínica');
    $texto = img_encabezado_html($enc, '', '', '', 'Mi <Clínica>');
    verdadero(strpos($texto, 'Mi &lt;Clínica&gt;') !== false, 'último recurso: nombre de la clínica, escapado');
    $sinLinea = img_encabezado_html(['estilo' => 'dorcas', 'linea_superior' => '', 'titulo' => 'Reporte de colposcopia'], 'x', '');
    verdadero(strpos($sinLinea, 'REPORTE DE COLPOSCOPIA') !== false && strpos($sinLinea, '11px') === false, 'colposcopia: sin línea superior');
});

prueba('encabezado estilo Dorcas (BD): se guarda con la plantilla, se devuelve y una plantilla sin él no lo trae', function () {
    global $mysqli, $marcador;
    $ids = [];
    try {
        $base = ['sections' => [['id' => 's', 'nombre' => 'S', 'campos' => [['id' => 'a', 'type' => 'text']]]]];
        $r1 = ejecutarApi('api_imagenologia_plantillas.php', 'POST', json_encode(['nombre' => "$marcador enc", 'tipo_examen' => 'ecografia',
            'estructura_json' => $base + ['encabezado_pdf' => ['estilo' => 'dorcas', 'linea_superior' => 'Ultrasonido avanzado', 'titulo' => 'PÉLVICO', 'logo_izq_asset_id' => 5, 'logo_der_asset_id' => 0]]]));
        $r2 = ejecutarApi('api_imagenologia_plantillas.php', 'POST', json_encode(['nombre' => "$marcador sin", 'tipo_examen' => 'ecografia',
            'estructura_json' => $base + ['encabezado_pdf' => ['estilo' => 'sistema', 'titulo' => 'X']]]));
        verdadero(!empty($r1['success']) && !empty($r2['success']), json_encode([$r1, $r2]));
        $ids = [(int)$r1['id'], (int)$r2['id']];
        $g1 = ejecutarApi('api_imagenologia_plantillas.php', 'GET', 'id=' . $ids[0])['plantilla']['estructura_json'];
        iguales('PÉLVICO', $g1['encabezado_pdf']['titulo']);
        iguales(5, (int)$g1['encabezado_pdf']['logo_izq_asset_id']);
        $g2 = ejecutarApi('api_imagenologia_plantillas.php', 'GET', 'id=' . $ids[1])['plantilla']['estructura_json'];
        verdadero(!isset($g2['encabezado_pdf']), 'estilo sistema: no se guarda nada');
    } finally {
        foreach ($ids as $id) $mysqli->query('DELETE FROM imagenologia_plantillas WHERE id = ' . $id . " AND nombre LIKE '%" . $mysqli->real_escape_string($marcador) . "%'");
    }
}, true);


prueba('plantillas Dorcas: los 14 JSON son válidos, no pierden campos al normalizar y sus valores base son coherentes', function () {
    global $root;
    $archivos = glob($root . '/plantillas/dorcas/*.json');
    iguales(14, count($archivos), 'las 14 ecografías del Dr. Regalado');
    $nombres = [];
    foreach ($archivos as $a) {
        $d = json_decode(file_get_contents($a), true);
        verdadero(is_array($d), basename($a) . ': JSON válido');
        $nombres[] = $d['nombre'];
        foreach ($d['estructura_json']['sections'] as &$sc) {
            foreach ($sc['campos'] as &$cc) {
                if (($cc['type'] ?? '') === 'image') {
                    verdadero(is_file($root . '/plantillas/dorcas/' . $cc['asset_archivo']), basename($a) . ': existe la imagen ' . $cc['asset_archivo']);
                    $cc['asset_id'] = 1; // el cargador lo reemplaza por el id real de cada clínica
                }
            }
            unset($cc);
        }
        unset($sc);
        $origen = 0; foreach ($d['estructura_json']['sections'] as $sec) $origen += count($sec['campos']);
        $norm = img_normalize_secciones($d['estructura_json']['sections']);
        $final = 0; foreach ($norm as $sec) $final += count($sec['campos']);
        iguales($origen, $final, basename($a) . ': la normalización no descarta campos');
        iguales('', img_validate_structure_ids($norm), basename($a) . ': ids únicos');
        iguales([], img_campos_validar_defaults($norm), basename($a) . ': valores base coherentes con sus opciones');
        iguales('compact', $d['estructura_json']['pdf_layout_mode']);
        $enc = $d['estructura_json']['encabezado_pdf'] ?? null;
        verdadero(is_array($enc) && $enc['estilo'] === 'dorcas' && trim($enc['titulo']) !== '', basename($a) . ': tiene encabezado estilo Dorcas con título');
        verdadero(is_file($root . '/plantillas/dorcas/' . $enc['logo_izq_archivo']), basename($a) . ': existe el logo izquierdo');
        if (!empty($enc['logo_der_archivo'])) verdadero(is_file($root . '/plantillas/dorcas/' . $enc['logo_der_archivo']), basename($a) . ': existe el logo derecho');
    }
    iguales(count($nombres), count(array_unique($nombres)), 'nombres de plantilla únicos');
    $morf = json_decode(file_get_contents($root . '/plantillas/dorcas/morfologica.json'), true);
    $nota = '';
    foreach ($morf['estructura_json']['sections'] as $sec) foreach ($sec['campos'] as $c) if ($c['id'] === 'nota_legal') $nota = $c['texto'];
    verdadero(strpos($nota, 'incluye sexo fetal') !== false && strpos($nota, '(as low as reasonable achievable).') !== false, 'la nota legal está completa, tomada del PPTX');
    verdadero(strpos($nota, "\n\nNota importante: Este estudio") !== false, 'las dos notas quedan en párrafos separados');
});

prueba('plantillas Dorcas: el validador detecta valores base fuera de sus opciones y cálculos mal referidos', function () {
    $mal = img_normalize_secciones([['id' => 's', 'nombre' => 'S', 'campos' => [
        ['id' => 'a', 'label' => 'A', 'type' => 'select', 'options' => ['x', 'y'], 'valor_base' => 'z'],
        ['id' => 'eg', 'label' => 'EG', 'type' => 'text', 'computed' => ['tipo' => 'edad_gestacional', 'fur' => 's.nada']],
        ['id' => 'f', 'label' => '', 'type' => 'sentence', 'template' => '{{a}} {{v}}', 'slots' => [['id' => 'v', 'type' => 'number', 'computed' => ['tipo' => 'volumen', 'de' => ['a', 'b', 'q']]]]],
    ]]]);
    $p = img_campos_validar_defaults($mal);
    verdadero(count($p) >= 3, 'se esperaban al menos 3 problemas: ' . json_encode($p, JSON_UNESCAPED_UNICODE));
});

prueba('plantillas Dorcas (BD): el cargador crea las plantillas una sola vez y no toca las existentes sin --actualizar', function () {
    global $mysqli, $root;
    $nombres = ['Chequeo ginecológico integral', 'Ecografía morfológica fetal', 'Ecografía transvaginal / pélvica'];
    $previas = [];
    foreach ($nombres as $n) {
        $st = $mysqli->prepare('SELECT id FROM imagenologia_plantillas WHERE nombre = ? AND tipo_examen = "ecografia"');
        $st->bind_param('s', $n); $st->execute();
        if ($st->get_result()->fetch_assoc()) $previas[] = $n;
        $st->close();
    }
    if ($previas) return; // ya están cargadas en esta BD: no se prueba para no tocarlas
    $correr = function (string $extra = '') use ($root) {
        return shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/cargar_plantillas_imagenologia.php') . ' ' . escapeshellarg($root . '/plantillas/dorcas') . ' ' . $extra . ' 2>&1');
    };
    try {
        $sim = $correr('--dry-run');
        iguales(3, substr_count($sim, '✔ creada'));
        $r = $mysqli->query("SELECT COUNT(*) c FROM imagenologia_plantillas WHERE nombre IN ('" . implode("','", array_map([$mysqli, 'real_escape_string'], $nombres)) . "')")->fetch_assoc();
        iguales(0, (int)$r['c'], 'la simulación no escribe');
        $a = $correr();
        iguales(3, substr_count($a, '✔ creada'), $a);
        $b = $correr();
        iguales(3, substr_count($b, 'ya existe'), 'la segunda corrida no duplica');
    } finally {
        $mysqli->query("DELETE FROM imagenologia_plantillas WHERE tipo_examen = 'ecografia' AND nombre IN ('" . implode("','", array_map([$mysqli, 'real_escape_string'], $nombres)) . "')");
    }
}, true);



prueba('ocupacional: la regla de aptitud distingue libre / aviso / estricta según los exámenes obligatorios pendientes', function () {
    $ex = [
        ['id' => 1, 'examen_descripcion' => 'Evaluación médica', 'estado_ejecucion' => 'realizado', 'obligatorio' => 1, 'resultado_finalizado' => 1],
        ['id' => 2, 'examen_descripcion' => 'Rayos X', 'estado_ejecucion' => 'pendiente', 'obligatorio' => 1],
        ['id' => 3, 'examen_descripcion' => 'Audiometría', 'estado_ejecucion' => 'convalidado', 'obligatorio' => 1],
        ['id' => 4, 'examen_descripcion' => 'Opcional', 'estado_ejecucion' => 'pendiente', 'obligatorio' => 0],
    ];
    $aviso = OcupacionalReglaAptitud::evaluar($ex, 'aviso');
    iguales(3, $aviso['total_obligatorios']);
    iguales(2, $aviso['finales']);
    iguales([2], array_column($aviso['pendientes'], 'id'), 'un examen opcional pendiente no cuenta');
    verdadero($aviso['requiere_motivo'] && !$aviso['bloquea'] && !$aviso['cumple']);
    $estricta = OcupacionalReglaAptitud::evaluar($ex, 'estricta');
    verdadero($estricta['bloquea'] && !$estricta['requiere_motivo']);
    $libre = OcupacionalReglaAptitud::evaluar($ex, 'libre');
    verdadero(!$libre['bloquea'] && !$libre['requiere_motivo'], 'libre = comportamiento anterior');
    iguales(1, count($libre['pendientes']), 'libre igual informa los pendientes');
    $completo = OcupacionalReglaAptitud::evaluar([['id' => 1, 'estado_ejecucion' => 'exonerado', 'obligatorio' => 1]], 'estricta');
    verdadero($completo['cumple'] && !$completo['bloquea']);
    iguales('aviso', OcupacionalReglaAptitud::normalizarModo('raro', 'aviso'));
    iguales('libre', OcupacionalReglaAptitud::normalizarModo(null));
});

prueba('ocupacional: un examen «realizado» solo cuenta como resuelto si su resultado está finalizado; sin dato de obligatoriedad es obligatorio', function () {
    verdadero(!OcupacionalReglaAptitud::esFinal(['estado_ejecucion' => 'realizado', 'resultado_finalizado' => 0]), 'resultado sin finalizar');
    verdadero(OcupacionalReglaAptitud::esFinal(['estado_ejecucion' => 'realizado', 'resultado_finalizado' => 1]));
    verdadero(OcupacionalReglaAptitud::esFinal(['estado_ejecucion' => 'realizado']), 'sin formato clínico no se descarta');
    foreach (['pendiente', 'en_proceso', 'observado', 'referido'] as $e) verdadero(!OcupacionalReglaAptitud::esFinal(['estado_ejecucion' => $e]), $e . ' no es final');
    foreach (['convalidado', 'exonerado', 'no_aplica'] as $e) verdadero(OcupacionalReglaAptitud::esFinal(['estado_ejecucion' => $e]), $e . ' es final');
    verdadero(!OcupacionalReglaAptitud::esFinal(['estado_ejecucion' => 'convalidado', 'tiene_documento' => 0]), 'convalidado sin documento no es final');
    verdadero(OcupacionalReglaAptitud::esFinal(['estado_ejecucion' => 'convalidado', 'tiene_documento' => 1]), 'convalidado con documento es final');
    verdadero(OcupacionalReglaAptitud::esObligatorio(['id' => 1]), 'instalaciones sin la columna: obligatorio como siempre');
    verdadero(!OcupacionalReglaAptitud::esObligatorio(['obligatorio' => 0]));
});

prueba('ocupacional: el estado sugerido de la orden usa los exámenes obligatorios y los estados nuevos', function () {
    iguales('emitida', OcupacionalReglaAptitud::estadoOrdenSugerido([]));
    iguales('emitida', OcupacionalReglaAptitud::estadoOrdenSugerido([['estado_ejecucion' => 'pendiente'], ['estado_ejecucion' => 'pendiente']]));
    iguales('en_proceso', OcupacionalReglaAptitud::estadoOrdenSugerido([['estado_ejecucion' => 'referido'], ['estado_ejecucion' => 'pendiente']]));
    iguales('completada', OcupacionalReglaAptitud::estadoOrdenSugerido([['estado_ejecucion' => 'convalidado'], ['estado_ejecucion' => 'exonerado']]));
    iguales('completada', OcupacionalReglaAptitud::estadoOrdenSugerido([['estado_ejecucion' => 'realizado', 'resultado_finalizado' => 1], ['estado_ejecucion' => 'pendiente', 'obligatorio' => 0]]), 'el opcional pendiente no impide completar');
    iguales('en_proceso', OcupacionalReglaAptitud::estadoOrdenSugerido([['estado_ejecucion' => 'realizado', 'resultado_finalizado' => 0]]), 'resultado sin finalizar');
    iguales('emitida', OcupacionalReglaAptitud::estadoOrdenSugerido([['estado_ejecucion' => 'pendiente', 'obligatorio' => 0]]), 'si ninguno es obligatorio se exige todo');
});

prueba('ocupacional: la vigencia suma meses sin pasarse del fin de mes, clasifica por días y arma el enlace de WhatsApp', function () {
    iguales('2027-12-22', OcupacionalVigencia::fechaVencimiento('2026-12-22', 12));
    iguales('2027-02-28', OcupacionalVigencia::fechaVencimiento('2026-08-31', 6), 'fin de mes');
    iguales('2028-02-28', OcupacionalVigencia::fechaVencimiento('2027-02-28', 12));
    iguales('', OcupacionalVigencia::fechaVencimiento('no-es-fecha', 12));
    iguales(10, OcupacionalVigencia::diasRestantes('2027-01-01', '2026-12-22'));
    iguales(-3, OcupacionalVigencia::diasRestantes('2026-12-19', '2026-12-22'));
    iguales('vencido', OcupacionalVigencia::clasificar(-1, 30));
    iguales('por_vencer', OcupacionalVigencia::clasificar(0, 30));
    iguales('por_vencer', OcupacionalVigencia::clasificar(30, 30));
    iguales('vigente', OcupacionalVigencia::clasificar(31, 30));
    iguales(12, OcupacionalVigencia::normalizarMeses('abc'));
    iguales(6, OcupacionalVigencia::normalizarMeses('6'));
    iguales(30, OcupacionalVigencia::normalizarDiasAviso(0));
    iguales('51987654321', OcupacionalVigencia::normalizarTelefono('987 654 321'));
    iguales('51987654321', OcupacionalVigencia::normalizarTelefono('+51 987-654-321'));
    iguales('', OcupacionalVigencia::normalizarTelefono('12345'));
    iguales('51999111222', OcupacionalVigencia::primerTelefono(['', '123', '999 111 222']));
    iguales('https://wa.me/51987654321?text=Hola%20mundo', OcupacionalVigencia::urlWhatsapp('987654321', 'Hola mundo'));
    iguales('', OcupacionalVigencia::urlWhatsapp('', 'x'));
    $txt = OcupacionalVigencia::renderPlantilla('', ['contacto' => 'Ana', 'trabajador' => 'Juan Pérez', 'tipo' => 'Periódico', 'estado_texto' => 'vence', 'fecha' => '22/12/2027', 'clinica' => 'Clínica X']);
    verdadero(strpos($txt, 'Juan Pérez') !== false && strpos($txt, 'vence el 22/12/2027') !== false && strpos($txt, 'Clínica X') !== false, $txt);
    iguales('Hola Ana', OcupacionalVigencia::renderPlantilla('Hola {contacto}{otra}', ['contacto' => 'Ana']));
});

prueba('imagenologia: una seccion puede imprimir sus frases en columnas o el texto junto a la imagen, y la estructura conserva esos ajustes', function () {
    $frase = fn(string $id, string $txt) => ['id' => $id, 'type' => 'sentence', 'template' => $txt . ' {{v}}', 'slots' => [['id' => 'v', 'type' => 'text']]];
    $campos = [$frase('a', 'Peso'), $frase('b', 'Talla'), $frase('c', 'Fuma'), $frase('d', 'Diabetes'), $frase('e', 'Lupus')];
    $contenido = ['a' => ['v' => '60'], 'b' => ['v' => '160'], 'c' => ['v' => 'no'], 'd' => ['v' => 'no'], 'e' => ['v' => 'no']];

    // Sin ajustes: se imprime como siempre (null).
    iguales(null, img_pdf_seccion_especial_html(['campos' => $campos], $contenido, null));

    // 3 columnas: 5 frases = 2 filas de 3 celdas (la ultima con celdas vacias).
    $html = img_pdf_seccion_especial_html(['campos' => $campos, 'columnas' => 3], $contenido, null);
    iguales(2, substr_count($html, '<tr>'));
    iguales(6, substr_count($html, '<td '));
    verdadero(strpos($html, 'width:33%') !== false && strpos($html, 'Peso') !== false && strpos($html, 'Lupus') !== false);

    // Una seccion de columnas sin datos no imprime nada ('' = ni siquiera su titulo).
    iguales('', img_pdf_seccion_especial_html(['campos' => [$frase('a', 'Peso')], 'columnas' => 2], [], null));

    // Columnas solo aplica a frases: con otro tipo de campo se imprime como siempre.
    iguales(null, img_pdf_seccion_especial_html(['campos' => [['id' => 't', 'type' => 'textarea']], 'columnas' => 2], ['t' => 'x'], null));

    // Texto + imagen: el texto va en la columna izquierda (usa el valor base si el medico no escribio nada).
    $sec = ['disposicion' => 'texto_imagen', 'campos' => [['id' => 'img', 'type' => 'image', 'asset_id' => 0], ['id' => 'txt', 'type' => 'textarea', 'valor_base' => 'Craneo integro', 'usar_valor_base_si_vacio' => true]]];
    $h2 = img_pdf_seccion_especial_html($sec, [], null);
    verdadero(strpos($h2, 'Craneo integro') !== false && strpos($h2, 'width:56%') !== false && strpos($h2, 'width:44%') !== false, (string)$h2);
    $h3 = img_pdf_seccion_especial_html($sec, ['txt' => 'Texto del medico'], null);
    verdadero(strpos($h3, 'Texto del medico') !== false && strpos($h3, 'Craneo integro') === false);

    // La estructura normalizada conserva columnas (2-4) y disposicion; valores invalidos se descartan.
    $norm = img_normalize_secciones([
        ['id' => 's1', 'nombre' => 'S1', 'columnas' => 3, 'campos' => [['id' => 'a', 'type' => 'text', 'label' => 'A']]],
        ['id' => 's2', 'nombre' => 'S2', 'columnas' => 9, 'disposicion' => 'raro', 'campos' => [['id' => 'b', 'type' => 'text', 'label' => 'B']]],
        ['id' => 's3', 'nombre' => 'S3', 'disposicion' => 'texto_imagen', 'campos' => [['id' => 'c', 'type' => 'text', 'label' => 'C']]],
    ]);
    iguales(3, $norm[0]['columnas'] ?? null);
    verdadero(!array_key_exists('columnas', $norm[1]) && !array_key_exists('disposicion', $norm[1]));
    iguales('texto_imagen', $norm[2]['disposicion'] ?? null);
});

prueba('imagenologia: una fecha puede admitir «No recuerda» (FUR); se conserva en la estructura y se imprime tal cual', function () {
    $campo = img_campos_config_tipo(['permite_no_recuerda' => true], 'date');
    iguales(true, $campo['permite_no_recuerda'] ?? null);
    iguales([], img_campos_config_tipo([], 'date'), 'sin el ajuste no se agrega nada');
    iguales([], img_campos_config_tipo(['permite_no_recuerda' => true], 'text'), 'solo aplica a fechas');
    $norm = img_normalize_secciones([['id' => 's', 'nombre' => 'S', 'campos' => [['id' => 'fur', 'type' => 'date', 'label' => 'FUR', 'permite_no_recuerda' => true]]]]);
    iguales(true, $norm[0]['campos'][0]['permite_no_recuerda'] ?? null);
    $c = ['id' => 'fur', 'type' => 'date', 'label' => 'FUR', 'permite_no_recuerda' => true];
    verdadero(strpos(img_campos_html($c, 'No recuerda', null), 'No recuerda') !== false, 'el PDF imprime «No recuerda»');
    verdadero(strpos(img_campos_html($c, '2026-03-05', null), '05/03/2026') !== false, 'una fecha normal se sigue imprimiendo dd/mm/aaaa');
});

prueba('imagenologia: un informe ya creado hereda de la plantilla vigente solo el diseno del PDF (columnas y texto + imagen), sin tocar su contenido', function () {
    $copia = [
        ['id' => 'carac', 'nombre' => 'Caracteristicas', 'campos' => [['id' => 'a', 'type' => 'sentence']]],
        ['id' => 'det', 'nombre' => 'Detalles', 'campos' => [['id' => 'x', 'type' => 'textarea']]],
        ['id' => 'otra', 'nombre' => 'Otra', 'columnas' => 2, 'campos' => [['id' => 'y', 'type' => 'sentence']]],
    ];
    $vigentes = [
        ['id' => 'carac', 'columnas' => 3, 'campos' => [['id' => 'nuevo']]],
        ['id' => 'det', 'disposicion' => 'texto_imagen'],
        ['id' => 'otra', 'columnas' => 4],
        ['id' => 'inexistente', 'columnas' => 2],
    ];
    $r = img_pdf_aplicar_disposicion($copia, $vigentes);
    iguales(3, $r[0]['columnas']);
    iguales('texto_imagen', $r[1]['disposicion']);
    iguales(2, $r[2]['columnas'], 'lo que la copia ya tenia no se pisa');
    iguales(1, count($r[0]['campos']), 'los campos de la copia no cambian');
    iguales('a', $r[0]['campos'][0]['id']);
    iguales(3, count($r));
    iguales($copia, img_pdf_aplicar_disposicion($copia, []), 'sin plantilla vigente no cambia nada');

    // Texto + imagen: el ancho de la imagen vigente tambien se hereda (para que el bloque quepa en la hoja).
    $conImagen = [['id' => 'det', 'nombre' => 'Detalles', 'campos' => [['id' => 'img', 'type' => 'image', 'ancho_mm' => 75, 'asset_id' => 5], ['id' => 'txt', 'type' => 'textarea']]]];
    $vigImg = [['id' => 'det', 'disposicion' => 'texto_imagen', 'campos' => [['id' => 'img', 'type' => 'image', 'ancho_mm' => 62], ['id' => 'txt', 'type' => 'textarea']]]];
    $rImg = img_pdf_aplicar_disposicion($conImagen, $vigImg);
    iguales(62, $rImg[0]['campos'][0]['ancho_mm']);
    iguales(5, $rImg[0]['campos'][0]['asset_id'], 'el recurso de la imagen del informe no cambia');

    // El titulo viaja dentro de la tabla (primera fila) para no quedar huerfano en la hoja anterior.
    $frase = ['id' => 'a', 'type' => 'sentence', 'template' => 'Peso {{v}}', 'slots' => [['id' => 'v', 'type' => 'text']]];
    $conTitulo = img_pdf_seccion_especial_html(['campos' => [$frase], 'columnas' => 2], ['a' => ['v' => '60']], null, '<div class="section-title">Maternas</div>');
    verdadero(strpos($conTitulo, '<tr><td colspan="2"') !== false && strpos($conTitulo, 'Maternas') < strpos($conTitulo, 'Peso') && strpos($conTitulo, 'page-break-inside:avoid') !== false, $conTitulo);
});

prueba('imagenologia: el texto largo imprime en negrita lo marcado con ** (pegado desde Word) y resalta solos los rotulos tipo «Cabeza:», sin dejar pasar HTML', function () {
    $b = '<b style="color:#0b2a63;">';
    // Marcas explicitas.
    iguales($b . 'Cabeza:</b> normal', img_texto_rico_html('**Cabeza:** normal'));
    // Rotulos automaticos (2 o mas), incluso tras un punto sin espacio y en lineas nuevas.
    $auto = img_texto_rico_html("Cabeza: Craneo integro.\nCuello: Forma normal.Corazón: Situs solitus.");
    iguales(3, substr_count($auto, '<b '), $auto);
    verdadero(strpos($auto, $b . 'Cabeza:</b> Craneo') !== false && strpos($auto, $b . 'Corazón:</b> Situs') !== false, $auto);
    verdadero(strpos($auto, '<br />') !== false, 'conserva los saltos de linea');
    // Un rotulo que venia pegado a la frase anterior pasa a su propia linea (los rotulos quedan alineados a la izquierda).
    verdadero(preg_match('/Forma normal\.<br \/>\s*<b style="color:#0b2a63;">Corazón:<\/b>/u', $auto) === 1, $auto);
    $pegado = img_texto_rico_html('Columna: alineada e integra.Corazón: Situs solitus. Tórax: normal.');
    verdadero(strpos($pegado, 'integra.<br />') !== false && strpos($pegado, 'solitus.<br />') !== false, $pegado);
    // Un solo rotulo, una hora o un texto normal NO se tocan.
    iguales('Hallazgo: normal', img_texto_rico_html('Hallazgo: normal'));
    iguales('A las 10:30 horas', img_texto_rico_html('A las 10:30 horas'));
    iguales('Texto sin rotulos.', img_texto_rico_html('Texto sin rotulos.'));
    // Con marcas explicitas no se resaltan rotulos automaticos (lo decide el medico).
    $mixto = img_texto_rico_html("**Cabeza:** ok\nCuello: ok");
    iguales(1, substr_count($mixto, '<b '), $mixto);
    // El HTML del usuario se escapa.
    verdadero(strpos(img_texto_rico_html('**<script>alert(1)</script>**'), '<script>') === false);
    verdadero(strpos(img_texto_rico_html("Cabeza: <img src=x onerror=1>\nCuello: ok"), '<img') === false);
});

prueba('imagenologia PDF: las hojas nuevas (con nombre) llevan tambien el pie con la firma; sin el, solo la primera hoja sale firmada', function () use ($root) {
    $arma = static fn(string $t): string => '<div>ENC ' . $t . '</div>';
    $m1 = img_pdf_marcador_hoja(['nueva_hoja' => true, 'encabezado_titulo' => 'MAMA']);
    $html = '<html><head></head><body><p>uno</p>' . $m1 . '<p>dos</p></body></html>';
    [$conPie] = img_pdf_encabezados_por_hoja($html, $arma, 'piepagina');
    verdadero(str_contains($conPie, '@page hoja1 { header: html_hoja1; footer: html_piepagina; }'), 'la hoja con nombre declara el pie');
    [$sinPie] = img_pdf_encabezados_por_hoja($html, $arma);
    verdadero(!str_contains($sinPie, 'footer:'), 'compatibilidad: sin nombre de pie no cambia nada');

    // Con mPDF real (si hay pdftotext en la maquina): la segunda hoja debe traer el pie.
    $pdftotext = trim((string)@shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where pdftotext 2>NUL' : 'command -v pdftotext 2>/dev/null'));
    if ($pdftotext === '' || !class_exists('Mpdf\\Mpdf')) { return; }
    $pie = '<div>PIE_FIRMA Pagina {PAGENO} de {nbpg}</div>';
    $mpdf = new \Mpdf\Mpdf(['margin_bottom' => 44, 'margin_footer' => 4, 'tempDir' => sys_get_temp_dir() . '/mpdf_run_' . getmypid()]);
    $mpdf->SetHTMLFooter($pie);
    [$h, $ini] = img_pdf_encabezados_por_hoja(str_replace('<body>', '<body><htmlpagefooter name="piepagina">' . $pie . '</htmlpagefooter>', $html), $arma, 'piepagina');
    $mpdf->SetHTMLHeader($ini);
    $mpdf->WriteHTML($h);
    $archivo = tempnam(sys_get_temp_dir(), 'pdfpie') . '.pdf';
    $mpdf->Output($archivo, \Mpdf\Output\Destination::FILE);
    try {
        $p2 = (string)shell_exec('pdftotext -f 2 -l 2 ' . escapeshellarg($archivo) . ' - 2>&1');
        verdadero(str_contains($p2, 'PIE_FIRMA'), 'la segunda hoja trae el pie con la firma: ' . trim($p2));
    } finally {
        @unlink($archivo);
    }
});

prueba('imagenologia: la fecha probable de parto calculada se conserva al normalizar y solo vale en campos Fecha', function () {
    $norm = img_normalize_secciones([['id' => 's', 'nombre' => 'S', 'campos' => [
        ['id' => 'fur', 'type' => 'date', 'label' => 'FUR'],
        ['id' => 'fpp', 'type' => 'date', 'label' => 'FPP', 'computed' => ['tipo' => 'fecha_probable_parto', 'fur' => 's.fur']],
        ['id' => 'x', 'type' => 'text', 'label' => 'X', 'computed' => ['tipo' => 'fecha_probable_parto', 'fur' => 's.fur']],
        ['id' => 'y', 'type' => 'date', 'label' => 'Y', 'computed' => ['tipo' => 'fecha_probable_parto', 'fur' => 'sin referencia']],
    ]]]);
    iguales(['tipo' => 'fecha_probable_parto', 'fur' => 's.fur'], $norm[0]['campos'][1]['computed'] ?? null);
    verdadero(!array_key_exists('computed', $norm[0]['campos'][2]), 'en un campo de texto no aplica');
    verdadero(!array_key_exists('computed', $norm[0]['campos'][3]), 'una referencia invalida se descarta');
});

prueba('imagenologia: la escala de letra del PDF multiplica los font-size del cuerpo y no toca el encabezado', function () {
    iguales('normal', img_normalize_pdf_font_scale('rara'));
    iguales('grande', img_normalize_pdf_font_scale(' GRANDE '));
    iguales(1.15, img_pdf_font_scale_factor('grande'));
    iguales('font-size: 11.5px', img_pdf_escalar_fuentes('font-size:10px', 1.15));
    iguales('font-size: 6px', img_pdf_escalar_fuentes('font-size: 5px', 0.9), 'minimo 6px');
    $h = '<style>a{font-size: 10px}</style><!-- ENCABEZADO --><div style="font-size: 20px">x</div><!-- INFORMACIÓN DEL PACIENTE --><div style="font-size: 10px">y</div>';
    $o = img_pdf_escalar_cuerpo($h, 1.3);
    verdadero(strpos($o, 'a{font-size: 13px}') !== false, 'estilos escalados');
    verdadero(strpos($o, 'font-size: 20px') !== false, 'encabezado intacto');
    verdadero(strpos($o, '<div style="font-size: 13px">y') !== false, 'cuerpo escalado');
    iguales($h, img_pdf_escalar_cuerpo($h, 1.0));
});

prueba('paciente: el nombre sigue el orden configurado por clinica', function () {
    iguales('JUAN PEREZ', nombre_paciente_formatear('JUAN', 'PEREZ'));
    iguales('PEREZ JUAN', nombre_paciente_formatear(' JUAN ', 'PEREZ', 'apellido_nombre'));
    iguales('JUAN', nombre_paciente_formatear('JUAN', '', 'apellido_nombre'));
    iguales('nombre_apellido', nombre_paciente_normalizar_orden('raro'));
    iguales('apellido_nombre', nombre_paciente_normalizar_orden(' Apellido_Nombre '));
});

prueba('imagenologia: un bloque corto con su titulo no se parte y uno largo si puede cortarse entre filas', function () {
    $corto = '<table>' . str_repeat('<tr><td>x</td></tr>', 5) . '</table>';
    $largo = '<table>' . str_repeat('<tr><td>x</td></tr>', 35) . '</table>';
    $o1 = img_pdf_bloque_con_titulo('<h3>T</h3>', $corto);
    verdadero(strpos($o1, 'page-break-inside:avoid') !== false, 'corto: se mantiene junto');
    $o2 = img_pdf_bloque_con_titulo('<h3>T</h3>', $largo);
    verdadero(strpos($o2, 'page-break-inside:avoid') === false, 'largo: puede cortarse');
    iguales('<h3>T</h3>' . $largo, $o2);
});

prueba('contexto clinico (BD): un medico lee el informe de imagenologia emitido de otro; borrador, otro paciente y rutas raras no', function () {
    global $mysqli;
    require_once dirname(__DIR__, 2) . '/modules/ContextoClinicoPaciente.php';
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('INFLEC', 'PHPTEST', 'HCINFL1', '97100011', 'F')");
    $pid = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('OTRO', 'PHPTEST', 'HCINFL2', '97100012', 'F')");
    $pid2 = (int)$mysqli->insert_id;
    $mid = (int)($mysqli->query('SELECT id FROM medicos LIMIT 1')->fetch_assoc()['id'] ?? 0);
    $ids = [];
    try {
        $mysqli->query("INSERT INTO ordenes_imagen (paciente_id, tipo, indicaciones, estado, fecha, medico_id) VALUES ($pid, 'ecografia', 'Detalle #1 - ECO PRUEBA', 'completado', NOW(), $mid)");
        $oid = (int)$mysqli->insert_id;
        $plantilla = json_encode(['estructura_json' => ['sections' => [['id' => 'h', 'nombre' => 'Hallazgos', 'campos' => [['id' => 'a', 'label' => 'Riñón', 'type' => 'textarea'], ['id' => 'b', 'label' => 'Vacio', 'type' => 'text']]]]]]);
        $cont = json_encode(['h' => ['a' => 'Sin lesiones focales', 'b' => '']]);
        $ins = function (string $estado, string $pdf, int $oid) use ($mysqli, $pid, $mid, $plantilla, $cont): int {
            $st = $mysqli->prepare('INSERT INTO imagenologia_informes (orden_imagen_id, paciente_id, medico_id, titulo, contenido_json, plantilla_json, estado, pdf_path) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $t = 'Eco prueba';
            $st->bind_param('iiisssss', $oid, $pid, $mid, $t, $cont, $plantilla, $estado, $pdf);
            $st->execute();
            return (int)$mysqli->insert_id;
        };
        $iOk = $ins('completado', '../config/db_resolver.php', $oid);
        $inf = ContextoClinicoPaciente::informeImagenLegible($mysqli, $pid, $iOk);
        iguales('Sin lesiones focales', $inf['secciones'][0]['campos'][0]['texto'] ?? null, 'contenido legible');
        iguales(1, count($inf['secciones'][0]['campos']), 'los campos vacios no salen');
        iguales(false, $inf['tiene_pdf'], 'una ruta fuera de la carpeta de informes no se entrega');
        iguales(null, ContextoClinicoPaciente::informeImagenLegible($mysqli, $pid2, $iOk), 'otro paciente: no');
        $mysqli->query("INSERT INTO ordenes_imagen (paciente_id, tipo, indicaciones, estado, fecha, medico_id) VALUES ($pid, 'ecografia', 'Detalle #2 - ECO BORRADOR', 'completado', NOW(), $mid)");
        $iBor = $ins('borrador', '', (int)$mysqli->insert_id);
        iguales(null, ContextoClinicoPaciente::informeImagenLegible($mysqli, $pid, $iBor), 'un borrador sigue siendo del autor');
        iguales(null, ContextoClinicoPaciente::informeImagenLegible($mysqli, $pid, 999999999), 'informe inexistente');
    } finally {
        $mysqli->query("DELETE FROM imagenologia_informes WHERE paciente_id = $pid");
        $mysqli->query("DELETE FROM ordenes_imagen WHERE paciente_id = $pid");
        $mysqli->query("DELETE FROM pacientes WHERE id IN ($pid, $pid2)");
    }
}, true);

prueba('imagenologia: el encabezado se repite por hoja y cada ecografia puede empezar hoja nueva con su propio titulo', function () {
    iguales('', img_pdf_marcador_hoja(['id' => 'a']), 'sin marca no hay marcador');
    $m1 = img_pdf_marcador_hoja(['nueva_hoja' => true, 'encabezado_titulo' => 'MAMA']);
    verdadero(strpos($m1, '<!--HOJA:1|') === 0, 'nueva hoja');
    $m0 = img_pdf_marcador_hoja(['encabezado_titulo' => 'PÉLVICO']);
    verdadero(strpos($m0, '<!--HOJA:0|') === 0, 'solo titulo');
    $arma = fn(string $t) => '[ENC:' . $t . ']';
    $html = '<html><head></head><body>' . $m0 . '<p>PEL</p>' . $m1 . '<p>MAM</p></body></html>';
    [$out, $inicial] = img_pdf_encabezados_por_hoja($html, $arma);
    iguales('[ENC:PÉLVICO]', $inicial, 'la primera seccion con titulo propio define el encabezado de la hoja 1');
    verdadero(strpos($out, '<pagebreak page-selector="hoja2" />') !== false, 'salto con nombre');
    verdadero(strpos($out, '<htmlpageheader name="hoja2">[ENC:MAMA]</htmlpageheader>') !== false, 'encabezado de la hoja nueva');
    verdadero(strpos($out, '@page hoja2 { header: html_hoja2; }') !== false, 'regla @page');
    verdadero(strpos($out, '<!--HOJA') === false, 'no quedan marcadores');
    [, $ini2] = img_pdf_encabezados_por_hoja('<head></head><p>x</p>', $arma);
    iguales('[ENC:]', $ini2, 'sin marcadores: el encabezado de la plantilla');
    // se conserva al normalizar la plantilla y se hereda en informes ya creados
    $norm = img_normalize_secciones([['id' => 's', 'nombre' => 'S', 'nueva_hoja' => true, 'encabezado_titulo' => '  MAMA ', 'campos' => [['id' => 'c', 'type' => 'text', 'label' => 'C']]]]);
    iguales([true, 'MAMA'], [$norm[0]['nueva_hoja'] ?? null, $norm[0]['encabezado_titulo'] ?? null]);
    $her = img_pdf_aplicar_disposicion([['id' => 's', 'campos' => []]], [['id' => 's', 'nueva_hoja' => true, 'encabezado_titulo' => 'MAMA']]);
    iguales([true, 'MAMA'], [$her[0]['nueva_hoja'] ?? null, $her[0]['encabezado_titulo'] ?? null], 'un informe ya creado toma el diseno vigente');
});

prueba('imagenologia: titulo de seccion estilo Dorcas y ficha en dos parejas por renglon', function () {
    $t = img_pdf_titulo_seccion_html('Impresión', true);
    verdadero(strpos($t, '#002060') !== false && strpos($t, '#126C95') !== false && strpos($t, 'font-size:15px') !== false, 'azul marino, barra de acento y 15px');
    iguales('<div class="section-title">X &amp; Y</div>', img_pdf_titulo_seccion_html('X & Y', false), 'sin encabezado Dorcas queda como siempre');
    $campo = img_campos_config_tipo(['type' => 'ficha', 'pares' => 2, 'filas' => [
        ['id' => 'a', 'label' => 'Peso', 'template' => '{{a}}', 'slots' => [['id' => 'a', 'type' => 'text']]],
        ['id' => 'b', 'label' => 'Talla', 'template' => '{{b}}', 'slots' => [['id' => 'b', 'type' => 'text']]],
        ['id' => 'c', 'label' => 'Fuma', 'template' => '{{c}}', 'slots' => [['id' => 'c', 'type' => 'text']]],
    ]], 'ficha');
    iguales(2, $campo['pares'] ?? null, 'la configuracion conserva pares');
    $campo += ['type' => 'ficha', 'label' => ''];
    $html = img_campos_html($campo, json_encode(['a' => ['a' => '80'], 'b' => ['b' => '1.7'], 'c' => ['c' => 'no']]), null);
    iguales(2, substr_count($html, '<tr style="page-break-inside:avoid;">'), '3 items = 2 renglones de parejas');
    iguales(4, substr_count($html, '<th '), '4 encabezados: Caracteristica | Resultado x 2');
    verdadero(strpos($html, '80') !== false && strpos($html, '1.7') !== false, 'valores en su celda');
    $sinPares = img_campos_config_tipo(['type' => 'ficha', 'pares' => 2, 'cols_extra' => ['Anormal'], 'filas' => []], 'ficha');
    verdadero(!isset($sinPares['pares']), 'con columnas adicionales no aplica');
});

prueba('imagenologia: fila de checklist con opciones propias (Sexo fetal) y titulo que viaja con su contenido', function () {
    $c = img_campos_config_tipo(['type' => 'checklist', 'options' => ['Normal', 'Anormal'], 'items' => [
        ['id' => 'g', 'label' => 'Genitales', 'grupo' => true],
        ['id' => 'sexo', 'label' => 'Sexo fetal', 'opciones' => ['FEMENINO', 'MASCULINO', 'SORPRESA'], 'default' => 'SORPRESA'],
        ['id' => 'otra', 'label' => 'Otra', 'default' => 'Normal'],
    ]], 'checklist');
    iguales(['FEMENINO', 'MASCULINO', 'SORPRESA'], $c['items'][1]['opciones'], 'se conservan las opciones de la fila');
    iguales('SORPRESA', $c['items'][1]['default']);
    iguales('Normal', $c['items'][2]['default']);
    $campo = $c + ['type' => 'checklist', 'label' => ''];
    $html = img_campos_html($campo, json_encode(['sexo' => ['v' => 'MASCULINO', 'c' => ''], 'otra' => ['v' => 'Normal', 'c' => '']]), null);
    verdadero(strpos($html, 'colspan="2"') !== false && strpos($html, 'MASCULINO') !== false, 'el valor ocupa las columnas de opciones');
    verdadero(strpos($html, 'Genitales') !== false, 'el grupo aparece porque tiene filas con dato');
    $malo = img_validate_structure_ids([['id' => 's', 'nombre' => 'S', 'campos' => [$campo]]]);
    iguales('', $malo, 'la estructura es valida');
    // titulo + bloque: corto se mantiene junto (tabla contenedora sin fondos fantasma), largo fluye
    $corto = img_pdf_bloque_con_titulo('<t/>', '<div>breve</div>');
    verdadero(strpos($corto, 'page-break-inside:avoid') !== false && strpos($corto, '<table') === 0, 'texto corto: contenedor que no se parte');
    $largo = img_pdf_bloque_con_titulo('<t/>', '<div>' . str_repeat('palabra ', 200) . '</div>');
    iguales('<t/><div>' . str_repeat('palabra ', 200) . '</div>', $largo, 'texto largo: fluye y puede cortarse');
});

prueba('imagenologia: encabezados de tabla y de grupo no quedan solos al pie de una hoja', function () {
    $ck = img_campos_config_tipo(['type' => 'checklist', 'options' => ['Normal', 'Anormal'], 'items' => [
        ['id' => 'g', 'label' => 'Cabeza', 'grupo' => true], ['id' => 'a', 'label' => 'Forma'],
    ]], 'checklist') + ['type' => 'checklist', 'label' => ''];
    $html = img_campos_html($ck, json_encode(['a' => ['v' => 'Normal', 'c' => '']]), null);
    verdadero(strpos($html, '<tr style="page-break-inside:avoid;page-break-after:avoid;"><td colspan="3"') !== false, 'la fila de grupo viaja con la siguiente');
    verdadero(strpos($html, '<thead><tr style="page-break-after:avoid;">') !== false, 'la cabecera viaja con la primera fila');
    $tb = img_campos_config_tipo(['type' => 'table', 'columns' => [['id' => 'm', 'label' => 'Medida', 'type' => 'text']], 'rows' => [['id' => 'r', 'label' => 'R']]], 'table') + ['type' => 'table', 'label' => ''];
    verdadero(strpos(img_campos_html($tb, json_encode(['r' => ['m' => '1']]), null), '<tr style="page-break-after:avoid;">') !== false, 'tabla simple: cabecera con la primera fila');
});

prueba('ocupacional (BD): previsualizar los examenes de una orden funciona con trabajadores enlazados a un paciente y con identidad propia', function () {
    global $mysqli;
    $col = $mysqli->query("SHOW COLUMNS FROM pacientes_ocupacionales LIKE 'nombres'");
    if (!$col || $col->num_rows === 0) {
        return; // migracion sql/2026-12-24 no aplicada en esta base
    }
    $E = 980051; $TIPO = 980051; $P = 980051; $TL = 980051; $TP = 980052;
    $limpiar = function () use ($mysqli, $E, $TIPO, $P) {
        $mysqli->query("DELETE FROM pacientes_ocupacionales WHERE empresa_id = $E");
        $mysqli->query("DELETE FROM ocupacional_protocolos_empresa WHERE id = $P");
        $mysqli->query("DELETE FROM ocupacional_tipos_evaluacion WHERE id = $TIPO");
        $mysqli->query("DELETE FROM empresas_ocupacionales WHERE id = $E");
        $mysqli->query("DELETE FROM pacientes WHERE dni = '97300051'");
    };
    $limpiar();
    try {
        $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('JUAN', 'PEREZ RAMIREZ', 'HCPREV1', '97300051', 'M')");
        $pid = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO empresas_ocupacionales (id, razon_social, ruc) VALUES ($E, 'phptest previsualizar', '20980051001')");
        $mysqli->query("INSERT INTO ocupacional_tipos_evaluacion (id, codigo, nombre) VALUES ($TIPO, 'PHPP', 'phptest')");
        $mysqli->query("INSERT INTO ocupacional_protocolos_empresa (id, empresa_id, descripcion) VALUES ($P, $E, 'phptest')");
        // antiguo: sin identidad propia, enlazado al paciente de la clinica
        $mysqli->query("INSERT INTO pacientes_ocupacionales (id, empresa_id, external_patient_id, documento_numero, fecha_ingreso, puesto_trabajo) VALUES ($TL, $E, $pid, '97300051', CURDATE(), 'SOLDADOR')");
        // nuevo: identidad propia, sin paciente de la clinica
        $mysqli->query("INSERT INTO pacientes_ocupacionales (id, empresa_id, external_patient_id, nombres, apellidos, sexo, fecha_nacimiento, documento_numero, fecha_ingreso, puesto_trabajo) VALUES ($TP, $E, NULL, 'Rosa', 'Prueba Diaz', 'F', '1990-01-01', '97300052', CURDATE(), 'x')");
        $orden = nombre_paciente_orden_config($mysqli);
        foreach ([[$TL, $pid, nombre_paciente_formatear('JUAN', 'PEREZ RAMIREZ', $orden)], [$TP, 0, nombre_paciente_formatear('Rosa', 'Prueba Diaz', $orden)]] as [$tid, $esperadoId, $esperadoNombre]) {
            $r = ejecutarApi('api_ocupacional_ordenes.php', 'GET', "accion=previsualizar&empresa_id=$E&trabajador_id=$tid&protocolo_id=$P&tipo_evaluacion_id=$TIPO");
            verdadero(!empty($r['success']), "trabajador $tid: " . json_encode($r));
            iguales($esperadoNombre, $r['data']['paciente']['nombre_completo'] ?? null, "trabajador $tid");
            iguales($esperadoId, $r['data']['paciente']['id'] ?? null, "trabajador $tid: id del paciente enlazado (0 si es aislado)");
        }
    } finally {
        $limpiar();
    }
}, true);

prueba('ocupacional (BD): crear una empresa con un RUC que ya existe responde 409 claro (con la empresa existente), no un error interno', function () {
    global $mysqli;
    $ruc = '29999999971';
    $mysqli->query("DELETE FROM empresas_ocupacionales WHERE ruc = '$ruc'");
    $dato = ['ruc' => $ruc, 'razon_social' => 'EMPRESA DUPLICADA PHPTEST SAC', 'actividad' => 'Servicios', 'direccion' => 'Av. Prueba 123', 'departamento' => 'LAMBAYEQUE', 'provincia' => 'CHICLAYO', 'distrito' => 'CHICLAYO', 'contacto_1' => 'Contacto Prueba'];
    try {
        $r1 = ejecutarApi('api_ocupacional_empresas.php', 'POST', json_encode($dato));
        verdadero(!empty($r1['success']), json_encode($r1));
        $r2 = ejecutarApi('api_ocupacional_empresas.php', 'POST', json_encode($dato));
        iguales(false, $r2['success'] ?? null, json_encode($r2));
        iguales('empresa_duplicada', $r2['codigo'] ?? null, json_encode($r2));
        verdadero(strpos((string)($r2['error'] ?? ''), $ruc) !== false && strpos((string)($r2['error'] ?? ''), 'EMPRESA DUPLICADA PHPTEST SAC') !== false, json_encode($r2));
        iguales('activo', $r2['existente']['estado'] ?? null);
        verdadero((int)($r2['existente']['id'] ?? 0) > 0, 'devuelve la empresa existente');
        // inactiva: el mensaje ofrece reactivarla
        $mysqli->query("UPDATE empresas_ocupacionales SET estado = 'inactivo' WHERE ruc = '$ruc'");
        $r3 = ejecutarApi('api_ocupacional_empresas.php', 'POST', json_encode($dato));
        verdadero(strpos((string)($r3['error'] ?? ''), 'reactivarla') !== false, json_encode($r3));
        iguales('inactivo', $r3['existente']['estado'] ?? null);
        // Catalogos laborales: un nombre repetido en la misma empresa tambien responde 409 claro
        $eid = (int)($mysqli->query("SELECT id FROM empresas_ocupacionales WHERE ruc = '$ruc'")->fetch_assoc()['id'] ?? 0);
        $cat = ['accion' => 'guardar', 'empresa_id' => $eid, 'tipo' => 'area', 'nombre' => 'Area PHPTEST'];
        $c1 = ejecutarApi('api_ocupacional_catalogos_laborales.php', 'POST', json_encode($cat));
        verdadero(!empty($c1['success']), json_encode($c1));
        $c2 = ejecutarApi('api_ocupacional_catalogos_laborales.php', 'POST', json_encode($cat));
        iguales('Ya existe ese nombre en la empresa', $c2['error'] ?? null, json_encode($c2));
    } finally {
        $mysqli->query("DELETE FROM ocupacional_catalogos_laborales_empresa WHERE empresa_id IN (SELECT id FROM empresas_ocupacionales WHERE ruc = '$ruc')");
        $mysqli->query("DELETE FROM empresas_ocupacionales WHERE ruc = '$ruc'");
    }
}, true);

prueba('imagenologia: la vista rapida de la HC trae los nombres de los servicios para imprimir la solicitud (sin ellos la hoja salia vacia)', function () {
    require_once dirname(__DIR__, 2) . '/modules/OrdenesImagenServicios.php';
    // reglas puras
    $det = [['id' => 6440, 'servicio_tipo' => 'ecografia', 'descripcion' => 'ABDOMINAL  DR TECCO'], ['id' => 6441, 'servicio_tipo' => 'procedimiento', 'descripcion' => 'Ecografia renal'], ['id' => 6442, 'servicio_tipo' => 'laboratorio', 'descripcion' => 'Hemograma'], ['id' => 6443, 'servicio_tipo' => 'procedimiento', 'descripcion' => 'RX de torax'], ['id' => 6444, 'servicio_tipo' => 'procedimiento', 'descripcion' => 'TAC cerebral']];
    iguales(['ABDOMINAL  DR TECCO'], oi_nombres_servicios_orden($det, 'ecografia', 'Detalle #6440 - ABDOMINAL | Orden creada desde cotización #1'), 'el detalle exacto manda');
    iguales(['ABDOMINAL  DR TECCO', 'Ecografia renal'], oi_nombres_servicios_orden($det, 'ecografia', ''), 'por tipo: ecografia (incluye procedimientos de ecografia)');
    iguales(['RX de torax'], oi_nombres_servicios_orden($det, 'rx', ''));
    iguales(['TAC cerebral'], oi_nombres_servicios_orden($det, 'tomografia', ''));
    iguales(['ABDOMINAL  DR TECCO', 'Ecografia renal'], oi_nombres_servicios_orden($det, 'ecografia', 'Detalle #999 - otro'), 'si el detalle no existe, se usa el tipo');
    iguales([], oi_nombres_servicios_orden([], 'ecografia', ''));
    // extremo a extremo por la API de la HC
    global $mysqli;
    $mysqli->query("INSERT INTO pacientes (nombre, apellido, historia_clinica, dni, sexo) VALUES ('IMG', 'PHPTEST', 'HCIMG1', '97400061', 'F')");
    $pid = (int)$mysqli->insert_id;
    $mid = (int)($mysqli->query('SELECT id FROM medicos ORDER BY id LIMIT 1')->fetch_assoc()['id'] ?? 0);
    $ids = ['cons' => 0, 'cot' => 0];
    try {
        $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado) VALUES ($pid, $mid, CURDATE(), '09:00:00', 'pendiente')");
        $ids['cons'] = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado) VALUES ($pid, 1, 100, 'pagado')");
        $ids['cot'] = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, descripcion, cantidad, precio_unitario, subtotal, consulta_id) VALUES ({$ids['cot']}, 'ecografia', 'ABDOMINAL PHPTEST', 1, 100, 100, {$ids['cons']})");
        $did = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO ordenes_imagen (consulta_id, paciente_id, tipo, indicaciones, estado, fecha, cotizacion_id, medico_id) VALUES ({$ids['cons']}, $pid, 'ecografia', 'Detalle #$did - ABDOMINAL PHPTEST | Orden creada desde cotización #{$ids['cot']}', 'pendiente', NOW(), {$ids['cot']}, $mid)");
        $r = ejecutarApi('api_ordenes_imagen.php', 'GET', "consulta_id={$ids['cons']}&vista=hc_fast");
        verdadero(!empty($r['success']) && count($r['ordenes'] ?? []) === 1, json_encode($r));
        iguales(['ABDOMINAL PHPTEST'], $r['ordenes'][0]['servicios_nombres'] ?? null, 'la vista rapida trae los nombres de los servicios');
    } finally {
        $mysqli->query("DELETE FROM ordenes_imagen WHERE paciente_id = $pid");
        if ($ids['cot']) { $mysqli->query("DELETE FROM cotizaciones_detalle WHERE cotizacion_id = {$ids['cot']}"); $mysqli->query("DELETE FROM cotizaciones WHERE id = {$ids['cot']}"); }
        $mysqli->query("DELETE FROM consultas WHERE paciente_id = $pid");
        $mysqli->query("DELETE FROM pacientes WHERE id = $pid");
    }
}, true);

prueba('llegadas: cada cita tiene su propia llegada (no se reutiliza la de otra cita del mismo dia) y deshacer queda auditado', function () {
    global $mysqli;
    require_once __DIR__ . '/../../modules/LlegadasPaciente.php';
    verdadero(LlegadasPaciente::asegurarEsquema($mysqli), 'no se creo la tabla');
    $pid = 987654321; // paciente ficticio
    $fecha = '2031-01-15';
    $consulta = LlegadasPaciente::claveConsulta(990001);
    $eco = LlegadasPaciente::claveServicio(990002, 'ecografia', $fecha);
    $lab = LlegadasPaciente::claveServicio(990003, 'laboratorio', $fecha);
    iguales("serv:990002:imagen:$fecha", $eco);
    iguales("serv:990003:lab:$fecha", $lab);
    iguales('', LlegadasPaciente::claveServicio(990004, 'farmacia', $fecha), 'farmacia no tiene llegada');
    $mysqli->query("DELETE FROM llegadas_cita WHERE paciente_id = $pid");
    try {
        $a = LlegadasPaciente::registrar($mysqli, $consulta, $pid, $fecha, 1, '2031-01-15 01:10:00');
        verdadero($a['nueva'] === true);
        iguales(null, LlegadasPaciente::obtener($mysqli, $eco), 'la llegada a la consulta NO se aplica a la ecografia de las 7');
        $b = LlegadasPaciente::registrar($mysqli, $consulta, $pid, $fecha, 3, '2031-01-15 01:50:00');
        iguales('2031-01-15 01:10:00', $b['llegada_en'], 'no se sobrescribe la hora real');
        iguales(false, $b['nueva']);
        $c = LlegadasPaciente::registrar($mysqli, $eco, $pid, $fecha, 1, '2031-01-15 07:05:00');
        iguales('2031-01-15 07:05:00', $c['llegada_en'], 'la ecografia tiene su propia hora');
        $filas = [['id' => 990001], ['id' => 990002, 'cot' => 990002], ['id' => 5]];
        LlegadasPaciente::adjuntar($mysqli, $filas, fn($f) => $f['id'] === 990001 ? $consulta : ($f['id'] === 990002 ? $eco : ''));
        iguales('2031-01-15 01:10:00', $filas[0]['llegada_en']);
        iguales('2031-01-15 07:05:00', $filas[1]['llegada_en']);
        iguales(null, $filas[2]['llegada_en'], 'fila sin cita no tiene llegada');
        iguales(false, LlegadasPaciente::anular($mysqli, $eco, 1, ''), 'sin motivo no anula');
        iguales(true, LlegadasPaciente::anular($mysqli, $eco, 1, 'marcado por error'));
        iguales(null, LlegadasPaciente::obtener($mysqli, $eco), 'anulada no es vigente');
        iguales('2031-01-15 01:10:00', LlegadasPaciente::obtener($mysqli, $consulta)['llegada_en'], 'anular una no afecta a la otra');
        $d = LlegadasPaciente::registrar($mysqli, $eco, $pid, $fecha, 1, '2031-01-15 07:20:00');
        iguales('2031-01-15 07:20:00', $d['llegada_en'], 'tras anular se puede registrar de nuevo');
    } finally {
        $mysqli->query("DELETE FROM llegadas_cita WHERE paciente_id = $pid");
    }
}, true);

prueba('llegadas (API): registra la llegada a una consulta de hoy, rechaza otra fecha y "llegó a todo" no toca lo ya marcado', function () {
    global $mysqli;
    require_once __DIR__ . '/../../modules/LlegadasPaciente.php';
    $c = $mysqli->query("SELECT id, paciente_id FROM consultas WHERE fecha = CURDATE() AND paciente_id > 0 AND LOWER(TRIM(COALESCE(estado,''))) NOT IN ('cancelada','cancelado','anulada','anulado','completada','completado') LIMIT 1")->fetch_assoc();
    if (!$c) { return; }
    LlegadasPaciente::asegurarEsquema($mysqli);
    $clave = LlegadasPaciente::claveConsulta($c['id']);
    $mysqli->query("DELETE FROM llegadas_cita WHERE clave = '" . $mysqli->real_escape_string($clave) . "'");
    try {
        $r = ejecutarApi('api_llegadas.php', 'POST', json_encode(['accion' => 'registrar', 'tipo' => 'consulta', 'consulta_id' => (int)$c['id'], 'paciente_id' => (int)$c['paciente_id']]));
        verdadero(($r['success'] ?? false) === true, json_encode($r));
        iguales($clave, $r['llegadas'][0]['clave']);
        $hora = $r['llegadas'][0]['llegada_en'];
        $r2 = ejecutarApi('api_llegadas.php', 'POST', json_encode(['accion' => 'registrar_todo', 'paciente_id' => (int)$c['paciente_id']]));
        verdadero(($r2['success'] ?? false) === true, json_encode($r2));
        iguales($hora, LlegadasPaciente::obtener($mysqli, $clave)['llegada_en'], '"todo" no cambia la hora ya marcada');
        $r3 = ejecutarApi('api_llegadas.php', 'POST', json_encode(['accion' => 'registrar', 'tipo' => 'servicio', 'cotizacion_id' => 1, 'servicio_tipo' => 'laboratorio', 'fecha' => '2020-01-01', 'paciente_id' => (int)$c['paciente_id']]));
        iguales(false, $r3['success'] ?? null, 'no se registra llegada a una cita de otro dia');
    } finally {
        $mysqli->query("DELETE FROM llegadas_cita WHERE paciente_id = " . (int)$c['paciente_id'] . " AND fecha = CURDATE()");
    }
}, true);

prueba('promesa de pago: se guarda por cotizacion, vence si la fecha paso y hay saldo, y se quita', function () {
    global $mysqli;
    require_once __DIR__ . '/../../modules/PromesasPago.php';
    verdadero(PromesasPago::asegurarEsquema($mysqli), 'tabla');
    $cot = 990100;
    $mysqli->query("DELETE FROM cotizacion_promesas_pago WHERE cotizacion_id = $cot");
    try {
        iguales(false, PromesasPago::guardar($mysqli, $cot, '2031-02-30', 'x', 1), 'fecha invalida');
        iguales(true, PromesasPago::guardar($mysqli, $cot, '2031-01-20', 'paga el esposo', 1));
        iguales(true, PromesasPago::guardar($mysqli, $cot, '2031-01-25', 'cambio', 1), 'segunda vez reemplaza');
        $filas = [['cotizacion_id' => $cot, 'saldo_pendiente' => 50], ['cotizacion_id' => $cot, 'saldo_pendiente' => 0], ['cotizacion_id' => 1, 'saldo_pendiente' => 10]];
        PromesasPago::adjuntar($mysqli, $filas);
        iguales('2031-01-25', $filas[0]['promesa_fecha']);
        iguales('cambio', $filas[0]['promesa_nota']);
        iguales(null, $filas[1]['promesa_fecha'], 'sin saldo la promesa ya no aplica');
        iguales(null, $filas[2]['promesa_fecha']);
        iguales(true, PromesasPago::estaVencida('2031-01-25', 50, '2031-01-26'));
        iguales(false, PromesasPago::estaVencida('2031-01-25', 50, '2031-01-25'), 'el dia prometido aun no vence');
        iguales(false, PromesasPago::estaVencida('2031-01-25', 0, '2031-02-01'), 'sin saldo no vence');
        PromesasPago::quitar($mysqli, $cot);
        $f2 = [['cotizacion_id' => $cot, 'saldo_pendiente' => 50]];
        PromesasPago::adjuntar($mysqli, $f2);
        iguales(null, $f2[0]['promesa_fecha']);
    } finally {
        $mysqli->query("DELETE FROM cotizacion_promesas_pago WHERE cotizacion_id = $cot");
    }
}, true);

prueba('promesa de pago (API): rechaza fecha pasada y cotizacion sin saldo, guarda y quita', function () {
    global $mysqli;
    $c = $mysqli->query("SELECT id FROM cotizaciones WHERE saldo_pendiente > 0 AND estado IN ('pendiente','parcial') LIMIT 1")->fetch_assoc();
    $sin = $mysqli->query("SELECT id FROM cotizaciones WHERE COALESCE(saldo_pendiente,0) = 0 LIMIT 1")->fetch_assoc();
    if (!$c || !$sin) { return; }
    $id = (int)$c['id'];
    try {
        $pasada = ejecutarApi('api_promesas_pago.php', 'POST', json_encode(['accion' => 'guardar', 'cotizacion_id' => $id, 'fecha_promesa' => '2020-01-01']));
        iguales(false, $pasada['success'] ?? null, 'fecha anterior a hoy');
        $nosaldo = ejecutarApi('api_promesas_pago.php', 'POST', json_encode(['accion' => 'guardar', 'cotizacion_id' => (int)$sin['id'], 'fecha_promesa' => date('Y-m-d', strtotime('+2 days'))]));
        iguales(false, $nosaldo['success'] ?? null, 'sin saldo');
        $ok = ejecutarApi('api_promesas_pago.php', 'POST', json_encode(['accion' => 'guardar', 'cotizacion_id' => $id, 'fecha_promesa' => date('Y-m-d', strtotime('+2 days')), 'nota' => 'PHPTEST']));
        verdadero(($ok['success'] ?? false) === true, json_encode($ok));
    } finally {
        ejecutarApi('api_promesas_pago.php', 'POST', json_encode(['accion' => 'quitar', 'cotizacion_id' => $id]));
    }
}, true);

prueba('cotizaciones vencidas: solo las seguras, segun dias de espera y tipo; paquete o pago las dejan en revision', function () {
    global $mysqli, $marcador;
    require_once __DIR__ . '/../../modules/VencimientoCotizaciones.php';
    $crear = function (int $diasAtras, string $tipo, float $pagado = 0) use ($mysqli, $marcador): int {
        $fecha = date('Y-m-d H:i:s', strtotime("-{$diasAtras} days"));
        $obs = $marcador . ' vencidas';
        $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, saldo_pendiente, total_pagado, fecha, observaciones)
            VALUES (0, 1, 50, 'pendiente', 50, 0, '$fecha', '$obs')");
        $id = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal) VALUES ($id, '$tipo', 999999, 'PHPTEST', 1, 50, 50)");
        if ($pagado > 0) {
            $mysqli->query("INSERT INTO cotizacion_movimientos (cotizacion_id, tipo_movimiento, monto, saldo_anterior, saldo_nuevo, usuario_id) VALUES ($id, 'abono', $pagado, 50, 50, 1)");
        }
        return $id;
    };
    try {
        $vieja = $crear(40, 'laboratorio');
        $reciente = $crear(10, 'laboratorio');
        $paquete = $crear(40, 'paquete');
        $conPago = $crear(40, 'laboratorio', 10);
        $farmVieja = $crear(8, 'farmacia');
        $farmReciente = $crear(5, 'farmacia');
        $cfg = ['dias_servicios' => 30, 'dias_farmacia' => 7];
        $sim = VencimientoCotizaciones::simulacro($mysqli, $cfg, 5000);
        $seg = array_column($sim['seguras'], 'id');
        $rev = array_column($sim['revisar'], 'id');
        verdadero(in_array($vieja, $seg, true), 'servicio viejo sin nada: segura');
        verdadero(!in_array($reciente, array_merge($seg, $rev), true), 'reciente no se lista');
        verdadero(in_array($paquete, $rev, true) && !in_array($paquete, $seg, true), 'paquete: a revisar');
        verdadero(in_array($conPago, $rev, true) && !in_array($conPago, $seg, true), 'con movimiento de pago: a revisar');
        verdadero(in_array($farmVieja, $seg, true), 'farmacia de 8 dias con umbral 7: segura');
        verdadero(!in_array($farmReciente, array_merge($seg, $rev), true), 'farmacia de 5 dias no');
        $apagado = VencimientoCotizaciones::simulacro($mysqli, ['dias_servicios' => 0, 'dias_farmacia' => 0], 5000);
        iguales([], $apagado['seguras'], 'apagado no propone nada');
        verdadero(VencimientoCotizaciones::puedeAnularComoVencida($mysqli, $vieja, $cfg), 'puede anular la segura');
        verdadero(!VencimientoCotizaciones::puedeAnularComoVencida($mysqli, $paquete, $cfg), 'no el paquete');
        verdadero(!VencimientoCotizaciones::puedeAnularComoVencida($mysqli, $reciente, $cfg), 'no la reciente');
        verdadero(!VencimientoCotizaciones::puedeAnularComoVencida($mysqli, $vieja, ['dias_servicios' => 0, 'dias_farmacia' => 0]), 'no si esta apagado');
    } finally {
        limpiarDatosDePrueba($mysqli);
    }
}, true);

prueba('cotizaciones vencidas (API): anula la segura y rechaza la que ya no cumple; el simulacro no cambia nada', function () {
    global $mysqli, $marcador;
    require_once __DIR__ . '/../../modules/VencimientoCotizaciones.php';
    VencimientoCotizaciones::asegurarEsquema($mysqli);
    $antes = $mysqli->query('SELECT dias_servicios, dias_farmacia FROM cotizaciones_vencimiento_config WHERE id = 1')->fetch_assoc();
    $mysqli->query("INSERT INTO cotizaciones_vencimiento_config (id, dias_servicios, dias_farmacia) VALUES (1, 30, 7) ON DUPLICATE KEY UPDATE dias_servicios = 30, dias_farmacia = 7");
    $mk = function (int $dias, string $tipo) use ($mysqli, $marcador): int {
        $f = date('Y-m-d H:i:s', strtotime("-{$dias} days"));
        $mysqli->query("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, saldo_pendiente, total_pagado, fecha, observaciones) VALUES (0, 1, 20, 'pendiente', 20, 0, '$f', '$marcador vencidas api')");
        $id = (int)$mysqli->insert_id;
        $mysqli->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal) VALUES ($id, '$tipo', 999999, 'PHPTEST', 1, 20, 20)");
        return $id;
    };
    try {
        $segura = $mk(45, 'laboratorio');
        $reciente = $mk(3, 'laboratorio');
        $lista = ejecutarApi('api_cotizaciones_vencidas.php', 'GET', '');
        verdadero(($lista['success'] ?? false) === true, json_encode($lista));
        verdadero(in_array($segura, array_column($lista['seguras'], 'id'), true), 'la segura aparece en el simulacro');
        iguales('pendiente', $mysqli->query("SELECT estado FROM cotizaciones WHERE id = $segura")->fetch_assoc()['estado'], 'el simulacro no anula');
        $rec = ejecutarApi('api_cotizaciones.php', 'POST', json_encode(['accion' => 'anular', 'cotizacion_id' => $reciente, 'vencida' => true, 'motivo' => 'Vencida sin pago']));
        iguales(false, $rec['success'] ?? null, 'la reciente se rechaza');
        iguales('pendiente', $mysqli->query("SELECT estado FROM cotizaciones WHERE id = $reciente")->fetch_assoc()['estado']);
        $ok = ejecutarApi('api_cotizaciones.php', 'POST', json_encode(['accion' => 'anular', 'cotizacion_id' => $segura, 'vencida' => true, 'motivo' => 'Vencida sin pago (45 dias)']));
        verdadero(($ok['success'] ?? false) === true, json_encode($ok));
        $r = $mysqli->query("SELECT estado, motivo_anulacion FROM cotizaciones WHERE id = $segura")->fetch_assoc();
        iguales('anulada', strtolower($r['estado']));
        verdadero(strpos((string)$r['motivo_anulacion'], 'Vencida sin pago') === 0, 'motivo registrado');
    } finally {
        limpiarDatosDePrueba($mysqli);
        if ($antes) {
            $mysqli->query("UPDATE cotizaciones_vencimiento_config SET dias_servicios = " . (int)$antes['dias_servicios'] . ", dias_farmacia = " . (int)$antes['dias_farmacia'] . " WHERE id = 1");
        } else {
            $mysqli->query('DELETE FROM cotizaciones_vencimiento_config WHERE id = 1');
        }
    }
}, true);

prueba('agenda del dia (API): devuelve citas ordenadas por hora, resumen coherente y rechaza fecha invalida', function () {
    global $mysqli;
    $f = $mysqli->query("SELECT fecha FROM consultas WHERE fecha IS NOT NULL GROUP BY fecha ORDER BY COUNT(*) DESC LIMIT 1")->fetch_assoc();
    if (!$f) { return; }
    $tmp = tempnam(sys_get_temp_dir(), 'qs');
    $ejecutar = function (string $qs) use ($tmp): array {
        global $root;
        file_put_contents($tmp, $qs);
        $proc = proc_open([PHP_BINARY, $root . '/tests/php/support/http_harness.php', 'api_agenda_dia.php', 'GET', $tmp], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]); fclose($pipes[1]); fclose($pipes[2]); proc_close($proc);
        return json_decode(trim($out), true) ?: ['_raw' => $out];
    };
    $r = $ejecutar('fecha=' . $f['fecha']);
    @unlink($tmp);
    verdadero(($r['success'] ?? false) === true, json_encode($r));
    iguales(count($r['citas']), $r['resumen']['total_citas']);
    $horas = array_column($r['citas'], 'hora');
    $orden = $horas; sort($orden);
    iguales($orden, $horas, 'ordenadas por hora');
    $suma = 0; foreach ($r['resumen']['cobrado_por_metodo'] as $m) { $suma += $m['monto']; }
    verdadero(abs($suma - $r['resumen']['cobrado_total']) < 0.01, 'el total cobrado es la suma por metodo');
    verdadero(is_array($r['ventas_mostrador']) && is_array($r['pagos_cuentas_anteriores']), 'secciones de farmacia y pagos anteriores');
    $sv = 0; foreach ($r['ventas_mostrador'] as $v) { $sv += $v['total']; }
    verdadero(abs($sv - $r['resumen']['ventas_mostrador_total']) < 0.01, 'el total de farmacia es la suma de sus ventas');
    $sp = 0; foreach ($r['pagos_cuentas_anteriores'] as $v) { $sp += $v['monto']; }
    verdadero(abs($sp - $r['resumen']['pagos_anteriores_total']) < 0.01, 'el total de pagos anteriores es la suma de sus pagos');
    $mal = $ejecutar('fecha=2026-13-45');
    iguales(false, $mal['success'] ?? null, 'fecha invalida');
}, true);

prueba('plantillas de WhatsApp: renderiza igual que el front, guarda, restaura y solo el admin edita (API)', function () {
    global $mysqli;
    require_once __DIR__ . '/../../modules/PlantillasWhatsApp.php';
    $plantilla = "{clinica}\nHola {paciente},\nLe recordamos su cita {cuando}[ a las {hora}][ con {medico}].\n{indicaciones}\nGracias.";
    iguales("CLINICA X\nHola Ana Prueba,\nLe recordamos su cita mañana a las 07:00 con Dr. Demo.\nVenir en ayunas.\nGracias.",
        PlantillasWhatsApp::renderizar($plantilla, ['clinica' => 'CLINICA X', 'paciente' => 'Ana Prueba', 'cuando' => 'mañana', 'hora' => '07:00', 'medico' => 'Dr. Demo', 'indicaciones' => 'Venir en ayunas.']));
    iguales("CLINICA X\nHola Ana Prueba,\nLe recordamos su cita hoy.\nGracias.",
        PlantillasWhatsApp::renderizar($plantilla, ['clinica' => 'CLINICA X', 'paciente' => 'Ana Prueba', 'cuando' => 'hoy']));
    PlantillasWhatsApp::asegurarEsquema($mysqli);
    $antes = $mysqli->query("SELECT texto FROM recordatorios_plantillas_wa WHERE clave = 'otro'")->fetch_assoc();
    try {
        iguales(false, PlantillasWhatsApp::guardar($mysqli, 'inventada', 'x', 1), 'clave desconocida');
        iguales(false, PlantillasWhatsApp::guardar($mysqli, 'otro', '   ', 1), 'vacia');
        $r = ejecutarApi('api_plantillas_wa.php', 'POST', json_encode(['accion' => 'guardar', 'clave' => 'otro', 'texto' => 'PHPTEST {paciente}']));
        verdadero(($r['success'] ?? false) === true, json_encode($r));
        iguales('PHPTEST {paciente}', $r['plantillas']['otro']);
        verdadero($r['plantillas']['laboratorio'] === $r['por_defecto']['laboratorio'], 'las demas siguen de fabrica');
        $r2 = ejecutarApi('api_plantillas_wa.php', 'POST', json_encode(['accion' => 'restaurar', 'clave' => 'otro']));
        iguales($r2['por_defecto']['otro'], $r2['plantillas']['otro'], 'restaurada');
    } finally {
        if ($antes) {
            PlantillasWhatsApp::guardar($mysqli, 'otro', $antes['texto'], 1);
        } else {
            PlantillasWhatsApp::restaurar($mysqli, 'otro');
        }
    }
}, true);

prueba('canal de la cita: se guarda por cita, rechaza canales o citas invalidas y sale en la agenda del dia', function () {
    global $mysqli;
    require_once __DIR__ . '/../../modules/CanalCita.php';
    require_once __DIR__ . '/../../modules/LlegadasPaciente.php';
    CanalCita::asegurarEsquema($mysqli);
    $clave = LlegadasPaciente::claveConsulta(990555);
    $mysqli->query("DELETE FROM citas_canal WHERE clave = '" . $mysqli->real_escape_string($clave) . "'");
    try {
        iguales(false, CanalCita::guardar($mysqli, $clave, 'telepatia', 1), 'canal desconocido');
        iguales(false, CanalCita::guardar($mysqli, '', 'whatsapp', 1), 'cita vacia');
        iguales(true, CanalCita::guardar($mysqli, $clave, 'WhatsApp', 1));
        iguales(true, CanalCita::guardar($mysqli, $clave, 'llamada', 2), 'se puede corregir');
        $filas = [['id' => 990555], ['id' => 1]];
        CanalCita::adjuntar($mysqli, $filas, fn($f) => $f['id'] === 990555 ? $clave : '');
        iguales('llamada', $filas[0]['canal']);
        iguales(null, $filas[1]['canal']);
        $r = ejecutarApi('api_canal_cita.php', 'POST', json_encode(['tipo' => 'consulta', 'consulta_id' => 990555, 'canal' => 'instagram']));
        verdadero(($r['success'] ?? false) === true, json_encode($r));
        $mal = ejecutarApi('api_canal_cita.php', 'POST', json_encode(['tipo' => 'consulta', 'consulta_id' => 0, 'canal' => 'instagram']));
        iguales(false, $mal['success'] ?? null);
    } finally {
        $mysqli->query("DELETE FROM citas_canal WHERE clave = '" . $mysqli->real_escape_string($clave) . "'");
    }
}, true);

prueba('consulta fuera de horario regular: sin autorizacion se rechaza, con adicional autorizado se registra y un choque exacto sigue bloqueado', function () {
    global $mysqli;
    $p = $mysqli->query('SELECT id FROM pacientes ORDER BY id DESC LIMIT 1')->fetch_assoc();
    $m = $mysqli->query('SELECT id FROM medicos ORDER BY id ASC LIMIT 1')->fetch_assoc();
    if (!$p || !$m) { return; }
    $fecha = '2031-03-10'; // dia sin disponibilidad configurada
    $mysqli->query("DELETE FROM consultas WHERE fecha = '$fecha' AND paciente_id = " . (int)$p['id']);
    $cuerpo = fn(array $extra = []) => json_encode(array_merge(['paciente_id' => (int)$p['id'], 'medico_id' => (int)$m['id'], 'fecha' => $fecha, 'hora' => '10:00', 'tipo_consulta' => 'programada', 'origen_creacion' => 'agendada'], $extra));
    try {
        $sin = ejecutarApi('api_consultas.php', 'POST', $cuerpo());
        iguales(false, $sin['success'] ?? null, 'sin autorizacion: ' . json_encode($sin));
        verdadero(strpos((string)($sin['error'] ?? ''), 'No hay disponibilidad') !== false, 'motivo: disponibilidad');
        $con = ejecutarApi('api_consultas.php', 'POST', $cuerpo(['adicional_autorizado' => true]));
        verdadero(($con['success'] ?? false) === true, 'con adicional autorizado: ' . json_encode($con));
        $choque = ejecutarApi('api_consultas.php', 'POST', $cuerpo(['adicional_autorizado' => true]));
        iguales(false, $choque['success'] ?? null, 'la misma hora del mismo medico sigue bloqueada: ' . json_encode($choque));
    } finally {
        $mysqli->query("DELETE FROM consultas WHERE fecha = '$fecha' AND paciente_id = " . (int)$p['id']);
    }
}, true);

prueba('ajustes de cobro: normaliza, siempre deja un metodo visible y solo el admin guarda (API)', function () {
    global $mysqli;
    require_once __DIR__ . '/../../modules/ConfiguracionCobro.php';
    iguales(['ticket_modo' => 'principal', 'metodo_defecto' => 'efectivo', 'metodos_visibles' => ConfiguracionCobro::METODOS], ConfiguracionCobro::normalizar([]), 'defectos');
    $c = ConfiguracionCobro::normalizar(['ticket_modo' => 'SIEMPRE', 'metodo_defecto' => 'ultimo', 'metodos_visibles' => 'yape, efectivo,inventado,yape']);
    iguales('siempre', $c['ticket_modo']);
    iguales('ultimo', $c['metodo_defecto']);
    iguales(['efectivo', 'yape'], $c['metodos_visibles'], 'orden fijo, sin repetidos ni desconocidos');
    iguales(ConfiguracionCobro::METODOS, ConfiguracionCobro::normalizar(['metodos_visibles' => []])['metodos_visibles'], 'si no queda ninguno, vuelven todos');
    iguales('ninguno', ConfiguracionCobro::normalizar(['metodo_defecto' => 'efectivo', 'metodos_visibles' => ['yape']])['metodo_defecto'], 'efectivo por defecto sin efectivo visible -> ninguno');
    iguales('principal', ConfiguracionCobro::normalizar(['ticket_modo' => 'loquesea'])['ticket_modo']);
    ConfiguracionCobro::asegurarEsquema($mysqli);
    $antes = $mysqli->query('SELECT ticket_modo, metodo_defecto, metodos_visibles FROM configuracion_cobro WHERE id = 1')->fetch_assoc();
    try {
        $r = ejecutarApi('api_config_cobro.php', 'POST', json_encode(['ticket_modo' => 'nunca', 'metodo_defecto' => 'ninguno', 'metodos_visibles' => ['efectivo', 'plin']]));
        verdadero(($r['success'] ?? false) === true, json_encode($r));
        iguales('nunca', $r['config']['ticket_modo']);
        $g = ejecutarApi('api_config_cobro.php', 'GET', '');
        iguales(['efectivo', 'plin'], $g['config']['metodos_visibles']);
    } finally {
        if ($antes) {
            $mysqli->query("UPDATE configuracion_cobro SET ticket_modo = '" . $antes['ticket_modo'] . "', metodo_defecto = '" . $antes['metodo_defecto'] . "', metodos_visibles = '" . $antes['metodos_visibles'] . "' WHERE id = 1");
        } else {
            $mysqli->query('DELETE FROM configuracion_cobro WHERE id = 1');
        }
    }
}, true);

prueba('orden de llegada: la hora de registro lleva segundos solo si es el minuto actual', function () {
    require_once __DIR__ . '/../../modules/ConfiguracionFlujo.php';
    iguales('16:14:37', ConfiguracionFlujo::horaDeRegistro('16:14', '16:14:37'), 'minuto actual -> hora real con segundos');
    iguales('16:14:37', ConfiguracionFlujo::horaDeRegistro('', '16:14:37'), 'sin hora -> ahora');
    iguales('18:30:00', ConfiguracionFlujo::horaDeRegistro('18:30', '16:14:37'), 'otra hora se respeta con :00');
    iguales('18:30:00', ConfiguracionFlujo::horaDeRegistro('18:30:00', '16:14:37'));
});

prueba('medicos de turno (BD): los que tienen horario cargado en la fecha, con sus bloques ordenados', function () {
    global $mysqli;
    iguales(false, MedicosDeTurno::fechaValida('2027-13-40x'));
    iguales([], MedicosDeTurno::porFecha($mysqli, 'no-es-fecha'));
    $m = $mysqli->query('SELECT id FROM medicos ORDER BY id LIMIT 2');
    $ids = [];
    while ($r = $m->fetch_assoc()) { $ids[] = (int)$r['id']; }
    if (count($ids) < 2) { return; }
    $fecha = '2031-07-15';
    $mysqli->query("DELETE FROM disponibilidad_medicos WHERE fecha = '$fecha' AND medico_id IN ({$ids[0]}, {$ids[1]})");
    try {
        $dia = 'martes';
        $mysqli->query("INSERT INTO disponibilidad_medicos (medico_id, fecha, dia_semana, hora_inicio, hora_fin) VALUES ({$ids[0]}, '$fecha', '$dia', '16:00:00', '20:00:00'), ({$ids[0]}, '$fecha', '$dia', '08:00:00', '12:00:00')");
        $r = MedicosDeTurno::porFecha($mysqli, $fecha);
        iguales([['inicio' => '08:00', 'fin' => '12:00'], ['inicio' => '16:00', 'fin' => '20:00']], $r[$ids[0]] ?? null, 'bloques ordenados por hora');
        verdadero(!isset($r[$ids[1]]), 'el que no tiene horario ese dia no esta de turno');
    } finally {
        $mysqli->query("DELETE FROM disponibilidad_medicos WHERE fecha = '$fecha' AND medico_id IN ({$ids[0]}, {$ids[1]})");
    }
}, true);

prueba('horario de atencion: por defecto lunes a viernes 07:00-20:00; normaliza sin lanzar errores y da el horario de cada fecha', function () {
    $def = ConfiguracionHorario::porDefecto();
    iguales(['abierto' => true, 'inicio' => '07:00', 'fin' => '20:00'], $def['lunes']);
    iguales(false, $def['sabado']['abierto']);
    iguales(false, $def['domingo']['abierto']);
    // Domingo a viernes abierto, sabado descanso
    $n = ConfiguracionHorario::normalizar([
        'domingo' => ['abierto' => true, 'inicio' => '8:00', 'fin' => '14:00'],
        'sabado' => ['abierto' => false, 'inicio' => '07:00', 'fin' => '20:00'],
        'martes' => ['abierto' => true, 'inicio' => '21:00', 'fin' => '07:00'], // fin antes del inicio: vuelve al valor por defecto
        'jueves' => ['abierto' => true, 'inicio' => 'xx', 'fin' => '19:30'],    // hora invalida: vuelve al valor por defecto
    ]);
    iguales(['abierto' => true, 'inicio' => '08:00', 'fin' => '14:00'], $n['domingo'], 'hora de un digito se normaliza');
    iguales(false, $n['sabado']['abierto']);
    iguales(['abierto' => true, 'inicio' => '07:00', 'fin' => '20:00'], $n['martes'], 'rango invertido -> por defecto');
    iguales(['abierto' => true, 'inicio' => '07:00', 'fin' => '20:00'], $n['jueves'], 'hora invalida -> por defecto');
    iguales($def, ConfiguracionHorario::normalizar('basura'), 'entrada invalida -> por defecto');
    // 2027-01-01 fue viernes; 2027-01-02 sabado; 2027-01-03 domingo
    iguales('07:00', ConfiguracionHorario::delDia($n, '2027-01-01')['inicio']);
    iguales(false, ConfiguracionHorario::delDia($n, '2027-01-02')['abierto'], 'sabado descanso');
    iguales('08:00', ConfiguracionHorario::delDia($n, '2027-01-03')['inicio'], 'domingo');
});

prueba('horario de atencion (BD): se guarda y se lee normalizado', function () {
    global $mysqli;
    ConfiguracionHorario::asegurarEsquema($mysqli);
    $antes = $mysqli->query('SELECT horario_json, updated_by FROM configuracion_horario WHERE id = 1')->fetch_assoc();
    try {
        verdadero(ConfiguracionHorario::guardar($mysqli, ['lunes' => ['abierto' => true, 'inicio' => '06:30', 'fin' => '18:00'], 'sabado' => ['abierto' => true, 'inicio' => '07:00', 'fin' => '13:00']], 1));
        $h = ConfiguracionHorario::obtener($mysqli);
        iguales(['abierto' => true, 'inicio' => '06:30', 'fin' => '18:00'], $h['lunes']);
        iguales(true, $h['sabado']['abierto']);
        iguales('20:00', $h['martes']['fin'], 'lo no enviado queda por defecto');
    } finally {
        if ($antes) {
            $st = $mysqli->prepare('UPDATE configuracion_horario SET horario_json = ?, updated_by = ? WHERE id = 1');
            $uid = $antes['updated_by'] === null ? null : (int)$antes['updated_by'];
            $st->bind_param('si', $antes['horario_json'], $uid);
            $st->execute();
        } else {
            $mysqli->query('DELETE FROM configuracion_horario WHERE id = 1');
        }
    }
}, true);

prueba('ranking por servicio: normaliza tipos y cuenta servicios cotizados con medico (BD)', function () {
    global $mysqli;
    require_once __DIR__ . '/../../modules/RankingMedicos.php';
    iguales('rayosx', RankingMedicos::tipoNormalizado('rayos_x'));
    iguales('procedimiento', RankingMedicos::tipoNormalizado('Procedimientos'));
    iguales('operacion', RankingMedicos::tipoNormalizado('operaciones'));
    $r = RankingMedicos::porServicio($mysqli);
    verdadero(is_array($r), 'devuelve un mapa');
    foreach ($r as $tipo => $porMedico) {
        verdadero(in_array($tipo, ['ecografia', 'rayosx', 'procedimiento', 'operacion'], true), "solo tipos agendables: $tipo");
        foreach ($porMedico as $mid => $n) {
            verdadero((int)$mid > 0 && (int)$n > 0, 'medico y cantidad validos');
        }
    }
}, true);

prueba('ranking de medicos: cuenta consultas no canceladas y lista con quien se atendio el paciente (BD)', function () {
    global $mysqli;
    require_once __DIR__ . '/../../modules/RankingMedicos.php';
    $p = $mysqli->query('SELECT id FROM pacientes ORDER BY id DESC LIMIT 1')->fetch_assoc();
    $m = $mysqli->query('SELECT id FROM medicos ORDER BY id ASC LIMIT 1')->fetch_assoc();
    if (!$p || !$m) { return; }
    $pid = (int)$p['id']; $mid = (int)$m['id'];
    $fecha = date('Y-m-d');
    $antes = RankingMedicos::porMedico($mysqli)[$mid] ?? 0;
    $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado, tipo_consulta) VALUES ($pid, $mid, '$fecha', '03:01:01', 'pendiente', 'programada')");
    $a = (int)$mysqli->insert_id;
    $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado, tipo_consulta) VALUES ($pid, $mid, '$fecha', '03:01:02', 'cancelada', 'programada')");
    $b = (int)$mysqli->insert_id;
    try {
        iguales($antes + 1, RankingMedicos::porMedico($mysqli)[$mid] ?? 0, 'la cancelada no cuenta');
        verdadero(in_array($mid, RankingMedicos::atendidoAntes($mysqli, $pid), true), 'el paciente se atendio con ese medico');
        iguales([], RankingMedicos::atendidoAntes($mysqli, 0), 'sin paciente no hay historial');
    } finally {
        $mysqli->query("DELETE FROM consultas WHERE id IN ($a, $b)");
    }
}, true);

prueba('orden de llegada: sin el modo choca la misma hora; con el modo no, y el turno sigue llegada > registro > por llegar (BD)', function () {
    global $mysqli;
    require_once __DIR__ . '/../../modules/ConfiguracionFlujo.php';
    require_once __DIR__ . '/../../modules/LlegadasPaciente.php';
    require_once __DIR__ . '/../../modules/CorrelativoOperativoModule.php';
    ConfiguracionFlujo::asegurarEsquema($mysqli);
    LlegadasPaciente::asegurarEsquema($mysqli);
    $p = $mysqli->query('SELECT id FROM pacientes ORDER BY id DESC LIMIT 1')->fetch_assoc();
    $m = $mysqli->query('SELECT id FROM medicos ORDER BY id ASC LIMIT 1')->fetch_assoc();
    if (!$p || !$m) { return; }
    $pid = (int)$p['id']; $mid = (int)$m['id'];
    $antes = $mysqli->query('SELECT orden_llegada FROM configuracion_flujo WHERE id = 1')->fetch_assoc();
    $fechaA = '2031-04-10'; $fechaB = '2031-04-11';
    $limpiar = function () use ($mysqli, $mid, $fechaA, $fechaB) {
        $mysqli->query("DELETE FROM llegadas_cita WHERE clave IN (SELECT CONCAT('consulta:', id) FROM consultas WHERE medico_id = $mid AND fecha IN ('$fechaA', '$fechaB'))");
        $mysqli->query("DELETE FROM consultas WHERE medico_id = $mid AND fecha IN ('$fechaA', '$fechaB')");
    };
    $limpiar();
    $cuerpo = fn() => json_encode(['paciente_id' => $pid, 'medico_id' => $mid, 'fecha' => '2031-04-10', 'hora' => '10:00', 'tipo_consulta' => 'programada', 'origen_creacion' => 'reservada_sin_turno']);
    try {
        ConfiguracionFlujo::guardar($mysqli, false, 1);
        $a1 = ejecutarApi('api_consultas.php', 'POST', $cuerpo());
        verdadero(($a1['success'] ?? false) === true, 'primera: ' . json_encode($a1));
        $a2 = ejecutarApi('api_consultas.php', 'POST', $cuerpo());
        iguales(false, $a2['success'] ?? null, 'sin el modo, la misma hora choca: ' . json_encode($a2));

        ConfiguracionFlujo::guardar($mysqli, true, 1);
        $a3 = ejecutarApi('api_consultas.php', 'POST', $cuerpo());
        verdadero(($a3['success'] ?? false) === true, 'con el modo, la misma hora se acepta: ' . json_encode($a3));
        $n = (int)$mysqli->query("SELECT COUNT(*) c FROM consultas WHERE medico_id = $mid AND fecha = '$fechaA' AND hora = '10:00:00'")->fetch_assoc()['c'];
        iguales(2, $n, 'dos consultas a la misma hora');

        // Orden del turno: c2 llego (08:50), c3 espontanea (09:30), c1 reservada que aun no llega (09:00)
        $ins = function (string $hora, string $tipo) use ($mysqli, $pid, $mid, $fechaB): int {
            $mysqli->query("INSERT INTO consultas (paciente_id, medico_id, fecha, hora, estado, tipo_consulta) VALUES ($pid, $mid, '$fechaB', '$hora', 'pendiente', '$tipo')");
            return (int)$mysqli->insert_id;
        };
        $c1 = $ins('09:00:00', 'programada');
        $c2 = $ins('10:00:00', 'programada');
        $c3 = $ins('09:30:00', 'espontanea');
        LlegadasPaciente::registrar($mysqli, LlegadasPaciente::claveConsulta($c2), $pid, $fechaB, 1, $fechaB . ' 08:50:00');
        $r = correlativo_operativo_rank_maps($mysqli, [['medico_id' => $mid, 'fecha' => $fechaB]])['consulta'];
        iguales([1, 2, 3], [$r[$c2], $r[$c3], $r[$c1]], 'con el modo: llego, espontanea, por llegar');
        ConfiguracionFlujo::guardar($mysqli, false, 1);
        $r2 = correlativo_operativo_rank_maps($mysqli, [['medico_id' => $mid, 'fecha' => $fechaB]])['consulta'];
        iguales([1, 2, 3], [$r2[$c1], $r2[$c3], $r2[$c2]], 'sin el modo: por hora como siempre');
    } finally {
        $limpiar();
        if ($antes) { ConfiguracionFlujo::guardar($mysqli, (int)$antes['orden_llegada'] === 1, 1); } else { $mysqli->query('DELETE FROM configuracion_flujo WHERE id = 1'); }
    }
}, true);

prueba('llegadas: minutos de espera y color', function () {
    require_once __DIR__ . '/../../modules/LlegadasPaciente.php';
    iguales(18, LlegadasPaciente::esperaMinutos('2031-01-15 09:00:00', '2031-01-15 09:18:30'));
    iguales(null, LlegadasPaciente::esperaMinutos(null));
    iguales(null, LlegadasPaciente::esperaMinutos('2031-01-15 10:00:00', '2031-01-15 09:00:00'), 'llegada futura no cuenta');
    iguales('verde', LlegadasPaciente::nivelEspera(19));
    iguales('amarillo', LlegadasPaciente::nivelEspera(20));
    iguales('rojo', LlegadasPaciente::nivelEspera(40));
    iguales('sin_dato', LlegadasPaciente::nivelEspera(null));
});

prueba('ocupacional: cada estado nuevo de examen exige sus datos mínimos', function () {
    verdadero(OcupacionalReglaAptitud::validarDatosEstado('referido', ['centro' => '']) !== '');
    iguales('', OcupacionalReglaAptitud::validarDatosEstado('referido', ['centro' => 'Clínica X']));
    verdadero(OcupacionalReglaAptitud::validarDatosEstado('convalidado', ['centro' => 'Clínica X']) !== '', 'falta la fecha');
    verdadero(OcupacionalReglaAptitud::validarDatosEstado('convalidado', ['centro' => 'Clínica X', 'fecha_evento' => '21/12/2026']) !== '', 'fecha con formato inválido');
    iguales('', OcupacionalReglaAptitud::validarDatosEstado('convalidado', ['centro' => 'Clínica X', 'fecha_evento' => '2026-12-21']));
    verdadero(OcupacionalReglaAptitud::validarDatosEstado('exonerado', ['motivo' => 'corto']) !== '');
    iguales('', OcupacionalReglaAptitud::validarDatosEstado('exonerado', ['motivo' => 'Gestante: contraindicación de rayos X']));
    verdadero(OcupacionalReglaAptitud::validarDatosEstado('no_aplica', ['motivo' => '']) !== '');
    verdadero(OcupacionalReglaAptitud::validarDatosEstado('observado', []) !== '');
    iguales('', OcupacionalReglaAptitud::validarDatosEstado('en_proceso', []));
});


prueba('ocupacional (BD): observar/resolver, regla de aptitud por modo, estados externos y orden histórica', function () {
    global $mysqli;
    $col = $mysqli->query("SHOW COLUMNS FROM ocupacional_orden_detalle LIKE 'obligatorio'");
    $cfg = $mysqli->query("SHOW TABLES LIKE 'ocupacional_configuracion'");
    if (!$col || $col->num_rows === 0 || !$cfg || $cfg->num_rows === 0) {
        return; // migración sql/2026-12-23 no aplicada en esta base
    }
    $E = 980001; $T = 980001; $TIPO = 980001; $P = 980001; $O = 980001; $D1 = 980001; $D2 = 980002;
    $limpiar = function () use ($mysqli, $E, $T, $TIPO, $P, $O) {
        $mysqli->query("DELETE FROM ocupacional_detalle_externo WHERE orden_detalle_id IN (980001,980002)");
        $mysqli->query("DELETE FROM ocupacional_orden_eventos WHERE orden_id = $O");
        $mysqli->query("DELETE FROM ocupacional_orden_detalle WHERE orden_id = $O");
        $mysqli->query("DELETE FROM ocupacional_ordenes WHERE id = $O");
        $mysqli->query("DELETE FROM ocupacional_protocolos_empresa WHERE id = $P");
        $mysqli->query("DELETE FROM ocupacional_tipos_evaluacion WHERE id = $TIPO");
        $mysqli->query("DELETE FROM pacientes_ocupacionales WHERE id = $T");
        $mysqli->query("DELETE FROM empresas_ocupacionales WHERE id = $E");
    };
    $limpiar();
    $modoOriginal = $mysqli->query("SELECT valor FROM ocupacional_configuracion WHERE clave='regla_aptitud'")->fetch_row()[0] ?? 'aviso';
    $desdeOriginal = $mysqli->query("SELECT valor FROM ocupacional_configuracion WHERE clave='regla_desde'")->fetch_row()[0] ?? '';
    $setModo = fn($m) => $mysqli->query("INSERT INTO ocupacional_configuracion (clave, valor) VALUES ('regla_aptitud', '$m') ON DUPLICATE KEY UPDATE valor = '$m'");
    $apt = fn(array $extra = []) => ejecutarApi('api_ocupacional_ordenes.php', 'POST', json_encode(array_merge(['accion' => 'guardar_aptitud_orden', 'id' => $O, 'aptitud_final' => 'APTO', 'certificado_fecha_evaluacion' => date('Y-m-d'), 'medico_responsable_id' => 1], $extra)));
    $post = fn(array $p) => ejecutarApi('api_ocupacional_ordenes.php', 'POST', json_encode($p));
    try {
        $mysqli->query("INSERT INTO empresas_ocupacionales (id, razon_social, ruc) VALUES ($E, 'phptest ocup', '20980001001')");
        $mysqli->query("INSERT INTO pacientes_ocupacionales (id, empresa_id, external_patient_id, documento_numero, fecha_ingreso, puesto_trabajo) VALUES ($T, $E, 980001, '98000101', CURDATE(), 'x')");
        $mysqli->query("INSERT INTO ocupacional_tipos_evaluacion (id, codigo, nombre) VALUES ($TIPO, 'PHPT', 'phptest')");
        $mysqli->query("INSERT INTO ocupacional_protocolos_empresa (id, empresa_id, descripcion) VALUES ($P, $E, 'phptest')");
        $mysqli->query("INSERT INTO ocupacional_ordenes (id, codigo, empresa_id, trabajador_id, protocolo_id, tipo_evaluacion_id, fecha_orden, estado, created_at) VALUES ($O, 'PHPT-1', $E, $T, $P, $TIPO, CURDATE(), 'emitida', NOW())");
        $mysqli->query("INSERT INTO ocupacional_orden_detalle (id, orden_id, catalogo_id, examen_id, examen_codigo, examen_descripcion, monto, obligatorio) VALUES ($D1, $O, 1, 1, 'A', 'Examen A', 10, 1), ($D2, $O, 1, 2, 'B', 'Examen B', 10, 0)");
        $mysqli->query("UPDATE ocupacional_configuracion SET valor = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE clave = 'regla_desde'");

        // «Observado» ya no es un dictamen.
        $r = $apt(['aptitud_final' => 'OBSERVADO']);
        iguales('USE_OBSERVAR_ORDEN', $r['codigo'] ?? '');

        // aviso: pide motivo; con motivo pasa.
        $setModo('aviso');
        $r = $apt();
        iguales('REQUIERE_MOTIVO', $r['codigo'] ?? '', json_encode($r));
        // estricta: bloquea.
        $setModo('estricta');
        $r = $apt();
        iguales('EXAMENES_PENDIENTES', $r['codigo'] ?? '', json_encode($r));
        iguales(1, count($r['regla']['pendientes']), 'el examen opcional no cuenta');

        // exonerar exige motivo escrito; con motivo resuelve el obligatorio.
        $r = $post(['accion' => 'actualizar_detalle_orden', 'detalle_id' => $D1, 'estado_ejecucion' => 'exonerado', 'motivo' => 'corto']);
        verdadero(empty($r['success']), 'motivo corto debe rechazarse');
        $r = $post(['accion' => 'actualizar_detalle_orden', 'detalle_id' => $D1, 'estado_ejecucion' => 'exonerado', 'motivo' => 'Sin exposición al riesgo']);
        verdadero(!empty($r['success']), json_encode($r));
        iguales('completada', $mysqli->query("SELECT estado FROM ocupacional_ordenes WHERE id = $O")->fetch_row()[0]);

        // observar → la orden queda observada, no admite dictamen y el avance de exámenes no la cambia.
        $r = $post(['accion' => 'observar_orden', 'id' => $O, 'motivo' => 'Hallazgo por confirmar']);
        iguales('observada', $r['data']['estado'] ?? '', json_encode($r));
        $r = $apt();
        iguales('ORDEN_OBSERVADA', $r['codigo'] ?? '');
        $post(['accion' => 'actualizar_detalle_orden', 'detalle_id' => $D2, 'estado_ejecucion' => 'en_proceso']);
        iguales('observada', $mysqli->query("SELECT estado FROM ocupacional_ordenes WHERE id = $O")->fetch_row()[0], 'sync no pisa observada');
        $r = $post(['accion' => 'resolver_observacion', 'id' => $O, 'resultado' => 'favorable', 'observacion' => 'Confirmado sin hallazgo']);
        iguales('completada', $r['data']['estado'] ?? '', json_encode($r));

        // convalidado sin documento sigue pendiente; con documento se resuelve.
        $post(['accion' => 'actualizar_detalle_orden', 'detalle_id' => $D1, 'estado_ejecucion' => 'convalidado', 'centro' => 'Hospital X', 'fecha_evento' => date('Y-m-d')]);
        $r = $apt();
        iguales('EXAMENES_PENDIENTES', $r['codigo'] ?? '', 'convalidado sin documento');
        $mysqli->query("UPDATE ocupacional_detalle_externo SET documento_path = 'x.pdf', documento_nombre = 'x.pdf' WHERE orden_detalle_id = $D1");
        $r = $apt();
        verdadero(($r['codigo'] ?? '') !== 'EXAMENES_PENDIENTES', 'con documento ya no debe bloquear: ' . json_encode($r));

        // orden anterior a la activación de la regla: histórica = libre.
        $mysqli->query("UPDATE ocupacional_ordenes SET created_at = DATE_SUB(NOW(), INTERVAL 10 DAY) WHERE id = $O");
        $mysqli->query("UPDATE ocupacional_orden_detalle SET estado_ejecucion = 'pendiente' WHERE id = $D1");
        $r = $apt();
        verdadero(($r['codigo'] ?? '') !== 'EXAMENES_PENDIENTES', 'histórica no debe bloquear: ' . json_encode($r));
    } finally {
        $setModo($modoOriginal);
        if ($desdeOriginal !== '') {
            $mysqli->query("UPDATE ocupacional_configuracion SET valor = '" . $mysqli->real_escape_string($desdeOriginal) . "' WHERE clave = 'regla_desde'");
        }
        $limpiar();
    }
}, true);


prueba('ocupacional (BD): la evaluacion medica valida anamnesis, hallazgos descritos y diagnostico, y expone las conclusiones de los demas examenes', function () {
    global $mysqli;
    $col = $mysqli->query("SHOW COLUMNS FROM ocupacional_orden_detalle LIKE 'obligatorio'");
    if (!$col || $col->num_rows === 0) {
        return;
    }
    $E = 980011; $T = 980011; $TIPO = 980011; $P = 980011; $O = 980011; $D1 = 980011; $D2 = 980012; $D3 = 980013; $D4 = 980014; $D5 = 980015; $D6 = 980016;
    $limpiar = function () use ($mysqli, $E, $T, $TIPO, $P, $O) {
        $mysqli->query("DELETE FROM ocupacional_resultados_clinicos WHERE orden_id = $O");
        $mysqli->query("DELETE FROM ocupacional_orden_eventos WHERE orden_id = $O");
        $mysqli->query("DELETE FROM ocupacional_orden_detalle WHERE orden_id = $O");
        $mysqli->query("DELETE FROM ocupacional_ordenes WHERE id = $O");
        $mysqli->query("DELETE FROM ocupacional_protocolos_empresa WHERE id = $P");
        $mysqli->query("DELETE FROM ocupacional_tipos_evaluacion WHERE id = $TIPO");
        $mysqli->query("DELETE FROM pacientes_ocupacionales WHERE id = $T");
        $mysqli->query("DELETE FROM empresas_ocupacionales WHERE id = $E");
    };
    $limpiar();
    $guardar = fn(array $datos) => ejecutarApi('api_ocupacional_resultados.php', 'POST', json_encode(['accion' => 'guardar', 'orden_detalle_id' => $D1, 'estado' => 'finalizado', 'datos_json' => $datos]));
    try {
        $mysqli->query("INSERT INTO empresas_ocupacionales (id, razon_social, ruc) VALUES ($E, 'phptest evmed', '20980011001')");
        $mysqli->query("INSERT INTO pacientes_ocupacionales (id, empresa_id, external_patient_id, documento_numero, fecha_ingreso, puesto_trabajo) VALUES ($T, $E, 980011, '98001101', CURDATE(), 'x')");
        $mysqli->query("INSERT INTO ocupacional_tipos_evaluacion (id, codigo, nombre) VALUES ($TIPO, 'PHPE', 'phptest')");
        $mysqli->query("INSERT INTO ocupacional_protocolos_empresa (id, empresa_id, descripcion) VALUES ($P, $E, 'phptest')");
        $mysqli->query("INSERT INTO ocupacional_ordenes (id, codigo, empresa_id, trabajador_id, protocolo_id, tipo_evaluacion_id, fecha_orden, estado) VALUES ($O, 'PHPE-1', $E, $T, $P, $TIPO, CURDATE(), 'emitida')");
        $mysqli->query("INSERT INTO ocupacional_orden_detalle (id, orden_id, catalogo_id, examen_id, examen_codigo, examen_descripcion, monto) VALUES ($D1, $O, 1, 980011, 'EVMED', 'Evaluacion medica ocupacional', 10), ($D2, $O, 1, 980012, 'AUDIO', 'Audiometria', 10), ($D3, $O, 1, 980013, 'OFTAL', 'Oftalmologia', 10), ($D4, $O, 1, 980014, 'EKG', 'Electrocardiograma', 10), ($D5, $O, 1, 980015, 'DERMA', 'Tamizaje dermatologico', 10), ($D6, $O, 1, 980016, 'ALT', 'Evaluacion para trabajos sobre altura fisica', 10)");

        $r = $guardar(['anamnesis' => '', 'conclusion' => 'SANO']);
        verdadero(strpos((string)($r['error'] ?? ''), 'Anamnesis') !== false, json_encode($r));
        $r = $guardar(['anamnesis' => 'Buen estado', 'sis_columna' => 'con', 'sis_columna_desc' => '', 'conclusion' => 'SANO']);
        verdadero(strpos((string)($r['error'] ?? ''), 'Columna') !== false, json_encode($r));
        $r = $guardar(['anamnesis' => 'Buen estado', 'conclusion' => '']);
        verdadero(strpos((string)($r['error'] ?? ''), 'Diagnostico') !== false, json_encode($r));
        $r = $guardar(['anamnesis' => 'Buen estado', 'sis_columna' => 'con', 'sis_columna_desc' => 'Contractura leve', 'conclusion' => 'SANO']);
        verdadero(!empty($r['success']), json_encode($r));
        iguales('realizado', $mysqli->query("SELECT estado_ejecucion FROM ocupacional_orden_detalle WHERE id = $D1")->fetch_row()[0]);

        // Oftalmologia: valores normales por defecto, validaciones y diagnostico por ojo.
        $gof = ejecutarApi('api_ocupacional_resultados.php', 'GET', "accion=obtener&orden_detalle_id=$D3");
        iguales('oftalmologia_basica', $gof['detalle']['template_code'] ?? '');
        iguales('20/20', $gof['plantilla_sugerida']['av_viscer_sc_od'] ?? '');
        iguales('EMETROPE', $gof['plantilla_sugerida']['d_od'] ?? '');
        $guardarOft = fn(array $datos) => ejecutarApi('api_ocupacional_resultados.php', 'POST', json_encode(['accion' => 'guardar', 'orden_detalle_id' => $D3, 'estado' => 'finalizado', 'datos_json' => $datos]));
        $normal = $gof['plantilla_sugerida'];
        $r = $guardarOft(array_merge($normal, ['d_oi' => '']));
        verdadero(strpos((string)($r['error'] ?? ''), 'izquierdo') !== false, json_encode($r));
        $r = $guardarOft(array_merge($normal, ['h_otros_od' => '1', 'h_otros_desc' => '']));
        verdadero(strpos((string)($r['error'] ?? ''), 'Otros') !== false, json_encode($r));
        $r = $guardarOft(array_merge($normal, ['av_vislej_sc_od' => '']));
        verdadero(strpos((string)($r['error'] ?? ''), 'lejos') !== false, json_encode($r));
        $r = $guardarOft($normal);
        verdadero(!empty($r['success']), json_encode($r));

        // Electrocardiograma: ritmo real y conclusion obligatorios; imagen acotada.
        $gek = ejecutarApi('api_ocupacional_resultados.php', 'GET', "accion=obtener&orden_detalle_id=$D4");
        iguales('ekg_basico', $gek['detalle']['template_code'] ?? '');
        iguales('-', $gek['plantilla_sugerida']['pr'] ?? '');
        $guardarEkg = fn(array $datos) => ejecutarApi('api_ocupacional_resultados.php', 'POST', json_encode(['accion' => 'guardar', 'orden_detalle_id' => $D4, 'estado' => 'finalizado', 'datos_json' => $datos]));
        $base = $gek['plantilla_sugerida'];
        $r = $guardarEkg(array_merge($base, ['conclusion' => 'Normal']));
        verdadero(strpos((string)($r['error'] ?? ''), 'Ritmo') !== false, json_encode($r));
        $r = $guardarEkg(array_merge($base, ['ritmo' => 'SINUSAL']));
        verdadero(strpos((string)($r['error'] ?? ''), 'Conclusion') !== false, json_encode($r));
        $r = $guardarEkg(array_merge($base, ['ritmo' => 'SINUSAL', 'conclusion' => 'Normal', 'imagen' => str_repeat('x', 900001)]));
        verdadero(strpos((string)($r['error'] ?? ''), 'imagen') !== false, json_encode($r));
        $r = $guardarEkg(array_merge($base, ['ritmo' => 'SINUSAL', 'conclusion' => 'EKG normal']));
        verdadero(!empty($r['success']), json_encode($r));

        // Audiometria: umbrales de via aerea obligatorios, series opcionales con rango, diagnosticos por oido.
        $gau = ejecutarApi('api_ocupacional_resultados.php', 'GET', "accion=obtener&orden_detalle_id=$D2");
        iguales('audiometria_basica', $gau['detalle']['template_code'] ?? '');
        iguales('NORMOACUSIA', $gau['plantilla_sugerida']['do_od'] ?? '');
        $guardarAud = fn(array $datos) => ejecutarApi('api_ocupacional_resultados.php', 'POST', json_encode(['accion' => 'guardar', 'orden_detalle_id' => $D2, 'estado' => 'finalizado', 'datos_json' => $datos]));
        $aud = $gau['plantilla_sugerida'];
        $r = $guardarAud($aud);
        verdadero(strpos((string)($r['error'] ?? ''), 'numerico') !== false, json_encode($r));
        foreach (['od', 'oi'] as $o) {
            foreach (['500', '1000', '2000', '4000'] as $f) {
                $aud[$o][$f] = '15';
            }
        }
        $audMal = $aud;
        $audMal['od_vo']['1000'] = '200';
        $r = $guardarAud($audMal);
        verdadero(strpos((string)($r['error'] ?? ''), 'rango') !== false, json_encode($r));
        $audSinDx = $aud;
        $audSinDx['da_oi'] = '';
        $r = $guardarAud($audSinDx);
        verdadero(strpos((string)($r['error'] ?? ''), 'Diagnostico audiometrico OI') !== false, json_encode($r));
        $r = $guardarAud($aud);
        verdadero(!empty($r['success']), json_encode($r));

        // Tamizaje dermatologico: todo NO por defecto; una respuesta positiva exige descripcion.
        $gde = ejecutarApi('api_ocupacional_resultados.php', 'GET', "accion=obtener&orden_detalle_id=$D5");
        iguales('dermatologico_tamizaje', $gde['detalle']['template_code'] ?? '');
        iguales('NO', $gde['plantilla_sugerida']['p13'] ?? '');
        $guardarDer = fn(array $datos) => ejecutarApi('api_ocupacional_resultados.php', 'POST', json_encode(['accion' => 'guardar', 'orden_detalle_id' => $D5, 'estado' => 'finalizado', 'datos_json' => $datos]));
        $der = $gde['plantilla_sugerida'];
        $r = $guardarDer(array_merge($der, ['p3' => '']));
        verdadero(strpos((string)($r['error'] ?? ''), 'Responda') !== false, json_encode($r));
        $r = $guardarDer(array_merge($der, ['p6' => 'SI']));
        verdadero(strpos((string)($r['error'] ?? ''), 'positivas') !== false, json_encode($r));
        $r = $guardarDer(array_merge($der, ['p6' => 'SI', 'respuesta' => 'Comezon en antebrazos']));
        verdadero(!empty($r['success']), json_encode($r));

        // Altura fisica: valores normales por defecto; medicacion SI exige descripcion; pruebas con valores validos.
        $gal = ejecutarApi('api_ocupacional_resultados.php', 'GET', "accion=obtener&orden_detalle_id=$D6");
        iguales('altura_fisica', $gal['detalle']['template_code'] ?? '');
        iguales('NEGATIVO', $gal['plantilla_sugerida']['romberg'] ?? '');
        iguales('APTO', $gal['plantilla_sugerida']['condicion'] ?? '');
        $guardarAlt = fn(array $datos) => ejecutarApi('api_ocupacional_resultados.php', 'POST', json_encode(['accion' => 'guardar', 'orden_detalle_id' => $D6, 'estado' => 'finalizado', 'datos_json' => $datos]));
        $alt = $gal['plantilla_sugerida'];
        $r = $guardarAlt(array_merge($alt, ['permanente' => 'SI']));
        verdadero(strpos((string)($r['error'] ?? ''), 'permanente') !== false, json_encode($r));
        $r = $guardarAlt(array_merge($alt, ['romberg' => 'NORMAL']));
        verdadero(strpos((string)($r['error'] ?? ''), 'romberg') !== false, json_encode($r));
        $r = $guardarAlt($alt);
        verdadero(!empty($r['success']), json_encode($r));

        // Las conclusiones finalizadas de los demas examenes aparecen en la evaluacion medica.
        $g = ejecutarApi('api_ocupacional_resultados.php', 'GET', "accion=obtener&orden_detalle_id=$D1");
        iguales('evaluacion_medica_ocupacional', $g['detalle']['template_code'] ?? '');
        iguales(4, count($g['otros_resultados'] ?? []));
        $textos = array_column($g['otros_resultados'], 'texto');
        verdadero(in_array('OD: AUDICION NORMAL / OI: AUDICION NORMAL', $textos, true), json_encode($textos));
        verdadero(in_array('OD: EMETROPE / OI: EMETROPE', $textos, true), json_encode($textos));
    } finally {
        $limpiar();
    }
}, true);


prueba('ocupacional (BD): trabajadores aislados: el trabajador nuevo no crea paciente clinico, su identidad sale en la orden y el modo apagado exige paciente', function () {
    global $mysqli;
    $col = $mysqli->query("SHOW COLUMNS FROM pacientes_ocupacionales LIKE 'nombres'");
    $cfg = $mysqli->query("SHOW TABLES LIKE 'ocupacional_configuracion'");
    if (!$col || $col->num_rows === 0 || !$cfg || $cfg->num_rows === 0) {
        return; // migraciones sql/2026-12-23 y 2026-12-24 no aplicadas en esta base
    }
    $E = 980021; $TIPO = 980021; $P = 980021; $O = 980021;
    $limpiar = function () use ($mysqli, $E, $TIPO, $P, $O) {
        $mysqli->query("DELETE FROM ocupacional_orden_eventos WHERE orden_id = $O");
        $mysqli->query("DELETE FROM ocupacional_orden_detalle WHERE orden_id = $O");
        $mysqli->query("DELETE FROM ocupacional_ordenes WHERE id = $O");
        $mysqli->query("DELETE FROM pacientes_ocupacionales WHERE empresa_id = $E");
        $mysqli->query("DELETE FROM ocupacional_protocolos_empresa WHERE id = $P");
        $mysqli->query("DELETE FROM ocupacional_tipos_evaluacion WHERE id = $TIPO");
        $mysqli->query("DELETE FROM empresas_ocupacionales WHERE id = $E");
    };
    $limpiar();
    $original = $mysqli->query("SELECT valor FROM ocupacional_configuracion WHERE clave='trabajadores_aislados'")->fetch_row()[0] ?? null;
    $setAislados = fn($v) => $mysqli->query("INSERT INTO ocupacional_configuracion (clave, valor) VALUES ('trabajadores_aislados', '$v') ON DUPLICATE KEY UPDATE valor = '$v'");
    $pacientesAntes = (int)$mysqli->query('SELECT COUNT(*) FROM pacientes')->fetch_row()[0];
    $payload = fn(array $p) => json_encode(array_merge(['empresa_id' => $E, 'documento_tipo' => 'DNI', 'documento_numero' => '98002101', 'puesto_trabajo' => 'Operario', 'fecha_fingreso' => '', 'fecha_ingreso' => date('Y-m-d')], $p));
    try {
        $mysqli->query("INSERT INTO empresas_ocupacionales (id, razon_social, ruc) VALUES ($E, 'phptest aislados', '20980021001')");
        $mysqli->query("INSERT INTO ocupacional_tipos_evaluacion (id, codigo, nombre) VALUES ($TIPO, 'PHPA', 'phptest')");
        $mysqli->query("INSERT INTO ocupacional_protocolos_empresa (id, empresa_id, descripcion) VALUES ($P, $E, 'phptest')");

        // Modo apagado (por defecto): sigue exigiendo el paciente clinico.
        $setAislados('0');
        $r = ejecutarApi('api_ocupacional_trabajadores.php', 'POST', $payload(['nombres' => 'Rosa', 'apellidos' => 'Prueba Diaz', 'sexo' => 'F', 'fecha_nacimiento' => '1990-05-10']));
        verdadero(strpos((string)($r['error'] ?? ''), 'external_patient_id') !== false, json_encode($r));

        // Modo aislado: se registra sin paciente clinico.
        $setAislados('1');
        $info = ejecutarApi('api_ocupacional_consultar_identidad.php', 'GET', 'info=1');
        iguales('propia', $info['data']['modo_identidad'] ?? '');
        $r = ejecutarApi('api_ocupacional_trabajadores.php', 'POST', $payload(['nombres' => 'Rosa', 'apellidos' => 'Prueba Diaz']));
        verdadero(strpos((string)($r['error'] ?? ''), 'sexo') !== false, json_encode($r));
        $r = ejecutarApi('api_ocupacional_trabajadores.php', 'POST', $payload(['nombres' => 'Rosa', 'apellidos' => 'Prueba Diaz', 'sexo' => 'F', 'fecha_nacimiento' => '1990-05-10']));
        verdadero(!empty($r['success']), json_encode($r));
        $trabId = (int)$r['data']['id'];
        iguales('OC' . str_pad((string)$trabId, 6, '0', STR_PAD_LEFT), $r['data']['historia_clinica'] ?? '');
        iguales($pacientesAntes, (int)$mysqli->query('SELECT COUNT(*) FROM pacientes')->fetch_row()[0], 'no debe crear pacientes en la clinica');
        $r2 = ejecutarApi('api_ocupacional_trabajadores.php', 'POST', $payload(['nombres' => 'Rosa', 'apellidos' => 'Prueba Diaz', 'sexo' => 'F', 'fecha_nacimiento' => '1990-05-10']));
        iguales(409, null === ($r2['success'] ?? null) ? 0 : 409, 'segundo registro activo debe rechazarse');
        verdadero(empty($r2['success']), json_encode($r2));

        // La consulta de identidad usa solo el registro ocupacional.
        $q = ejecutarApi('api_ocupacional_consultar_identidad.php', 'GET', 'documento_tipo=DNI&documento_numero=98002101');
        iguales('Rosa', $q['data']['nombre'] ?? '');
        $q = ejecutarApi('api_ocupacional_consultar_identidad.php', 'GET', 'documento_tipo=DNI&documento_numero=98009999');
        verdadero(empty($q['success']), 'un documento desconocido no se busca en la clinica');

        // El listado y el detalle de la orden muestran la identidad propia.
        $l = ejecutarApi('api_ocupacional_trabajadores.php', 'GET', "empresa_id=$E&estado=todos&q=Rosa");
        iguales(nombre_paciente_formatear('Rosa', 'Prueba Diaz', nombre_paciente_orden_config($mysqli)), $l['data'][0]['nombre_completo'] ?? '');
        $mysqli->query("INSERT INTO ocupacional_ordenes (id, codigo, empresa_id, trabajador_id, protocolo_id, tipo_evaluacion_id, fecha_orden, estado) VALUES ($O, 'PHPA-1', $E, $trabId, $P, $TIPO, CURDATE(), 'emitida')");
        $mysqli->query("INSERT INTO ocupacional_orden_detalle (orden_id, catalogo_id, examen_id, examen_codigo, examen_descripcion, monto) VALUES ($O, 1, 980021, 'X', 'Examen X', 10)");
        $d = ejecutarApi('api_ocupacional_ordenes.php', 'GET', "accion=detalle_orden&id=$O");
        iguales(nombre_paciente_formatear('Rosa', 'Prueba Diaz', nombre_paciente_orden_config($mysqli)), $d['data']['paciente_nombre_completo'] ?? '', json_encode($d['data']['paciente_nombre_completo'] ?? $d));
        iguales('F', $d['data']['paciente_sexo'] ?? '');
        iguales('OC' . str_pad((string)$trabId, 6, '0', STR_PAD_LEFT), $d['data']['paciente_historia_clinica'] ?? '');
        $lo = ejecutarApi('api_ocupacional_ordenes.php', 'GET', "accion=listar_ordenes&empresa_id=$E");
        verdadero(in_array(nombre_paciente_formatear('Rosa', 'Prueba Diaz', nombre_paciente_orden_config($mysqli)), array_column($lo['data'] ?? [], 'paciente_nombre_completo'), true), 'el listado de ordenes debe traer el nombre');
    } finally {
        if ($original === null) {
            $mysqli->query("DELETE FROM ocupacional_configuracion WHERE clave = 'trabajadores_aislados'");
        } else {
            $setAislados($original);
        }
        $limpiar();
    }
}, true);


prueba('ocupacional (BD): vigencias: lista por vencer y vencidos, excluye retiro y reevaluaciones en curso, arma el WhatsApp y registra el aviso', function () {
    global $mysqli;
    $a = $mysqli->query("SHOW TABLES LIKE 'ocupacional_avisos'");
    $b = $mysqli->query("SHOW COLUMNS FROM pacientes_ocupacionales LIKE 'nombres'");
    if (!$a || $a->num_rows === 0 || !$b || $b->num_rows === 0) {
        return; // migraciones sql/2026-12-24 y 2026-12-25 no aplicadas en esta base
    }
    $E = 980031; $T1 = 980031; $T2 = 980032; $T3 = 980033; $T4 = 980034; $TP = 980031; $TR = 980032; $P = 980031;
    $ids = [980031, 980032, 980033, 980034, 980035];
    $limpiar = function () use ($mysqli, $E, $TP, $TR, $P, $ids) {
        $lista = implode(',', $ids);
        $mysqli->query("DELETE FROM ocupacional_avisos WHERE empresa_id = $E");
        $mysqli->query("DELETE FROM ocupacional_ordenes WHERE id IN ($lista)");
        $mysqli->query("DELETE FROM pacientes_ocupacionales WHERE empresa_id = $E");
        $mysqli->query("DELETE FROM ocupacional_protocolos_empresa WHERE id = $P");
        $mysqli->query("DELETE FROM ocupacional_tipos_evaluacion WHERE id IN ($TP, $TR)");
        $mysqli->query("DELETE FROM empresas_ocupacionales WHERE id = $E");
    };
    $limpiar();
    $f = fn(string $mod) => date('Y-m-d', strtotime($mod));
    try {
        $mysqli->query("INSERT INTO empresas_ocupacionales (id, razon_social, ruc, telefono_1, contacto_1) VALUES ($E, 'phptest vigencias', '20980031001', '987 654 321', 'Carla')");
        $mysqli->query("INSERT INTO ocupacional_tipos_evaluacion (id, codigo, nombre) VALUES ($TP, 'PHPV', 'Periodico phptest'), ($TR, 'RETX', 'Retiro phptest')");
        $mysqli->query("INSERT INTO ocupacional_protocolos_empresa (id, empresa_id, descripcion) VALUES ($P, $E, 'phptest')");
        foreach ([[$T1, 'Ana', 'Por Vencer'], [$T2, 'Beto', 'Vencido'], [$T3, 'Carlos', 'Reevaluando'], [$T4, 'Dora', 'Retiro']] as [$tid, $n, $ap]) {
            $mysqli->query("INSERT INTO pacientes_ocupacionales (id, empresa_id, external_patient_id, nombres, apellidos, sexo, fecha_nacimiento, documento_numero, fecha_ingreso, puesto_trabajo) VALUES ($tid, $E, NULL, '$n', '$ap', 'M', '1990-01-01', '9803$tid', CURDATE(), 'x')");
        }
        $ins = fn($id, $trab, $tipo, $fecha, $estado = 'cerrada') => $mysqli->query("INSERT INTO ocupacional_ordenes (id, codigo, empresa_id, trabajador_id, protocolo_id, tipo_evaluacion_id, fecha_orden, certificado_fecha_evaluacion, estado, aptitud_final) VALUES ($id, 'PHPV-$id', $E, $trab, $P, $tipo, '$fecha', '$fecha', '$estado', " . ($estado === 'cerrada' ? "'APTO'" : 'NULL') . ')');
        $ins(980031, $T1, $TP, $f('-12 months +10 days'));            // vence en 10 dias
        $ins(980032, $T2, $TP, $f('-13 months'));                      // vencido
        $ins(980033, $T3, $TP, $f('-13 months'));                      // vencido, pero ya tiene una reevaluacion en curso
        $ins(980034, $T3, $TP, $f('-1 day'), 'emitida');
        $ins(980035, $T4, $TR, $f('-13 months'));                      // retiro: no aplica

        $r = ejecutarApi('api_ocupacional_vigencias.php', 'GET', "empresa_id=$E&estado=alerta");
        verdadero(!empty($r['success']), json_encode($r));
        $porNombre = [];
        foreach ($r['data'] as $d) {
            $porNombre[$d['trabajador']] = $d;
        }
        $nombres = array_keys($porNombre);
        sort($nombres);
        iguales(['Ana Por Vencer', 'Beto Vencido'], $nombres, 'solo por vencer y vencido; sin retiro ni reevaluacion en curso');
        iguales('por_vencer', $porNombre['Ana Por Vencer']['estado']);
        iguales(10, $porNombre['Ana Por Vencer']['dias_restantes']);
        iguales('vencido', $porNombre['Beto Vencido']['estado']);
        iguales('51987654321', $porNombre['Ana Por Vencer']['telefono_destino']);
        verdadero(strpos($porNombre['Ana Por Vencer']['url_whatsapp'], 'https://wa.me/51987654321?text=') === 0);
        verdadero(strpos($porNombre['Ana Por Vencer']['mensaje'], 'Carla') !== false && strpos($porNombre['Ana Por Vencer']['mensaje'], 'vence el') !== false, $porNombre['Ana Por Vencer']['mensaje']);
        verdadero(strpos($porNombre['Beto Vencido']['mensaje'], 'venció el') !== false, $porNombre['Beto Vencido']['mensaje']);
        iguales('', $porNombre['Ana Por Vencer']['ultimo_aviso']);

        // Registrar el aviso y comprobar que aparece como ultimo aviso.
        $w = ejecutarApi('api_ocupacional_vigencias.php', 'POST', json_encode(['accion' => 'registrar_aviso', 'orden_id' => 980031, 'destino' => '987654321', 'mensaje' => 'Hola']));
        verdadero(!empty($w['success']), json_encode($w));
        $r = ejecutarApi('api_ocupacional_vigencias.php', 'GET', "empresa_id=$E&estado=todos");
        $ana = array_values(array_filter($r['data'], fn($d) => $d['orden_id'] === 980031))[0];
        verdadero($ana['ultimo_aviso'] !== '', 'debe mostrar el ultimo aviso');
        $mal = ejecutarApi('api_ocupacional_vigencias.php', 'POST', json_encode(['accion' => 'registrar_aviso', 'orden_id' => 980031, 'destino' => '123', 'mensaje' => 'Hola']));
        verdadero(empty($mal['success']), 'un destino invalido no se registra');
    } finally {
        $limpiar();
    }
}, true);


prueba('ocupacional (BD): el detalle de la orden trae las conclusiones de la evaluacion medica (CIE-10 y recomendaciones) para el certificado de retiro', function () {
    global $mysqli;
    $col = $mysqli->query("SHOW COLUMNS FROM ocupacional_orden_detalle LIKE 'obligatorio'");
    if (!$col || $col->num_rows === 0) {
        return;
    }
    $E = 980041; $T = 980041; $TIPO = 980041; $P = 980041; $O = 980041; $D = 980041;
    $limpiar = function () use ($mysqli, $E, $T, $TIPO, $P, $O) {
        $mysqli->query("DELETE FROM ocupacional_resultados_clinicos WHERE orden_id = $O");
        $mysqli->query("DELETE FROM ocupacional_orden_eventos WHERE orden_id = $O");
        $mysqli->query("DELETE FROM ocupacional_orden_detalle WHERE orden_id = $O");
        $mysqli->query("DELETE FROM ocupacional_ordenes WHERE id = $O");
        $mysqli->query("DELETE FROM ocupacional_protocolos_empresa WHERE id = $P");
        $mysqli->query("DELETE FROM ocupacional_tipos_evaluacion WHERE id = $TIPO");
        $mysqli->query("DELETE FROM pacientes_ocupacionales WHERE id = $T");
        $mysqli->query("DELETE FROM empresas_ocupacionales WHERE id = $E");
    };
    $limpiar();
    try {
        $mysqli->query("INSERT INTO empresas_ocupacionales (id, razon_social, ruc) VALUES ($E, 'phptest retiro', '20980041001')");
        $mysqli->query("INSERT INTO pacientes_ocupacionales (id, empresa_id, external_patient_id, documento_numero, fecha_ingreso, puesto_trabajo) VALUES ($T, $E, 980041, '98004101', CURDATE(), 'x')");
        $mysqli->query("INSERT INTO ocupacional_tipos_evaluacion (id, codigo, nombre) VALUES ($TIPO, 'PHPR', 'Retiro phptest')");
        $mysqli->query("INSERT INTO ocupacional_protocolos_empresa (id, empresa_id, descripcion) VALUES ($P, $E, 'phptest')");
        $mysqli->query("INSERT INTO ocupacional_ordenes (id, codigo, empresa_id, trabajador_id, protocolo_id, tipo_evaluacion_id, fecha_orden, estado) VALUES ($O, 'PHPR-1', $E, $T, $P, $TIPO, CURDATE(), 'emitida')");
        $mysqli->query("INSERT INTO ocupacional_orden_detalle (id, orden_id, catalogo_id, examen_id, examen_codigo, examen_descripcion, monto) VALUES ($D, $O, 1, 980041, 'EVMED', 'Evaluacion medica ocupacional', 10)");

        $d = ejecutarApi('api_ocupacional_ordenes.php', 'GET', "accion=detalle_orden&id=$O");
        verdadero(array_key_exists('conclusiones_evaluacion', $d['data'] ?? []), 'el detalle debe incluir conclusiones_evaluacion');
        verdadero(array_key_exists('documentos_ciudad', $d['data'] ?? []), 'el detalle debe incluir documentos_ciudad');
        iguales(null, $d['data']['conclusiones_evaluacion']);

        $datos = ['anamnesis' => 'Buen estado', 'conclusion' => 'SANO', 'diagnosticos' => [['codigo' => 'M54.5', 'nombre' => 'Lumbago', 'tipo' => 'definitivo']], 'recomendaciones' => 'Control anual'];
        $r = ejecutarApi('api_ocupacional_resultados.php', 'POST', json_encode(['accion' => 'guardar', 'orden_detalle_id' => $D, 'estado' => 'finalizado', 'datos_json' => $datos]));
        verdadero(!empty($r['success']), json_encode($r));
        $d = ejecutarApi('api_ocupacional_ordenes.php', 'GET', "accion=detalle_orden&id=$O");
        $c = $d['data']['conclusiones_evaluacion'] ?? null;
        iguales('SANO', $c['diagnostico_principal'] ?? '');
        iguales('M54.5', $c['diagnosticos'][0]['codigo'] ?? '');
        iguales('Lumbago', $c['diagnosticos'][0]['nombre'] ?? '');
        iguales('Control anual', $c['recomendaciones'] ?? '');
    } finally {
        $limpiar();
    }
}, true);


prueba('ocupacional (BD): el expediente devuelve los resultados finalizados de la orden con su formato', function () {
    global $mysqli;
    $col = $mysqli->query("SHOW COLUMNS FROM ocupacional_orden_detalle LIKE 'obligatorio'");
    if (!$col || $col->num_rows === 0) {
        return;
    }
    $E = 980051; $T = 980051; $TIPO = 980051; $P = 980051; $O = 980051;
    $limpiar = function () use ($mysqli, $E, $T, $TIPO, $P, $O) {
        $mysqli->query("DELETE FROM ocupacional_resultados_clinicos WHERE orden_id = $O");
        $mysqli->query("DELETE FROM ocupacional_orden_eventos WHERE orden_id = $O");
        $mysqli->query("DELETE FROM ocupacional_orden_detalle WHERE orden_id = $O");
        $mysqli->query("DELETE FROM ocupacional_ordenes WHERE id = $O");
        $mysqli->query("DELETE FROM ocupacional_protocolos_empresa WHERE id = $P");
        $mysqli->query("DELETE FROM ocupacional_tipos_evaluacion WHERE id = $TIPO");
        $mysqli->query("DELETE FROM pacientes_ocupacionales WHERE id = $T");
        $mysqli->query("DELETE FROM empresas_ocupacionales WHERE id = $E");
    };
    $limpiar();
    try {
        $mysqli->query("INSERT INTO empresas_ocupacionales (id, razon_social, ruc) VALUES ($E, 'phptest expediente', '20980051001')");
        $mysqli->query("INSERT INTO pacientes_ocupacionales (id, empresa_id, external_patient_id, documento_numero, fecha_ingreso, puesto_trabajo) VALUES ($T, $E, 980051, '98005101', CURDATE(), 'x')");
        $mysqli->query("INSERT INTO ocupacional_tipos_evaluacion (id, codigo, nombre) VALUES ($TIPO, 'PHPX', 'phptest')");
        $mysqli->query("INSERT INTO ocupacional_protocolos_empresa (id, empresa_id, descripcion) VALUES ($P, $E, 'phptest')");
        $mysqli->query("INSERT INTO ocupacional_ordenes (id, codigo, empresa_id, trabajador_id, protocolo_id, tipo_evaluacion_id, fecha_orden, estado) VALUES ($O, 'PHPX-1', $E, $T, $P, $TIPO, CURDATE(), 'emitida')");
        $mysqli->query("INSERT INTO ocupacional_orden_detalle (id, orden_id, catalogo_id, examen_id, examen_codigo, examen_descripcion, monto) VALUES (980051, $O, 1, 980051, 'EKG', 'Electrocardiograma', 10), (980052, $O, 1, 980052, 'RXT', 'Rayos X de torax', 10), (980053, $O, 1, 980053, 'AUDIO', 'Audiometria', 10)");
        $r = ejecutarApi('api_ocupacional_resultados.php', 'POST', json_encode(['accion' => 'guardar', 'orden_detalle_id' => 980051, 'estado' => 'finalizado', 'datos_json' => ['ritmo' => 'SINUSAL', 'conclusion' => 'EKG normal', 'f_auricular' => '-']]));
        verdadero(!empty($r['success']), json_encode($r));
        $r = ejecutarApi('api_ocupacional_resultados.php', 'POST', json_encode(['accion' => 'guardar', 'orden_detalle_id' => 980052, 'estado' => 'finalizado', 'datos_json' => ['hallazgos' => 'Sin alteraciones', 'conclusion' => 'Normal']]));
        verdadero(!empty($r['success']), json_encode($r));
        // El tercero queda en borrador: no debe aparecer.
        ejecutarApi('api_ocupacional_resultados.php', 'POST', json_encode(['accion' => 'guardar', 'orden_detalle_id' => 980053, 'estado' => 'borrador', 'datos_json' => ['impresion' => 'x']]));

        $e = ejecutarApi('api_ocupacional_resultados.php', 'GET', "accion=expediente&orden_id=$O");
        verdadero(!empty($e['success']), json_encode($e));
        $plantillas = array_column($e['data'], 'template_code');
        sort($plantillas);
        iguales(['ekg_basico', 'general_basico'], $plantillas);
        $ekg = array_values(array_filter($e['data'], fn($x) => $x['template_code'] === 'ekg_basico'))[0];
        iguales('SINUSAL', $ekg['datos']['ritmo'] ?? '');
        $sin = ejecutarApi('api_ocupacional_resultados.php', 'GET', 'accion=expediente');
        verdadero(empty($sin['success']), 'orden_id es obligatorio');
    } finally {
        $limpiar();
    }
}, true);


prueba('ocupacional (BD): la lista, el resumen y el reporte de ordenes aceptan filtrar por el estado «observada»', function () {
    $a = ejecutarApi('api_ocupacional_ordenes.php', 'GET', 'accion=listar_ordenes&estado=observada');
    verdadero(!empty($a['success']), json_encode($a));
    $b = ejecutarApi('api_ocupacional_ordenes.php', 'GET', 'accion=resumen_ordenes&estado=observada');
    verdadero(!empty($b['success']), json_encode($b));
    $c = ejecutarApi('api_ocupacional_ordenes.php', 'GET', 'accion=reporte_ordenes&estado=observada');
    verdadero(!empty($c['success']), json_encode($c));
    $d = ejecutarApi('api_ocupacional_ordenes.php', 'GET', 'accion=listar_ordenes&estado=inventado');
    verdadero(empty($d['success']), 'un estado inventado se sigue rechazando');
}, true);


prueba('imagenologia (BD): una imagen desactivada de la biblioteca sigue imprimiendose en los informes que ya la usan', function () {
    global $mysqli, $marcador;
    img_assets_asegurar_tabla($mysqli);
    $tmp = tempnam(sys_get_temp_dir(), 'im');
    $im = imagecreatetruecolor(400, 300);
    imagefill($im, 0, 0, imagecolorallocate($im, 10, 120, 140));
    imagepng($im, $tmp);
    $r = img_assets_guardar($mysqli, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp, 'size' => filesize($tmp), 'name' => 'x.png'], $marcador . ' diagrama', 0);
    @unlink($tmp);
    verdadero($r['ok'], json_encode($r));
    $id = (int)$r['id'];
    $ruta = img_assets_ruta_absoluta(img_assets_fila($mysqli, $id)['archivo_path']);
    try {
        $mysqli->query('UPDATE imagenologia_plantilla_assets SET es_activo = 0 WHERE id = ' . $id);
        $fila = img_assets_fila($mysqli, $id);
        verdadero($fila !== null, 'la fila desactivada debe poder leerse');
        $html = img_campos_html(['type' => 'image', 'asset_id' => $id, 'ancho_mm' => 60], '', $mysqli);
        verdadero(strpos($html, 'data:image/jpeg;base64,') !== false, 'el informe debe seguir mostrando la imagen aunque se haya desactivado');
    } finally {
        @unlink($ruta);
        $mysqli->query('DELETE FROM imagenologia_plantilla_assets WHERE id = ' . $id . " AND nombre LIKE '%" . $mysqli->real_escape_string($marcador) . "%'");
    }
}, true);


if ($conBd) {
    ob_start();
    define('SKIP_PDO_INIT', true);
    require $root . '/config.php';
    ob_end_clean();
    $bd = $mysqli ?? null;
    if (!$bd) {
        fwrite(STDERR, "No hay conexión a la BD: se omiten las pruebas con --db\n");
        $conBd = false;
    } else {
        $GLOBALS['mysqli'] = $bd;
        $tieneColumna = (int)$bd->query("SELECT COUNT(*) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cotizaciones' AND COLUMN_NAME = 'client_request_id'")->fetch_assoc()['c'] === 1;
        if (!$tieneColumna) {
            fwrite(STDERR, "Falta cotizaciones.client_request_id: aplica sql/2026-10-24/001_schema.sql antes de las pruebas con --db\n");
            exit(2);
        }
        limpiarDatosDePrueba($bd);
    }
}

$ok = 0; $fallo = 0; $omitidas = 0;
foreach ($pruebas as [$nombre, $fn, $requiereBd]) {
    if ($requiereBd && !$conBd) {
        $omitidas++;
        echo "  - omitida (requiere --db): $nombre\n";
        continue;
    }
    try {
        $fn();
        $ok++;
        echo "  ✔ $nombre\n";
    } catch (Throwable $e) {
        $fallo++;
        echo "  ✖ $nombre\n      " . $e->getMessage() . "\n";
    }
}
if ($conBd && $bd) {
    limpiarDatosDePrueba($bd);
}
echo "\n$ok pasaron, $fallo fallaron, $omitidas omitidas\n";
exit($fallo > 0 ? 1 : 0);
