<?php
require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/NombrePacienteModule.php';
require_once __DIR__ . '/modules/LogoParaPdf.php';

// Obtener configuración de la clínica
$config_sql = "SELECT * FROM configuracion_clinica LIMIT 1";
$config_result = $conn->query($config_sql);
$clinica_config = $config_result->fetch_assoc() ?: [];

$id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($id <= 0) {
    http_response_code(400);
    echo 'ID inválido';
    exit;
}

$stmt = $conn->prepare('SELECT * FROM resultados_laboratorio WHERE id = ?');
$stmt->bind_param('i', $id);
$stmt->execute();
$res = $stmt->get_result();
$row = $res->fetch_assoc();
$stmt->close();

if (!$row) {
    http_response_code(404);
    echo 'Resultados no encontrados';
    exit;
}

$debugJson = isset($_GET['json']) && $_GET['json'] == '1';
if ($debugJson) {
    header('Content-Type: application/json');
    echo json_encode([
        'id' => $row['id'],
        'consulta_id' => $row['consulta_id'],
        'orden_id' => $row['orden_id'],
        'tipo_examen' => $row['tipo_examen'],
        'resultados' => json_decode($row['resultados'], true),
        'fecha' => $row['fecha']
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$debugLogoFlag = strtolower(trim((string)(getenv('LAB_PDF_LOGO_DEBUG') ?: '')));
$debugPdfLogo = (isset($_GET['debug_logo']) && (string)$_GET['debug_logo'] === '1')
    || in_array($debugLogoFlag, ['1', 'true', 'yes', 'on'], true);

$orden = null;
if (!empty($row['orden_id'])) {
    $stmt = $conn->prepare('SELECT * FROM ordenes_laboratorio WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $row['orden_id']);
    $stmt->execute();
    $orden = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}
if (!$orden && !empty($row['consulta_id'])) {
    $stmt = $conn->prepare('SELECT * FROM ordenes_laboratorio WHERE consulta_id = ? LIMIT 1');
    $stmt->bind_param('i', $row['consulta_id']);
    $stmt->execute();
    $orden = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

$paciente_nombre = '';
if (!empty($orden['paciente_id'])) {
    $stmt = $conn->prepare('SELECT nombre, apellido FROM pacientes WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $orden['paciente_id']);
    $stmt->execute();
    $p = $stmt->get_result()->fetch_assoc();
    if ($p) {
        $paciente_nombre = nombre_paciente_formatear($p['nombre'] ?? '', $p['apellido'] ?? '', nombre_paciente_orden_config($GLOBALS['mysqli']));
    }
    $stmt->close();
} elseif (!empty($row['consulta_id'])) {
    $stmt = $conn->prepare('SELECT p.nombre, p.apellido FROM consultas c JOIN pacientes p ON c.paciente_id = p.id WHERE c.id = ? LIMIT 1');
    $stmt->bind_param('i', $row['consulta_id']);
    $stmt->execute();
    $p = $stmt->get_result()->fetch_assoc();
    if ($p) {
        $paciente_nombre = nombre_paciente_formatear($p['nombre'] ?? '', $p['apellido'] ?? '', nombre_paciente_orden_config($GLOBALS['mysqli']));
    }
    $stmt->close();
}

$resultados_map = json_decode($row['resultados'], true) ?: [];
$examenes_ids = [];
$ordered_exam_ids = [];
$orderSnapshotsPorId = [];
$cotizacionSnapshotsPorId = [];
$hasSnapshotJsonDetalle = pdf_column_exists($conn, 'cotizaciones_detalle', 'snapshot_json');
if ($orden && !empty($orden['examenes'])) {
    $examenes_ids = json_decode($orden['examenes'], true);
    if (!is_array($examenes_ids)) {
        $examenes_ids = [];
    }

    foreach ($examenes_ids as $it) {
        if (!is_array($it)) continue;
        $sid = intval($it['id'] ?? 0);
        if ($sid <= 0 || isset($orderSnapshotsPorId[$sid])) continue;

        $snapshotJson = null;
        if (!empty($it['snapshot_json']) && is_array($it['snapshot_json'])) {
            $snapshotJson = $it['snapshot_json'];
        }

        $orderSnapshotsPorId[$sid] = [
            'descripcion' => trim((string)($it['nombre'] ?? $it['descripcion'] ?? '')),
            'snapshot_json' => $snapshotJson,
            'raw' => $it,
        ];
    }
}

if (!empty($orden['cotizacion_id']) && $hasSnapshotJsonDetalle) {
    $cid = intval($orden['cotizacion_id']);
    $stmtSnap = $conn->prepare(
        "SELECT servicio_id, descripcion, snapshot_json
         FROM cotizaciones_detalle
         WHERE cotizacion_id = ? AND servicio_tipo = 'laboratorio'
         ORDER BY id ASC"
    );
    if ($stmtSnap) {
        $stmtSnap->bind_param('i', $cid);
        $stmtSnap->execute();
        $rowsSnap = $stmtSnap->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmtSnap->close();

        foreach ($rowsSnap as $snapRow) {
            $sid = intval($snapRow['servicio_id'] ?? 0);
            if ($sid <= 0 || isset($cotizacionSnapshotsPorId[$sid])) continue;
            $snapshotJson = null;
            if (!empty($snapRow['snapshot_json'])) {
                $decodedSnapshot = json_decode((string)$snapRow['snapshot_json'], true);
                if (is_array($decodedSnapshot)) {
                    $snapshotJson = $decodedSnapshot;
                }
            }
            $cotizacionSnapshotsPorId[$sid] = [
                'descripcion' => trim((string)($snapRow['descripcion'] ?? '')),
                'snapshot_json' => $snapshotJson,
            ];
        }
    }
}

function normalize_exam_name_for_pdf($value)
{
    $value = trim((string)$value);
    if ($value === '') return '';
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
    if ($ascii !== false) {
        $value = $ascii;
    }
    $value = strtolower($value);
    $value = preg_replace('/[-_\s]+/', ' ', $value);
    $value = preg_replace('/[^a-z0-9 ]/', '', $value);
    return trim((string)$value);
}

function pdf_column_exists(mysqli $conn, $table, $column)
{
    static $cache = [];
    if (!isset($cache[$table])) {
        $cache[$table] = [];
        $stmt = $conn->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        if ($stmt) {
            $stmt->bind_param('s', $table);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($rowCol = $res->fetch_assoc()) {
                $name = (string)($rowCol['COLUMN_NAME'] ?? '');
                if ($name !== '') {
                    $cache[$table][$name] = true;
                }
            }
            $stmt->close();
        }
    }
    return isset($cache[$table][$column]);
}

$examenes_detalle = [];
if (!empty($examenes_ids)) {
    $ids = array_map(function ($it) {
        return is_array($it) && isset($it['id']) ? intval($it['id']) : intval($it);
    }, $examenes_ids);
    $unique = array_values(array_unique(array_filter($ids)));
    $ordered_exam_ids = $unique;
    if (!empty($unique)) {
        $placeholders = implode(',', array_fill(0, count($unique), '?'));
        $types = str_repeat('i', count($unique));
        $sql = "SELECT * FROM examenes_laboratorio WHERE id IN ($placeholders)";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param($types, ...$unique);
        $stmt->execute();
        $resEx = $stmt->get_result();
        while ($r = $resEx->fetch_assoc()) {
            $r['valores_referenciales'] = !empty($r['valores_referenciales'])
                ? (json_decode($r['valores_referenciales'], true) ?: [])
                : [];

            $sid = intval($r['id'] ?? 0);
            if ($sid > 0 && !empty($orderSnapshotsPorId[$sid])) {
                $orderData = $orderSnapshotsPorId[$sid];
                $snapshotNombre = trim((string)($orderData['descripcion'] ?? ''));
                $snapshotJson = is_array($orderData['snapshot_json'] ?? null) ? $orderData['snapshot_json'] : null;
                $rawOrder = is_array($orderData['raw'] ?? null) ? $orderData['raw'] : null;

                if ($snapshotJson) {
                    $r = array_merge($r, $snapshotJson);
                } elseif ($rawOrder) {
                    $r = array_merge($r, $rawOrder);
                }

                $nombreCatalogo = trim((string)($r['nombre'] ?? ''));
                if ($snapshotNombre !== '') {
                    $snapshotNorm = normalize_exam_name_for_pdf($snapshotNombre);
                    $catalogNorm = normalize_exam_name_for_pdf($nombreCatalogo);
                    if ($catalogNorm === '' || ($snapshotNorm !== '' && $snapshotNorm !== $catalogNorm)) {
                        $r['nombre'] = $snapshotNombre;
                        $r['descripcion'] = $snapshotNombre;
                        $r['snapshot_nombre'] = $snapshotNombre;
                    }
                }
            } elseif ($sid > 0 && !empty($cotizacionSnapshotsPorId[$sid])) {
                $snapshotData = $cotizacionSnapshotsPorId[$sid];
                $snapshotNombre = trim((string)($snapshotData['descripcion'] ?? ''));
                $snapshotJson = is_array($snapshotData['snapshot_json'] ?? null) ? $snapshotData['snapshot_json'] : null;
                if ($snapshotJson) {
                    $r = array_merge($r, $snapshotJson);
                }
                $nombreCatalogo = trim((string)($r['nombre'] ?? ''));
                if ($snapshotNombre !== '') {
                    $snapshotNorm = normalize_exam_name_for_pdf($snapshotNombre);
                    $catalogNorm = normalize_exam_name_for_pdf($nombreCatalogo);
                    if ($catalogNorm === '' || ($snapshotNorm !== '' && $snapshotNorm !== $catalogNorm)) {
                        $r['nombre'] = $snapshotNombre;
                        $r['descripcion'] = $snapshotNombre;
                        $r['snapshot_nombre'] = $snapshotNombre;
                    }
                }
            }

            $examenes_detalle[$r['id']] = $r;
        }
        $stmt->close();

        foreach ($unique as $sid) {
            $sid = intval($sid);
            if ($sid <= 0 || isset($examenes_detalle[$sid]) || empty($orderSnapshotsPorId[$sid])) continue;

            $orderData = $orderSnapshotsPorId[$sid];
            $rawOrder = is_array($orderData['raw'] ?? null) ? $orderData['raw'] : [];
            $snapshotJson = is_array($orderData['snapshot_json'] ?? null) ? $orderData['snapshot_json'] : [];

            $base = [
                'id' => $sid,
                'nombre' => (string)($orderData['descripcion'] ?? ('Examen ' . $sid)),
                'descripcion' => (string)($orderData['descripcion'] ?? ('Examen ' . $sid)),
                'valores_referenciales' => [],
            ];
            if (!empty($rawOrder)) {
                $base = array_merge($base, $rawOrder);
            }
            if (!empty($snapshotJson)) {
                $base = array_merge($base, $snapshotJson);
            }
            $examenes_detalle[$sid] = $base;
        }
    }
}

if (!empty($ordered_exam_ids) && !empty($examenes_detalle)) {
    $orderedDetalle = [];
    foreach ($ordered_exam_ids as $sid) {
        $sid = intval($sid);
        if ($sid > 0 && isset($examenes_detalle[$sid])) {
            $orderedDetalle[$sid] = $examenes_detalle[$sid];
        }
    }
    foreach ($examenes_detalle as $sid => $detalle) {
        if (!isset($orderedDetalle[$sid])) {
            $orderedDetalle[$sid] = $detalle;
        }
    }
    $examenes_detalle = $orderedDetalle;
}

function h($s) { return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function normalize_resultado_key_token($value)
{
    $s = strtolower(trim((string)$value));
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    if ($t !== false) {
        $s = $t;
    }
    $s = preg_replace('/[-_\s]+/', '_', $s);
    $s = preg_replace('/[^a-z0-9_]/', '', $s);
    $s = preg_replace('/_+/', '_', $s);
    return trim((string)$s, '_');
}

function normalize_tipo_parametro_pdf($value)
{
    $tipo = trim((string)$value);
    $tipo = str_replace(
        ['Ã¡', 'Ã©', 'Ã­', 'Ã³', 'Ãº', 'Ã±', 'Â'],
        ['á', 'é', 'í', 'ó', 'ú', 'ñ', ''],
        $tipo
    );

    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $tipo);
    if ($ascii !== false) {
        $tipo = $ascii;
    }
    $tipo = strtolower($tipo);
    return preg_replace('/[^a-z]/', '', $tipo);
}

function pdf_parse_date_safe($value)
{
    $raw = trim((string)$value);
    if ($raw === '') return null;

    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
        $dt = DateTime::createFromFormat('Y-m-d H:i:s', $raw . ' 00:00:00');
        return ($dt instanceof DateTime) ? $dt : null;
    }

    $ts = strtotime($raw);
    if ($ts === false) return null;
    $dt = new DateTime();
    $dt->setTimestamp($ts);
    return $dt;
}

function pdf_normalizar_unidad_edad($unidad)
{
    $u = strtolower(trim((string)$unidad));
    if ($u === '') return 'anios';
    if (in_array($u, ['anio', 'anios', 'años', 'year', 'years'], true)) return 'anios';
    if (in_array($u, ['mes', 'meses', 'month', 'months'], true)) return 'meses';
    if (in_array($u, ['dia', 'dias', 'días', 'day', 'days'], true)) return 'dias';
    return 'anios';
}

function pdf_resolver_edad_actual($fechaNacimientoRaw, $edadBaseRaw, $edadUnidadRaw, $fechaBaseRaw)
{
    $hoy = new DateTime('today');
    $fechaNac = pdf_parse_date_safe($fechaNacimientoRaw);

    if ($fechaNac instanceof DateTime) {
        $fechaNac->setTime(0, 0, 0);
        if ($fechaNac <= $hoy) {
            $diff = $fechaNac->diff($hoy);
            $dias = max(0, (int)$diff->days);
            $meses = max(0, ((int)$diff->y * 12) + (int)$diff->m);
            $anios = max(0, (int)$diff->y);

            if ($dias <= 28) return ['edad' => $dias, 'edad_unidad' => 'dias'];
            if ($meses < 12) return ['edad' => $meses, 'edad_unidad' => 'meses'];
            return ['edad' => $anios, 'edad_unidad' => 'años'];
        }
    }

    if ($edadBaseRaw === null || $edadBaseRaw === '' || !is_numeric($edadBaseRaw)) {
        return ['edad' => '', 'edad_unidad' => 'años'];
    }

    $edadBase = max(0, (int)$edadBaseRaw);
    $unidadBase = pdf_normalizar_unidad_edad($edadUnidadRaw);
    $fechaBase = pdf_parse_date_safe($fechaBaseRaw);
    if (!($fechaBase instanceof DateTime)) {
        return ['edad' => $edadBase, 'edad_unidad' => $unidadBase === 'anios' ? 'años' : ($unidadBase === 'meses' ? 'meses' : 'dias')];
    }

    $fechaBase->setTime(0, 0, 0);
    if ($fechaBase > $hoy) {
        return ['edad' => $edadBase, 'edad_unidad' => $unidadBase === 'anios' ? 'años' : ($unidadBase === 'meses' ? 'meses' : 'dias')];
    }

    $diffRef = $fechaBase->diff($hoy);
    $aniosTrans = max(0, (int)$diffRef->y);
    $mesesTrans = max(0, ((int)$diffRef->y * 12) + (int)$diffRef->m);
    $diasTrans = max(0, (int)$diffRef->days);

    if ($unidadBase === 'dias') {
        $totalDias = $edadBase + $diasTrans;
        if ($totalDias <= 28) {
            return ['edad' => $totalDias, 'edad_unidad' => 'dias'];
        }
        return ['edad' => (int)floor($totalDias / 30), 'edad_unidad' => 'meses'];
    }

    if ($unidadBase === 'meses') {
        $totalMeses = $edadBase + $mesesTrans;
        if ($totalMeses < 12) {
            return ['edad' => $totalMeses, 'edad_unidad' => 'meses'];
        }
        return ['edad' => (int)floor($totalMeses / 12), 'edad_unidad' => 'años'];
    }

    return ['edad' => $edadBase + $aniosTrans, 'edad_unidad' => 'años'];
}

function pdf_formatear_fecha_hora_corta($raw)
{
    $txt = trim((string)$raw);
    if ($txt === '') return '';

    $ts = strtotime($txt);
    if ($ts === false) return '';

    $ampm = strtolower(date('a', $ts));
    $ampmTxt = $ampm === 'pm' ? 'p. m.' : 'a. m.';
    return date('d/m/Y h:i', $ts) . ' ' . $ampmTxt;
}

$resolveResultadoValor = function (array $map, $exId, $nombreActual, $codigoInterno = '') {
    $idText = (string)$exId;
    $nombre = trim((string)$nombreActual);
    $codigo = trim((string)$codigoInterno);
    $isNamedParam = ($nombre !== '' || $codigo !== '');

    $directKeys = [];
    if ($codigo !== '') $directKeys[] = $idText . '__' . $codigo;
    if ($nombre !== '') $directKeys[] = $idText . '__' . $nombre;

    $firstDirectMatch = null;
    foreach ($directKeys as $k) {
        if (array_key_exists($k, $map)) {
            if ($firstDirectMatch === null) {
                $firstDirectMatch = $k;
            }
            $raw = $map[$k];
            if ($raw !== null && trim((string)$raw) !== '') {
                return $raw;
            }
        }
    }

    $targetTokens = [];
    if ($codigo !== '') $targetTokens[] = normalize_resultado_key_token($codigo);
    if ($nombre !== '') $targetTokens[] = normalize_resultado_key_token($nombre);
    $targetTokens = array_values(array_unique(array_filter($targetTokens)));
    if (!empty($targetTokens)) {
        $firstTokenMatch = null;
        $prefix = $idText . '__';
        foreach ($map as $k => $v) {
            $key = (string)$k;
            if (strpos($key, $prefix) !== 0) continue;
            $suffix = substr($key, strlen($prefix));
            $token = normalize_resultado_key_token($suffix);
            if ($token !== '' && in_array($token, $targetTokens, true)) {
                if ($firstTokenMatch === null) {
                    $firstTokenMatch = $key;
                }
                if ($v !== null && trim((string)$v) !== '') {
                    return $v;
                }
            }
        }

        if ($firstDirectMatch !== null && array_key_exists($firstDirectMatch, $map)) {
            return $map[$firstDirectMatch];
        }
        if ($firstTokenMatch !== null && array_key_exists($firstTokenMatch, $map)) {
            return $map[$firstTokenMatch];
        }
    }

    if (!$isNamedParam && array_key_exists($idText, $map)) {
        $rawDirect = $map[$idText];
        if ($rawDirect !== null && trim((string)$rawDirect) !== '') {
            return $rawDirect;
        }
    }

    // Si se está resolviendo un parámetro con nombre/código y no hubo match,
    // devolver vacío para evitar arrastrar el primer valor del examen.
    if ($isNamedParam) {
        return '';
    }

    $prefix = $idText . '__';
    $metadataSuffixes = [
        '__imprimir_examen' => true,
        '__alarma_activa' => true,
        '__alarma_dias' => true,
        '__seccion_categoria' => true,
        '__seccion_titulo' => true,
        '__seccion_alineacion' => true,
        '__seccion_color_texto' => true,
    ];
    $firstNonMetaValue = null;
    foreach ($map as $k => $v) {
        $key = (string)$k;
        if (strpos($key, $prefix) !== 0) continue;
        $suffix = substr($key, strlen($prefix));
        if (isset($metadataSuffixes['__' . $suffix])) continue;
        if (strpos($suffix, 'param_imprimir__') === 0) continue;
        if (strpos($suffix, 'param_validado__') === 0) continue;
        if (strpos($suffix, 'param_validado_at__') === 0) continue;
        if (strpos($suffix, 'param_validado_por__') === 0) continue;
        if ($firstNonMetaValue === null) {
            $firstNonMetaValue = $v;
        }
        if ($v !== null && trim((string)$v) !== '') {
            return $v;
        }
    }

    if ($firstNonMetaValue !== null) {
        return $firstNonMetaValue;
    }

    return '';
};

$toNullableFloat = function ($val) {
    if ($val === null) return null;
    if (is_string($val)) {
        $val = trim($val);
        if ($val === '') return null;
        // Regla de normalizacion:
        // - 10,000 / 1,800 => separador de miles (eliminar coma)
        // - 1,5 / 0,292 => separador decimal (convertir coma a punto)
        if (preg_match('/^-?[1-9]\d{0,2}(?:,\d{3})+(?:\.\d+)?$/', $val)) {
            $val = str_replace(',', '', $val);
        } else {
            $val = str_replace(',', '.', $val);
        }
    }
    return is_numeric($val) ? floatval($val) : null;
};

$evalFormulaPdf = function ($formula, $exId, array $resultadosMap, array $paramsList = [], $decimales = null) use ($resolveResultadoValor, $toNullableFloat) {
    $expr = trim((string)$formula);
    if ($expr === '') return '';

    // Normalizar operadores pegados desde distintas fuentes.
    $expr = str_replace(['−', '–', '—', '×', '÷'], ['-', '-', '-', '*', '/'], $expr);

    $valuesByToken = [];
    foreach ($paramsList as $p) {
        if (!is_array($p)) continue;
        $tipoNorm = normalize_tipo_parametro_pdf($p['tipo'] ?? 'Parámetro');
        if (!($tipoNorm === '' || $tipoNorm === 'parametro' || $tipoNorm === 'parmetro')) continue;

        $pNombre = trim((string)($p['nombre'] ?? ''));
        if ($pNombre === '') continue;
        $pCodigo = trim((string)($p['codigo_interno'] ?? ''));

        $raw = $resolveResultadoValor($resultadosMap, $exId, $pNombre, $pCodigo);
        $num = $toNullableFloat($raw);
        if ($num === null) continue;

        $valuesByToken[$pNombre] = $num;
        if ($pCodigo !== '') $valuesByToken[$pCodigo] = $num;
    }

    if (empty($valuesByToken)) return '';

    uksort($valuesByToken, function ($a, $b) {
        return strlen((string)$b) <=> strlen((string)$a);
    });

    foreach ($valuesByToken as $token => $num) {
        if ($token === '') continue;
        $pattern = '/' . preg_quote((string)$token, '/') . '/i';
        if (preg_match($pattern, $expr)) {
            $expr = preg_replace($pattern, (string)$num, $expr);
        }
    }

    $normalizedExpr = str_replace(',', '.', $expr);
    $normalizedExpr = str_replace('^', '**', $normalizedExpr);
    $normalizedExpr = trim((string)$normalizedExpr);
    if ($normalizedExpr === '') return '';
    if (!preg_match('/^[0-9+\-*\/().\s%eE*]+$/', $normalizedExpr)) return '';

    $result = null;
    try {
        $result = @eval('return (' . $normalizedExpr . ');');
    } catch (Throwable $e) {
        return '';
    }

    if (!is_numeric($result)) return '';
    $numResult = floatval($result);
    if (!is_finite($numResult)) return '';

    if ($decimales !== null && $decimales !== '' && is_numeric($decimales)) {
        return number_format($numResult, intval($decimales), '.', ',');
    }
    if (floor($numResult) == $numResult) {
        return number_format($numResult, 0, '.', ',');
    }
    return (string)$numResult;
};

$normalizarSexo = function ($sexoValor) {
    $sx = strtolower(trim((string)$sexoValor));
    if ($sx === 'masculino' || $sx === 'm') return 'M';
    if ($sx === 'femenino' || $sx === 'f') return 'F';
    return '';
};

$getReferenciaAplicada = function (array $referencias, $sexoNorm, $edadNum) use ($toNullableFloat) {
    if (empty($referencias)) return null;
    $candidatas = [];
    foreach ($referencias as $ref) {
        $okSexo = true;
        if (!empty($ref['sexo'])) {
            $sx = strtolower(trim((string)$ref['sexo']));
            if ($sx === 'masculino' || $sx === 'm') $sx = 'M';
            elseif ($sx === 'femenino' || $sx === 'f') $sx = 'F';
            if ($sx === 'M' || $sx === 'F') {
                $okSexo = ($sexoNorm !== '' && $sx === $sexoNorm);
            }
        }

        $okEdad = true;
        $edadMin = $toNullableFloat($ref['edad_min'] ?? null);
        $edadMax = $toNullableFloat($ref['edad_max'] ?? null);
        if ($edadNum !== null) {
            if ($edadMin !== null && $edadNum < $edadMin) $okEdad = false;
            if ($edadMax !== null && $edadNum > $edadMax) $okEdad = false;
        }

        if ($okSexo && $okEdad) {
            $candidatas[] = $ref;
        }
    }
    if (!empty($candidatas)) return $candidatas[0];
    return $referencias[0];
};

$firmante_nombre = trim((string)($clinica_config['director_general'] ?? $clinica_config['director_nombre'] ?? ''));
$firmante_cargo = trim((string)($clinica_config['director_cargo'] ?? ''));
$firmante_colegiatura = trim((string)($clinica_config['colegio_profesional'] ?? ''));
$firmante_firma = '';
$firmanteUsuarioAplicado = false;
$rolesFirmantesLaboratorio = ['laboratorista', 'tecnologo', 'tecnólogo'];

$firmadoPorUsuarioId = isset($row['firmado_por_usuario_id']) ? intval($row['firmado_por_usuario_id']) : 0;
if ($firmadoPorUsuarioId > 0) {
    $stmt_firmante = $conn->prepare('SELECT nombre, rol, profesion, cargo_firma, colegiatura_tipo, colegiatura_numero, firma_reportes FROM usuarios WHERE id = ? LIMIT 1');
    if ($stmt_firmante) {
        $stmt_firmante->bind_param('i', $firmadoPorUsuarioId);
        $stmt_firmante->execute();
        $firmante_usuario = $stmt_firmante->get_result()->fetch_assoc();
        $stmt_firmante->close();

        if ($firmante_usuario) {
            $rolFirmante = strtolower(trim((string)($firmante_usuario['rol'] ?? '')));
            $firmanteEsValido = in_array($rolFirmante, $rolesFirmantesLaboratorio, true);
            if (!$firmanteEsValido) {
                $firmante_usuario = null;
            }
        }

        if ($firmante_usuario) {
            $nombreUsuario = trim((string)($firmante_usuario['nombre'] ?? ''));
            $cargoUsuario = trim((string)($firmante_usuario['cargo_firma'] ?? ''));
            $profesionUsuario = trim((string)($firmante_usuario['profesion'] ?? ''));
            $colegiaturaTipo = trim((string)($firmante_usuario['colegiatura_tipo'] ?? ''));
            $colegiaturaNumero = trim((string)($firmante_usuario['colegiatura_numero'] ?? ''));
            $firmaUsuario = trim((string)($firmante_usuario['firma_reportes'] ?? ''));

            if ($nombreUsuario !== '') {
                $firmante_nombre = $nombreUsuario;
            }
            if ($cargoUsuario !== '') {
                $firmante_cargo = $cargoUsuario;
            } elseif ($profesionUsuario !== '') {
                $firmante_cargo = $profesionUsuario;
            }

            if ($colegiaturaTipo !== '' || $colegiaturaNumero !== '') {
                $firmante_colegiatura = trim($colegiaturaTipo . ' ' . $colegiaturaNumero);
            }

            if ($firmaUsuario !== '' && preg_match('/^data:image\/(png|jpeg|jpg);base64,/', $firmaUsuario)) {
                $firmante_firma = $firmaUsuario;
            }

            $firmanteUsuarioAplicado = true;
        }
    }
}

if (!$firmanteUsuarioAplicado) {
    $stmt_fallback_firmante = $conn->prepare(
        "SELECT nombre, profesion, cargo_firma, colegiatura_tipo, colegiatura_numero, firma_reportes
         FROM usuarios
         WHERE rol IN ('laboratorista', 'tecnologo', 'tecnólogo')
         ORDER BY
            CASE WHEN firma_reportes IS NOT NULL AND TRIM(firma_reportes) <> '' THEN 0 ELSE 1 END,
            id ASC
         LIMIT 1"
    );
    if ($stmt_fallback_firmante) {
        $stmt_fallback_firmante->execute();
        $fallback_firmante = $stmt_fallback_firmante->get_result()->fetch_assoc();
        $stmt_fallback_firmante->close();

        if ($fallback_firmante) {
            $nombreFallback = trim((string)($fallback_firmante['nombre'] ?? ''));
            $cargoFallback = trim((string)($fallback_firmante['cargo_firma'] ?? ''));
            $profesionFallback = trim((string)($fallback_firmante['profesion'] ?? ''));
            $colegiaturaTipoFallback = trim((string)($fallback_firmante['colegiatura_tipo'] ?? ''));
            $colegiaturaNumeroFallback = trim((string)($fallback_firmante['colegiatura_numero'] ?? ''));
            $firmaFallback = trim((string)($fallback_firmante['firma_reportes'] ?? ''));

            if ($nombreFallback !== '') {
                $firmante_nombre = $nombreFallback;
            }
            if ($cargoFallback !== '') {
                $firmante_cargo = $cargoFallback;
            } elseif ($profesionFallback !== '') {
                $firmante_cargo = $profesionFallback;
            }
            if ($colegiaturaTipoFallback !== '' || $colegiaturaNumeroFallback !== '') {
                $firmante_colegiatura = trim($colegiaturaTipoFallback . ' ' . $colegiaturaNumeroFallback);
            }
            if ($firmaFallback !== '' && preg_match('/^data:image\/(png|jpeg|jpg);base64,/', $firmaFallback)) {
                $firmante_firma = $firmaFallback;
            }
        }
    }
}

if ($firmante_firma === '' && !empty($clinica_config['firma_url'])) {
    $firma_path = __DIR__ . '/' . ltrim($clinica_config['firma_url'], './');
    if (file_exists($firma_path)) {
        $firma_data = base64_encode(file_get_contents($firma_path));
        $firma_ext = strtolower((string)pathinfo($firma_path, PATHINFO_EXTENSION));
        $firma_mime = ($firma_ext === 'jpg' || $firma_ext === 'jpeg') ? 'image/jpeg' : (($firma_ext === 'png') ? 'image/png' : 'image/png');
        $firmante_firma = 'data:' . $firma_mime . ';base64,' . $firma_data;
    }
}
// Datos adicionales de paciente
$paciente_dni = '';
$historia_clinica = '';
$fecha_nacimiento = '';
$sexo = '';
$edad = '';
$edad_unidad = 'años';
$medico_solicitante = '';
$tipo_solicitud = '';

if (!empty($row['orden_id']) || !empty($row['consulta_id'])) {
    $pac_data = null;

    if (!empty($row['orden_id'])) {
        $paciente_sql = "SELECT p.dni, p.historia_clinica, p.fecha_nacimiento, p.sexo, p.edad, p.edad_unidad, p.creado_en,
                                o.consulta_id, c.medico_id,
                                CASE WHEN o.consulta_id IS NOT NULL THEN 'Médico' ELSE 'Particular' END as tipo_solicitud
                         FROM pacientes p
                         INNER JOIN ordenes_laboratorio o ON p.id = o.paciente_id
                         LEFT JOIN consultas c ON o.consulta_id = c.id
                         WHERE o.id = ? LIMIT 1";
        $stmt_pac = $conn->prepare($paciente_sql);
        $stmt_pac->bind_param("i", $row['orden_id']);
        $stmt_pac->execute();
        $pac_data = $stmt_pac->get_result()->fetch_assoc();
        $stmt_pac->close();
    }

    if (!$pac_data && !empty($row['consulta_id'])) {
        $paciente_sql = "SELECT p.dni, p.historia_clinica, p.fecha_nacimiento, p.sexo, p.edad, p.edad_unidad, p.creado_en,
                                c.id as consulta_id, c.medico_id,
                                'Médico' as tipo_solicitud
                         FROM consultas c
                         INNER JOIN pacientes p ON c.paciente_id = p.id
                         WHERE c.id = ? LIMIT 1";
        $stmt_pac = $conn->prepare($paciente_sql);
        $stmt_pac->bind_param("i", $row['consulta_id']);
        $stmt_pac->execute();
        $pac_data = $stmt_pac->get_result()->fetch_assoc();
        $stmt_pac->close();
    }

    if ($pac_data) {
        $paciente_dni = $pac_data['dni'] ?? '';
        $historia_clinica = $pac_data['historia_clinica'] ?? '';
        $fecha_nacimiento = $pac_data['fecha_nacimiento'] ?? '';
        $sexo = $pac_data['sexo'] ?? '';
        $edadResuelta = pdf_resolver_edad_actual(
            $pac_data['fecha_nacimiento'] ?? '',
            $pac_data['edad'] ?? '',
            $pac_data['edad_unidad'] ?? 'años',
            $pac_data['creado_en'] ?? ''
        );
        $edad = $edadResuelta['edad'];
        $edad_unidad = $edadResuelta['edad_unidad'];
        $tipo_solicitud = $pac_data['tipo_solicitud'] ?? '';

        if (!empty($pac_data['medico_id'])) {
            $medico_sql = "SELECT CONCAT(nombre, ' ', apellido) as nombre_completo FROM medicos WHERE id = ? LIMIT 1";
            $stmt_med = $conn->prepare($medico_sql);
            $stmt_med->bind_param("i", $pac_data['medico_id']);
            $stmt_med->execute();
            $med_data = $stmt_med->get_result()->fetch_assoc();
            $stmt_med->close();
            $medico_solicitante = $med_data['nombre_completo'] ?? '';
        }
    }
}

// Resolver logo
$isProduction = (
    (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ||
    (isset($_SERVER['HTTP_HOST']) && strpos($_SERVER['HTTP_HOST'], 'clinica2demayo.com') !== false) ||
    (isset($_SERVER['SERVER_NAME']) && strpos($_SERVER['SERVER_NAME'], 'clinica2demayo.com') !== false) ||
    (isset($_SERVER['HTTP_HOST']) && strpos($_SERVER['HTTP_HOST'], 'hostingersite.com') !== false)
);

$logo_paths = [];
$logo_config_value = '';
$logo_selected_key = '';
$logo_selected_path = '';
$logo_selected_exists = false;
foreach (['logo_laboratorio_url', 'logo_resultados_laboratorio_url', 'logo_resultados_url', 'logo_url'] as $logo_key) {
    if (!empty($clinica_config[$logo_key])) {
        $logo_config_value = (string)$clinica_config[$logo_key];
        $logo_selected_key = $logo_key;
        break;
    }
}

if ($logo_config_value !== '') {
    $logo_paths[] = __DIR__ . '/' . ltrim($logo_config_value, './');
    $logo_paths[] = ltrim($logo_config_value, './');
}
if ($isProduction) {
    $logo_paths[] = 'uploads/logo_1760763858_7b2d4d55a879.png';
    $logo_paths[] = '2demayo.svg';
    $logo_paths[] = __DIR__ . '/uploads/logo_1760763858_7b2d4d55a879.png';
    $logo_paths[] = __DIR__ . '/2demayo.svg';
} else {
    $logo_paths[] = 'public/2demayo.svg';
    $logo_paths[] = '2demayo.svg';
    $logo_paths[] = __DIR__ . '/public/2demayo.svg';
    $logo_paths[] = __DIR__ . '/2demayo.svg';
}

$logo_size_pdf = 130;
foreach (['logo_laboratorio_size_pdf', 'logo_resultados_size_pdf', 'logo_size_pdf'] as $logo_size_key) {
    if (isset($clinica_config[$logo_size_key]) && $clinica_config[$logo_size_key] !== null && $clinica_config[$logo_size_key] !== '') {
        $logo_size_pdf = intval($clinica_config[$logo_size_key]);
        break;
    }
}
if ($logo_size_pdf < 40) $logo_size_pdf = 40;
if ($logo_size_pdf > 260) $logo_size_pdf = 260;
$logo_max_height = intval(round($logo_size_pdf * 0.60));
if ($logo_max_height < 30) $logo_max_height = 30;

$logo_html_header = '<div style="display:block;width:' . $logo_size_pdf . 'px;text-align:center;margin:0;font-size:12px;font-weight:bold;color:#2c3e50;line-height:1.2;">'
    . h($clinica_config['nombre_clinica'] ?? 'Mi Clínica')
    . '</div>';
foreach ($logo_paths as $logo_path) {
    if ($logo_selected_path === '') {
        $logo_selected_path = (string)$logo_path;
    }
    if (!file_exists($logo_path)) continue;
    $logo_selected_path = (string)$logo_path;
    $logo_selected_exists = true;
    $logo_data = base64_encode(file_get_contents($logo_path));
    $logo_ext = strtolower((string)pathinfo($logo_path, PATHINFO_EXTENSION));
    $logo_mime = 'image/png';
    if ($logo_ext === 'svg') $logo_mime = 'image/svg+xml';
    elseif ($logo_ext === 'jpg' || $logo_ext === 'jpeg') $logo_mime = 'image/jpeg';
    elseif ($logo_ext === 'png') $logo_mime = 'image/png';
    $logo_html_header = '<div style="display:block;width:' . $logo_size_pdf . 'px;text-align:center;margin:0;">'
        . '<img src="' . ($logo_ext === 'svg' ? LogoParaPdf::paraPdf('data:image/svg+xml;base64,' . $logo_data) : 'data:' . $logo_mime . ';base64,' . $logo_data) . '" alt="Logo" style="max-height:' . $logo_max_height . 'px;max-width:' . $logo_size_pdf . 'px;display:block;margin:0 auto;">'
        . '</div>';
    break;
}

if ($debugPdfLogo) {
    $pdfLogoDebug = [
        'resultado_id' => intval($row['id'] ?? 0),
        'config_id' => intval($clinica_config['id'] ?? 0),
        'selected_key' => $logo_selected_key,
        'logo_config_value' => $logo_config_value,
        'selected_path' => $logo_selected_path,
        'selected_exists' => $logo_selected_exists ? 1 : 0,
        'is_production_host' => $isProduction ? 1 : 0,
        'host' => (string)($_SERVER['HTTP_HOST'] ?? ''),
    ];
    @error_log('pdf_lab_logo_debug ' . json_encode($pdfLogoDebug, JSON_UNESCAPED_UNICODE));
}

// Construir contenido de resultados
$hayFueraRango = false;
$rowsHtml = '';
$examenesImpresos = 0;

$pdfBoolFlag = function ($raw, bool $default = false): bool {
    if ($raw === null || $raw === '') return $default;
    if (is_bool($raw)) return $raw;
    if (is_numeric($raw)) return intval($raw) === 1;
    $v = strtolower(trim((string)$raw));
    return in_array($v, ['1', 'true', 'si', 'sí', 'yes', 'on'], true);
};

$getParamTokenPdf = function (array $param): string {
    $base = trim((string)($param['codigo_interno'] ?? ''));
    if ($base === '') {
        $base = trim((string)($param['nombre'] ?? ''));
    }
    return normalize_resultado_key_token($base);
};

$fechaRealizacionTs = 0;
$fechaRealizacionRaw = '';

if (!empty($row['validado_en'])) {
    $tsValidado = strtotime((string)$row['validado_en']);
    if ($tsValidado !== false && $tsValidado > 0) {
        $fechaRealizacionTs = max($fechaRealizacionTs, (int)$tsValidado);
    }
}
if (!empty($row['fecha_validacion'])) {
    $tsFechaValid = strtotime((string)$row['fecha_validacion']);
    if ($tsFechaValid !== false && $tsFechaValid > 0) {
        $fechaRealizacionTs = max($fechaRealizacionTs, (int)$tsFechaValid);
    }
}
foreach ($resultados_map as $k => $v) {
    $kk = (string)$k;
    if (strpos($kk, '__param_validado_at__') === false) continue;
    $rawAt = trim((string)$v);
    if ($rawAt === '') continue;
    $tsAt = strtotime($rawAt);
    if ($tsAt === false || $tsAt <= 0) continue;
    if ($tsAt > $fechaRealizacionTs) {
        $fechaRealizacionTs = (int)$tsAt;
    }
}
if ($fechaRealizacionTs > 0) {
    $fechaRealizacionRaw = date('Y-m-d H:i:s', $fechaRealizacionTs);
} else {
    $fechaRealizacionRaw = (string)($row['fecha'] ?? ($orden['fecha'] ?? ''));
}
$fechaRealizacionFmtGlobal = pdf_formatear_fecha_hora_corta($fechaRealizacionRaw);

if (empty($examenes_detalle)) {
    $rowsHtml .= '<tr><td colspan="5" style="padding:8px;"><pre style="margin:0;white-space:pre-wrap;">' . h(json_encode($resultados_map, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) . '</pre></td></tr>';
} else {
    foreach ($examenes_detalle as $exId => $ex) {
        $imprimirExamen = $resultados_map[$exId . '__imprimir_examen'] ?? 1;
        $imprimirExamenNorm = is_string($imprimirExamen) ? strtolower(trim($imprimirExamen)) : $imprimirExamen;
        if (
            $imprimirExamenNorm === 0 ||
            $imprimirExamenNorm === '0' ||
            $imprimirExamenNorm === false ||
            $imprimirExamenNorm === 'false' ||
            $imprimirExamenNorm === 'no'
        ) {
            continue;
        }

        $examPrefix = $exId . '__';
        $examStrictValidation = false;
        $examHasValidatedData = false;
        $examHasNonMetaValue = false;
        foreach ($resultados_map as $rk => $rv) {
            $rks = (string)$rk;
            if (strpos($rks, $examPrefix) !== 0) continue;

            $suffix = substr($rks, strlen($examPrefix));
            if ($suffix === false || $suffix === '') continue;

            if (strpos($suffix, 'param_validado__') === 0) {
                $examStrictValidation = true;
                if ($pdfBoolFlag($rv, false)) {
                    $examHasValidatedData = true;
                }
                continue;
            }

            if (
                strpos($suffix, 'param_validado_at__') === 0
                || strpos($suffix, 'param_validado_por__') === 0
                || strpos($suffix, 'param_imprimir__') === 0
            ) {
                continue;
            }

            if (
                $suffix === 'imprimir_examen'
                || $suffix === 'alarma_activa'
                || $suffix === 'alarma_dias'
                || $suffix === 'seccion_categoria'
                || $suffix === 'seccion_titulo'
                || $suffix === 'seccion_alineacion'
                || $suffix === 'seccion_color_texto'
            ) {
                continue;
            }

            if ($rv !== null && trim((string)$rv) !== '') {
                $examHasNonMetaValue = true;
            }
        }

        $rawExamKey = (string)$exId;
        $rawExamValue = array_key_exists($rawExamKey, $resultados_map) ? $resultados_map[$rawExamKey] : null;
        $examHasRawValue = $rawExamValue !== null && trim((string)$rawExamValue) !== '';
        $examHasContent = $examHasNonMetaValue || $examHasRawValue || $examHasValidatedData;

        // Regla de impresion reforzada:
        // - Si el examen usa validacion por parametro, exigir al menos un parametro validado.
        // - Si no usa validacion estricta, exigir contenido real para evitar secciones vacias.
        if ($examStrictValidation && !$examHasValidatedData) {
            continue;
        }
        if (!$examStrictValidation && !$examHasContent) {
            continue;
        }

        $examFechaIngresoFmt = $fechaRealizacionFmtGlobal;
        $examFechaValidacionTs = 0;
        $examFechaValidacionFmt = '';
        foreach ($resultados_map as $rk => $rv) {
            $rks = (string)$rk;
            if (strpos($rks, $examPrefix . 'param_validado_at__') !== 0) continue;
            $rawAt = trim((string)$rv);
            if ($rawAt === '') continue;
            $token = substr($rks, strlen($examPrefix . 'param_validado_at__'));
            if ($token === false || $token === '') continue;
            $isValidated = true;
            if ($examStrictValidation) {
                $vk = $examPrefix . 'param_validado__' . $token;
                $isValidated = array_key_exists($vk, $resultados_map) ? $pdfBoolFlag($resultados_map[$vk], false) : false;
            }
            if (!$isValidated) continue;
            $ts = strtotime($rawAt);
            if ($ts === false) continue;
            if ($ts > $examFechaValidacionTs) {
                $examFechaValidacionTs = $ts;
            }
        }
        if ($examFechaValidacionTs > 0) {
            $examFechaValidacionFmt = pdf_formatear_fecha_hora_corta(date('Y-m-d H:i:s', $examFechaValidacionTs));
        }
        $examIngresoMostrado = false;
        $examTieneFilas = false;

        $examenesImpresos++;
        $seccionCategoria = trim((string)($resultados_map[$exId . '__seccion_categoria'] ?? ''));
        $seccionTituloManual = trim((string)($resultados_map[$exId . '__seccion_titulo'] ?? ''));
        $seccionAlineacion = strtolower(trim((string)($resultados_map[$exId . '__seccion_alineacion'] ?? 'left')));
        if (!in_array($seccionAlineacion, ['left', 'center', 'right'], true)) {
            $seccionAlineacion = 'left';
        }
        $seccionColorTexto = trim((string)($resultados_map[$exId . '__seccion_color_texto'] ?? '#1f2937'));
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $seccionColorTexto)) {
            $seccionColorTexto = '#1f2937';
        }
        $textoSeccion = $seccionTituloManual !== '' ? $seccionTituloManual : $seccionCategoria;
        $textoSeccion = trim((string)$textoSeccion);
        if ($textoSeccion !== '') {
            $rowsHtml .= '<tr><td colspan="5" style="background:#eef2ff;color:' . h($seccionColorTexto) . ';font-weight:bold;text-align:' . h($seccionAlineacion) . ';padding:5px 7px;border-top:1px solid #d6deea;">' . h($textoSeccion) . '</td></tr>';
        }

        $snapshotNombreExamen = trim((string)($ex['snapshot_nombre'] ?? ''));
        $catalogNombreExamen = trim((string)($ex['nombre'] ?? ''));
        $usarFormatoGenerico = $snapshotNombreExamen !== ''
            && normalize_exam_name_for_pdf($snapshotNombreExamen) !== ''
            && normalize_exam_name_for_pdf($snapshotNombreExamen) !== normalize_exam_name_for_pdf($catalogNombreExamen);

        if ($usarFormatoGenerico) {
            $nombreMostrar = $snapshotNombreExamen;
            $valorResultado = $resolveResultadoValor($resultados_map, $exId, $snapshotNombreExamen, '');
            if ($valorResultado === '') {
                foreach ($resultados_map as $rawKey => $rawValue) {
                    if (strpos((string)$rawKey, $exId . '__') === 0 && $rawValue !== '' && $rawValue !== null) {
                        $valorResultado = $rawValue;
                        break;
                    }
                }
            }

            $rowsHtml .= '<tr>'
                . '<td style="padding:5px 7px;font-weight:bold;">' . h($nombreMostrar) . '</td>'
                . '<td style="padding:5px 7px;text-align:center;color:#9ca3af;">-</td>'
                . '<td style="padding:5px 7px;text-align:center;font-weight:bold;color:#111827;">' . h((string)$valorResultado) . '</td>'
                . '<td style="padding:5px 7px;text-align:center;color:#9ca3af;">-</td>'
                . '<td style="padding:5px 7px;color:#9ca3af;">Valores históricos no disponibles en el catálogo actual</td>'
                . '</tr>';
            continue;
        }

        if (!empty($ex['valores_referenciales'])) {
            foreach ($ex['valores_referenciales'] as $param) {
                $tipo = $param['tipo'] ?? 'Parámetro';
                $tipoNorm = normalize_tipo_parametro_pdf($tipo);
                $nombre_param = $param['nombre'] ?? '';

                if ($tipoNorm === 'titulo' || $tipoNorm === 'subtitulo' || strpos($tipoNorm, 'titulo') === 0) {
                    $titleAlign = strtolower(trim((string)($param['alineacion'] ?? 'left')));
                    if (!in_array($titleAlign, ['left', 'center', 'right'], true)) {
                        $titleAlign = 'left';
                    }
                    $titleColor = trim((string)($param['color_texto'] ?? '#1f2937'));
                    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $titleColor)) {
                        $titleColor = '#1f2937';
                    }
                    $titleBackground = trim((string)($param['color_fondo'] ?? '#edf2f7'));
                    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $titleBackground)) {
                        $titleBackground = '#edf2f7';
                    }
                    $titleWeight = !empty($param['negrita']) ? 'bold' : 'normal';
                    $titleStyle = !empty($param['cursiva']) ? 'italic' : 'normal';

                    $rowsHtml .= '<tr><td colspan="5" style="background:' . h($titleBackground) . ';color:' . h($titleColor) . ';font-weight:' . h($titleWeight) . ';font-style:' . h($titleStyle) . ';text-align:' . h($titleAlign) . ';padding:4px 7px;border-top:1px solid #d6deea;">' . h($nombre_param) . '</td></tr>';
                    $examTieneFilas = true;
                    if (!$examIngresoMostrado && $examFechaIngresoFmt !== '') {
                        $rowsHtml .= '<tr><td colspan="5" style="padding:2px 7px 3px 7px;color:#334155;text-align:right;font-size:9px;">Fecha de realización: ' . h($examFechaIngresoFmt) . '</td></tr>';
                        $examIngresoMostrado = true;
                    }
                    continue;
                }

                if ($tipoNorm === 'textolargo') {
                    $paramToken = $getParamTokenPdf(is_array($param) ? $param : []);
                    $paramValidated = $examStrictValidation ? false : true;
                    if ($paramToken !== '') {
                        $validatedKey = $exId . '__param_validado__' . $paramToken;
                        if (array_key_exists($validatedKey, $resultados_map)) {
                            $paramValidated = $pdfBoolFlag($resultados_map[$validatedKey], false);
                        }
                    }
                    if (!$paramValidated) {
                        continue;
                    }

                    $cellAlign = strtolower(trim((string)($param['alineacion'] ?? 'left')));
                    if (!in_array($cellAlign, ['left', 'center', 'right'], true)) {
                        $cellAlign = 'left';
                    }
                    $cellTextColor = trim((string)($param['color_texto'] ?? '#1f2937'));
                    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $cellTextColor)) {
                        $cellTextColor = '#1f2937';
                    }
                    $cellBackground = trim((string)($param['color_fondo'] ?? '#ffffff'));
                    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $cellBackground)) {
                        $cellBackground = '#ffffff';
                    }
                    $cellWeight = !empty($param['negrita']) ? 'bold' : 'normal';
                    $cellStyle = !empty($param['cursiva']) ? 'italic' : 'normal';
                    $valorTexto = $resolveResultadoValor($resultados_map, $exId, $nombre_param, $param['codigo_interno'] ?? '');
                    if (($valorTexto === '' || $valorTexto === null) && isset($param['texto_por_defecto'])) {
                        $defaultText = trim((string)$param['texto_por_defecto']);
                        if ($defaultText !== '') {
                            $valorTexto = $defaultText;
                        }
                    }
                    $rowsHtml .= '<tr><td colspan="5" style="padding:6px 8px;">'
                        . '<div style="font-weight:' . h($cellWeight) . ';font-style:' . h($cellStyle) . ';text-align:' . h($cellAlign) . ';color:' . h($cellTextColor) . ';background:' . h($cellBackground) . ';padding:6px 7px;border-radius:3px;">'
                        . '<div style="font-weight:' . h($cellWeight) . ';margin-bottom:3px;">' . h($nombre_param) . '</div>'
                        . '<div>' . nl2br(h((string)$valorTexto)) . '</div>'
                        . '</div>'
                        . '</td></tr>';
                    continue;
                }

                $nombre = $param['nombre'] ?? '';
                $metodo = $param['metodologia'] ?? '';
                $unidad = $param['unidad'] ?? '';

                $paramToken = $getParamTokenPdf(is_array($param) ? $param : []);
                $paramValidated = $examStrictValidation ? false : true;
                if ($paramToken !== '') {
                    $validatedKey = $exId . '__param_validado__' . $paramToken;
                    if (array_key_exists($validatedKey, $resultados_map)) {
                        $paramValidated = $pdfBoolFlag($resultados_map[$validatedKey], false);
                    }
                }

                if (!$paramValidated) {
                    continue;
                }

                $valor = $resolveResultadoValor($resultados_map, $exId, $nombre, $param['codigo_interno'] ?? '');
                if (($valor === '' || $valor === null) && !empty($param['formula'])) {
                    $valorCalc = $evalFormulaPdf(
                        (string)$param['formula'],
                        $exId,
                        $resultados_map,
                        is_array($ex['valores_referenciales'] ?? null) ? $ex['valores_referenciales'] : [],
                        $param['decimales'] ?? null
                    );
                    if ($valorCalc !== '') {
                        $valor = $valorCalc;
                    }
                }
                if (($valor === '' || $valor === null) && $tipoNorm === 'campo') {
                    $defaultText = trim((string)($param['texto_por_defecto'] ?? ''));
                    if ($defaultText !== '') {
                        $valor = $defaultText;
                    } elseif (!empty($param['opciones']) && is_array($param['opciones'])) {
                        $defaultOption = '';
                        foreach ($param['opciones'] as $op) {
                            if (!is_array($op)) continue;
                            $candidate = trim((string)($op['valor'] ?? $op['label'] ?? $op['texto'] ?? $op['nombre'] ?? ''));
                            if ($candidate === '') continue;
                            $isDefault = !empty($op['por_defecto']) || !empty($op['default']) || !empty($op['defecto']);
                            if ($isDefault) {
                                $defaultOption = $candidate;
                                break;
                            }
                            if ($defaultOption === '') {
                                $defaultOption = $candidate;
                            }
                        }
                        if ($defaultOption !== '') {
                            $valor = $defaultOption;
                        }
                    }
                }
                $valorNum = $toNullableFloat($valor);

                $edadPaciente = $toNullableFloat($edad);
                $sexoPaciente = $normalizarSexo($sexo);
                $referenciasLista = (!empty($param['referencias']) && is_array($param['referencias'])) ? $param['referencias'] : [];
                $referenciaAplicada = $getReferenciaAplicada($referenciasLista, $sexoPaciente, $edadPaciente);

                $minRef = $referenciaAplicada ? $toNullableFloat($referenciaAplicada['valor_min'] ?? null) : null;
                $maxRef = $referenciaAplicada ? $toNullableFloat($referenciaAplicada['valor_max'] ?? null) : null;

                if ($minRef === null && $maxRef === null && $referenciaAplicada && !empty($referenciaAplicada['valor'])) {
                    $txt = (string)$referenciaAplicada['valor'];
                    // Primero limpiar comas de miles dentro de numeros (X,ddd[,ddd]).
                    $txt = preg_replace_callback(
                        '/-?[1-9]\d{0,2}(?:,\d{3})+(?:\.\d+)?/',
                        function ($m) {
                            return str_replace(',', '', $m[0]);
                        },
                        $txt
                    );
                    // Luego convertir comas restantes (decimales) a punto.
                    $txt = str_replace(',', '.', $txt);
                    if (preg_match('/(-?\d+(?:\.\d+)?)\s*(?:-|–|—|a|hasta|entre|y)\s*(-?\d+(?:\.\d+)?)/i', $txt, $mRango)) {
                        $minRef = floatval($mRango[1]);
                        $maxRef = floatval($mRango[2]);
                    }
                }

                $fueraRango = false;
                if ($valor !== '' && $valorNum !== null) {
                    if ($minRef !== null && $valorNum < $minRef) $fueraRango = true;
                    if ($maxRef !== null && $valorNum > $maxRef) $fueraRango = true;
                }

                $valorMostrar = (string)$valor;
                if ($valor !== '' && $valorNum !== null) {
                    if (isset($param['decimales']) && $param['decimales'] !== '' && is_numeric($param['decimales'])) {
                        $valorMostrar = number_format($valorNum, intval($param['decimales']), '.', ',');
                    } elseif (floor($valorNum) == $valorNum) {
                        $valorMostrar = number_format($valorNum, 0, '.', ',');
                    }
                }
                if ($fueraRango && $valorMostrar !== '') {
                    $hayFueraRango = true;
                    $valorMostrar = '* ' . $valorMostrar;
                }

                $cellAlign = strtolower(trim((string)($param['alineacion'] ?? 'left')));
                if (!in_array($cellAlign, ['left', 'center', 'right'], true)) {
                    $cellAlign = 'left';
                }
                $cellTextColor = trim((string)($param['color_texto'] ?? '#111827'));
                if (!preg_match('/^#[0-9a-fA-F]{6}$/', $cellTextColor)) {
                    $cellTextColor = '#111827';
                }
                $cellBackground = trim((string)($param['color_fondo'] ?? '#ffffff'));
                if (!preg_match('/^#[0-9a-fA-F]{6}$/', $cellBackground)) {
                    $cellBackground = '#ffffff';
                }
                $cellWeight = !empty($param['negrita']) ? 'bold' : 'normal';
                $cellStyle = !empty($param['cursiva']) ? 'italic' : 'normal';

                $refs = '';
                if (!empty($param['referencias']) && is_array($param['referencias'])) {
                    $parts = [];
                    foreach ($param['referencias'] as $r) {
                        $descRef = trim((string)($r['desc'] ?? ($r['descripcion'] ?? '')));
                        $valorRef = trim((string)($r['valor'] ?? ''));
                        $valorMinRef = trim((string)($r['valor_min'] ?? ''));
                        $valorMaxRef = trim((string)($r['valor_max'] ?? ''));
                        if ($valorMinRef !== '' && $valorMaxRef !== '') {
                            $refText = h($valorMinRef) . '-' . h($valorMaxRef);
                            if ($descRef !== '') {
                                $refText .= '   ' . h($descRef);
                            }
                            $parts[] = '• ' . $refText;
                        } elseif ($valorRef !== '') {
                            $refText = h($valorRef);
                            if ($descRef !== '') {
                                $refText .= '   ' . h($descRef);
                            }
                            $parts[] = '• ' . $refText;
                        } elseif ($descRef !== '') {
                            $parts[] = '• ' . h($descRef);
                        }
                    }
                    $refs = implode('<br>', $parts);
                }

                $refCellHtml = $refs !== '' ? $refs : '&nbsp;';

                if (!$examIngresoMostrado && $examFechaIngresoFmt !== '') {
                    $rowsHtml .= '<tr><td colspan="5" style="padding:2px 7px 3px 7px;color:#334155;text-align:right;font-size:9px;">Fecha de realización: ' . h($examFechaIngresoFmt) . '</td></tr>';
                    $examIngresoMostrado = true;
                }

                $rowsHtml .= '<tr>'
                    . '<td style="padding:5px 7px;font-weight:' . h($cellWeight) . ';font-style:' . h($cellStyle) . ';text-align:' . h($cellAlign) . ';color:' . h($cellTextColor) . ';background:' . h($cellBackground) . ';">' . h($nombre) . '</td>'
                    . '<td style="padding:5px 7px;text-align:center;color:#374151;">' . h($metodo) . '</td>'
                    . '<td style="padding:5px 7px;text-align:center;font-weight:bold;color:#111827;">' . h((string)$valorMostrar) . '</td>'
                    . '<td style="padding:5px 7px;text-align:center;color:#374151;">' . h($unidad) . '</td>'
                    . '<td style="padding:5px 7px;color:#374151;">' . $refCellHtml . '</td>'
                    . '</tr>';
                $examTieneFilas = true;
            }

            if ($examFechaValidacionFmt !== '' && $examTieneFilas) {
                $rowsHtml .= '<tr><td colspan="5" style="padding:2px 7px 4px 7px;color:#334155;text-align:right;font-size:9px;"><strong>Fecha de validación:</strong> ' . h($examFechaValidacionFmt) . '</td></tr>';
            }
        } else {
            $rawKey = (string)$exId;
            if (!$examIngresoMostrado && $examFechaIngresoFmt !== '') {
                $rowsHtml .= '<tr><td colspan="5" style="padding:2px 7px 3px 7px;color:#334155;text-align:right;font-size:9px;">Fecha de realización: ' . h($examFechaIngresoFmt) . '</td></tr>';
                $examIngresoMostrado = true;
            }
            $val = isset($resultados_map[$rawKey]) ? $resultados_map[$rawKey] : null;
            $rowsHtml .= '<tr><td colspan="5" style="padding:6px 8px;">'
                . ($val !== null && $val !== '' ? nl2br(h((string)$val)) : 'No hay resultados registrados para este examen.')
                . '</td></tr>';

            if ($examFechaValidacionFmt !== '') {
                $rowsHtml .= '<tr><td colspan="5" style="padding:2px 7px 4px 7px;color:#334155;text-align:right;font-size:9px;"><strong>Fecha de validación:</strong> ' . h($examFechaValidacionFmt) . '</td></tr>';
            }
        }
    }

    if ($examenesImpresos === 0) {
        $rowsHtml .= '<tr><td colspan="5" style="padding:8px;text-align:center;color:#6b7280;">No hay exámenes con resultados listos para imprimir.</td></tr>';
    }
}

