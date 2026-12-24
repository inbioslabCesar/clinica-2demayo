<?php
/**
 * Carga plantillas de imagenología desde archivos JSON (carpeta plantillas/<clinica>/).
 *
 *   php scripts/cargar_plantillas_imagenologia.php plantillas/dorcas --dry-run     (solo muestra qué haría)
 *   php scripts/cargar_plantillas_imagenologia.php plantillas/dorcas               (crea las que no existen)
 *   php scripts/cargar_plantillas_imagenologia.php plantillas/dorcas --actualizar  (además actualiza las existentes con el mismo nombre)
 *
 * - Idempotente: se identifica cada plantilla por nombre + tipo de examen; sin --actualizar no se toca ninguna existente.
 * - Pasa por la MISMA normalización que el constructor (img_normalize_secciones), así lo guardado es válido.
 * - Las plantillas cargadas quedan con fecha antigua a propósito: el modal abre por defecto la plantilla editada más
 *   recientemente, y una plantilla de un estudio concreto no debe pasar a ser la predeterminada de todas las ecografías.
 * - No borra ni desactiva nada. Los informes ya emitidos conservan su propia copia (plantilla_json).
 */
require_once __DIR__ . '/../config/db_resolver.php';
require_once __DIR__ . '/../modules/ImagenologiaCamposModule.php';
require_once __DIR__ . '/../modules/ImagenologiaAssetsModule.php';
require_once __DIR__ . '/../modules/ImagenologiaEncabezadoModule.php';

$args = array_slice($argv, 1);
$dry = in_array('--dry-run', $args, true);
$actualizar = in_array('--actualizar', $args, true);
$carpeta = '';
foreach ($args as $a) {
    if (strpos($a, '--') !== 0) { $carpeta = $a; break; }
}
if ($carpeta === '') {
    fwrite(STDERR, "Uso: php scripts/cargar_plantillas_imagenologia.php <carpeta> [--dry-run] [--actualizar]\n");
    exit(2);
}
$ruta = is_dir($carpeta) ? $carpeta : dirname(__DIR__) . '/' . ltrim($carpeta, '/\\');
$archivos = glob(rtrim($ruta, '/\\') . '/*.json') ?: [];
if (!$archivos) {
    fwrite(STDERR, "No hay archivos .json en $ruta\n");
    exit(2);
}

$cfg = resolve_db_runtime_config(dirname(__DIR__));
$db = new mysqli((string)($cfg['DB_HOST'] ?? '127.0.0.1'), (string)($cfg['DB_USER'] ?? ''), (string)($cfg['DB_PASS'] ?? ''), (string)($cfg['DB_NAME'] ?? ''), (int)($cfg['DB_PORT'] ?? 3306));
$db->set_charset('utf8mb4');
echo 'Base de datos: ' . ($cfg['DB_NAME'] ?? '?') . ($dry ? "  (simulación: no se escribe nada)\n" : "\n");

