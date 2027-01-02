<?php
require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/auth_check.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';

if (!function_exists('parse_datetime_safe')) {
    function parse_datetime_safe($value)
    {
        if (!$value || !is_string($value)) {
            return null;
        }
        $ts = strtotime($value);
        if ($ts === false) {
            return null;
        }
        return $ts;
    }
}

if (!function_exists('pick_alarm_base_ts')) {
    function pick_alarm_base_ts($resultadoRow, $ordenFecha)
    {
        if (is_array($resultadoRow)) {
            $candidateFields = ['fecha', 'fecha_resultado', 'updated_at', 'created_at'];
            foreach ($candidateFields as $field) {
                if (isset($resultadoRow[$field])) {
                    $ts = parse_datetime_safe($resultadoRow[$field]);
                    if ($ts !== null) {
                        return $ts;
                    }
                }
            }
        }
        return parse_datetime_safe($ordenFecha);
    }
}

if (!function_exists('calculate_alarm_summary')) {
    function calculate_alarm_summary($resultadosJson, $examenesIds, $baseTs)
    {
        $summary = [
            'alarmas_activas' => 0,
            'alarmas_vencidas' => 0,
            'alarmas_vencidas_detalle' => [],
            'alerta_estado' => 'sin_alarma',
            'alerta_vencido' => 0,
            'alerta_por_vencer' => 0,
            'alerta_en_tiempo' => 0,
            'alerta_total' => 0
        ];

        if (!is_array($resultadosJson) || !is_array($examenesIds) || empty($examenesIds) || !$baseTs) {
            return $summary;
        }

        $now = time();
        foreach ($examenesIds as $examIdRaw) {
            $examId = intval($examIdRaw);
            if ($examId <= 0) {
                continue;
            }

            $activeKey = $examId . '__alarma_activa';
            $daysKey = $examId . '__alarma_dias';

            $isActive = isset($resultadosJson[$activeKey]) && intval($resultadosJson[$activeKey]) === 1;
            if (!$isActive) {
                continue;
            }

            $days = isset($resultadosJson[$daysKey]) ? intval($resultadosJson[$daysKey]) : 0;
            if ($days <= 0) {
                continue;
            }

            $summary['alarmas_activas']++;
            $dueTs = strtotime('+' . $days . ' days', $baseTs);
            $warningStartTs = strtotime('+' . max($days - 1, 0) . ' days', $baseTs);
            if ($dueTs !== false && $now > $dueTs) {
                $summary['alerta_vencido']++;
                $summary['alarmas_vencidas_detalle'][] = [
                    'examen_id' => $examId,
                    'dias' => $days,
                    'fecha_objetivo' => date('Y-m-d H:i:s', $dueTs)
                ];
            } elseif ($dueTs !== false && $warningStartTs !== false && $now <= $dueTs && $now >= $warningStartTs) {
                $summary['alerta_por_vencer']++;
            } elseif ($warningStartTs !== false && $now < $warningStartTs) {
                $summary['alerta_en_tiempo']++;
            } else {
                $summary['alerta_por_vencer']++;
            }
        }

        $summary['alarmas_vencidas'] = $summary['alerta_vencido'];
        $summary['alerta_total'] = $summary['alerta_vencido'] + $summary['alerta_por_vencer'] + $summary['alerta_en_tiempo'];
        if ($summary['alerta_vencido'] > 0) {
            $summary['alerta_estado'] = 'vencido';
        } elseif ($summary['alerta_por_vencer'] > 0) {
            $summary['alerta_estado'] = 'por_vencer';
        } elseif ($summary['alerta_en_tiempo'] > 0) {
            $summary['alerta_estado'] = 'en_tiempo';
        }

        return $summary;
    }
}

if (!function_exists('is_result_value_meaningful')) {
    function is_result_value_meaningful($value)
    {
        if ($value === null) return false;
        if (is_string($value)) return trim($value) !== '';
        if (is_array($value)) return count($value) > 0;
        return true;
    }
}

if (!function_exists('decode_valores_referenciales_any')) {
    function decode_valores_referenciales_any($raw)
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        $value = $raw;
        for ($i = 0; $i < 3; $i++) {
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    break;
                }
                $value = $decoded;
                continue;
            }
            break;
        }

        if (!is_array($value)) {
            return [];
        }

        if (isset($value['nombre']) || isset($value['titulo']) || isset($value['tipo']) || isset($value['referencias'])) {
            return [$value];
        }

        return $value;
    }
}

if (!function_exists('calculate_exam_progress_summary')) {
    function calculate_exam_progress_summary($resultadosJson, $examenesIds, $examenesDetalle = null)
    {
        $resultados = is_array($resultadosJson) ? $resultadosJson : [];
        $examIds = [];
        if (is_array($examenesIds)) {
            foreach ($examenesIds as $item) {
                $examId = is_array($item) && isset($item['id']) ? intval($item['id']) : intval($item);
                if ($examId > 0) {
                    $examIds[] = $examId;
                }
            }
        }
        $examIds = array_values(array_unique($examIds));

        $total = count($examIds);
        if ($total <= 0) {
            return ['total' => $total, 'completos' => 0, 'porcentaje' => 0];
        }

        $detallePorId = [];
        if (is_array($examenesDetalle)) {
            foreach ($examenesDetalle as $detalle) {
                if (is_array($detalle) && isset($detalle['id'])) {
                    $detallePorId[intval($detalle['id'])] = $detalle;
                }
            }
        }

        $analisisTotales = 0;
        $analisisCompletos = 0;
        foreach ($examIds as $examId) {
            $requiredKeys = [];
            $detalle = $detallePorId[$examId] ?? null;
            if (is_array($detalle) && isset($detalle['valores_referenciales']) && is_array($detalle['valores_referenciales'])) {
                foreach ($detalle['valores_referenciales'] as $param) {
                    if (!is_array($param)) continue;
                    $tipo = strtolower(trim((string)($param['tipo'] ?? 'Parámetro')));
                    $nombre = trim((string)($param['nombre'] ?? ''));
                    if ($nombre === '') continue;
                    if ($tipo === '' || $tipo === 'parámetro' || $tipo === 'parametro' || $tipo === 'texto largo' || $tipo === 'campo') {
                        $requiredKeys[] = $examId . '__' . $nombre;
                    }
                }
            }

            if (!empty($requiredKeys)) {
                $allFound = true;
                foreach ($requiredKeys as $requiredKey) {
                    $analisisTotales++;
                    if (array_key_exists($requiredKey, $resultados) && is_result_value_meaningful($resultados[$requiredKey])) {
                        $analisisCompletos++;
                    } else {
                        $allFound = false;
                    }
                }
                // Fallback: if the exact keys weren't found, check bare ID or any "examId__*" prefix.
                // This tolerates saves that used a different key format (e.g. "57" vs "57__Aga y electrolitos").
                if (!$allFound) {
                    $directKey = (string)$examId;
                    $fallbackFound = array_key_exists($directKey, $resultados) && is_result_value_meaningful($resultados[$directKey]);
                    if (!$fallbackFound) {
                        $prefix = $examId . '__';
                        foreach ($resultados as $k => $v) {
                            if (strpos((string)$k, $prefix) === 0 && is_result_value_meaningful($v)) {
                                $fallbackFound = true;
                                break;
                            }
                        }
                    }
                    if ($fallbackFound) {
                        // Count all required keys as complete via fallback
                        foreach ($requiredKeys as $rk) {
                            if (!array_key_exists($rk, $resultados) || !is_result_value_meaningful($resultados[$rk])) {
                                $analisisCompletos++;
                            }
                        }
                    }
                }
            } else {
                // No required keys: check bare ID or any "examId__*" key (handles fallback-named params).
                $analisisTotales++;
                $directKey = (string)$examId;
                $found = array_key_exists($directKey, $resultados) && is_result_value_meaningful($resultados[$directKey]);
                if (!$found) {
                    $prefix = $examId . '__';
                    foreach ($resultados as $k => $v) {
                        if (strpos((string)$k, $prefix) === 0 && is_result_value_meaningful($v)) {
                            $found = true;
                            break;
                        }
                    }
                }
                if ($found) {
                    $analisisCompletos++;
                }
            }
        }

        $porcentaje = $analisisTotales > 0 ? intval(round(($analisisCompletos / $analisisTotales) * 100)) : 0;
        return ['total' => $analisisTotales, 'completos' => $analisisCompletos, 'porcentaje' => $porcentaje];
    }
}

