<?php

// Vigencia de las evaluaciones ocupacionales y aviso de vencimiento por WhatsApp.
// GET: trabajadores con su última evaluación aprobada, fecha de vencimiento y mensaje listo para enviar.
// POST accion=registrar_aviso: deja constancia (quién, cuándo, a qué número) de un aviso enviado.
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}

require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_ocupacional.php';
require_once __DIR__ . '/modules/OcupacionalCacheEsquema.php';
require_once __DIR__ . '/modules/OcupacionalTrabajadorIdentidad.php';
require_once __DIR__ . '/modules/OcupacionalVigencia.php';

function out_vig($code, $payload)
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$usuario = $_SESSION['usuario'] ?? null;
if (!is_array($usuario)) {
    out_vig(401, ['success' => false, 'error' => 'No autenticado']);
}
if (strtolower(trim((string)($usuario['rol'] ?? ''))) !== 'administrador') {
    $raw = $usuario['permisos'] ?? [];
    if (is_string($raw)) {
        $raw = json_decode($raw, true);
    }
    $permisos = is_array($raw) ? array_map('strval', $raw) : [];
    if (!in_array('access_salud_ocupacional', $permisos, true)
        || (!in_array('registrar_trabajadores_ocupacional', $permisos, true) && !in_array('gestionar_empresas_ocupacional', $permisos, true))) {
        out_vig(403, ['success' => false, 'error' => 'No autorizado para esta accion']);
    }
}

function config_vig($conn, $clave, $defecto)
{
    if (!OcupacionalCacheEsquema::tablaExiste($conn, 'ocupacional_configuracion')) {
        return $defecto;
    }
    $stmt = $conn->prepare('SELECT valor FROM ocupacional_configuracion WHERE clave = ? LIMIT 1');
    if (!$stmt) {
        return $defecto;
    }
    $stmt->bind_param('s', $clave);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (string)$row['valor'] : $defecto;
}

$hayAvisos = OcupacionalCacheEsquema::tablaExiste($mysqliOcup, 'ocupacional_avisos');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $payload = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($payload) || ($payload['accion'] ?? '') !== 'registrar_aviso') {
        out_vig(422, ['success' => false, 'error' => 'accion POST no soportada']);
    }
    if (!$hayAvisos) {
        out_vig(409, ['success' => false, 'error' => 'Falta aplicar la migracion sql/2026-12-25']);
    }
    $ordenId = (int)($payload['orden_id'] ?? 0);
    $destino = OcupacionalVigencia::normalizarTelefono((string)($payload['destino'] ?? ''));
    $mensaje = mb_substr(trim((string)($payload['mensaje'] ?? '')), 0, 1000, 'UTF-8');
    if ($ordenId <= 0 || $destino === '' || $mensaje === '') {
        out_vig(422, ['success' => false, 'error' => 'orden_id, destino y mensaje son obligatorios']);
    }
    $stmt = $mysqliOcup->prepare('SELECT trabajador_id, empresa_id FROM ocupacional_ordenes WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $ordenId);
    $stmt->execute();
    $o = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$o) {
        out_vig(404, ['success' => false, 'error' => 'Orden no encontrada']);
    }
    $uid = (int)($usuario['id'] ?? 0);
    $ins = $mysqliOcup->prepare('INSERT INTO ocupacional_avisos (orden_id, trabajador_id, empresa_id, destino, mensaje, created_by) VALUES (?, ?, ?, ?, ?, ?)');
    $tid = (int)$o['trabajador_id'];
    $eid = (int)$o['empresa_id'];
    $ins->bind_param('iiissi', $ordenId, $tid, $eid, $destino, $mensaje, $uid);
    $ins->execute();
    $ins->close();
    out_vig(200, ['success' => true, 'data' => ['orden_id' => $ordenId]]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    out_vig(405, ['success' => false, 'error' => 'Metodo no permitido']);
}

