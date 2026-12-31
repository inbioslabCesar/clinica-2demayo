<?php
/**
 * API: Generar PDF de Informe de Imagenología
 * Propósito: Generar PDF que combina texto del informe + imágenes del examen
 * 
 * POST /api_imagenologia_generar_pdf.php
 * Body: { informe_id: 456 }
 *
 * Modo interno: PortalPaciente::generarPdfImagenologia() lo incluye definiendo IMAGENOLOGIA_PDF_INTERNO y
 * $informeIdInterno (el paciente ya fue validado por el portal). En ese modo no exige sesión de personal,
 * no emite cabeceras ni JSON y devuelve el array de resultado en lugar de terminar el script.
 */

$pdfInterno = defined('IMAGENOLOGIA_PDF_INTERNO');

require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/config.php';
if (!$pdfInterno) {
    require_once __DIR__ . '/auth_check.php';
}
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/imagenologia_encoding.php';
require_once __DIR__ . '/modules/EpisodioAtencionModule.php';
require_once __DIR__ . '/modules/LogoParaPdf.php';
require_once __DIR__ . '/modules/MedicoEspecialidadesModule.php';
require_once __DIR__ . '/modules/ImagenologiaCamposModule.php';
require_once __DIR__ . '/modules/NombrePacienteModule.php';
require_once __DIR__ . '/modules/ImagenologiaEncabezadoModule.php';
require_once __DIR__ . '/modules/ImagenologiaAssetsModule.php';

use Mpdf\Mpdf;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;

if (!$pdfInterno) {
    header('Content-Type: application/json; charset=utf-8');

    // Validar autenticación
    $usuario = $_SESSION['usuario'] ?? $_SESSION['medico'] ?? null;
    $usuarioId = (int)($usuario['id'] ?? 0);
    $usuarioNombre = trim((string)($usuario['nombre'] ?? 'Sistema'));
    $rol = strtolower(trim((string)($usuario['rol'] ?? '')));

    $recepcionPuedeInformar = false;
    if ($rol === 'recepcionista') {
        $permisosSesion = $usuario['permisos'] ?? [];
        if (is_string($permisosSesion)) {
            $dec = json_decode($permisosSesion, true);
            $permisosSesion = is_array($dec) ? $dec : explode(',', $permisosSesion);
        }
        $permisosSesion = is_array($permisosSesion) ? array_map(fn($p) => trim((string)$p), $permisosSesion) : [];
        $recepcionPuedeInformar = in_array('informar_imagenologia', $permisosSesion, true);
    }

    if (!$usuario || !(in_array($rol, ['medico', 'administrador']) || $recepcionPuedeInformar)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Acceso denegado']);
        exit;
    }

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Método no permitido']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $informeId = (int)($input['informe_id'] ?? 0);
} else {
    $usuarioId = 0;
    $usuarioNombre = 'Portal del paciente';
    $informeId = (int)($informeIdInterno ?? 0);
}

if ($informeId <= 0) {
    if ($pdfInterno) {
        return null;
    }
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'informe_id es requerido']);
    exit;
}

// ═══════════════════════════════════════════════════════════════════════════
// 0. Obtener configuración de clínica
// ═══════════════════════════════════════════════════════════════════════════
$nombreClinica = 'Clínica';
$direccion = '';
$telefono = '';
$email = '';
$ruc = '';
$website = '';
$logoUrl = '';

// El eslogan y su color se configuran en Configuración del sistema; en clínicas antiguas las columnas pueden no existir aún.
$sloganClinica = '';
$sloganColor = '';
$columnasSlogan = '';
try {
    $resCols = $mysqli->query("SHOW COLUMNS FROM configuracion_clinica WHERE Field IN ('slogan', 'slogan_color')");
    $presentes = [];
    while ($resCols && ($filaCol = $resCols->fetch_assoc())) { $presentes[] = $filaCol['Field']; }
    foreach (['slogan', 'slogan_color'] as $colSlogan) {
        if (in_array($colSlogan, $presentes, true)) { $columnasSlogan .= ', ' . $colSlogan; }
    }
} catch (Throwable $e) {
    $columnasSlogan = '';
}

$stmtConfig = $mysqli->prepare('SELECT nombre_clinica, direccion, telefono, email, ruc, website, logo_url' . $columnasSlogan . ' FROM configuracion_clinica LIMIT 1');
if ($stmtConfig) {
    $stmtConfig->execute();
    $configRow = $stmtConfig->get_result()->fetch_assoc();
    $stmtConfig->close();
    if ($configRow) {
        $nombreClinica = trim((string)($configRow['nombre_clinica'] ?? 'Clínica'));
        $direccion = trim((string)($configRow['direccion'] ?? ''));
        $telefono = trim((string)($configRow['telefono'] ?? ''));
        $email = trim((string)($configRow['email'] ?? ''));
        $ruc = trim((string)($configRow['ruc'] ?? ''));
        $website = trim((string)($configRow['website'] ?? ''));
        $sloganClinica = trim((string)($configRow['slogan'] ?? ''));
        $sloganColorCfg = trim((string)($configRow['slogan_color'] ?? ''));
        $sloganColor = preg_match('/^#[0-9a-fA-F]{3,8}$/', $sloganColorCfg) ? $sloganColorCfg : '#555555';
        // mPDF no aplica las máscaras de los SVG: sin esto el logo sale con fondo negro.
        $logoUrl = LogoParaPdf::paraPdf(trim((string)($configRow['logo_url'] ?? '')), __DIR__);
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// 1. Obtener informe
// ═══════════════════════════════════════════════════════════════════════════
$stmt = $mysqli->prepare('
    SELECT ii.*, 
              oi.tipo as tipo_examen, oi.indicaciones, oi.medico_id AS orden_medico_id,
        p.nombre, p.apellido, p.fecha_nacimiento, p.dni, p.edad, p.edad_unidad, p.creado_en AS paciente_creado_en,
           mi.nombre as medico_nombre,
           mi.apellido as medico_apellido,
           mi.especialidad as especialidad,
           mi.abreviatura_profesional as abreviatura_profesional,
           mi.colegio_sigla as colegio_sigla,
           mi.nro_colegiatura as nro_colegiatura,
           mi.cmp as cmp,
           mi.rne as rne,
           mi.firma as firma
    FROM imagenologia_informes ii
    INNER JOIN ordenes_imagen oi ON oi.id = ii.orden_imagen_id
    LEFT JOIN pacientes p ON p.id = ii.paciente_id
    LEFT JOIN medicos mi ON mi.id = ii.medico_id
    WHERE ii.id = ?
    LIMIT 1
');

$stmt->bind_param('i', $informeId);
$stmt->execute();
$informe = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$informe) {
    if ($pdfInterno) {
        return null;
    }
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Informe no encontrado']);
    exit;
}

if (!$pdfInterno && (int)($informe['medico_id'] ?? 0) <= 0) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'El informe no tiene médico asignado. Selecciona el médico que firma y guarda el informe antes de generar el PDF.']);
    exit;
}

$informe['titulo'] = img_fix_mojibake_string((string)($informe['titulo'] ?? ''));
$informe['nombre'] = img_fix_mojibake_string((string)($informe['nombre'] ?? ''));
$informe['apellido'] = img_fix_mojibake_string((string)($informe['apellido'] ?? ''));
$informe['medico_nombre'] = img_fix_mojibake_string((string)($informe['medico_nombre'] ?? ''));
$informe['medico_apellido'] = img_fix_mojibake_string((string)($informe['medico_apellido'] ?? ''));
// Médico con varias especialidades: el informe lleva la de la consulta de origen (y su R.N.E.), si es del mismo médico.
$perfilInforme = MedicoEspecialidadesModule::perfilParaInforme($mysqli, (int)($informe['consulta_id'] ?? 0), (int)($informe['medico_id'] ?? 0));
if ($perfilInforme !== null) {
    $informe['especialidad'] = $perfilInforme['especialidad'];
    $informe['rne'] = $perfilInforme['rne'];
}
$informe['especialidad'] = img_fix_mojibake_string((string)($informe['especialidad'] ?? ''));
$informe['abreviatura_profesional'] = img_fix_mojibake_string((string)($informe['abreviatura_profesional'] ?? ''));
$informe['colegio_sigla'] = img_fix_mojibake_string((string)($informe['colegio_sigla'] ?? ''));
$informe['firma'] = img_fix_mojibake_string((string)($informe['firma'] ?? ''));
$informe['contenido_json'] = img_fix_mojibake_recursive($informe['contenido_json'] ? json_decode($informe['contenido_json'], true) : []);
$informe['plantilla_json'] = img_fix_mojibake_recursive($informe['plantilla_json'] ? json_decode($informe['plantilla_json'], true) : null);

