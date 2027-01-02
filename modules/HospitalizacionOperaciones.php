<?php
// Enlace entre una operación cotizada y la hospitalización: el médico responsable de la operación indica la hospitalización desde
// "Mis operaciones" (o la HC) y la indicación nace ya vinculada a esa operación (nombre y fecha prevista), entra a la cola "Por ingresar"
// y el consentimiento informado sugiere el procedimiento. Una operación solo puede tener una hospitalización activa.

final class HospitalizacionOperaciones {
    public static function asegurarEsquema(\mysqli $conn): bool {
        try {
            foreach (['operacion_detalle_id' => 'INT NULL', 'operacion_nombre' => 'VARCHAR(200) NULL', 'fecha_prevista' => 'DATE NULL'] as $col => $def) {
                $r = $conn->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hospitalizaciones' AND COLUMN_NAME = '$col'");
                if ($r && $r->num_rows === 0) { $conn->query("ALTER TABLE hospitalizaciones ADD COLUMN $col $def"); }
            }
            return true;
        } catch (\Throwable $e) {
            error_log('HospitalizacionOperaciones::asegurarEsquema ' . $e->getMessage());
            return false;
        }
    }

    private static function agendaDisponible(\mysqli $conn): bool {
        $r = $conn->query("SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'agenda_servicios_cotizacion' AND COLUMN_NAME IN ('cotizacion_detalle_id', 'fecha_programada')");
        return $r && (int)$r->fetch_assoc()['n'] === 2;
    }

    /**
     * Indica la hospitalización de una operación cotizada. `$medicoSesionId` > 0 exige que la operación sea de ese médico
     * (administrador: 0, sin restricción). Devuelve el id de la hospitalización (estado "indicada").
     */
    public static function indicarDesdeOperacion(\mysqli $conn, int $detalleId, int $medicoSesionId, string $prioridad, string $tipoCama, string $motivo = ''): int {
        if ($detalleId <= 0) { throw new InvalidArgumentException('Falta la operación'); }
        $st = $conn->prepare("SELECT cd.id, cd.descripcion, cd.servicio_tipo, cd.medico_id, cd.estado_item, ct.paciente_id, ct.estado AS cot_estado FROM cotizaciones_detalle cd JOIN cotizaciones ct ON ct.id = cd.cotizacion_id WHERE cd.id = ? LIMIT 1");
        $st->bind_param('i', $detalleId);
        $st->execute();
        $d = $st->get_result()->fetch_assoc();
        if (!$d || !in_array(strtolower(trim((string)$d['servicio_tipo'])), ['operacion', 'operaciones'], true)) { throw new InvalidArgumentException('La operación no existe'); }
        if (in_array(strtolower(trim((string)$d['cot_estado'])), ['anulado', 'anulada'], true) || strtolower(trim((string)($d['estado_item'] ?? 'activo'))) === 'eliminado') {
            throw new InvalidArgumentException('La operación está anulada');
        }
        $pacienteId = (int)$d['paciente_id'];
        if ($pacienteId <= 0) { throw new InvalidArgumentException('La operación no tiene un paciente registrado (cotización informativa)'); }
        $medicoOp = (int)($d['medico_id'] ?? 0);
        if ($medicoSesionId > 0 && $medicoOp !== $medicoSesionId) { throw new InvalidArgumentException('Esta operación está asignada a otro médico'); }
        if ((int)$conn->query("SELECT COUNT(*) n FROM hospitalizaciones WHERE operacion_detalle_id = $detalleId AND estado IN " . Hospitalizacion::ACTIVAS)->fetch_assoc()['n'] > 0) {
            throw new InvalidArgumentException('Esta operación ya tiene una hospitalización indicada o en curso');
        }
        $fecha = null;
        if (self::agendaDisponible($conn)) {
            $f = $conn->query("SELECT MIN(fecha_programada) f FROM agenda_servicios_cotizacion WHERE cotizacion_detalle_id = $detalleId")->fetch_assoc();
            $fecha = !empty($f['f']) ? substr((string)$f['f'], 0, 10) : null;
        }
        $nombre = mb_substr(trim((string)$d['descripcion']), 0, 200);
        $id = Hospitalizacion::indicar($conn, $pacienteId, $medicoOp > 0 ? $medicoOp : ($medicoSesionId > 0 ? $medicoSesionId : null), null, 'Operación: ' . $nombre, $prioridad, $tipoCama, $motivo);
        $st2 = $conn->prepare('UPDATE hospitalizaciones SET operacion_detalle_id = ?, operacion_nombre = ?, fecha_prevista = ? WHERE id = ?');
        $st2->bind_param('issi', $detalleId, $nombre, $fecha, $id);
        $st2->execute();
        return $id;
    }

    /**
     * Estado de la hospitalización vinculada a cada operación (la más reciente) para pintar el botón o la etiqueta.
     * @param int[] $detalleIds @return array<int,array{id:int,estado:string,cama:?string}>
     */
    public static function estadoPorOperacion(\mysqli $conn, array $detalleIds): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $detalleIds), fn ($n) => $n > 0)));
        if ($ids === []) { return []; }
        $lista = implode(',', array_slice($ids, 0, 200));
        $res = $conn->query("SELECT h.id, h.operacion_detalle_id AS det, h.estado, c.codigo AS cama FROM hospitalizaciones h LEFT JOIN hospitalizacion_camas c ON c.id = h.cama_id WHERE h.operacion_detalle_id IN ($lista) AND h.estado <> 'cancelada' ORDER BY h.id ASC");
        $mapa = [];
        while ($r = $res->fetch_assoc()) { $mapa[(int)$r['det']] = ['id' => (int)$r['id'], 'estado' => $r['estado'], 'cama' => $r['cama']]; }
        return $mapa;
    }
}
