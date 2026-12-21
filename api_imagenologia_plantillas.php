<?php
/**
 * API: Plantillas de Imagenología — CRUD completo
 * GET  ?mode=list              → Listar todas (admin: activas e inactivas)
 * GET  ?tipo=ecografia         → Plantillas activas por tipo (modal informe)
 * GET  ?id=X                   → Plantilla específica por ID
 * POST                         → Crear o actualizar plantilla (solo admin)
 * DELETE ?id=X                 → Desactivar plantilla (solo admin)
 */

require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth_check.php';

$imgEncodingPath = __DIR__ . '/imagenologia_encoding.php';
if (is_file($imgEncodingPath)) {
    require_once $imgEncodingPath;
}

if (!function_exists('img_fix_mojibake_string')) {
    function img_fix_mojibake_string($value): string {
        return (string)$value;
    }
}

if (!function_exists('img_fix_mojibake_recursive')) {
    function img_fix_mojibake_recursive($value) {
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $k => $v) {
            $value[$k] = is_array($v) ? img_fix_mojibake_recursive($v) : (is_string($v) ? img_fix_mojibake_string($v) : $v);
        }
        return $value;
    }
}

header('Content-Type: application/json; charset=utf-8');

$usuario = $_SESSION['usuario'] ?? $_SESSION['medico'] ?? null;
if (!$usuario && isset($_SESSION['medico_id'])) {
    $usuario = ['id' => (int)$_SESSION['medico_id'], 'rol' => 'medico'];
}
$rol     = strtolower(trim((string)($usuario['rol'] ?? '')));

if (!$usuario) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Acceso denegado']);
    exit;
}

$isAdmin = ($rol === 'administrador');

require_once __DIR__ . '/modules/ImagenologiaCamposModule.php';

function img_has_column(mysqli $db, string $table, string $column): bool {
    static $cache = [];
    $cacheKey = $table . '.' . $column;
    if (array_key_exists($cacheKey, $cache)) {
        return $cache[$cacheKey];
    }

    $stmt = $db->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1');
    if (!$stmt) {
        $cache[$cacheKey] = false;
        return false;
    }
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $res = $stmt->get_result();
    $ok = ($res && $res->num_rows > 0);
    $stmt->close();
    $cache[$cacheKey] = $ok;
    return $ok;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET' && session_status() === PHP_SESSION_ACTIVE) {
    // Permite paralelizar lecturas en frontend (evita cola por lock de sesión PHP).
    session_write_close();
}

// ─ Migración idempotente: añadir clinic_key si no existe ─────────────────────
if ($method !== 'GET' && !img_has_column($mysqli, 'imagenologia_plantillas', 'clinic_key')) {
    // Mejor esfuerzo: si el usuario DB no tiene ALTER, el endpoint debe seguir funcionando.
    $mysqli->query("ALTER TABLE imagenologia_plantillas ADD COLUMN clinic_key VARCHAR(120) NULL");
}

// Solo administradores pueden escribir
if ($method !== 'GET' && !$isAdmin) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Solo administradores pueden modificar plantillas de imagenología']);
    exit;
}

// ─ Helpers ───────────────────────────────────────────────────────────────────
function img_normalize_tipo(string $tipo): string {
    $t = strtolower(trim($tipo));
    if (in_array($t, ['rayos_x', 'rayos x', 'rx'], true)) return 'rayosx';
    if ($t === 'ecografia') return 'ecografia';
    if ($t === 'tomografia') return 'tomografia';
    return $t;
}

function img_contains(string $haystack, string $needle): bool {
    if ($needle === '') return false;
    return strpos($haystack, $needle) !== false;
}

