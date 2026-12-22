<?php
/**
 * Imágenes de contenido de las plantillas de imagenología (diagramas, esquemas, ruedas).
 * NO son logos: cabecera, logo y pie del informe siguen siendo los del sistema.
 *
 * - La imagen vive en uploads/imagenologia_plantillas/ de cada instalación (cada clínica tiene la suya).
 * - En BD se guarda la ruta RELATIVA, así mover el sitio no rompe nada.
 * - Se reduce al subirla (máx. 1400 px, JPEG) para que el PDF no engorde.
 * - Las marcas que el médico coloca en cada informe se dibujan sobre una copia en memoria (GD);
 *   el archivo original nunca se modifica.
 */

const IMG_ASSETS_MAX_BYTES = 8 * 1024 * 1024;
const IMG_ASSETS_MAX_LADO = 1400;
const IMG_ASSETS_MAX_MARCAS = 30;

function img_assets_asegurar_tabla(mysqli $db): void {
    $db->query("CREATE TABLE IF NOT EXISTS imagenologia_plantilla_assets (
        id INT AUTO_INCREMENT PRIMARY KEY,
        nombre VARCHAR(150) NOT NULL,
        archivo_path VARCHAR(255) NOT NULL,
        mime_type VARCHAR(64) NOT NULL,
        ancho_px INT NULL,
        alto_px INT NULL,
        tamano_bytes INT NULL,
        es_activo TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_activo (es_activo)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function img_assets_dir(): string {
    return dirname(__DIR__) . '/uploads/imagenologia_plantillas';
}

/** Ruta absoluta de un archivo guardado con ruta relativa; '' si intenta salirse de la carpeta. */
function img_assets_ruta_absoluta(string $relativa): string {
    $relativa = str_replace('\\', '/', trim($relativa));
    if ($relativa === '' || strpos($relativa, '..') !== false || strpos($relativa, '/') !== false) {
        return '';
    }
    return img_assets_dir() . '/' . $relativa;
}

/**
 * Fila de una imagen por id. NO filtra por es_activo: «desactivada» solo la oculta de la biblioteca para plantillas nuevas, pero los
 * informes y plantillas que ya la usan deben seguir mostrándola (p. ej. al recargar las plantillas se sube una versión nueva de la
 * imagen y se desactiva la anterior; los informes ya redactados apuntan a la anterior).
 */
function img_assets_fila(mysqli $db, int $id): ?array {
    if ($id <= 0) return null;
    try {
        $st = $db->prepare('SELECT * FROM imagenologia_plantilla_assets WHERE id = ? LIMIT 1');
        if (!$st) return null;
        $st->bind_param('i', $id);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
        return $r ?: null;
    } catch (Throwable $e) {
        return null; // la tabla aún no existe (nadie ha subido imágenes)
    }
}

/**
 * Valida y guarda una imagen subida. Devuelve ['ok'=>true,'id'=>..] o ['ok'=>false,'error'=>..].
 */
function img_assets_guardar(mysqli $db, array $archivo, string $nombre, int $usuarioId): array {
    if (($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'No se pudo recibir la imagen'];
    }
    if ((int)($archivo['size'] ?? 0) > IMG_ASSETS_MAX_BYTES) {
        return ['ok' => false, 'error' => 'La imagen supera los 8 MB'];
    }
    $tmp = (string)($archivo['tmp_name'] ?? '');
    $info = @getimagesize($tmp);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        return ['ok' => false, 'error' => 'Solo se aceptan imágenes JPG, PNG o WEBP'];
    }
    $origen = match ($info[2]) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($tmp),
        IMAGETYPE_PNG => @imagecreatefrompng($tmp),
        default => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmp) : false,
    };
    if (!$origen) {
        return ['ok' => false, 'error' => 'No se pudo leer la imagen'];
    }
    $w = imagesx($origen);
    $h = imagesy($origen);
    $escala = min(1, IMG_ASSETS_MAX_LADO / max($w, $h));
    $nw = max(1, (int)round($w * $escala));
    $nh = max(1, (int)round($h * $escala));
    $dest = imagecreatetruecolor($nw, $nh);
    imagefill($dest, 0, 0, imagecolorallocate($dest, 255, 255, 255)); // PNG con transparencia → fondo blanco
    imagecopyresampled($dest, $origen, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagedestroy($origen);

    $dir = img_assets_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        imagedestroy($dest);
        return ['ok' => false, 'error' => 'No se pudo crear la carpeta de imágenes'];
    }
    $archivoNombre = 'asset_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.jpg';
    $ruta = $dir . '/' . $archivoNombre;
    $ok = imagejpeg($dest, $ruta, 82);
    imagedestroy($dest);
    if (!$ok) {
        return ['ok' => false, 'error' => 'No se pudo guardar la imagen'];
    }
    $tam = (int)@filesize($ruta);
    $nombre = mb_substr(trim($nombre) !== '' ? trim($nombre) : pathinfo((string)($archivo['name'] ?? 'imagen'), PATHINFO_FILENAME), 0, 150, 'UTF-8');
    $mime = 'image/jpeg';
    $st = $db->prepare('INSERT INTO imagenologia_plantilla_assets (nombre, archivo_path, mime_type, ancho_px, alto_px, tamano_bytes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $st->bind_param('sssiiii', $nombre, $archivoNombre, $mime, $nw, $nh, $tam, $usuarioId);
    $st->execute();
    $id = (int)$db->insert_id;
    $st->close();
    return ['ok' => true, 'id' => $id, 'nombre' => $nombre, 'ancho' => $nw, 'alto' => $nh, 'tamano' => $tam];
}

