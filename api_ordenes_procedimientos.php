<?php
require_once __DIR__ . '/init_api.php';
// Este endpoint solo usa mysqli: no abre la segunda conexion (PDO), que duplicaba las conexiones por pagina de la HC.
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/continuidad_clinica_helper.php';

if (!function_exists('op_column_exists')) {
    function op_column_exists(mysqli $conn, $table, $column)
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $stmt = $conn->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
        if (!$stmt) {
            $cache[$key] = false;
            return false;
        }
        $stmt->bind_param('ss', $table, $column);
        $stmt->execute();
        $res = $stmt->get_result();
        $exists = $res && $res->num_rows > 0;
        $stmt->close();
        $cache[$key] = $exists;
        return $exists;
    }
}

if (!function_exists('op_table_exists')) {
    function op_table_exists(mysqli $conn, $table)
    {
        $stmt = $conn->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
        if (!$stmt) return false;
        $stmt->bind_param('s', $table);
        $stmt->execute();
        $res = $stmt->get_result();
        $exists = $res && $res->num_rows > 0;
        $stmt->close();
        return $exists;
    }
}

if (!function_exists('op_resolver_medico_sesion_id')) {
    function op_resolver_medico_sesion_id(): int
    {
        $medicoId = (int)($_SESSION['medico_id'] ?? 0);
        if ($medicoId > 0) {
            return $medicoId;
        }

        if (isset($_SESSION['usuario']) && is_array($_SESSION['usuario'])) {
            $medicoUsuario = (int)($_SESSION['usuario']['medico_id'] ?? 0);
            if ($medicoUsuario > 0) {
                return $medicoUsuario;
            }
        }

        if (isset($_SESSION['medico']) && is_array($_SESSION['medico'])) {
            $medicoSesion = (int)($_SESSION['medico']['id'] ?? 0);
            if ($medicoSesion > 0) {
                return $medicoSesion;
            }
        }

        if (isset($_SESSION['usuario']) && is_array($_SESSION['usuario'])) {
            $rol = strtolower(trim((string)($_SESSION['usuario']['rol'] ?? '')));
            if ($rol === 'medico') {
                $fallback = (int)($_SESSION['usuario']['id'] ?? 0);
                if ($fallback > 0) {
                    return $fallback;
                }
            }
        }

        return 0;
    }
}

if (!function_exists('op_cotizacion_tiene_pagos')) {
    function op_cotizacion_tiene_pagos(mysqli $conn, int $cotizacionId): bool
    {
        if ($cotizacionId <= 0) return false;

        if (op_column_exists($conn, 'cotizaciones', 'total_pagado')) {
            $stmt = $conn->prepare('SELECT COALESCE(total_pagado, 0) AS total_pagado FROM cotizaciones WHERE id = ? LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('i', $cotizacionId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ((float)($row['total_pagado'] ?? 0) > 0.00001) {
                    return true;
                }
            }
        }

        if (!op_table_exists($conn, 'cotizacion_movimientos')) {
            return false;
        }
        if (!op_column_exists($conn, 'cotizacion_movimientos', 'cotizacion_id') || !op_column_exists($conn, 'cotizacion_movimientos', 'monto')) {
            return false;
        }

        $stmtMov = $conn->prepare('SELECT COALESCE(SUM(CASE WHEN monto > 0 THEN monto ELSE 0 END), 0) AS total_abonos FROM cotizacion_movimientos WHERE cotizacion_id = ?');
        if (!$stmtMov) {
            return false;
        }
        $stmtMov->bind_param('i', $cotizacionId);
        $stmtMov->execute();
        $rowMov = $stmtMov->get_result()->fetch_assoc();
        $stmtMov->close();

        return (float)($rowMov['total_abonos'] ?? 0) > 0.00001;
    }
}

