<?php
/**
 * Reglas de reparto médico/clínica definidas POR MÉDICO (no por tarifa).
 *
 * Permite tener una sola tarifa general por servicio (precio único) y configurar una vez por médico
 * cuánto deja a la clínica. Prioridad de resolución (la más específica gana):
 *   1) regla médico + tarifa concreta
 *   2) regla médico + tipo de servicio (consulta, ecografia, rayosx, procedimientos, operacion)
 *   3) regla general del médico (todos los servicios)
 *   4) (fuera de este módulo) reparto por defecto de la tarifa
 *
 * Modalidad 'hora' (medico_condiciones_pago): el médico no lleva nada por acto; cobra por horas.
 */
class ReglaRepartoMedicoModule
{
    public const MODOS = ['monto_fijo_clinica', 'monto_fijo_medico', 'porcentaje_medico'];
    public const TIPOS_SERVICIO = ['consulta', 'ecografia', 'rayosx', 'procedimientos', 'operacion'];

    public static function ensureTable($conn): void
    {
        $conn->query("CREATE TABLE IF NOT EXISTS medico_reglas_reparto (
            id INT AUTO_INCREMENT PRIMARY KEY,
            medico_id INT NOT NULL,
            tarifa_id INT NOT NULL DEFAULT 0,
            servicio_tipo VARCHAR(30) NOT NULL DEFAULT '',
            modo ENUM('monto_fijo_clinica','monto_fijo_medico','porcentaje_medico') NOT NULL,
            valor DECIMAL(10,2) NOT NULL DEFAULT 0,
            activo TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_regla (medico_id, tarifa_id, servicio_tipo),
            KEY idx_medico (medico_id)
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

    /** true si el médico tiene condiciones activas con modalidad 'hora'. */
    public static function medicoEsPorHora($conn, int $medicoId): bool
    {
        if ($medicoId <= 0 || !self::tablaExiste($conn, 'medico_condiciones_pago')) return false;
        $stmt = $conn->prepare("SELECT modalidad_pago FROM medico_condiciones_pago WHERE medico_id = ? AND activo = 1 LIMIT 1");
        if (!$stmt) return false;
        $stmt->bind_param('i', $medicoId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return strtolower((string)($row['modalidad_pago'] ?? 'acto')) === 'hora';
    }

    /**
     * Devuelve la regla aplicable o null. Estructura: ['modo'=>..., 'valor'=>float, 'origen'=>'tarifa|tipo|general'].
     */
    public static function resolverRegla($conn, int $medicoId, int $tarifaId, string $servicioTipo): ?array
    {
        if ($medicoId <= 0 || !self::tablaExiste($conn, 'medico_reglas_reparto')) return null;

        $stmt = $conn->prepare("SELECT tarifa_id, servicio_tipo, modo, valor
            FROM medico_reglas_reparto
            WHERE medico_id = ? AND activo = 1
              AND ((tarifa_id = ? AND ? > 0) OR (tarifa_id = 0 AND (servicio_tipo = ? OR servicio_tipo = '')))
            ORDER BY (tarifa_id > 0) DESC, (servicio_tipo <> '') DESC
            LIMIT 1");
        if (!$stmt) return null;
        $stmt->bind_param('iiis', $medicoId, $tarifaId, $tarifaId, $servicioTipo);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) return null;

        return [
            'modo' => (string)$row['modo'],
            'valor' => (float)$row['valor'],
            'origen' => ((int)$row['tarifa_id'] > 0) ? 'tarifa' : (((string)$row['servicio_tipo'] !== '') ? 'tipo' : 'general'),
        ];
    }

    /**
     * Calcula el reparto para un detalle. Devuelve ['monto_medico','monto_clinica','porcentaje_medico','porcentaje_clinica'] o null.
     */
    public static function calcular(array $regla, float $tarifaTotal, float $cantidad): ?array
    {
        $tarifaTotal = round(max(0.0, $tarifaTotal), 2);
        $cantidad = $cantidad > 0 ? $cantidad : 1.0;
        $valor = max(0.0, (float)$regla['valor']);

        switch ($regla['modo']) {
            case 'monto_fijo_clinica':
                $clinica = round(min($valor * $cantidad, $tarifaTotal), 2);
                $medico = round($tarifaTotal - $clinica, 2);
                break;
            case 'monto_fijo_medico':
                $medico = round(min($valor * $cantidad, $tarifaTotal), 2);
                $clinica = round($tarifaTotal - $medico, 2);
                break;
            case 'porcentaje_medico':
                $medico = round($tarifaTotal * min($valor, 100.0) / 100, 2);
                $clinica = round($tarifaTotal - $medico, 2);
                break;
            default:
                return null;
        }

        return [
            'monto_medico' => $medico,
            'monto_clinica' => $clinica,
            'porcentaje_medico' => $tarifaTotal > 0 ? round($medico * 100 / $tarifaTotal, 2) : 0.0,
            'porcentaje_clinica' => $tarifaTotal > 0 ? round($clinica * 100 / $tarifaTotal, 2) : 0.0,
        ];
    }
}
