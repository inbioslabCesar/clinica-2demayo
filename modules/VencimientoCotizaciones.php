<?php
/**
 * Limpieza de cotizaciones viejas sin pago ("Vencida sin pago").
 * Solo propone / anula las que son SEGURAS: sin pagos, sin atencion ya realizada (consulta, resultados, informe, evento atendido),
 * sin agenda futura y sin paquetes. Las demas quedan en una lista de revision. Apagado por defecto (dias = 0).
 */
final class VencimientoCotizaciones {
    public const MOTIVO = 'Vencida sin pago';

    public static function asegurarEsquema(mysqli $conn): bool {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $ok = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS cotizaciones_vencimiento_config (
            id TINYINT NOT NULL PRIMARY KEY,
            dias_servicios INT NOT NULL DEFAULT 0,
            dias_farmacia INT NOT NULL DEFAULT 0,
            updated_by INT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        return $ok;
    }

    /** @return array{dias_servicios:int,dias_farmacia:int} 0 = apagado */
    public static function configuracion(mysqli $conn): array {
        $cfg = ['dias_servicios' => 0, 'dias_farmacia' => 0];
        if (!self::asegurarEsquema($conn)) {
            return $cfg;
        }
        $r = $conn->query('SELECT dias_servicios, dias_farmacia FROM cotizaciones_vencimiento_config WHERE id = 1');
        if ($r && ($row = $r->fetch_assoc())) {
            $cfg = ['dias_servicios' => (int)$row['dias_servicios'], 'dias_farmacia' => (int)$row['dias_farmacia']];
        }
        return $cfg;
    }

    public static function guardarConfiguracion(mysqli $conn, int $diasServicios, int $diasFarmacia, int $usuarioId): bool {
        if (!self::asegurarEsquema($conn)) {
            return false;
        }
        // Minimo 7 dias para servicios y 3 para farmacia (o 0 = apagado): evita configuraciones que borren citas recientes.
        $diasServicios = $diasServicios <= 0 ? 0 : max(7, min(365, $diasServicios));
        $diasFarmacia = $diasFarmacia <= 0 ? 0 : max(3, min(365, $diasFarmacia));
        $uid = $usuarioId > 0 ? $usuarioId : null;
        $st = $conn->prepare('INSERT INTO cotizaciones_vencimiento_config (id, dias_servicios, dias_farmacia, updated_by) VALUES (1, ?, ?, ?)
            ON DUPLICATE KEY UPDATE dias_servicios = VALUES(dias_servicios), dias_farmacia = VALUES(dias_farmacia), updated_by = VALUES(updated_by)');
        if (!$st) {
            return false;
        }
        $st->bind_param('iii', $diasServicios, $diasFarmacia, $uid);
        $ok = $st->execute();
        $st->close();
        return $ok;
    }

    private static function escalar(mysqli $conn, string $sql, array $params = [], string $types = ''): int {
        $st = $conn->prepare($sql);
        if (!$st) {
            return 0;
        }
        if ($params) {
            $st->bind_param($types, ...$params);
        }
        $st->execute();
        $r = $st->get_result()->fetch_row();
        $st->close();
        return (int)($r[0] ?? 0);
    }

    /**
     * Motivos por los que una cotizacion NO se puede anular sola. Vacio = segura.
     * @return string[]
     */
    public static function motivosNoSegura(mysqli $conn, int $cotizacionId, ?string $hoy = null): array {
        require_once __DIR__ . '/MuestraLaboratorio.php';
        MuestraLaboratorio::asegurarEsquema($conn);
        $hoy = $hoy ?? date('Y-m-d');
        $m = [];
        $c = $cotizacionId;
        // Pedidos de laboratorio de un paciente que sigue hospitalizado: se cobran en su cuenta al alta, no vencen mientras esté internado.
        if (self::escalar($conn, "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'ordenes_laboratorio' AND column_name = 'hospitalizacion_id'") > 0
            && self::escalar($conn, "SELECT COUNT(*) FROM ordenes_laboratorio o JOIN hospitalizaciones h ON h.id = o.hospitalizacion_id WHERE o.cotizacion_id = ? AND h.estado IN ('indicada','ingresado','alta_medica')", [$c], 'i') > 0) {
            $m[] = 'hospitalizacion_en_curso';
        }
        if (self::escalar($conn, "SELECT COUNT(*) FROM cotizacion_movimientos WHERE cotizacion_id = ? AND COALESCE(monto, 0) <> 0", [$c], 'i') > 0) {
            $m[] = 'tiene_movimientos_de_pago';
        }
        if (self::escalar($conn, "SELECT COUNT(*) FROM cotizaciones_detalle WHERE cotizacion_id = ? AND LOWER(TRIM(servicio_tipo)) IN ('paquete', 'perfil') AND COALESCE(estado_item, 'activo') <> 'eliminado'", [$c], 'i') > 0) {
            $m[] = 'tiene_paquete_o_perfil';
        }
        if (self::escalar($conn, "SELECT COUNT(*) FROM cotizaciones_detalle d JOIN consultas co ON co.id = d.consulta_id WHERE d.cotizacion_id = ? AND LOWER(TRIM(COALESCE(co.estado, ''))) NOT IN ('pendiente', 'cancelada', 'cancelado', 'anulada', 'anulado')", [$c], 'i') > 0) {
            $m[] = 'consulta_ya_atendida';
        }
        if (self::escalar($conn, "SELECT COUNT(*) FROM cotizaciones_detalle d JOIN consultas co ON co.id = d.consulta_id WHERE d.cotizacion_id = ? AND LOWER(TRIM(COALESCE(co.estado, ''))) = 'pendiente' AND co.fecha >= ?", [$c, $hoy], 'is') > 0) {
            $m[] = 'consulta_futura_o_de_hoy';
        }
        if (self::escalar($conn, "SELECT COUNT(*) FROM agenda_servicios_cotizacion WHERE cotizacion_id = ? AND (fecha_programada >= ? OR LOWER(TRIM(COALESCE(estado_evento, ''))) IN ('atendido', 'completado'))", [$c, $hoy], 'is') > 0) {
            $m[] = 'agenda_futura_o_atendida';
        }
        if (self::escalar($conn, "SELECT COUNT(*) FROM resultados_laboratorio r JOIN ordenes_laboratorio o ON o.id = r.orden_id WHERE o.cotizacion_id = ?", [$c], 'i') > 0) {
            $m[] = 'laboratorio_con_resultados';
        }
        if (self::escalar($conn, "SELECT COUNT(*) FROM ordenes_laboratorio WHERE cotizacion_id = ? AND (muestra_tomada_en IS NOT NULL OR LOWER(COALESCE(estado, '')) = 'completado')", [$c], 'i') > 0) {
            $m[] = 'laboratorio_con_muestra_o_completado';
        }
        if (self::escalar($conn, "SELECT COUNT(*) FROM ordenes_imagen_archivos a JOIN ordenes_imagen o ON o.id = a.orden_id WHERE o.cotizacion_id = ?", [$c], 'i') > 0
            || self::escalar($conn, "SELECT COUNT(*) FROM imagenologia_informes WHERE cotizacion_id = ?", [$c], 'i') > 0
            || self::escalar($conn, "SELECT COUNT(*) FROM ordenes_imagen WHERE cotizacion_id = ? AND LOWER(COALESCE(estado, '')) = 'completado'", [$c], 'i') > 0) {
            $m[] = 'imagenologia_con_archivos_o_informe';
        }
        return $m;
    }

    /** true si todos los items activos son de farmacia/medicamentos. */
    public static function esSoloFarmacia(mysqli $conn, int $cotizacionId): bool {
        $total = self::escalar($conn, "SELECT COUNT(*) FROM cotizaciones_detalle WHERE cotizacion_id = ? AND COALESCE(estado_item, 'activo') <> 'eliminado'", [$cotizacionId], 'i');
        $farm = self::escalar($conn, "SELECT COUNT(*) FROM cotizaciones_detalle WHERE cotizacion_id = ? AND COALESCE(estado_item, 'activo') <> 'eliminado' AND LOWER(TRIM(servicio_tipo)) IN ('farmacia', 'medicamento', 'medicamentos')", [$cotizacionId], 'i');
        return $total > 0 && $total === $farm;
    }

    /**
     * Cotizaciones vencidas (sin ningun pago, estado pendiente) segun los dias configurados, clasificadas en seguras y a revisar.
     * @return array{seguras:array,revisar:array,total_seguras:float,config:array}
     */
    public static function simulacro(mysqli $conn, ?array $config = null, int $limite = 400, ?string $ahora = null): array {
        $config = $config ?? self::configuracion($conn);
        $ahora = $ahora ?? date('Y-m-d H:i:s');
        $salida = ['seguras' => [], 'revisar' => [], 'total_seguras' => 0.0, 'config' => $config];
        $dias = array_filter([(int)$config['dias_servicios'], (int)$config['dias_farmacia']], fn($d) => $d > 0);
        if (!$dias) {
            return $salida;
        }
        $minDias = min($dias);
        $corte = date('Y-m-d H:i:s', strtotime($ahora . " -{$minDias} days"));
        $st = $conn->prepare("SELECT c.id, c.fecha, c.total, c.saldo_pendiente, c.estado, p.nombre, p.apellido
            FROM cotizaciones c LEFT JOIN pacientes p ON p.id = c.paciente_id
            WHERE LOWER(COALESCE(c.estado, '')) = 'pendiente' AND COALESCE(c.total_pagado, 0) = 0 AND COALESCE(c.saldo_pendiente, 0) > 0
              AND COALESCE(c.es_adenda, 0) = 0 AND c.fecha < ?
            ORDER BY c.fecha ASC LIMIT ?");
        if (!$st) {
            return $salida;
        }
        $st->bind_param('si', $corte, $limite);
        $st->execute();
        $res = $st->get_result();
        $hoy = substr($ahora, 0, 10);
        while ($c = $res->fetch_assoc()) {
            $id = (int)$c['id'];
            $farmacia = self::esSoloFarmacia($conn, $id);
            $umbral = $farmacia ? (int)$config['dias_farmacia'] : (int)$config['dias_servicios'];
            if ($umbral <= 0) {
                continue;
            }
            $edad = (int)floor((strtotime($ahora) - strtotime((string)$c['fecha'])) / 86400);
            if ($edad < $umbral) {
                continue;
            }
            $motivos = self::motivosNoSegura($conn, $id, $hoy);
            $fila = [
                'id' => $id,
                'fecha' => $c['fecha'],
                'dias' => $edad,
                'paciente' => trim(($c['nombre'] ?? '') . ' ' . ($c['apellido'] ?? '')),
                'total' => (float)$c['total'],
                'saldo' => (float)$c['saldo_pendiente'],
                'tipo' => $farmacia ? 'farmacia' : 'servicios',
                'motivos' => $motivos,
            ];
            if ($motivos) {
                $salida['revisar'][] = $fila;
            } else {
                $salida['seguras'][] = $fila;
                $salida['total_seguras'] += $fila['saldo'];
            }
        }
        $st->close();
        return $salida;
    }

    /** Re-verifica una cotizacion al momento de anular: debe seguir siendo vencida y segura. */
    public static function puedeAnularComoVencida(mysqli $conn, int $cotizacionId, ?array $config = null, ?string $ahora = null): bool {
        $config = $config ?? self::configuracion($conn);
        $ahora = $ahora ?? date('Y-m-d H:i:s');
        $st = $conn->prepare("SELECT fecha, estado, total_pagado, saldo_pendiente FROM cotizaciones WHERE id = ? LIMIT 1");
        if (!$st) {
            return false;
        }
        $st->bind_param('i', $cotizacionId);
        $st->execute();
        $c = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$c || strtolower((string)$c['estado']) !== 'pendiente' || (float)$c['total_pagado'] > 0 || (float)$c['saldo_pendiente'] <= 0) {
            return false;
        }
        $umbral = self::esSoloFarmacia($conn, $cotizacionId) ? (int)$config['dias_farmacia'] : (int)$config['dias_servicios'];
        if ($umbral <= 0) {
            return false;
        }
        $edad = (int)floor((strtotime($ahora) - strtotime((string)$c['fecha'])) / 86400);
        return $edad >= $umbral && self::motivosNoSegura($conn, $cotizacionId, substr($ahora, 0, 10)) === [];
    }
}