if (!function_exists('op_ensure_schema')) {
    function op_ensure_schema(mysqli $conn)
    {
        if (!op_table_exists($conn, 'ordenes_procedimientos')) {
            $conn->query("CREATE TABLE ordenes_procedimientos (
                id INT NOT NULL AUTO_INCREMENT,
                consulta_id INT NOT NULL,
                paciente_id INT DEFAULT NULL,
                procedimientos_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                estado VARCHAR(20) DEFAULT 'pendiente',
                cotizacion_id INT DEFAULT NULL,
                usuario_id INT DEFAULT NULL,
                fecha DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_op_consulta_estado_fecha_id (consulta_id, estado, fecha, id),
                KEY idx_op_paciente_fecha_id (paciente_id, fecha, id),
                KEY idx_op_cotizacion (cotizacion_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        }
    }
}

if (!function_exists('op_normalize_procedimientos_ids')) {
    function op_normalize_procedimientos_ids($raw)
    {
        $out = [];
        foreach ((array)$raw as $it) {
            $id = is_array($it) && isset($it['id']) ? (int)$it['id'] : (int)$it;
            if ($id > 0) $out[] = $id;
        }
        return array_values(array_unique($out));
    }
}

if (!function_exists('op_procedimientos_activos_por_cotizacion')) {
    function op_procedimientos_activos_por_cotizacion(mysqli $conn, array $cotizacionIds, int $consultaId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $cotizacionIds), function ($id) {
            return $id > 0;
        })));
        if (empty($ids) || !op_table_exists($conn, 'cotizaciones_detalle')) {
            return [];
        }

        $hasCotizaciones = op_table_exists($conn, 'cotizaciones');
        $hasCotizacionPadreId = $hasCotizaciones && op_column_exists($conn, 'cotizaciones', 'cotizacion_padre_id');

        $padreCache = [];
        $resolverRaiz = function (int $cotizacionId) use ($conn, &$padreCache, $hasCotizacionPadreId): int {
            if (!$hasCotizacionPadreId) {
                return $cotizacionId;
            }
            $actual = $cotizacionId;
            $guard = 0;
            while ($actual > 0 && $guard < 25) {
                $guard++;
                if (!array_key_exists($actual, $padreCache)) {
                    $stmtPad = $conn->prepare('SELECT cotizacion_padre_id FROM cotizaciones WHERE id = ? LIMIT 1');
                    $padre = 0;
                    if ($stmtPad) {
                        $stmtPad->bind_param('i', $actual);
                        $stmtPad->execute();
                        $rowPad = $stmtPad->get_result()->fetch_assoc();
                        $stmtPad->close();
                        $padre = (int)($rowPad['cotizacion_padre_id'] ?? 0);
                    }
                    $padreCache[$actual] = $padre;
                }
                $padre = (int)($padreCache[$actual] ?? 0);
                if ($padre <= 0) {
                    break;
                }
                $actual = $padre;
            }
            return $actual > 0 ? $actual : $cotizacionId;
        };

        $relacionadasPorSolicitada = [];
        foreach ($ids as $cid) {
            $root = $resolverRaiz($cid);
            $relIds = [$cid => true];
            if ($hasCotizacionPadreId) {
                $stmtRel = $conn->prepare('SELECT id FROM cotizaciones WHERE id = ? OR cotizacion_padre_id = ?');
                if ($stmtRel) {
                    $stmtRel->bind_param('ii', $root, $root);
                    $stmtRel->execute();
                    $resRel = $stmtRel->get_result();
                    while ($rowRel = $resRel->fetch_assoc()) {
                        $rid = (int)($rowRel['id'] ?? 0);
                        if ($rid > 0) {
                            $relIds[$rid] = true;
                        }
                    }
                    $stmtRel->close();
                }
            }
            $relacionadasPorSolicitada[$cid] = array_keys($relIds);
        }

        $idsBusqueda = [];
        foreach ($relacionadasPorSolicitada as $relIds) {
            foreach ((array)$relIds as $rid) {
                $rid = (int)$rid;
                if ($rid > 0) {
                    $idsBusqueda[$rid] = true;
                }
            }
        }
        $idsBusqueda = array_keys($idsBusqueda);
        if (empty($idsBusqueda)) {
            return [];
        }

        $whereEstado = op_column_exists($conn, 'cotizaciones_detalle', 'estado_item')
            ? " AND COALESCE(estado_item, 'activo') <> 'eliminado'"
            : '';
        $hasConsultaId = op_column_exists($conn, 'cotizaciones_detalle', 'consulta_id');
        // Ordenes persistidas pueden tener detalles antiguos sin vinculo; excluir vinculos a otra consulta.
        $whereConsulta = $hasConsultaId ? ' AND (consulta_id = ? OR COALESCE(consulta_id, 0) = 0)' : '';
        $whereCotizacion = $hasCotizaciones
            ? " AND EXISTS (SELECT 1 FROM cotizaciones ct WHERE ct.id = cotizaciones_detalle.cotizacion_id AND LOWER(TRIM(ct.estado)) NOT IN ('anulado', 'anulada'))"
            : '';
        $placeholders = implode(',', array_fill(0, count($idsBusqueda), '?'));
        $sql = "SELECT cotizacion_id, servicio_id
                FROM cotizaciones_detalle
                WHERE LOWER(TRIM(COALESCE(servicio_tipo, ''))) IN ('procedimiento', 'procedimientos')
                  AND cotizacion_id IN ($placeholders)
                  AND servicio_id IS NOT NULL
                  AND servicio_id > 0{$whereEstado}{$whereConsulta}{$whereCotizacion}";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('No se pudo preparar la lectura de procedimientos activos');
        }
        $types = str_repeat('i', count($idsBusqueda));
        $params = $idsBusqueda;
        if ($hasConsultaId) {
            $types .= 'i';
            $params[] = $consultaId;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $activosPorCotizacionDetalle = [];
        foreach ($rows as $row) {
            $cid = (int)($row['cotizacion_id'] ?? 0);
            $sid = (int)($row['servicio_id'] ?? 0);
            if ($cid <= 0 || $sid <= 0) {
                continue;
            }
            if (!isset($activosPorCotizacionDetalle[$cid])) {
                $activosPorCotizacionDetalle[$cid] = [];
            }
            $activosPorCotizacionDetalle[$cid][$sid] = true;
        }

        $map = [];
        foreach ($ids as $cid) {
            $map[$cid] = [];
            $activosDirectos = $activosPorCotizacionDetalle[$cid] ?? [];

            if (!empty($activosDirectos)) {
                foreach ($activosDirectos as $sid => $_ok) {
                    $map[$cid][(int)$sid] = true;
                }
                continue;
            }

            foreach ((array)($relacionadasPorSolicitada[$cid] ?? []) as $rid) {
                $rid = (int)$rid;
                if ($rid <= 0 || !isset($activosPorCotizacionDetalle[$rid])) {
                    continue;
                }
                foreach ($activosPorCotizacionDetalle[$rid] as $sid => $_ok) {
                    $map[$cid][(int)$sid] = true;
                }
            }
        }

        return $map;
    }
}

if (!function_exists('op_fetch_tarifas_procedimientos')) {
    function op_fetch_tarifas_procedimientos(mysqli $conn, array $ids)
    {
        $ids = op_normalize_procedimientos_ids($ids);
        if (empty($ids)) return [];

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "SELECT id, descripcion, precio_particular
                FROM tarifas
                WHERE activo = 1
                  AND LOWER(TRIM(servicio_tipo)) IN ('procedimientos', 'procedimiento')
                  AND id IN ($placeholders)";
        $stmt = $conn->prepare($sql);
        if (!$stmt) return [];
        $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $out = [];
        foreach ($rows as $r) {
            $id = (int)($r['id'] ?? 0);
            if ($id <= 0) continue;
            $out[$id] = [
                'id' => $id,
                'descripcion' => (string)($r['descripcion'] ?? ''),
                'precio' => round((float)($r['precio_particular'] ?? 0), 2),
            ];
        }
        return $out;
    }
}

