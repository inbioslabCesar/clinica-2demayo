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