if (!function_exists('ol_column_exists')) {
    function ol_column_exists(mysqli $conn, $table, $column)
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $stmt = $conn->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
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

if (!function_exists('ol_table_exists')) {
    function ol_table_exists(mysqli $conn, $table)
    {
        static $cache = [];
        $key = (string)$table;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $stmt = $conn->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1");
        if (!$stmt) {
            $cache[$key] = false;
            return false;
        }

        $stmt->bind_param('s', $table);
        $stmt->execute();
        $res = $stmt->get_result();
        $exists = $res && $res->num_rows > 0;
        $stmt->close();

        $cache[$key] = $exists;
        return $exists;
    }
}

if (!function_exists('ol_cotizacion_tiene_pagos')) {
    function ol_cotizacion_tiene_pagos(mysqli $conn, int $cotizacionId): bool
    {
        if ($cotizacionId <= 0) {
            return false;
        }

        if (ol_column_exists($conn, 'cotizaciones', 'total_pagado')) {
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

        if (!ol_table_exists($conn, 'cotizacion_movimientos')) {
            return false;
        }
        if (!ol_column_exists($conn, 'cotizacion_movimientos', 'cotizacion_id') || !ol_column_exists($conn, 'cotizacion_movimientos', 'monto')) {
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

if (!function_exists('ol_ensure_write_schema')) {
    function ol_ensure_write_schema(mysqli $conn)
    {
        $migCols = [
            'cotizacion_id' => 'ALTER TABLE ordenes_laboratorio ADD COLUMN cotizacion_id INT DEFAULT NULL',
            'carga_anticipada' => 'ALTER TABLE ordenes_laboratorio ADD COLUMN carga_anticipada TINYINT(1) NOT NULL DEFAULT 0',
            'paciente_id' => 'ALTER TABLE ordenes_laboratorio ADD COLUMN paciente_id INT DEFAULT NULL',
            'historia_clinica_id' => 'ALTER TABLE ordenes_laboratorio ADD COLUMN historia_clinica_id INT DEFAULT NULL',
            // Órdenes pedidas para un paciente hospitalizado (módulo 'hospitalizacion'); todas opcionales.
            'hospitalizacion_id' => 'ALTER TABLE ordenes_laboratorio ADD COLUMN hospitalizacion_id INT DEFAULT NULL',
            'prioridad' => "ALTER TABLE ordenes_laboratorio ADD COLUMN prioridad VARCHAR(10) DEFAULT NULL",
            'diagnostico_presuntivo' => 'ALTER TABLE ordenes_laboratorio ADD COLUMN diagnostico_presuntivo VARCHAR(255) DEFAULT NULL',
            'solicitante_nombre' => 'ALTER TABLE ordenes_laboratorio ADD COLUMN solicitante_nombre VARCHAR(120) DEFAULT NULL',
            'solicitante_colegiatura' => 'ALTER TABLE ordenes_laboratorio ADD COLUMN solicitante_colegiatura VARCHAR(40) DEFAULT NULL',
        ];

        foreach ($migCols as $col => $sql) {
            if (!ol_column_exists($conn, 'ordenes_laboratorio', $col)) {
                $conn->query($sql);
            }
        }

        $idxPaciente = $conn->query("SHOW INDEX FROM ordenes_laboratorio WHERE Key_name = 'idx_ol_paciente_id'");
        if (!$idxPaciente || $idxPaciente->num_rows === 0) {
            $conn->query('ALTER TABLE ordenes_laboratorio ADD INDEX idx_ol_paciente_id (paciente_id)');
        }

        $idxHistoria = $conn->query("SHOW INDEX FROM ordenes_laboratorio WHERE Key_name = 'idx_ol_historia_clinica_id'");
        if (!$idxHistoria || $idxHistoria->num_rows === 0) {
            $conn->query('ALTER TABLE ordenes_laboratorio ADD INDEX idx_ol_historia_clinica_id (historia_clinica_id)');
        }

        if (!ol_column_exists($conn, 'cotizaciones_detalle', 'derivado')) {
            $conn->query("ALTER TABLE cotizaciones_detalle ADD COLUMN derivado TINYINT(1) NOT NULL DEFAULT 0");
        }
        if (!ol_column_exists($conn, 'cotizaciones_detalle', 'tipo_derivacion')) {
            $conn->query("ALTER TABLE cotizaciones_detalle ADD COLUMN tipo_derivacion VARCHAR(50) DEFAULT NULL");
        }
        if (!ol_column_exists($conn, 'cotizaciones_detalle', 'valor_derivacion')) {
            $conn->query("ALTER TABLE cotizaciones_detalle ADD COLUMN valor_derivacion DECIMAL(10,2) DEFAULT NULL");
        }
        if (!ol_column_exists($conn, 'cotizaciones_detalle', 'laboratorio_referencia')) {
            $conn->query("ALTER TABLE cotizaciones_detalle ADD COLUMN laboratorio_referencia VARCHAR(255) DEFAULT NULL");
        }
    }
}

if (!function_exists('ol_log_slow_request')) {
    function ol_log_slow_request($startedAt, $method, $context = '')
    {
        $ms = (microtime(true) - $startedAt) * 1000;
        if ($ms > 400) {
            error_log('api_ordenes_laboratorio.php lento: ' . round($ms, 1) . 'ms | metodo=' . $method . ($context ? ' | ' . $context : ''));
        }
    }
}

if (!function_exists('ol_consulta_requiere_filtro_estricto')) {
    function ol_consulta_requiere_filtro_estricto(mysqli $conn, int $consultaId): bool
    {
        if ($consultaId <= 0) {
            return false;
        }

        $hasHcOrigenId = ol_column_exists($conn, 'consultas', 'hc_origen_id');
        $hasOrigenCreacion = ol_column_exists($conn, 'consultas', 'origen_creacion');
        $hasEsControl = ol_column_exists($conn, 'consultas', 'es_control');
        $hasAgendaContrato = ol_column_exists($conn, 'agenda_contrato', 'consulta_id');

        $selectCols = [];
        if ($hasHcOrigenId) $selectCols[] = 'hc_origen_id';
        if ($hasOrigenCreacion) $selectCols[] = 'origen_creacion';
        if ($hasEsControl) $selectCols[] = 'es_control';

        if (empty($selectCols)) {
            return false;
        }

        $sql = 'SELECT ' . implode(', ', $selectCols) . ' FROM consultas WHERE id = ? LIMIT 1';
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('i', $consultaId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return false;
        }

        $hcOrigenId = $hasHcOrigenId ? intval($row['hc_origen_id'] ?? 0) : 0;
        $origen = $hasOrigenCreacion ? strtolower(trim((string)($row['origen_creacion'] ?? ''))) : '';
        $esControl = $hasEsControl ? intval($row['es_control'] ?? 0) : 0;

        $esConsultaEncadenada =
            $hcOrigenId > 0
            || $esControl === 1
            || in_array($origen, ['hc_proxima', 'contrato_agenda'], true);

        if (!$esConsultaEncadenada) {
            return false;
        }

        $hasAgendaLink = false;
        if ($hasAgendaContrato) {
            $stmtAg = $conn->prepare('SELECT 1 FROM agenda_contrato WHERE consulta_id = ? LIMIT 1');
            if ($stmtAg) {
                $stmtAg->bind_param('i', $consultaId);
                $stmtAg->execute();
                $ag = $stmtAg->get_result()->fetch_assoc();
                $stmtAg->close();
                $hasAgendaLink = (bool)$ag;
                if ($hasAgendaLink) {
                    return true;
                }
            }
        }

        // Si la consulta nace desde cotizador pero está marcada como consumo de contrato,
        // también debe aislarse en modo estricto para evitar cruces por paciente/cotización.
        $hasContratoDetalleLink = false;
        if (ol_column_exists($conn, 'cotizaciones_detalle', 'consulta_id')
            && ol_column_exists($conn, 'cotizaciones_detalle', 'contrato_paciente_id')) {
            $sqlCd = 'SELECT 1 FROM cotizaciones_detalle WHERE consulta_id = ? AND contrato_paciente_id IS NOT NULL AND contrato_paciente_id > 0';
            if (ol_column_exists($conn, 'cotizaciones_detalle', 'estado_item')) {
                $sqlCd .= " AND COALESCE(estado_item, 'activo') <> 'eliminado'";
            }
            $sqlCd .= ' LIMIT 1';
            $stmtCd = $conn->prepare($sqlCd);
            if ($stmtCd) {
                $stmtCd->bind_param('i', $consultaId);
                $stmtCd->execute();
                $cd = $stmtCd->get_result()->fetch_assoc();
                $stmtCd->close();
                $hasContratoDetalleLink = (bool)$cd;
            }
        }

        return $hcOrigenId > 0
            || $esControl === 1
            || $origen === 'hc_proxima'
            || $hasAgendaLink
            || $hasContratoDetalleLink;
    }
}

if (!function_exists('ol_medico_tiene_acceso_consulta')) {
    function ol_medico_tiene_acceso_consulta(mysqli $conn, int $consultaId, int $medicoSesionId, string $mode = 'read'): bool
    {
        $consultaId = (int)$consultaId;
        $medicoSesionId = (int)$medicoSesionId;
        $mode = strtolower(trim($mode));
        if ($consultaId <= 0 || $medicoSesionId <= 0) {
            return false;
        }

        $stmtOwner = $conn->prepare('SELECT medico_id FROM consultas WHERE id = ? LIMIT 1');
        if (!$stmtOwner) {
            return false;
        }
        $stmtOwner->bind_param('i', $consultaId);
        $stmtOwner->execute();
        $ownerConsulta = $stmtOwner->get_result()->fetch_assoc();
        $stmtOwner->close();

        $ownerMedicoId = (int)($ownerConsulta['medico_id'] ?? 0);
        if ($ownerMedicoId <= 0) {
            return false;
        }
        if ($ownerMedicoId === $medicoSesionId) {
            return true;
        }

        if (!ol_column_exists($conn, 'doctor_access_delegations', 'source_doctor_id')
            || !ol_column_exists($conn, 'doctor_access_delegations', 'target_doctor_id')
            || !ol_column_exists($conn, 'doctor_access_delegations', 'status')
            || !ol_column_exists($conn, 'doctor_access_delegations', 'access_type')
            || !ol_column_exists($conn, 'doctor_access_delegations', 'starts_at')
            || !ol_column_exists($conn, 'doctor_access_delegations', 'expires_at')) {
            return false;
        }

        $allowedAccess = ($mode === 'write') ? ['write', 'full'] : ['read', 'write', 'full'];
        $placeholders = implode(', ', array_fill(0, count($allowedAccess), '?'));
        $sql = 'SELECT 1 FROM doctor_access_delegations
                WHERE source_doctor_id = ?
                  AND target_doctor_id = ?
                  AND status = "active"
                  AND starts_at <= NOW()
                  AND expires_at >= NOW()
                  AND access_type IN (' . $placeholders . ')
                LIMIT 1';
        $stmtDel = $conn->prepare($sql);
        if (!$stmtDel) {
            return false;
        }

        $types = 'ii' . str_repeat('s', count($allowedAccess));
        $params = [$ownerMedicoId, $medicoSesionId];
        foreach ($allowedAccess as $acc) {
            $params[] = $acc;
        }

        $stmtDel->bind_param($types, ...$params);
        $stmtDel->execute();
        $rowDel = $stmtDel->get_result()->fetch_assoc();
        $stmtDel->close();

        if ($rowDel) {
            return true;
        }

        // Fallback de continuidad clínica: permitir lectura si el médico de sesión
        // ya atiende al mismo paciente en al menos una consulta.
        // Evita bloqueo al abrir órdenes/resultados desde continuidad.
        if ($mode === 'write') {
            return false;
        }

        $stmtPaciente = $conn->prepare('SELECT paciente_id FROM consultas WHERE id = ? LIMIT 1');
        if (!$stmtPaciente) {
            return false;
        }
        $stmtPaciente->bind_param('i', $consultaId);
        $stmtPaciente->execute();
        $rowPaciente = $stmtPaciente->get_result()->fetch_assoc();
        $stmtPaciente->close();

        $pacienteId = (int)($rowPaciente['paciente_id'] ?? 0);
        if ($pacienteId <= 0) {
            return false;
        }

        $stmtMismoPaciente = $conn->prepare('SELECT 1 FROM consultas WHERE paciente_id = ? AND medico_id = ? LIMIT 1');
        if (!$stmtMismoPaciente) {
            return false;
        }
        $stmtMismoPaciente->bind_param('ii', $pacienteId, $medicoSesionId);
        $stmtMismoPaciente->execute();
        $rowMismoPaciente = $stmtMismoPaciente->get_result()->fetch_assoc();
        $stmtMismoPaciente->close();

        return (bool)$rowMismoPaciente;
    }
}

$method = $_SERVER['REQUEST_METHOD'];
$requestStartedAt = microtime(true);
$sessionUsuario = $_SESSION['usuario'] ?? null;
$sessionMedico = $_SESSION['medico'] ?? null;
$rolSesion = $sessionUsuario['rol'] ?? null;
$medicoSesionId = intval($_SESSION['medico_id'] ?? ($sessionUsuario['medico_id'] ?? ($sessionUsuario['id'] ?? 0)));
$esSesionMedico = ($medicoSesionId > 0) && (
    strtolower(trim((string)$rolSesion)) === 'medico'
    || isset($_SESSION['medico_id'])
    || (is_array($sessionMedico) && intval($sessionMedico['id'] ?? 0) === $medicoSesionId)
);

if (!isset($_SESSION['usuario']) && !isset($_SESSION['medico_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'No autenticado']);
    exit;
}

// ── Helper: crear cotización desde orden médica ───────────────────────────────
if (!function_exists('crearCotizacionDesdeOrden')) {
    function crearCotizacionDesdeOrden(mysqli $conn, int $pacienteId, int $consultaId, array $detalles, int $usuarioId, string $observaciones): array {
        $total = 0.0;
        foreach ($detalles as $d) $total += floatval($d['subtotal']);
        $stmt = $conn->prepare(
            'INSERT INTO cotizaciones (paciente_id, usuario_id, total, estado, saldo_pendiente, total_pagado, observaciones)
             VALUES (?, ?, ?, \'pendiente\', ?, 0, ?)'
        );
        $stmt->bind_param('iidds', $pacienteId, $usuarioId, $total, $total, $observaciones);
        $stmt->execute();
        $cotizacionId = $conn->insert_id;
        $stmt->close();
        $nroComp = 'Q' . str_pad((string)$cotizacionId, 6, '0', STR_PAD_LEFT);
        $conn->query("UPDATE cotizaciones SET numero_comprobante = '$nroComp' WHERE id = $cotizacionId");
        foreach ($detalles as $d) {
            $servTipo  = $conn->real_escape_string($d['servicio_tipo']);
            $servId    = intval($d['servicio_id']);
            $desc      = $conn->real_escape_string($d['descripcion']);
            $cant      = intval($d['cantidad'] ?? 1);
            $pu        = floatval($d['precio_unitario']);
            $sub       = floatval($d['subtotal']);
            $conn->query(
                "INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal, consulta_id)
                 VALUES ($cotizacionId, '$servTipo', $servId, '$desc', $cant, $pu, $sub, $consultaId)"
            );
        }
        return ['cotizacion_id' => $cotizacionId, 'numero_comprobante' => $nroComp, 'total' => $total];
    }
}

if (!function_exists('ol_normalize_examenes_ids')) {
    function ol_normalize_examenes_ids($raw)
    {
        $out = [];
        foreach ((array)$raw as $it) {
            $id = is_array($it) && isset($it['id']) ? intval($it['id']) : intval($it);
            if ($id > 0) {
                $out[] = $id;
            }
        }
        return array_values(array_unique($out));
    }
}

if (!function_exists('ol_mapa_fechas_programadas_laboratorio')) {
    function ol_mapa_fechas_programadas_laboratorio(mysqli $conn, array $cotizacionIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $cotizacionIds), static function ($id) {
            return $id > 0;
        })));
        if (empty($ids) || !ol_table_exists($conn, 'agenda_servicios_cotizacion')) {
            return [];
        }

        $relPorBase = ol_cotizaciones_relacionadas_por_raiz($conn, $ids);
        $idsBusqueda = [];
        foreach ($relPorBase as $baseId => $relIds) {
            foreach ((array)$relIds as $rid) {
                $rid = intval($rid);
                if ($rid > 0) {
                    $idsBusqueda[$rid] = true;
                }
            }
            $baseId = intval($baseId);
            if ($baseId > 0) {
                $idsBusqueda[$baseId] = true;
            }
        }
        $idsBusqueda = array_keys($idsBusqueda);
        if (empty($idsBusqueda)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($idsBusqueda), '?'));
        $sql = 'SELECT a.id AS agenda_id, a.cotizacion_id, a.cotizacion_detalle_id, COALESCE(cd.servicio_id, a.servicio_id, 0) AS servicio_id, a.fecha_programada, a.hora_programada
                FROM agenda_servicios_cotizacion a
                LEFT JOIN cotizaciones_detalle cd ON cd.id = a.cotizacion_detalle_id
                WHERE a.cotizacion_id IN (' . $placeholders . ')
                  AND LOWER(TRIM(COALESCE(a.servicio_tipo, ""))) = "laboratorio"
                  AND a.fecha_programada IS NOT NULL
                  AND LOWER(TRIM(COALESCE(a.estado_evento, ""))) NOT IN ("cancelado","no_asistio","anulada","completado","atendido","espontaneo","pagado")
                ORDER BY a.fecha_programada ASC, a.hora_programada ASC, a.id ASC';
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param(str_repeat('i', count($idsBusqueda)), ...$idsBusqueda);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $slotsByCot = [];
        foreach ($rows as $row) {
            $cotId = intval($row['cotizacion_id'] ?? 0);
            $servId = intval($row['servicio_id'] ?? 0);
            $cotDetalleId = intval($row['cotizacion_detalle_id'] ?? 0);
            $agendaId = intval($row['agenda_id'] ?? 0);
            $fecha = trim((string)($row['fecha_programada'] ?? ''));
            if ($cotId <= 0 || $servId <= 0 || $fecha === '') {
                continue;
            }
            if (!isset($slotsByCot[$cotId])) {
                $slotsByCot[$cotId] = [];
            }
            $slot = [
                'cotizacion_id' => $cotId,
                'cotizacion_detalle_id' => $cotDetalleId > 0 ? $cotDetalleId : null,
                'agenda_id' => $agendaId > 0 ? $agendaId : null,
                'servicio_id' => $servId,
                'fecha' => $fecha,
                'hora' => trim((string)($row['hora_programada'] ?? '')),
            ];
            if ($agendaId > 0) {
                $slotsByCot[$cotId]['agenda:' . $agendaId] = $slot;
            }
            if ($cotDetalleId > 0) {
                $slotsByCot[$cotId]['detalle:' . $cotDetalleId] = $slot;
            }
            if (!isset($slotsByCot[$cotId]['servicio:' . $servId])) {
                $slotsByCot[$cotId]['servicio:' . $servId] = $slot;
            }
        }

        $map = [];
        foreach ($ids as $baseCotId) {
            $baseCotId = intval($baseCotId);
            if ($baseCotId <= 0) {
                continue;
            }
            $relIds = $relPorBase[$baseCotId] ?? [$baseCotId];
            $relIds = array_values(array_unique(array_filter(array_map('intval', (array)$relIds), static function ($id) {
                return $id > 0;
            })));
            $combined = [];
            foreach ($relIds as $relId) {
                if (!isset($slotsByCot[$relId])) {
                    continue;
                }
                foreach ($slotsByCot[$relId] as $k => $slot) {
                    if (!isset($combined[$k])) {
                        $combined[$k] = $slot;
                    }
                }
            }
            $map[$baseCotId] = $combined;
        }
        return $map;
    }
}

if (!function_exists('ol_resolver_fecha_programada_operativa')) {
    function ol_resolver_fecha_programada_operativa(array $row, array $mapFechasPorCotizacion): array
    {
        $cotizacionId = intval($row['cotizacion_id'] ?? 0);
        if ($cotizacionId <= 0 || !isset($mapFechasPorCotizacion[$cotizacionId])) {
            return [
                'fecha' => null,
                'fecha_hora' => null,
                'hora_referencia_visita' => null,
                'origen' => 'fallback_historico',
                'cotizacion_id_agenda' => null,
                'detalle' => [],
                'fallback_historico' => 1,
            ];
        }

        $agendaPorServicio = $mapFechasPorCotizacion[$cotizacionId];
        $rawExam = $row['examenes'] ?? [];
        if (is_array($rawExam)) {
            $decodedExam = $rawExam;
        } else {
            $decodedExam = json_decode((string)$rawExam, true);
        }
        $examIds = ol_normalize_examenes_ids(is_array($decodedExam) ? $decodedExam : []);
        if (empty($examIds)) {
            return [
                'fecha' => null,
                'fecha_hora' => null,
                'hora_referencia_visita' => null,
                'origen' => 'fallback_historico',
                'cotizacion_id_agenda' => null,
                'detalle' => [],
                'fallback_historico' => 1,
            ];
        }

        $metaExamenPorServicio = [];
        if (is_array($decodedExam)) {
            foreach ($decodedExam as $itExam) {
                if (!is_array($itExam)) {
                    continue;
                }
                $sid = intval($itExam['id'] ?? 0);
                if ($sid <= 0 || isset($metaExamenPorServicio[$sid])) {
                    continue;
                }
                $metaExamenPorServicio[$sid] = [
                    'cotizacion_detalle_id' => intval($itExam['cotizacion_detalle_id'] ?? 0),
                    'agenda_id' => intval($itExam['agenda_id'] ?? 0),
                    'orden_id' => intval($itExam['orden_id'] ?? 0),
                ];
            }
        }

        $detalle = [];
        $fechaOperativa = null;
        $fechaHoraOperativa = null;
        foreach ($examIds as $examId) {
            $slot = null;
            $metaExam = $metaExamenPorServicio[$examId] ?? [];
            $agendaIdMeta = intval($metaExam['agenda_id'] ?? 0);
            $cotDetalleIdMeta = intval($metaExam['cotizacion_detalle_id'] ?? 0);
            if ($agendaIdMeta > 0 && isset($agendaPorServicio['agenda:' . $agendaIdMeta])) {
                $slot = $agendaPorServicio['agenda:' . $agendaIdMeta];
            } elseif ($cotDetalleIdMeta > 0 && isset($agendaPorServicio['detalle:' . $cotDetalleIdMeta])) {
                $slot = $agendaPorServicio['detalle:' . $cotDetalleIdMeta];
            } elseif (isset($agendaPorServicio['servicio:' . $examId])) {
                $slot = $agendaPorServicio['servicio:' . $examId];
            } elseif (isset($agendaPorServicio[$examId])) {
                // compatibilidad con mapas antiguos
                $slot = $agendaPorServicio[$examId];
            }
            if ($slot === null) {
                continue;
            }
            if (is_array($slot)) {
                $fecha = trim((string)($slot['fecha'] ?? ''));
                $hora = trim((string)($slot['hora'] ?? ''));
                $cotizacionEncontrada = intval($slot['cotizacion_id'] ?? 0);
            } else {
                $fecha = trim((string)$slot);
                $hora = '';
                $cotizacionEncontrada = 0;
            }
            $horaNorm = $hora !== '' ? $hora : '00:00:00';
            $fechaHora = $fecha !== '' ? ($fecha . ' ' . $horaNorm) : null;
            $origen = $cotizacionEncontrada > 0 && $cotizacionEncontrada !== $cotizacionId ? 'agenda_adenda' : 'agenda';
            $detalle[] = [
                'servicio_id' => $examId,
                'fecha_programada' => $fecha,
                'hora_programada' => $hora,
                'fecha_hora_programada' => $fechaHora,
                'cotizacion_id_agenda' => $cotizacionEncontrada > 0 ? $cotizacionEncontrada : $cotizacionId,
                'origen_fecha' => $origen,
            ];
            if ($fechaOperativa === null) {
                $fechaOperativa = $fecha;
                $fechaHoraOperativa = $fechaHora;
                $origenFechaOperativa = $origen;
                $cotizacionAgendaOperativa = $cotizacionEncontrada > 0 ? $cotizacionEncontrada : $cotizacionId;
                $horaReferenciaVisita = $hora;
            }
        }

        if ($fechaOperativa === null) {
            return [
                'fecha' => null,
                'fecha_hora' => null,
                'hora_referencia_visita' => null,
                'origen' => 'fallback_historico',
                'cotizacion_id_agenda' => null,
                'detalle' => [],
                'fallback_historico' => 1,
            ];
        }

        return [
            'fecha' => $fechaOperativa,
            'fecha_hora' => $fechaHoraOperativa,
            'hora_referencia_visita' => $horaReferenciaVisita ?? null,
            'origen' => $origenFechaOperativa ?? 'agenda',
            'cotizacion_id_agenda' => $cotizacionAgendaOperativa ?? $cotizacionId,
            'detalle' => $detalle,
            'fallback_historico' => 0,
        ];
    }
}

if (!function_exists('ol_is_valid_ymd')) {
    function ol_is_valid_ymd($value): bool
    {
        $value = trim((string)$value);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return false;
        }
        $dt = DateTime::createFromFormat('Y-m-d', $value, new DateTimeZone('America/Lima'));
        return $dt instanceof DateTime && $dt->format('Y-m-d') === $value;
    }
}

if (!function_exists('ol_operational_today_ymd')) {
    function ol_operational_today_ymd(): string
    {
        return (new DateTime('now', new DateTimeZone('America/Lima')))->format('Y-m-d');
    }
}

if (!function_exists('ol_add_days_ymd')) {
    function ol_add_days_ymd(string $baseYmd, int $days): string
    {
        $dt = DateTime::createFromFormat('Y-m-d', $baseYmd, new DateTimeZone('America/Lima'));
        if (!$dt) {
            return $baseYmd;
        }
        if ($days !== 0) {
            $modifier = ($days >= 0 ? '+' : '') . $days . ' day';
            $dt->modify($modifier);
        }
        return $dt->format('Y-m-d');
    }
}

if (!function_exists('ol_resolver_filtro_programacion')) {
    function ol_resolver_filtro_programacion($modoRaw, $fechaDesdeRaw, $fechaHastaRaw, $soloVisiblesPanel = false): array
    {
        $hoy = ol_operational_today_ymd();
        $modo = strtolower(trim((string)$modoRaw));
        $fechaDesde = trim((string)$fechaDesdeRaw);
        $fechaHasta = trim((string)$fechaHastaRaw);

        if (!ol_is_valid_ymd($fechaDesde)) {
            $fechaDesde = '';
        }
        if (!ol_is_valid_ymd($fechaHasta)) {
            $fechaHasta = '';
        }

        if ($modo === '') {
            if ($fechaDesde !== '' || $fechaHasta !== '') {
                $modo = 'rango';
            } elseif ($soloVisiblesPanel) {
                $modo = 'hoy';
            } else {
                $modo = 'todas';
            }
        }

        $desde = null;
        $hasta = null;
        switch ($modo) {
            case 'hoy':
                $desde = $hoy;
                $hasta = $hoy;
                break;
            case 'manana':
                $desde = ol_add_days_ymd($hoy, 1);
                $hasta = $desde;
                break;
            case 'atrasadas':
                $desde = null;
                $hasta = ol_add_days_ymd($hoy, -1);
                break;
            case 'proximos_7':
            case 'proximos7':
                $modo = 'proximos_7';
                $desde = ol_add_days_ymd($hoy, 1);
                $hasta = ol_add_days_ymd($hoy, 7);
                break;
            case 'rango':
                $desde = $fechaDesde !== '' ? $fechaDesde : null;
                $hasta = $fechaHasta !== '' ? $fechaHasta : null;
                break;
            case 'todas':
            default:
                $modo = 'todas';
                $desde = null;
                $hasta = null;
                break;
        }

        if ($desde !== null && $hasta !== null && strcmp($desde, $hasta) > 0) {
            $tmp = $desde;
            $desde = $hasta;
            $hasta = $tmp;
        }

        return [
            'modo' => $modo,
            'hoy' => $hoy,
            'desde' => $desde,
            'hasta' => $hasta,
            'fecha_desde_input' => $fechaDesde,
            'fecha_hasta_input' => $fechaHasta,
        ];
    }
}

if (!function_exists('ol_fecha_operativa_orden')) {
    function ol_fecha_operativa_orden(array $row): ?string
    {
        $fecha = trim((string)($row['fecha_programada_operativa'] ?? ''));
        if (ol_is_valid_ymd($fecha)) {
            return $fecha;
        }

        $fechaHora = trim((string)($row['fecha_programada_operativa_hora'] ?? ''));
        if ($fechaHora !== '' && preg_match('/^(\d{4}-\d{2}-\d{2})[ T]\d{2}:\d{2}(:\d{2})?$/', $fechaHora, $m) && ol_is_valid_ymd($m[1])) {
            return $m[1];
        }

        $historica = trim((string)($row['fecha_historica_orden'] ?? $row['fecha'] ?? ''));
        if ($historica !== '' && preg_match('/^(\d{4}-\d{2}-\d{2})/', $historica, $m2) && ol_is_valid_ymd($m2[1])) {
            return $m2[1];
        }

        return null;
    }
}

if (!function_exists('ol_clasificar_programacion_orden')) {
    function ol_clasificar_programacion_orden(array $row, string $hoy): string
    {
        $fechaOperativa = ol_fecha_operativa_orden($row);
        if ($fechaOperativa === null) {
            return 'sin_fecha';
        }
        if ($fechaOperativa < $hoy) {
            return 'atrasada';
        }
        if ($fechaOperativa > $hoy) {
            return 'futura';
        }
        return 'hoy';
    }
}

if (!function_exists('ol_match_programacion_orden')) {
    function ol_match_programacion_orden(array $row, array $filtro): bool
    {
        $modo = $filtro['modo'] ?? 'todas';
        if ($modo === 'todas') {
            return true;
        }
        $fechaOperativa = ol_fecha_operativa_orden($row);
        if ($fechaOperativa === null) {
            return false;
        }
        $desde = $filtro['desde'] ?? null;
        $hasta = $filtro['hasta'] ?? null;
        if ($desde !== null && $fechaOperativa < $desde) {
            return false;
        }
        if ($hasta !== null && $fechaOperativa > $hasta) {
            return false;
        }
        return true;
    }
}

if (!function_exists('ol_resolver_filtro_estado_reprogramacion')) {
    function ol_resolver_filtro_estado_reprogramacion($raw): string
    {
        $value = strtolower(trim((string)$raw));
        if (in_array($value, ['reprogramadas', 'programadas_originalmente', 'todas'], true)) {
            return $value;
        }
        return 'todas';
    }
}

if (!function_exists('ol_mapa_reprogramaciones_laboratorio')) {
    function ol_mapa_reprogramaciones_laboratorio(mysqli $conn, array $cotizacionIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $cotizacionIds), static function ($id) {
            return $id > 0;
        })));
        if (empty($ids) || !ol_table_exists($conn, 'agenda_reprogramaciones_auditoria')) {
            return [];
        }

        $relPorBase = ol_cotizaciones_relacionadas_por_raiz($conn, $ids);
        $idsBusqueda = [];
        foreach ($relPorBase as $baseId => $relIds) {
            foreach ((array)$relIds as $rid) {
                $rid = intval($rid);
                if ($rid > 0) {
                    $idsBusqueda[$rid] = true;
                }
            }
            $baseId = intval($baseId);
            if ($baseId > 0) {
                $idsBusqueda[$baseId] = true;
            }
        }
        $idsBusqueda = array_keys($idsBusqueda);
        if (empty($idsBusqueda)) {
            return [];
        }

        $ph = implode(',', array_fill(0, count($idsBusqueda), '?'));
        $sql = 'SELECT a.id, a.evento_grupo, a.cotizacion_id, a.servicio_id, a.servicio_tipo,
                       a.fecha_anterior, a.fecha_nueva, a.hora_anterior, a.hora_nueva, a.motivo, a.created_at,
                       a.usuario_id, u.nombre AS usuario_nombre, u.usuario AS usuario_login
                FROM agenda_reprogramaciones_auditoria a
                LEFT JOIN usuarios u ON u.id = a.usuario_id
                WHERE a.cotizacion_id IN (' . $ph . ')
                  AND LOWER(TRIM(COALESCE(a.servicio_tipo, ""))) = "laboratorio"
                ORDER BY a.created_at ASC, a.id ASC';
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param(str_repeat('i', count($idsBusqueda)), ...$idsBusqueda);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $eventosPorCotizacionReal = [];
        foreach ($rows as $row) {
            $cotId = intval($row['cotizacion_id'] ?? 0);
            $servId = intval($row['servicio_id'] ?? 0);
            if ($cotId <= 0 || $servId <= 0) {
                continue;
            }
            if (!isset($eventosPorCotizacionReal[$cotId])) {
                $eventosPorCotizacionReal[$cotId] = [];
            }
            if (!isset($eventosPorCotizacionReal[$cotId][$servId])) {
                $eventosPorCotizacionReal[$cotId][$servId] = [];
            }
            $eventosPorCotizacionReal[$cotId][$servId][] = [
                'id' => intval($row['id'] ?? 0),
                'evento_grupo' => trim((string)($row['evento_grupo'] ?? '')),
                'fecha_anterior' => trim((string)($row['fecha_anterior'] ?? '')),
                'fecha_nueva' => trim((string)($row['fecha_nueva'] ?? '')),
                'hora_anterior' => trim((string)($row['hora_anterior'] ?? '')),
                'hora_nueva' => trim((string)($row['hora_nueva'] ?? '')),
                'motivo' => trim((string)($row['motivo'] ?? '')),
                'created_at' => trim((string)($row['created_at'] ?? '')),
                'usuario_id' => intval($row['usuario_id'] ?? 0),
                'usuario_nombre' => trim((string)($row['usuario_nombre'] ?? '')),
                'usuario_login' => trim((string)($row['usuario_login'] ?? '')),
            ];
        }

        $map = [];
        foreach ($ids as $baseCotId) {
            $baseCotId = intval($baseCotId);
            if ($baseCotId <= 0) {
                continue;
            }
            $map[$baseCotId] = [];
            $relIds = $relPorBase[$baseCotId] ?? [$baseCotId];
            $relIds = array_values(array_unique(array_filter(array_map('intval', (array)$relIds), static function ($id) {
                return $id > 0;
            })));
            foreach ($relIds as $relId) {
                if (!isset($eventosPorCotizacionReal[$relId])) {
                    continue;
                }
                foreach ($eventosPorCotizacionReal[$relId] as $servId => $eventos) {
                    $servId = intval($servId);
                    if ($servId <= 0) {
                        continue;
                    }
                    if (!isset($map[$baseCotId][$servId])) {
                        $map[$baseCotId][$servId] = [];
                    }
                    foreach ((array)$eventos as $entry) {
                        $group = trim((string)($entry['evento_grupo'] ?? ''));
                        $eventKey = $group !== '' ? $group : ('row-' . intval($entry['id'] ?? 0));
                        if (!isset($map[$baseCotId][$servId][$eventKey])) {
                            $map[$baseCotId][$servId][$eventKey] = $entry;
                        }
                    }
                }
            }
            foreach ($map[$baseCotId] as $servId => $eventsByKey) {
                $map[$baseCotId][$servId] = array_values($eventsByKey);
            }
        }
        return $map;
    }
}

