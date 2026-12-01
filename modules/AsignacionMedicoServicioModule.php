<?php
/**
 * Asignar / reasignar el médico de un servicio de imagen o procedimiento ya cotizado.
 *
 * El médico de un servicio vive en varios sitios que deben moverse JUNTOS:
 *   - cotizaciones_detalle.medico_id           (columna Responsable de Atenciones y honorarios)
 *   - agenda_servicios_cotizacion.medico_id    (panel del médico)
 *   - ordenes_imagen.medico_id                 (panel del médico)
 *   - imagenologia_informes.medico_id          (nombre y firma del PDF)
 *   - honorarios (por cobrar / movimientos)    (a quién se le paga)
 *
 * Reglas sobre honorarios (la reasignación NUNCA se bloquea):
 *   - pendiente de cobro / sin liquidar  -> pasa al nuevo médico y se recalcula con sus reglas
 *   - ya pagado o liquidado              -> no se toca (historia contable) y se devuelve una advertencia
 *   - el servicio se cobró sin médico    -> se genera el honorario ahora para el nuevo médico
 * Cada operación queda registrada en asignacion_medico_servicio_log.
 */
require_once __DIR__ . '/ReglaRepartoMedicoModule.php';
require_once __DIR__ . '/HonorarioModule.php';

class AsignacionMedicoServicioModule
{
    private const TIPOS_PERMITIDOS = ['ecografia', 'rayosx', 'rayos_x', 'tomografia', 'procedimiento', 'procedimientos'];

    public static function ensureLogTable($conn): void
    {
        $conn->query("CREATE TABLE IF NOT EXISTS asignacion_medico_servicio_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            cotizacion_id INT NOT NULL DEFAULT 0,
            cotizacion_detalle_id INT NOT NULL DEFAULT 0,
            orden_imagen_id INT NOT NULL DEFAULT 0,
            medico_anterior_id INT NOT NULL DEFAULT 0,
            medico_nuevo_id INT NOT NULL,
            usuario_id INT NOT NULL DEFAULT 0,
            usuario_nombre VARCHAR(150) NOT NULL DEFAULT '',
            advertencias TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_detalle (cotizacion_detalle_id),
            KEY idx_cotizacion (cotizacion_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    private static function tablaExiste($conn, string $tabla): bool
    {
        $stmt = $conn->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1");
        if (!$stmt) return false;
        $stmt->bind_param('s', $tabla);
        $stmt->execute();
        $ok = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        return $ok;
    }

    private static function columnaExiste($conn, string $tabla, string $columna): bool
    {
        $stmt = $conn->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1");
        if (!$stmt) return false;
        $stmt->bind_param('ss', $tabla, $columna);
        $stmt->execute();
        $ok = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        return $ok;
    }

    private static function fila($conn, string $sql, string $types, array $params): ?array
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt) return null;
        if ($types !== '') $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    private static function filas($conn, string $sql, string $types, array $params): array
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt) return [];
        if ($types !== '') $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        while ($row = $res->fetch_assoc()) $out[] = $row;
        $stmt->close();
        return $out;
    }

