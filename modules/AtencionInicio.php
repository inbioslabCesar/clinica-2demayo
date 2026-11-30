<?php
/**
 * Hora real de atencion de una consulta (distinta de la hora de la cita).
 *
 * consultas.atencion_apertura_en: primera apertura de la HC por el medico (respaldo).
 * consultas.atencion_inicio_en:   primera edicion real del medico (hora oficial).
 * Ambas las pone el servidor (NOW(), sesion MySQL en hora de Lima) una sola vez, y solo
 * mientras la consulta siga pendiente. Si las columnas no existen, no se registra nada.
 */

const ATENCION_MOMENTOS = ['apertura', 'edicion'];
const ATENCION_ESTADOS_ABIERTOS = ['pendiente', 'falta_cancelar'];

/** Mismo criterio que hc_resolver_medico_sesion_id() de api_historia_clinica.php. */
function atencion_medico_sesion_id(): int
{
    $medicoId = (int)($_SESSION['medico_id'] ?? 0);
    if ($medicoId > 0) {
        return $medicoId;
    }
    $usuario = $_SESSION['usuario'] ?? null;
    if (is_array($usuario) && strtolower(trim((string)($usuario['rol'] ?? ''))) === 'medico') {
        $medicoId = (int)($usuario['medico_id'] ?? ($usuario['id'] ?? 0));
        if ($medicoId > 0) {
            return $medicoId;
        }
    }
    $medico = $_SESSION['medico'] ?? null;
    return is_array($medico) ? (int)($medico['id'] ?? 0) : 0;
}

function atencion_columnas_disponibles(mysqli $conn): bool
{
    $stmt = $conn->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'consultas'
           AND COLUMN_NAME IN ('atencion_apertura_en', 'atencion_inicio_en')"
    );
    if (!$stmt) {
        return false;
    }
    $stmt->execute();
    $total = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    return $total === 2;
}

function atencion_leer(mysqli $conn, int $consultaId): ?array
{
    $stmt = $conn->prepare(
        'SELECT medico_id, estado, atencion_apertura_en, atencion_inicio_en FROM consultas WHERE id = ? LIMIT 1'
    );
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $consultaId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Registra un momento de la atencion.
 *
 * @param int $medicoSesionId Medico de la sesion; solo el medico dueno de la consulta registra.
 * @return array{success:bool, registrado:bool, motivo:string, apertura_en:?string, inicio_en:?string}
 */
function atencion_registrar(mysqli $conn, int $consultaId, string $momento, int $medicoSesionId): array
{
    $respuesta = static function (bool $registrado, string $motivo, ?array $fila): array {
        return [
            'success' => true,
            'registrado' => $registrado,
            'motivo' => $motivo,
            'apertura_en' => $fila['atencion_apertura_en'] ?? null,
            'inicio_en' => $fila['atencion_inicio_en'] ?? null,
        ];
    };

    if ($consultaId <= 0 || !in_array($momento, ATENCION_MOMENTOS, true)) {
        return ['success' => false, 'registrado' => false, 'motivo' => 'solicitud_invalida', 'apertura_en' => null, 'inicio_en' => null];
    }
    if (!atencion_columnas_disponibles($conn)) {
        return $respuesta(false, 'sin_columnas', null);
    }

    $fila = atencion_leer($conn, $consultaId);
    if ($fila === null) {
        return $respuesta(false, 'consulta_inexistente', null);
    }
    if ($medicoSesionId <= 0 || (int)$fila['medico_id'] !== $medicoSesionId) {
        return $respuesta(false, 'no_es_el_medico', $fila);
    }
    if (!in_array((string)$fila['estado'], ATENCION_ESTADOS_ABIERTOS, true)) {
        return $respuesta(false, 'consulta_cerrada', $fila);
    }

    // Condicionado a IS NULL: dos pestanas o reintentos no pueden mover la hora ya registrada.
    if ($momento === 'apertura') {
        $sql = "UPDATE consultas SET atencion_apertura_en = NOW()
                WHERE id = ? AND atencion_apertura_en IS NULL AND estado IN ('pendiente', 'falta_cancelar')";
    } else {
        $sql = "UPDATE consultas SET atencion_inicio_en = NOW(), atencion_apertura_en = COALESCE(atencion_apertura_en, NOW())
                WHERE id = ? AND atencion_inicio_en IS NULL AND estado IN ('pendiente', 'falta_cancelar')";
    }
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return $respuesta(false, 'error_interno', $fila);
    }
    $stmt->bind_param('i', $consultaId);
    $stmt->execute();
    $registrado = $stmt->affected_rows > 0;
    $stmt->close();

    return $respuesta($registrado, $registrado ? 'registrado' : 'ya_registrado', atencion_leer($conn, $consultaId));
}