if (!function_exists('op_recalcular_total_cotizacion')) {
    function op_recalcular_total_cotizacion(mysqli $conn, int $cotizacionId)
    {
        $whereEstado = op_column_exists($conn, 'cotizaciones_detalle', 'estado_item') ? " AND estado_item <> 'eliminado'" : '';
        $stmtTotal = $conn->prepare("SELECT COALESCE(SUM(subtotal),0) AS total FROM cotizaciones_detalle WHERE cotizacion_id = ?{$whereEstado}");
        if (!$stmtTotal) return;
        $stmtTotal->bind_param('i', $cotizacionId);
        $stmtTotal->execute();
        $row = $stmtTotal->get_result()->fetch_assoc();
        $stmtTotal->close();

        $total = round((float)($row['total'] ?? 0), 2);

        if (op_column_exists($conn, 'cotizaciones', 'total_pagado') && op_column_exists($conn, 'cotizaciones', 'saldo_pendiente')) {
            $stmtPag = $conn->prepare('SELECT COALESCE(total_pagado, 0) AS total_pagado FROM cotizaciones WHERE id = ? LIMIT 1');
            $pagado = 0.0;
            if ($stmtPag) {
                $stmtPag->bind_param('i', $cotizacionId);
                $stmtPag->execute();
                $rowPag = $stmtPag->get_result()->fetch_assoc();
                $stmtPag->close();
                $pagado = (float)($rowPag['total_pagado'] ?? 0);
            }
            $saldo = max(0.0, round($total - $pagado, 2));
            $estado = $saldo <= 0.00001 ? 'pagado' : ($pagado > 0.00001 ? 'parcial' : 'pendiente');

            $stmtUp = $conn->prepare('UPDATE cotizaciones SET total = ?, saldo_pendiente = ?, estado = ? WHERE id = ?');
            if ($stmtUp) {
                $stmtUp->bind_param('ddsi', $total, $saldo, $estado, $cotizacionId);
                $stmtUp->execute();
                $stmtUp->close();
            }
        } else {
            $stmtUp = $conn->prepare('UPDATE cotizaciones SET total = ? WHERE id = ?');
            if ($stmtUp) {
                $stmtUp->bind_param('di', $total, $cotizacionId);
                $stmtUp->execute();
                $stmtUp->close();
            }
        }
    }
}

if (!function_exists('op_insertar_detalle_procedimiento')) {
    function op_insertar_detalle_procedimiento(mysqli $conn, int $cotizacionId, int $consultaId, int $medicoId, int $usuarioId, array $tarifa)
    {
        $cols = ['cotizacion_id', 'servicio_tipo', 'servicio_id', 'descripcion', 'cantidad', 'precio_unitario', 'subtotal'];
        $vals = ['?', '?', '?', '?', '?', '?', '?'];
        $types = 'isisidd';
        $params = [
            $cotizacionId,
            'procedimiento',
            (int)$tarifa['id'],
            (string)$tarifa['descripcion'],
            1,
            (float)$tarifa['precio'],
            (float)$tarifa['precio'],
        ];

        if (op_column_exists($conn, 'cotizaciones_detalle', 'consulta_id')) {
            $cols[] = 'consulta_id';
            $vals[] = '?';
            $types .= 'i';
            $params[] = $consultaId;
        }
        if (op_column_exists($conn, 'cotizaciones_detalle', 'medico_id') && $medicoId > 0) {
            $cols[] = 'medico_id';
            $vals[] = '?';
            $types .= 'i';
            $params[] = $medicoId;
        }
        if (op_column_exists($conn, 'cotizaciones_detalle', 'estado_item')) {
            $cols[] = 'estado_item';
            $vals[] = '?';
            $types .= 's';
            $params[] = 'activo';
        }
        if (op_column_exists($conn, 'cotizaciones_detalle', 'version_item')) {
            $cols[] = 'version_item';
            $vals[] = '?';
            $types .= 'i';
            $params[] = 1;
        }
        if (op_column_exists($conn, 'cotizaciones_detalle', 'editado_por') && $usuarioId > 0) {
            $cols[] = 'editado_por';
            $vals[] = '?';
            $types .= 'i';
            $params[] = $usuarioId;
        }
        if (op_column_exists($conn, 'cotizaciones_detalle', 'editado_en')) {
            $cols[] = 'editado_en';
            $vals[] = 'NOW()';
        }
        if (op_column_exists($conn, 'cotizaciones_detalle', 'motivo_edicion')) {
            $cols[] = 'motivo_edicion';
            $vals[] = '?';
            $types .= 's';
            $params[] = 'HC_PROCEDIMIENTOS_AUTO';
        }

        $sql = 'INSERT INTO cotizaciones_detalle (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
        $stmt = $conn->prepare($sql);
        if (!$stmt) return false;
        $stmt->bind_param($types, ...$params);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }
}