$bodyCss = '<style>
body { font-family: dejavusanscondensed, DejaVu Sans, Arial, sans-serif; font-size: 10px; color: #1f2937; }
.results-title { font-family: Courier, "Courier New", monospace; font-size: 12px; font-weight: bold; letter-spacing: 0.2px; color: #1f2937; margin: 12px 0 6px 0; text-transform: uppercase; text-align: center; }
.results-table { width: 100%; border-collapse: collapse; border: 1px solid #d5dbe1; }
.results-table thead { display: table-header-group; }
.results-table th { font-family: Courier, "Courier New", monospace; background: #eaf0f7; color: #111827; border-bottom: 1px solid #d5dbe1; padding: 5px 7px; font-size: 9.8px; text-align: left; letter-spacing: 0.15px; }
.results-table td { font-family: Courier, "Courier New", monospace; border-bottom: 1px solid #e5e7eb; padding: 4px 7px; font-size: 10px; vertical-align: top; line-height: 1.15; }
.results-table tr { page-break-inside: avoid; }
.results-table tbody tr:nth-child(even) td { background: #fcfdff; }
</style>';

$bodyHtml = '<div class="results-title">Resultados de laboratorio</div><table class="results-table">'
    . '<thead><tr>'
    . '<th style="width:30%;">Examen / Parámetro</th><th style="width:18%;text-align:center;">Metodología</th><th style="width:14%;text-align:center;">Resultado</th><th style="width:12%;text-align:center;">Unidades</th><th style="width:26%;">Valores de Referencia</th>'
    . '</tr></thead><tbody>'
    . $rowsHtml
    . '</tbody></table>';

// Firma HTML
$signatureHtml = '';
$signatureHtml .= '<div style="display:inline-block;min-width:175px;max-width:210px;text-align:center;">';
if (!empty($firmante_firma) && preg_match('/^data:image\/(png|jpeg|jpg);base64,/', $firmante_firma)) {
    $signatureHtml .= '<img src="' . $firmante_firma . '" alt="Firma" style="display:block;max-height:68px;max-width:165px;margin:5px auto -6px auto;">';
}
$signatureHtml .= '<hr style="border:0;border-top:2.2px solid #000;width:172px;margin:0 auto 5px auto;height:0;">';
if ($firmante_nombre !== '') $signatureHtml .= '<div style="font-size:9.2px;font-weight:bold;line-height:1.15;letter-spacing:0.2px;text-transform:uppercase;">' . h($firmante_nombre) . '</div>';
if ($firmante_cargo !== '') $signatureHtml .= '<div style="font-size:8.8px;line-height:1.15;">' . h($firmante_cargo) . '</div>';
if ($firmante_colegiatura !== '') $signatureHtml .= '<div style="font-size:8.8px;line-height:1.15;">' . h($firmante_colegiatura) . '</div>';
$signatureHtml .= '</div>';

// Header mPDF
$headerHtml = '<div style="font-family:dejavusanscondensed, DejaVu Sans, Arial, sans-serif; border-bottom:1px solid #cfd8e3; padding-bottom:4px; margin-bottom:4px;">'
    . '<table width="100%" style="border-collapse:collapse;">'
    . '<tr>'
    . '<td width="45%" style="vertical-align:top;text-align:left;padding-right:0;">' . $logo_html_header . '</td>'
    . '<td width="55%" style="vertical-align:top;text-align:right;font-family:DejaVu Serif, Georgia, serif;">'
    . '<div style="font-family:DejaVu Serif, Georgia, serif;font-size:16px;font-weight:bold;letter-spacing:0.25px;color:#2c3e50;">' . h($clinica_config['nombre_clinica'] ?? 'Laboratorio Clínico') . '</div>'
    . (!empty($clinica_config['direccion']) ? '<div style="font-size:9px;color:#475569;letter-spacing:0.1px;"><span style="font-weight:700;">Dirección:</span> ' . h($clinica_config['direccion']) . '</div>' : '')
    . (!empty($clinica_config['telefono']) ? '<div style="font-size:9px;color:#475569;letter-spacing:0.1px;"><span style="font-weight:700;">Teléfono:</span> ' . h($clinica_config['telefono']) . '</div>' : '')
    . (!empty($clinica_config['email']) ? '<div style="font-size:9px;color:#475569;letter-spacing:0.1px;"><span style="font-weight:700;">Email:</span> ' . h($clinica_config['email']) . '</div>' : '')
    . '</td></tr></table>'
    . '</div>'
    . '<div style="background:#f7fafc; padding:6px 9px; border:1px solid #d7dee8; border-radius:4px; font-size:10.8px;">'
    . '<table width="100%" style="border-collapse:collapse;"><tr>'
    . '<td width="50%" style="vertical-align:top;line-height:1.18;font-size:10.8px;">'
    . '<div style="font-size:10.8px;"><span style="font-weight:600;">Paciente:</span> ' . h($paciente_nombre) . '</div>'
    . ($paciente_dni ? '<div style="font-size:10.8px;"><span style="font-weight:600;">DNI:</span> ' . h($paciente_dni) . '</div>' : '')
    . ($historia_clinica ? '<div style="font-size:10.8px;"><span style="font-weight:600;">Historia Clínica:</span> ' . h($historia_clinica) . '</div>' : '')
    . '<div style="font-size:10.8px;"><span style="font-weight:600;">Edad:</span> ' . h(($edad !== '' && $edad !== null) ? ($edad . ' ' . $edad_unidad) : 'N/A') . '</div>'
    . '</td>'
    . '<td width="50%" style="vertical-align:top;line-height:1.17;font-size:10.8px;">'
    . ($sexo ? '<div style="font-size:10.8px;"><span style="font-weight:600;">Sexo:</span> ' . h($sexo) . '</div>' : '')
    . ($fecha_nacimiento ? '<div style="font-size:10.8px;"><span style="font-weight:600;">Fecha Nac.:</span> ' . h($fecha_nacimiento) . '</div>' : '')
    . '<div style="font-size:10.8px;"><span style="font-weight:600;">Fecha Examen:</span> ' . h($fechaRealizacionFmtGlobal !== '' ? $fechaRealizacionFmtGlobal : (string)($row['fecha'] ?? '')) . '</div>'
    . ($tipo_solicitud ? '<div style="font-size:10.8px;"><span style="font-weight:600;">Referencia:</span> ' . h($tipo_solicitud) . '</div>' : '')
    . (($tipo_solicitud === 'Médico' && $medico_solicitante) ? '<div style="font-size:10.8px;"><span style="font-weight:600;">Médico:</span> ' . h($medico_solicitante) . '</div>' : '')
    . '</td></tr></table>'
    . '</div>';

// Footer mPDF
$footerLeftHtml = '';
$footerLeftLineStyle = 'font-size:10.2px;line-height:1.2;color:#334155;';
$horarioRaw = trim((string)($clinica_config['horario_atencion'] ?? ''));
if ($horarioRaw !== '') {
    $footerLeftHtml .= '<div style="' . $footerLeftLineStyle . '"><strong>Horario de Atención:</strong></div>';
    foreach (preg_split('/\r\n|\r|\n/', $horarioRaw) as $lineaHorario) {
        $lineaHorario = trim((string)$lineaHorario);
        if ($lineaHorario !== '') $footerLeftHtml .= '<div style="' . $footerLeftLineStyle . '">' . h($lineaHorario) . '</div>';
    }
}
$websiteRaw = trim((string)($clinica_config['website'] ?? ''));
if ($websiteRaw !== '') $footerLeftHtml .= '<div style="' . $footerLeftLineStyle . '"><strong>Website:</strong> ' . h($websiteRaw) . '</div>';
if ($hayFueraRango) $footerLeftHtml .= '<div style="' . $footerLeftLineStyle . '">* El asterisco indica resultado fuera del rango de referencia.</div>';

$footerHtml = '<div style="font-family:dejavusanscondensed, DejaVu Sans, Arial, sans-serif;font-size:8.6px;color:#4b5563;">'
    . '<table width="100%" style="border-collapse:collapse;">'
    . '<tr>'
    . '<td width="72%" style="height:92px;">&nbsp;</td>'
    . '<td width="28%" style="height:92px;text-align:center;vertical-align:top;"><div style="padding-top:26px;">' . $signatureHtml . '</div></td>'
    . '</tr>'
    . '</table>'
    . '<div style="border-top:1px solid #d1d9e4; margin-top:2px; padding-top:6px;"></div>'
    . '<table width="100%" style="border-collapse:collapse;">'
    . '<tr>'
    . '<td width="72%" style="vertical-align:top;line-height:1.12;">' . $footerLeftHtml . '</td>'
    . '<td width="28%" style="vertical-align:top;">&nbsp;</td>'
    . '</tr>'
    . '</table>'
    . '<div style="margin-top:1px;text-align:right;font-size:7.6px;color:#6b7280;">Página {PAGENO} de {nbpg}</div>'
    . '</div>';

// Intentar generar PDF con mPDF
$autoloadCandidates = [
    __DIR__ . '/vendor/autoload.php',
    dirname(__DIR__) . '/base-php/vendor/autoload.php'
];
foreach ($autoloadCandidates as $autoloadFile) {
    if (file_exists($autoloadFile)) require_once $autoloadFile;
}

// Format: resultados_laboratorio_[nombre_paciente]_[fecha_descarga].pdf
// Example: resultados_laboratorio_Juan_Perez_02-04-2026.pdf
$descarga_fecha = date('d-m-Y');
$filename = 'resultados_laboratorio_' . ($paciente_nombre ? preg_replace('/[^a-zA-Z0-9]/', '_', $paciente_nombre) . '_' : '') . $descarga_fecha . '.pdf';

// Evita fallos de mPDF con reportes grandes (PCRE backtracking/recursion limits).
@ini_set('pcre.backtrack_limit', '10000000');
@ini_set('pcre.recursion_limit', '10000000');

$mpdfTempDir = __DIR__ . '/tmp/mpdf';
if (!is_dir($mpdfTempDir)) {
    @mkdir($mpdfTempDir, 0775, true);
}

if (class_exists('\Mpdf\Mpdf')) {
    try {
        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'default_font' => 'dejavusanscondensed',
            'margin_left' => 8,
            'margin_right' => 8,
            'margin_top' => 64,
            'margin_bottom' => 54,
            'tempDir' => $mpdfTempDir,
        ]);

        $mpdf->SetHTMLHeader($headerHtml);
        $mpdf->SetHTMLFooter($footerHtml);
        $mpdf->WriteHTML($bodyCss, \Mpdf\HTMLParserMode::HEADER_CSS);
        $mpdf->WriteHTML($bodyHtml, \Mpdf\HTMLParserMode::HTML_BODY);

        $pdfOutput = $mpdf->Output('', 'S');
        if (ob_get_length()) { @ob_end_clean(); }
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfOutput));
        header('Cache-Control: private, max-age=0, must-revalidate');
        header('Pragma: public');
        echo $pdfOutput;
        flush();
        exit;
    } catch (Exception $e) {
        $logDir = __DIR__ . '/tmp';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }
        @file_put_contents($logDir . '/mpdf_error.log', date('Y-m-d H:i:s') . ' First mPDF error: ' . $e->getMessage() . PHP_EOL, FILE_APPEND);

        // Segundo intento con configuración mínima para evitar fallback HTML por errores de layout/fuente.
        try {
            $mpdf = new \Mpdf\Mpdf([
                'mode' => 'utf-8',
                'format' => 'A4',
                'tempDir' => $mpdfTempDir,
            ]);

            $mpdf->SetHTMLHeader($headerHtml);
            $mpdf->SetHTMLFooter($footerHtml);
            $mpdf->WriteHTML($bodyCss, \Mpdf\HTMLParserMode::HEADER_CSS);
            $mpdf->WriteHTML($bodyHtml, \Mpdf\HTMLParserMode::HTML_BODY);

            $pdfOutput = $mpdf->Output('', 'S');
            if (ob_get_length()) { @ob_end_clean(); }
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Content-Length: ' . strlen($pdfOutput));
            header('Cache-Control: private, max-age=0, must-revalidate');
            header('Pragma: public');
            echo $pdfOutput;
            flush();
            exit;
        } catch (Exception $e2) {
            @file_put_contents($logDir . '/mpdf_error.log', date('Y-m-d H:i:s') . ' Second mPDF error: ' . $e2->getMessage() . PHP_EOL, FILE_APPEND);
            // fallback HTML
        }
    }
}

// Fallback: HTML simple
if (ob_get_length()) { @ob_end_clean(); }
header('Content-Type: text/html; charset=utf-8');
$fallbackCss = '<style>
* { box-sizing: border-box; }
body {
    margin: 0;
    background: #eef2f7;
    color: #1f2937;
    font-family: Arial, sans-serif;
}
.report-page {
    width: 210mm;
    min-height: 297mm;
    margin: 12px auto;
    background: #fff;
    box-shadow: 0 0 0 1px #d8e0ea, 0 12px 28px rgba(15, 23, 42, .12);
    padding: 10mm 9mm;
    display: flex;
    flex-direction: column;
}
.report-content { flex: 1 1 auto; }
.report-footer {
    margin-top: auto;
    flex-shrink: 0;
    page-break-inside: avoid;
}
.report-actions {
    width: 210mm;
    margin: 12px auto 0 auto;
    text-align: right;
}
.print-btn {
    border: 0;
    background: #2563eb;
    color: #fff;
    padding: 8px 14px;
    border-radius: 6px;
    font-weight: 600;
    cursor: pointer;
}
.print-btn:hover { background: #1d4ed8; }
@media print {
    @page { size: A4; margin: 8mm; }
    html, body {
        width: 210mm;
        min-height: 297mm;
        margin: 0;
        padding: 0;
        background: #fff;
    }
    .report-actions { display: none; }
    .report-page {
        width: 194mm;
        min-height: 281mm;
        margin: 0;
        padding: 0;
        box-shadow: none;
    }
    .report-content {
        flex: 1 1 auto;
        min-height: 0;
    }
    .report-footer {
        margin-top: auto;
    }
}
</style>';

echo '<!doctype html><html><head><meta charset="utf-8"><title>Resultados</title>' . $fallbackCss . '</head><body>'
    . '<div class="report-actions"><button class="print-btn" onclick="window.print()">Imprimir</button></div>'
    . '<div class="report-page">'
    . '<div class="report-content">' . $headerHtml . $bodyCss . $bodyHtml . '</div>'
    . '<div class="report-footer">' . $footerHtml . '</div>'
    . '</div>'
    . '</body></html>';
exit;