    private static function ejecutar($conn, string $sql, string $types, array $params): void
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt) throw new RuntimeException('Error preparando consulta de reasignación');
        if ($types !== '') $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $stmt->close();
    }

    /** Resuelve [orden_id, cotizacion_id, detalle_id] a partir de una orden de imagen y/o un detalle de cotización. */
    public static function resolverContexto($conn, int $ordenId, int $detalleId): array
    {
        $cotizacionId = 0;
        if ($ordenId > 0) {
            $orden = self::fila($conn, 'SELECT cotizacion_id, indicaciones FROM ordenes_imagen WHERE id = ? LIMIT 1', 'i', [$ordenId]);
            if ($orden) {
                $cotizacionId = (int)($orden['cotizacion_id'] ?? 0);
                if ($detalleId <= 0 && preg_match('/detalle\s*#\s*(\d+)/i', (string)($orden['indicaciones'] ?? ''), $m)) {
                    $detalleId = (int)$m[1];
                }
            }
        }
        if ($detalleId > 0) {
            $det = self::fila($conn, 'SELECT cotizacion_id FROM cotizaciones_detalle WHERE id = ? LIMIT 1', 'i', [$detalleId]);
            if ($det) $cotizacionId = (int)$det['cotizacion_id'];
        }
        return ['orden_id' => $ordenId, 'cotizacion_id' => $cotizacionId, 'detalle_id' => $detalleId];
    }

    public static function asignar($conn, int $ordenId, int $detalleId, int $medicoId, int $usuarioId, string $usuarioNombre, bool $confirmarFirma = false): array
    {
        self::ensureLogTable($conn);
        $ctx = self::resolverContexto($conn, $ordenId, $detalleId);
        $cotizacionId = $ctx['cotizacion_id'];
        $detalleId = $ctx['detalle_id'];

        if ($ctx['orden_id'] <= 0 && $detalleId <= 0) {
            return ['success' => false, 'error' => 'Indica la orden de imagen o el detalle de la cotización'];
        }
        if (!self::fila($conn, 'SELECT id FROM medicos WHERE id = ? LIMIT 1', 'i', [$medicoId])) {
            return ['success' => false, 'error' => 'Médico no encontrado'];
        }

        $detalle = null;
        if ($detalleId > 0) {
            $detalle = self::fila($conn, 'SELECT * FROM cotizaciones_detalle WHERE id = ? LIMIT 1', 'i', [$detalleId]);
            if (!$detalle) return ['success' => false, 'error' => 'Detalle de cotización no encontrado'];
            $tipo = strtolower(trim((string)($detalle['servicio_tipo'] ?? '')));
            if (!in_array($tipo, self::TIPOS_PERMITIDOS, true)) {
                return ['success' => false, 'error' => 'Solo se puede asignar médico a ecografías, rayos X, tomografías y procedimientos'];
            }
        }

        // Órdenes de imagen afectadas: la indicada y las ligadas a ese detalle.
        $ordenes = [];
        if ($ctx['orden_id'] > 0) {
            $ordenes[(int)$ctx['orden_id']] = true;
        }
        if ($cotizacionId > 0 && $detalleId > 0) {
            $regex = 'Detalle #' . $detalleId . '([^0-9]|$)';
            foreach (self::filas($conn, 'SELECT id FROM ordenes_imagen WHERE cotizacion_id = ? AND indicaciones REGEXP ?', 'is', [$cotizacionId, $regex]) as $o) {
                $ordenes[(int)$o['id']] = true;
            }
        }
        $ordenIds = array_keys($ordenes);

        $medicoAnterior = $detalle ? (int)($detalle['medico_id'] ?? 0) : 0;
        if ($medicoAnterior <= 0 && $ordenIds) {
            $o = self::fila($conn, 'SELECT medico_id FROM ordenes_imagen WHERE id = ? LIMIT 1', 'i', [$ordenIds[0]]);
            $medicoAnterior = (int)($o['medico_id'] ?? 0);
        }

        // Cambiar la firma de un informe completado exige confirmación explícita.
        if ($ordenIds) {
            $in = implode(',', array_map('intval', $ordenIds));
            $completados = self::filas($conn, "SELECT id, medico_id FROM imagenologia_informes WHERE orden_imagen_id IN ($in) AND LOWER(estado) = 'completado'", '', []);
            foreach ($completados as $inf) {
                if ((int)$inf['medico_id'] !== $medicoId && !$confirmarFirma) {
                    return [
                        'success' => false,
                        'codigo' => 'confirmar_firma',
                        'error' => 'El informe ya está completado. Cambiar el médico cambia el nombre y la firma del informe; confirma para continuar.',
                    ];
                }
            }
        }

        $advertencias = [];
        $conn->begin_transaction();
        try {
            if ($detalleId > 0 && self::columnaExiste($conn, 'cotizaciones_detalle', 'medico_id')) {
                self::ejecutar($conn, 'UPDATE cotizaciones_detalle SET medico_id = ? WHERE id = ?', 'ii', [$medicoId, $detalleId]);
            }
            if ($detalleId > 0 && self::tablaExiste($conn, 'agenda_servicios_cotizacion') && self::columnaExiste($conn, 'agenda_servicios_cotizacion', 'medico_id')) {
                self::ejecutar($conn, 'UPDATE agenda_servicios_cotizacion SET medico_id = ? WHERE cotizacion_detalle_id = ?', 'ii', [$medicoId, $detalleId]);
            }
            foreach ($ordenIds as $oid) {
                self::ejecutar($conn, 'UPDATE ordenes_imagen SET medico_id = ? WHERE id = ?', 'ii', [$medicoId, $oid]);
                if (self::tablaExiste($conn, 'imagenologia_informes')) {
                    self::ejecutar($conn, 'UPDATE imagenologia_informes SET medico_id = ? WHERE orden_imagen_id = ?', 'ii', [$medicoId, $oid]);
                }
            }

            if ($detalle && $cotizacionId > 0) {
                self::reasignarHonorarios($conn, $cotizacionId, $detalle, $medicoAnterior, $medicoId, $advertencias);
            }

            self::ejecutar(
                $conn,
                'INSERT INTO asignacion_medico_servicio_log (cotizacion_id, cotizacion_detalle_id, orden_imagen_id, medico_anterior_id, medico_nuevo_id, usuario_id, usuario_nombre, advertencias)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                'iiiiiiss',
                [$cotizacionId, $detalleId, (int)($ordenIds[0] ?? 0), $medicoAnterior, $medicoId, $usuarioId, mb_substr($usuarioNombre, 0, 150), $advertencias ? implode(' | ', $advertencias) : null]
            );
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            return ['success' => false, 'error' => 'No se pudo reasignar el médico: ' . $e->getMessage()];
        }

        return [
            'success' => true,
            'medico_anterior_id' => $medicoAnterior,
            'medico_id' => $medicoId,
            'ordenes_actualizadas' => count($ordenIds),
            'advertencias' => $advertencias,
        ];
    }

    /** Reparto que corresponde al nuevo médico, o null si no hay reglas (se conservan los importes). */
    private static function repartoNuevo($conn, int $medicoId, int $tarifaId, string $tipo, float $total, float $cantidad): ?array
    {
        if (ReglaRepartoMedicoModule::medicoEsPorHora($conn, $medicoId)) {
            return ['monto_medico' => 0.0, 'monto_clinica' => round($total, 2), 'porcentaje_medico' => 0.0, 'porcentaje_clinica' => $total > 0 ? 100.0 : 0.0];
        }
        $regla = ReglaRepartoMedicoModule::resolverRegla($conn, $medicoId, $tarifaId, $tipo);
        return $regla ? ReglaRepartoMedicoModule::calcular($regla, $total, $cantidad) : null;
    }

    private static function reasignarHonorarios($conn, int $cotizacionId, array $detalle, int $anterior, int $nuevo, array &$adv): void
    {
        $detalleId = (int)$detalle['id'];
        $servicioId = (int)($detalle['servicio_id'] ?? 0);
        $cantidad = max(1.0, (float)($detalle['cantidad'] ?? 1));
        $tocoAlgo = false;

        // 1) Honorarios por cobrar ligados a este detalle.
        if (self::tablaExiste($conn, 'honorarios_por_cobrar')) {
            $uid = 'cot:' . $cotizacionId . '|det:' . $detalleId;
            $rows = self::filas($conn, "SELECT * FROM honorarios_por_cobrar WHERE cotizacion_id = ? AND origen_uid = ? AND anulado_at IS NULL", 'is', [$cotizacionId, $uid]);
            foreach ($rows as $hpc) {
                $tocoAlgo = true;
                if ((int)$hpc['medico_id'] === $nuevo && (string)$hpc['estado_consolidacion'] === 'pendiente') continue;
                $reparto = self::repartoNuevo($conn, $nuevo, (int)($hpc['tarifa_id'] ?? 0), (string)($hpc['tipo_servicio'] ?? ''), (float)$hpc['tarifa_total'], $cantidad);

                if ((string)$hpc['estado_consolidacion'] === 'pendiente') {
                    if ($reparto) {
                        self::ejecutar($conn, 'UPDATE honorarios_por_cobrar SET medico_id = ?, monto_medico = ?, monto_clinica = ?, porcentaje_aplicado_medico = ?, porcentaje_aplicado_clinica = ? WHERE id = ?',
                            'iddddi', [$nuevo, $reparto['monto_medico'], $reparto['monto_clinica'], $reparto['porcentaje_medico'], $reparto['porcentaje_clinica'], (int)$hpc['id']]);
                    } else {
                        self::ejecutar($conn, 'UPDATE honorarios_por_cobrar SET medico_id = ? WHERE id = ?', 'ii', [$nuevo, (int)$hpc['id']]);
                    }
                    continue;
                }

                // Consolidado: pasó a un movimiento de honorario.
                $movId = (int)($hpc['honorario_movimiento_id_final'] ?? 0);
                if ($movId > 0 && self::moverMovimiento($conn, $movId, $nuevo, $reparto, $adv)) {
                    self::ejecutar($conn, 'UPDATE honorarios_por_cobrar SET medico_id = ? WHERE id = ?', 'ii', [$nuevo, (int)$hpc['id']]);
                }
            }
        }
        if ($tocoAlgo) return;

        // 2) Cobro directo (sin "por cobrar"): movimiento del médico anterior para esta tarifa.
        if ($anterior > 0 && $servicioId > 0 && self::tablaExiste($conn, 'honorarios_medicos_movimientos') && self::tablaExiste($conn, 'cotizacion_movimientos')) {
            $mov = self::fila($conn,
                "SELECT hm.id, hm.tarifa_total, hm.tipo_servicio FROM honorarios_medicos_movimientos hm
                 WHERE hm.cobro_id IN (SELECT cobro_id FROM cotizacion_movimientos WHERE cotizacion_id = ? AND cobro_id > 0)
                   AND hm.tarifa_id = ? AND hm.medico_id = ? ORDER BY hm.id ASC LIMIT 1",
                'iii', [$cotizacionId, $servicioId, $anterior]);
            if ($mov) {
                $reparto = self::repartoNuevo($conn, $nuevo, $servicioId, (string)$mov['tipo_servicio'], (float)$mov['tarifa_total'], $cantidad);
                self::moverMovimiento($conn, (int)$mov['id'], $nuevo, $reparto, $adv);
                return;
            }
        }

        // 3) El servicio se cobró sin médico: generar el honorario ahora.
        if (!self::tablaExiste($conn, 'cotizacion_movimientos')) return;
        $cobro = self::fila($conn, 'SELECT cobro_id FROM cotizacion_movimientos WHERE cotizacion_id = ? AND cobro_id > 0 ORDER BY id ASC LIMIT 1', 'i', [$cotizacionId]);
        if (!$cobro) {
            $adv[] = 'El servicio aún no se cobró: el honorario se generará al cobrar con el nuevo médico.';
            return;
        }
        $tarifa = $servicioId > 0 ? self::fila($conn, 'SELECT * FROM tarifas WHERE id = ? LIMIT 1', 'i', [$servicioId]) : null;
        if (!$tarifa) {
            $adv[] = 'No se encontró la tarifa del servicio: el honorario del nuevo médico debe registrarse manualmente.';
            return;
        }
        $cot = self::fila($conn, 'SELECT paciente_id FROM cotizaciones WHERE id = ? LIMIT 1', 'i', [$cotizacionId]);
        $cobroRow = self::fila($conn, 'SELECT tipo_pago FROM cobros WHERE id = ? LIMIT 1', 'i', [(int)$cobro['cobro_id']]);
        $metodo = in_array(($cobroRow['tipo_pago'] ?? ''), ['efectivo', 'tarjeta', 'transferencia', 'yape', 'plin'], true) ? $cobroRow['tipo_pago'] : 'otros';
        $detalleHon = [
            'medico_id' => $nuevo,
            'cantidad' => $cantidad,
            'paciente_id' => (int)($cot['paciente_id'] ?? 0),
            'consulta_id' => (int)($detalle['consulta_id'] ?? 0) ?: null,
            'servicio_id' => $servicioId,
            'descripcion' => (string)($detalle['descripcion'] ?? ''),
            'subtotal' => (float)($detalle['subtotal'] ?? 0),
            'cotizacion_detalle_id' => $detalleId,
        ];
        $tipoKey = strtolower(trim((string)($detalle['servicio_tipo'] ?? '')));
        $res = HonorarioModule::registrarMovimiento($conn, $detalleHon, $tarifa, $tipoKey, $metodo, (int)$cobro['cobro_id']);
        if (is_array($res) && isset($res['success']) && !$res['success']) {
            $adv[] = 'No se pudo generar el honorario automáticamente: ' . ($res['error'] ?? 'error desconocido') . '. Regularízalo manualmente.';
        }
    }

    /** Pasa un movimiento de honorario al nuevo médico solo si aún no se pagó ni liquidó. */
    private static function moverMovimiento($conn, int $movId, int $nuevo, ?array $reparto, array &$adv): bool
    {
        $mov = self::fila($conn, 'SELECT id, medico_id, monto_medico, estado_pago_medico, liquidacion_id FROM honorarios_medicos_movimientos WHERE id = ? LIMIT 1', 'i', [$movId]);
        if (!$mov) return false;

        $pagado = strtolower((string)$mov['estado_pago_medico']) !== 'pendiente' || (int)($mov['liquidacion_id'] ?? 0) > 0;
        if ($pagado) {
            if ((int)$mov['medico_id'] !== $nuevo) {
                $adv[] = 'El honorario de S/ ' . number_format((float)$mov['monto_medico'], 2) . ' (movimiento #' . $movId . ') ya fue pagado o liquidado al médico anterior y no se modificó. Revisa si corresponde un ajuste.';
            }
            return false;
        }

        if ($reparto) {
            self::ejecutar($conn, 'UPDATE honorarios_medicos_movimientos SET medico_id = ?, monto_medico = ?, monto_clinica = ?, porcentaje_aplicado_medico = ?, porcentaje_aplicado_clinica = ? WHERE id = ?',
                'iddddi', [$nuevo, $reparto['monto_medico'], $reparto['monto_clinica'], $reparto['porcentaje_medico'], $reparto['porcentaje_clinica'], $movId]);
        } else {
            self::ejecutar($conn, 'UPDATE honorarios_medicos_movimientos SET medico_id = ? WHERE id = ?', 'ii', [$nuevo, $movId]);
        }
        return true;
    }
}
