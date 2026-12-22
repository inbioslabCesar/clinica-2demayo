<?php

// Configuracion del modulo de Salud Ocupacional (regla de aptitud y confidencialidad del portal de empresas).
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}

require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_ocupacional.php';
require_once __DIR__ . '/modules/OcupacionalCacheEsquema.php';
require_once __DIR__ . '/modules/OcupacionalReglaAptitud.php';

function out_config_ocup($code, $payload)
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$usuario = $_SESSION['usuario'] ?? null;
if (!is_array($usuario)) {
    out_config_ocup(401, ['success' => false, 'error' => 'No autenticado']);
}
$rol = strtolower(trim((string)($usuario['rol'] ?? '')));
if ($rol !== 'administrador') {
    $raw = $usuario['permisos'] ?? [];
    if (is_string($raw)) {
        $raw = json_decode($raw, true);
    }
    $permisos = is_array($raw) ? array_map('strval', $raw) : [];
    if (!in_array('access_salud_ocupacional', $permisos, true) || !in_array('gestionar_empresas_ocupacional', $permisos, true)) {
        out_config_ocup(403, ['success' => false, 'error' => 'No autorizado para esta accion']);
    }
}
if (!OcupacionalCacheEsquema::tablaExiste($mysqliOcup, 'ocupacional_configuracion')) {
    out_config_ocup(409, ['success' => false, 'error' => 'Falta aplicar la migracion sql/2026-12-23']);
}

// clave => [defecto, validador]
$claves = [
    'regla_aptitud' => ['aviso', fn($v) => in_array($v, OcupacionalReglaAptitud::MODOS, true)],
    'portal_mostrar_monto' => ['1', fn($v) => in_array($v, ['0', '1'], true)],
    'portal_descargar_interconsulta' => ['1', fn($v) => in_array($v, ['0', '1'], true)],
    // Trabajadores aislados de los pacientes de la clinica (requiere sql/2026-12-24; por defecto apagado).
    // Vigencia de las evaluaciones y aviso de vencimiento (sql/2026-12-25 para el registro de avisos).
    'vigencia_meses' => ['12', fn($v) => ctype_digit($v) && (int)$v >= 1 && (int)$v <= 60],
    'aviso_dias_antes' => ['30', fn($v) => ctype_digit($v) && (int)$v >= 1 && (int)$v <= 180],
    'aviso_plantilla' => ['', fn($v) => mb_strlen($v, 'UTF-8') <= 250],
    // Certificado de retiro en el portal: por defecto SIN diagnosticos ni recomendaciones (datos clinicos).
    'portal_certificado_retiro_conclusiones' => ['0', fn($v) => in_array($v, ['0', '1'], true)],
    // Ciudad que se imprime en los documentos legales de apoyo.
    // Consentimientos de VIH y hCG beta: solo las clinicas que hacen esas pruebas los activan.
    'documentos_vih_hcg' => ['0', fn($v) => in_array($v, ['0', '1'], true)],
    'documentos_ciudad' => ['', fn($v) => mb_strlen($v, 'UTF-8') <= 60],
    'trabajadores_aislados' => ['0', fn($v) => in_array($v, ['0', '1'], true)],
];

function leer_config_ocup($conn, array $claves)
{
    $out = [];
    foreach ($claves as $k => [$def]) {
        $out[$k] = $def;
    }
    $res = $conn->query('SELECT clave, valor FROM ocupacional_configuracion');
    while ($res && ($r = $res->fetch_assoc())) {
        if (isset($claves[$r['clave']])) {
            $out[$r['clave']] = (string)$r['valor'];
        }
    }
    return $out;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $cfg = leer_config_ocup($mysqliOcup, $claves);
    $desde = '';
    $res = $mysqliOcup->query("SELECT valor FROM ocupacional_configuracion WHERE clave = 'regla_desde' LIMIT 1");
    if ($res && ($r = $res->fetch_assoc())) {
        $desde = (string)$r['valor'];
    }
    out_config_ocup(200, ['success' => true, 'data' => ['configuracion' => $cfg, 'regla_desde' => $desde]]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    out_config_ocup(405, ['success' => false, 'error' => 'Metodo no permitido']);
}
$payload = json_decode((string)file_get_contents('php://input'), true);
$cambios = is_array($payload['configuracion'] ?? null) ? $payload['configuracion'] : [];
$usuarioId = (int)($usuario['id'] ?? 0);
$stmt = $mysqliOcup->prepare('INSERT INTO ocupacional_configuracion (clave, valor, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor), updated_by = VALUES(updated_by)');
if (!$stmt) {
    out_config_ocup(500, ['success' => false, 'error' => 'No se pudo guardar la configuracion']);
}
foreach ($cambios as $clave => $valor) {
    if (!isset($claves[$clave])) {
        out_config_ocup(422, ['success' => false, 'error' => 'Clave de configuracion desconocida: ' . $clave]);
    }
    $v = trim((string)(is_bool($valor) ? ($valor ? '1' : '0') : $valor));
    if ($clave === 'trabajadores_aislados' && $v === '1' && !OcupacionalCacheEsquema::columnaExiste($mysqliOcup, 'pacientes_ocupacionales', 'nombres')) {
        out_config_ocup(409, ['success' => false, 'error' => 'Primero aplique la migracion sql/2026-12-24 (identidad propia de trabajadores)']);
    }
    if (!$claves[$clave][1]($v)) {
        out_config_ocup(422, ['success' => false, 'error' => 'Valor no valido para ' . $clave]);
    }
    $stmt->bind_param('ssi', $clave, $v, $usuarioId);
    $stmt->execute();
}
$stmt->close();
out_config_ocup(200, ['success' => true, 'data' => ['configuracion' => leer_config_ocup($mysqliOcup, $claves)]]);