if (!function_exists('op_crear_cotizacion_procedimientos')) {
    function op_crear_cotizacion_procedimientos(mysqli $conn, int $pacienteId, int $consultaId, int $medicoId, int $usuarioId, array $tarifas)
    {
        $total = 0.0;
        foreach ($tarifas as $t) {
            $total += (float)($t['precio'] ?? 0);
        }

        $obs = 'Procedimientos desde consulta #' . $consultaId;
        $stmt = $conn->prepare("INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, saldo_pendiente, total_pagado, observaciones) VALUES (?, ?, ?, 'pendiente', ?, 0, ?)");
        if (!$stmt) return ['cotizacion_id' => 0, 'numero_comprobante' => null, 'total' => 0];
        $stmt->bind_param('iidds', $pacienteId, $usuarioId, $total, $total, $obs);
        if (!$stmt->execute()) {
            $stmt->close();
            return ['cotizacion_id' => 0, 'numero_comprobante' => null, 'total' => 0];
        }
        $stmt->close();

        $cotizacionId = (int)$conn->insert_id;
        $numero = 'Q' . str_pad((string)$cotizacionId, 6, '0', STR_PAD_LEFT);
        $conn->query("UPDATE cotizaciones SET numero_comprobante = '" . $conn->real_escape_string($numero) . "' WHERE id = $cotizacionId");

        foreach ($tarifas as $tarifa) {
            op_insertar_detalle_procedimiento($conn, $cotizacionId, $consultaId, $medicoId, $usuarioId, $tarifa);
        }

        op_recalcular_total_cotizacion($conn, $cotizacionId);

        return ['cotizacion_id' => $cotizacionId, 'numero_comprobante' => $numero, 'total' => round($total, 2)];
    }
}