function img_default_valor_base(array $campo, string $tipoExamen = '', string $sectionId = ''): string {
    $fieldType = strtolower(trim((string)($campo['type'] ?? 'textarea')));
    $fieldId = strtolower(trim((string)($campo['id'] ?? '')));
    $label = strtolower(trim((string)($campo['label'] ?? '')));
    $section = strtolower(trim($sectionId));
    $tipo = img_normalize_tipo($tipoExamen);

    if ($fieldType === 'number') {
        return '';
    }

    if ($section === 'conclusion' || img_contains($fieldId, 'resumen') || img_contains($fieldId, 'conclusion')) {
        return 'No se identifican hallazgos patologicos significativos en el estudio realizado.';
    }

    if ($tipo === 'ecografia') {
        if (img_contains($fieldId, 'higado') || img_contains($label, 'higado')) {
            return 'Higado de tamano conservado, ecoestructura homogenea, sin lesiones focales.';
        }
        if (img_contains($fieldId, 'vesicula') || img_contains($label, 'vesicula')) {
            return 'Vesicula biliar de pared fina, sin imagenes litiasicas ni signos inflamatorios.';
        }
        if (img_contains($fieldId, 'pancreas') || img_contains($label, 'pancreas')) {
            return 'Pancreas de contornos regulares y ecoestructura conservada.';
        }
        if (img_contains($fieldId, 'rinon') || img_contains($fieldId, 'ri') || img_contains($label, 'rinon') || img_contains($label, 'ri')) {
            return 'Rinones de tamano y morfologia conservados, sin dilatacion pielocalicial ni litiasis visible.';
        }
        if (img_contains($fieldId, 'bazo') || img_contains($label, 'bazo')) {
            return 'Bazo de dimensiones conservadas y ecoestructura homogenea.';
        }
    }

    if ($tipo === 'rayosx') {
        if (img_contains($fieldId, 'tecnica') || img_contains($fieldId, 'posicion')) {
            return 'Estudio realizado en proyeccion estandar con calidad diagnostica adecuada.';
        }
        if (img_contains($fieldId, 'mediastino') || img_contains($label, 'mediastino')) {
            return 'Mediastino sin ensanchamiento; silueta cardiomediastinica dentro de limites esperados.';
        }
        if (img_contains($fieldId, 'campos') || img_contains($fieldId, 'pulmonares') || img_contains($label, 'pulmonares')) {
            return 'Campos pulmonares sin focos de consolidacion ni signos de proceso infiltrativo agudo.';
        }
    }

    if ($tipo === 'tomografia') {
        if (img_contains($fieldId, 'protocolo') || img_contains($fieldId, 'tecnica')) {
            return 'Exploracion tomografica multicorte segun protocolo institucional, con reconstrucciones multiplanares.';
        }
        if (img_contains($fieldId, 'medicion') || img_contains($label, 'medicion')) {
            return 'No se evidencian lesiones que requieran mediciones adicionales.';
        }
    }

    if ($fieldType === 'text') {
        return 'Sin alteraciones relevantes.';
    }

    return 'Sin alteraciones significativas en este apartado.';
}

function img_normalize_secciones(array $sections): array {
    $clean = [];
    $allowedWidths = ['sixth', 'quarter', 'third', 'half', 'full'];
    foreach ($sections as $s) {
        $id     = trim((string)($s['id'] ?? ''));
        $nombre = trim((string)($s['nombre'] ?? ''));
        if ($id === '' || $nombre === '') continue;
        $campos = [];
        foreach ((array)($s['campos'] ?? []) as $c) {
            $cid = trim((string)($c['id'] ?? ''));
            if ($cid === '') continue;
            $tipo = strtolower(trim((string)($c['type'] ?? 'textarea')));
            if (!in_array($tipo, img_campos_tipos_validos(), true)) $tipo = 'textarea';
            $width = strtolower(trim((string)($c['width'] ?? 'full')));
            if (!in_array($width, $allowedWidths, true)) {
                $width = 'full';
            }
            $campoNuevo = [
                'id'          => $cid,
                'label'       => trim((string)($c['label'] ?? '')),
                'type'        => $tipo,
                'width'       => $width,
                'break_after' => (bool)($c['break_after'] ?? $c['breakAfter'] ?? false),
                'placeholder' => trim((string)($c['placeholder'] ?? '')),
                'valor_base'  => trim((string)($c['valor_base'] ?? '')),
                'usar_valor_base_si_vacio' => array_key_exists('usar_valor_base_si_vacio', (array)$c)
                    ? (bool)$c['usar_valor_base_si_vacio']
                    : true,
                'required'    => (bool)($c['required'] ?? false),
            ];
            // Config propia de los tipos v2 (opciones, frases, checklist, tabla, grupo, cálculos)
            $campoNuevo = array_merge($campoNuevo, img_campos_config_tipo((array)$c, $tipo));
            if (!img_campos_tiene_contenido_estructural($campoNuevo)) {
                continue;
            }
            $campos[] = $campoNuevo;
        }
        if (!empty($campos)) {
            $clean[] = ['id' => $id, 'nombre' => $nombre, 'campos' => $campos];
        }
    }
    return $clean;
}

