<?php

/**
 * Ranking de médicos más solicitados para el asistente de atención (solo lectura, sin tablas nuevas).
 * Cuenta las consultas no canceladas de los últimos días y, si se pide, con quién se atendió antes un paciente.
 */
class RankingMedicos
{
    public const DIAS = 90;

    /** @return array<int,int> medico_id => cantidad de consultas */
    public static function porMedico(mysqli $conn, int $dias = self::DIAS): array
    {
        $dias = max(7, min(365, $dias));
        $stmt = $conn->prepare(
            "SELECT medico_id, COUNT(*) AS n FROM consultas
             WHERE medico_id > 0 AND fecha >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
               AND (estado IS NULL OR estado NOT IN ('cancelada'))
             GROUP BY medico_id"
        );
        $stmt->bind_param('i', $dias);
        $stmt->execute();
        $out = [];
        $res = $stmt->get_result();
        while ($fila = $res->fetch_assoc()) {
            $out[(int)$fila['medico_id']] = (int)$fila['n'];
        }
        $stmt->close();
        return $out;
    }

    /**
     * Médicos más usados por tipo de servicio (para sugerir a quién asignar una ecografía, rayos X, procedimiento u operación de tarifa general).
     * Cuenta los servicios cotizados con médico en los últimos días, sin anulados ni eliminados.
     * @return array<string,array<int,int>> tipo normalizado => [medico_id => cantidad]
     */
    public static function porServicio(mysqli $conn, int $dias = self::DIAS): array
    {
        $dias = max(7, min(365, $dias));
        $stmt = $conn->prepare(
            "SELECT d.servicio_tipo, d.medico_id, COUNT(*) AS n
             FROM cotizaciones_detalle d
             JOIN cotizaciones c ON c.id = d.cotizacion_id
             WHERE d.medico_id > 0 AND d.estado_item <> 'eliminado' AND c.estado <> 'anulada'
               AND c.fecha >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
               AND d.servicio_tipo IN ('ecografia','rayosx','rayos_x','procedimiento','procedimientos','operacion','operaciones')
             GROUP BY d.servicio_tipo, d.medico_id"
        );
        $stmt->bind_param('i', $dias);
        $stmt->execute();
        $out = [];
        $res = $stmt->get_result();
        while ($fila = $res->fetch_assoc()) {
            $tipo = self::tipoNormalizado((string)$fila['servicio_tipo']);
            $mid = (int)$fila['medico_id'];
            $out[$tipo][$mid] = ($out[$tipo][$mid] ?? 0) + (int)$fila['n'];
        }
        $stmt->close();
        return $out;
    }

    public static function tipoNormalizado(string $tipo): string
    {
        $t = strtolower(trim($tipo));
        if ($t === 'rayos_x') return 'rayosx';
        if ($t === 'procedimientos') return 'procedimiento';
        if ($t === 'operaciones') return 'operacion';
        return $t;
    }

    /** @return int[] ids de los médicos con quienes se atendió el paciente (el más reciente primero) */
    public static function atendidoAntes(mysqli $conn, int $pacienteId): array
    {
        if ($pacienteId <= 0) return [];
        $stmt = $conn->prepare(
            "SELECT medico_id, MAX(fecha) AS ultima FROM consultas
             WHERE paciente_id = ? AND medico_id > 0 AND (estado IS NULL OR estado NOT IN ('cancelada'))
             GROUP BY medico_id ORDER BY ultima DESC LIMIT 5"
        );
        $stmt->bind_param('i', $pacienteId);
        $stmt->execute();
        $ids = [];
        $res = $stmt->get_result();
        while ($fila = $res->fetch_assoc()) {
            $ids[] = (int)$fila['medico_id'];
        }
        $stmt->close();
        return $ids;
    }
}
