<?php
/**
 * PDF de los documentos del egreso (módulo 'hospitalizacion'):
 *   GET ?tipo=epicrisis|informe_alta|retiro_voluntario&hospitalizacion_id=N
 * Acceso: administrador, médico y enfermería (datos clínicos: no disponible para recepción).
 */
require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/modules/ModulosInstalacion.php';
require_once __DIR__ . '/modules/Hospitalizacion.php';
require_once __DIR__ . '/modules/HospitalizacionDocumentos.php';
require_once __DIR__ . '/modules/HospitalizacionAccesos.php';

use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Mpdf\HTMLParserMode;

function hpdf_error(int $codigo, string $msg): void {
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

$usuario = $_SESSION['usuario'] ?? null;
if (!is_array($usuario) && (int)($_SESSION['medico_id'] ?? 0) > 0) {
    $usuario = ['id' => (int)$_SESSION['medico_id'], 'rol' => 'medico'];
}
if (!is_array($usuario)) { hpdf_error(401, 'No autenticado'); }
$rol = strtolower(trim((string)($usuario['rol'] ?? '')));
if (!in_array($rol, ['administrador', 'medico', 'enfermero'], true)) { hpdf_error(403, 'No autorizado'); }
ModulosInstalacion::exigir($conn, 'hospitalizacion');
if (!Hospitalizacion::asegurarEsquema($conn)) { hpdf_error(500, 'No se pudo preparar el módulo'); }

$tipo = (string)($_GET['tipo'] ?? '');
$hid = (int)($_GET['hospitalizacion_id'] ?? 0);
try {
    if ($tipo === 'consentimiento') {
        $cons = HospitalizacionConsentimientos::obtener($conn, (int)($_GET['consentimiento_id'] ?? 0));
        if (!$cons || $cons['estado'] === 'anulado') { hpdf_error(404, 'El consentimiento no existe o fue anulado'); }
        $hid = (int)$cons['hospitalizacion_id'];
    }
    $datos = HospitalizacionEgreso::datosDocumento($conn, $hid);
    $actorAcceso = ['id' => $rol === 'medico' ? (int)($_SESSION['medico_id'] ?? ($usuario['id'] ?? 0)) : (int)($usuario['id'] ?? 0), 'nombre' => (string)($usuario['nombre'] ?? ''), 'rol' => $rol];
    if (in_array($tipo, ['epicrisis', 'informe_alta', 'retiro_voluntario', 'consentimiento'], true)) {
        HospitalizacionAccesos::registrar($conn, $hid, 'pdf_' . $tipo, $actorAcceso, $_SERVER['REMOTE_ADDR'] ?? null);
    }
    if ($tipo !== 'consentimiento' && !in_array($datos['hospitalizacion']['estado'], ['alta_medica', 'alta'], true)) {
        hpdf_error(409, 'El documento se emite al egreso del paciente');
    }
    if ($tipo === 'epicrisis') { $html = HospitalizacionDocumentos::epicrisis($datos); $titulo = 'Epicrisis'; }
    elseif ($tipo === 'consentimiento') { $html = HospitalizacionDocumentos::consentimiento($datos, $cons); $titulo = 'Consentimiento informado'; }
    elseif ($tipo === 'informe_alta') { $html = HospitalizacionDocumentos::informeAlta($datos); $titulo = 'Informe de alta'; }
    elseif ($tipo === 'retiro_voluntario') {
        if (($datos['hospitalizacion']['tipo_egreso'] ?? '') !== 'retiro_voluntario') { hpdf_error(409, 'Este egreso no es un retiro voluntario'); }
        $html = HospitalizacionDocumentos::retiroVoluntario($datos); $titulo = 'Hoja de retiro voluntario';
    } else { hpdf_error(400, 'Tipo de documento desconocido'); }
    $mpdf = new Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 14, 'margin_right' => 14, 'margin_top' => 12, 'margin_bottom' => 12]);
    $mpdf->SetTitle($titulo);
    $mpdf->WriteHTML(HospitalizacionDocumentos::css(), HTMLParserMode::HEADER_CSS);
    $mpdf->WriteHTML($html, HTMLParserMode::HTML_BODY);
    $pdf = $mpdf->Output('', Destination::STRING_RETURN);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $tipo . '_' . $hid . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
} catch (InvalidArgumentException $e) {
    hpdf_error(400, $e->getMessage());
} catch (Throwable $e) {
    error_log('api_hospitalizacion_pdf: ' . $e->getMessage());
    hpdf_error(500, 'No se pudo generar el documento');
}