function img_normalize_pdf_layout_mode($value): string {
    $mode = strtolower(trim((string)$value));
    return $mode === 'compact' ? 'compact' : 'normal';
}

function img_validate_structure_ids(array $sections): string {
    $sectionIds = [];
    foreach ($sections as $section) {
        $sectionId = strtolower(trim((string)($section['id'] ?? '')));
        if ($sectionId === '') {
            continue;
        }
        if (isset($sectionIds[$sectionId])) {
            return 'Hay IDs de sección duplicados. Cada sección debe tener un ID técnico único.';
        }
        $sectionIds[$sectionId] = true;

        $fieldIds = [];
        foreach ((array)($section['campos'] ?? []) as $campo) {
            $fieldId = strtolower(trim((string)($campo['id'] ?? '')));
            if ($fieldId === '') {
                continue;
            }
            if (isset($fieldIds[$fieldId])) {
                $sectionNombre = trim((string)($section['nombre'] ?? $sectionId));
                return 'La sección "' . $sectionNombre . '" tiene IDs de campo duplicados. Corrige los IDs antes de guardar.';
            }
            $fieldIds[$fieldId] = true;
        }
    }
    return '';
}

function img_decode_row(array $row): array {
    $row['nombre'] = img_fix_mojibake_string((string)($row['nombre'] ?? ''));
    $row['descripcion'] = img_fix_mojibake_string((string)($row['descripcion'] ?? ''));
    $row['tipo_examen'] = img_fix_mojibake_string((string)($row['tipo_examen'] ?? ''));
    $row['clinic_key'] = img_fix_mojibake_string((string)($row['clinic_key'] ?? ''));

    $row['estructura_json'] = $row['estructura_json']
        ? json_decode((string)$row['estructura_json'], true)
        : null;

    $row['estructura_json'] = img_fix_mojibake_recursive($row['estructura_json']);

    if (is_array($row['estructura_json'])) {
        $row['estructura_json']['pdf_layout_mode'] = img_normalize_pdf_layout_mode($row['estructura_json']['pdf_layout_mode'] ?? 'normal');
    }

    if (isset($row['estructura_json']['sections']) && is_array($row['estructura_json']['sections'])) {
        $tipoExamen = (string)($row['tipo_examen'] ?? '');
        foreach ($row['estructura_json']['sections'] as $sIdx => $section) {
            $sectionId = (string)($section['id'] ?? '');
            if (!isset($section['campos']) || !is_array($section['campos'])) {
                continue;
            }
            foreach ($section['campos'] as $cIdx => $campo) {
                $valorBase = trim((string)($campo['valor_base'] ?? ''));
                $tipoCampoDecode = strtolower(trim((string)($campo['type'] ?? 'textarea')));
                $admiteBaseGenerica = in_array($tipoCampoDecode, ['text', 'textarea', 'number', 'checkbox'], true)
                    || ($tipoCampoDecode === 'select' && empty($campo['options']));
                if ($valorBase === '' && $admiteBaseGenerica) {
                    $valorBase = img_default_valor_base((array)$campo, $tipoExamen, $sectionId);
                }
                $valorBase = img_fix_mojibake_string($valorBase);
                $row['estructura_json']['sections'][$sIdx]['campos'][$cIdx]['valor_base'] = $valorBase;
                $row['estructura_json']['sections'][$sIdx]['campos'][$cIdx]['label'] = img_fix_mojibake_string((string)($campo['label'] ?? ''));
                $row['estructura_json']['sections'][$sIdx]['campos'][$cIdx]['placeholder'] = img_fix_mojibake_string((string)($campo['placeholder'] ?? ''));
                $row['estructura_json']['sections'][$sIdx]['campos'][$cIdx]['usar_valor_base_si_vacio'] =
                    array_key_exists('usar_valor_base_si_vacio', (array)$campo)
                        ? (bool)$campo['usar_valor_base_si_vacio']
                        : true;
            }
        }
    }

    $row['es_activa'] = (int)($row['es_activa'] ?? 1);
    return $row;
}