// ═══════════════════════════════════════════════════════════════════════════
// 2. Obtener imágenes de la orden
// ═══════════════════════════════════════════════════════════════════════════
$ordenImagenId = (int)$informe['orden_imagen_id'];
$stmt = $mysqli->prepare('
    SELECT id, nombre_original, archivo_path, tamano, mime_type
    FROM ordenes_imagen_archivos
    WHERE orden_id = ?
    ORDER BY fecha ASC
');

$stmt->bind_param('i', $ordenImagenId);
$stmt->execute();
$archivos = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// ═══════════════════════════════════════════════════════════════════════════
// 3. Decodificar contenido del informe
// ═══════════════════════════════════════════════════════════════════════════
$contenido = $informe['contenido_json'];

function normalizar_clave_pdf(string $texto): string {
    $texto = trim(mb_strtolower($texto, 'UTF-8'));
    $map = [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
        'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
        'ä' => 'a', 'ë' => 'e', 'ï' => 'i', 'ö' => 'o', 'ü' => 'u',
        'ñ' => 'n'
    ];
    $texto = strtr($texto, $map);
    $texto = preg_replace('/\?+/', '', $texto);
    $texto = preg_replace('/[^a-z0-9]+/u', '', $texto);
    return (string)$texto;
}

function valor_checkbox_pdf(string $value): string {
    $token = trim(mb_strtolower($value, 'UTF-8'));
    if ($token === '') {
        return '☐';
    }
    if (in_array($token, ['1', 'true', 'si', 's', 'x', 'checked', 'marcado'], true)) {
        return '☑';
    }
    return '☐';
}

function normalizar_ancho_pdf(string $width): string {
    $token = trim(strtolower($width));
    if (in_array($token, ['sixth', 'quarter', 'third', 'half', 'full'], true)) {
        return $token;
    }
    return 'full';
}

function unidades_ancho_pdf(string $width): int {
    switch (normalizar_ancho_pdf($width)) {
        case 'sixth':
            return 2;
        case 'quarter':
            return 3;
        case 'third':
            return 4;
        case 'half':
            return 6;
        case 'full':
        default:
            return 12;
    }
}

function porcentaje_ancho_pdf(string $width): float {
    return (unidades_ancho_pdf($width) / 12) * 100;
}

function ruta_imagen_para_mpdf(string $archivoPath): string {
    $normalizada = str_replace('\\', '/', trim($archivoPath));
    if ($normalizada === '') {
        return '';
    }

    // mPDF procesa mejor imágenes locales usando file:// que un blob base64 enorme en HTML.
    if (preg_match('/^[a-zA-Z]:\//', $normalizada)) {
        return 'file:///' . str_replace(' ', '%20', $normalizada);
    }
    if (strpos($normalizada, '/') === 0) {
        return 'file://' . str_replace(' ', '%20', $normalizada);
    }

    return str_replace(' ', '%20', $normalizada);
}

function normalizar_firma_data_uri_pdf(string $dataUri): string {
    $dataUri = trim($dataUri);
    if ($dataUri === '') {
        return '';
    }

    if (!preg_match('/^data:image\/(png|jpeg|jpg);base64,([A-Za-z0-9+\/=\s]+)$/i', $dataUri, $matches)) {
        return '';
    }

    $declaredMime = strtolower((string)$matches[1]);
    if ($declaredMime === 'jpg') {
        $declaredMime = 'jpeg';
    }

    $base64Payload = preg_replace('/\s+/', '', (string)$matches[2]);
    if ($base64Payload === null || $base64Payload === '') {
        return '';
    }

    $binary = base64_decode($base64Payload, true);
    if ($binary === false || $binary === '') {
        return '';
    }

    $detectedMime = $declaredMime;
    if (strncmp($binary, "\x89PNG\r\n\x1A\n", 8) === 0) {
        $detectedMime = 'png';
    } elseif (strncmp($binary, "\xFF\xD8\xFF", 3) === 0) {
        $detectedMime = 'jpeg';
    }

    return 'data:image/' . $detectedMime . ';base64,' . $base64Payload;
}

function normalizar_texto_archivo_pdf(string $texto): string {
    $texto = trim(mb_strtolower($texto, 'UTF-8'));
    $map = [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
        'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
        'ä' => 'a', 'ë' => 'e', 'ï' => 'i', 'ö' => 'o', 'ü' => 'u',
        'ñ' => 'n'
    ];
    $texto = strtr($texto, $map);
    $texto = preg_replace('/[^a-z0-9]+/u', '_', $texto);
    $texto = preg_replace('/_+/', '_', $texto);
    return trim((string)$texto, '_');
}

function construir_nombre_pdf_imagenologia(array $informe): string {
    $nombrePaciente = trim((string)($informe['nombre'] ?? ''));
    $apellidoPaciente = trim((string)($informe['apellido'] ?? ''));
    $paciente = nombre_paciente_formatear($nombrePaciente, $apellidoPaciente, nombre_paciente_orden_config($GLOBALS['mysqli']));

    $servicioBase = trim((string)($informe['titulo'] ?? ''));
    if ($servicioBase === '') {
        $servicioBase = trim((string)($informe['tipo_examen'] ?? 'Imagenologia'));
    }

    $fechaBase = trim((string)($informe['created_at'] ?? $informe['updated_at'] ?? ''));
    $fechaArchivo = date('Ymd');
    if ($fechaBase !== '') {
        $fechaTimestamp = strtotime($fechaBase);
        if ($fechaTimestamp !== false) {
            $fechaArchivo = date('Ymd', $fechaTimestamp);
        }
    }

    $partes = [];
    if ($paciente !== '') {
        $partes[] = normalizar_texto_archivo_pdf($paciente);
    }
    if ($servicioBase !== '') {
        $partes[] = normalizar_texto_archivo_pdf($servicioBase);
    }
    $partes[] = $fechaArchivo;

    $nombre = implode('_', array_filter($partes, static fn($valor) => $valor !== ''));
    return ($nombre !== '' ? $nombre : 'informe_imagenologia') . '.pdf';
}

function formatear_fecha_pdf_imagenologia($fechaRaw): string {
    $fechaRaw = trim((string)$fechaRaw);
    if ($fechaRaw === '') {
        return '';
    }

    $ts = strtotime($fechaRaw);
    if ($ts === false) {
        return '';
    }

    return date('d/m/Y', $ts);
}

function normalizar_unidad_edad_pdf_imagenologia($unidadRaw): string {
    $u = normalizar_clave_pdf((string)$unidadRaw);
    if ($u === '') return 'anios';
    if (strpos($u, 'dia') !== false) return 'dias';
    if (strpos($u, 'mes') !== false) return 'meses';
    return 'anios';
}

function resolver_edad_actual_pdf_imagenologia(array $informe): array {
    $hoy = new DateTime('today');
    $fechaNacimientoRaw = trim((string)($informe['fecha_nacimiento'] ?? ''));
    if ($fechaNacimientoRaw !== '') {
        try {
            $fechaNacimiento = new DateTime($fechaNacimientoRaw);
            $fechaNacimiento->setTime(0, 0, 0);
            if ($fechaNacimiento <= $hoy) {
                $diff = $fechaNacimiento->diff($hoy);
                $dias = max(0, (int)$diff->days);
                $meses = max(0, ((int)$diff->y * 12) + (int)$diff->m);
                $anios = max(0, (int)$diff->y);

                if ($dias <= 28) {
                    return ['valor' => $dias, 'unidad' => 'dias'];
                }
                if ($meses < 12) {
                    return ['valor' => $meses, 'unidad' => 'meses'];
                }
                return ['valor' => $anios, 'unidad' => 'anios'];
            }
        } catch (Throwable $e) {
            // Continuar con fallback.
        }
    }

    $edadBaseRaw = $informe['edad'] ?? null;
    if ($edadBaseRaw === null || $edadBaseRaw === '' || !is_numeric($edadBaseRaw)) {
        return ['valor' => null, 'unidad' => null];
    }

    $edadBase = max(0, (int)$edadBaseRaw);
    $unidadBase = normalizar_unidad_edad_pdf_imagenologia($informe['edad_unidad'] ?? 'anios');
    $fechaBaseRaw = trim((string)($informe['paciente_creado_en'] ?? ''));
    if ($fechaBaseRaw === '') {
        return ['valor' => $edadBase, 'unidad' => $unidadBase];
    }

    try {
        $fechaBase = new DateTime($fechaBaseRaw);
        $fechaBase->setTime(0, 0, 0);
        if ($fechaBase > $hoy) {
            return ['valor' => $edadBase, 'unidad' => $unidadBase];
        }

        $diffBase = $fechaBase->diff($hoy);
        $aniosTrans = max(0, (int)$diffBase->y);
        $mesesTrans = max(0, ((int)$diffBase->y * 12) + (int)$diffBase->m);
        $diasTrans = max(0, (int)$diffBase->days);

        if ($unidadBase === 'dias') {
            $totalDias = $edadBase + $diasTrans;
            if ($totalDias <= 28) {
                return ['valor' => $totalDias, 'unidad' => 'dias'];
            }
            return ['valor' => (int)floor($totalDias / 30), 'unidad' => 'meses'];
        }

        if ($unidadBase === 'meses') {
            $totalMeses = $edadBase + $mesesTrans;
            if ($totalMeses < 12) {
                return ['valor' => $totalMeses, 'unidad' => 'meses'];
            }
            return ['valor' => (int)floor($totalMeses / 12), 'unidad' => 'anios'];
        }

        return ['valor' => $edadBase + $aniosTrans, 'unidad' => 'anios'];
    } catch (Throwable $e) {
        return ['valor' => $edadBase, 'unidad' => $unidadBase];
    }
}

function calcular_edad_pdf_imagenologia(array $informe): string {
    $edadActual = resolver_edad_actual_pdf_imagenologia($informe);
    $edadValor = $edadActual['valor'];
    $edadUnidadNorm = (string)($edadActual['unidad'] ?? '');
    if ($edadValor === null || $edadUnidadNorm === '') {
        return '';
    }

    if ($edadUnidadNorm === 'dias') {
        return $edadValor . ' dia(s)';
    }
    if ($edadUnidadNorm === 'meses') {
        return $edadValor . ' mes(es)';
    }
    return $edadValor . ' año(s)';
}

// ═══════════════════════════════════════════════════════════════════════════
// 4. Construir HTML para PDF
// ═══════════════════════════════════════════════════════════════════════════
// Mismo orden que el resto del sistema (nombre + apellido): cada clínica registra los nombres a su manera y aquí no se reordenan.
$pacienteNombre = nombre_paciente_formatear($informe['nombre'] ?? '', $informe['apellido'] ?? '', nombre_paciente_orden_config($mysqli));
$medicoNombreBase = trim(((string)($informe['medico_nombre'] ?? '')) . ' ' . ((string)($informe['medico_apellido'] ?? '')));
$abreviaturaProfesional = trim((string)($informe['abreviatura_profesional'] ?? ''));
$medicoNombre = trim(($abreviaturaProfesional !== '' ? ($abreviaturaProfesional . ' ') : '') . $medicoNombreBase);
if ($medicoNombre === '') {
    $medicoNombre = 'Dr. [Médico no especificado]';
}
$especialidad = (string)($informe['especialidad'] ?? '');
$colegiaturaSigla = trim((string)($informe['colegio_sigla'] ?? ''));
$colegiaturaNumero = trim((string)($informe['nro_colegiatura'] ?? ''));
$cmp = trim((string)($informe['cmp'] ?? ''));
$rne = trim((string)($informe['rne'] ?? ''));
$firmaMedico = normalizar_firma_data_uri_pdf((string)($informe['firma'] ?? ''));
$fechaHoy = date('d/m/Y H:i');

$colegiaturaPartes = [];
if ($colegiaturaSigla !== '' && $colegiaturaNumero !== '') {
    $colegiaturaPartes[] = $colegiaturaSigla . ': ' . $colegiaturaNumero;
} elseif ($cmp !== '') {
    $colegiaturaPartes[] = 'CMP: ' . $cmp;
}
if ($rne !== '') {
    $colegiaturaPartes[] = 'RNE: ' . $rne;
}
$colegiaturaTexto = implode(' - ', $colegiaturaPartes);
$pacienteDni = trim((string)($informe['dni'] ?? ''));
$fechaNacimientoTexto = formatear_fecha_pdf_imagenologia($informe['fecha_nacimiento'] ?? '');
$edadTexto = calcular_edad_pdf_imagenologia($informe);
$plantillaJson = is_array($informe['plantilla_json'] ?? null) ? (array)$informe['plantilla_json'] : [];
$pdfLayoutMode = 'normal';
if (isset($plantillaJson['pdf_layout_mode'])) {
    $pdfLayoutMode = strtolower(trim((string)$plantillaJson['pdf_layout_mode']));
} elseif (isset($plantillaJson['estructura_json']) && is_array($plantillaJson['estructura_json'])) {
    $pdfLayoutMode = strtolower(trim((string)($plantillaJson['estructura_json']['pdf_layout_mode'] ?? 'normal')));
}

// Compatibilidad con informes antiguos: si el snapshot no trae modo, intentar resolver desde la plantilla actual por ID.
if ($pdfLayoutMode !== 'compact') {
    $templateIdFromSnapshot = (int)($plantillaJson['id'] ?? 0);
    if ($templateIdFromSnapshot > 0) {
        $stmtTplMode = $mysqli->prepare('SELECT estructura_json FROM imagenologia_plantillas WHERE id = ? LIMIT 1');
        if ($stmtTplMode) {
            $stmtTplMode->bind_param('i', $templateIdFromSnapshot);
            $stmtTplMode->execute();
            $tplModeRow = $stmtTplMode->get_result()->fetch_assoc();
            $stmtTplMode->close();

            if ($tplModeRow && !empty($tplModeRow['estructura_json'])) {
                $tplStruct = json_decode((string)$tplModeRow['estructura_json'], true);
                if (is_array($tplStruct)) {
                    $modeFromCurrentTemplate = strtolower(trim((string)($tplStruct['pdf_layout_mode'] ?? 'normal')));
                    if ($modeFromCurrentTemplate === 'compact') {
                        $pdfLayoutMode = 'compact';
                    }
                }
            }
        }
    }
}

// Tamaño de letra: manda el de la plantilla vigente (los informes ya creados lo heredan).
$pdfFontScale = img_normalize_pdf_font_scale($plantillaJson['estructura_json']['pdf_font_scale'] ?? $plantillaJson['pdf_font_scale'] ?? 'normal');
$templateIdEscala = (int)($plantillaJson['id'] ?? 0);
if ($templateIdEscala > 0) {
    $stmtEsc = $mysqli->prepare('SELECT estructura_json FROM imagenologia_plantillas WHERE id = ? LIMIT 1');
    if ($stmtEsc) {
        $stmtEsc->bind_param('i', $templateIdEscala);
        $stmtEsc->execute();
        $escRow = $stmtEsc->get_result()->fetch_assoc();
        $stmtEsc->close();
        $escStruct = $escRow && !empty($escRow['estructura_json']) ? json_decode((string)$escRow['estructura_json'], true) : null;
        if (is_array($escStruct)) {
            $pdfFontScale = img_normalize_pdf_font_scale($escStruct['pdf_font_scale'] ?? 'normal');
        }
    }
}

$isCompactLayout = ($pdfLayoutMode === 'compact');
$bodyLayoutClass = $isCompactLayout ? 'compact-layout' : 'standard-layout';

$html = '
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <style>
        body {
            font-family: Arial, sans-serif;
            margin: 0;
            padding: 10px;
            color: #333;
        }
        .header {
            text-align: center;
            margin-bottom: 20px;
            border-bottom: 2px solid #0066cc;
            padding-bottom: 10px;
        }
        .header-title {
            font-size: 18px;
            font-weight: bold;
            color: #0066cc;
            margin: 5px 0;
        }
        .header-subtitle {
            font-size: 11px;
            color: #666;
        }
        .patient-info {
            background-color: #f5f5f5;
            padding: 10px;
            margin: 15px 0;
            border-left: 4px solid #0066cc;
            font-size: 11px;
        }
        .exam-header {
            background-color: #e8f0ff;
            padding: 8px;
            margin: 15px 0 10px 0;
            border-left: 4px solid #0066cc;
            font-weight: bold;
            font-size: 12px;
        }
        .section {
            margin: 15px 0;
            page-break-inside: auto;
        }
        .section-title {
            page-break-after: avoid;
            font-size: 13px;
            font-weight: bold;
            color: #0066cc;
            border-bottom: 1px solid #ccc;
            padding-bottom: 5px;
            margin-bottom: 10px;
            margin-top: 15px;
        }
        .content {
            font-size: 11px;
            line-height: 1.5;
            text-align: justify;
            margin-bottom: 6px;
        }
        .field-row {
            margin-bottom: 8px;
        }
        .field-grid-row {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            margin-bottom: 6px;
        }
        .field-grid-cell {
            vertical-align: top;
            padding-right: 8px;
        }
        .field-name {
            font-weight: bold;
            color: #1f2937;
            display: block;
            margin-bottom: 2px;
        }
        .field-inline {
            font-size: 11px;
            line-height: 1.5;
            margin-top: 2px;
        }
        .checkbox-line {
            font-size: 11px;
            line-height: 1.4;
            margin-top: 2px;
        }
        .compact-layout .patient-info {
            padding: 7px;
            margin: 10px 0;
            font-size: 10px;
        }
        .compact-layout .exam-header {
            padding: 6px;
            margin: 10px 0 7px 0;
            font-size: 11px;
        }
        .compact-layout .section {
            margin: 8px 0;
        }
        .compact-layout .section-title {
            page-break-after: avoid;
            font-size: 12px;
            padding-bottom: 3px;
            margin-bottom: 6px;
            margin-top: 8px;
        }
        .compact-layout .content {
            font-size: 10px;
            line-height: 1.25;
            margin-bottom: 3px;
        }
        .compact-layout .field-row {
            margin-bottom: 4px;
        }
        .compact-layout .field-grid-row {
            margin-bottom: 3px;
        }
        .compact-layout .field-grid-cell {
            padding-right: 6px;
        }
        .compact-layout .field-name {
            margin-bottom: 1px;
            font-size: 10px;
        }
        .compact-layout .field-inline {
            font-size: 10px;
            line-height: 1.2;
            margin-top: 1px;
        }
        .compact-layout .checkbox-line {
            font-size: 10px;
            line-height: 1.2;
            margin-top: 1px;
        }
        .images-container {
            margin-top: 20px;
            page-break-inside: auto;
        }
        .images-title {
            font-size: 13px;
            font-weight: bold;
            color: #0066cc;
            border-bottom: 1px solid #ccc;
            padding-bottom: 5px;
            margin-bottom: 10px;
            page-break-after: avoid;
        }
        .images-heading-block {
            page-break-after: avoid;
        }
        .images-grid {
            width: 100%;
            border-collapse: separate;
            border-spacing: 5px 6px;
            table-layout: fixed;
            page-break-before: avoid;
        }
        .images-grid tr {
            page-break-inside: avoid;
        }
        .image-cell {
            width: 50%;
            vertical-align: top;
            page-break-inside: avoid;
        }
        .image-box {
            border: 1px solid #d9d9d9;
            background: #fafafa;
            padding: 4px;
            height: 170px;
            text-align: center;
            vertical-align: middle;
        }
        .image-box-inner {
            width: 100%;
            height: 150px;
            position: relative;
            text-align: center;
        }
        .image-box-inner img {
            max-width: 100%;
            max-height: 100%;
            width: auto;
            height: auto;
            display: inline-block;
        }
        .image-name {
            font-size: 7px;
            margin-top: 1px;
            color: #666;
            word-break: break-word;
            line-height: 1.1;
            max-height: 10px;
            overflow: hidden;
        }
        .signature-section {
            margin-top: 30px;
            border-top: 1px solid #ccc;
            padding-top: 15px;
            text-align: center;
            font-size: 11px;
        }
        .signature-line {
            margin-top: 20px;
            border-top: 1px solid #333;
            width: 250px;
            margin-left: auto;
            margin-right: auto;
            padding-top: 5px;
        }
        .signature-image {
            max-width: 180px;
            max-height: 70px;
            margin: 0 auto -14px auto;
            display: block;
            object-fit: contain;
            position: relative;
            z-index: 2;
        }
        .signature-name {
            font-size: 9px;
            font-weight: 600;
            line-height: 1.2;
            margin-top: 1px;
        }
        .signature-meta {
            font-size: 10px;
            color: #666;
            line-height: 1.2;
            margin-top: 4px;
        }
        .compact-layout .signature-section {
            margin-top: 18px;
            padding-top: 8px;
            font-size: 10px;
        }
        .compact-layout .signature-line {
            margin-top: 8px;
            padding-top: 3px;
        }
        .compact-layout .signature-image {
            max-width: 170px;
            max-height: 56px;
            margin: 0 auto -10px auto;
        }
        .compact-layout .signature-meta {
            font-size: 8px;
            margin-top: 1px;
        }
        .footer {
            text-align: center;
            font-size: 9px;
            color: #999;
            margin-top: 20px;
            padding-top: 10px;
            border-top: 1px solid #ccc;
        }
        .field-label {
            font-weight: bold;
            color: #0066cc;
            display: inline-block;
            width: 150px;
            vertical-align: top;
        }
    </style>
</head>
<body class="' . $bodyLayoutClass . '">

<!-- ENCABEZADO -->
<table style="width: 100%; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 3px solid #0066cc;">
    <tr>
        <!-- Columna 1: Logo -->
        <td style="width: 20%; text-align: center; vertical-align: middle;">
            ' . (!empty($logoUrl) ? '<img src="' . htmlspecialchars($logoUrl) . '" style="max-width: 100px; max-height: 100px; object-fit: contain;">' : '') . '
        </td>
        
        <!-- Columna 2: Datos de clínica -->
        <td style="width: 60%; text-align: center; vertical-align: middle; padding: 0 15px;">
            <div style="font-size: 20px; font-weight: bold; color: #0066cc; margin-bottom: ' . ($sloganClinica !== '' ? '2px' : '8px') . ';">' . htmlspecialchars($nombreClinica) . '</div>
            ' . ($sloganClinica !== '' ? '<div style="font-size: 10px; font-style: italic; color: ' . $sloganColor . '; margin-bottom: 8px;">' . htmlspecialchars($sloganClinica) . '</div>' : '') . '
            
            <table style="width: 100%; margin: 0 auto;">
                <tr>
                    <td style="text-align: center; padding: 2px 0; font-size: 9px; color: #333;">
                        ' . ($direccion ? '<div>' . htmlspecialchars($direccion) . '</div>' : '') . '
                    </td>
                </tr>
                <tr>
                    <td style="text-align: center; padding: 2px 0; font-size: 9px; color: #333;">
                        ' . ($telefono ? 'Teléfono: ' . htmlspecialchars($telefono) : '') . '
                        ' . ($email && $telefono ? ' | ' : '') . '
                        ' . ($email ? 'Email: ' . htmlspecialchars($email) : '') . '
                    </td>
                </tr>
                <tr>
                    <td style="text-align: center; padding: 2px 0; font-size: 9px; color: #333;">
                        ' . ($website ? 'Web: ' . htmlspecialchars($website) : '') . '
                        ' . ($ruc && $website ? ' | ' : '') . '
                        ' . ($ruc ? 'RUC: ' . htmlspecialchars($ruc) : '') . '
                    </td>
                </tr>
            </table>
        </td>
        
        <!-- Columna 3: Título del informe -->
        <td style="width: 20%; text-align: right; vertical-align: middle;">
            <div style="font-size: 13px; font-weight: bold; color: #0066cc; line-height: 1.3;">
                INFORME DE<br>IMAGENOLOGÍA
            </div>
            <div style="font-size: 8px; color: #666; margin-top: 5px;">
                ' . htmlspecialchars($fechaHoy) . '
            </div>
        </td>
    </tr>
</table>

<!-- INFORMACIÓN DEL PACIENTE -->
<div class="patient-info">
    <div><span class="field-label">Paciente:</span> ' . htmlspecialchars($pacienteNombre) . '</div>
    <div><span class="field-label">DNI:</span> ' . htmlspecialchars($pacienteDni !== '' ? $pacienteDni : '-') . '</div>
    <div><span class="field-label">Fecha Nacimiento:</span> ' . htmlspecialchars($fechaNacimientoTexto !== '' ? $fechaNacimientoTexto : '-') . '</div>
    <div><span class="field-label">Edad:</span> ' . htmlspecialchars($edadTexto !== '' ? $edadTexto : '-') . '</div>
    <div><span class="field-label">Médico:</span> ' . htmlspecialchars($medicoNombre) . ($especialidad ? ' (' . htmlspecialchars($especialidad) . ')' : '') . '</div>
</div>

<!-- ENCABEZADO DEL EXAMEN -->
<div class="exam-header">
    Examen: ' . htmlspecialchars($informe['titulo'] ?? strtoupper($informe['tipo_examen'])) . '
    <br>Indicaciones: ' . htmlspecialchars($informe['indicaciones'] ?? 'No especificadas') . '
</div>

<!-- SECCIONES DEL INFORME -->
<div class="section">';

// Encabezado «estilo Dorcas» (opcional por plantilla): reemplaza al encabezado del sistema. Sin él, nada cambia.
$plantillaEnc = is_array($informe['plantilla_json'] ?? null) ? $informe['plantilla_json'] : [];
$encabezadoPdf = img_encabezado_normalizar($plantillaEnc['encabezado_pdf'] ?? ($plantillaEnc['estructura_json']['encabezado_pdf'] ?? null));
if ($encabezadoPdf !== null) {
    // El encabezado (logos + banner) se repite en TODAS las hojas como encabezado de pagina de mPDF (no en el cuerpo).
    $encLogoIzq = img_assets_data_uri($mysqli, (int)$encabezadoPdf['logo_izq_asset_id']);
    $encLogoDer = img_assets_data_uri($mysqli, (int)$encabezadoPdf['logo_der_asset_id']);
    $armarEncabezadoHoja = static function (string $tituloHoja) use ($encabezadoPdf, $encLogoIzq, $encLogoDer, $logoUrl, $nombreClinica): string {
        $enc = $encabezadoPdf;
        if (trim($tituloHoja) !== '') $enc['titulo'] = trim($tituloHoja);
        return img_encabezado_html($enc, $encLogoIzq, $encLogoDer, !empty($logoUrl) ? (string)$logoUrl : '', (string)$nombreClinica);
    };
    $html = (string)preg_replace(
        '/<!-- ENCABEZADO -->.*?<!-- INFORMACIÓN DEL PACIENTE -->/s',
        "<!-- INFORMACIÓN DEL PACIENTE -->",
        $html,
        1
    );
    // Con el encabezado Dorcas no se imprime el recuadro «Examen / Indicaciones» (a pedido del doctor).
    $html = (string)preg_replace('/<!-- ENCABEZADO DEL EXAMEN -->\s*<div class="exam-header">.*?<\/div>/s', '', $html, 1);
}

// Iterar sobre el contenido del informe (hallazgos, conclusión, etc.)
$plantilla = is_array($informe['plantilla_json'] ?? null) ? $informe['plantilla_json'] : [];
$plantillaSections = [];
if (isset($plantilla['sections']) && is_array($plantilla['sections'])) {
    $plantillaSections = $plantilla['sections'];
} elseif (isset($plantilla['estructura_json']['sections']) && is_array($plantilla['estructura_json']['sections'])) {
    $plantillaSections = $plantilla['estructura_json']['sections'];
}

if (!empty($plantillaSections)) {
    $plantillaSections = img_pdf_aplicar_disposicion(
        $plantillaSections,
        img_pdf_secciones_vigentes($mysqli, trim((string)($informe['titulo'] ?? '')), strtolower(trim((string)($informe['tipo_examen'] ?? 'ecografia'))))
    );
    foreach ($plantillaSections as $section) {
        $sectionId = (string)($section['id'] ?? '');
        $sectionNombre = (string)($section['nombre'] ?? $sectionId);
        if ($sectionId) {
            $sectionContenido = (isset($contenido[$sectionId]) && is_array($contenido[$sectionId]))
                ? (array)$contenido[$sectionId]
                : [];
            // En secciones con campos v2, si el estudio no llenó nada de la sección (p. ej. un tamizaje no
            // realizado) no se imprime ni su título. Las secciones antiguas siguen igual que siempre.
            $posAntesTitulo = strlen($html);
            // Seccion que empieza hoja nueva / lleva su propio titulo de banner (si la seccion queda vacia, esto se descarta con ella).
            $html .= img_pdf_marcador_hoja($section);
            $tituloHtml = empty($section['sin_titulo']) ? img_pdf_titulo_seccion_html($sectionNombre, $encabezadoPdf !== null) : '';
            $seccionTieneV2 = count(array_filter((array)($section['campos'] ?? []), fn($c) => img_campos_es_complejo_pdf((string)($c['type'] ?? '')))) > 0;
            // En secciones v2 el título se imprime junto con su primer contenido (así no queda solo al pie de
            // una página, separado de su tabla). En las antiguas va primero, como siempre.
            $tituloPendiente = '';
            $tituloSimpleDorcas = false;
            if ($seccionTieneV2) {
                $tituloPendiente = $tituloHtml;
            } elseif ($encabezadoPdf !== null && $tituloHtml !== '') {
                // Estilo Dorcas: el titulo viaja con su primer contenido (no queda solo al pie de una hoja); si la seccion no trae nada, se imprime igual.
                $tituloPendiente = $tituloHtml;
                $tituloSimpleDorcas = true;
            } else {
                $html .= $tituloHtml;
            }
            $posTrasTitulo = strlen($html);

            $sectionBase = $section;
            $sectionContenidoBase = $sectionContenido;
            // Disposiciones especiales (columnas / texto + imagen): se imprimen como un bloque y no por renglones.
            $bloqueEspecial = img_pdf_seccion_especial_html($section, $sectionContenidoBase, $mysqli, $tituloHtml);
            if ($bloqueEspecial !== null) {
                if ($bloqueEspecial !== '') {
                    $html .= $bloqueEspecial;
                } else {
                    $html = substr($html, 0, $posAntesTitulo); // seccion vacia: tampoco deja su salto de hoja
                }
                continue;
            }
            foreach (img_pdf_runs_campos($sectionBase) as $runPdf) {
            if ($runPdf['complejo']) {
                // Campos v2 (frase, checklist, tabla, grupo, selección múltiple, fecha)
                $campoV2 = (array)$runPdf['campos'][0];
                $htmlV2 = img_campos_html($campoV2, $sectionContenidoBase[(string)($campoV2['id'] ?? '')] ?? '', $mysqli);
                $bloqueV2 = '';
                if ($htmlV2 !== '' && $isCompactLayout && in_array(($campoV2['type'] ?? ''), ['date', 'multiselect'], true)) {
                    // En modo compacto, fecha y selección múltiple se leen en una línea como los campos de texto.
                    $bloqueV2 = '<div class="field-inline"><strong>' . htmlspecialchars(trim((string)($campoV2['label'] ?? ''))) . ':</strong> '
                        . htmlspecialchars(img_campos_texto_legible($campoV2, $sectionContenidoBase[(string)($campoV2['id'] ?? '')] ?? '')) . '</div>';
                } elseif ($htmlV2 !== '') {
                    $labelV2 = trim((string)($campoV2['label'] ?? ''));
                    $bloqueV2 = '<div class="field-row">';
                    if ($labelV2 !== '' && !in_array(($campoV2['type'] ?? ''), ['sentence', 'image', 'ficha', 'nota'], true)) {
                        $bloqueV2 .= '<span class="field-name">' . htmlspecialchars($labelV2) . '</span>';
                    }
                    $bloqueV2 .= $htmlV2 . '</div>';
                }
                if ($bloqueV2 !== '') {
                    if ($tituloPendiente !== '') {
                        $html .= img_pdf_bloque_con_titulo($tituloPendiente, $bloqueV2);
                        $tituloPendiente = '';
                    } else {
                        $html .= $bloqueV2;
                    }
                }
                continue;
            }
            $posAntesTramo = strlen($html);
            $section = $sectionBase;
            $section['campos'] = $runPdf['campos'];
            $sectionContenido = !empty($runPdf['todo'])
                ? $sectionContenidoBase
                : array_intersect_key($sectionContenidoBase, array_flip(array_map(fn($c) => (string)($c['id'] ?? ''), $runPdf['campos'])));
            if (is_array($sectionContenido)) {
                $labelMap = [];
                $typeMap = [];
                $widthMap = [];
                $breakAfterMap = [];
                foreach ((array)($section['campos'] ?? []) as $campo) {
                    $campoId = (string)($campo['id'] ?? '');
                    $campoLabel = (string)($campo['label'] ?? $campoId);
                    $campoType = strtolower(trim((string)($campo['type'] ?? 'textarea')));
                    $campoWidth = normalizar_ancho_pdf((string)($campo['width'] ?? 'full'));
                    $campoBreakAfter = (bool)($campo['break_after'] ?? false);
                    if ($campoId !== '') {
                        $campoKey = normalizar_clave_pdf($campoId);
                        $labelMap[$campoKey] = $campoLabel;
                        $typeMap[$campoKey] = $campoType;
                        $widthMap[$campoKey] = $campoWidth;
                        $breakAfterMap[$campoKey] = $campoBreakAfter;
                    }
                    if ($campoLabel !== '') {
                        $labelMap[normalizar_clave_pdf($campoLabel)] = $campoLabel;
                    }
                }

                $camposRender = [];
                $ordenCampos = [];
                $templateKeys = array_keys($labelMap);
                $emptyLockedKeys = [];

                foreach ($sectionContenido as $fieldId => $fieldValue) {
                    $fieldIdRaw = (string)$fieldId;
                    if (strpos($fieldIdRaw, '?') !== false) {
                        continue;
                    }
                    $fieldKey = normalizar_clave_pdf($fieldIdRaw);
                    $resolvedKey = $fieldKey;

                    if ($resolvedKey !== '' && !isset($labelMap[$resolvedKey]) && !empty($templateKeys)) {
                        $bestKey = '';
                        $bestDistance = 99;
                        foreach ($templateKeys as $candidateKey) {
                            $distance = levenshtein($resolvedKey, (string)$candidateKey);
                            if ($distance < $bestDistance) {
                                $bestDistance = $distance;
                                $bestKey = (string)$candidateKey;
                            }
                        }
                        if ($bestKey !== '' && $bestDistance <= 2) {
                            $resolvedKey = $bestKey;
                        }
                    }

                    if (isset($labelMap[$resolvedKey]) && trim((string)$fieldValue) === '') {
                        $emptyLockedKeys[$resolvedKey] = true;
                    }
                }

                foreach ($sectionContenido as $fieldId => $fieldValue) {
                    $fieldIdRaw = (string)$fieldId;
                    if (strpos($fieldIdRaw, '?') !== false) {
                        continue;
                    }

                    $fieldKey = normalizar_clave_pdf($fieldIdRaw);
                    $resolvedKey = $fieldKey;

                    // Si la clave no existe en plantilla, buscar la más cercana para absorber mojibake (ej: ri??ones -> rinones).
                    if ($resolvedKey !== '' && !isset($labelMap[$resolvedKey]) && !empty($templateKeys)) {
                        $bestKey = '';
                        $bestDistance = 99;
                        foreach ($templateKeys as $candidateKey) {
                            $distance = levenshtein($resolvedKey, (string)$candidateKey);
                            if ($distance < $bestDistance) {
                                $bestDistance = $distance;
                                $bestKey = (string)$candidateKey;
                            }
                        }
                        if ($bestKey !== '' && $bestDistance <= 2) {
                            $resolvedKey = $bestKey;
                        }
                    }

                    $fieldLabel = $labelMap[$resolvedKey]
                        ?? ucwords(str_replace('_', ' ', preg_replace('/\?+/', '', $fieldIdRaw)));
                    $dedupeKey = $resolvedKey !== '' ? $resolvedKey : normalizar_clave_pdf($fieldLabel);
                    if ($dedupeKey === '') {
                        $dedupeKey = md5($fieldIdRaw);
                    }

                    $fieldType = strtolower(trim((string)($typeMap[$dedupeKey] ?? $typeMap[$resolvedKey] ?? '')));
                    $rawStringValue = trim((string)$fieldValue);
                    $fieldValueRaw = $fieldType === 'checkbox'
                        ? valor_checkbox_pdf($rawStringValue)
                        : $rawStringValue;

                    if ($fieldType !== 'checkbox' && $fieldValueRaw === '') {
                        continue;
                    }

                    // Si el usuario dejó vacío el campo canónico, no mostrar valores heredados de aliases viejos.
                    if ($fieldType !== 'checkbox' && isset($emptyLockedKeys[$dedupeKey])) {
                        continue;
                    }

                    if (!isset($camposRender[$dedupeKey])) {
                        $camposRender[$dedupeKey] = [
                            'label' => $fieldLabel,
                            'values' => [],
                            'type' => $fieldType !== '' ? $fieldType : 'text',
                            'width' => $widthMap[$dedupeKey] ?? $widthMap[$resolvedKey] ?? 'full',
                            'break_after' => (bool)($breakAfterMap[$dedupeKey] ?? $breakAfterMap[$resolvedKey] ?? false),
                        ];
                        $ordenCampos[] = $dedupeKey;
                    }

                    if (!in_array($fieldValueRaw, $camposRender[$dedupeKey]['values'], true)) {
                        $camposRender[$dedupeKey]['values'][] = $fieldValueRaw;
                    }
                }

                // Completar campos vacios con valor_base definido en la plantilla
                foreach ((array)($section['campos'] ?? []) as $campoTpl) {
                    $campoTplId = (string)($campoTpl['id'] ?? '');
                    if ($campoTplId === '') {
                        continue;
                    }
                    $campoTplType = strtolower(trim((string)($campoTpl['type'] ?? 'textarea')));
                    $campoTplLabel = (string)($campoTpl['label'] ?? $campoTplId);
                    $campoTplKey = normalizar_clave_pdf($campoTplId);
                    if ($campoTplKey === '') {
                        $campoTplKey = normalizar_clave_pdf($campoTplLabel);
                    }
                    if ($campoTplKey === '') {
                        continue;
                    }

                    if (isset($camposRender[$campoTplKey])) {
                        continue;
                    }

                    if ($campoTplType === 'checkbox') {
                        $rawCheckbox = trim((string)($sectionContenido[$campoTplId] ?? ''));
                        $camposRender[$campoTplKey] = [
                            'label' => $campoTplLabel,
                            'values' => [valor_checkbox_pdf($rawCheckbox)],
                            'type' => 'checkbox',
                            'width' => normalizar_ancho_pdf((string)($campoTpl['width'] ?? 'full')),
                            'break_after' => (bool)($campoTpl['break_after'] ?? false),
                        ];
                        $ordenCampos[] = $campoTplKey;
                        continue;
                    }

                    $usarFallback = array_key_exists('usar_valor_base_si_vacio', (array)$campoTpl)
                        ? (bool)$campoTpl['usar_valor_base_si_vacio']
                        : true;
                    $valorBase = trim((string)($campoTpl['valor_base'] ?? ''));
                    if (!$usarFallback || $valorBase === '') {
                        continue;
                    }

                    $camposRender[$campoTplKey] = [
                        'label' => $campoTplLabel,
                        'values' => [$valorBase],
                        'type' => strtolower(trim((string)($campoTpl['type'] ?? 'text'))),
                        'width' => normalizar_ancho_pdf((string)($campoTpl['width'] ?? 'full')),
                        'break_after' => (bool)($campoTpl['break_after'] ?? false),
                    ];
                    $ordenCampos[] = $campoTplKey;
                }

                if ($isCompactLayout) {
                    $rowItems = [];
                    $rowUnits = 0;
                    $flushRow = function () use (&$html, &$rowItems) {
                        if (empty($rowItems)) {
                            return;
                        }
                        $html .= '<table class="field-grid-row"><tr>';
                        foreach ($rowItems as $item) {
                            $cellWidth = number_format(porcentaje_ancho_pdf((string)$item['width']), 2, '.', '');
                            $html .= '<td class="field-grid-cell" style="width:' . $cellWidth . '%;">';
                            if (($item['type'] ?? '') === 'checkbox') {
                                $html .= '<div class="checkbox-line">' . htmlspecialchars((string)$item['label']) . ' ' . htmlspecialchars((string)$item['text']) . '</div>';
                            } elseif (in_array((string)($item['type'] ?? ''), ['text', 'number', 'select', 'radio'], true)) {
                                $html .= '<div class="field-inline"><strong>' . htmlspecialchars((string)$item['label']) . ':</strong> ' . nl2br(htmlspecialchars((string)$item['text'])) . '</div>';
                            } else {
                                $html .= '<span class="field-name">' . htmlspecialchars((string)$item['label']) . '</span>';
                                $html .= '<div class="content">' . (strtolower((string)($item['type'] ?? '')) === 'textarea' ? img_texto_rico_html((string)$item['text']) : nl2br(htmlspecialchars((string)$item['text']))) . '</div>';
                            }
                            $html .= '</td>';
                        }
                        $html .= '</tr></table>';
                        $rowItems = [];
                    };

                    foreach ($ordenCampos as $campoKey) {
                        $meta = (array)($camposRender[$campoKey] ?? []);
                        if (empty($meta)) {
                            continue;
                        }

                        $fieldType = strtolower(trim((string)($meta['type'] ?? 'text')));
                        $fieldLabel = (string)($meta['label'] ?? 'Campo');
                        $fieldWidth = normalizar_ancho_pdf((string)($meta['width'] ?? 'full'));
                        $fieldBreakAfter = (bool)($meta['break_after'] ?? false);
                        $fieldValueText = implode("\n", (array)($meta['values'] ?? []));
                        if ($fieldType !== 'checkbox' && trim($fieldValueText) === '') {
                            continue;
                        }

                        $fieldUnits = unidades_ancho_pdf($fieldWidth);
                        if ($rowUnits > 0 && ($rowUnits + $fieldUnits) > 12) {
                            $flushRow();
                            $rowUnits = 0;
                        }

                        $rowItems[] = [
                            'label' => $fieldLabel,
                            'text' => $fieldValueText,
                            'type' => $fieldType,
                            'width' => $fieldWidth,
                        ];
                        $rowUnits += $fieldUnits;

                        if ($fieldBreakAfter || $rowUnits >= 12) {
                            $flushRow();
                            $rowUnits = 0;
                        }
                    }

                    if (!empty($rowItems)) {
                        $flushRow();
                    }
                } else {
                    foreach ($ordenCampos as $campoKey) {
                        $meta = (array)($camposRender[$campoKey] ?? []);
                        if (empty($meta)) {
                            continue;
                        }

                        $fieldType = strtolower(trim((string)($meta['type'] ?? 'text')));
                        $fieldLabel = (string)($meta['label'] ?? 'Campo');
                        $fieldValueText = implode("\n", (array)($meta['values'] ?? []));
                        if ($fieldType !== 'checkbox' && trim($fieldValueText) === '') {
                            continue;
                        }

                        $html .= '<div class="field-row">';
                        $html .= '<span class="field-name">' . htmlspecialchars($fieldLabel) . '</span>';
                        $html .= '<div class="content">' . ($fieldType === 'textarea' ? img_texto_rico_html($fieldValueText) : nl2br(htmlspecialchars($fieldValueText))) . '</div>';
                        $html .= '</div>';
                    }
                }
            } else {
                $html .= '<div class="content">' . nl2br(htmlspecialchars((string)$contenido[$sectionId])) . '</div>';
            }
            if ($tituloPendiente !== '' && strlen($html) > $posAntesTramo) {
                $html = $tituloSimpleDorcas
                    ? substr($html, 0, $posAntesTramo) . img_pdf_bloque_con_titulo($tituloPendiente, substr($html, $posAntesTramo))
                    : substr($html, 0, $posAntesTramo) . $tituloPendiente . substr($html, $posAntesTramo);
                $tituloPendiente = '';
            }
            }
            if ($tituloSimpleDorcas && $tituloPendiente !== '') {
                $html .= $tituloPendiente; // seccion sin contenido: el titulo se imprime como siempre
                $tituloPendiente = '';
            }
            if ($seccionTieneV2 && strlen($html) === $posTrasTitulo) {
                $html = substr($html, 0, $posAntesTitulo);
            }
        }
    }
} else {
    foreach ($contenido as $sectionKey => $sectionData) {
        $html .= '<div class="section-title">' . htmlspecialchars(ucwords(str_replace('_', ' ', (string)$sectionKey))) . '</div>';
        if (is_array($sectionData)) {
            foreach ($sectionData as $fieldId => $fieldValue) {
                if ($fieldValue === null || $fieldValue === '') continue;
                $html .= '<div class="field-row">';
                $html .= '<span class="field-name">' . htmlspecialchars(ucwords(str_replace('_', ' ', (string)$fieldId))) . '</span>';
                $html .= '<div class="content">' . nl2br(htmlspecialchars((string)$fieldValue)) . '</div>';
                $html .= '</div>';
            }
        } elseif ($sectionData !== null && $sectionData !== '') {
            $html .= '<div class="content">' . nl2br(htmlspecialchars((string)$sectionData)) . '</div>';
        }
    }
}

$html .= '</div>';

// ═══════════════════════════════════════════════════════════════════════════
// IMÁGENES
// ═══════════════════════════════════════════════════════════════════════════
if (!empty($archivos)) {
    $html .= '<div class="images-container">';

    $imagenesValidas = [];
    foreach ($archivos as $archivo) {
        $archivoPath = (string)$archivo['archivo_path'];
        $nombreOriginal = (string)$archivo['nombre_original'];
        $mimeType = (string)($archivo['mime_type'] ?? '');
        
        // Verificar que sea imagen y exista
        if (strpos($mimeType, 'image/') === 0 && is_file($archivoPath)) {
            $imageSrc = ruta_imagen_para_mpdf($archivoPath);
            if ($imageSrc === '') {
                continue;
            }

            $imagenesValidas[] = [
                'src' => $imageSrc,
                'nombre' => $nombreOriginal,
            ];
        }
    }

    if (!empty($imagenesValidas)) {
        $html .= '<div class="images-heading-block"><div class="images-title">Imágenes Diagnósticas</div></div>';
        $html .= '<table class="images-grid">';

        foreach ($imagenesValidas as $i => $img) {
            if ($i % 2 === 0) {
                $html .= '<tr>';
            }

            $indice = $i + 1;
            $html .= '<td class="image-cell">
                <div class="image-box">
                    <div class="image-box-inner">
                        <img src="' . htmlspecialchars($img['src']) . '" alt="' . htmlspecialchars($img['nombre']) . '">
                    </div>
                    <div class="image-name">Imagen ' . $indice . '</div>
                </div>
            </td>';

            if ($i % 2 === 1) {
                $html .= '</tr>';
            }
        }

        if (count($imagenesValidas) % 2 === 1) {
            $html .= '<td class="image-cell"></td></tr>';
        }

        $html .= '</table>';
    }
    
    $html .= '</div>';
}

$html .= '</div>

</body>
</html>
';

$footerFirmaHtml = '';
if ($firmaMedico !== '' && preg_match('/^data:image\/(png|jpeg|jpg);base64,/', $firmaMedico)) {
    $footerFirmaHtml .= '<img src="' . $firmaMedico . '" alt="Firma del médico" style="max-width: 230px; max-height: 66px; display: block; margin: 4px auto -18px auto; object-fit: contain;">';
}

$footerBloqueMedicoHtml = '<div style="width: 220px; margin: 0 auto; text-align: center;">
    <div style="font-size: 10px; color: #666; margin-bottom: 1px; line-height: 1.1;">Realizado por</div>
    <div style="margin: 0 auto 1px auto;">' . $footerFirmaHtml . '</div>
    <div style="font-size: 10px; font-weight: 600; line-height: 1.15;">' . htmlspecialchars($medicoNombre) . '</div>' .
    ($especialidad !== '' ? '<div style="font-size: 9px; color: #666; line-height: 1.1;">' . htmlspecialchars($especialidad) . '</div>' : '') .
    ($colegiaturaTexto !== '' ? '<div style="font-size: 9px; color: #666; line-height: 1.1;">' . htmlspecialchars($colegiaturaTexto) . '</div>' : '') . '
</div>';

$footerHtml = '<div style="font-family: Arial, sans-serif; font-size: 8px; color: #444;">
    <div style="padding-top: 3px;">
        <table width="100%" cellspacing="0" cellpadding="0" style="border-collapse: collapse;">
            <tr>
                <td width="62%" style="vertical-align: top;"></td>
                <td width="38%" style="text-align: center; vertical-align: top;">
                    ' . $footerBloqueMedicoHtml . '
                </td>
            </tr>
        </table>
    </div>
    <div style="border-top: 2px solid #0066cc; margin-top: 3px; padding-top: 3px; text-align: center;">
        <div style="font-size: 8px; color: #333; margin-bottom: 1px; font-weight: bold;">' . htmlspecialchars($nombreClinica) . '</div>
        <div style="font-size: 7px; color: #666; margin-bottom: 1px;">'
            . ($direccion ? htmlspecialchars($direccion) . ' | ' : '')
            . ($telefono ? htmlspecialchars($telefono) . ' | ' : '')
            . ($email ? htmlspecialchars($email) . ' | ' : '')
            . ($website ? htmlspecialchars($website) : '') .
        '</div>
        <div style="font-size: 7px; color: #999;">Documento generado electrónicamente el ' . htmlspecialchars($fechaHoy) . ' | RUC: ' . htmlspecialchars($ruc) . '</div>
    </div>
    <div style="text-align: right; font-size: 8px; color: #666; margin-top: 2px;">Pagina {PAGENO} de {nbpg}</div>
</div>';

// ═══════════════════════════════════════════════════════════════════════════
// 5. Generar PDF con mPDF
// ═══════════════════════════════════════════════════════════════════════════
try {
    // Crear directorio de salida si no existe
    $uploadDir = __DIR__ . '/uploads/informes_imagenologia';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }
    
    // Configurar mPDF con fuentes y margen
    $defaultConfig = (new ConfigVariables())->getDefaults();
    $fontDirs = $defaultConfig['fontDir'];
    $defaultFontConfig = (new FontVariables())->getDefaults();
    $fontData = $defaultFontConfig['fontdata'];
    
    $opcionesMpdf = [
        'fontDir' => $fontDirs,
        'fontdata' => $fontData,
        'margin_left' => 10,
        'margin_right' => 10,
        'margin_top' => 15,
        'margin_bottom' => 44,
        'margin_footer' => 4,
        'encoding' => 'UTF-8',
    ];
    if (isset($armarEncabezadoHoja)) {
        // Con encabezado en cada hoja el margen superior se estira solo hasta alojar logos + banner.
        $opcionesMpdf += ['margin_header' => 8, 'setAutoTopMargin' => 'stretch', 'autoMarginPadding' => 3];
    }
    $mpdf = new Mpdf($opcionesMpdf);

    // Footer fijo con firma/sello + datos de clinica y numeracion en todas las paginas.
    $mpdf->SetHTMLFooter($footerHtml);
    
    // Escribir HTML
    $htmlFinal = img_pdf_escalar_cuerpo($html, img_pdf_font_scale_factor($pdfFontScale));
    if (isset($armarEncabezadoHoja)) {
        // Las hojas nuevas (con su propio banner) son "hojas con nombre": necesitan el pie (firma, datos de la clinica, pagina X de Y) declarado
        // tambien para ellas; si no, solo la primera hoja sale con firma.
        $pieHoja = '<htmlpagefooter name="piepagina">' . $footerHtml . '</htmlpagefooter>';
        $htmlFinal = (string)preg_replace('/<body([^>]*)>/i', '<body$1>' . $pieHoja, $htmlFinal, 1, $reemplazos);
        if (empty($reemplazos)) {
            $htmlFinal = $pieHoja . $htmlFinal;
        }
        [$htmlFinal, $encabezadoPrimeraHoja] = img_pdf_encabezados_por_hoja($htmlFinal, $armarEncabezadoHoja, 'piepagina');
        $mpdf->SetHTMLHeader($encabezadoPrimeraHoja);
    } else {
        $htmlFinal = (string)preg_replace('/<!--HOJA:[01]\|[A-Za-z0-9+\/=]*-->/', '', $htmlFinal);
    }
    $mpdf->WriteHTML($htmlFinal);
    
    // Generar nombre de archivo
    $nombreArchivo = 'informe_imagenologia_' . $informeId . '_' . date('YmdHis') . '.pdf';
    $nombreDescarga = construir_nombre_pdf_imagenologia($informe);
    $rutaCompleta = $uploadDir . '/' . $nombreArchivo;
    $rutaRelativa = 'uploads/informes_imagenologia/' . $nombreArchivo;
    
    // Guardar PDF
    $mpdf->Output($rutaCompleta, \Mpdf\Output\Destination::FILE);
    
    // Actualizar BD con ruta del PDF
    // Generar el PDF final cierra el informe: no depende de que el cliente envie despues la accion "completar".
    $ahora = date('Y-m-d H:i:s');
    $stmt = $mysqli->prepare("
        UPDATE imagenologia_informes 
        SET pdf_path = ?, pdf_generado_at = ?, updated_at = ?,
            estado = CASE WHEN estado = 'archivado' THEN estado ELSE 'completado' END
        WHERE id = ?
    ");
    
    $stmt->bind_param('sssi', $rutaRelativa, $ahora, $ahora, $informeId);
    $stmt->execute();
    $stmt->close();

    episodio_marcar_agenda_imagen_atendida($mysqli, $ordenImagenId, $usuarioId);
    
    // Registrar en historial
    $stmtHist = $mysqli->prepare('
        INSERT INTO imagenologia_informes_historial (
            informe_id, version, usuario_id, usuario_nombre, tipo_cambio, created_at
        ) SELECT 
            ?, (SELECT COALESCE(MAX(version), 0) + 1 FROM imagenologia_informes_historial WHERE informe_id = ?),
            ?, ?, ?, ?
    ');
    
    if ($stmtHist) {
        $tipoHist = 'generacion_pdf';
        $stmtHist->bind_param('iiisss', $informeId, $informeId, $usuarioId, $usuarioNombre, $tipoHist, $ahora);
        $stmtHist->execute();
        $stmtHist->close();
    }
    
    if ($pdfInterno) {
        return ['pdf_path' => $rutaRelativa];
    }

    echo json_encode([
        'success' => true,
        'pdf_url' => '/' . $rutaRelativa,
        'pdf_path' => $rutaRelativa,
        'pdf_filename' => $nombreDescarga,
        'mensaje' => 'PDF generado exitosamente'
    ]);
    
} catch (\Exception $e) {
    if ($pdfInterno) {
        error_log('Portal: no se pudo generar el PDF del informe ' . $informeId . ': ' . $e->getMessage());
        return null;
    }
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Error al generar PDF: ' . $e->getMessage()
    ]);
}
?>
