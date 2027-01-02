<?php
// Log de sesión solo en entornos locales para depuración
$host = $_SERVER['HTTP_HOST'] ?? '';
$hostLower = strtolower((string)$host);
$isCodespacesHost = strpos($hostLower, '.app.github.dev') !== false || strpos($hostLower, '.preview.app.github.dev') !== false;
$isLocal = $hostLower === 'localhost' || $hostLower === '127.0.0.1' || strpos($hostLower, 'localhost:') === 0 || $isCodespacesHost || strtolower(trim((string)(getenv('CODESPACES') ?: ''))) === 'true';
if ($isLocal) {
    file_put_contents(__DIR__ . '/debug_session.txt', date('Y-m-d H:i:s') . "\n" . print_r($_SESSION, true) . "\n", FILE_APPEND);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$scriptName = basename($_SERVER['SCRIPT_NAME'] ?? '');
$publicGetEndpoints = [
    'api_public_banners.php',
    'api_public_ofertas.php',
    'api_public_servicios.php',
];

if ($method === 'GET' && in_array($scriptName, $publicGetEndpoints, true)) {
    // Solo rutas públicas explícitas pueden resolverse sin sesión.
    return;
}

if (isset($_SESSION['usuario'])) {
    // Solo permitir acceso a roles permitidos de usuario
    $isExamenesLab = strpos($_SERVER['SCRIPT_NAME'], 'api_examenes_laboratorio.php') !== false;
    $isMedicamentos = strpos($_SERVER['SCRIPT_NAME'], 'api_medicamentos.php') !== false;
    $isCobros = strpos($_SERVER['SCRIPT_NAME'], 'api_cobros.php') !== false;
    $isIngresos = strpos($_SERVER['SCRIPT_NAME'], 'api_registrar_ingreso.php') !== false ||
                  strpos($_SERVER['SCRIPT_NAME'], 'api_ingresos_detalle.php') !== false ||
                  strpos($_SERVER['SCRIPT_NAME'], 'api_detalle_ingresos_hoy.php') !== false;
    $isCajaBasica = strpos($_SERVER['SCRIPT_NAME'], 'api_caja_abrir.php') !== false ||
                    strpos($_SERVER['SCRIPT_NAME'], 'api_caja_cerrar.php') !== false ||
                    strpos($_SERVER['SCRIPT_NAME'], 'api_caja_estado.php') !== false ||
                    strpos($_SERVER['SCRIPT_NAME'], 'api_caja_actual.php') !== false ||
                    strpos($_SERVER['SCRIPT_NAME'], 'api_caja_corregir_apertura.php') !== false;
    $isReabrirCaja = strpos($_SERVER['SCRIPT_NAME'], 'api_reabrir_caja.php') !== false ||
                     strpos($_SERVER['SCRIPT_NAME'], 'api_cajas_cerradas.php') !== false;
    $isHonorariosMedicos = strpos($_SERVER['SCRIPT_NAME'], 'api_honorarios_medicos') !== false ||
                          strpos($_SERVER['SCRIPT_NAME'], 'api_movimientos_honorarios.php') !== false;
    $isConsultas = strpos($_SERVER['SCRIPT_NAME'], 'api_consultas.php') !== false;
    $isDisponibilidadMedicos = strpos($_SERVER['SCRIPT_NAME'], 'api_disponibilidad_medicos.php') !== false;
    $isTarifas = strpos($_SERVER['SCRIPT_NAME'], 'api_tarifas.php') !== false;
    $isOrdenesLaboratorio = strpos($_SERVER['SCRIPT_NAME'], 'api_ordenes_laboratorio.php') !== false;
    $isOrdenesProcedimientos = strpos($_SERVER['SCRIPT_NAME'], 'api_ordenes_procedimientos.php') !== false;
    $isOrdenesImagen = strpos($_SERVER['SCRIPT_NAME'], 'api_ordenes_imagen.php') !== false;
    $isInformesImagenologia = strpos($_SERVER['SCRIPT_NAME'], 'api_imagenologia_informes.php') !== false;
    $isPlantillasImagenologia = strpos($_SERVER['SCRIPT_NAME'], 'api_imagenologia_plantillas.php') !== false;
    $isAssetsImagenologia = strpos($_SERVER['SCRIPT_NAME'], 'api_imagenologia_assets.php') !== false;
    $isGenerarPdfImagenologia = strpos($_SERVER['SCRIPT_NAME'], 'api_imagenologia_generar_pdf.php') !== false;
    $isGenerarPdfReceta = strpos($_SERVER['SCRIPT_NAME'], 'api_receta_generar_pdf.php') !== false;
    $isResultadosLaboratorio = strpos($_SERVER['SCRIPT_NAME'], 'api_resultados_laboratorio.php') !== false;
    $isContinuidadClinica = strpos($_SERVER['SCRIPT_NAME'], 'api_continuidad_clinica.php') !== false;
    $isTriaje = strpos($_SERVER['SCRIPT_NAME'], 'api_triaje.php') !== false;
    $isTratamientosEnfermeria = strpos($_SERVER['SCRIPT_NAME'], 'api_tratamientos_enfermeria.php') !== false
        || strpos($_SERVER['SCRIPT_NAME'], 'api_tratamientos_ejecucion.php') !== false;
    $isRecetaSugerencias = strpos($_SERVER['SCRIPT_NAME'], 'api_receta_sugerencias.php') !== false;
    $isRecetaProtocolos = strpos($_SERVER['SCRIPT_NAME'], 'api_receta_protocolos.php') !== false;
    $isRecomendacionesProtocolos = strpos($_SERVER['SCRIPT_NAME'], 'api_recomendaciones_protocolos.php') !== false;
    
    $rolesPermitidos = ['administrador', 'quimico', 'laboratorio', 'laboratorista', 'recepcionista'];
    // Hospitalización: enfermería y médico entran; el propio endpoint valida módulo, rol y privilegios por acción.
    if (strpos($_SERVER['SCRIPT_NAME'], 'api_hospitalizacion.php') !== false) {
        $rolesPermitidos[] = 'enfermero';
        $rolesPermitidos[] = 'medico';
    }
    
    // Permitir a recepcionistas hacer cobros/ventas, gestionar ingresos, operaciones básicas de caja y honorarios médicos
    if ($isCobros || $isIngresos || $isCajaBasica || $isHonorariosMedicos) {
        $rolesPermitidos[] = 'recepcionista';
    }
    
    // Solo administradores pueden reabrir cajas
    if ($isReabrirCaja && $_SESSION['usuario']['rol'] !== 'administrador') {
        http_response_code(403);
        echo json_encode(['error' => 'Solo administradores pueden reabrir cajas']);
        exit;
    }
    
    // Para honorarios médicos: definir permisos específicos por rol
    if ($isHonorariosMedicos) {
        $usuarioRol = $_SESSION['usuario']['rol'];
        $isConfiguracionHonorarios = strpos($_SERVER['SCRIPT_NAME'], 'api_honorarios_medicos') !== false;
        $isMovimientosHonorarios = strpos($_SERVER['SCRIPT_NAME'], 'api_movimientos_honorarios.php') !== false;
        
        // ADMINISTRADOR: Acceso completo a configuración Y gestión de pagos
        if ($usuarioRol === 'administrador') {
            // Acceso total permitido - no hay restricciones
        }
        // RECEPCIONISTA: Solo gestión de pagos, NO configuración
        elseif ($usuarioRol === 'recepcionista') {
            // Recepcionistas NO pueden modificar configuraciones de honorarios (solo administradores)
            if ($isConfiguracionHonorarios && $method !== 'GET') {
                http_response_code(403);
                echo json_encode(['error' => 'Solo administradores pueden configurar honorarios médicos']);
                exit;
            }
            // Recepcionistas SÍ pueden gestionar movimientos de honorarios (consultar, marcar como pagado)
        }
    }
    
    if ($isExamenesLab || $isMedicamentos) {
        $rolesPermitidos[] = 'medico';
    }
    if (
        $isConsultas ||
        $isDisponibilidadMedicos ||
        $isOrdenesLaboratorio ||
        $isOrdenesProcedimientos ||
        $isOrdenesImagen ||
        $isInformesImagenologia ||
        $isGenerarPdfImagenologia ||
        $isGenerarPdfReceta ||
        $isResultadosLaboratorio
        || $isRecetaSugerencias
        || $isRecetaProtocolos
        || $isRecomendacionesProtocolos
    ) {
        $rolesPermitidos[] = 'medico';
    }
    if (($isPlantillasImagenologia || $isAssetsImagenologia) && $method === 'GET') {
        $rolesPermitidos[] = 'medico';
    }
    // Foto del paciente: la ven (solo lectura) médicos y enfermería; subir o quitar queda para recepción y administración.
    $isPacienteFoto = strpos($_SERVER['SCRIPT_NAME'], 'api_paciente_foto.php') !== false;
    if ($isPacienteFoto && $method === 'GET') {
        $rolesPermitidos[] = 'medico';
        $rolesPermitidos[] = 'enfermero';
    }
    if ($isContinuidadClinica) {
        $rolesPermitidos[] = 'medico';
    }
    // Enfermería necesita consultar listado de consultas para el módulo de triaje.
    // Se limita a lectura GET de api_consultas.php.
    if ($isConsultas && $method === 'GET') {
        $rolesPermitidos[] = 'enfermero';
    }
    // Medicos pueden consultar tarifas para solicitar/cotizar servicios de imagen,
    // pero la gestion (POST/PUT/DELETE) sigue restringida por rol.
    if ($isTarifas && $method === 'GET') {
        $rolesPermitidos[] = 'medico';
    }
    if ($isTriaje) {
        $rolesPermitidos[] = 'enfermero';
        $rolesPermitidos[] = 'medico';
    }
    if ($isTratamientosEnfermeria) {
        $rolesPermitidos[] = 'enfermero';
        $rolesPermitidos[] = 'medico';
    }
    // Permitir acceso a médicos solo para api_historia_clinica.php
    $isHistoriaClinica = strpos($_SERVER['SCRIPT_NAME'], 'api_historia_clinica.php') !== false;
    if ($isHistoriaClinica) {
        $rolesPermitidos[] = 'medico';
    }
    if (!in_array($_SESSION['usuario']['rol'], $rolesPermitidos)) {
        http_response_code(403);
        echo json_encode(['error' => 'No autorizado']);
        exit;
    }
} elseif (isset($_SESSION['medico_id'])) {
    // Médico logueado: acceso permitido
    // Puedes agregar validaciones adicionales aquí si lo necesitas
} else {
    http_response_code(401);
    echo json_encode(['error' => 'No autenticado']);
    exit;
}