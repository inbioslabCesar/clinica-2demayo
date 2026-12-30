<?php
/**
 * Modo "Por orden de llegada" (por clinica, se activa en Configuracion; apagado por defecto).
 *
 * Para clinicas que atienden rapido y no trabajan con turnos de horario:
 *  - Las consultas se registran SIN validar cupos, horario regular ni choques de hora (la hora lleva segundos reales).
 *  - El orden en "Mis Consultas" es: primero quienes ya llegaron (o son espontaneas, desde que se cotizan) por su hora de
 *    llegada/registro; despues las reservadas que aun no llegan, por la hora reservada. Desempate por orden de registro.
 *  - Las advertencias de agenda del cotizador se apagan.
 * Tabla propia de una sola fila (no toca la configuracion general). Autocreada.
 */
final class ConfiguracionFlujo {
    private static ?bool $cache = null;

    public static function asegurarEsquema(mysqli $conn): bool {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $ok = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS configuracion_flujo (
            id TINYINT NOT NULL PRIMARY KEY,
            orden_llegada TINYINT(1) NOT NULL DEFAULT 0,
            updated_by INT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        return $ok;
    }

    public static function ordenLlegadaActivo(mysqli $conn): bool {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $activo = false;
        if (self::asegurarEsquema($conn)) {
            try {
                $r = $conn->query('SELECT orden_llegada FROM configuracion_flujo WHERE id = 1');
                $row = $r ? $r->fetch_assoc() : null;
                $activo = $row !== null && (int)$row['orden_llegada'] === 1;
            } catch (Throwable $e) {
                $activo = false;
            }
        }
        self::$cache = $activo;
        return $activo;
    }

    public static function guardar(mysqli $conn, bool $activo, int $usuarioId): bool {
        if (!self::asegurarEsquema($conn)) {
            return false;
        }
        $v = $activo ? 1 : 0;
        $uid = $usuarioId > 0 ? $usuarioId : null;
        $st = $conn->prepare('INSERT INTO configuracion_flujo (id, orden_llegada, updated_by) VALUES (1, ?, ?) ON DUPLICATE KEY UPDATE orden_llegada = VALUES(orden_llegada), updated_by = VALUES(updated_by)');
        if (!$st) {
            return false;
        }
        $st->bind_param('ii', $v, $uid);
        $ok = $st->execute();
        $st->close();
        self::$cache = null;
        return $ok;
    }

    /**
     * Hora (HH:MM:SS) con la que se registra una consulta en este modo. Si la hora pedida es el minuto actual (o falta), se usa la
     * hora real con segundos (asi dos pacientes del mismo minuto quedan en su orden de registro); si es otra, se respeta con :00.
     */
    public static function horaDeRegistro(?string $pedida, string $ahora): string {
        $pedida = trim((string)$pedida);
        if ($pedida === '' || substr($pedida, 0, 5) === substr($ahora, 0, 5)) {
            return strlen($ahora) === 8 ? $ahora : substr($ahora, 0, 5) . ':00';
        }
        return strlen($pedida) === 5 ? $pedida . ':00' : substr($pedida, 0, 8);
    }
}