/** Marcas válidas: [{x,y (0-1), t (texto corto), n (nota)}] */
function img_assets_marcas($raw): array {
    $v = is_array($raw) ? $raw : json_decode((string)$raw, true);
    $lista = is_array($v) && isset($v['marcas']) ? $v['marcas'] : [];
    $out = [];
    foreach ((array)$lista as $m) {
        if (!is_array($m) || !isset($m['x'], $m['y']) || !is_numeric($m['x']) || !is_numeric($m['y'])) continue;
        $out[] = [
            'x' => max(0.0, min(1.0, (float)$m['x'])),
            'y' => max(0.0, min(1.0, (float)$m['y'])),
            't' => mb_substr(trim((string)($m['t'] ?? (count($out) + 1))), 0, 4, 'UTF-8'),
            'n' => mb_substr(trim((string)($m['n'] ?? '')), 0, 200, 'UTF-8'),
        ];
        if (count($out) >= IMG_ASSETS_MAX_MARCAS) break;
    }
    return $out;
}

/** JPEG (bytes) de la imagen con las marcas dibujadas; null si no se puede leer. */
function img_assets_con_marcas(string $ruta, array $marcas): ?string {
    $im = @imagecreatefromjpeg($ruta);
    if (!$im) return null;
    $w = imagesx($im);
    $h = imagesy($im);
    $r = max(11, (int)round(min($w, $h) * 0.022));
    $rojo = imagecolorallocate($im, 214, 40, 40);
    $blanco = imagecolorallocate($im, 255, 255, 255);
    $fuente = dirname(__DIR__) . '/vendor/mpdf/mpdf/ttfonts/DejaVuSans-Bold.ttf';
    $usaTtf = function_exists('imagettftext') && is_file($fuente);
    foreach ($marcas as $m) {
        $cx = (int)round($m['x'] * ($w - 1));
        $cy = (int)round($m['y'] * ($h - 1));
        imagefilledellipse($im, $cx, $cy, $r * 2 + 4, $r * 2 + 4, $blanco);
        imagefilledellipse($im, $cx, $cy, $r * 2, $r * 2, $rojo);
        $t = (string)$m['t'];
        if ($usaTtf) {
            $tam = max(7, $r * 0.95);
            $bb = imagettfbbox($tam, 0, $fuente, $t);
            $tx = (int)round($cx - ($bb[2] - $bb[0]) / 2 - $bb[0]);
            $ty = (int)round($cy + ($bb[1] - $bb[7]) / 2 - $bb[1]);
            imagettftext($im, $tam, 0, $tx, $ty, $blanco, $fuente, $t);
        } else {
            imagestring($im, 3, $cx - 3 * strlen($t), $cy - 7, $t, $blanco);
        }
    }
    ob_start();
    imagejpeg($im, null, 85);
    $bytes = (string)ob_get_clean();
    imagedestroy($im);
    return $bytes !== '' ? $bytes : null;
}