if (!function_exists('ol_resolver_reprogramacion_orden')) {
    function ol_resolver_reprogramacion_orden(array $row, array $mapReprogramaciones): array
    {
        $cotId = intval($row['cotizacion_id'] ?? 0);
        if ($cotId <= 0 || !isset($mapReprogramaciones[$cotId])) {
            return [
                'es_reprogramada' => false,
                'cantidad' => 0,
                'ultima' => null,
                'historial' => [],
            ];
        }

        $decodedExam = is_array($row['examenes'] ?? null)
            ? ($row['examenes'] ?? [])
            : json_decode((string)($row['examenes'] ?? '[]'), true);
        $examIds = ol_normalize_examenes_ids(is_array($decodedExam) ? $decodedExam : []);
        if (empty($examIds)) {
            return [
                'es_reprogramada' => false,
                'cantidad' => 0,
                'ultima' => null,
                'historial' => [],
            ];
        }

        $eventosMap = [];
        foreach ($examIds as $servId) {
            if (!isset($mapReprogramaciones[$cotId][$servId])) {
                continue;
            }
            foreach ($mapReprogramaciones[$cotId][$servId] as $entry) {
                $grupo = trim((string)($entry['evento_grupo'] ?? ''));
                $key = $grupo !== '' ? $grupo : ('row-' . intval($entry['id'] ?? 0));
                if (!isset($eventosMap[$key])) {
                    $eventosMap[$key] = $entry;
                }
            }
        }
        if (empty($eventosMap)) {
            return [
                'es_reprogramada' => false,
                'cantidad' => 0,
                'ultima' => null,
                'historial' => [],
            ];
        }

        $eventos = array_values($eventosMap);
        usort($eventos, static function ($a, $b) {
            return strcmp((string)($a['created_at'] ?? ''), (string)($b['created_at'] ?? ''));
        });
        $ultima = end($eventos);
        reset($eventos);
        return [
            'es_reprogramada' => true,
            'cantidad' => count($eventos),
            'ultima' => $ultima ?: null,
            'historial' => $eventos,
        ];
    }
}

if (!function_exists('ol_is_laboratorio_operador_role')) {
    function ol_is_laboratorio_operador_role($rol)
    {
        $role = strtolower(trim((string)$rol));
        return in_array($role, ['laboratorista', 'tecnologo', 'tecnólogo'], true);
    }
}

if (!function_exists('ol_decode_valores_referenciales_snapshot')) {
    function ol_decode_valores_referenciales_snapshot($raw)
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        $value = $raw;
        for ($i = 0; $i < 3; $i++) {
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    break;
                }
                $value = $decoded;
                continue;
            }
            break;
        }

        if (!is_array($value)) {
            return [];
        }

        if (isset($value['nombre']) || isset($value['titulo']) || isset($value['tipo']) || isset($value['referencias'])) {
            return [$value];
        }

        return $value;
    }
}

if (!function_exists('ol_build_examenes_snapshot')) {
    function ol_build_examenes_snapshot(mysqli $conn, array $examenIds)
    {
        $detalles = [];
        $ids = ol_normalize_examenes_ids($examenIds);
        if (empty($ids)) {
            return $detalles;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "SELECT id, nombre, metodologia, condicion_paciente, tiempo_resultado, valores_referenciales, precio_publico FROM examenes_laboratorio WHERE id IN ($placeholders)";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return $detalles;
        }

        $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
        $stmt->execute();
        $res = $stmt->get_result();
        $snapshotPorId = [];
        while ($row = $res->fetch_assoc()) {
            $row['id'] = intval($row['id'] ?? 0);
            $row['valores_referenciales'] = ol_decode_valores_referenciales_snapshot($row['valores_referenciales'] ?? '[]');
            if ($row['id'] > 0) {
                $snapshotPorId[$row['id']] = $row;
            }
        }
        $stmt->close();

        foreach ($ids as $id) {
            if (!isset($snapshotPorId[$id])) {
                continue;
            }

            $examen = $snapshotPorId[$id];
            $precio = floatval($examen['precio_publico'] ?? 0);
            $detalles[] = [
                'id' => $id,
                'nombre' => (string)($examen['nombre'] ?? ''),
                'metodologia' => (string)($examen['metodologia'] ?? ''),
                'condicion_paciente' => (string)($examen['condicion_paciente'] ?? ''),
                'tiempo_resultado' => (string)($examen['tiempo_resultado'] ?? ''),
                'valores_referenciales' => $examen['valores_referenciales'] ?? [],
                'precio_publico' => $precio,
                'servicio_tipo' => 'laboratorio',
                'servicio_id' => $id,
                'descripcion' => (string)($examen['nombre'] ?? ''),
                'cantidad' => 1,
                'precio_unitario' => $precio,
                'subtotal' => $precio,
            ];
        }

        return $detalles;
    }
}

if (!function_exists('ol_build_detalles_laboratorio_cotizacion')) {
    function ol_build_detalles_laboratorio_cotizacion(mysqli $conn, array $examenIds)
    {
        $detalles = [];
        $snapshot = ol_build_examenes_snapshot($conn, $examenIds);

        foreach ($snapshot as $item) {
            $detalles[] = [
                'id' => intval($item['id'] ?? 0),
                'nombre' => (string)($item['nombre'] ?? ''),
                'metodologia' => (string)($item['metodologia'] ?? ''),
                'condicion_paciente' => (string)($item['condicion_paciente'] ?? ''),
                'tiempo_resultado' => (string)($item['tiempo_resultado'] ?? ''),
                'valores_referenciales' => $item['valores_referenciales'] ?? [],
                'precio_publico' => floatval($item['precio_publico'] ?? 0),
                'servicio_tipo' => 'laboratorio',
                'servicio_id' => intval($item['id'] ?? 0),
                'descripcion' => (string)($item['nombre'] ?? ''),
                'cantidad' => 1,
                'precio_unitario' => floatval($item['precio_publico'] ?? 0),
                'subtotal' => floatval($item['precio_publico'] ?? 0),
            ];
        }

        return $detalles;
    }
}

if (!function_exists('ol_refrescar_examen_orden')) {
    function ol_refrescar_examen_orden(mysqli $conn, int $ordenId, int $examenId, int $medicoSesionId = 0): array
    {
        if ($ordenId <= 0 || $examenId <= 0) {
            return ['success' => false, 'error' => 'Faltan datos para actualizar el examen'];
        }

        $stmtOrden = $conn->prepare('SELECT id, consulta_id, examenes FROM ordenes_laboratorio WHERE id = ? LIMIT 1 FOR UPDATE');
        if (!$stmtOrden) {
            return ['success' => false, 'error' => 'No se pudo abrir la orden'];
        }

        $stmtOrden->bind_param('i', $ordenId);
        $stmtOrden->execute();
        $rowOrden = $stmtOrden->get_result()->fetch_assoc();
        $stmtOrden->close();

        if (!$rowOrden) {
            return ['success' => false, 'error' => 'La orden no existe'];
        }

        $consultaIdOrden = intval($rowOrden['consulta_id'] ?? 0);
        if ($consultaIdOrden > 0 && $medicoSesionId > 0 && !ol_medico_tiene_acceso_consulta($conn, $consultaIdOrden, $medicoSesionId, 'write')) {
            return ['success' => false, 'error' => 'No autorizado para actualizar este examen'];
        }

        $examenesRaw = json_decode((string)($rowOrden['examenes'] ?? '[]'), true);
        if (!is_array($examenesRaw)) {
            $examenesRaw = [];
        }

        $indiceObjetivo = null;
        $examenActual = null;
        foreach ($examenesRaw as $idx => $item) {
            $itemId = is_array($item) ? intval($item['id'] ?? 0) : intval($item);
            if ($itemId === $examenId) {
                $indiceObjetivo = $idx;
                $examenActual = $item;
                break;
            }
        }

        if ($indiceObjetivo === null) {
            return ['success' => false, 'error' => 'El examen no pertenece a esta orden'];
        }

        $freshSnapshot = ol_build_detalles_laboratorio_cotizacion($conn, [$examenId]);
        $freshItem = $freshSnapshot[0] ?? null;
        if (!is_array($freshItem) || empty($freshItem)) {
            return ['success' => false, 'error' => 'No se pudo obtener la versión actual del examen'];
        }

        $snapshotData = $freshItem;
        $freshItem['snapshot_json'] = $snapshotData;
        if (is_array($examenActual)) {
            $freshItem = array_merge($examenActual, $freshItem);
        }
        $examenesRaw[$indiceObjetivo] = $freshItem;

        $jsonOrden = json_encode($examenesRaw, JSON_UNESCAPED_UNICODE);
        if ($jsonOrden === false) {
            return ['success' => false, 'error' => 'No se pudo serializar la orden actualizada'];
        }

        $stmtUpOrden = $conn->prepare('UPDATE ordenes_laboratorio SET examenes = ? WHERE id = ?');
        if (!$stmtUpOrden) {
            return ['success' => false, 'error' => 'No se pudo actualizar la orden'];
        }

        $stmtUpOrden->bind_param('si', $jsonOrden, $ordenId);
        if (!$stmtUpOrden->execute()) {
            $error = $stmtUpOrden->error;
            $stmtUpOrden->close();
            return ['success' => false, 'error' => $error ?: 'No se pudo guardar la orden'];
        }
        $stmtUpOrden->close();

        return [
            'success' => true,
            'message' => 'Examen actualizado con la versión actual del catálogo',
            'orden_id' => $ordenId,
            'examen_id' => $examenId,
            'examen' => $freshItem,
        ];
    }
}

if (!function_exists('ol_recalcular_total_cotizacion')) {
    function ol_recalcular_total_cotizacion(mysqli $conn, int $cotizacionId)
    {
        $whereEstado = ol_column_exists($conn, 'cotizaciones_detalle', 'estado_item')
            ? " AND estado_item <> 'eliminado'"
            : '';

        $stmtTotal = $conn->prepare("SELECT COALESCE(SUM(subtotal),0) AS total FROM cotizaciones_detalle WHERE cotizacion_id = ?{$whereEstado}");
        if (!$stmtTotal) {
            return;
        }
        $stmtTotal->bind_param('i', $cotizacionId);
        $stmtTotal->execute();
        $row = $stmtTotal->get_result()->fetch_assoc();
        $stmtTotal->close();
        $total = round((float)($row['total'] ?? 0), 2);

        if (ol_column_exists($conn, 'cotizaciones', 'total_pagado') && ol_column_exists($conn, 'cotizaciones', 'saldo_pendiente')) {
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
            return;
        }

        $stmtUp = $conn->prepare('UPDATE cotizaciones SET total = ? WHERE id = ?');
        if ($stmtUp) {
            $stmtUp->bind_param('di', $total, $cotizacionId);
            $stmtUp->execute();
            $stmtUp->close();
        }
    }
}

if (!function_exists('ol_cotizaciones_relacionadas_por_raiz')) {
    function ol_cotizaciones_relacionadas_por_raiz(mysqli $conn, array $cotizacionIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $cotizacionIds), function ($id) {
            return $id > 0;
        })));
        $map = [];
        if (empty($ids)) {
            return $map;
        }

        $hasCotizaciones = ol_table_exists($conn, 'cotizaciones');
        $hasCotizacionPadreId = $hasCotizaciones && ol_column_exists($conn, 'cotizaciones', 'cotizacion_padre_id');
        if (!$hasCotizacionPadreId) {
            foreach ($ids as $cid) {
                $map[$cid] = [$cid];
            }
            return $map;
        }

        $padreCache = [];
        $resolverRaiz = function (int $cotizacionId) use ($conn, &$padreCache): int {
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
                        $padre = intval($rowPad['cotizacion_padre_id'] ?? 0);
                    }
                    $padreCache[$actual] = $padre;
                }
                $padre = intval($padreCache[$actual] ?? 0);
                if ($padre <= 0) {
                    break;
                }
                $actual = $padre;
            }
            return $actual > 0 ? $actual : $cotizacionId;
        };

        $descCache = [];
        $resolverDescendientes = function (int $rootId) use ($conn, &$descCache): array {
            if ($rootId <= 0) {
                return [];
            }
            if (isset($descCache[$rootId])) {
                return $descCache[$rootId];
            }

            $rel = [$rootId => true];
            $frontera = [$rootId];
            $guard = 0;
            while (!empty($frontera) && $guard < 50) {
                $guard++;
                $placeholders = implode(',', array_fill(0, count($frontera), '?'));
                $sql = "SELECT id FROM cotizaciones WHERE cotizacion_padre_id IN ($placeholders)";
                $stmt = $conn->prepare($sql);
                if (!$stmt) {
                    break;
                }

                $stmt->bind_param(str_repeat('i', count($frontera)), ...$frontera);
                $stmt->execute();
                $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmt->close();

                $siguiente = [];
                foreach ($rows as $row) {
                    $cid = intval($row['id'] ?? 0);
                    if ($cid > 0 && !isset($rel[$cid])) {
                        $rel[$cid] = true;
                        $siguiente[] = $cid;
                    }
                }
                $frontera = $siguiente;
            }

            $descCache[$rootId] = $rel;
            return $rel;
        };

        foreach ($ids as $cid) {
            $root = $resolverRaiz($cid);
            $rel = $resolverDescendientes($root);
            $rel[$cid] = true;
            $map[$cid] = array_keys($rel);
        }

        return $map;
    }
}

if (!function_exists('ol_cotizacion_examenes_laboratorio_activos')) {
    function ol_cotizacion_examenes_laboratorio_activos(mysqli $conn, array $cotizacionIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $cotizacionIds), function ($id) {
            return $id > 0;
        })));
        if (empty($ids) || !ol_table_exists($conn, 'cotizaciones_detalle')) {
            return [];
        }

        $relacionadasPorSolicitada = ol_cotizaciones_relacionadas_por_raiz($conn, $ids);

        $idsBusqueda = [];
        foreach ($relacionadasPorSolicitada as $relIds) {
            foreach ((array)$relIds as $rid) {
                $rid = intval($rid);
                if ($rid > 0) $idsBusqueda[$rid] = true;
            }
        }
        $idsBusqueda = array_keys($idsBusqueda);
        if (empty($idsBusqueda)) {
            return [];
        }

        $whereEstado = ol_column_exists($conn, 'cotizaciones_detalle', 'estado_item')
            ? " AND COALESCE(estado_item, 'activo') <> 'eliminado'"
            : '';

        $placeholders = implode(',', array_fill(0, count($idsBusqueda), '?'));
        $sql = "SELECT cotizacion_id, servicio_id
                FROM cotizaciones_detalle
                WHERE LOWER(TRIM(COALESCE(servicio_tipo, ''))) = 'laboratorio'
                  AND cotizacion_id IN ($placeholders)
                  AND servicio_id IS NOT NULL
                  AND servicio_id > 0{$whereEstado}";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return [];
        }

        $stmt->bind_param(str_repeat('i', count($idsBusqueda)), ...$idsBusqueda);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $activosPorCotizacionDetalle = [];
        foreach ($rows as $row) {
            $cid = intval($row['cotizacion_id'] ?? 0);
            $sid = intval($row['servicio_id'] ?? 0);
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

            // La orden de laboratorio se consolida por episodio (raíz + adendas):
            // el panel debe considerar exámenes activos en toda la cadena relacionada.
            foreach ((array)($relacionadasPorSolicitada[$cid] ?? []) as $rid) {
                $rid = intval($rid);
                if ($rid <= 0 || !isset($activosPorCotizacionDetalle[$rid])) {
                    continue;
                }
                foreach ($activosPorCotizacionDetalle[$rid] as $sid => $_ok) {
                    $map[$cid][intval($sid)] = true;
                }
            }
        }
        return $map;
    }
}

if (!function_exists('ol_cotizacion_pago_laboratorio_activo')) {
    function ol_cotizacion_pago_laboratorio_activo(mysqli $conn, array $cotizacionIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $cotizacionIds), function ($id) {
            return $id > 0;
        })));
        if (empty($ids) || !ol_table_exists($conn, 'cotizaciones')) {
            return [];
        }

        $hasCotizacionPadreId = ol_column_exists($conn, 'cotizaciones', 'cotizacion_padre_id');
        $hasEstadoCot = ol_column_exists($conn, 'cotizaciones', 'estado');
        $hasSaldoCot = ol_column_exists($conn, 'cotizaciones', 'saldo_pendiente');
        $hasTotalPagadoCot = ol_column_exists($conn, 'cotizaciones', 'total_pagado');
        $relacionadasPorSolicitada = $hasCotizacionPadreId
            ? ol_cotizaciones_relacionadas_por_raiz($conn, $ids)
            : array_fill_keys($ids, []);
        if (!$hasCotizacionPadreId) {
            foreach ($ids as $cid) {
                $relacionadasPorSolicitada[$cid] = [$cid];
            }
        }

        $idsBusqueda = [];
        foreach ($relacionadasPorSolicitada as $relIds) {
            foreach ((array)$relIds as $rid) {
                $rid = intval($rid);
                if ($rid > 0) {
                    $idsBusqueda[$rid] = true;
                }
            }
        }
        $idsBusqueda = array_keys($idsBusqueda);
        if (empty($idsBusqueda)) {
            return [];
        }

        $cotizacionesConLabActivo = [];
        if (ol_table_exists($conn, 'cotizaciones_detalle')
            && ol_column_exists($conn, 'cotizaciones_detalle', 'cotizacion_id')
            && ol_column_exists($conn, 'cotizaciones_detalle', 'servicio_tipo')) {
            $whereEstado = ol_column_exists($conn, 'cotizaciones_detalle', 'estado_item')
                ? " AND COALESCE(estado_item, 'activo') <> 'eliminado'"
                : '';
            $phLab = implode(',', array_fill(0, count($idsBusqueda), '?'));
            $sqlLab = "SELECT DISTINCT cotizacion_id
                       FROM cotizaciones_detalle
                       WHERE LOWER(TRIM(COALESCE(servicio_tipo, ''))) = 'laboratorio'
                         AND cotizacion_id IN ($phLab){$whereEstado}";
            $stmtLab = $conn->prepare($sqlLab);
            if ($stmtLab) {
                $stmtLab->bind_param(str_repeat('i', count($idsBusqueda)), ...$idsBusqueda);
                $stmtLab->execute();
                $rowsLab = $stmtLab->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmtLab->close();
                foreach ($rowsLab as $rowLab) {
                    $rid = intval($rowLab['cotizacion_id'] ?? 0);
                    if ($rid > 0) {
                        $cotizacionesConLabActivo[$rid] = true;
                    }
                }
            }
        }

        $phCot = implode(',', array_fill(0, count($idsBusqueda), '?'));
        $estadoExpr = $hasEstadoCot ? 'estado' : "'' AS estado";
        $saldoExpr = $hasSaldoCot ? 'COALESCE(saldo_pendiente, 0) AS saldo_pendiente' : '0 AS saldo_pendiente';
        $pagadoExpr = $hasTotalPagadoCot ? 'COALESCE(total_pagado, 0) AS total_pagado' : '0 AS total_pagado';
        $sqlCot = "SELECT id, {$estadoExpr}, {$saldoExpr}, {$pagadoExpr}
                   FROM cotizaciones
                   WHERE id IN ($phCot)";
        $stmtCot = $conn->prepare($sqlCot);
        if (!$stmtCot) {
            return [];
        }
        $stmtCot->bind_param(str_repeat('i', count($idsBusqueda)), ...$idsBusqueda);
        $stmtCot->execute();
        $rowsCot = $stmtCot->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmtCot->close();

        $pagoPorCotizacion = [];
        foreach ($rowsCot as $rowCot) {
            $rid = intval($rowCot['id'] ?? 0);
            if ($rid <= 0) {
                continue;
            }
            $pagoPorCotizacion[$rid] = [
                'estado' => trim((string)($rowCot['estado'] ?? '')),
                'saldo_pendiente' => round((float)($rowCot['saldo_pendiente'] ?? 0), 2),
                'total_pagado' => round((float)($rowCot['total_pagado'] ?? 0), 2),
            ];
        }

        $map = [];
        foreach ($ids as $cid) {
            $relIds = array_values(array_unique(array_map('intval', (array)($relacionadasPorSolicitada[$cid] ?? [$cid]))));
            $relConLab = [];
            foreach ($relIds as $rid) {
                if ($rid > 0 && isset($cotizacionesConLabActivo[$rid])) {
                    $relConLab[] = $rid;
                }
            }
            rsort($relConLab, SORT_NUMERIC);

            $cotPagoId = $cid;
            if (!empty($relConLab)) {
                if (in_array($cid, $relConLab, true)) {
                    $cotPagoId = $cid;
                } else {
                    $cotPagoId = intval($relConLab[0]);
                }
            } else {
                foreach ($relIds as $rid) {
                    if ($rid > 0 && isset($pagoPorCotizacion[$rid])) {
                        $cotPagoId = $rid;
                        break;
                    }
                }
            }

            $pago = $pagoPorCotizacion[$cotPagoId] ?? ($pagoPorCotizacion[$cid] ?? ['estado' => '', 'saldo_pendiente' => 0.0, 'total_pagado' => 0.0]);
            $map[$cid] = [
                'cotizacion_pago_id' => intval($cotPagoId),
                'cotizacion_estado_pago' => (string)($pago['estado'] ?? ''),
                'cotizacion_saldo_pendiente_pago' => round((float)($pago['saldo_pendiente'] ?? 0), 2),
                'cotizacion_total_pagado_pago' => round((float)($pago['total_pagado'] ?? 0), 2),
            ];
        }

        return $map;
    }
}