$meses = OcupacionalVigencia::normalizarMeses(config_vig($mysqliOcup, 'vigencia_meses', (string)OcupacionalVigencia::MESES_DEFECTO));
$diasAviso = OcupacionalVigencia::normalizarDiasAviso(config_vig($mysqliOcup, 'aviso_dias_antes', (string)OcupacionalVigencia::DIAS_AVISO_DEFECTO));
$plantilla = config_vig($mysqliOcup, 'aviso_plantilla', '');
$estadoFiltro = (string)($_GET['estado'] ?? 'alerta');
if (!in_array($estadoFiltro, ['alerta', 'todos', 'vencido', 'por_vencer', 'vigente'], true)) {
    out_vig(422, ['success' => false, 'error' => 'estado invalido']);
}
$empresaFiltro = (int)($_GET['empresa_id'] ?? 0);

// Nombre de la clínica para el mensaje.
$clinica = '';
try {
    $res = $mysqli->query('SELECT nombre_clinica FROM configuracion_clinica ORDER BY id ASC LIMIT 1');
    if ($res && ($r = $res->fetch_assoc())) {
        $clinica = trim((string)$r['nombre_clinica']);
    }
} catch (Throwable $e) {
    $clinica = '';
}

$ultimoAviso = $hayAvisos
    ? 'LEFT JOIN (SELECT trabajador_id, MAX(created_at) AS ultimo_aviso FROM ocupacional_avisos GROUP BY trabajador_id) av ON av.trabajador_id = o.trabajador_id'
    : '';
$colAviso = $hayAvisos ? 'av.ultimo_aviso' : 'NULL';
$estadosCerrados = "'completada','cerrada'";
$sql = "SELECT o.id AS orden_id, o.trabajador_id, o.empresa_id, o.aptitud_final, COALESCE(o.certificado_fecha_evaluacion, o.fecha_orden) AS fecha_eval,
               te.nombre AS tipo_nombre, e.razon_social, e.telefono_1, e.telefono, e.telefono_2, e.contacto_1,
               t.documento_numero, t.puesto_trabajo, t.external_patient_id, $colAviso AS ultimo_aviso
        FROM ocupacional_ordenes o
        INNER JOIN pacientes_ocupacionales t ON t.id = o.trabajador_id AND t.estado_laboral = 'activo'
        INNER JOIN empresas_ocupacionales e ON e.id = o.empresa_id
        INNER JOIN ocupacional_tipos_evaluacion te ON te.id = o.tipo_evaluacion_id
        $ultimoAviso
        WHERE o.estado IN ($estadosCerrados) AND o.aptitud_final IS NOT NULL AND LOWER(te.nombre) NOT LIKE '%retiro%' AND LOWER(te.codigo) NOT LIKE 'ret%'
          AND o.id = (SELECT o2.id FROM ocupacional_ordenes o2 WHERE o2.trabajador_id = o.trabajador_id AND o2.estado IN ($estadosCerrados) AND o2.aptitud_final IS NOT NULL
                      ORDER BY COALESCE(o2.certificado_fecha_evaluacion, o2.fecha_orden) DESC, o2.id DESC LIMIT 1)
          AND NOT EXISTS (SELECT 1 FROM ocupacional_ordenes o3 WHERE o3.trabajador_id = o.trabajador_id AND o3.estado IN ('emitida','en_proceso','observada')
                          AND o3.fecha_orden >= COALESCE(o.certificado_fecha_evaluacion, o.fecha_orden))"
    . ($empresaFiltro > 0 ? ' AND o.empresa_id = ' . $empresaFiltro : '')
    . ' ORDER BY fecha_eval ASC LIMIT 5000';
$res = $mysqliOcup->query($sql);
if (!$res) {
    out_vig(500, ['success' => false, 'error' => 'No se pudo consultar las vigencias']);
}

