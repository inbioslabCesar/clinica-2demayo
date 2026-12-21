<?php
/**
 * Campos de plantillas de imagenología (modelo v2, compatible con v1).
 *
 * Los tipos nuevos viven dentro de sections[].campos[] y su valor se guarda como TEXTO JSON
 * en contenido_json[seccion][campo] (ver src/utils/imagenologiaCampos.js, que es el espejo JS).
 *
 *  select / radio / date / text / textarea / number / checkbox → string simple
 *  multiselect → ["A","B"]        sentence → {"slot":"valor"}
 *  checklist   → {"item":{"v":"Normal","c":"comentario"}}
 *  table       → {"fila":{"col":"valor"}}      group → [{"hijo":"valor"}, ...]
 */

const IMG_CAMPOS_TIPOS_SIMPLES = ['text', 'textarea', 'number', 'date', 'select', 'radio', 'checkbox'];
const IMG_CAMPOS_TIPOS_COMPLEJOS = ['multiselect', 'sentence', 'checklist', 'table', 'group', 'image'];
const IMG_CAMPOS_TIPOS_COLUMNA = ['text', 'number', 'select'];
const IMG_CAMPOS_TIPOS_SLOT = ['text', 'number', 'select', 'date'];
const IMG_CAMPOS_ANCHOS = ['sixth', 'quarter', 'third', 'half', 'full'];

function img_campos_tipos_validos(): array {
    return array_merge(IMG_CAMPOS_TIPOS_SIMPLES, IMG_CAMPOS_TIPOS_COMPLEJOS);
}

/** Tipos cuyo valor NO es un string plano (el PDF los pinta con su propio render). */
function img_campos_es_complejo_pdf(string $tipo): bool {
    return in_array(strtolower(trim($tipo)), ['date', 'multiselect', 'sentence', 'checklist', 'table', 'group', 'image'], true);
}

function img_campos_slug_id($v): string {
    $s = strtolower(trim((string)$v));
    $s = preg_replace('/[^a-z0-9_]+/', '_', $s);
    return trim((string)$s, '_');
}

function img_campos_texto_corto($v, int $max = 200): string {
    $s = trim((string)$v);
    return mb_strlen($s, 'UTF-8') > $max ? mb_substr($s, 0, $max, 'UTF-8') : $s;
}

function img_campos_lista_opciones($v, int $maxItems = 100): array {
    $out = [];
    foreach ((array)$v as $o) {
        $t = img_campos_texto_corto($o, 200);
        if ($t !== '' && !in_array($t, $out, true)) {
            $out[] = $t;
        }
        if (count($out) >= $maxItems) break;
    }
    return $out;
}

/** Lista [{id,label}] con ids únicos y no vacíos. */
function img_campos_lista_id_label($v, int $maxItems = 200): array {
    $out = [];
    $usados = [];
    foreach ((array)$v as $it) {
        if (!is_array($it)) continue;
        $label = img_campos_texto_corto($it['label'] ?? '');
        $id = img_campos_slug_id($it['id'] ?? $label);
        if ($label === '' || $id === '' || isset($usados[$id])) continue;
        $usados[$id] = true;
        $out[] = ['id' => $id, 'label' => $label];
        if (count($out) >= $maxItems) break;
    }
    return $out;
}

/** Normaliza un campo hijo (grupo repetible / columna de tabla / slot de frase). */
function img_campos_normalizar_def(array $d, array $tiposPermitidos): ?array {
    $label = img_campos_texto_corto($d['label'] ?? '');
    $id = img_campos_slug_id($d['id'] ?? $label);
    if ($id === '') return null;
    $tipo = strtolower(trim((string)($d['type'] ?? 'text')));
    if (!in_array($tipo, $tiposPermitidos, true)) $tipo = 'text';
    $out = ['id' => $id, 'label' => $label !== '' ? $label : $id, 'type' => $tipo];
    if (in_array($tipo, ['select', 'radio'], true)) {
        $out['options'] = img_campos_lista_opciones($d['options'] ?? []);
    }
    $vb = img_campos_texto_corto($d['valor_base'] ?? '', 2000);
    if ($vb !== '') $out['valor_base'] = $vb;
    $w = strtolower(trim((string)($d['width'] ?? '')));
    if (in_array($w, IMG_CAMPOS_ANCHOS, true)) $out['width'] = $w;
    return $out;
}