if (!function_exists('ol_examenes_con_resultados_en_orden')) {
    function ol_examenes_con_resultados_en_orden(mysqli $conn, int $ordenId, array $examIds): array
    {
        $ordenId = intval($ordenId);
        $ids = ol_normalize_examenes_ids($examIds);
        if ($ordenId <= 0 || empty($ids)) {
            return [];
        }

        $stmt = $conn->prepare('SELECT resultados FROM resultados_laboratorio WHERE orden_id = ?');
        if (!$stmt) {
            return [];
        }

        $stmt->bind_param('i', $ordenId);
        $stmt->execute();
        $res = $stmt->get_result();

        $bloqueados = [];
        while ($row = $res->fetch_assoc()) {
            $payload = json_decode((string)($row['resultados'] ?? '{}'), true);
            if (!is_array($payload) || empty($payload)) {
                continue;
            }

            foreach ($ids as $examId) {
                if (isset($bloqueados[$examId])) {
                    continue;
                }

                $prefix = $examId . '__';
                $directKey = (string)$examId;
                if (array_key_exists($directKey, $payload) && is_result_value_meaningful($payload[$directKey])) {
                    $bloqueados[$examId] = true;
                    continue;
                }

                foreach ($payload as $k => $v) {
                    $key = (string)$k;
                    if (strpos($key, $prefix) === 0 && is_result_value_meaningful($v)) {
                        $bloqueados[$examId] = true;
                        break;
                    }
                }
            }
        }
        $stmt->close();

        return array_keys($bloqueados);
    }
}

