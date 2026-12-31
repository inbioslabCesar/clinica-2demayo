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
const IMG_CAMPOS_TIPOS_COMPLEJOS = ['multiselect', 'sentence', 'checklist', 'table', 'group', 'image', 'ficha', 'nota'];
const IMG_CAMPOS_TIPOS_COLUMNA = ['text', 'number', 'select'];
const IMG_CAMPOS_TIPOS_SLOT = ['text', 'number', 'select', 'date', 'textarea'];
const IMG_CAMPOS_ANCHOS = ['sixth', 'quarter', 'third', 'half', 'full'];

function img_campos_tipos_validos(): array {
    return array_merge(IMG_CAMPOS_TIPOS_SIMPLES, IMG_CAMPOS_TIPOS_COMPLEJOS);
}

/** Tipos cuyo valor NO es un string plano (el PDF los pinta con su propio render). */
function img_campos_es_complejo_pdf(string $tipo): bool {
    return in_array(strtolower(trim($tipo)), ['date', 'multiselect', 'sentence', 'checklist', 'table', 'group', 'image', 'ficha', 'nota'], true);
}

function img_campos_slug_id($v): string {
    // Igual que slugify() del constructor: sin tildes (Interpretación → interpretacion).
    $s = strtr(mb_strtolower(trim((string)$v), 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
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

/** Huecos {{id}} de una frase, en orden de aparición, con la configuración previa de cada uno. */
function img_campos_slots_de_template(string $tpl, array $prevSlots): array {
    $ids = [];
    if (preg_match_all('/\{\{\s*([a-z0-9_]+)\s*\}\}/i', $tpl, $m)) {
        foreach ($m[1] as $sid) {
            $sid = strtolower($sid);
            if (!in_array($sid, $ids, true)) $ids[] = $sid;
        }
    }
    $prev = [];
    foreach ($prevSlots as $sl) {
        if (is_array($sl) && isset($sl['id'])) $prev[strtolower((string)$sl['id'])] = $sl;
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
    return $slots;
}

/**
 * Configuración propia del tipo.
 * Devuelve las claves extra a fusionar en el campo.
 */
function img_campos_config_tipo(array $c, string $tipo): array {
    $extra = [];
    // Fecha que admite «No recuerda» (p. ej. la FUR): el medico marca la casilla en lugar de dejar la fecha vacia.
    if ($tipo === 'date' && !empty($c['permite_no_recuerda'])) $extra['permite_no_recuerda'] = true;
    if (in_array($tipo, ['select', 'radio', 'multiselect'], true)) {
        $extra['options'] = img_campos_lista_opciones($c['options'] ?? []);
    }
    if ($tipo === 'sentence') {
        $tpl = img_campos_texto_corto($c['template'] ?? '', 2000);
        $extra['template'] = $tpl;
        $extra['slots'] = img_campos_slots_de_template($tpl, (array)($c['slots'] ?? []));
        if (!empty($c['siempre'])) $extra['siempre'] = true; // se imprime aunque no se haya llenado (huecos «___»)
    }
    if ($tipo === 'ficha') {
        $extra['col_estructura'] = array_key_exists('col_estructura', $c) ? img_campos_texto_corto($c['col_estructura'], 60) : 'ESTRUCTURA';
        $extra['col_descripcion'] = img_campos_texto_corto($c['col_descripcion'] ?? 'DESCRIPCIÓN', 60) ?: 'DESCRIPCIÓN';
        // Columnas adicionales de texto libre (p. ej. «Anormal» y «No visible» junto a «Normal»).
        $extra['cols_extra'] = array_slice(img_campos_lista_opciones($c['cols_extra'] ?? [], 3), 0, 3);
        // «pares» = 2: la tabla muestra dos parejas «Caracteristica | Resultado» por renglon (ordenada y compacta).
        if ((int)($c['pares'] ?? 1) === 2 && empty($extra['cols_extra'])) $extra['pares'] = 2;
        $filas = [];
        $usados = [];
        foreach ((array)($c['filas'] ?? []) as $f) {
            if (!is_array($f)) continue;
            $label = img_campos_texto_corto($f['label'] ?? '');
            $id = img_campos_slug_id($f['id'] ?? $label);
            if ($label === '' || $id === '') continue;
            // Las filas de una ficha repiten rótulos (Piel, Ecogenicidad…): se numeran en vez de descartarse.
            $base = $id;
            for ($n = 2; isset($usados[$id]); $n++) $id = $base . '_' . $n;
            $usados[$id] = true;
            $tpl = img_campos_texto_corto($f['template'] ?? '', 2000);
            $filas[] = [
                'id' => $id,
                'label' => $label,
                'nivel' => ((int)($f['nivel'] ?? 0)) >= 1 ? 1 : 0,
                'template' => $tpl,
                'slots' => img_campos_slots_de_template($tpl, (array)($f['slots'] ?? [])),
            ];
            if (count($filas) >= 120) break;
        }
        $extra['filas'] = $filas;
    }
    if ($tipo === 'checklist') {
        $opts = img_campos_lista_opciones($c['options'] ?? [], 8);
        if (empty($opts)) $opts = ['Normal', 'Anormal', 'No visible'];
        $extra['options'] = $opts;
        $items = [];
        $usadosIt = [];
        foreach ((array)($c['items'] ?? []) as $it) {
            if (!is_array($it)) continue;
            $label = img_campos_texto_corto($it['label'] ?? '');
            $id = img_campos_slug_id($it['id'] ?? $label);
            if ($label === '' || $id === '' || isset($usadosIt[$id])) continue;
            $usadosIt[$id] = true;
            $fila = ['id' => $id, 'label' => $label];
            if (!empty($it['grupo'])) {
                $fila['grupo'] = true; // fila de encabezado (Cabeza, Cara…), sin opciones
            } else {
                // Fila con sus propias opciones (p. ej. «Sexo fetal»): se elige de una lista y el PDF imprime el valor en la fila.
                $opsFila = img_campos_lista_opciones($it['opciones'] ?? [], 8);
                if ($opsFila) {
                    $fila['opciones'] = $opsFila;
                    if (isset($it['default']) && in_array((string)$it['default'], $opsFila, true)) $fila['default'] = (string)$it['default'];
                } elseif (isset($it['default']) && in_array((string)$it['default'], $opts, true)) {
                    $fila['default'] = (string)$it['default'];
                }
            }
            $items[] = $fila;
            if (count($items) >= 200) break;
        }
        $extra['items'] = $items;
        $def = img_campos_texto_corto($c['default'] ?? '');
        $extra['default'] = in_array($def, $opts, true) ? $def : '';
        $extra['comentario'] = (bool)($c['comentario'] ?? false);
    }
    if ($tipo === 'table') {
        $extra['row_header'] = img_campos_texto_corto($c['row_header'] ?? '');
        $extra['sin_rotulo'] = (bool)($c['sin_rotulo'] ?? false);
        $extra['columns'] = img_campos_normalizar_defs($c['columns'] ?? [], IMG_CAMPOS_TIPOS_COLUMNA, 12);
        $extra['rows'] = img_campos_lista_id_label($c['rows'] ?? []);
        // Valores prellenados por fila (p. ej. «Adecuado» solo en algunas filas de la fetometría).
        $porId = [];
        foreach ((array)($c['rows'] ?? []) as $r) {
            if (is_array($r) && isset($r['id']) && is_array($r['defaults'] ?? null)) $porId[img_campos_slug_id($r['id'])] = $r['defaults'];
        }
        $colIds = array_column($extra['columns'], 'id');
        foreach ($extra['rows'] as &$fila) {
            $def = [];
            foreach ((array)($porId[$fila['id']] ?? []) as $cid => $v) {
                $cid = img_campos_slug_id($cid);
                $v = img_campos_texto_corto($v, 500);
                if ($v !== '' && in_array($cid, $colIds, true)) $def[$cid] = $v;
            }
            if ($def) $fila['defaults'] = $def;
        }
        unset($fila);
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
    if ($tipo === 'nota') {
        $extra['texto'] = trim(mb_substr((string)($c['texto'] ?? ''), 0, 8000, 'UTF-8'));
        $extra['tamano'] = ($c['tamano'] ?? 'normal') === 'pequeno' ? 'pequeno' : 'normal';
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
    // Fecha probable de parto: se calcula sola (FUR + 280 dias) en un campo de tipo Fecha.
    if (is_array($comp) && ($comp['tipo'] ?? '') === 'fecha_probable_parto' && $tipo === 'date') {
        $furFpp = trim((string)($comp['fur'] ?? ''));
        if (preg_match('/^[a-z0-9_]+\.[a-z0-9_]+$/', $furFpp)) {
            $extra['computed'] = ['tipo' => 'fecha_probable_parto', 'fur' => $furFpp];
        }
    }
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
        'ficha' => !empty($campo['filas']),
        'nota' => trim((string)($campo['texto'] ?? '')) !== '',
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
    if (!is_array($vals)) $vals = [];
    return img_campos_frase_de((string)($campo['template'] ?? ''), (array)($campo['slots'] ?? []), $vals, $html, !empty($campo['siempre']));
}

/**
 * Arma una frase con los valores de sus huecos. '' si ningún hueco tiene dato.
 * Un número o texto vacío se imprime «___»; una lista o fecha vacía no imprime nada.
 */
function img_campos_frase_de(string $tpl, array $slots, array $vals, bool $html, bool $siempre = false): string {
    $conDatos = $siempre;
    $tipos = [];
    foreach ($slots as $s) {
        $tipos[(string)$s['id']] = (string)($s['type'] ?? 'text');
        if (!img_campos_vacio($vals[$s['id']] ?? null)) $conDatos = true;
    }
    if (!$conDatos) return '';
    $partes = preg_split('/(\{\{\s*[a-z0-9_]+\s*\}\})/i', $tpl, -1, PREG_SPLIT_DELIM_CAPTURE);
    $out = '';
    foreach ($partes as $parte) {
        if (preg_match('/^\{\{\s*([a-z0-9_]+)\s*\}\}$/i', $parte, $m)) {
            $id = strtolower($m[1]);
            $v = $vals[$id] ?? '';
            if (img_campos_vacio($v)) {
                $out .= in_array($tipos[$id] ?? 'text', ['select', 'date'], true) ? '' : '___';
            } else {
                $v = trim((string)$v);
                if (($tipos[$id] ?? '') === 'date') $v = img_campos_fecha($v);
                $out .= $html ? img_campos_esc($v) : $v;
            }
        } else {
            $out .= $html ? img_campos_esc($parte) : $parte;
        }
    }
    // Tres o más espacios seguidos separan datos de una misma línea (como en el formato original).
    $out = $html ? preg_replace('/ {3,}/', ' &emsp; ', $out) : preg_replace('/ {3,}/', '   ', $out);
    return trim(preg_replace('/ {2}/', ' ', (string)$out));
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
            if (!empty($i['grupo'])) continue;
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
    if ($tipo === 'nota') return '';
    if ($tipo === 'ficha') {
        $vals = img_campos_json($raw, []);
        $out = [];
        foreach ((array)($campo['filas'] ?? []) as $f) {
            $t = img_campos_frase_de((string)$f['template'], (array)$f['slots'], (array)($vals[$f['id']] ?? []), false);
            if ($t !== '') $out[] = trim($f['label']) . ' ' . $t;
        }
        return implode("\n", $out);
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
    if ($tipo === 'sentence' && !empty($campo['siempre'])) {
        $t = img_campos_frase($campo, $raw, true);
        return $t === '' ? '' : '<div class="content">' . nl2br($t) . '</div>';
    }
    if ($tipo === 'nota') {
        // Texto fijo de la plantilla (nota legal, aviso): no depende de lo que escriba el médico.
        $tam = ($campo['tamano'] ?? 'normal') === 'pequeno' ? '7px;color:#444;' : '9px;';
        return '<div style="font-size:' . $tam . 'margin:3px 0;">' . nl2br(img_campos_esc($campo['texto'] ?? '')) . '</div>';
    }
    if ($tipo === 'image') {
        // La imagen de la plantilla se imprime aunque el médico no haya puesto marcas.
        require_once __DIR__ . '/ImagenologiaAssetsModule.php';
        return img_assets_html($campo, $raw, $db);
    }
    if (img_campos_vacio($raw) && $tipo !== 'ficha') return ''; // la ficha se imprime siempre, aunque esté sin llenar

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
    if ($tipo === 'ficha') {
        // Como en el formato del doctor, la tabla imprime TODAS sus filas; lo que no se llenó queda con «___».
        $vals = img_campos_json($raw, []);
        if (!is_array($vals)) $vals = [];
        $extras = array_values((array)($campo['cols_extra'] ?? []));
        if ((int)($campo['pares'] ?? 1) === 2 && !$extras) {
            $items = [];
            foreach ((array)($campo['filas'] ?? []) as $f) {
                $fila = (array)($vals[$f['id']] ?? []);
                $txt = trim((string)$f['template']) === '' ? '' : nl2br(img_campos_frase_de((string)$f['template'], (array)$f['slots'], $fila, true, true));
                $items[] = [img_campos_esc($f['label']), $txt];
            }
            if (!$items) return '';
            $thp = 'background:#002060;color:#ffffff;border:1px solid #002060;padding:3px 5px;font-size:9px;text-align:center;';
            $c1 = img_campos_esc($campo['col_estructura'] ?? 'CARACTERÍSTICA');
            $c2 = img_campos_esc($campo['col_descripcion'] ?? 'RESULTADO');
            $cab = '<tr style="page-break-after:avoid;"><th style="' . $thp . 'width:30%;">' . $c1 . '</th><th style="' . $thp . 'width:20%;">' . $c2 . '</th><th style="' . $thp . 'width:30%;">' . $c1 . '</th><th style="' . $thp . 'width:20%;">' . $c2 . '</th></tr>';
            $filasPares = '';
            for ($i = 0; $i < count($items); $i += 2) {
                $a = $items[$i];
                $b = $items[$i + 1] ?? ['', ''];
                $tdl = IMG_CAMPOS_TD . 'background:#eef3f9;color:#1f2937;';
                $filasPares .= '<tr style="page-break-inside:avoid;"><td style="' . $tdl . '">' . $a[0] . '</td><td style="' . IMG_CAMPOS_TD . '">' . $a[1] . '</td>'
                    . '<td style="' . ($b[0] !== '' ? $tdl : IMG_CAMPOS_TD) . '">' . $b[0] . '</td><td style="' . IMG_CAMPOS_TD . '">' . $b[1] . '</td></tr>';
            }
            return '<table style="width:100%;border-collapse:collapse;margin:2px 0 6px 0;"><thead>' . $cab . '</thead><tbody>' . $filasPares . '</tbody></table>';
        }
        $rows = '';
        foreach ((array)($campo['filas'] ?? []) as $f) {
            $fila = (array)($vals[$f['id']] ?? []);
            $txt = trim((string)$f['template']) === ''
                ? ''
                : nl2br(img_campos_frase_de((string)$f['template'], (array)$f['slots'], $fila, true, true));
            $sangria = $f['nivel'] >= 1 ? 'padding-left:16px;' : 'color:#1d3d7a;';
            $rows .= '<tr style="page-break-inside:avoid;"><td style="' . IMG_CAMPOS_TD . 'background:#f3f6fb;width:34%;' . $sangria . '">' . img_campos_esc($f['label']) . '</td>'
                . '<td style="' . IMG_CAMPOS_TD . '">' . $txt . '</td>';
            foreach ($extras as $i => $_) {
                $rows .= '<td style="' . IMG_CAMPOS_TD . 'width:14%;">' . nl2br(img_campos_esc(trim((string)($fila['_c' . ($i + 1)] ?? '')))) . '</td>';
            }
            $rows .= '</tr>';
        }
        if ($rows === '') return '';
        $th = 'background:#0b2a63;color:#ffffff;border:1px solid #0b2a63;padding:3px 5px;font-size:9px;text-align:center;';
        $cab = '<th style="' . $th . '">' . img_campos_esc($campo['col_estructura'] ?? 'ESTRUCTURA') . '</th><th style="' . $th . '">'
            . img_campos_esc($campo['col_descripcion'] ?? 'DESCRIPCIÓN') . '</th>';
        foreach ($extras as $e) $cab .= '<th style="' . $th . '">' . img_campos_esc($e) . '</th>';
        return '<table style="width:100%;border-collapse:collapse;margin:2px 0 6px 0;"><thead><tr style="page-break-after:avoid;">' . $cab . '</tr></thead><tbody>' . $rows . '</tbody></table>';
    }
    if ($tipo === 'checklist') {
        $vals = img_campos_json($raw, []);
        if (!is_array($vals)) return '';
        $opts = (array)($campo['options'] ?? []);
        $conComentario = false;
        if (!empty($campo['comentario'])) {
            foreach ($vals as $e0) { if (is_array($e0) && trim((string)($e0['c'] ?? '')) !== '') { $conComentario = true; break; } }
        }
        $items = array_values((array)($campo['items'] ?? []));
        $anchoCols = 1 + count($opts) + ($conComentario ? 1 : 0);
        $filas = '';
        $hayItem = false;
        foreach ($items as $i => $it) {
            if (!empty($it['grupo'])) {
                // Encabezado de grupo: solo si algún ítem de su grupo tiene dato.
                $sigue = false;
                for ($j = $i + 1; $j < count($items); $j++) {
                    if (!empty($items[$j]['grupo'])) break;
                    $e2 = (array)($vals[$items[$j]['id']] ?? []);
                    if (trim((string)($e2['v'] ?? '')) !== '' || trim((string)($e2['c'] ?? '')) !== '') { $sigue = true; break; }
                }
                if ($sigue) {
                    // page-break-after:avoid: el encabezado de grupo no queda solo al pie de una hoja (viaja con su primera fila).
                    $filas .= '<tr style="page-break-inside:avoid;page-break-after:avoid;"><td colspan="' . $anchoCols . '" style="' . IMG_CAMPOS_TD . 'background:#f3f6fb;color:#1d3d7a;">' . img_campos_esc($it['label']) . '</td></tr>';
                }
                continue;
            }
            $e = (array)($vals[$it['id']] ?? []);
            $v = trim((string)($e['v'] ?? ''));
            $c = trim((string)($e['c'] ?? ''));
            if ($v === '' && $c === '') continue;
            $hayItem = true;
            $filas .= '<tr style="page-break-inside:avoid;"><td style="' . IMG_CAMPOS_TD . 'padding-left:14px;">' . img_campos_esc($it['label']) . '</td>';
            if (!empty($it['opciones']) && $opts) {
                // Fila con valor propio: el valor ocupa las columnas de opciones (como «SORPRESA» en el formato del doctor).
                $filas .= '<td colspan="' . count($opts) . '" style="' . IMG_CAMPOS_TD . 'text-align:center;font-weight:bold;">' . img_campos_esc($v) . '</td>';
            } else {
                foreach ($opts as $o) {
                    $filas .= '<td style="' . IMG_CAMPOS_TD . 'text-align:center;width:11%;">' . ($v === $o ? '<b>X</b>' : '') . '</td>';
                }
            }
            if ($conComentario) $filas .= '<td style="' . IMG_CAMPOS_TD . '">' . img_campos_esc($c) . '</td>';
            $filas .= '</tr>';
        }
        if (!$hayItem) return '';
        $thc = 'background:#0b2a63;color:#ffffff;border:1px solid #0b2a63;padding:3px 5px;font-size:9px;text-align:center;';
        $th = '<tr style="page-break-after:avoid;"><th style="' . $thc . '">&nbsp;</th>';
        foreach ($opts as $o) $th .= '<th style="' . $thc . '">' . img_campos_esc($o) . '</th>';
        if ($conComentario) $th .= '<th style="' . $thc . '">Comentario</th>';
        $th .= '</tr>';
        return '<table style="width:100%;border-collapse:collapse;margin:2px 0 6px 0;"><thead>' . $th . '</thead><tbody>' . $filas . '</tbody></table>';
    }
    if ($tipo === 'table') {
        $vals = img_campos_json($raw, []);
        if (!is_array($vals)) return '';
        $cols = (array)($campo['columns'] ?? []);
        $sinRotulo = !empty($campo['sin_rotulo']);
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
            $filas .= '<tr style="page-break-inside:avoid;">' . ($sinRotulo ? '' : '<td style="' . IMG_CAMPOS_TD . '">' . img_campos_esc($r['label']) . '</td>') . $celdas . '</tr>';
        }
        if ($filas === '') return '';
        $thc = 'background:#0b2a63;color:#ffffff;border:1px solid #0b2a63;padding:3px 5px;font-size:9px;text-align:center;';
        $th = '<tr style="page-break-after:avoid;">' . ($sinRotulo ? '' : '<th style="' . $thc . '">' . img_campos_esc($campo['row_header'] ?? '') . '</th>');
        foreach ($cols as $c) $th .= '<th style="' . $thc . '">' . img_campos_esc($c['label']) . '</th>';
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

/**
 * Los informes guardan una COPIA de la plantilla con la que se redactaron. Los ajustes de diseño del PDF (columnas, texto + imagen)
 * se toman de la plantilla vigente para que también los informes ya creados (borradores) salgan con el diseño nuevo; solo se
 * copian esos dos ajustes de las secciones con el mismo id, nunca contenido ni campos.
 */
/**
 * Texto de un campo de texto largo para el PDF, con formato ligero:
 *  - `**texto**` se imprime en negrita y azul oscuro (así se conservan las negritas al pegar desde Word).
 *  - Si el texto trae dos o más rótulos del tipo «Cabeza:», «Cuello:» (inicio de línea o después de un punto) y no tiene
 *    marcas `**`, esos rótulos se resaltan solos, como en el formato original del doctor.
 * Todo lo demás se escapa igual que antes (nunca se imprime HTML del usuario).
 */
function img_texto_rico_html(string $texto): string {
    $t = htmlspecialchars($texto, ENT_QUOTES, 'UTF-8');
    if (strpos($t, '**') !== false) {
        $t = (string)preg_replace('/\*\*(.+?)\*\*/su', '<b style="color:#0b2a63;">$1</b>', $t);
        return nl2br($t);
    }
    $re = '/(^|\n|[.;]\s*)(\p{Lu}[\p{L}\/\-]*(?:\s[\p{L}\/\-()]+){0,4}):(?=\s|$)/u';
    if (preg_match_all($re, $t) >= 2) {
        // Cada rotulo empieza en su propia linea, pegado a la izquierda: si venia a continuacion de una frase («…integra.Corazon:»)
        // se corta la linea antes del rotulo.
        $t = (string)preg_replace_callback($re, static function (array $m): string {
            $antes = $m[1] !== '' && $m[1] !== "\n" ? rtrim($m[1]) . "\n" : $m[1];
            return $antes . '<b style="color:#0b2a63;">' . $m[2] . ':</b>';
        }, $t);
    }
    return nl2br($t);
}

function img_pdf_aplicar_disposicion(array $sections, array $vigentes): array {
    $porId = [];
    foreach ($vigentes as $v) {
        $id = (string)($v['id'] ?? '');
        if ($id !== '') $porId[$id] = $v;
    }
    foreach ($sections as $i => $s) {
        $v = $porId[(string)($s['id'] ?? '')] ?? null;
        if (!$v) continue;
        if (!isset($s['columnas']) && !empty($v['columnas'])) $sections[$i]['columnas'] = (int)$v['columnas'];
        if (!isset($s['disposicion']) && !empty($v['disposicion'])) $sections[$i]['disposicion'] = (string)$v['disposicion'];
        if (!isset($s['nueva_hoja']) && !empty($v['nueva_hoja'])) $sections[$i]['nueva_hoja'] = true;
        if (!isset($s['encabezado_titulo']) && !empty($v['encabezado_titulo'])) $sections[$i]['encabezado_titulo'] = (string)$v['encabezado_titulo'];
        // En «texto + imagen» el tamano de la imagen tambien es parte del diseno (debe caber junto al texto).
        if (($sections[$i]['disposicion'] ?? '') === 'texto_imagen') {
            $anchos = [];
            foreach ((array)($v['campos'] ?? []) as $cv) {
                if (strtolower((string)($cv['type'] ?? '')) === 'image' && !empty($cv['ancho_mm'])) $anchos[(string)($cv['id'] ?? '')] = (int)$cv['ancho_mm'];
            }
            foreach ((array)($sections[$i]['campos'] ?? []) as $k => $c) {
                if (strtolower((string)($c['type'] ?? '')) === 'image' && isset($anchos[(string)($c['id'] ?? '')])) $sections[$i]['campos'][$k]['ancho_mm'] = $anchos[(string)$c['id']];
            }
        }
    }
    return $sections;
}

/** Titulo de seccion del PDF. Con el encabezado estilo Dorcas: barra de acento + fondo claro + texto azul marino grande. */
function img_pdf_titulo_seccion_html(string $nombre, bool $estiloDorcas): string {
    $n = htmlspecialchars($nombre);
    if (!$estiloDorcas) return '<div class="section-title">' . $n . '</div>';
    return '<table style="width:100%;border-collapse:collapse;margin:14px 0 6px 0;"><tr>'
        . '<td style="width:1.4mm;background-color:#126C95;">&nbsp;</td>'
        . '<td style="background-color:#eef3f9;padding:2mm 3mm;font-size:15px;font-weight:bold;color:#002060;">' . $n . '</td>'
        . '</tr></table>';
}

/** Marcador (comentario HTML) al inicio de una seccion que empieza hoja nueva o lleva su propio titulo de banner; '' si no aplica. */
function img_pdf_marcador_hoja(array $section): string {
    $nueva = !empty($section['nueva_hoja']);
    $titulo = trim((string)($section['encabezado_titulo'] ?? ''));
    if (!$nueva && $titulo === '') return '';
    return '<!--HOJA:' . ($nueva ? '1' : '0') . '|' . base64_encode($titulo) . '-->';
}

/**
 * Convierte los marcadores de hoja en saltos de pagina con nombre y su encabezado propio (mPDF: @page + htmlpageheader).
 * `$armarEncabezado(titulo)` devuelve el HTML del encabezado con ese titulo ('' = el de la plantilla).
 * `$nombrePie` es el nombre de un <htmlpagefooter> (firma + datos de la clinica + paginacion): una hoja con nombre (@page) NO hereda el pie
 * que se pone con SetHTMLFooter, asi que hay que indicarlo tambien en cada @page o esas hojas salen sin firma ni pie.
 * Devuelve [html, encabezado de la primera hoja]. La primera seccion con titulo propio cambia el encabezado de la hoja 1.
 * @return array{0:string,1:string}
 */
function img_pdf_encabezados_por_hoja(string $html, callable $armarEncabezado, string $nombrePie = ''): array {
    $inicial = null;
    $estilos = '';
    $n = 0;
    $html = (string)preg_replace_callback('/<!--HOJA:([01])\|([A-Za-z0-9+\/=]*)-->/', function ($m) use (&$inicial, &$estilos, &$n, $armarEncabezado, $nombrePie) {
        $titulo = (string)base64_decode($m[2], true);
        if ($m[1] === '0') {
            if ($inicial === null && $n === 0) $inicial = $armarEncabezado($titulo);
            $n++;
            return '';
        }
        $n++;
        $nombre = 'hoja' . $n;
        $estilos .= '@page ' . $nombre . ' { header: html_' . $nombre . ';' . ($nombrePie !== '' ? ' footer: html_' . $nombrePie . ';' : '') . ' }';
        return '<htmlpageheader name="' . $nombre . '">' . $armarEncabezado($titulo) . '</htmlpageheader><pagebreak page-selector="' . $nombre . '" />';
    }, $html);
    if ($estilos !== '') {
        $html = str_replace('</head>', '<style>' . $estilos . '</style></head>', $html);
    }
    return [$html, $inicial ?? $armarEncabezado('')];
}

function img_pdf_secciones_vigentes(mysqli $db, string $titulo, string $tipoExamen): array {
    try {
        $st = $db->prepare('SELECT estructura_json FROM imagenologia_plantillas WHERE nombre = ? AND tipo_examen = ? AND es_activa = 1 ORDER BY updated_at DESC, id DESC LIMIT 1');
        if (!$st) return [];
        $st->bind_param('ss', $titulo, $tipoExamen);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        $j = $row ? json_decode((string)$row['estructura_json'], true) : null;
        return is_array($j['sections'] ?? null) ? $j['sections'] : [];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Disposiciones especiales de una sección en el PDF (opcionales, por plantilla):
 *  - `columnas` (2 a 4): las frases de la sección se reparten en columnas en lugar de una por renglón.
 *  - `disposicion` = 'texto_imagen': el texto a la izquierda y la imagen a la derecha (como el formato original del doctor).
 * Devuelve null si la sección no usa ninguna (se imprime como siempre), '' si no hay nada que imprimir, o el HTML del bloque.
 */
function img_pdf_seccion_especial_html(array $section, array $contenido, ?mysqli $db = null, string $tituloHtml = ''): ?string {
    // El titulo viaja DENTRO de la tabla (primera fila): si el bloque no cabe en la hoja se pasa entero y el titulo no queda huerfano.
    $filaTitulo = static fn(int $cols): string => $tituloHtml === '' ? '' : '<tr><td colspan="' . $cols . '" style="padding:0;">' . $tituloHtml . '</td></tr>';
    $campos = array_values((array)($section['campos'] ?? []));
    if (!$campos) return null;
    $disposicion = (string)($section['disposicion'] ?? '');
    $columnas = (int)($section['columnas'] ?? 0);

    if ($disposicion === 'texto_imagen') {
        $imagen = null;
        $textos = [];
        foreach ($campos as $c) {
            $t = strtolower((string)($c['type'] ?? ''));
            if ($t === 'image' && $imagen === null) {
                $imagen = $c;
            } elseif (in_array($t, ['textarea', 'text', 'sentence', 'nota'], true)) {
                $textos[] = $c;
            } else {
                return null; // combinación no prevista: se imprime como siempre
            }
        }
        if ($imagen === null || !$textos) return null;
        $izq = '';
        foreach ($textos as $c) {
            $t = strtolower((string)($c['type'] ?? ''));
            $raw = $contenido[(string)($c['id'] ?? '')] ?? '';
            if ($t === 'sentence' || $t === 'nota') {
                $izq .= img_campos_html($c, $raw, $db);
                continue;
            }
            $valor = trim((string)(is_array($raw) ? '' : $raw));
            if ($valor === '' && (!array_key_exists('usar_valor_base_si_vacio', $c) || $c['usar_valor_base_si_vacio'])) {
                $valor = trim((string)($c['valor_base'] ?? ''));
            }
            if ($valor !== '') {
                $izq .= '<div class="content">' . img_texto_rico_html($valor) . '</div>';
            }
        }
        $der = img_campos_html($imagen, $contenido[(string)($imagen['id'] ?? '')] ?? '', $db);
        if (trim(strip_tags($izq)) === '' && trim($der) === '') return '';
        $celdaIzq = trim(strip_tags($izq)) === ''
            ? ''
            : '<div style="background:#f1f3f5;padding:8px 10px;border-radius:12px;font-size:9.5px;line-height:1.35;">' . $izq . '</div>';
        return '<table style="width:100%;border-collapse:collapse;margin:3px 0 6px 0;page-break-inside:avoid;">' . $filaTitulo(2) . '<tr>'
            . '<td style="width:56%;vertical-align:top;padding-right:8px;">' . $celdaIzq . '</td>'
            . '<td style="width:44%;vertical-align:top;text-align:center;">' . $der . '</td>'
            . '</tr></table>';
    }

    if ($columnas >= 2 && $columnas <= 4) {
        $celdas = [];
        foreach ($campos as $c) {
            if (strtolower((string)($c['type'] ?? '')) !== 'sentence') return null; // solo frases
            $h = img_campos_html($c, $contenido[(string)($c['id'] ?? '')] ?? '', $db);
            if (trim(strip_tags($h)) !== '') $celdas[] = $h;
        }
        if (!$celdas) return '';
        $ancho = floor(100 / $columnas);
        $html = '<table style="width:100%;border-collapse:collapse;margin:2px 0 6px 0;page-break-inside:avoid;">' . $filaTitulo($columnas);
        foreach (array_chunk($celdas, $columnas) as $fila) {
            $html .= '<tr>';
            for ($i = 0; $i < $columnas; $i++) {
                $html .= '<td style="width:' . $ancho . '%;vertical-align:top;padding:2px 8px 2px 0;">' . ($fila[$i] ?? '') . '</td>';
            }
            $html .= '</tr>';
        }
        return $html . '</table>';
    }
    return null;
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
            $secNueva = ['id' => $id, 'nombre' => $nombre, 'campos' => $campos];
            if (!empty($s['sin_titulo'])) $secNueva['sin_titulo'] = true;
            $colsSec = (int)($s['columnas'] ?? 0);
            if ($colsSec >= 2 && $colsSec <= 4) $secNueva['columnas'] = $colsSec;
            if ((string)($s['disposicion'] ?? '') === 'texto_imagen') $secNueva['disposicion'] = 'texto_imagen';
            // Encabezado por hoja: la seccion puede empezar en hoja nueva y/o llevar su propio titulo en el banner.
            if (!empty($s['nueva_hoja'])) $secNueva['nueva_hoja'] = true;
            $tituloHoja = trim(mb_substr((string)($s['encabezado_titulo'] ?? ''), 0, 80, 'UTF-8'));
            if ($tituloHoja !== '') $secNueva['encabezado_titulo'] = $tituloHoja;
            $clean[] = $secNueva;
        }
    }
    return $clean;
}

function img_normalize_pdf_layout_mode($value): string {
    $mode = strtolower(trim((string)$value));
    return $mode === 'compact' ? 'compact' : 'normal';
}

/**
 * Une el titulo de una seccion con su primer bloque. Si el bloque es corto (<= $maxFilas filas) se imprime entero
 * sin partirse; si es largo (p. ej. un checklist de 35 filas) el titulo y la tabla fluyen y la tabla se corta entre
 * filas, en vez de saltar completa a otra hoja y dejar media hoja en blanco.
 */
function img_pdf_bloque_con_titulo(string $titulo, string $bloque, int $maxFilas = 12): string {
    // Bloques largos (tabla de muchas filas o texto extenso) no se fuerzan en una sola hoja: fluyen y pueden cortarse.
    if (substr_count($bloque, '<tr') > $maxFilas || strlen(trim(strip_tags($bloque))) > 900) {
        return $titulo . $bloque;
    }
    // Tabla contenedora (no un div): mPDF mueve la fila completa a la hoja siguiente sin dejar fondos fantasma en la anterior.
    return '<table style="width:100%;border-collapse:collapse;page-break-inside:avoid;"><tr><td style="padding:0;">' . $titulo . $bloque . '</td></tr></table>';
}

/** Tamaño de letra del PDF de la plantilla: pequena | normal | grande | muy_grande. */
function img_normalize_pdf_font_scale($value): string {
    $v = strtolower(trim((string)$value));
    return in_array($v, ['pequena', 'grande', 'muy_grande'], true) ? $v : 'normal';
}

function img_pdf_font_scale_factor(string $escala): float {
    $mapa = ['pequena' => 0.9, 'normal' => 1.0, 'grande' => 1.15, 'muy_grande' => 1.3];
    return $mapa[img_normalize_pdf_font_scale($escala)] ?? 1.0;
}

/** Multiplica cada «font-size: Npx» del HTML por el factor (mínimo 6px). */
function img_pdf_escalar_fuentes(string $html, float $factor): string {
    if ($factor <= 0 || abs($factor - 1.0) < 0.001) {
        return $html;
    }
    return (string)preg_replace_callback(
        '/font-size\s*:\s*(\d+(?:\.\d+)?)px/i',
        static function ($m) use ($factor) {
            $px = max(6.0, round(((float)$m[1]) * $factor, 1));
            return 'font-size: ' . rtrim(rtrim(number_format($px, 1, '.', ''), '0'), '.') . 'px';
        },
        $html
    );
}

/**
 * Escala la letra del cuerpo del informe (estilos + datos del paciente + secciones),
 * sin tocar el encabezado de la clínica.
 */
function img_pdf_escalar_cuerpo(string $html, float $factor): string {
    $ini = strpos($html, '<!-- ENCABEZADO -->');
    $fin = strpos($html, '<!-- INFORMACIÓN DEL PACIENTE -->');
    if ($ini === false || $fin === false || $fin < $ini) {
        return img_pdf_escalar_fuentes($html, $factor);
    }
    return img_pdf_escalar_fuentes(substr($html, 0, $ini), $factor)
        . substr($html, $ini, $fin - $ini)
        . img_pdf_escalar_fuentes(substr($html, $fin), $factor);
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
            if ($tipo === 'checklist') {
                foreach ($c['items'] ?? [] as $it) {
                    $opcionesValidas = !empty($it['opciones']) ? $it['opciones'] : ($c['options'] ?? []); // fila con opciones propias
                    if (isset($it['default']) && !in_array($it['default'], $opcionesValidas, true)) {
                        $problemas[] = "$donde.{$it['id']}: el valor por defecto no es una de sus opciones";
                    }
                }
            }
            if ($tipo === 'ficha') {
                foreach ($c['filas'] ?? [] as $f) {
                    $ids = array_column($f['slots'], 'id');
                    foreach ($f['slots'] as $sl) {
                        if (($sl['type'] ?? '') === 'select' && ($sl['valor_base'] ?? '') !== '' && !in_array($sl['valor_base'], $sl['options'] ?? [], true)) {
                            $problemas[] = "$donde.{$f['id']}.{$sl['id']}: el valor base no es una de sus opciones";
                        }
                        foreach ($sl['computed']['de'] ?? [] as $ref) {
                            if (!in_array($ref, $ids, true)) $problemas[] = "$donde.{$f['id']}.{$sl['id']}: el cálculo usa «{$ref}», que no es un hueco de la fila";
                        }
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