$errores = 0;
$assetsDeEstaCorrida = []; // nombre => id: una imagen compartida (logo) se sube una sola vez por corrida
foreach ($archivos as $archivo) {
    $nombreArchivo = basename($archivo);
    $data = json_decode((string)file_get_contents($archivo), true);
    if (!is_array($data) || trim((string)($data['nombre'] ?? '')) === '' || !is_array($data['estructura_json']['sections'] ?? null)) {
        echo "  ✖ $nombreArchivo: JSON inválido\n";
        $errores++;
        continue;
    }
    $nombre = trim((string)$data['nombre']);
    // Logos del encabezado «estilo Dorcas»: «logo_izq_archivo» / «logo_der_archivo» (ruta relativa a la carpeta de la
    // plantilla) se suben a esta clínica (idempotente por nombre) y se enlazan por id.
    $encRaw = $data['estructura_json']['encabezado_pdf'] ?? null;
    if (is_array($encRaw)) {
        foreach (['logo_izq_archivo' => 'logo_izq_asset_id', 'logo_der_archivo' => 'logo_der_asset_id'] as $campoArchivo => $campoId) {
            if (empty($encRaw[$campoArchivo])) continue;
            $rutaLogo = rtrim($ruta, '/\\') . '/' . ltrim((string)$encRaw[$campoArchivo], '/\\');
            if (!is_file($rutaLogo)) { echo "  ✖ $nombreArchivo: no existe el logo {$encRaw[$campoArchivo]}\n"; $errores++; continue 2; }
            $nombreLogo = 'dorcas:' . basename($rutaLogo);
            img_assets_asegurar_tabla($db);
            $stL = $db->prepare('SELECT id FROM imagenologia_plantilla_assets WHERE nombre = ? AND es_activo = 1 LIMIT 1');
            $stL->bind_param('s', $nombreLogo); $stL->execute();
            $filaL = $stL->get_result()->fetch_assoc(); $stL->close();
            if (isset($assetsDeEstaCorrida[$nombreLogo])) { $encRaw[$campoId] = $assetsDeEstaCorrida[$nombreLogo]; }
            elseif ($filaL && !$actualizar) { $encRaw[$campoId] = (int)$filaL['id']; }
            elseif ($dry) { $encRaw[$campoId] = 1; }
            else {
                $rL = img_assets_guardar($db, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $rutaLogo, 'size' => filesize($rutaLogo), 'name' => basename($rutaLogo)], $nombreLogo, 0);
                if (!$rL['ok']) { echo "  ✖ $nombreArchivo: {$rL['error']}\n"; $errores++; continue 2; }
                $encRaw[$campoId] = (int)$rL['id'];
                $assetsDeEstaCorrida[$nombreLogo] = (int)$rL['id'];
                if ($filaL) { $db->query('UPDATE imagenologia_plantilla_assets SET es_activo = 0 WHERE id = ' . (int)$filaL['id']); }
            }
        }
        $data['estructura_json']['encabezado_pdf'] = $encRaw;
    }
    // Campos de tipo imagen con "asset_archivo" (ruta relativa a la carpeta de la plantilla): se sube la imagen a esta
    // clínica (idempotente por nombre) y se enlaza su id. El id de la BD de otra clínica nunca se arrastra en el JSON.
    foreach ($data['estructura_json']['sections'] as &$secImg) {
        foreach ($secImg['campos'] as &$cImg) {
            if (($cImg['type'] ?? '') !== 'image' || empty($cImg['asset_archivo'])) continue;
            $rutaImg = rtrim($ruta, '/\\') . '/' . ltrim((string)$cImg['asset_archivo'], '/\\');
            $nombreAsset = 'dorcas:' . basename($rutaImg);
            if (!is_file($rutaImg)) { echo "  ✖ $nombreArchivo: no existe la imagen {$cImg['asset_archivo']}\n"; $errores++; continue 2; }
            img_assets_asegurar_tabla($db);
            $stA = $db->prepare('SELECT id FROM imagenologia_plantilla_assets WHERE nombre = ? AND es_activo = 1 LIMIT 1');
            $stA->bind_param('s', $nombreAsset); $stA->execute();
            $filaA = $stA->get_result()->fetch_assoc(); $stA->close();
            if (isset($assetsDeEstaCorrida[$nombreAsset])) { $cImg['asset_id'] = $assetsDeEstaCorrida[$nombreAsset]; }
            elseif ($filaA && !$actualizar) { $cImg['asset_id'] = (int)$filaA['id']; }
            elseif ($dry) { $cImg['asset_id'] = 1; }
            else {
                $r = img_assets_guardar($db, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $rutaImg, 'size' => filesize($rutaImg), 'name' => basename($rutaImg)], $nombreAsset, 0);
                if (!$r['ok']) { echo "  ✖ $nombreArchivo: {$r['error']}\n"; $errores++; continue 2; }
                $cImg['asset_id'] = (int)$r['id'];
                $assetsDeEstaCorrida[$nombreAsset] = (int)$r['id'];
                if ($filaA) { $db->query('UPDATE imagenologia_plantilla_assets SET es_activo = 0 WHERE id = ' . (int)$filaA['id']); }
            }
        }
        unset($cImg);
    }
    unset($secImg);
    $tipo = trim((string)($data['tipo_examen'] ?? 'ecografia'));
    $secciones = img_normalize_secciones($data['estructura_json']['sections']);
    $errId = img_validate_structure_ids($secciones);
    if (empty($secciones) || $errId !== '') {
        echo "  ✖ $nombreArchivo: " . ($errId ?: 'sin secciones válidas') . "\n";
        $errores++;
        continue;
    }
    $problemas = img_campos_validar_defaults($secciones);
    if ($problemas) {
        echo "  ✖ $nombreArchivo: " . implode("\n      ", $problemas) . "\n";
        $errores++;
        continue;
    }
    // Si la normalización descartó campos, algo del JSON no era válido: se avisa en vez de guardar a medias.
    $enOrigen = 0; foreach ($data['estructura_json']['sections'] as $s) { $enOrigen += count((array)($s['campos'] ?? [])); }
    $enNormal = 0; foreach ($secciones as $s) { $enNormal += count($s['campos']); }
    if ($enOrigen !== $enNormal) {
        echo "  ✖ $nombreArchivo: la normalización descartó " . ($enOrigen - $enNormal) . " campo(s); revisa el JSON\n";
        $errores++;
        continue;
    }
    $estructuraFinal = [
        'pdf_layout_mode' => img_normalize_pdf_layout_mode($data['estructura_json']['pdf_layout_mode'] ?? 'normal'),
        'pdf_font_scale' => img_normalize_pdf_font_scale($data['estructura_json']['pdf_font_scale'] ?? 'normal'),
        'sections' => $secciones,
    ];
    $encFinal = img_encabezado_normalizar($data['estructura_json']['encabezado_pdf'] ?? null);
    if ($encFinal !== null) $estructuraFinal['encabezado_pdf'] = $encFinal;
    $json = json_encode($estructuraFinal, JSON_UNESCAPED_UNICODE);
    $desc = (string)($data['descripcion'] ?? '');

    $st = $db->prepare('SELECT id FROM imagenologia_plantillas WHERE nombre = ? AND tipo_examen = ? LIMIT 1');
    $st->bind_param('ss', $nombre, $tipo);
    $st->execute();
    $existente = $st->get_result()->fetch_assoc();
    $st->close();

    $resumen = count($secciones) . ' secciones, ' . $enNormal . ' campos';
    if (!$existente) {
        if (!$dry) {
            $st = $db->prepare("INSERT INTO imagenologia_plantillas (nombre, tipo_examen, descripcion, estructura_json, es_activa, created_at, updated_at) VALUES (?, ?, ?, ?, 1, '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
            $st->bind_param('ssss', $nombre, $tipo, $desc, $json);
            $st->execute();
            $st->close();
        }
        echo "  ✔ creada: $nombre ($resumen)\n";
    } elseif ($actualizar) {
        if (!$dry) {
            $id = (int)$existente['id'];
            $st = $db->prepare("UPDATE imagenologia_plantillas SET descripcion = ?, estructura_json = ?, es_activa = 1, updated_at = '2020-01-01 00:00:00' WHERE id = ?");
            $st->bind_param('ssi', $desc, $json, $id);
            $st->execute();
            $st->close();
        }
        echo "  ✔ actualizada: $nombre ($resumen)\n";
    } else {
        echo "  – ya existe, sin cambios: $nombre  (usa --actualizar para reemplazarla)\n";
    }
}
exit($errores > 0 ? 1 : 0);