switch ($method) {
    case 'POST':
        ol_ensure_write_schema($conn);
        // Crear nueva orden de laboratorio
        $data = json_decode(file_get_contents('php://input'), true);
        $accion = strtolower(trim((string)($data['action'] ?? '')));
        if ($accion === 'marcar_muestra') {
            // Muestra tomada: la marca quien toma la muestra (laboratorio/enfermeria) o recepcion/administracion.
            $rolMuestra = strtolower(trim((string)$rolSesion));
            if (!in_array($rolMuestra, ['administrador', 'recepcionista', 'enfermero', 'laboratorista'], true)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'No autorizado'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            require_once __DIR__ . '/modules/MuestraLaboratorio.php';
            $ordenIdMuestra = isset($data['orden_id']) && is_numeric($data['orden_id']) ? intval($data['orden_id']) : 0;
            $deshacerMuestra = !empty($data['deshacer']);
            if ($deshacerMuestra && !in_array($rolMuestra, ['administrador', 'recepcionista'], true)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Solo administración puede deshacer la muestra'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $resMuestra = MuestraLaboratorio::marcar($conn, $ordenIdMuestra, intval($sessionUsuario['id'] ?? 0), $deshacerMuestra);
            if ($resMuestra === null) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'No se pudo registrar la muestra'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            echo json_encode(['success' => true, 'orden_id' => $ordenIdMuestra] + $resMuestra, JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($accion === 'solicitar_hospitalizacion') {
            // Laboratorio para un paciente hospitalizado: una orden por pedido, con cama, prioridad y diagnóstico presuntivo; se procesa sin
            // esperar el pago (carga anticipada) y se cobra con la cotización normal de laboratorio (aparece en la revisión de saldos al alta).
            require_once __DIR__ . '/modules/ModulosInstalacion.php';
            ModulosInstalacion::exigir($conn, 'hospitalizacion');
            $rolHosp = strtolower(trim((string)$rolSesion));
            $esAdminHosp = in_array($rolHosp, ['administrador', 'admin'], true);
            if (!$esSesionMedico && !$esAdminHosp) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Solo el médico responsable pide exámenes para un paciente hospitalizado'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $hospIdSol = isset($data['hospitalizacion_id']) && is_numeric($data['hospitalizacion_id']) ? intval($data['hospitalizacion_id']) : 0;
            $rowHosp = $hospIdSol > 0 ? $conn->query("SELECT h.id, h.paciente_id, h.medico_id, h.estado, h.diagnostico, c.codigo AS cama FROM hospitalizaciones h LEFT JOIN hospitalizacion_camas c ON c.id = h.cama_id WHERE h.id = $hospIdSol")->fetch_assoc() : null;
            if (!$rowHosp || !in_array($rowHosp['estado'], ['ingresado', 'alta_medica'], true)) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'La hospitalización no existe o no está en curso'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            if ($esSesionMedico && !$esAdminHosp && intval($rowHosp['medico_id'] ?? 0) !== intval($medicoSesionId)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Solo el médico responsable de esta hospitalización pide sus exámenes'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $idsSol = ol_normalize_examenes_ids($data['examenes'] ?? []);
            if (empty($idsSol)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Elija al menos un examen'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $prioSol = strtolower(trim((string)($data['prioridad'] ?? 'rutina')));
            if (!in_array($prioSol, ['rutina', 'urgente'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'La prioridad debe ser rutina o urgente'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $dxSol = trim((string)($data['diagnostico_presuntivo'] ?? ''));
            if ($dxSol === '') { $dxSol = trim((string)($rowHosp['diagnostico'] ?? '')); }
            if ($dxSol === '' || mb_strlen($dxSol) > 255) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Indique el diagnóstico presuntivo (máximo 255 caracteres)'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $detallesSol = ol_build_detalles_laboratorio_cotizacion($conn, $idsSol);
            if (empty($detallesSol)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Los exámenes elegidos no son válidos'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $solNombre = trim((string)($sessionUsuario['nombre'] ?? ''));
            $solCole = '';
            if ($esSesionMedico) {
                $stMed = $conn->prepare('SELECT nombre, apellido, cmp FROM medicos WHERE id = ? LIMIT 1');
                $stMed->bind_param('i', $medicoSesionId);
                $stMed->execute();
                if ($mm = $stMed->get_result()->fetch_assoc()) {
                    $solNombre = trim($mm['nombre'] . ' ' . $mm['apellido']);
                    $solCole = trim((string)($mm['cmp'] ?? '')) !== '' ? 'CMP ' . trim((string)$mm['cmp']) : '';
                }
                $stMed->close();
            }
            $pacSol = intval($rowHosp['paciente_id']);
            try {
                $conn->begin_transaction();
                $usuarioIdCot = $esSesionMedico ? 0 : intval($sessionUsuario['id'] ?? 0);
                $cotSol = crearCotizacionDesdeOrden($conn, $pacSol, 0, $detallesSol, $usuarioIdCot, 'Laboratorio de hospitalización (cama ' . (string)($rowHosp['cama'] ?? '-') . ')');
                $jsonSol = json_encode($detallesSol);
                $cotIdSol = intval($cotSol['cotizacion_id']);
                $solNombre = mb_substr($solNombre, 0, 120);
                $solCole = mb_substr($solCole, 0, 40);
                $stIns = $conn->prepare('INSERT INTO ordenes_laboratorio (consulta_id, examenes, paciente_id, cotizacion_id, carga_anticipada, hospitalizacion_id, prioridad, diagnostico_presuntivo, solicitante_nombre, solicitante_colegiatura) VALUES (NULL, ?, ?, ?, 1, ?, ?, ?, ?, ?)');
                $stIns->bind_param('siiissss', $jsonSol, $pacSol, $cotIdSol, $hospIdSol, $prioSol, $dxSol, $solNombre, $solCole);
                if (!$stIns->execute()) { throw new Exception($stIns->error); }
                $ordenIdSol = intval($conn->insert_id);
                $stIns->close();
                $conn->commit();
                echo json_encode(['success' => true, 'orden_id' => $ordenIdSol, 'cotizacion_id' => $cotIdSol, 'numero_comprobante' => $cotSol['numero_comprobante'], 'total' => $cotSol['total']], JSON_UNESCAPED_UNICODE);
            } catch (Throwable $e) {
                $conn->rollback();
                error_log('[ordenes_laboratorio] solicitar_hospitalizacion: ' . $e->getMessage());
                http_response_code(500);
                echo json_encode(['success' => false, 'error' => 'No se pudo registrar el pedido de laboratorio'], JSON_UNESCAPED_UNICODE);
            }
            exit;
        }
        if ($accion === 'desactivar_carga_anticipada') {
            $ordenIdDesactivar = isset($data['orden_id']) && is_numeric($data['orden_id']) ? intval($data['orden_id']) : 0;
            $cotizacionIdDesactivar = isset($data['cotizacion_id']) && is_numeric($data['cotizacion_id']) ? intval($data['cotizacion_id']) : 0;
            if ($ordenIdDesactivar <= 0 && $cotizacionIdDesactivar <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'orden_id o cotizacion_id requerido'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $rolNormDesactivar = strtolower(trim((string)$rolSesion));
            $esRolAdministrativo = in_array($rolNormDesactivar, ['admin', 'administrador', 'superadmin'], true)
                || strpos($rolNormDesactivar, 'recep') !== false;

            if ($ordenIdDesactivar > 0) {
                $stmtOrdenDes = $conn->prepare('SELECT id, consulta_id FROM ordenes_laboratorio WHERE id = ? LIMIT 1');
                $stmtOrdenDes->bind_param('i', $ordenIdDesactivar);
            } else {
                $stmtOrdenDes = $conn->prepare("SELECT id, consulta_id FROM ordenes_laboratorio WHERE cotizacion_id = ? AND estado <> 'cancelada'");
                $stmtOrdenDes->bind_param('i', $cotizacionIdDesactivar);
            }
            $stmtOrdenDes->execute();
            $ordenesDes = $stmtOrdenDes->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmtOrdenDes->close();
            // Los pedidos de hospitalización se procesan sin pago y se cobran con la cuenta: no se les quita la carga anticipada mientras el paciente siga internado.
            if (!empty($ordenesDes) && ol_column_exists($conn, 'ordenes_laboratorio', 'hospitalizacion_id') && ol_table_exists($conn, 'hospitalizaciones')) {
                $idsDes = implode(',', array_map(static fn($o) => (int)$o['id'], $ordenesDes));
                $rh = $conn->query("SELECT COUNT(*) n FROM ordenes_laboratorio o JOIN hospitalizaciones h ON h.id = o.hospitalizacion_id WHERE o.id IN ($idsDes) AND h.estado IN ('indicada','ingresado','alta_medica')");
                if ($rh && (int)$rh->fetch_assoc()['n'] > 0) {
                    http_response_code(409);
                    echo json_encode(['success' => false, 'error' => 'Este pedido es de un paciente hospitalizado: se cobra con su cuenta y no se le quita la carga anticipada.'], JSON_UNESCAPED_UNICODE);
                    exit;
                }
            }

            if (empty($ordenesDes)) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Orden de laboratorio no encontrada'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            foreach ($ordenesDes as $ordenDes) {
                $autorizado = $esRolAdministrativo
                    || ($esSesionMedico && ol_medico_tiene_acceso_consulta($conn, intval($ordenDes['consulta_id'] ?? 0), $medicoSesionId, 'write'));
                if (!$autorizado) {
                    http_response_code(403);
                    echo json_encode(['success' => false, 'error' => 'No autorizado para quitar la carga anticipada de esta orden'], JSON_UNESCAPED_UNICODE);
                    exit;
                }
            }

            $idsDes = array_map(function ($o) {
                return intval($o['id']);
            }, $ordenesDes);
            $phDes = implode(',', array_fill(0, count($idsDes), '?'));
            $stmtUpDes = $conn->prepare("UPDATE ordenes_laboratorio SET carga_anticipada = 0 WHERE id IN ($phDes)");
            $stmtUpDes->bind_param(str_repeat('i', count($idsDes)), ...$idsDes);
            $stmtUpDes->execute();
            $stmtUpDes->close();

            error_log('[ordenes_laboratorio] carga_anticipada desactivada ordenes=' . implode(',', $idsDes)
                . ' usuario=' . intval($sessionUsuario['id'] ?? $medicoSesionId) . ' rol=' . $rolNormDesactivar);
            echo json_encode(['success' => true, 'ordenes' => $idsDes, 'carga_anticipada' => 0], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (in_array($accion, ['actualizar_examen', 'refresh_examen', 'refrescar_examen'], true)) {
            if (!ol_is_laboratorio_operador_role($rolSesion)) {
                http_response_code(403);
                echo json_encode([
                    'success' => false,
                    'error' => 'Solo el tecnologo/laboratorista del modulo de laboratorio puede actualizar examenes.'
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $ordenId = isset($data['orden_id']) && is_numeric($data['orden_id']) ? intval($data['orden_id']) : 0;
            $examenId = isset($data['examen_id']) && is_numeric($data['examen_id']) ? intval($data['examen_id']) : 0;

            try {
                $conn->begin_transaction();
                $resultado = ol_refrescar_examen_orden($conn, $ordenId, $examenId, $esSesionMedico ? $medicoSesionId : 0);
                if (empty($resultado['success'])) {
                    throw new Exception($resultado['error'] ?? 'No se pudo actualizar el examen');
                }
                $conn->commit();
                echo json_encode($resultado, JSON_UNESCAPED_UNICODE);
                exit;
            } catch (Throwable $e) {
                $conn->rollback();
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }
        $consulta_id = isset($data['consulta_id']) && is_numeric($data['consulta_id']) ? intval($data['consulta_id']) : null;
        $examenes = $data['examenes'] ?? null;
        $isConsultaFlow = ($consulta_id !== null && $consulta_id > 0);
        if (!is_array($examenes)) {
            echo json_encode(['success' => false, 'error' => 'Faltan exámenes para la orden']);
            exit;
        }
        if (!$isConsultaFlow && count($examenes) === 0) {
            echo json_encode(['success' => false, 'error' => 'Faltan exámenes para la orden']);
            exit;
        }
        $json = json_encode(ol_build_detalles_laboratorio_cotizacion($conn, ol_normalize_examenes_ids($examenes)));
        $paciente_id = $data['paciente_id'] ?? null;
        $cobro_id = isset($data['cobro_id']) && is_numeric($data['cobro_id']) ? intval($data['cobro_id']) : null;
        $cotizacion_id_entrada = isset($data['cotizacion_id']) && is_numeric($data['cotizacion_id']) ? intval($data['cotizacion_id']) : null;
        if ($esSesionMedico) {
            if (!$consulta_id) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'No autorizado para crear órdenes sin consulta asociada']);
                exit;
            }
            if (!ol_medico_tiene_acceso_consulta($conn, $consulta_id, $medicoSesionId, 'write')) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'No autorizado para crear órdenes en consultas de otro médico']);
                exit;
            }
        }
        $cargaAnticipada = !empty($data['carga_anticipada']) ? 1 : 0;

        try {
            if ($consulta_id !== null) {
                // ── Upsert desde consulta médica: consolidar en orden pendiente existente ──
                $conn->begin_transaction();

                $stmtPac = $conn->prepare('SELECT paciente_id FROM consultas WHERE id = ? LIMIT 1');
                $stmtPac->bind_param('i', $consulta_id);
                $stmtPac->execute();
                $rowPac = $stmtPac->get_result()->fetch_assoc();
                $stmtPac->close();
                $pacienteIdCotiz = $rowPac ? intval($rowPac['paciente_id']) : 0;

                $incomingExamIds = ol_normalize_examenes_ids($examenes);

                $stmtFindPend = $conn->prepare("SELECT id, examenes, cotizacion_id, paciente_id, carga_anticipada
                                                FROM ordenes_laboratorio
                                                WHERE consulta_id = ? AND LOWER(COALESCE(estado, 'pendiente')) = 'pendiente'
                                                ORDER BY id DESC LIMIT 1 FOR UPDATE");
                $stmtFindPend->bind_param('i', $consulta_id);
                $stmtFindPend->execute();
                $ordenPendiente = $stmtFindPend->get_result()->fetch_assoc();
                $stmtFindPend->close();

                $ordenId = 0;
                $cotizacionIdOrden = 0;
                $modoOperacion = 'creada';
                $examenesFinales = $incomingExamIds;
                $bloqueadosPorResultados = [];
                $intentadosEliminarConResultado = [];
                $cotizacionConPagos = false;

                if ($ordenPendiente) {
                    $ordenId = intval($ordenPendiente['id'] ?? 0);
                    $cotizacionIdOrden = intval($ordenPendiente['cotizacion_id'] ?? 0);
                    $prevExamIds = ol_normalize_examenes_ids(json_decode((string)($ordenPendiente['examenes'] ?? '[]'), true) ?: []);
                    $cotizacionConPagos = $cotizacionIdOrden > 0 ? ol_cotizacion_tiene_pagos($conn, $cotizacionIdOrden) : false;

                    $incomingMap = [];
                    foreach ($incomingExamIds as $eid) {
                        $incomingMap[intval($eid)] = true;
                    }

                    if ($cotizacionConPagos) {
                        // Si la cotización ya tiene abonos, no reescribir su detalle: solo crear una orden adicional con exámenes nuevos.
                        $prevMap = [];
                        foreach ($prevExamIds as $eid) {
                            $prevMap[intval($eid)] = true;
                        }

                        $examenesNuevos = [];
                        foreach ($incomingExamIds as $eid) {
                            $eid = intval($eid);
                            if ($eid > 0 && !isset($prevMap[$eid])) {
                                $examenesNuevos[] = $eid;
                            }
                        }
                        $examenesNuevos = array_values(array_unique($examenesNuevos));

                        if (empty($examenesNuevos)) {
                            $conn->commit();
                            echo json_encode([
                                'success' => true,
                                'modo' => 'sin_cambios',
                                'orden_id' => $ordenId,
                                'paciente_id' => $pacienteIdCotiz,
                                'cotizacion_id' => $cotizacionIdOrden > 0 ? $cotizacionIdOrden : null,
                                'numero_comprobante' => null,
                                'total' => 0,
                                'examenes_finales' => $prevExamIds,
                                'examenes_bloqueados_por_resultado' => [],
                                'examenes_no_removidos_por_resultado' => [],
                            ]);
                            exit;
                        }

                        $examenesFinales = $examenesNuevos;
                        $jsonFinal = json_encode(ol_build_detalles_laboratorio_cotizacion($conn, $examenesFinales));
                        if (ol_column_exists($conn, 'ordenes_laboratorio', 'paciente_id') && $pacienteIdCotiz > 0) {
                            $stmtNueva = $conn->prepare('INSERT INTO ordenes_laboratorio (consulta_id, examenes, paciente_id, carga_anticipada) VALUES (?, ?, ?, ?)');
                            $stmtNueva->bind_param('isii', $consulta_id, $jsonFinal, $pacienteIdCotiz, $cargaAnticipada);
                        } else {
                            $stmtNueva = $conn->prepare('INSERT INTO ordenes_laboratorio (consulta_id, examenes, carga_anticipada) VALUES (?, ?, ?)');
                            $stmtNueva->bind_param('isi', $consulta_id, $jsonFinal, $cargaAnticipada);
                        }
                        if (!$stmtNueva->execute()) {
                            throw new Exception($stmtNueva->error);
                        }
                        $stmtNueva->close();

                        $ordenId = intval($conn->insert_id);
                        $cotizacionIdOrden = 0;
                        $modoOperacion = 'creada_adicional';

                        $conn->query("UPDATE ordenes_laboratorio ol INNER JOIN historia_clinica h ON h.consulta_id = ol.consulta_id SET ol.historia_clinica_id = h.id WHERE ol.id = $ordenId AND ol.historia_clinica_id IS NULL");

                        if ($pacienteIdCotiz > 0) {
                            $stmtFixPacienteOrden = $conn->prepare('UPDATE ordenes_laboratorio SET paciente_id = ? WHERE id = ? AND (paciente_id IS NULL OR paciente_id = 0)');
                            if ($stmtFixPacienteOrden) {
                                $stmtFixPacienteOrden->bind_param('ii', $pacienteIdCotiz, $ordenId);
                                $stmtFixPacienteOrden->execute();
                                $stmtFixPacienteOrden->close();
                            }
                        }
                    } else {

                        $cotizacionEditable = true;
                        if ($cotizacionIdOrden > 0) {
                            $stmtCot = $conn->prepare('SELECT id, estado, numero_comprobante FROM cotizaciones WHERE id = ? FOR UPDATE');
                            if ($stmtCot) {
                                $stmtCot->bind_param('i', $cotizacionIdOrden);
                                $stmtCot->execute();
                                $rowCot = $stmtCot->get_result()->fetch_assoc();
                                $stmtCot->close();
                                if ($rowCot) {
                                    $estadoCot = strtolower(trim((string)($rowCot['estado'] ?? 'pendiente')));
                                    $cotizacionEditable = in_array($estadoCot, ['pendiente', 'parcial'], true);
                                }
                            }
                        }

                        $bloqueadosPorResultados = ol_examenes_con_resultados_en_orden($conn, $ordenId, $prevExamIds);

                        foreach ($bloqueadosPorResultados as $eid) {
                            $eid = intval($eid);
                            if (!isset($incomingMap[$eid])) {
                                $intentadosEliminarConResultado[] = $eid;
                            }
                        }

                        $removidosSolicitados = [];
                        $bloqueadosSet = array_flip(array_map('intval', $bloqueadosPorResultados));
                        foreach ($prevExamIds as $eid) {
                            $eid = intval($eid);
                            if (!isset($incomingMap[$eid]) && !isset($bloqueadosSet[$eid])) {
                                $removidosSolicitados[] = $eid;
                            }
                        }
                        if (!empty($removidosSolicitados) && !$cotizacionEditable) {
                            throw new Exception('No se puede quitar exámenes porque la cotización ya fue cobrada o cerrada.');
                        }

                        $examenesFinales = $incomingExamIds;
                        if (!empty($bloqueadosPorResultados)) {
                            $examenesFinales = array_values(array_unique(array_merge($incomingExamIds, $bloqueadosPorResultados)));
                        }

                        // Permitir vaciar solo si no hay resultados bloqueando y aún no está cancelada.
                        if (empty($examenesFinales)) {
                            if (!empty($bloqueadosPorResultados)) {
                                throw new Exception('No se puede vaciar la solicitud porque ya existen resultados asociados.');
                            }

                            $estadoOrdenActual = strtolower(trim((string)($ordenPendiente['estado'] ?? 'pendiente')));
                            if ($estadoOrdenActual === 'cancelada') {
                                throw new Exception('La orden ya está cancelada.');
                            }

                            if (!$cotizacionEditable) {
                                throw new Exception('No se puede vaciar la solicitud porque la cotización ya no es editable.');
                            }

                            $stmtCancel = $conn->prepare("UPDATE ordenes_laboratorio SET examenes = '[]', estado = 'cancelada', carga_anticipada = ? WHERE id = ?");
                            $stmtCancel->bind_param('ii', $cargaAnticipada, $ordenId);
                            if (!$stmtCancel->execute()) {
                                throw new Exception($stmtCancel->error);
                            }
                            $stmtCancel->close();

                            if ($cotizacionIdOrden > 0) {
                                if (ol_cotizacion_tiene_pagos($conn, $cotizacionIdOrden)) {
                                    throw new Exception('No se puede vaciar la solicitud porque la cotización ya tiene pagos registrados.');
                                }

                                $hasConsultaDetalle = ol_column_exists($conn, 'cotizaciones_detalle', 'consulta_id');
                                $hasEstadoItem = ol_column_exists($conn, 'cotizaciones_detalle', 'estado_item');
                                if ($hasConsultaDetalle && $hasEstadoItem) {
                                    $stmtDelLab = $conn->prepare("UPDATE cotizaciones_detalle SET estado_item = 'eliminado' WHERE cotizacion_id = ? AND consulta_id = ? AND LOWER(TRIM(servicio_tipo)) = 'laboratorio'");
                                    $stmtDelLab->bind_param('ii', $cotizacionIdOrden, $consulta_id);
                                } elseif ($hasEstadoItem) {
                                    $stmtDelLab = $conn->prepare("UPDATE cotizaciones_detalle SET estado_item = 'eliminado' WHERE cotizacion_id = ? AND LOWER(TRIM(servicio_tipo)) = 'laboratorio'");
                                    $stmtDelLab->bind_param('i', $cotizacionIdOrden);
                                } elseif ($hasConsultaDetalle) {
                                    $stmtDelLab = $conn->prepare("DELETE FROM cotizaciones_detalle WHERE cotizacion_id = ? AND consulta_id = ? AND LOWER(TRIM(servicio_tipo)) = 'laboratorio'");
                                    $stmtDelLab->bind_param('ii', $cotizacionIdOrden, $consulta_id);
                                } else {
                                    $stmtDelLab = $conn->prepare("DELETE FROM cotizaciones_detalle WHERE cotizacion_id = ? AND LOWER(TRIM(servicio_tipo)) = 'laboratorio'");
                                    $stmtDelLab->bind_param('i', $cotizacionIdOrden);
                                }
                                if ($stmtDelLab) {
                                    $stmtDelLab->execute();
                                    $stmtDelLab->close();
                                }

                                if (ol_column_exists($conn, 'cotizaciones', 'referencia_origen')) {
                                    $ref = 'HC consulta #' . $consulta_id . ' · Solicitud de laboratorio cancelada';
                                    $stmtRef = $conn->prepare("UPDATE cotizaciones SET referencia_origen = CASE WHEN referencia_origen IS NULL OR TRIM(referencia_origen) = '' THEN ? ELSE referencia_origen END WHERE id = ?");
                                    if ($stmtRef) {
                                        $stmtRef->bind_param('si', $ref, $cotizacionIdOrden);
                                        $stmtRef->execute();
                                        $stmtRef->close();
                                    }
                                }

                                if (ol_column_exists($conn, 'cotizaciones', 'saldo_pendiente') && ol_column_exists($conn, 'cotizaciones', 'total_pagado')) {
                                    $stmtAnular = $conn->prepare("UPDATE cotizaciones SET estado = 'anulada', total = 0, saldo_pendiente = 0 WHERE id = ?");
                                    if ($stmtAnular) {
                                        $stmtAnular->bind_param('i', $cotizacionIdOrden);
                                        $stmtAnular->execute();
                                        $stmtAnular->close();
                                    }
                                } else {
                                    $stmtAnular = $conn->prepare("UPDATE cotizaciones SET estado = 'anulada', total = 0 WHERE id = ?");
                                    if ($stmtAnular) {
                                        $stmtAnular->bind_param('i', $cotizacionIdOrden);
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
                                'paciente_id' => $pacienteIdCotiz,
                                'cotizacion_id' => $cotizacionIdOrden > 0 ? $cotizacionIdOrden : null,
                                'numero_comprobante' => null,
                                'total' => 0,
                                'examenes_finales' => [],
                                'examenes_bloqueados_por_resultado' => [],
                                'examenes_no_removidos_por_resultado' => [],
                            ]);
                            exit;
                        }

                        $jsonFinal = json_encode(ol_build_detalles_laboratorio_cotizacion($conn, $examenesFinales));
                        $cargaFinal = (intval($ordenPendiente['carga_anticipada'] ?? 0) === 1 || $cargaAnticipada === 1) ? 1 : 0;

                        $stmtUpOrden = $conn->prepare('UPDATE ordenes_laboratorio SET examenes = ?, carga_anticipada = ?, paciente_id = CASE WHEN (paciente_id IS NULL OR paciente_id = 0) THEN ? ELSE paciente_id END WHERE id = ?');
                        $stmtUpOrden->bind_param('siii', $jsonFinal, $cargaFinal, $pacienteIdCotiz, $ordenId);
                        if (!$stmtUpOrden->execute()) {
                            throw new Exception($stmtUpOrden->error);
                        }
                        $stmtUpOrden->close();
                        $modoOperacion = 'actualizada';
                    }
                } else {
                    if (empty($incomingExamIds)) {
                        throw new Exception('No hay examenes validos para registrar');
                    }
                    $jsonFinal = json_encode(ol_build_detalles_laboratorio_cotizacion($conn, $examenesFinales));
                    if (ol_column_exists($conn, 'ordenes_laboratorio', 'paciente_id') && $pacienteIdCotiz > 0) {
                        $stmt = $conn->prepare('INSERT INTO ordenes_laboratorio (consulta_id, examenes, paciente_id, carga_anticipada) VALUES (?, ?, ?, ?)');
                        $stmt->bind_param('isii', $consulta_id, $jsonFinal, $pacienteIdCotiz, $cargaAnticipada);
                    } else {
                        $stmt = $conn->prepare('INSERT INTO ordenes_laboratorio (consulta_id, examenes, carga_anticipada) VALUES (?, ?, ?)');
                        $stmt->bind_param('isi', $consulta_id, $jsonFinal, $cargaAnticipada);
                    }
                    if (!$stmt->execute()) throw new Exception($stmt->error);
                    $stmt->close();
                    $ordenId = $conn->insert_id;

                    // Vincular al nodo HC activo de esta consulta
                    $conn->query("UPDATE ordenes_laboratorio ol INNER JOIN historia_clinica h ON h.consulta_id = ol.consulta_id SET ol.historia_clinica_id = h.id WHERE ol.id = $ordenId AND ol.historia_clinica_id IS NULL");

                    if ($pacienteIdCotiz > 0) {
                        $stmtFixPacienteOrden = $conn->prepare('UPDATE ordenes_laboratorio SET paciente_id = ? WHERE id = ? AND (paciente_id IS NULL OR paciente_id = 0)');
                        if ($stmtFixPacienteOrden) {
                            $stmtFixPacienteOrden->bind_param('ii', $pacienteIdCotiz, $ordenId);
                            $stmtFixPacienteOrden->execute();
                            $stmtFixPacienteOrden->close();
                        }
                    }
                }

                $detallesCotiz = ol_build_detalles_laboratorio_cotizacion($conn, $examenesFinales);
                $cotizData = ['cotizacion_id' => null, 'numero_comprobante' => null, 'total' => 0];

                if (!empty($detallesCotiz) && $pacienteIdCotiz > 0) {
                    $cotizacionEditable = false;
                    if ($cotizacionIdOrden > 0) {
                        $stmtCot = $conn->prepare('SELECT id, estado, numero_comprobante FROM cotizaciones WHERE id = ? FOR UPDATE');
                        if ($stmtCot) {
                            $stmtCot->bind_param('i', $cotizacionIdOrden);
                            $stmtCot->execute();
                            $rowCot = $stmtCot->get_result()->fetch_assoc();
                            $stmtCot->close();
                            if ($rowCot) {
                                $estadoCot = strtolower(trim((string)($rowCot['estado'] ?? 'pendiente')));
                                $cotizacionEditable = in_array($estadoCot, ['pendiente', 'parcial'], true);
                            }
                        }
                    }

                    if ($cotizacionIdOrden > 0 && $cotizacionEditable) {
                        $hasConsultaDetalle = ol_column_exists($conn, 'cotizaciones_detalle', 'consulta_id');
                        if ($hasConsultaDetalle) {
                            $stmtDelLab = $conn->prepare("DELETE FROM cotizaciones_detalle WHERE cotizacion_id = ? AND consulta_id = ? AND LOWER(TRIM(servicio_tipo)) = 'laboratorio'");
                            $stmtDelLab->bind_param('ii', $cotizacionIdOrden, $consulta_id);
                        } else {
                            $stmtDelLab = $conn->prepare("DELETE FROM cotizaciones_detalle WHERE cotizacion_id = ? AND LOWER(TRIM(servicio_tipo)) = 'laboratorio'");
                            $stmtDelLab->bind_param('i', $cotizacionIdOrden);
                        }
                        if ($stmtDelLab) {
                            $stmtDelLab->execute();
                            $stmtDelLab->close();
                        }

                        foreach ($detallesCotiz as $d) {
                            $servTipo = $conn->real_escape_string($d['servicio_tipo']);
                            $servId = intval($d['servicio_id']);
                            $desc = $conn->real_escape_string($d['descripcion']);
                            $cant = intval($d['cantidad'] ?? 1);
                            $pu = floatval($d['precio_unitario']);
                            $sub = floatval($d['subtotal']);
                            if ($hasConsultaDetalle) {
                                $conn->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal, consulta_id) VALUES ($cotizacionIdOrden, '$servTipo', $servId, '$desc', $cant, $pu, $sub, $consulta_id)");
                            } else {
                                $conn->query("INSERT INTO cotizaciones_detalle (cotizacion_id, servicio_tipo, servicio_id, descripcion, cantidad, precio_unitario, subtotal) VALUES ($cotizacionIdOrden, '$servTipo', $servId, '$desc', $cant, $pu, $sub)");
                            }
                        }

                        ol_recalcular_total_cotizacion($conn, $cotizacionIdOrden);

                        $stmtOut = $conn->prepare('SELECT numero_comprobante, total FROM cotizaciones WHERE id = ? LIMIT 1');
                        if ($stmtOut) {
                            $stmtOut->bind_param('i', $cotizacionIdOrden);
                            $stmtOut->execute();
                            $rowOut = $stmtOut->get_result()->fetch_assoc();
                            $stmtOut->close();
                            $cotizData = [
                                'cotizacion_id' => $cotizacionIdOrden,
                                'numero_comprobante' => $rowOut['numero_comprobante'] ?? null,
                                'total' => (float)($rowOut['total'] ?? 0),
                            ];
                        }
                    } else {
                        // Usar usuario_id = 0 si es médico (su ID viene de tabla medicos, no usuarios)
                        $rolCreador = $sessionUsuario['rol'] ?? '';
                        $usuarioIdCotiz = ($rolCreador === 'medico') ? 0 : intval($sessionUsuario['id'] ?? 0);
                        $obsText = 'Orden de laboratorio desde consulta #' . $consulta_id;
                        $cotizData = crearCotizacionDesdeOrden($conn, $pacienteIdCotiz, $consulta_id, $detallesCotiz, $usuarioIdCotiz, $obsText);
                        $cotizIdNuevo = intval($cotizData['cotizacion_id']);

                        if ($cotizIdNuevo > 0) {
                            $stmtLink = $conn->prepare('UPDATE ordenes_laboratorio SET cotizacion_id = ? WHERE id = ?');
                            if ($stmtLink) {
                                $stmtLink->bind_param('ii', $cotizIdNuevo, $ordenId);
                                $stmtLink->execute();
                                $stmtLink->close();
                            }
                        }
                    }
                }

                $conn->commit();

                echo json_encode([
                    'success' => true,
                    'modo' => $modoOperacion,
                    'orden_id' => $ordenId,
                    'paciente_id' => $pacienteIdCotiz,
                    'cotizacion_id' => $cotizData['cotizacion_id'],
                    'numero_comprobante' => $cotizData['numero_comprobante'],
                    'total' => $cotizData['total'],
                    'examenes_finales' => $examenesFinales,
                    'examenes_bloqueados_por_resultado' => $bloqueadosPorResultados ?? [],
                    'examenes_no_removidos_por_resultado' => $intentadosEliminarConResultado ?? [],
                ]);
            } else if ($paciente_id && $cobro_id !== null) {
                // Orden cotizada directamente. Si ya existe una orden para esta cotización, actualizar cobro_id en lugar de duplicar.
                $ordenId = 0;
                if ($cotizacion_id_entrada) {
                    $stmtFind = $conn->prepare('SELECT id FROM ordenes_laboratorio WHERE cotizacion_id = ? LIMIT 1');
                    if ($stmtFind) {
                        $stmtFind->bind_param('i', $cotizacion_id_entrada);
                        $stmtFind->execute();
                        $rowFind = $stmtFind->get_result()->fetch_assoc();
                        $stmtFind->close();
                        if ($rowFind) {
                            $ordenId = intval($rowFind['id']);
                            $stmtUpd = $conn->prepare('UPDATE ordenes_laboratorio SET cobro_id = ?, examenes = ? WHERE id = ?');
                            if ($stmtUpd) {
                                $stmtUpd->bind_param('isi', $cobro_id, $json, $ordenId);
                                $stmtUpd->execute();
                                $stmtUpd->close();
                            }
                        }
                    }
                }
                if (!$ordenId) {
                    $stmt = $conn->prepare('INSERT INTO ordenes_laboratorio (consulta_id, examenes, paciente_id, cobro_id, cotizacion_id, carga_anticipada) VALUES (NULL, ?, ?, ?, ?, ?)');
                    $stmt->bind_param('siiii', $json, $paciente_id, $cobro_id, $cotizacion_id_entrada, $cargaAnticipada);
                    if (!$stmt->execute()) throw new Exception($stmt->error);
                    $stmt->close();
                    $ordenId = $conn->insert_id;
                }
                echo json_encode(['success' => true, 'orden_id' => $ordenId]);
            } else if ($paciente_id) {
                $stmt = $conn->prepare('INSERT INTO ordenes_laboratorio (consulta_id, examenes, paciente_id, carga_anticipada) VALUES (NULL, ?, ?, ?)');
                $stmt->bind_param('sii', $json, $paciente_id, $cargaAnticipada);
                if (!$stmt->execute()) throw new Exception($stmt->error);
                $stmt->close();
                echo json_encode(['success' => true, 'orden_id' => $conn->insert_id]);
            } else {
                throw new Exception('No se puede crear orden de laboratorio sin consulta_id ni paciente_id.');
            }
        } catch (Exception $e) {
            error_log('Error al guardar orden laboratorio: ' . $e->getMessage());
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        break;
    case 'GET':
        // Listar órdenes de laboratorio (por estado o consulta_id)
        $estado = $_GET['estado'] ?? null;
        $vista = strtolower(trim((string)($_GET['vista'] ?? '')));
        $consulta_id = isset($_GET['consulta_id']) ? intval($_GET['consulta_id']) : null;
        $filtro_alerta = isset($_GET['filtro_alerta']) ? strtolower(trim((string)$_GET['filtro_alerta'])) : '';
        $resumen_alertas = isset($_GET['resumen_alertas']) && intval($_GET['resumen_alertas']) === 1;
        $resumen_panel = isset($_GET['resumen_panel']) && intval($_GET['resumen_panel']) === 1;
        $listado_ligero = isset($_GET['light']) && intval($_GET['light']) === 1;
        $usePagination = isset($_GET['paginated']) && intval($_GET['paginated']) === 1;
        $solo_visibles_panel = isset($_GET['solo_visibles_panel']) && intval($_GET['solo_visibles_panel']) === 1;
        $orden_id = isset($_GET['orden_id']) ? intval($_GET['orden_id']) : 0;
        $cotizacion_id_filtro = isset($_GET['cotizacion_id']) ? intval($_GET['cotizacion_id']) : 0;
        $page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
        $limit = isset($_GET['limit']) ? max(1, intval($_GET['limit'])) : 10;
        $limit = min($limit, 50);
        $offset = ($page - 1) * $limit;
        $filtro_fecha_desde = isset($_GET['filtro_fecha_desde']) ? trim((string)$_GET['filtro_fecha_desde']) : '';
        $filtro_fecha_hasta = isset($_GET['filtro_fecha_hasta']) ? trim((string)$_GET['filtro_fecha_hasta']) : '';
        $filtro_programacion = isset($_GET['filtro_programacion']) ? trim((string)$_GET['filtro_programacion']) : '';
        $filtro_estado_programacion = isset($_GET['filtro_estado_programacion']) ? trim((string)$_GET['filtro_estado_programacion']) : '';
        $filtro_busqueda = isset($_GET['filtro_busqueda']) ? trim((string)$_GET['filtro_busqueda']) : '';
        if ($solo_visibles_panel && !$estado) {
            $estado = 'pendiente';
        }
        $filtroProgramacionMeta = ol_resolver_filtro_programacion($filtro_programacion, $filtro_fecha_desde, $filtro_fecha_hasta, $solo_visibles_panel);
        $filtroEstadoProgramacionNorm = ol_resolver_filtro_estado_reprogramacion($filtro_estado_programacion);

        if ($vista === 'permiso_consulta') {
            if (!$consulta_id || $consulta_id <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'consulta_id es requerido']);
                break;
            }

            $stmtConsulta = $conn->prepare('SELECT id FROM consultas WHERE id = ? LIMIT 1');
            if (!$stmtConsulta) {
                http_response_code(500);
                echo json_encode(['success' => false, 'error' => 'No se pudo validar la consulta']);
                break;
            }

            $stmtConsulta->bind_param('i', $consulta_id);
            $stmtConsulta->execute();
            $rowConsulta = $stmtConsulta->get_result()->fetch_assoc();
            $stmtConsulta->close();

            if (!$rowConsulta) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Consulta no encontrada']);
                break;
            }

            $canRead = true;
            $canWrite = true;
            if ($esSesionMedico) {
                $canRead = ol_medico_tiene_acceso_consulta($conn, $consulta_id, $medicoSesionId, 'read');
                $canWrite = ol_medico_tiene_acceso_consulta($conn, $consulta_id, $medicoSesionId, 'write');
            }

            echo json_encode([
                'success' => true,
                'consulta_id' => $consulta_id,
                'is_medico_session' => $esSesionMedico,
                'can_read' => $canRead,
                'can_write' => $canWrite,
                'error' => $canWrite ? null : 'No autorizado para crear órdenes en consultas de otro médico',
            ]);
            break;
        }

        // En endpoints por consulta, el médico debe ser dueño de la consulta solicitada.
        // Esto evita exposición cruzada y permite relajar filtros por fila cuando la orden
        // heredada no tiene medico resoluble por joins.
        if ($esSesionMedico && $consulta_id && $consulta_id > 0) {
            if (!ol_medico_tiene_acceso_consulta($conn, $consulta_id, $medicoSesionId, 'read')) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'No autorizado para ver órdenes de esta consulta']);
                break;
            }
        }

        // Vista ligera para HC: evita joins/subconsultas pesadas del listado general
        // y retorna solo lo necesario para panel/impresión por consulta.
        if ($vista === 'hc_fast' && $consulta_id && $consulta_id > 0) {
            $sqlFast = 'SELECT * FROM ordenes_laboratorio WHERE consulta_id = ?';
            $typesFast = 'i';
            $paramsFast = [$consulta_id];

            if (!empty($estado)) {
                $sqlFast .= ' AND estado = ?';
                $typesFast .= 's';
                $paramsFast[] = $estado;
            }

            $sqlFast .= ' ORDER BY fecha DESC, id DESC';
            if ($usePagination && !$resumen_alertas) {
                $sqlFast .= ' LIMIT ? OFFSET ?';
                $typesFast .= 'ii';
                $paramsFast[] = $limit;
                $paramsFast[] = $offset;
            }

            $stmtFast = $conn->prepare($sqlFast);
            if (!$stmtFast) {
                http_response_code(500);
                echo json_encode(['success' => false, 'error' => 'No se pudo preparar listado rápido de órdenes']);
                break;
            }

            $stmtFast->bind_param($typesFast, ...$paramsFast);
            $stmtFast->execute();
            $rowsFast = $stmtFast->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmtFast->close();

            $allExamIds = [];
            $allCotizacionIdsFast = [];
            $examIdsByOrder = [];
            foreach ($rowsFast as $rowFast) {
                $orderId = intval($rowFast['id'] ?? 0);
                if ($orderId <= 0) {
                    continue;
                }
                $cotizIdRow = intval($rowFast['cotizacion_id'] ?? 0);
                if ($cotizIdRow > 0) {
                    $allCotizacionIdsFast[] = $cotizIdRow;
                }
            }

            $labActivosPorCotizacionFast = ol_cotizacion_examenes_laboratorio_activos($conn, $allCotizacionIdsFast);

            foreach ($rowsFast as $rowFast) {
                $orderId = intval($rowFast['id'] ?? 0);
                if ($orderId <= 0) {
                    continue;
                }
                $cotizIdRow = intval($rowFast['cotizacion_id'] ?? 0);
                $labActivosRow = $cotizIdRow > 0 ? ($labActivosPorCotizacionFast[$cotizIdRow] ?? null) : null;
                $decoded = json_decode((string)($rowFast['examenes'] ?? '[]'), true);
                $ids = ol_normalize_examenes_ids(is_array($decoded) ? $decoded : []);
                if (is_array($labActivosRow)) {
                    $ids = array_values(array_filter($ids, function ($eid) use ($labActivosRow) {
                        $eid = intval($eid);
                        return $eid > 0 && isset($labActivosRow[$eid]);
                    }));
                }
                $examIdsByOrder[$orderId] = $ids;
                foreach ($ids as $eid) {
                    $allExamIds[] = $eid;
                }
            }

            $snapshot = ol_build_examenes_snapshot($conn, array_values(array_unique($allExamIds)));
            $snapshotById = [];
            foreach ($snapshot as $sx) {
                $sid = intval($sx['id'] ?? 0);
                if ($sid > 0) {
                    $snapshotById[$sid] = $sx;
                }
            }

            $ordenesFast = [];
            foreach ($rowsFast as $rowFast) {
                $orderId = intval($rowFast['id'] ?? 0);
                $ids = $examIdsByOrder[$orderId] ?? [];
                $detalles = [];
                foreach ($ids as $eid) {
                    if (isset($snapshotById[$eid])) {
                        $detalles[] = $snapshotById[$eid];
                    } else {
                        $detalles[] = [
                            'id' => $eid,
                            'nombre' => 'Examen ' . $eid,
                            'descripcion' => 'Examen ' . $eid,
                            'valores_referenciales' => [],
                        ];
                    }
                }

                $rowFast['examenes'] = $detalles;
                $rowFast['estado_visual'] = (string)($rowFast['estado'] ?? '');
                $rowFast['registrado_por'] = '';
                $rowFast['origen_solicitud'] = !empty($rowFast['cotizacion_id']) ? 'cotizacion' : 'manual_consulta';
                $ordenesFast[] = $rowFast;
            }

            $payloadFast = ['success' => true, 'ordenes' => $ordenesFast];
            if ($usePagination && !$resumen_alertas) {
                $payloadFast['page'] = $page;
                $payloadFast['limit'] = $limit;
                $payloadFast['total'] = count($ordenesFast);
            }

            echo json_encode($payloadFast);
            break;
        }

        // Fast path: si no hay órdenes, evitar consultas/joins pesados.
        $resQuickCount = $conn->query('SELECT COUNT(*) AS total FROM ordenes_laboratorio');
        $totalQuick = $resQuickCount ? intval(($resQuickCount->fetch_assoc()['total'] ?? 0)) : 0;
        if ($totalQuick === 0) {
            if ($resumen_alertas) {
                $payloadEmptyAlerts = ['vencido' => 0, 'por_vencer' => 0, 'en_tiempo' => 0, 'total' => 0];
                ol_log_slow_request($requestStartedAt, 'GET', 'fast_path_empty_resumen');
                echo json_encode($payloadEmptyAlerts);
                break;
            }

            $payloadEmpty = ['success' => true, 'ordenes' => []];
            if ($usePagination) {
                $payloadEmpty['total'] = 0;
                $payloadEmpty['page'] = $page;
                $payloadEmpty['limit'] = $limit;
            }
            ol_log_slow_request($requestStartedAt, 'GET', 'fast_path_empty_list');
            echo json_encode($payloadEmpty);
            break;
        }

        if ($resumen_panel) {
            $sqlResumenPanel = "SELECT
                    COUNT(*) AS total,
                    SUM(CASE WHEN o.estado = 'pendiente' THEN 1 ELSE 0 END) AS pendientes,
                    SUM(CASE WHEN o.estado = 'completado' THEN 1 ELSE 0 END) AS completadas,
                    SUM(CASE WHEN DATE(o.fecha) = CURDATE() THEN 1 ELSE 0 END) AS hoy
                FROM ordenes_laboratorio o
                WHERE 1=1";
            $paramsResumen = [];
            $typesResumen = '';

            if ($estado) {
                $sqlResumenPanel .= ' AND o.estado = ?';
                $paramsResumen[] = $estado;
                $typesResumen .= 's';
            }
            if ($solo_visibles_panel && !$estado) {
                $sqlResumenPanel .= " AND o.estado <> 'cancelada'";
            }
            if ($consulta_id) {
                $sqlResumenPanel .= ' AND o.consulta_id = ?';
                $paramsResumen[] = $consulta_id;
                $typesResumen .= 'i';
            }
            if ($orden_id > 0) {
                $sqlResumenPanel .= ' AND o.id = ?';
                $paramsResumen[] = $orden_id;
                $typesResumen .= 'i';
            }
            if ($cotizacion_id_filtro > 0) {
                $sqlResumenPanel .= ' AND o.cotizacion_id = ?';
                $paramsResumen[] = $cotizacion_id_filtro;
                $typesResumen .= 'i';
            }
            $stmtResumenPanel = $conn->prepare($sqlResumenPanel);
            if (!$stmtResumenPanel) {
                http_response_code(500);
                echo json_encode(['success' => false, 'error' => 'No se pudo calcular el resumen del panel']);
                break;
            }
            if (!empty($paramsResumen)) {
                $stmtResumenPanel->bind_param($typesResumen, ...$paramsResumen);
            }
            $stmtResumenPanel->execute();
            $resumenRow = $stmtResumenPanel->get_result()->fetch_assoc();
            $stmtResumenPanel->close();

            ol_log_slow_request($requestStartedAt, 'GET', 'resumen_panel');
            echo json_encode([
                'success' => true,
                'total' => intval($resumenRow['total'] ?? 0),
                'pendientes' => intval($resumenRow['pendientes'] ?? 0),
                'completadas' => intval($resumenRow['completadas'] ?? 0),
                'hoy' => intval($resumenRow['hoy'] ?? 0),
            ]);
            break;
        }

        // Verificar si cotizaciones_detalle tiene columna derivado
        $hasDerivadoCol = false;
        $hasDerivadoCol = ol_column_exists($conn, 'cotizaciones_detalle', 'derivado');
        $derivadoExpr = $hasDerivadoCol
            ? "(SELECT IF(COUNT(*) > 0, 1, 0) FROM cotizaciones_detalle cd WHERE cd.cotizacion_id = o.cotizacion_id AND cd.derivado = 1)"
            : "0";

        // Cama del paciente hospitalizado (solo si existen la columna y las tablas del módulo 'hospitalizacion').
        $hospDisponible = ol_column_exists($conn, 'ordenes_laboratorio', 'hospitalizacion_id')
            && ol_table_exists($conn, 'hospitalizaciones') && ol_table_exists($conn, 'hospitalizacion_camas');
        $hospSelect = $hospDisponible ? ', hcama.codigo AS hosp_cama, hosp_o.estado AS hosp_estado' : '';
        $hospJoin = $hospDisponible ? ' LEFT JOIN hospitalizaciones hosp_o ON hosp_o.id = o.hospitalizacion_id LEFT JOIN hospitalizacion_camas hcama ON hcama.id = hosp_o.cama_id' : '';
        $soloHospitalizados = $hospDisponible && isset($_GET['solo_hospitalizados']) && intval($_GET['solo_hospitalizados']) === 1;

        $sql = "SELECT o.*, 
                    COALESCE(o.consulta_id, cd_ref.consulta_ref_id) AS consulta_id_ref,
                    IFNULL(p2.id, IFNULL(p.id, p_ref.id)) AS paciente_id_ref,
                    IFNULL(p2.nombre, IFNULL(p.nombre, p_ref.nombre)) AS paciente_nombre, 
                    IFNULL(p2.apellido, IFNULL(p.apellido, p_ref.apellido)) AS paciente_apellido, 
                    IFNULL(p2.sexo, IFNULL(p.sexo, p_ref.sexo)) AS paciente_sexo,
                    IFNULL(p2.edad, IFNULL(p.edad, p_ref.edad)) AS paciente_edad,
                    m.nombre AS medico_nombre, 
                    m.apellido AS medico_apellido,
                    ct.numero_comprobante AS cotizacion_numero,
                    ct.estado AS cotizacion_estado,
                    COALESCE(ct.total_pagado, 0) AS cotizacion_total_pagado,
                    ct.usuario_id AS cotizacion_usuario_id,
                    u_ct.nombre AS cotizacion_usuario_nombre,
                    $derivadoExpr AS tiene_derivados$hospSelect
                FROM ordenes_laboratorio o 
                LEFT JOIN consultas c ON o.consulta_id = c.id 
                LEFT JOIN (
                    SELECT cotizacion_id, MAX(consulta_id) AS consulta_ref_id
                    FROM cotizaciones_detalle
                    WHERE consulta_id IS NOT NULL AND consulta_id > 0
                    GROUP BY cotizacion_id
                ) cd_ref ON cd_ref.cotizacion_id = o.cotizacion_id
                LEFT JOIN consultas c_ref ON c_ref.id = cd_ref.consulta_ref_id
                LEFT JOIN pacientes p ON c.paciente_id = p.id 
                LEFT JOIN pacientes p_ref ON c_ref.paciente_id = p_ref.id
                LEFT JOIN pacientes p2 ON o.paciente_id = p2.id 
                LEFT JOIN cotizaciones ct ON o.cotizacion_id = ct.id
                LEFT JOIN usuarios u_ct ON u_ct.id = ct.usuario_id
                LEFT JOIN medicos m ON m.id = COALESCE(c.medico_id, c_ref.medico_id)$hospJoin
                WHERE 1=1";
        $params = [];
        $types = '';
        if ($soloHospitalizados) {
            $sql .= ' AND o.hospitalizacion_id IS NOT NULL';
        }
        if ($estado) {
            $sql .= ' AND o.estado = ?';
            $params[] = $estado;
            $types .= 's';
        }
        if ($solo_visibles_panel && !$estado) {
            $sql .= " AND o.estado <> 'cancelada'";
        }
        if ($consulta_id) {
            // Regla estricta HC: solo órdenes ligadas explícitamente a la consulta actual.
            $sql .= ' AND o.consulta_id = ?';
            $params[] = $consulta_id;
            $types .= 'i';
        }
        if ($orden_id > 0) {
            $sql .= ' AND o.id = ?';
            $params[] = $orden_id;
            $types .= 'i';
        }
        if ($cotizacion_id_filtro > 0) {
            $sql .= ' AND o.cotizacion_id = ?';
            $params[] = $cotizacion_id_filtro;
            $types .= 'i';
        }
        if ($esSesionMedico && $consulta_id) {
            $sql .= ' AND COALESCE('
                . ' (SELECT MAX(cd_hc.medico_id) FROM cotizaciones_detalle cd_hc'
                . '   WHERE cd_hc.cotizacion_id = o.cotizacion_id'
                . '     AND cd_hc.consulta_id = o.consulta_id'
                . '     AND LOWER(TRIM(cd_hc.servicio_tipo)) = "laboratorio"'
                . '     AND cd_hc.medico_id IS NOT NULL'
                . '     AND cd_hc.medico_id > 0),'
                . ' c.medico_id, c_ref.medico_id'
                . ' ) = ?';
            $params[] = $medicoSesionId;
            $types .= 'i';
        }
        if ($filtro_busqueda !== '') {
            $sql .= ' AND (
                CONCAT(IFNULL(p2.nombre, p.nombre), " ", IFNULL(p2.apellido, p.apellido)) LIKE ?
                OR CONCAT(IFNULL(m.nombre, ""), " ", IFNULL(m.apellido, "")) LIKE ?
                OR IFNULL(p2.nombre, p.nombre) LIKE ?
                OR IFNULL(p2.apellido, p.apellido) LIKE ?
                OR IFNULL(m.nombre, "") LIKE ?
                OR IFNULL(m.apellido, "") LIKE ?
                OR IFNULL(p2.dni, p.dni) LIKE ?
                OR IFNULL(p2.historia_clinica, p.historia_clinica) LIKE ?
            )';
            $searchLike = '%' . $filtro_busqueda . '%';
            $params[] = $searchLike;
            $params[] = $searchLike;
            $params[] = $searchLike;
            $params[] = $searchLike;
            $params[] = $searchLike;
            $params[] = $searchLike;
            $params[] = $searchLike;
            $params[] = $searchLike;
            $types .= 'ssssssss';
        }
        if ($esSesionMedico && !$consulta_id) {
            // Tercer camino para ordenes de contrato sin consulta_id directo:
            // resolver medico_id via agenda_contrato → consultas.
            $sql .= ' AND COALESCE(c.medico_id, c_ref.medico_id,'
                . ' (SELECT c_ag.medico_id FROM cotizaciones_detalle cd_m'
                . '  INNER JOIN agenda_contrato ac_m'
                . '      ON ac_m.contrato_paciente_id = cd_m.contrato_paciente_id'
            . '     AND LOWER(TRIM(ac_m.servicio_tipo)) COLLATE utf8mb4_general_ci = LOWER(TRIM(cd_m.servicio_tipo)) COLLATE utf8mb4_general_ci'
                . '     AND ac_m.servicio_id = cd_m.servicio_id'
                . '  INNER JOIN consultas c_ag ON c_ag.id = ac_m.consulta_id'
                . '  WHERE cd_m.cotizacion_id = o.cotizacion_id AND cd_m.contrato_paciente_id > 0'
                . '    AND ac_m.consulta_id > 0 LIMIT 1)'
                . ') = ?';
            $params[] = $medicoSesionId;
            $types .= 'i';
        }

        $sqlCount = "SELECT COUNT(*) AS total
                FROM ordenes_laboratorio o
                LEFT JOIN consultas c ON o.consulta_id = c.id
                LEFT JOIN (
                    SELECT cotizacion_id, MAX(consulta_id) AS consulta_ref_id
                    FROM cotizaciones_detalle
                    WHERE consulta_id IS NOT NULL AND consulta_id > 0
                    GROUP BY cotizacion_id
                ) cd_ref ON cd_ref.cotizacion_id = o.cotizacion_id
                LEFT JOIN consultas c_ref ON c_ref.id = cd_ref.consulta_ref_id
                LEFT JOIN pacientes p ON c.paciente_id = p.id
                LEFT JOIN pacientes p_ref ON c_ref.paciente_id = p_ref.id
                LEFT JOIN pacientes p2 ON o.paciente_id = p2.id
                LEFT JOIN cotizaciones ct ON o.cotizacion_id = ct.id
                LEFT JOIN medicos m ON m.id = COALESCE(c.medico_id, c_ref.medico_id)
                WHERE 1=1";
        if ($soloHospitalizados) {
            $sqlCount .= ' AND o.hospitalizacion_id IS NOT NULL';
        }
        if ($estado) {
            $sqlCount .= ' AND o.estado = ?';
        }
        if ($solo_visibles_panel && !$estado) {
            $sqlCount .= " AND o.estado <> 'cancelada'";
        }
        if ($consulta_id) {
            $sqlCount .= ' AND o.consulta_id = ?';
        }
        if ($orden_id > 0) {
            $sqlCount .= ' AND o.id = ?';
        }
        if ($cotizacion_id_filtro > 0) {
            $sqlCount .= ' AND o.cotizacion_id = ?';
        }
        if ($esSesionMedico && $consulta_id) {
            $sqlCount .= ' AND COALESCE('
                . ' (SELECT MAX(cd_hc.medico_id) FROM cotizaciones_detalle cd_hc'
                . '   WHERE cd_hc.cotizacion_id = o.cotizacion_id'
                . '     AND cd_hc.consulta_id = o.consulta_id'
                . '     AND LOWER(TRIM(cd_hc.servicio_tipo)) = "laboratorio"'
                . '     AND cd_hc.medico_id IS NOT NULL'
                . '     AND cd_hc.medico_id > 0),'
                . ' c.medico_id, c_ref.medico_id'
                . ' ) = ?';
        }
        if ($filtro_busqueda !== '') {
            $sqlCount .= ' AND (
                CONCAT(IFNULL(p2.nombre, p.nombre), " ", IFNULL(p2.apellido, p.apellido)) LIKE ?
                OR CONCAT(IFNULL(m.nombre, ""), " ", IFNULL(m.apellido, "")) LIKE ?
                OR IFNULL(p2.nombre, p.nombre) LIKE ?
                OR IFNULL(p2.apellido, p.apellido) LIKE ?
                OR IFNULL(m.nombre, "") LIKE ?
                OR IFNULL(m.apellido, "") LIKE ?
                OR IFNULL(p2.dni, p.dni) LIKE ?
                OR IFNULL(p2.historia_clinica, p.historia_clinica) LIKE ?
            )';
        }
        if ($esSesionMedico && !$consulta_id) {
            $sqlCount .= ' AND COALESCE(c.medico_id, c_ref.medico_id,'
                . ' (SELECT c_ag.medico_id FROM cotizaciones_detalle cd_m'
                . '  INNER JOIN agenda_contrato ac_m'
                . '      ON ac_m.contrato_paciente_id = cd_m.contrato_paciente_id'
            . '     AND LOWER(TRIM(ac_m.servicio_tipo)) COLLATE utf8mb4_general_ci = LOWER(TRIM(cd_m.servicio_tipo)) COLLATE utf8mb4_general_ci'
                . '     AND ac_m.servicio_id = cd_m.servicio_id'
                . '  INNER JOIN consultas c_ag ON c_ag.id = ac_m.consulta_id'
                . '  WHERE cd_m.cotizacion_id = o.cotizacion_id AND cd_m.contrato_paciente_id > 0'
                . '    AND ac_m.consulta_id > 0 LIMIT 1)'
                . ') = ?';
        }

        $totalRegistros = 0;
        $paginateInPhp = $usePagination && $solo_visibles_panel && !$resumen_alertas;
        if ($usePagination && !$resumen_alertas && !$paginateInPhp) {
            $stmtCount = $conn->prepare($sqlCount);
            if ($stmtCount) {
                if ($params) {
                    $stmtCount->bind_param($types, ...$params);
                }
                $stmtCount->execute();
                $rowCount = $stmtCount->get_result()->fetch_assoc();
                $stmtCount->close();
                $totalRegistros = intval($rowCount['total'] ?? 0);
            }
        }

        $sql .= ' ORDER BY o.fecha DESC, o.id DESC';
        if ($usePagination && !$resumen_alertas && !$paginateInPhp) {
            $sql .= ' LIMIT ? OFFSET ?';
        }

        $execTypes = $types;
        $execParams = $params;
        if ($usePagination && !$resumen_alertas && !$paginateInPhp) {
            $execTypes .= 'ii';
            $execParams[] = $limit;
            $execParams[] = $offset;
        }

        $stmt = $conn->prepare($sql);
        if ($execParams) {
            $stmt->bind_param($execTypes, ...$execParams);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        $rowsBase = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();
        $cotizacionesRowsBase = array_values(array_unique(array_filter(array_map('intval', array_column($rowsBase, 'cotizacion_id')), function ($id) {
            return $id > 0;
        })));
        $mapFechasProgramadasLab = ol_mapa_fechas_programadas_laboratorio($conn, $cotizacionesRowsBase);
        $mapReprogramacionesLab = ol_mapa_reprogramaciones_laboratorio($conn, $cotizacionesRowsBase);

        if ($resumen_alertas) {
            $allOrderIds = [];
            $examIdsByOrder = [];
            foreach ($rowsBase as $rowBase) {
                $orderId = intval($rowBase['id'] ?? 0);
                if ($orderId <= 0) {
                    continue;
                }
                $allOrderIds[] = $orderId;
                $decodedExam = json_decode((string)($rowBase['examenes'] ?? '[]'), true);
                $examIdsByOrder[$orderId] = ol_normalize_examenes_ids(is_array($decodedExam) ? $decodedExam : []);
            }

            $resultadoPorOrden = [];
            $allOrderIds = array_values(array_unique($allOrderIds));
            if (!empty($allOrderIds)) {
                $placeholders = implode(',', array_fill(0, count($allOrderIds), '?'));
                $sqlResultados = "SELECT orden_id, resultados, fecha FROM resultados_laboratorio WHERE orden_id IN ($placeholders) ORDER BY orden_id ASC, id DESC";
                $stmtResultados = $conn->prepare($sqlResultados);
                if ($stmtResultados) {
                    $stmtResultados->bind_param(str_repeat('i', count($allOrderIds)), ...$allOrderIds);
                    $stmtResultados->execute();
                    $rowsResultados = $stmtResultados->get_result()->fetch_all(MYSQLI_ASSOC);
                    $stmtResultados->close();

                    foreach ($rowsResultados as $rr) {
                        $oid = intval($rr['orden_id'] ?? 0);
                        if ($oid > 0 && !isset($resultadoPorOrden[$oid])) {
                            $resultadoPorOrden[$oid] = $rr;
                        }
                    }
                }
            }

            $totalesAlertas = [
                'vencido' => 0,
                'por_vencer' => 0,
                'en_tiempo' => 0,
                'total' => 0,
            ];

            foreach ($rowsBase as $rowBase) {
                $orderId = intval($rowBase['id'] ?? 0);
                if ($orderId <= 0) {
                    continue;
                }
                $fechaOperativaMeta = ol_resolver_fecha_programada_operativa($rowBase, $mapFechasProgramadasLab);
                $rowBase['fecha_programada_operativa'] = $fechaOperativaMeta['fecha'];
                $rowBase['fecha_programada_operativa_hora'] = $fechaOperativaMeta['fecha_hora'] ?? null;
                $rowBase['hora_referencia_visita'] = $fechaOperativaMeta['hora_referencia_visita'] ?? null;
                $rowBase['origen_fecha_programada_operativa'] = $fechaOperativaMeta['origen'] ?? 'fallback_historico';
                $rowBase['cotizacion_id_agenda_origen'] = $fechaOperativaMeta['cotizacion_id_agenda'] ?? null;
                $rowBase['fecha_historica_orden'] = $rowBase['fecha'] ?? null;
                $rowBase['fecha_programada_fallback_historico'] = intval($fechaOperativaMeta['fallback_historico'] ?? 1);
                if (!ol_match_programacion_orden($rowBase, $filtroProgramacionMeta)) {
                    continue;
                }
                $metaReprogBase = ol_resolver_reprogramacion_orden($rowBase, $mapReprogramacionesLab);
                if ($filtroEstadoProgramacionNorm === 'reprogramadas' && !$metaReprogBase['es_reprogramada']) {
                    continue;
                }
                if ($filtroEstadoProgramacionNorm === 'programadas_originalmente' && $metaReprogBase['es_reprogramada']) {
                    continue;
                }
                $resultadoRow = $resultadoPorOrden[$orderId] ?? null;
                $resultadosJson = null;
                if ($resultadoRow && isset($resultadoRow['resultados'])) {
                    $decoded = json_decode((string)$resultadoRow['resultados'], true);
                    $resultadosJson = is_array($decoded) ? $decoded : null;
                }
                $baseTs = pick_alarm_base_ts($resultadoRow, $rowBase['fecha'] ?? null);
                $alarmSummary = calculate_alarm_summary($resultadosJson, $examIdsByOrder[$orderId] ?? [], $baseTs);
                $totalesAlertas['vencido'] += intval($alarmSummary['alerta_vencido'] ?? 0);
                $totalesAlertas['por_vencer'] += intval($alarmSummary['alerta_por_vencer'] ?? 0);
                $totalesAlertas['en_tiempo'] += intval($alarmSummary['alerta_en_tiempo'] ?? 0);
            }

            $totalesAlertas['total'] = intval($totalesAlertas['vencido']) + intval($totalesAlertas['por_vencer']) + intval($totalesAlertas['en_tiempo']);
            ol_log_slow_request($requestStartedAt, 'GET', 'resumen_alertas');
            echo json_encode($totalesAlertas);
            exit;
        }

        if ($listado_ligero) {
            $allOrderIds = [];
            $allExamIds = [];
            $allCotizacionIdsLight = [];
            foreach ($rowsBase as $rowBase) {
                $orderId = intval($rowBase['id'] ?? 0);
                if ($orderId > 0) {
                    $allOrderIds[] = $orderId;
                }
                $cotizIdRow = intval($rowBase['cotizacion_id'] ?? 0);
                if ($cotizIdRow > 0) {
                    $allCotizacionIdsLight[] = $cotizIdRow;
                }
                $rawExam = json_decode((string)($rowBase['examenes'] ?? '[]'), true);
                if (is_array($rawExam)) {
                    foreach ($rawExam as $itExam) {
                        $eidExam = is_array($itExam) && isset($itExam['id']) ? intval($itExam['id']) : intval($itExam);
                        if ($eidExam > 0) {
                            $allExamIds[] = $eidExam;
                        }
                    }
                }
            }

            $labActivosPorCotizacionLight = ol_cotizacion_examenes_laboratorio_activos($conn, $allCotizacionIdsLight);
            $pagoLabPorCotizacionLight = ol_cotizacion_pago_laboratorio_activo($conn, $allCotizacionIdsLight);
            $allExamIds = array_values(array_unique($allExamIds));
            $catalogoLigero = [];
            if (!empty($allExamIds)) {
                $phExam = implode(',', array_fill(0, count($allExamIds), '?'));
                $sqlExamLight = "SELECT id, nombre, valores_referenciales FROM examenes_laboratorio WHERE id IN ($phExam)";
                $stmtExamLight = $conn->prepare($sqlExamLight);
                if ($stmtExamLight) {
                    $stmtExamLight->bind_param(str_repeat('i', count($allExamIds)), ...$allExamIds);
                    $stmtExamLight->execute();
                    $rowsExamLight = $stmtExamLight->get_result()->fetch_all(MYSQLI_ASSOC);
                    $stmtExamLight->close();
                    foreach ($rowsExamLight as $rx) {
                        $eid = intval($rx['id'] ?? 0);
                        if ($eid <= 0) {
                            continue;
                        }
                        $refs = decode_valores_referenciales_any($rx['valores_referenciales'] ?? []);
                        $catalogoLigero[$eid] = [
                            'nombre' => trim((string)($rx['nombre'] ?? '')),
                            'valores_referenciales' => is_array($refs) ? $refs : [],
                        ];
                    }
                }
            }

            $resultadoPorOrden = [];
            $allOrderIds = array_values(array_unique($allOrderIds));
            if (!empty($allOrderIds)) {
                $placeholders = implode(',', array_fill(0, count($allOrderIds), '?'));
                $sqlResultados = "SELECT orden_id, resultados, fecha FROM resultados_laboratorio WHERE orden_id IN ($placeholders) ORDER BY orden_id ASC, id DESC";
                $stmtResultados = $conn->prepare($sqlResultados);
                if ($stmtResultados) {
                    $stmtResultados->bind_param(str_repeat('i', count($allOrderIds)), ...$allOrderIds);
                    $stmtResultados->execute();
                    $rowsResultados = $stmtResultados->get_result()->fetch_all(MYSQLI_ASSOC);
                    $stmtResultados->close();
                    foreach ($rowsResultados as $rr) {
                        $oid = intval($rr['orden_id'] ?? 0);
                        if ($oid > 0 && !isset($resultadoPorOrden[$oid])) {
                            $resultadoPorOrden[$oid] = $rr;
                        }
                    }
                }
            }

            $ordenesLigero = [];
            foreach ($rowsBase as $row) {
                $orderId = intval($row['id'] ?? 0);
                $cotizIdRow = intval($row['cotizacion_id'] ?? 0);
                $labActivosRow = $cotizIdRow > 0 ? ($labActivosPorCotizacionLight[$cotizIdRow] ?? null) : null;
                $pagoLabRow = $cotizIdRow > 0 ? ($pagoLabPorCotizacionLight[$cotizIdRow] ?? null) : null;
                $rawExamenes = json_decode((string)($row['examenes'] ?? '[]'), true);
                if (!is_array($rawExamenes)) {
                    $rawExamenes = [];
                }

                $examIds = [];
                $examenesSalida = [];
                $detalleProgreso = [];
                foreach ($rawExamenes as $it) {
                    $eid = is_array($it) && isset($it['id']) ? intval($it['id']) : intval($it);
                    if ($eid <= 0) {
                        continue;
                    }
                    if (is_array($labActivosRow) && !isset($labActivosRow[$eid])) {
                        continue;
                    }
                    if (!in_array($eid, $examIds, true)) {
                        $examIds[] = $eid;
                    }

                    $nombre = '';
                    $descripcion = '';
                    $valoresRefs = [];
                    if (is_array($it)) {
                        $nombre = trim((string)($it['snapshot_nombre'] ?? $it['descripcion_snapshot'] ?? $it['nombre'] ?? $it['descripcion'] ?? ''));
                        $descripcion = trim((string)($it['descripcion_snapshot'] ?? $it['descripcion'] ?? $it['nombre'] ?? ''));
                        if (isset($it['snapshot_json']) && is_array($it['snapshot_json'])) {
                            $snap = $it['snapshot_json'];
                            if ($nombre === '') {
                                $nombre = trim((string)($snap['nombre'] ?? $snap['descripcion'] ?? ''));
                            }
                            if ($descripcion === '') {
                                $descripcion = trim((string)($snap['descripcion'] ?? $snap['nombre'] ?? ''));
                            }
                            if (isset($snap['valores_referenciales']) && is_array($snap['valores_referenciales'])) {
                                $valoresRefs = $snap['valores_referenciales'];
                            }
                        }
                        if (empty($valoresRefs) && isset($it['valores_referenciales']) && is_array($it['valores_referenciales'])) {
                            $valoresRefs = $it['valores_referenciales'];
                        }
                    }

                    if ($nombre === '') {
                        $nombre = trim((string)($catalogoLigero[$eid]['nombre'] ?? ''));
                    }
                    if ($nombre === '') {
                        $nombre = 'Examen ' . $eid;
                    }
                    if ($descripcion === '') {
                        $descripcion = $nombre;
                    }

                    $examenesSalida[] = [
                        'id' => $eid,
                        'nombre' => $nombre,
                        'descripcion' => $descripcion,
                    ];

                    if (!empty($valoresRefs)) {
                        $detalleProgreso[] = [
                            'id' => $eid,
                            'valores_referenciales' => $valoresRefs,
                        ];
                    } elseif (!empty($catalogoLigero[$eid]['valores_referenciales'])) {
                        $detalleProgreso[] = [
                            'id' => $eid,
                            'valores_referenciales' => $catalogoLigero[$eid]['valores_referenciales'],
                        ];
                    }
                }

                if ($solo_visibles_panel && empty($examIds)) {
                    continue;
                }

                $resultadoRow = $resultadoPorOrden[$orderId] ?? null;
                $resultadosJson = null;
                if ($resultadoRow && isset($resultadoRow['resultados'])) {
                    $decoded = json_decode((string)$resultadoRow['resultados'], true);
                    $resultadosJson = is_array($decoded) ? $decoded : null;
                }

                $baseTs = pick_alarm_base_ts($resultadoRow, $row['fecha'] ?? null);
                $alarmSummary = calculate_alarm_summary($resultadosJson, $examIds, $baseTs);
                $progressSummary = calculate_exam_progress_summary($resultadosJson, $examIds, $detalleProgreso);

                $row['examenes'] = $examenesSalida;
                $fechaOperativaMeta = ol_resolver_fecha_programada_operativa($row, $mapFechasProgramadasLab);
                $row['fecha_programada_operativa'] = $fechaOperativaMeta['fecha'];
                $row['fecha_programada_operativa_hora'] = $fechaOperativaMeta['fecha_hora'] ?? null;
                $row['hora_referencia_visita'] = $fechaOperativaMeta['hora_referencia_visita'] ?? null;
                $row['origen_fecha_programada_operativa'] = $fechaOperativaMeta['origen'] ?? 'fallback_historico';
                $row['cotizacion_id_agenda_origen'] = $fechaOperativaMeta['cotizacion_id_agenda'] ?? null;
                $row['fecha_programada_operativa_detalle'] = $fechaOperativaMeta['detalle'];
                $row['fecha_historica_orden'] = $row['fecha'] ?? null;
                $row['fecha_programada_fallback_historico'] = intval($fechaOperativaMeta['fallback_historico'] ?? (empty($row['fecha_programada_operativa']) ? 1 : 0));
                $row['programacion_estado'] = ol_clasificar_programacion_orden($row, $filtroProgramacionMeta['hoy']);
                $metaReprog = ol_resolver_reprogramacion_orden($row, $mapReprogramacionesLab);
                $row['fecha_reprogramada'] = $metaReprog['es_reprogramada'];
                $row['cantidad_reprogramaciones'] = intval($metaReprog['cantidad'] ?? 0);
                $ultimaReprog = is_array($metaReprog['ultima'] ?? null) ? $metaReprog['ultima'] : [];
                $row['fecha_anterior_reprogramacion'] = trim((string)($ultimaReprog['fecha_anterior'] ?? ''));
                $row['fecha_nueva_reprogramacion'] = trim((string)($ultimaReprog['fecha_nueva'] ?? ''));
                $row['hora_anterior_reprogramacion'] = trim((string)($ultimaReprog['hora_anterior'] ?? ''));
                $row['hora_nueva_reprogramacion'] = trim((string)($ultimaReprog['hora_nueva'] ?? ''));
                $nombreReprograma = trim((string)($ultimaReprog['usuario_nombre'] ?? ''));
                $loginReprograma = trim((string)($ultimaReprog['usuario_login'] ?? ''));
                $row['reprogramada_por'] = $nombreReprograma !== '' ? $nombreReprograma : $loginReprograma;
                $row['reprogramada_en'] = trim((string)($ultimaReprog['created_at'] ?? ''));
                $row['motivo_reprogramacion'] = trim((string)($ultimaReprog['motivo'] ?? ''));
                $row['reprogramacion_historial'] = $metaReprog['historial'] ?? [];
                $row['alarmas_activas'] = $alarmSummary['alarmas_activas'];
                $row['alarmas_vencidas'] = $alarmSummary['alarmas_vencidas'];
                $row['alarmas_vencidas_detalle'] = $alarmSummary['alarmas_vencidas_detalle'];
                $row['alerta_estado'] = $alarmSummary['alerta_estado'];
                $row['alerta_vencido'] = $alarmSummary['alerta_vencido'];
                $row['alerta_por_vencer'] = $alarmSummary['alerta_por_vencer'];
                $row['alerta_en_tiempo'] = $alarmSummary['alerta_en_tiempo'];
                $row['alerta_total'] = $alarmSummary['alerta_total'];
                $row['analisis_totales'] = $progressSummary['total'];
                $row['analisis_completos'] = $progressSummary['completos'];
                $row['progreso_porcentaje'] = $progressSummary['porcentaje'];

                if (($row['estado'] ?? '') !== 'cancelada' && $progressSummary['total'] > 0) {
                    $row['estado_visual'] = $progressSummary['completos'] >= $progressSummary['total'] ? 'completado' : 'pendiente';
                } else {
                    $row['estado_visual'] = $row['estado'];
                }

                if (!ol_match_programacion_orden($row, $filtroProgramacionMeta)) {
                    continue;
                }
                if ($filtroEstadoProgramacionNorm === 'reprogramadas' && !$metaReprog['es_reprogramada']) {
                    continue;
                }
                if ($filtroEstadoProgramacionNorm === 'programadas_originalmente' && $metaReprog['es_reprogramada']) {
                    continue;
                }

                if (is_array($pagoLabRow)) {
                    $row['cotizacion_pago_id'] = intval($pagoLabRow['cotizacion_pago_id'] ?? 0);
                    $row['cotizacion_estado_pago'] = (string)($pagoLabRow['cotizacion_estado_pago'] ?? '');
                    $row['cotizacion_saldo_pendiente_pago'] = round((float)($pagoLabRow['cotizacion_saldo_pendiente_pago'] ?? 0), 2);
                    $row['cotizacion_total_pagado_pago'] = round((float)($pagoLabRow['cotizacion_total_pagado_pago'] ?? 0), 2);
                } else {
                    $row['cotizacion_pago_id'] = $cotizIdRow;
                    $row['cotizacion_estado_pago'] = (string)($row['cotizacion_estado'] ?? '');
                    $row['cotizacion_saldo_pendiente_pago'] = round((float)($row['cotizacion_saldo_pendiente'] ?? 0), 2);
                    $row['cotizacion_total_pagado_pago'] = round((float)($row['cotizacion_total_pagado'] ?? 0), 2);
                }

                if ($filtro_alerta !== '' && in_array($filtro_alerta, ['vencido', 'por_vencer', 'en_tiempo'], true)) {
                    if ($filtro_alerta === 'vencido' && intval($row['alerta_vencido']) <= 0) {
                        continue;
                    }
                    if ($filtro_alerta === 'por_vencer' && intval($row['alerta_por_vencer']) <= 0) {
                        continue;
                    }
                    if ($filtro_alerta === 'en_tiempo' && intval($row['alerta_en_tiempo']) <= 0) {
                        continue;
                    }
                }

                $row['tiene_derivados'] = !empty($row['tiene_derivados']);

                $cotizacionId = intval($row['cotizacion_id'] ?? 0);
                $origen = $cotizacionId > 0 ? 'cotizacion' : 'manual_consulta';
                $registradoPor = trim((string)($row['cotizacion_usuario_nombre'] ?? ''));
                if ($registradoPor === '') {
                    $registradoPor = trim((string)($row['medico_nombre'] ?? '') . ' ' . (string)($row['medico_apellido'] ?? ''));
                }
                $row['origen_solicitud'] = $origen;
                $row['registrado_por'] = $registradoPor;

                $ordenesLigero[] = $row;
            }

            $totalFiltrado = count($ordenesLigero);
            $pendientesFiltradas = 0;
            $completadasFiltradas = 0;
            foreach ($ordenesLigero as $ordenTmp) {
                $estadoVisualTmp = strtolower(trim((string)($ordenTmp['estado_visual'] ?? $ordenTmp['estado'] ?? '')));
                if ($estadoVisualTmp === 'pendiente') {
                    $pendientesFiltradas++;
                } elseif ($estadoVisualTmp === 'completado') {
                    $completadasFiltradas++;
                }
            }
            $hoyFiltradas = 0;
            foreach ($ordenesLigero as $ordenTmp) {
                $fechaOpTmp = ol_fecha_operativa_orden($ordenTmp);
                if ($fechaOpTmp !== null && $fechaOpTmp === ($filtroProgramacionMeta['hoy'] ?? '')) {
                    $hoyFiltradas++;
                }
            }

            $ordenesSalida = $ordenesLigero;
            if ($paginateInPhp) {
                $totalRegistros = $totalFiltrado;
                $ordenesSalida = array_slice($ordenesLigero, $offset, $limit);
            } elseif ($usePagination) {
                $totalRegistros = max($totalRegistros, $totalFiltrado);
            }

            // Hora de llegada del paciente a ESTA orden (la marca recepcion o el laboratorista): por servicio de la cotizacion o, si no, por la consulta
            if (is_file(__DIR__ . '/modules/LlegadasPaciente.php')) {
                require_once __DIR__ . '/modules/LlegadasPaciente.php';
                LlegadasPaciente::adjuntar($conn, $ordenesSalida, function ($o) {
                    $fechaSrv = ($o['fecha_programada_operativa'] ?? '') !== '' ? $o['fecha_programada_operativa'] : ($o['fecha'] ?? '');
                    $c = LlegadasPaciente::claveServicio($o['cotizacion_id'] ?? 0, 'laboratorio', $fechaSrv);
                    return $c !== '' ? $c : LlegadasPaciente::claveConsulta($o['consulta_id'] ?? $o['consulta_id_ref'] ?? 0);
                });
                require_once __DIR__ . '/modules/MuestraLaboratorio.php';
                MuestraLaboratorio::adjuntar($conn, $ordenesSalida);
                require_once __DIR__ . '/modules/HospitalizadoMarca.php';
                HospitalizadoMarca::adjuntar($conn, $ordenesSalida);
            }

            $payloadLight = [
                'success' => true,
                'ordenes' => $ordenesSalida,
                'fecha_operativa_hoy' => $filtroProgramacionMeta['hoy'],
                'filtro_programacion_aplicado' => $filtroProgramacionMeta['modo'],
                'filtro_estado_programacion_aplicado' => $filtroEstadoProgramacionNorm,
                'rango_programacion' => [
                    'desde' => $filtroProgramacionMeta['desde'],
                    'hasta' => $filtroProgramacionMeta['hasta'],
                ],
                'contadores' => [
                    'total' => $totalFiltrado,
                    'pendientes' => $pendientesFiltradas,
                    'completadas' => $completadasFiltradas,
                    'hoy' => $hoyFiltradas,
                ],
            ];
            if ($usePagination) {
                $payloadLight['total'] = $totalRegistros;
                $payloadLight['page'] = $page;
                $payloadLight['limit'] = $limit;
            } else {
                $payloadLight['total'] = $totalFiltrado;
            }

            ol_log_slow_request($requestStartedAt, 'GET', 'listado_light');
            echo json_encode($payloadLight);
            exit;
        }

        $ordenes = [];
        $totales_alertas = [
            'vencido' => 0,
            'por_vencer' => 0,
            'en_tiempo' => 0,
            'total' => 0
        ];

        $normalizarValoresReferenciales = function ($examen) {
            $items = [];
            if (!empty($examen['valores_referenciales'])) {
                $decoded = decode_valores_referenciales_any($examen['valores_referenciales']);
                if (is_array($decoded)) {
                    foreach ($decoded as $idx => $it) {
                        if (!is_array($it)) continue;
                        $item = [];
                        $item['tipo'] = isset($it['tipo']) && $it['tipo'] !== '' ? $it['tipo'] : 'Parámetro';
                        $fallbackNombre = 'Item ' . ($idx + 1);
                        if (count($decoded) === 1 && !empty($examen['nombre'])) {
                            $fallbackNombre = $examen['nombre'];
                        }
                        $item['nombre'] = isset($it['nombre']) && trim($it['nombre']) !== ''
                            ? $it['nombre']
                            : (isset($it['titulo']) && trim($it['titulo']) !== '' ? $it['titulo'] : $fallbackNombre);
                        $item['metodologia'] = isset($it['metodologia']) ? $it['metodologia'] : '';
                        $item['unidad'] = isset($it['unidad']) ? $it['unidad'] : '';
                        $item['codigo_interno'] = isset($it['codigo_interno']) ? trim((string)$it['codigo_interno']) : '';
                        $item['opciones'] = (isset($it['opciones']) && is_array($it['opciones'])) ? $it['opciones'] : [];
                        $item['texto_por_defecto'] = isset($it['texto_por_defecto']) ? trim((string)$it['texto_por_defecto']) : '';
                        $item['referencias'] = [];
                        if (isset($it['referencias']) && is_array($it['referencias'])) {
                            foreach ($it['referencias'] as $r) {
                                if (!is_array($r)) continue;
                                $item['referencias'][] = [
                                    'valor' => $r['valor'] ?? '',
                                    'valor_min' => $r['valor_min'] ?? '',
                                    'valor_max' => $r['valor_max'] ?? '',
                                    'desc' => $r['desc'] ?? ($r['descripcion'] ?? ''),
                                    'sexo' => $r['sexo'] ?? 'cualquiera',
                                    'edad_min' => $r['edad_min'] ?? '',
                                    'edad_max' => $r['edad_max'] ?? ''
                                ];
                            }
                        }
                        if (!empty($it['min']) || !empty($it['max'])) {
                            $item['referencias'][] = [
                                'valor' => '',
                                'valor_min' => $it['min'] ?? '',
                                'valor_max' => $it['max'] ?? '',
                                'desc' => 'Rango'
                            ];
                        }
                        $item['formula'] = isset($it['formula']) ? $it['formula'] : '';
                        $item['negrita'] = !empty($it['negrita']) ? true : false;
                        $item['cursiva'] = !empty($it['cursiva']) ? true : false;
                        $item['alineacion'] = isset($it['alineacion']) ? $it['alineacion'] : 'left';
                        $item['color_texto'] = isset($it['color_texto']) ? $it['color_texto'] : '#000000';
                        $item['color_fondo'] = isset($it['color_fondo']) ? $it['color_fondo'] : '#ffffff';
                        $item['decimales'] = (isset($it['decimales']) && $it['decimales'] !== '' && is_numeric($it['decimales'])) ? intval($it['decimales']) : null;
                        $item['rows'] = (isset($it['rows']) && $it['rows'] !== '' && is_numeric($it['rows'])) ? intval($it['rows']) : null;
                        $item['orden'] = (isset($it['orden']) && is_numeric($it['orden'])) ? intval($it['orden']) : ($idx + 1);
                        $items[] = $item;
                    }
                }
            }
            $examen['valores_referenciales'] = $items;
            return $examen;
        };

        $examenesIdsPorOrden = [];
        $examenesRawPorOrden = [];
        $allExamenesIds = [];
        $allCotizacionIds = [];
        $allCobroIds = [];
        $allOrderIds = [];

        foreach ($rowsBase as $rowBase) {
            $orderId = intval($rowBase['id'] ?? 0);
            if ($orderId > 0) {
                $allOrderIds[] = $orderId;
            }

            $examenesIdsRaw = json_decode($rowBase['examenes'], true) ?: [];
            $examenesRawPorOrden[$orderId] = [];
            $examenesIds = array_values(array_filter(array_map(function ($it) {
                return is_array($it) && isset($it['id']) ? intval($it['id']) : intval($it);
            }, $examenesIdsRaw), function ($v) {
                return $v > 0;
            }));
            foreach ($examenesIdsRaw as $it) {
                if (is_array($it) && isset($it['id'])) {
                    $eid = intval($it['id']);
                    if ($eid > 0) {
                        $examenesRawPorOrden[$orderId][$eid] = $it;
                    }
                }
            }
            $examenesIdsPorOrden[$orderId] = $examenesIds;
            foreach ($examenesIds as $eid) {
                $allExamenesIds[] = $eid;
            }

            $cotizId = intval($rowBase['cotizacion_id'] ?? 0);
            if ($cotizId > 0) {
                $allCotizacionIds[] = $cotizId;
            }

            $cobroId = intval($rowBase['cobro_id'] ?? 0);
            if ($cobroId > 0) {
                $allCobroIds[] = $cobroId;
            }
        }

        $allExamenesIds = array_values(array_unique($allExamenesIds));
        $allCotizacionIds = array_values(array_unique($allCotizacionIds));
        $allCobroIds = array_values(array_unique($allCobroIds));
        $allOrderIds = array_values(array_unique($allOrderIds));
        $labActivosPorCotizacion = ol_cotizacion_examenes_laboratorio_activos($conn, $allCotizacionIds);

        $examenCatalogo = [];
        if (!empty($allExamenesIds)) {
            $placeholders = implode(',', array_fill(0, count($allExamenesIds), '?'));
            $sqlExamenes = "SELECT id, nombre, metodologia as descripcion, condicion_paciente, tiempo_resultado, valores_referenciales FROM examenes_laboratorio WHERE id IN ($placeholders)";
            $stmtExamenes = $conn->prepare($sqlExamenes);
            if ($stmtExamenes) {
                $stmtExamenes->bind_param(str_repeat('i', count($allExamenesIds)), ...$allExamenesIds);
                $stmtExamenes->execute();
                $rowsExamenes = $stmtExamenes->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmtExamenes->close();

                foreach ($rowsExamenes as $examen) {
                    $examenNormalizado = $normalizarValoresReferenciales($examen);
                    $examenCatalogo[intval($examenNormalizado['id'])] = $examenNormalizado;
                }
            }
        }

        $derivadosPorCotizacion = [];
        $cargarDerivadosCotizacion = function ($cotizIds) use ($conn, &$derivadosPorCotizacion, $hasDerivadoCol) {
            if (!$hasDerivadoCol || empty($cotizIds)) return;
            $cotizIds = array_values(array_unique(array_filter(array_map('intval', (array)$cotizIds), function ($id) {
                return $id > 0;
            })));
            if (empty($cotizIds)) return;

            $placeholders = implode(',', array_fill(0, count($cotizIds), '?'));
            $sqlDeriv = "SELECT cotizacion_id, servicio_id FROM cotizaciones_detalle WHERE servicio_tipo = 'laboratorio' AND derivado = 1 AND cotizacion_id IN ($placeholders)";
            $stmtDeriv = $conn->prepare($sqlDeriv);
            if (!$stmtDeriv) return;
            $stmtDeriv->bind_param(str_repeat('i', count($cotizIds)), ...$cotizIds);
            $stmtDeriv->execute();
            $rowsDeriv = $stmtDeriv->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmtDeriv->close();

            foreach ($rowsDeriv as $dr) {
                $cid = intval($dr['cotizacion_id'] ?? 0);
                $sid = intval($dr['servicio_id'] ?? 0);
                if ($cid <= 0 || $sid <= 0) continue;
                if (!isset($derivadosPorCotizacion[$cid])) {
                    $derivadosPorCotizacion[$cid] = [];
                }
                $derivadosPorCotizacion[$cid][$sid] = true;
            }
        };

        $cargarDerivadosCotizacion($allCotizacionIds);

        $derivadosPorCobro = [];
        $cotizacionViaCobro = [];
        $cotizPendientesDesdeCobro = [];
        if (!empty($allCobroIds)) {
            $placeholders = implode(',', array_fill(0, count($allCobroIds), '?'));
            $sqlCob = "SELECT cobro_id, descripcion FROM cobros_detalle WHERE servicio_tipo = 'laboratorio' AND cobro_id IN ($placeholders)";
            $stmtCob = $conn->prepare($sqlCob);
            if ($stmtCob) {
                $stmtCob->bind_param(str_repeat('i', count($allCobroIds)), ...$allCobroIds);
                $stmtCob->execute();
                $rowsCob = $stmtCob->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmtCob->close();

                foreach ($rowsCob as $cobRow) {
                    $cobroId = intval($cobRow['cobro_id'] ?? 0);
                    if ($cobroId <= 0 || empty($cobRow['descripcion'])) continue;
                    $itemsJson = json_decode($cobRow['descripcion'], true);
                    if (!is_array($itemsJson)) continue;

                    foreach ($itemsJson as $item) {
                        if (!is_array($item)) continue;
                        if (!empty($item['derivado']) && isset($item['servicio_id'])) {
                            $sid = intval($item['servicio_id']);
                            if ($sid > 0) {
                                if (!isset($derivadosPorCobro[$cobroId])) {
                                    $derivadosPorCobro[$cobroId] = [];
                                }
                                $derivadosPorCobro[$cobroId][$sid] = true;
                            }
                        }
                        if (!isset($cotizacionViaCobro[$cobroId]) && !empty($item['cotizacion_id'])) {
                            $cid = intval($item['cotizacion_id']);
                            if ($cid > 0) {
                                $cotizacionViaCobro[$cobroId] = $cid;
                                $cotizPendientesDesdeCobro[] = $cid;
                            }
                        }
                    }
                }
            }
        }

        if ($hasDerivadoCol && !empty($cotizPendientesDesdeCobro)) {
            $cargarDerivadosCotizacion($cotizPendientesDesdeCobro);
        }

        $cotizacionSnapshotsPorId = [];
        $hasSnapshotJsonDetalle = ol_column_exists($conn, 'cotizaciones_detalle', 'snapshot_json');
        if (!empty($allCotizacionIds)) {
            $placeholders = implode(',', array_fill(0, count($allCotizacionIds), '?'));
            $selectSnapshotJson = $hasSnapshotJsonDetalle ? ', snapshot_json' : '';
            $whereEstadoLabSnap = ol_column_exists($conn, 'cotizaciones_detalle', 'estado_item')
                ? " AND COALESCE(estado_item, 'activo') <> 'eliminado'"
                : '';
            $sqlLabSnap = "SELECT cotizacion_id, servicio_id, descripcion{$selectSnapshotJson} FROM cotizaciones_detalle WHERE servicio_tipo = 'laboratorio' AND cotizacion_id IN ($placeholders){$whereEstadoLabSnap} ORDER BY cotizacion_id ASC, id ASC";
            $stmtLabSnap = $conn->prepare($sqlLabSnap);
            if ($stmtLabSnap) {
                $stmtLabSnap->bind_param(str_repeat('i', count($allCotizacionIds)), ...$allCotizacionIds);
                $stmtLabSnap->execute();
                $rowsLabSnap = $stmtLabSnap->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmtLabSnap->close();

                foreach ($rowsLabSnap as $snapRow) {
                    $cid = intval($snapRow['cotizacion_id'] ?? 0);
                    $sid = intval($snapRow['servicio_id'] ?? 0);
                    if ($cid <= 0 || $sid <= 0) {
                        continue;
                    }
                    if (!isset($cotizacionSnapshotsPorId[$cid])) {
                        $cotizacionSnapshotsPorId[$cid] = [];
                    }
                    if (!isset($cotizacionSnapshotsPorId[$cid][$sid])) {
                        $snapshotJson = null;
                        if ($hasSnapshotJsonDetalle && !empty($snapRow['snapshot_json'])) {
                            $decodedSnapshot = json_decode((string)$snapRow['snapshot_json'], true);
                            if (is_array($decodedSnapshot)) {
                                $snapshotJson = $decodedSnapshot;
                            }
                        }
                        $cotizacionSnapshotsPorId[$cid][$sid] = [
                            'descripcion' => (string)($snapRow['descripcion'] ?? ''),
                            'snapshot_json' => $snapshotJson,
                        ];
                    }
                }
            }
        }

        $resultadoPorOrden = [];
        if (!empty($allOrderIds)) {
            $placeholders = implode(',', array_fill(0, count($allOrderIds), '?'));
            $sqlResultados = "SELECT * FROM resultados_laboratorio WHERE orden_id IN ($placeholders) ORDER BY orden_id ASC, id DESC";
            $stmtResultados = $conn->prepare($sqlResultados);
            if ($stmtResultados) {
                $stmtResultados->bind_param(str_repeat('i', count($allOrderIds)), ...$allOrderIds);
                $stmtResultados->execute();
                $rowsResultados = $stmtResultados->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmtResultados->close();

                foreach ($rowsResultados as $rr) {
                    $oid = intval($rr['orden_id'] ?? 0);
                    if ($oid > 0 && !isset($resultadoPorOrden[$oid])) {
                        $resultadoPorOrden[$oid] = $rr;
                    }
                }
            }
        }

        foreach ($rowsBase as $row) {
            $orderId = intval($row['id'] ?? 0);
            $cotizId = intval($row['cotizacion_id'] ?? 0);
            $labActivosRow = $cotizId > 0 ? ($labActivosPorCotizacion[$cotizId] ?? null) : null;
            $examenes_ids = array_values(array_filter(($examenesIdsPorOrden[$orderId] ?? []), function ($eid) use ($labActivosRow) {
                $eid = intval($eid);
                if ($eid <= 0) return false;
                if (is_array($labActivosRow)) {
                    return isset($labActivosRow[$eid]);
                }
                return true;
            }));
            $examenes_detalle = [];
            foreach ($examenes_ids as $eid) {
                $catalogoActual = $examenCatalogo[$eid] ?? null;
                $snapshotOrden = $examenesRawPorOrden[$orderId][$eid] ?? null;
                $snapshotCotizacion = null;
                if ($cotizId > 0 && isset($cotizacionSnapshotsPorId[$cotizId][$eid])) {
                    $snapshotCotizacion = $cotizacionSnapshotsPorId[$cotizId][$eid];
                }

                $detalleBase = [];
                if (is_array($snapshotOrden) && !empty($snapshotOrden['snapshot_json'])) {
                    $detalleBase = $snapshotOrden['snapshot_json'];
                } elseif (is_array($snapshotCotizacion) && !empty($snapshotCotizacion['snapshot_json'])) {
                    $detalleBase = $snapshotCotizacion['snapshot_json'];
                } elseif (is_array($snapshotOrden) && !empty($snapshotOrden)) {
                    $detalleBase = $snapshotOrden;
                } elseif (is_array($catalogoActual) && !empty($catalogoActual)) {
                    $detalleBase = $catalogoActual;
                } elseif (is_array($snapshotCotizacion) && !empty($snapshotCotizacion)) {
                    $detalleBase = [
                        'id' => $eid,
                        'nombre' => (string)($snapshotCotizacion['descripcion'] ?? ''),
                        'descripcion' => (string)($snapshotCotizacion['descripcion'] ?? ''),
                        'valores_referenciales' => [],
                    ];
                }

                if (empty($detalleBase)) {
                    continue;
                }

                if (is_array($snapshotCotizacion) && !empty($snapshotCotizacion['descripcion'])) {
                    $snapshotNombre = trim((string)$snapshotCotizacion['descripcion']);
                    $nombreActual = trim((string)($detalleBase['nombre'] ?? $detalleBase['descripcion'] ?? ''));
                    if ($snapshotNombre !== '' && $snapshotNombre !== $nombreActual) {
                        $detalleBase['nombre'] = $snapshotNombre;
                        $detalleBase['descripcion'] = $snapshotNombre;
                        // Mantener parametros historicos disponibles para evitar ocultar
                        // campos/resultados cuando solo cambia el nombre del examen.
                        $detalleBase['snapshot_nombre'] = $snapshotNombre;
                        $detalleBase['snapshot_origen'] = 'cotizacion';
                    }
                }

                $examenes_detalle[] = $detalleBase;
            }

            if ($solo_visibles_panel && empty($examenes_ids)) {
                continue;
            }

            $derivadoMap = [];
            if ($hasDerivadoCol && $cotizId > 0 && isset($derivadosPorCotizacion[$cotizId])) {
                $derivadoMap = $derivadosPorCotizacion[$cotizId];
            }

            $cobroId = intval($row['cobro_id'] ?? 0);
            if (empty($derivadoMap) && $cobroId > 0 && isset($derivadosPorCobro[$cobroId])) {
                $derivadoMap = $derivadosPorCobro[$cobroId];
            }

            if (empty($derivadoMap) && $hasDerivadoCol && $cobroId > 0 && isset($cotizacionViaCobro[$cobroId])) {
                $cid = intval($cotizacionViaCobro[$cobroId]);
                if ($cid > 0 && isset($derivadosPorCotizacion[$cid])) {
                    $derivadoMap = $derivadosPorCotizacion[$cid];
                }
            }

            foreach ($examenes_detalle as &$exDetalle) {
                $exDetalle['derivado'] = isset($derivadoMap[intval($exDetalle['id'] ?? 0)]);
            }
            unset($exDetalle);

            $row['examenes'] = $examenes_detalle;
            $fechaOperativaMeta = ol_resolver_fecha_programada_operativa($row, $mapFechasProgramadasLab);
            $row['fecha_programada_operativa'] = $fechaOperativaMeta['fecha'];
            $row['fecha_programada_operativa_hora'] = $fechaOperativaMeta['fecha_hora'] ?? null;
            $row['hora_referencia_visita'] = $fechaOperativaMeta['hora_referencia_visita'] ?? null;
            $row['origen_fecha_programada_operativa'] = $fechaOperativaMeta['origen'] ?? 'fallback_historico';
            $row['cotizacion_id_agenda_origen'] = $fechaOperativaMeta['cotizacion_id_agenda'] ?? null;
            $row['fecha_programada_operativa_detalle'] = $fechaOperativaMeta['detalle'];
            $row['fecha_historica_orden'] = $row['fecha'] ?? null;
            $row['fecha_programada_fallback_historico'] = intval($fechaOperativaMeta['fallback_historico'] ?? (empty($row['fecha_programada_operativa']) ? 1 : 0));

            $resultadoRow = $resultadoPorOrden[$orderId] ?? null;
            $resultadosJson = null;
            if ($resultadoRow && isset($resultadoRow['resultados'])) {
                $decoded = json_decode($resultadoRow['resultados'], true);
                $resultadosJson = is_array($decoded) ? $decoded : null;
            }

            $baseTs = pick_alarm_base_ts($resultadoRow, $row['fecha'] ?? null);
            $alarmSummary = calculate_alarm_summary($resultadosJson, $examenes_ids, $baseTs);
            $progressSummary = calculate_exam_progress_summary($resultadosJson, $examenes_ids, $row['examenes']);
            $row['alarmas_activas'] = $alarmSummary['alarmas_activas'];
            $row['alarmas_vencidas'] = $alarmSummary['alarmas_vencidas'];
            $row['alarmas_vencidas_detalle'] = $alarmSummary['alarmas_vencidas_detalle'];
            $row['alerta_estado'] = $alarmSummary['alerta_estado'];
            $row['alerta_vencido'] = $alarmSummary['alerta_vencido'];
            $row['alerta_por_vencer'] = $alarmSummary['alerta_por_vencer'];
            $row['alerta_en_tiempo'] = $alarmSummary['alerta_en_tiempo'];
            $row['alerta_total'] = $alarmSummary['alerta_total'];
            $row['analisis_totales'] = $progressSummary['total'];
            $row['analisis_completos'] = $progressSummary['completos'];
            $row['progreso_porcentaje'] = $progressSummary['porcentaje'];

            if (($row['estado'] ?? '') !== 'cancelada' && $progressSummary['total'] > 0) {
                $row['estado_visual'] = $progressSummary['completos'] >= $progressSummary['total'] ? 'completado' : 'pendiente';
            } else {
                $row['estado_visual'] = $row['estado'];
            }

            $totales_alertas['vencido'] += intval($row['alerta_vencido']);
            $totales_alertas['por_vencer'] += intval($row['alerta_por_vencer']);
            $totales_alertas['en_tiempo'] += intval($row['alerta_en_tiempo']);

            if ($filtro_alerta !== '' && in_array($filtro_alerta, ['vencido', 'por_vencer', 'en_tiempo'], true)) {
                if ($filtro_alerta === 'vencido' && intval($row['alerta_vencido']) <= 0) {
                    continue;
                }
                if ($filtro_alerta === 'por_vencer' && intval($row['alerta_por_vencer']) <= 0) {
                    continue;
                }
                if ($filtro_alerta === 'en_tiempo' && intval($row['alerta_en_tiempo']) <= 0) {
                    continue;
                }
            }

            $row['tiene_derivados'] = !empty($row['tiene_derivados']);

            $cotizacionId = intval($row['cotizacion_id'] ?? 0);
            $origen = $cotizacionId > 0 ? 'cotizacion' : 'manual_consulta';
            $registradoPor = trim((string)($row['cotizacion_usuario_nombre'] ?? ''));
            if ($registradoPor === '') {
                $registradoPor = trim((string)($row['medico_nombre'] ?? '') . ' ' . (string)($row['medico_apellido'] ?? ''));
            }
            $row['origen_solicitud'] = $origen;
            $row['registrado_por'] = $registradoPor;

            $ordenes[] = $row;
        }
        $totales_alertas['total'] = intval($totales_alertas['vencido']) + intval($totales_alertas['por_vencer']) + intval($totales_alertas['en_tiempo']);
        if ($resumen_alertas) {
            ol_log_slow_request($requestStartedAt, 'GET', 'resumen_alertas');
            echo json_encode($totales_alertas);
            exit;
        }

        $payload = ['success' => true, 'ordenes' => $ordenes];
        if ($usePagination && !$resumen_alertas) {
            $payload['total'] = $totalRegistros;
            $payload['page'] = $page;
            $payload['limit'] = $limit;
        }

        ol_log_slow_request($requestStartedAt, 'GET', 'listado');
        echo json_encode($payload);
        break;
    default:
        echo json_encode(['success' => false, 'error' => 'Método no soportado']);
}