/**
 * HTML del campo de tipo "image" para el PDF: imagen (con las marcas del informe) + leyenda + notas.
 */
function img_assets_html(array $campo, $raw, ?mysqli $db): string {
    if (!$db) return '';
    $fila = img_assets_fila($db, (int)($campo['asset_id'] ?? 0));
    if (!$fila) return '';
    $ruta = img_assets_ruta_absoluta((string)$fila['archivo_path']);
    if ($ruta === '' || !is_file($ruta)) return '';
    $marcas = !empty($campo['marcas_editables']) ? img_assets_marcas($raw) : [];
    if (empty($marcas) && isset($campo['imprimir_sin_marcas']) && !$campo['imprimir_sin_marcas'] && !empty($campo['marcas_editables'])) {
        return '';
    }
    $bytes = $marcas ? img_assets_con_marcas($ruta, $marcas) : (string)@file_get_contents($ruta);
    if (!$bytes) return '';
    $ancho = max(30, min(190, (int)($campo['ancho_mm'] ?? 90)));
    $align = in_array(($campo['alineacion'] ?? 'center'), ['left', 'center', 'right'], true) ? ($campo['alineacion'] ?? 'center') : 'center';
    $html = '<div style="text-align:' . $align . ';margin:4px 0;page-break-inside:avoid;">'
        . '<img src="data:image/jpeg;base64,' . base64_encode($bytes) . '" style="width:' . $ancho . 'mm;" />';
    $leyenda = trim((string)($campo['leyenda'] ?? ''));
    if ($leyenda !== '') {
        $html .= '<div style="font-size:8.5px;color:#555;margin-top:2px;">' . htmlspecialchars($leyenda, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $html .= '</div>';
    $filas = '';
    foreach ($marcas as $m) {
        if ($m['n'] === '') continue;
        $filas .= '<tr style="page-break-inside:avoid;"><td style="border:1px solid #cbd5e1;padding:2px 5px;font-size:9px;width:8%;text-align:center;"><b>'
            . htmlspecialchars($m['t'], ENT_QUOTES, 'UTF-8') . '</b></td><td style="border:1px solid #cbd5e1;padding:2px 5px;font-size:9px;">'
            . htmlspecialchars($m['n'], ENT_QUOTES, 'UTF-8') . '</td></tr>';
    }
    if ($filas !== '') {
        $html .= '<table style="width:100%;border-collapse:collapse;margin-bottom:6px;">' . $filas . '</table>';
    }
    return $html;
}

function img_assets_texto(array $campo, $raw): string {
    $out = [];
    foreach (img_assets_marcas($raw) as $m) {
        $out[] = $m['t'] . ($m['n'] !== '' ? ' – ' . $m['n'] : '');
    }
    return $out ? 'Marcas: ' . implode('; ', $out) : '';
}

/** Data-URI JPEG de una imagen de plantilla (logos del encabezado, diagramas); '' si no existe o no se puede leer. */
function img_assets_data_uri(?mysqli $db, int $id): string {
    if (!$db || $id <= 0) return '';
    $fila = img_assets_fila($db, $id);
    if (!$fila) return '';
    $ruta = img_assets_ruta_absoluta((string)$fila['archivo_path']);
    if ($ruta === '' || !is_file($ruta)) return '';
    $bytes = @file_get_contents($ruta);
    return $bytes ? 'data:image/jpeg;base64,' . base64_encode($bytes) : '';
}