function img_campos_normalizar_defs($lista, array $tipos, int $max): array {
    $out = [];
    $usados = [];
    foreach ((array)$lista as $d) {
        if (!is_array($d)) continue;
        $n = img_campos_normalizar_def($d, $tipos);
        if ($n === null || isset($usados[$n['id']])) continue;
        $usados[$n['id']] = true;
        $out[] = $n;
        if (count($out) >= $max) break;
    }
    return $out;
}

/**
 * Normaliza la configuración propia del tipo. Devuelve las claves extra a fusionar en el campo.
 */
function img_campos_config_tipo(array $c, string $tipo): array {
    $extra = [];
    if (in_array($tipo, ['select', 'radio', 'multiselect'], true)) {
        $extra['options'] = img_campos_lista_opciones($c['options'] ?? []);
    }
    if ($tipo === 'sentence') {
        $tpl = img_campos_texto_corto($c['template'] ?? '', 2000);
        $extra['template'] = $tpl;
        $ids = [];
        if (preg_match_all('/\{\{\s*([a-z0-9_]+)\s*\}\}/i', $tpl, $m)) {
            foreach ($m[1] as $sid) {
                $sid = strtolower($sid);
                if (!in_array($sid, $ids, true)) $ids[] = $sid;
            }
        }
        $prev = [];
        foreach ((array)($c['slots'] ?? []) as $s) {
            if (is_array($s) && isset($s['id'])) $prev[strtolower((string)$s['id'])] = $s;
        }
        $slots = [];
        foreach (array_slice($ids, 0, 40) as $sid) {
            $def = img_campos_normalizar_def(array_merge(['id' => $sid, 'label' => $sid], (array)($prev[$sid] ?? []), ['id' => $sid]), IMG_CAMPOS_TIPOS_SLOT);
            if ($def === null) continue;
            $comp = $prev[$sid]['computed'] ?? null;
            if (is_array($comp) && ($comp['tipo'] ?? '') === 'volumen' && is_array($comp['de'] ?? null) && count($comp['de']) === 3) {
                $def['computed'] = ['tipo' => 'volumen', 'de' => array_map('img_campos_slug_id', array_values($comp['de']))];
            }
            $slots[] = $def;
        }
        $extra['slots'] = $slots;
    }
    if ($tipo === 'checklist') {
        $opts = img_campos_lista_opciones($c['options'] ?? [], 8);
        if (empty($opts)) $opts = ['Normal', 'Anormal', 'No visible'];
        $extra['options'] = $opts;
        $extra['items'] = img_campos_lista_id_label($c['items'] ?? []);
        $def = img_campos_texto_corto($c['default'] ?? '');
        $extra['default'] = in_array($def, $opts, true) ? $def : '';
        $extra['comentario'] = (bool)($c['comentario'] ?? false);
    }
    if ($tipo === 'table') {
        $extra['row_header'] = img_campos_texto_corto($c['row_header'] ?? '');
        $extra['columns'] = img_campos_normalizar_defs($c['columns'] ?? [], IMG_CAMPOS_TIPOS_COLUMNA, 12);
        $extra['rows'] = img_campos_lista_id_label($c['rows'] ?? []);
    }
    if ($tipo === 'group') {
        $extra['campos'] = img_campos_normalizar_defs($c['campos'] ?? [], IMG_CAMPOS_TIPOS_SIMPLES, 20);
        $min = max(0, min(50, (int)($c['min'] ?? 0)));
        $max = max($min, min(50, (int)($c['max'] ?? 12)));
        $extra['min'] = $min;
        $extra['max'] = $max > 0 ? $max : 12;
        $extra['titulos'] = img_campos_lista_opciones($c['titulos'] ?? [], 50);
        $extra['item_label'] = img_campos_texto_corto($c['item_label'] ?? '');
    }
    if ($tipo === 'image') {
        $extra['asset_id'] = max(0, (int)($c['asset_id'] ?? 0));
        $extra['ancho_mm'] = max(30, min(190, (int)($c['ancho_mm'] ?? 90)));
        $al = (string)($c['alineacion'] ?? 'center');
        $extra['alineacion'] = in_array($al, ['left', 'center', 'right'], true) ? $al : 'center';
        $extra['leyenda'] = img_campos_texto_corto($c['leyenda'] ?? '');
        $extra['marcas_editables'] = (bool)($c['marcas_editables'] ?? false);
        $extra['imprimir_sin_marcas'] = array_key_exists('imprimir_sin_marcas', $c) ? (bool)$c['imprimir_sin_marcas'] : true;
    }
    $comp = $c['computed'] ?? null;
    if (is_array($comp) && ($comp['tipo'] ?? '') === 'edad_gestacional' && in_array($tipo, ['text', 'number'], true)) {
        $ref = function ($v): string {
            $v = trim((string)$v);
            return ($v === 'hoy' || preg_match('/^[a-z0-9_]+\.[a-z0-9_]+$/', $v)) ? $v : '';
        };
        $fur = $ref($comp['fur'] ?? '');
        if ($fur !== '' && $fur !== 'hoy') {
            $extra['computed'] = ['tipo' => 'edad_gestacional', 'fur' => $fur, 'al' => $ref($comp['al'] ?? 'hoy') ?: 'hoy'];
        }
    }
    return $extra;
}