$hoy = (new DateTime('now', new DateTimeZone('America/Lima')))->format('Y-m-d');
$filas = [];
$pares = [];
while ($r = $res->fetch_assoc()) {
    $vence = OcupacionalVigencia::fechaVencimiento((string)$r['fecha_eval'], $meses);
    if ($vence === '') {
        continue;
    }
    $dias = OcupacionalVigencia::diasRestantes($vence, $hoy);
    $estado = OcupacionalVigencia::clasificar($dias, $diasAviso);
    if ($estadoFiltro === 'alerta' ? $estado === 'vigente' : ($estadoFiltro !== 'todos' && $estado !== $estadoFiltro)) {
        continue;
    }
    $pares[(int)$r['trabajador_id']] = (int)($r['external_patient_id'] ?? 0);
    $filas[] = ['r' => $r, 'vence' => $vence, 'dias' => $dias, 'estado' => $estado];
}
$identidades = OcupacionalTrabajadorIdentidad::mapa($mysqliOcup, $mysqli, $pares);

$q = mb_strtolower(trim((string)($_GET['q'] ?? '')), 'UTF-8');
$data = [];
foreach ($filas as $f) {
    $r = $f['r'];
    $nombre = OcupacionalTrabajadorIdentidad::nombreCompleto($identidades[(int)$r['trabajador_id']] ?? []);
    if ($q !== '' && mb_strpos(mb_strtolower($nombre . ' ' . $r['razon_social'] . ' ' . $r['documento_numero'], 'UTF-8'), $q) === false) {
        continue;
    }
    $tel = OcupacionalVigencia::primerTelefono([$r['telefono_1'] ?? '', $r['telefono'] ?? '', $r['telefono_2'] ?? '']);
    $mensaje = OcupacionalVigencia::renderPlantilla($plantilla, [
        'contacto' => trim((string)($r['contacto_1'] ?? '')) !== '' ? trim((string)$r['contacto_1']) : 'equipo de ' . $r['razon_social'],
        'trabajador' => $nombre !== '' ? $nombre : 'su trabajador',
        'empresa' => (string)$r['razon_social'],
        'tipo' => (string)$r['tipo_nombre'],
        'estado_texto' => $f['estado'] === 'vencido' ? 'venció' : 'vence',
        'fecha' => OcupacionalVigencia::fechaLegible($f['vence']),
        'dias' => (string)abs($f['dias']),
        'clinica' => $clinica !== '' ? $clinica : 'la clínica',
    ]);
    $data[] = [
        'orden_id' => (int)$r['orden_id'],
        'trabajador_id' => (int)$r['trabajador_id'],
        'trabajador' => $nombre,
        'documento_numero' => (string)$r['documento_numero'],
        'puesto_trabajo' => (string)$r['puesto_trabajo'],
        'empresa_id' => (int)$r['empresa_id'],
        'empresa' => (string)$r['razon_social'],
        'tipo' => (string)$r['tipo_nombre'],
        'aptitud_final' => (string)$r['aptitud_final'],
        'fecha_evaluacion' => (string)$r['fecha_eval'],
        'vence' => $f['vence'],
        'dias_restantes' => $f['dias'],
        'estado' => $f['estado'],
        'telefono_destino' => $tel,
        'mensaje' => $mensaje,
        'url_whatsapp' => OcupacionalVigencia::urlWhatsapp($tel, $mensaje),
        'ultimo_aviso' => $r['ultimo_aviso'] ? (string)$r['ultimo_aviso'] : '',
    ];
}
usort($data, fn($a, $b) => $a['dias_restantes'] <=> $b['dias_restantes']);

$resumen = ['vencido' => 0, 'por_vencer' => 0];
foreach ($data as $d) {
    if (isset($resumen[$d['estado']])) {
        $resumen[$d['estado']]++;
    }
}
out_vig(200, ['success' => true, 'data' => $data, 'meta' => ['vigencia_meses' => $meses, 'aviso_dias_antes' => $diasAviso, 'hoy' => $hoy, 'resumen' => $resumen, 'avisos_habilitados' => $hayAvisos]]);