if (!function_exists('op_listar_ordenes_por_consulta')) {
    function op_listar_ordenes_por_consulta(mysqli $conn, int $consultaId, bool $filtrarPorMedico = false, int $medicoSesionId = 0, bool $lite = false)
    {
        $medicoInfo = [
            'medico_responsable_id' => 0,
            'medico_responsable_nombre' => '',
            'medico_responsable_apellido' => '',
            'medico_responsable_especialidad' => '',
        ];
        $stmtMedico = $conn->prepare(
            'SELECT m.id AS medico_id, m.nombre, m.apellido, m.especialidad
             FROM consultas c
             LEFT JOIN medicos m ON m.id = c.medico_id
             WHERE c.id = ?
             LIMIT 1'
        );
        if ($stmtMedico) {
            $stmtMedico->bind_param('i', $consultaId);
            $stmtMedico->execute();
            $rowMedico = $stmtMedico->get_result()->fetch_assoc();
            $stmtMedico->close();
            if ($rowMedico) {
                $medicoInfo = [
                    'medico_responsable_id' => (int)($rowMedico['medico_id'] ?? 0),
                    'medico_responsable_nombre' => trim((string)($rowMedico['nombre'] ?? '')),
                    'medico_responsable_apellido' => trim((string)($rowMedico['apellido'] ?? '')),
                    'medico_responsable_especialidad' => trim((string)($rowMedico['especialidad'] ?? '')),
                ];
            }
        }

        $stmt = $conn->prepare('SELECT * FROM ordenes_procedimientos WHERE consulta_id = ? ORDER BY fecha ASC, id ASC');
        if (!$stmt) {
            throw new RuntimeException('No se pudo preparar la lectura de ordenes de procedimientos');
        }
        $stmt->bind_param('i', $consultaId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        // Recuperar adendas por su vinculo clinico explicito, no por parentesco comercial.
        if (op_table_exists($conn, 'cotizaciones_detalle')
            && op_column_exists($conn, 'cotizaciones_detalle', 'consulta_id')) {
            $whereEstadoCd = op_column_exists($conn, 'cotizaciones_detalle', 'estado_item')
                ? " AND COALESCE(cd.estado_item, 'activo') <> 'eliminado'"
                : '';
            $sqlCd = "SELECT cd.cotizacion_id, cd.servicio_id, ct.paciente_id, ct.fecha
                          FROM cotizaciones_detalle cd
                          INNER JOIN cotizaciones ct ON ct.id = cd.cotizacion_id
                          WHERE cd.consulta_id = ?
                            AND LOWER(TRIM(ct.estado)) NOT IN ('anulado', 'anulada')
                            AND COALESCE(cd.servicio_id, 0) > 0
                            AND LOWER(TRIM(COALESCE(cd.servicio_tipo, ''))) IN ('procedimiento', 'procedimientos')
                            {$whereEstadoCd}
                          ORDER BY cd.cotizacion_id ASC, cd.id ASC";
            $stmtCd = $conn->prepare($sqlCd);
            if (!$stmtCd) {
                throw new RuntimeException('No se pudo preparar la recuperacion de procedimientos de la consulta');
            }
            $stmtCd->bind_param('i', $consultaId);
            $stmtCd->execute();
            $rowsCd = $stmtCd->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmtCd->close();

            $sinteticasPorCot = [];
            $metaPorCot = [];
            foreach ($rowsCd as $rowCd) {
                $cotId = (int)($rowCd['cotizacion_id'] ?? 0);
                $servId = (int)($rowCd['servicio_id'] ?? 0);
                if ($cotId <= 0 || $servId <= 0) continue;
                if (!isset($sinteticasPorCot[$cotId])) {
                    $sinteticasPorCot[$cotId] = [];
                }
                $sinteticasPorCot[$cotId][$servId] = true;
                $metaPorCot[$cotId] = $rowCd;
            }

            $procedimientosPersistidosPorCot = [];
            foreach ($rows as $rowExistente) {
                $cotIdExistente = (int)($rowExistente['cotizacion_id'] ?? 0);
                if ($cotIdExistente <= 0) {
                    continue;
                }
                if (!isset($procedimientosPersistidosPorCot[$cotIdExistente])) {
                    $procedimientosPersistidosPorCot[$cotIdExistente] = [];
                }
                $procExistentes = op_normalize_procedimientos_ids(
                    json_decode((string)($rowExistente['procedimientos_json'] ?? '[]'), true) ?: []
                );
                foreach ($procExistentes as $procIdExistente) {
                    $procedimientosPersistidosPorCot[$cotIdExistente][(int)$procIdExistente] = true;
                }
            }

            foreach ($sinteticasPorCot as $cotId => $serviciosMap) {
                $procIdsCotizacion = array_values(array_map('intval', array_keys($serviciosMap)));
                $faltantes = [];
                foreach ($procIdsCotizacion as $procId) {
                    if (!isset($procedimientosPersistidosPorCot[$cotId][(int)$procId])) {
                        $faltantes[] = (int)$procId;
                    }
                }
                if (empty($faltantes)) {
                    continue;
                }

                $rows[] = [
                    'id' => -1 * (int)$cotId,
                    'consulta_id' => $consultaId,
                    'paciente_id' => (int)$metaPorCot[$cotId]['paciente_id'],
                    'procedimientos_json' => json_encode(array_values($faltantes)),
                    'estado' => 'pendiente',
                    'cotizacion_id' => (int)$cotId,
                    'usuario_id' => 0,
                    'fecha' => (string)$metaPorCot[$cotId]['fecha'],
                ];
            }
        }

        $allIds = [];
        $allCotizacionIds = [];
        foreach ($rows as $r) {
            $cotizId = (int)($r['cotizacion_id'] ?? 0);
            if ($cotizId > 0) {
                $allCotizacionIds[] = $cotizId;
            }
            $ids = op_normalize_procedimientos_ids(json_decode((string)($r['procedimientos_json'] ?? '[]'), true) ?: []);
            foreach ($ids as $id) $allIds[] = $id;
        }
        $catalog = op_fetch_tarifas_procedimientos($conn, $allIds);
        $activosPorCotizacion = op_procedimientos_activos_por_cotizacion($conn, $allCotizacionIds, $consultaId);
        $cotizacionIds = [];
        foreach ($rows as $rCot) {
            $cid = (int)($rCot['cotizacion_id'] ?? 0);
            if ($cid > 0) {
                $cotizacionIds[$cid] = true;
            }
        }
        $cotizacionMap = [];
        if (!empty($cotizacionIds)) {
            $idsCot = array_keys($cotizacionIds);
            $phCot = implode(',', array_fill(0, count($idsCot), '?'));
            $stmtCot = $conn->prepare("SELECT id, estado, numero_comprobante, total, saldo_pendiente FROM cotizaciones WHERE id IN ({$phCot})");
            if ($stmtCot) {
                $stmtCot->bind_param(str_repeat('i', count($idsCot)), ...$idsCot);
                $stmtCot->execute();
                $rowsCot = $stmtCot->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmtCot->close();
                foreach ($rowsCot as $rowCot) {
                    $cid = (int)($rowCot['id'] ?? 0);
                    if ($cid <= 0) continue;
                    $cotizacionMap[$cid] = [
                        'estado' => (string)($rowCot['estado'] ?? ''),
                        'numero_comprobante' => (string)($rowCot['numero_comprobante'] ?? ''),
                        'total' => (float)($rowCot['total'] ?? 0),
                        'saldo_pendiente' => (float)($rowCot['saldo_pendiente'] ?? 0),
                    ];
                }
            }
        }

        $filtradas = [];

        foreach ($rows as &$r) {
            $ids = op_normalize_procedimientos_ids(json_decode((string)($r['procedimientos_json'] ?? '[]'), true) ?: []);
            $cotizIdOrden = (int)($r['cotizacion_id'] ?? 0);
            $activosOrden = $cotizIdOrden > 0 ? ($activosPorCotizacion[$cotizIdOrden] ?? null) : null;
            if (is_array($activosOrden)) {
                $ids = array_values(array_filter($ids, function ($id) use ($activosOrden) {
                    $id = (int)$id;
                    return $id > 0 && isset($activosOrden[$id]);
                }));
                if (empty($ids)) {
                    continue;
                }
            }
            $items = [];
            foreach ($ids as $id) {
                if (isset($catalog[$id])) {
                    $items[] = $catalog[$id];
                }
            }
            if ($lite) {
                $filtradas[] = [
                    'id' => (int)($r['id'] ?? 0),
                    'consulta_id' => (int)($r['consulta_id'] ?? 0),
                    'paciente_id' => (int)($r['paciente_id'] ?? 0),
                    'estado' => (string)($r['estado'] ?? ''),
                    'fecha' => (string)($r['fecha'] ?? ''),
                    'cotizacion_id' => (int)($r['cotizacion_id'] ?? 0),
                    'cotizacion' => $cotizacionMap[(int)($r['cotizacion_id'] ?? 0)] ?? null,
                    'procedimientos' => $items,
                    'medico_responsable_id' => $medicoInfo['medico_responsable_id'],
                    'medico_responsable_nombre' => $medicoInfo['medico_responsable_nombre'],
                    'medico_responsable_apellido' => $medicoInfo['medico_responsable_apellido'],
                    'medico_responsable_especialidad' => $medicoInfo['medico_responsable_especialidad'],
                ];
            } else {
                $r['procedimientos'] = $items;
                $r['cotizacion'] = $cotizacionMap[(int)($r['cotizacion_id'] ?? 0)] ?? null;
                $r['medico_responsable_id'] = $medicoInfo['medico_responsable_id'];
                $r['medico_responsable_nombre'] = $medicoInfo['medico_responsable_nombre'];
                $r['medico_responsable_apellido'] = $medicoInfo['medico_responsable_apellido'];
                $r['medico_responsable_especialidad'] = $medicoInfo['medico_responsable_especialidad'];
                $filtradas[] = $r;
            }
        }
        unset($r);

        if ($lite) {
            echo json_encode(['success' => true, 'ordenes' => $filtradas]);
            return;
        }

        echo json_encode(['success' => true, 'ordenes' => $filtradas]);
    }
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$sessionUsuario = $_SESSION['usuario'] ?? null;
$sessionMedico = $_SESSION['medico'] ?? null;
$rolSesion = strtolower(trim((string)($sessionUsuario['rol'] ?? '')));
$medicoSesionId = op_resolver_medico_sesion_id();
$esSesionMedico = ($medicoSesionId > 0) && (
    $rolSesion === 'medico'
    || (int)($_SESSION['medico_id'] ?? 0) > 0
    || (is_array($sessionMedico) && (int)($sessionMedico['id'] ?? 0) > 0)
);
$usuarioIdSesion = (int)($sessionUsuario['id'] ?? 0);

if (!isset($_SESSION['usuario']) && !isset($_SESSION['medico_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'No autenticado']);
    exit;
}

op_ensure_schema($conn);

if ($method === 'GET') {
    $consultaId = isset($_GET['consulta_id']) ? (int)$_GET['consulta_id'] : 0;
    $vista = strtolower(trim((string)($_GET['vista'] ?? '')));
    $isHcFast = ($vista === 'hc_fast');
    if ($consultaId <= 0) {
        echo json_encode(['success' => true, 'ordenes' => []]);
        exit;
    }

    if ($esSesionMedico) {
        if (!continuidad_can_access_consulta($conn, $consultaId, $medicoSesionId, 'read')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'No autorizado para ver esta consulta']);
            exit;
        }
    }

    op_listar_ordenes_por_consulta($conn, $consultaId, $esSesionMedico, $medicoSesionId, $isHcFast);
    exit;
}

if ($method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    $consultaId = isset($data['consulta_id']) ? (int)$data['consulta_id'] : 0;
    $procIds = op_normalize_procedimientos_ids($data['procedimientos'] ?? []);

    if ($consultaId <= 0) {
        echo json_encode(['success' => false, 'error' => 'consulta_id y procedimientos son requeridos']);
        exit;
    }

    if ($esSesionMedico) {
        if (!continuidad_can_access_consulta($conn, $consultaId, $medicoSesionId, 'write')) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'No autorizado para editar esta consulta']);
            exit;
        }
    }

    $stmtConsulta = $conn->prepare('SELECT paciente_id, medico_id FROM consultas WHERE id = ? LIMIT 1');
    if (!$stmtConsulta) {
        echo json_encode(['success' => false, 'error' => 'No se pudo resolver la consulta']);
        exit;
    }
    $stmtConsulta->bind_param('i', $consultaId);
    $stmtConsulta->execute();
    $rowConsulta = $stmtConsulta->get_result()->fetch_assoc();
    $stmtConsulta->close();

    $pacienteId = (int)($rowConsulta['paciente_id'] ?? 0);
    $medicoId = (int)($rowConsulta['medico_id'] ?? 0);
    if ($pacienteId <= 0) {
        echo json_encode(['success' => false, 'error' => 'Consulta sin paciente asociado']);
        exit;
    }

    $conn->begin_transaction();
    try {
        $stmtFind = $conn->prepare("SELECT id, procedimientos_json, cotizacion_id
                                    FROM ordenes_procedimientos
                                    WHERE consulta_id = ? AND LOWER(COALESCE(estado, 'pendiente')) = 'pendiente'
                                    ORDER BY id DESC LIMIT 1 FOR UPDATE");
        if (!$stmtFind) {
            throw new Exception('No se pudo preparar busqueda de orden pendiente');
        }
        $stmtFind->bind_param('i', $consultaId);
        $stmtFind->execute();
        $ordenPendiente = $stmtFind->get_result()->fetch_assoc();
        $stmtFind->close();

        $ordenId = 0;
        $cotizacionId = 0;
        $modo = 'creada';
        $finalIds = $procIds;
        $cotizacionConPagos = false;

        if ($ordenPendiente) {
            $ordenId = (int)($ordenPendiente['id'] ?? 0);
            $cotizacionId = (int)($ordenPendiente['cotizacion_id'] ?? 0);
            $prevIds = op_normalize_procedimientos_ids(json_decode((string)($ordenPendiente['procedimientos_json'] ?? '[]'), true) ?: []);
            $cotizacionConPagos = $cotizacionId > 0 ? op_cotizacion_tiene_pagos($conn, $cotizacionId) : false;

            if ($cotizacionConPagos) {
                $prevMap = [];
                foreach ($prevIds as $pid) {
                    $prevMap[(int)$pid] = true;
                }

                $procedimientosNuevos = [];
                foreach ($procIds as $pid) {
                    $pid = (int)$pid;
                    if ($pid > 0 && !isset($prevMap[$pid])) {
                        $procedimientosNuevos[] = $pid;
                    }
                }
                $procedimientosNuevos = array_values(array_unique($procedimientosNuevos));

                if (empty($procedimientosNuevos)) {
                    $conn->commit();
                    echo json_encode([
                        'success' => true,
                        'modo' => 'sin_cambios',
                        'orden_id' => $ordenId,
                        'cotizacion_id' => $cotizacionId > 0 ? $cotizacionId : null,
                        'numero_comprobante' => null,
                        'total' => 0,
                        'procedimientos_finales' => $prevIds,
                    ]);
                    exit;
                }

                $finalIds = $procedimientosNuevos;
                $jsonFinal = json_encode($finalIds);
                $stmtIns = $conn->prepare('INSERT INTO ordenes_procedimientos (consulta_id, paciente_id, procedimientos_json, estado, usuario_id) VALUES (?, ?, ?, "pendiente", ?)');
                if (!$stmtIns) {
                    throw new Exception('No se pudo preparar insercion de orden adicional');
                }
                $stmtIns->bind_param('iisi', $consultaId, $pacienteId, $jsonFinal, $usuarioIdSesion);
                if (!$stmtIns->execute()) {
                    throw new Exception($stmtIns->error);
                }
                $stmtIns->close();

                $ordenId = (int)$conn->insert_id;
                $cotizacionId = 0;
                $modo = 'creada_adicional';
            } else {

                $cotEditable = true;
                if ($cotizacionId > 0) {
                    $stmtCot = $conn->prepare('SELECT id, estado, numero_comprobante, total FROM cotizaciones WHERE id = ? LIMIT 1 FOR UPDATE');
                    if ($stmtCot) {
                        $stmtCot->bind_param('i', $cotizacionId);
                        $stmtCot->execute();
                        $rowCot = $stmtCot->get_result()->fetch_assoc();
                        $stmtCot->close();
                        if ($rowCot) {
                            $estadoCot = strtolower(trim((string)($rowCot['estado'] ?? 'pendiente')));
                            $cotEditable = in_array($estadoCot, ['pendiente', 'parcial'], true);
                        }
                    }
                }

                $incomingMap = [];
                foreach ($procIds as $pid) {
                    $incomingMap[(int)$pid] = true;
                }

                $removidosSolicitados = [];
                foreach ($prevIds as $pid) {
                    $pid = (int)$pid;
                    if (!isset($incomingMap[$pid])) {
                        $removidosSolicitados[] = $pid;
                    }
                }

                if (!empty($removidosSolicitados) && !$cotEditable) {
                    throw new Exception('No se puede quitar procedimientos porque la cotización ya fue cobrada o cerrada.');
                }

                $finalIds = $procIds;

                if (empty($finalIds)) {
                    if (!$cotEditable) {
                        throw new Exception('No se puede vaciar la solicitud porque la cotización ya no es editable.');
                    }

                    $stmtCancel = $conn->prepare("UPDATE ordenes_procedimientos SET procedimientos_json = '[]', estado = 'cancelado', usuario_id = ? WHERE id = ?");
                    if (!$stmtCancel) {
                        throw new Exception('No se pudo preparar cancelacion de orden');
                    }
                    $stmtCancel->bind_param('ii', $usuarioIdSesion, $ordenId);
                    if (!$stmtCancel->execute()) {
                        throw new Exception($stmtCancel->error);
                    }
                    $stmtCancel->close();

                    if ($cotizacionId > 0) {
                        if (op_cotizacion_tiene_pagos($conn, $cotizacionId)) {
                            throw new Exception('No se puede vaciar la solicitud porque la cotización ya tiene pagos registrados.');
                        }

                        $hasConsulta = op_column_exists($conn, 'cotizaciones_detalle', 'consulta_id');
                        $hasEstadoItem = op_column_exists($conn, 'cotizaciones_detalle', 'estado_item');
                        if ($hasConsulta && $hasEstadoItem) {
                            $stmtDel = $conn->prepare("UPDATE cotizaciones_detalle SET estado_item = 'eliminado' WHERE cotizacion_id = ? AND consulta_id = ? AND LOWER(TRIM(servicio_tipo)) IN ('procedimiento','procedimientos')");
                            $stmtDel->bind_param('ii', $cotizacionId, $consultaId);
                        } elseif ($hasEstadoItem) {
                            $stmtDel = $conn->prepare("UPDATE cotizaciones_detalle SET estado_item = 'eliminado' WHERE cotizacion_id = ? AND LOWER(TRIM(servicio_tipo)) IN ('procedimiento','procedimientos')");
                            $stmtDel->bind_param('i', $cotizacionId);
                        } elseif ($hasConsulta) {
                            $stmtDel = $conn->prepare("DELETE FROM cotizaciones_detalle WHERE cotizacion_id = ? AND consulta_id = ? AND LOWER(TRIM(servicio_tipo)) IN ('procedimiento','procedimientos')");
                            $stmtDel->bind_param('ii', $cotizacionId, $consultaId);
                        } else {
                            $stmtDel = $conn->prepare("DELETE FROM cotizaciones_detalle WHERE cotizacion_id = ? AND LOWER(TRIM(servicio_tipo)) IN ('procedimiento','procedimientos')");
                            $stmtDel->bind_param('i', $cotizacionId);
                        }
                        if ($stmtDel) {
                            $stmtDel->execute();
                            $stmtDel->close();
                        }

                        if (op_column_exists($conn, 'cotizaciones', 'referencia_origen')) {
                            $ref = 'HC consulta #' . $consultaId . ' · Solicitud de procedimientos cancelada';
                            $stmtRef = $conn->prepare("UPDATE cotizaciones SET referencia_origen = CASE WHEN referencia_origen IS NULL OR TRIM(referencia_origen) = '' THEN ? ELSE referencia_origen END WHERE id = ?");
                            if ($stmtRef) {
                                $stmtRef->bind_param('si', $ref, $cotizacionId);
                                $stmtRef->execute();
                                $stmtRef->close();
                            }
                        }

                        if (op_column_exists($conn, 'cotizaciones', 'saldo_pendiente') && op_column_exists($conn, 'cotizaciones', 'total_pagado')) {
                            $stmtAnular = $conn->prepare("UPDATE cotizaciones SET estado = 'anulada', total = 0, saldo_pendiente = 0 WHERE id = ?");
                            if ($stmtAnular) {
                                $stmtAnular->bind_param('i', $cotizacionId);
                                $stmtAnular->execute();
                                $stmtAnular->close();
                            }
                        } else {
                            $stmtAnular = $conn->prepare("UPDATE cotizaciones SET estado = 'anulada', total = 0 WHERE id = ?");
                            if ($stmtAnular) {
                                $stmtAnular->bind_param('i', $cotizacionId);
                                $stmtAnular->execute();
                                $stmtAnular->close();
                            }
                        }
                    }

                    $conn->commit();
                    echo json_encode([
                        'success' => true,
                        'modo' => 'cancelada_por_vacio',
                        'orden_id' => $ordenId,
                        'cotizacion_id' => $cotizacionId > 0 ? $cotizacionId : null,
                        'numero_comprobante' => null,
                        'total' => 0,
                        'procedimientos_finales' => [],
                    ]);
                    exit;
                }

                $jsonFinal = json_encode($finalIds);

                $stmtUp = $conn->prepare('UPDATE ordenes_procedimientos SET procedimientos_json = ?, paciente_id = CASE WHEN paciente_id IS NULL OR paciente_id = 0 THEN ? ELSE paciente_id END, usuario_id = ? WHERE id = ?');
                if (!$stmtUp) {
                    throw new Exception('No se pudo preparar actualizacion de orden');
                }
                $stmtUp->bind_param('siii', $jsonFinal, $pacienteId, $usuarioIdSesion, $ordenId);
                if (!$stmtUp->execute()) {
                    throw new Exception($stmtUp->error);
                }
                $stmtUp->close();
                $modo = 'actualizada';
            }
        } else {
            if (empty($procIds)) {
                throw new Exception('No hay procedimientos válidos para registrar.');
            }
            $jsonFinal = json_encode($finalIds);
            $stmtIns = $conn->prepare('INSERT INTO ordenes_procedimientos (consulta_id, paciente_id, procedimientos_json, estado, usuario_id) VALUES (?, ?, ?, "pendiente", ?)');
            if (!$stmtIns) {
                throw new Exception('No se pudo preparar insercion de orden');
            }
            $stmtIns->bind_param('iisi', $consultaId, $pacienteId, $jsonFinal, $usuarioIdSesion);
            if (!$stmtIns->execute()) {
                throw new Exception($stmtIns->error);
            }
            $stmtIns->close();
            $ordenId = (int)$conn->insert_id;
        }

        $catalogIncoming = op_fetch_tarifas_procedimientos($conn, $procIds);
        if (empty($catalogIncoming)) {
            throw new Exception('No se encontraron tarifas activas para los procedimientos seleccionados');
        }

        $catalogFinal = op_fetch_tarifas_procedimientos($conn, $finalIds);
        if (empty($catalogFinal)) {
            throw new Exception('No hay tarifas activas para consolidar');
        }

        $cotizData = ['cotizacion_id' => null, 'numero_comprobante' => null, 'total' => 0.0];
        $cotEditable = false;

        if ($cotizacionId > 0) {
            $stmtCot = $conn->prepare('SELECT id, estado, numero_comprobante, total FROM cotizaciones WHERE id = ? LIMIT 1 FOR UPDATE');
            if ($stmtCot) {
                $stmtCot->bind_param('i', $cotizacionId);
                $stmtCot->execute();
                $rowCot = $stmtCot->get_result()->fetch_assoc();
                $stmtCot->close();
                if ($rowCot) {
                    $estadoCot = strtolower(trim((string)($rowCot['estado'] ?? 'pendiente')));
                    $cotEditable = in_array($estadoCot, ['pendiente', 'parcial'], true);
                }
            }
        }

        if ($cotizacionId > 0 && $cotEditable) {
            $hasConsulta = op_column_exists($conn, 'cotizaciones_detalle', 'consulta_id');
            if ($hasConsulta) {
                $stmtDel = $conn->prepare("DELETE FROM cotizaciones_detalle WHERE cotizacion_id = ? AND consulta_id = ? AND LOWER(TRIM(servicio_tipo)) IN ('procedimiento','procedimientos')");
                $stmtDel->bind_param('ii', $cotizacionId, $consultaId);
            } else {
                $stmtDel = $conn->prepare("DELETE FROM cotizaciones_detalle WHERE cotizacion_id = ? AND LOWER(TRIM(servicio_tipo)) IN ('procedimiento','procedimientos')");
                $stmtDel->bind_param('i', $cotizacionId);
            }
            if ($stmtDel) {
                $stmtDel->execute();
                $stmtDel->close();
            }

            foreach ($catalogFinal as $tarifa) {
                if (!op_insertar_detalle_procedimiento($conn, $cotizacionId, $consultaId, $medicoId, $usuarioIdSesion, $tarifa)) {
                    throw new Exception('No se pudo insertar detalle de procedimiento');
                }
            }

            op_recalcular_total_cotizacion($conn, $cotizacionId);

            $stmtOut = $conn->prepare('SELECT numero_comprobante, total FROM cotizaciones WHERE id = ? LIMIT 1');
            if ($stmtOut) {
                $stmtOut->bind_param('i', $cotizacionId);
                $stmtOut->execute();
                $rowOut = $stmtOut->get_result()->fetch_assoc();
                $stmtOut->close();
                $cotizData = [
                    'cotizacion_id' => $cotizacionId,
                    'numero_comprobante' => $rowOut['numero_comprobante'] ?? null,
                    'total' => (float)($rowOut['total'] ?? 0),
                ];
            }
        } else {
            $tarifasList = array_values($catalogFinal);
            // Siempre usuario_id = 0 para cotizaciones de procedimientos HC.
            // Esto permite que api_cotizaciones resuelva el nombre del medico
            // via cotizaciones_detalle.consulta_id -> consultas.medico_id -> medicos
            // y lo muestre en la columna "Quien cotizo" y en el dashboard de produccion.
            $cotizData = op_crear_cotizacion_procedimientos($conn, $pacienteId, $consultaId, $medicoId, 0, $tarifasList);
            $newCot = (int)($cotizData['cotizacion_id'] ?? 0);
            if ($newCot > 0) {
                $stmtLink = $conn->prepare('UPDATE ordenes_procedimientos SET cotizacion_id = ? WHERE id = ?');
                if ($stmtLink) {
                    $stmtLink->bind_param('ii', $newCot, $ordenId);
                    $stmtLink->execute();
                    $stmtLink->close();
                }
            }
        }

        $conn->commit();
        echo json_encode([
            'success' => true,
            'modo' => $modo,
            'orden_id' => $ordenId,
            'cotizacion_id' => $cotizData['cotizacion_id'],
            'numero_comprobante' => $cotizData['numero_comprobante'],
            'total' => $cotizData['total'],
            'procedimientos_finales' => $finalIds,
        ]);
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('api_ordenes_procedimientos.php error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

echo json_encode(['success' => false, 'error' => 'Metodo no soportado']);
