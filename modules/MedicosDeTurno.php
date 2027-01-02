<?php
/**
 * Medicos "de turno" en una fecha: los que tienen horario (bloques de disponibilidad) cargado para ese dia. Solo lectura.
 * La disponibilidad se guarda por fecha concreta en disponibilidad_medicos (no hay horarios recurrentes).
 */
final class MedicosDeTurno {
    public static function fechaValida(string $f): bool {
        return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) && strtotime($f . ' 12:00:00') !== false;
    }

    /** @return array<int,array<int,array{inicio:string,fin:string}>> medico_id => bloques ordenados */
    public static function porFecha(mysqli $conn, string $fecha): array {
        if (!self::fechaValida($fecha)) {
            return [];
        }
        $st = $conn->prepare('SELECT medico_id, hora_inicio, hora_fin FROM disponibilidad_medicos WHERE fecha = ? AND medico_id > 0 ORDER BY medico_id, hora_inicio');
        if (!$st) {
            return [];
        }
        $st->bind_param('s', $fecha);
        $st->execute();
        $res = $st->get_result();
        $out = [];
        while ($fila = $res->fetch_assoc()) {
            $out[(int)$fila['medico_id']][] = ['inicio' => substr((string)$fila['hora_inicio'], 0, 5), 'fin' => substr((string)$fila['hora_fin'], 0, 5)];
        }
        $st->close();
        return $out;
    }
}