// ─ GET ────────────────────────────────────────────────────────────────────────
if ($method === 'GET') {
    $mode = trim((string)($_GET['mode'] ?? 'get'));
    $tipo = img_normalize_tipo((string)($_GET['tipo'] ?? ''));
    $id   = (int)($_GET['id'] ?? 0);

    // mode=list: todas las plantillas para el panel admin (activas e inactivas)
    if ($mode === 'list') {
        if (!$isAdmin) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Solo administradores pueden listar todas las plantillas']);
            exit;
        }
        $hasClinicKey = img_has_column($mysqli, 'imagenologia_plantillas', 'clinic_key');
        $clinicKeySel = $hasClinicKey ? ', clinic_key' : ', NULL AS clinic_key';
        $res = $mysqli->query("SELECT id, nombre, tipo_examen, descripcion, es_activa{$clinicKeySel} FROM imagenologia_plantillas ORDER BY tipo_examen, nombre");
        if (!$res) {
            http_response_code(500);
            $payload = ['success' => false, 'error' => 'No se pudo listar plantillas de imagenología'];
            if (function_exists('api_debug_enabled') && api_debug_enabled()) {
                $payload['debug'] = [
                    'mysqli_error' => $mysqli->error,
                    'code' => $mysqli->errno,
                ];
            }
            echo json_encode($payload);
            exit;
        }
        $items = [];
        while ($row = $res->fetch_assoc()) {
            $items[] = $row;
        }
        echo json_encode(['success' => true, 'plantillas' => $items]);
        exit;
    }

    // Por ID específico
    if ($id > 0) {
        $stmt = $mysqli->prepare('SELECT * FROM imagenologia_plantillas WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            echo json_encode(['success' => false, 'error' => 'Plantilla no encontrada']);
            exit;
        }
        echo json_encode(['success' => true, 'plantilla' => img_decode_row($row)]);
        exit;
    }

    // Por tipo (comportamiento original — usado por ModalInformeImagenologia)
    if ($tipo !== '') {
        $stmt = $mysqli->prepare('SELECT id, nombre, tipo_examen, descripcion, estructura_json, es_activa FROM imagenologia_plantillas WHERE tipo_examen = ? AND es_activa = 1 ORDER BY updated_at DESC, id DESC');
        $stmt->bind_param('s', $tipo);
        $stmt->execute();
        $res = $stmt->get_result();
        $plantillas = [];
        while ($row = $res->fetch_assoc()) {
            $plantillas[] = img_decode_row($row);
        }
        $stmt->close();
        echo json_encode(['success' => true, 'plantillas' => $plantillas, 'total' => count($plantillas)]);
        exit;
    }

    // Todas activas (sin filtro de tipo)
    $stmt = $mysqli->prepare('SELECT id, nombre, tipo_examen, descripcion, estructura_json, es_activa FROM imagenologia_plantillas WHERE es_activa = 1 ORDER BY tipo_examen, nombre');
    $stmt->execute();
    $res = $stmt->get_result();
    $plantillas = [];
    while ($row = $res->fetch_assoc()) {
        $plantillas[] = img_decode_row($row);
    }
    $stmt->close();
    echo json_encode(['success' => true, 'plantillas' => $plantillas, 'total' => count($plantillas)]);
    exit;
}