/** Hay que validar que dentro de un campo complejo los ids internos no se repitan (ya normalizados únicos). */
function img_campos_tiene_contenido_estructural(array $campo): bool {
    $tipo = (string)($campo['type'] ?? '');
    return match ($tipo) {
        'sentence' => trim((string)($campo['template'] ?? '')) !== '',
        'checklist' => !empty($campo['items']),
        'table' => !empty($campo['columns']) && !empty($campo['rows']),
        'group' => !empty($campo['campos']),
        'image' => (int)($campo['asset_id'] ?? 0) > 0,
        default => true,
    };
}

// ─── Render (PDF y texto) ────────────────────────────────────────────────────

function img_campos_vacio($v): bool {
    return $v === null || (is_string($v) && trim($v) === '') || $v === [];
}

function img_campos_json($raw, $fallback) {
    if (is_array($raw)) return $raw;
    $s = trim((string)$raw);
    if ($s === '') return $fallback;
    $d = json_decode($s, true);
    return $d === null ? $fallback : $d;
}

function img_campos_fecha($iso): string {
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string)$iso, $m)) {
        return $m[3] . '/' . $m[2] . '/' . $m[1];
    }
    return (string)$iso;
}

function img_campos_esc($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function img_campos_frase(array $campo, $raw, bool $html): string {
    $vals = img_campos_json($raw, []);
    if (!is_array($vals)) return '';
    $conDatos = false;
    $tipos = [];
    foreach ((array)($campo['slots'] ?? []) as $s) {
        $tipos[(string)$s['id']] = (string)($s['type'] ?? 'text');
        if (!img_campos_vacio($vals[$s['id']] ?? null)) $conDatos = true;
    }
    if (!$conDatos) return '';
    $tpl = (string)($campo['template'] ?? '');
    $partes = preg_split('/(\{\{\s*[a-z0-9_]+\s*\}\})/i', $tpl, -1, PREG_SPLIT_DELIM_CAPTURE);
    $out = '';
    foreach ($partes as $parte) {
        if (preg_match('/^\{\{\s*([a-z0-9_]+)\s*\}\}$/i', $parte, $m)) {
            $id = strtolower($m[1]);
            $v = $vals[$id] ?? '';
            if (img_campos_vacio($v)) {
                $out .= '___';
            } else {
                $v = trim((string)$v);
                if (($tipos[$id] ?? '') === 'date') $v = img_campos_fecha($v);
                $out .= $html ? img_campos_esc($v) : $v;
            }
        } else {
            $out .= $html ? img_campos_esc($parte) : $parte;
        }
    }
    return $out;
}

/**
 * Texto plano legible de un campo ('' si no hay contenido). Espejo de textoLegibleCampo (JS).
 */
function img_campos_texto_legible(array $campo, $raw): string {
    $tipo = strtolower(trim((string)($campo['type'] ?? 'textarea')));
    if (img_campos_vacio($raw)) return '';
    if ($tipo === 'date') return img_campos_fecha($raw);
    if ($tipo === 'multiselect') {
        $a = img_campos_json($raw, []);
        return is_array($a) ? implode(', ', array_map('strval', $a)) : '';
    }
    if ($tipo === 'sentence') return img_campos_frase($campo, $raw, false);
    if ($tipo === 'checklist') {
        $vals = img_campos_json($raw, []);
        $out = [];
        foreach ((array)($campo['items'] ?? []) as $i) {
            $e = (array)($vals[$i['id']] ?? []);
            $partes = array_filter([(string)($e['v'] ?? ''), (string)($e['c'] ?? '')], fn($x) => trim($x) !== '');
            if ($partes) $out[] = $i['label'] . ': ' . implode(' – ', $partes);
        }
        return implode("\n", $out);
    }
    if ($tipo === 'table') {
        $vals = img_campos_json($raw, []);
        $out = [];
        foreach ((array)($campo['rows'] ?? []) as $r) {
            $fila = (array)($vals[$r['id']] ?? []);
            $celdas = [];
            foreach ((array)($campo['columns'] ?? []) as $c) {
                $v = trim((string)($fila[$c['id']] ?? ''));
                if ($v !== '') $celdas[] = $c['label'] . ': ' . $v;
            }
            if ($celdas) $out[] = $r['label'] . ' → ' . implode('; ', $celdas);
        }
        return implode("\n", $out);
    }
    if ($tipo === 'group') {
        $arr = img_campos_json($raw, []);
        $out = [];
        foreach ((array)$arr as $idx => $inst) {
            $titulo = ($campo['titulos'][$idx] ?? '') ?: (($campo['item_label'] ?? '') ?: ($campo['label'] ?? 'Elemento')) . ' ' . ($idx + 1);
            $partes = [];
            foreach ((array)($campo['campos'] ?? []) as $h) {
                $t = img_campos_texto_legible($h, ((array)$inst)[$h['id']] ?? '');
                if ($t !== '') $partes[] = $h['label'] . ': ' . $t;
            }
            if ($partes) $out[] = $titulo . ': ' . implode('; ', $partes);
        }
        return implode("\n", $out);
    }
    if ($tipo === 'image') {
        require_once __DIR__ . '/ImagenologiaAssetsModule.php';
        return img_assets_texto($campo, $raw);
    }
    if ($tipo === 'checkbox') {
        return in_array(strtolower(trim((string)$raw)), ['1', 'true', 'si', 's', 'x', 'checked', 'marcado'], true) ? 'Sí' : '';
    }
    return trim((string)$raw);
}

const IMG_CAMPOS_TH = 'background:#eef2f7;border:1px solid #cbd5e1;padding:3px 5px;font-size:9px;text-align:left;';
const IMG_CAMPOS_TD = 'border:1px solid #cbd5e1;padding:3px 5px;font-size:9px;vertical-align:top;';

/**
 * HTML del contenido de un campo complejo (sin la etiqueta). '' si no hay nada que imprimir.
 * Las filas no se parten entre páginas y el encabezado se repite (thead).
 */
function img_campos_html(array $campo, $raw, ?mysqli $db = null): string {
    $tipo = strtolower(trim((string)($campo['type'] ?? '')));
    if ($tipo === 'image') {
        // La imagen de la plantilla se imprime aunque el médico no haya puesto marcas.
        require_once __DIR__ . '/ImagenologiaAssetsModule.php';
        return img_assets_html($campo, $raw, $db);
    }
    if (img_campos_vacio($raw)) return '';

    if ($tipo === 'date') {
        return '<div class="content">' . img_campos_esc(img_campos_fecha($raw)) . '</div>';
    }
    if ($tipo === 'multiselect') {
        $t = img_campos_texto_legible($campo, $raw);
        return $t === '' ? '' : '<div class="content">' . img_campos_esc($t) . '</div>';
    }
    if ($tipo === 'sentence') {
        $t = img_campos_frase($campo, $raw, true);
        return $t === '' ? '' : '<div class="content">' . nl2br($t) . '</div>';
    }
    if ($tipo === 'checklist') {
        $vals = img_campos_json($raw, []);
        if (!is_array($vals)) return '';
        $opts = (array)($campo['options'] ?? []);
        $conComentario = !empty($campo['comentario']);
        $filas = '';
        foreach ((array)($campo['items'] ?? []) as $i) {
            $e = (array)($vals[$i['id']] ?? []);
            $v = trim((string)($e['v'] ?? ''));
            $c = trim((string)($e['c'] ?? ''));
            if ($v === '' && $c === '') continue;
            $filas .= '<tr style="page-break-inside:avoid;"><td style="' . IMG_CAMPOS_TD . '">' . img_campos_esc($i['label']) . '</td>';
            foreach ($opts as $o) {
                $filas .= '<td style="' . IMG_CAMPOS_TD . 'text-align:center;width:11%;">' . ($v === $o ? '<b>X</b>' : '') . '</td>';
            }
            if ($conComentario) $filas .= '<td style="' . IMG_CAMPOS_TD . '">' . img_campos_esc($c) . '</td>';
            $filas .= '</tr>';
        }
        if ($filas === '') return '';
        $th = '<tr><th style="' . IMG_CAMPOS_TH . '">&nbsp;</th>';
        foreach ($opts as $o) $th .= '<th style="' . IMG_CAMPOS_TH . 'text-align:center;">' . img_campos_esc($o) . '</th>';
        if ($conComentario) $th .= '<th style="' . IMG_CAMPOS_TH . '">Comentario</th>';
        $th .= '</tr>';
        return '<table style="width:100%;border-collapse:collapse;margin:2px 0 6px 0;"><thead>' . $th . '</thead><tbody>' . $filas . '</tbody></table>';
    }
    if ($tipo === 'table') {
        $vals = img_campos_json($raw, []);
        if (!is_array($vals)) return '';
        $cols = (array)($campo['columns'] ?? []);
        $filas = '';
        foreach ((array)($campo['rows'] ?? []) as $r) {
            $fila = (array)($vals[$r['id']] ?? []);
            $alguno = false;
            $celdas = '';
            foreach ($cols as $c) {
                $v = trim((string)($fila[$c['id']] ?? ''));
                if ($v !== '') $alguno = true;
                $celdas .= '<td style="' . IMG_CAMPOS_TD . '">' . img_campos_esc($v) . '</td>';
            }
            if (!$alguno) continue;
            $filas .= '<tr style="page-break-inside:avoid;"><td style="' . IMG_CAMPOS_TD . '">' . img_campos_esc($r['label']) . '</td>' . $celdas . '</tr>';
        }
        if ($filas === '') return '';
        $th = '<tr><th style="' . IMG_CAMPOS_TH . '">' . img_campos_esc($campo['row_header'] ?? '') . '</th>';
        foreach ($cols as $c) $th .= '<th style="' . IMG_CAMPOS_TH . '">' . img_campos_esc($c['label']) . '</th>';
        $th .= '</tr>';
        return '<table style="width:100%;border-collapse:collapse;margin:2px 0 6px 0;"><thead>' . $th . '</thead><tbody>' . $filas . '</tbody></table>';
    }
    if ($tipo === 'group') {
        $arr = img_campos_json($raw, []);
        if (!is_array($arr)) return '';
        $html = '';
        foreach ($arr as $idx => $inst) {
            $inst = (array)$inst;
            $filas = '';
            foreach ((array)($campo['campos'] ?? []) as $h) {
                $t = img_campos_texto_legible($h, $inst[$h['id']] ?? '');
                if ($t === '') continue;
                $filas .= '<tr style="page-break-inside:avoid;"><td style="' . IMG_CAMPOS_TD . 'width:35%;background:#f8fafc;">' . img_campos_esc($h['label']) . '</td><td style="' . IMG_CAMPOS_TD . '">' . nl2br(img_campos_esc($t)) . '</td></tr>';
            }
            if ($filas === '') continue;
            $titulo = ($campo['titulos'][$idx] ?? '') ?: (($campo['item_label'] ?? '') ?: ($campo['label'] ?? 'Elemento')) . ' ' . ($idx + 1);
            $html .= '<div style="font-weight:bold;font-size:9.5px;margin:4px 0 2px 0;">' . img_campos_esc($titulo) . '</div>'
                . '<table style="width:100%;border-collapse:collapse;margin-bottom:4px;">' . $filas . '</table>';
        }
        return $html;
    }
    return '';
}

/**
 * Divide los campos de una sección en tramos consecutivos para el PDF: los tipos simples siguen
 * el camino de siempre (un solo tramo con todo el contenido, para no alterar plantillas viejas) y
 * cada campo complejo se pinta con su propio render, respetando el orden definido en la plantilla.
 *
 * @return array<int,array{complejo:bool,campos:array,todo:bool}>
 */
function img_pdf_runs_campos(array $section): array {
    $campos = array_values((array)($section['campos'] ?? []));
    $hayComplejos = false;
    foreach ($campos as $c) {
        if (img_campos_es_complejo_pdf((string)($c['type'] ?? ''))) { $hayComplejos = true; break; }
    }
    if (!$hayComplejos) {
        return [['complejo' => false, 'campos' => $campos, 'todo' => true]];
    }
    $runs = [];
    $actual = [];
    foreach ($campos as $c) {
        if (img_campos_es_complejo_pdf((string)($c['type'] ?? ''))) {
            if ($actual) { $runs[] = ['complejo' => false, 'campos' => $actual, 'todo' => false]; $actual = []; }
            $runs[] = ['complejo' => true, 'campos' => [$c], 'todo' => false];
        } else {
            $actual[] = $c;
        }
    }
    if ($actual) $runs[] = ['complejo' => false, 'campos' => $actual, 'todo' => false];
    return $runs;
}

// ─── Normalización de la estructura completa (usada por el endpoint y por el cargador de plantillas) ───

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

/**
 * Revisa que los valores prellenados de una estructura ya normalizada sean coherentes con sus opciones
 * (un select con valor base que no es una de sus opciones, un checklist con "por defecto" inexistente, etc.).
 * Devuelve la lista de problemas (vacía si todo está bien).
 */
function img_campos_validar_defaults(array $secciones): array {
    $problemas = [];
    foreach ($secciones as $s) {
        foreach ($s['campos'] as $c) {
            $donde = $s['id'] . '.' . $c['id'];
            $tipo = $c['type'];
            if (in_array($tipo, ['select', 'radio'], true) && ($c['valor_base'] ?? '') !== '' && !in_array($c['valor_base'], $c['options'] ?? [], true)) {
                $problemas[] = "$donde: el valor base «{$c['valor_base']}» no es una de sus opciones";
            }
            if ($tipo === 'multiselect' && ($c['valor_base'] ?? '') !== '') {
                foreach (explode('|', $c['valor_base']) as $v) {
                    if (!in_array(trim($v), $c['options'] ?? [], true)) $problemas[] = "$donde: «" . trim($v) . '» no es una de sus opciones';
                }
            }
            if ($tipo === 'sentence') {
                $ids = array_column($c['slots'] ?? [], 'id');
                foreach ($c['slots'] ?? [] as $sl) {
                    if (($sl['type'] ?? '') === 'select' && ($sl['valor_base'] ?? '') !== '' && !in_array($sl['valor_base'], $sl['options'] ?? [], true)) {
                        $problemas[] = "$donde.{$sl['id']}: el valor base no es una de sus opciones";
                    }
                    foreach ($sl['computed']['de'] ?? [] as $ref) {
                        if (!in_array($ref, $ids, true)) $problemas[] = "$donde.{$sl['id']}: el cálculo usa «{$ref}», que no es un hueco de la frase";
                    }
                }
            }
            if ($tipo === 'table') {
                foreach ($c['columns'] ?? [] as $col) {
                    if (($col['type'] ?? '') === 'select' && ($col['valor_base'] ?? '') !== '' && !in_array($col['valor_base'], $col['options'] ?? [], true)) {
                        $problemas[] = "$donde.{$col['id']}: el valor base no es una de sus opciones";
                    }
                }
            }
            if ($tipo === 'group') {
                foreach ($c['campos'] ?? [] as $h) {
                    if (in_array($h['type'], ['select', 'radio'], true) && ($h['valor_base'] ?? '') !== '' && !in_array($h['valor_base'], $h['options'] ?? [], true)) {
                        $problemas[] = "$donde.{$h['id']}: el valor base no es una de sus opciones";
                    }
                }
            }
            if (!empty($c['computed']['fur'])) {
                [$sid, $cid] = explode('.', $c['computed']['fur']) + [1 => ''];
                $ok = false;
                foreach ($secciones as $s2) {
                    if ($s2['id'] !== $sid) continue;
                    foreach ($s2['campos'] as $c2) { if ($c2['id'] === $cid && $c2['type'] === 'date') $ok = true; }
                }
                if (!$ok) $problemas[] = "$donde: la FUR «{$c['computed']['fur']}» no es un campo de tipo Fecha";
            }
        }
    }
    return $problemas;
}