// ─ POST: Crear o actualizar ───────────────────────────────────────────────────
if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'JSON inválido']);
        exit;
    }

    $id          = (int)($input['id'] ?? 0);
    $nombre      = trim((string)($input['nombre'] ?? ''));
    $tipoExamen  = img_normalize_tipo((string)($input['tipo_examen'] ?? ''));
    $descripcion = trim((string)($input['descripcion'] ?? ''));
    $clinicKey   = trim((string)($input['clinic_key'] ?? ''));
    $esActiva    = isset($input['es_activa']) ? (int)(bool)$input['es_activa'] : 1;

    $nombre = img_fix_mojibake_string($nombre);
    $descripcion = img_fix_mojibake_string($descripcion);
    $clinicKey = img_fix_mojibake_string($clinicKey);

    if ($nombre === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'El nombre es requerido']);
        exit;
    }
    if (!in_array($tipoExamen, ['ecografia', 'rayosx', 'tomografia'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Tipo inválido. Usar: ecografia, rayosx, tomografia']);
        exit;
    }

    // Resolver secciones (acepta estructura_json.sections o sections directamente)
    $sectionsRaw = [];
    $pdfLayoutMode = img_normalize_pdf_layout_mode($input['estructura_json']['pdf_layout_mode'] ?? $input['pdf_layout_mode'] ?? 'normal');
    if (isset($input['estructura_json']['sections'])) {
        $sectionsRaw = (array)$input['estructura_json']['sections'];
    } elseif (isset($input['sections'])) {
        $sectionsRaw = (array)$input['sections'];
    }

    $sectionsRaw = img_fix_mojibake_recursive($sectionsRaw);
    $sections = img_normalize_secciones($sectionsRaw);
    if (empty($sections)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'La plantilla debe tener al menos una sección con campos']);
        exit;
    }

    $structureError = img_validate_structure_ids($sections);
    if ($structureError !== '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $structureError]);
        exit;
    }

    $estructuraJson = json_encode([
        'pdf_layout_mode' => $pdfLayoutMode,
        'sections' => $sections,
    ], JSON_UNESCAPED_UNICODE);
    $ahora = date('Y-m-d H:i:s');

    if ($id > 0) {
        $stmt = $mysqli->prepare('UPDATE imagenologia_plantillas SET nombre = ?, tipo_examen = ?, descripcion = ?, estructura_json = ?, clinic_key = ?, es_activa = ?, updated_at = ? WHERE id = ?');
        $stmt->bind_param('sssssisi', $nombre, $tipoExamen, $descripcion, $estructuraJson, $clinicKey, $esActiva, $ahora, $id);
        $stmt->execute();
        $stmt->close();
        echo json_encode(['success' => true, 'id' => $id, 'accion' => 'actualizado']);
    } else {
        $stmt = $mysqli->prepare('INSERT INTO imagenologia_plantillas (nombre, tipo_examen, descripcion, estructura_json, clinic_key, es_activa) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->bind_param('sssssi', $nombre, $tipoExamen, $descripcion, $estructuraJson, $clinicKey, $esActiva);
        $stmt->execute();
        $newId = (int)$mysqli->insert_id;
        $stmt->close();
        echo json_encode(['success' => true, 'id' => $newId, 'accion' => 'creado']);
    }
    exit;
}

// ─ DELETE: Soft-delete (desactivar) ──────────────────────────────────────────
if ($method === 'DELETE') {
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) {
        $inputDel = json_decode(file_get_contents('php://input'), true);
        $id = (int)($inputDel['id'] ?? 0);
    }
    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'id requerido']);
        exit;
    }
    $stmt = $mysqli->prepare('UPDATE imagenologia_plantillas SET es_activa = 0, updated_at = NOW() WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();
    echo json_encode(['success' => true, 'accion' => 'desactivado']);
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => 'Método no permitido']);
?>
