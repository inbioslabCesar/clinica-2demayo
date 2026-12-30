<?php
/**
 * Llegada del paciente A UNA CITA (consulta o servicio), marcada solo por recepcion con el boton "Llegó".
 * No hay llegada por dia: si el paciente vino antes por otra cosa, esa hora NO se reutiliza. Cada cita tiene su propia llegada.
 *
 * Clave de la cita (una por cita, la misma desde todos los paneles):
 *   consulta:{consulta_id}
 *   serv:{cotizacion_id}:{area}:{YYYY-MM-DD}     area = lab | imagen | proc | otro   (fecha = dia programado del servicio)
 * Ver docs/2026-12-28_recordatorios_agenda_del_dia_diseno.md.
 */
final class LlegadasPaciente {
    public static function fechaValida($fecha): bool {
        $f = trim((string)$fecha);
        return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) && checkdate((int)substr($f, 5, 2), (int)substr($f, 8, 2), (int)substr($f, 0, 4));
    }

    /** lab | imagen | proc | otro | '' (farmacia, paquetes y consultas no tienen area de servicio) */
    public static function areaDeServicio($servicioTipo): string {
        $t = strtolower(trim((string)$servicioTipo));
        $t = str_replace(['á', 'é', 'í', 'ó', 'ú', ' ', '-', '_'], ['a', 'e', 'i', 'o', 'u', '', '', ''], $t);
        if ($t === 'laboratorio') return 'lab';
        if (in_array($t, ['ecografia', 'rayosx', 'rx', 'tomografia', 'imagenologia', 'imagen', 'resonancia', 'mamografia', 'densitometria'], true)) return 'imagen';
        if (in_array($t, ['procedimiento', 'procedimientos'], true)) return 'proc';
        if (in_array($t, ['operacion', 'hospitalizacion', 'cirugia'], true)) return 'otro';
        return '';
    }

    public static function claveConsulta($consultaId): string {
        $id = (int)$consultaId;
        return $id > 0 ? 'consulta:' . $id : '';
    }

    public static function claveServicio($cotizacionId, $servicioTipo, $fecha): string {
        $cot = (int)$cotizacionId;
        $area = self::areaDeServicio($servicioTipo);
        $f = substr(trim((string)$fecha), 0, 10);
        if ($cot <= 0 || $area === '' || !self::fechaValida($f)) {
            return '';
        }
        return 'serv:' . $cot . ':' . $area . ':' . $f;
    }

    /** Minutos transcurridos desde la llegada (null si no hay llegada o es futura). Ambos en hora de Lima. */
    public static function esperaMinutos(?string $llegadaEn, ?string $ahora = null): ?int {
        if ($llegadaEn === null || trim($llegadaEn) === '') {
            return null;
        }
        $l = strtotime($llegadaEn);
        $a = strtotime($ahora ?? date('Y-m-d H:i:s'));
        if ($l === false || $a === false || $a < $l) {
            return null;
        }
        return (int)floor(($a - $l) / 60);
    }

    /** Color de la espera: verde < 20 min, amarillo 20-39, rojo >= 40. */
    public static function nivelEspera(?int $minutos, int $amarillo = 20, int $rojo = 40): string {
        if ($minutos === null) return 'sin_dato';
        if ($minutos >= $rojo) return 'rojo';
        if ($minutos >= $amarillo) return 'amarillo';
        return 'verde';
    }

    public static function asegurarEsquema(mysqli $conn): bool {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $ok = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS llegadas_cita (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            clave VARCHAR(80) NOT NULL,
            paciente_id INT NOT NULL,
            fecha DATE NOT NULL,
            llegada_en DATETIME NOT NULL,
            registrado_por INT NULL,
            anulada_en DATETIME NULL,
            anulada_por INT NULL,
            anulada_motivo VARCHAR(255) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_llegada_clave (clave),
            KEY idx_llegada_paciente_fecha (paciente_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if ($ok) {
            // consulta_id: permite unir la llegada con la consulta por numero (orden de llegada en el panel del medico) sin comparar textos.
            $col = @$conn->query("SHOW COLUMNS FROM llegadas_cita LIKE 'consulta_id'");
            if ($col && $col->num_rows === 0) {
                @$conn->query('ALTER TABLE llegadas_cita ADD COLUMN consulta_id BIGINT UNSIGNED NULL DEFAULT NULL, ADD KEY idx_llegada_consulta (consulta_id)');
                @$conn->query("UPDATE llegadas_cita SET consulta_id = CAST(SUBSTRING(clave, 10) AS UNSIGNED) WHERE consulta_id IS NULL AND clave LIKE 'consulta:%'");
            }
        }
        return $ok;
    }

    /**
     * Registra la llegada a una cita. Idempotente: si ya hay una vigente, no cambia su hora.
     * @return array{clave:string,llegada_en:string,registrado_por:?int,nueva:bool}|null
     */
    public static function registrar(mysqli $conn, string $clave, int $pacienteId, string $fecha, int $usuarioId, ?string $cuando = null): ?array {
        if ($clave === '' || $pacienteId <= 0 || !self::fechaValida($fecha) || !self::asegurarEsquema($conn)) {
            return null;
        }
        $cuando = $cuando !== null && strtotime($cuando) !== false ? date('Y-m-d H:i:s', strtotime($cuando)) : date('Y-m-d H:i:s');
        $actual = self::obtener($conn, $clave);
        if ($actual !== null) {
            $actual['nueva'] = false;
            return $actual;
        }
        $uid = $usuarioId > 0 ? $usuarioId : null;
        $consultaId = preg_match('/^consulta:(\d+)$/', $clave, $mc) ? (int)$mc[1] : null;
        $st = $conn->prepare("INSERT INTO llegadas_cita (clave, paciente_id, fecha, llegada_en, registrado_por, consulta_id) VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE paciente_id = VALUES(paciente_id), fecha = VALUES(fecha), llegada_en = VALUES(llegada_en),
                registrado_por = VALUES(registrado_por), consulta_id = VALUES(consulta_id), anulada_en = NULL, anulada_por = NULL, anulada_motivo = NULL");
        if (!$st) {
            return null;
        }
        $st->bind_param('sissii', $clave, $pacienteId, $fecha, $cuando, $uid, $consultaId);
        $ok = $st->execute();
        $st->close();
        if (!$ok) {
            return null;
        }
        $nueva = self::obtener($conn, $clave);
        if ($nueva !== null) {
            $nueva['nueva'] = true;
        }
        return $nueva;
    }

    /** Deshace la llegada vigente (queda auditada con motivo). */
    public static function anular(mysqli $conn, string $clave, int $usuarioId, string $motivo): bool {
        $motivo = trim($motivo);
        if ($clave === '' || $motivo === '' || !self::asegurarEsquema($conn)) {
            return false;
        }
        $motivo = mb_substr($motivo, 0, 255, 'UTF-8');
        $uid = $usuarioId > 0 ? $usuarioId : null;
        $ahora = date('Y-m-d H:i:s');
        $st = $conn->prepare('UPDATE llegadas_cita SET anulada_en = ?, anulada_por = ?, anulada_motivo = ? WHERE clave = ? AND anulada_en IS NULL');
        if (!$st) {
            return false;
        }
        $st->bind_param('siss', $ahora, $uid, $motivo, $clave);
        $st->execute();
        $afectadas = $st->affected_rows;
        $st->close();
        return $afectadas > 0;
    }

    /** @return array{clave:string,llegada_en:string,registrado_por:?int}|null llegada vigente (no anulada) */
    public static function obtener(mysqli $conn, string $clave): ?array {
        if ($clave === '' || !self::asegurarEsquema($conn)) {
            return null;
        }
        $st = $conn->prepare('SELECT clave, llegada_en, registrado_por FROM llegadas_cita WHERE clave = ? AND anulada_en IS NULL LIMIT 1');
        if (!$st) {
            return null;
        }
        $st->bind_param('s', $clave);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
        return $r ? ['clave' => (string)$r['clave'], 'llegada_en' => (string)$r['llegada_en'], 'registrado_por' => $r['registrado_por'] !== null ? (int)$r['registrado_por'] : null] : null;
    }

    /**
     * Claves de las citas de HOY de un paciente que aun no tienen llegada (consultas activas y servicios agendados de hoy).
     * Sirve para el boton "Llegó a todo lo de ahora".
     * @return string[]
     */
    public static function clavesPendientesDeHoy(mysqli $conn, int $pacienteId, string $hoy): array {
        $claves = [];
        $res = $conn->prepare("SELECT id FROM consultas WHERE paciente_id = ? AND fecha = ? AND LOWER(TRIM(COALESCE(estado, ''))) NOT IN ('cancelada', 'cancelado', 'anulada', 'anulado', 'completada', 'completado')");
        if ($res) {
            $res->bind_param('is', $pacienteId, $hoy);
            $res->execute();
            $r = $res->get_result();
            while ($row = $r->fetch_assoc()) {
                $c = self::claveConsulta($row['id']);
                if ($c !== '') $claves[$c] = true;
            }
            $res->close();
        }
        $res = @$conn->prepare("SELECT cotizacion_id, servicio_tipo FROM agenda_servicios_cotizacion WHERE paciente_id = ? AND fecha_programada = ? AND LOWER(TRIM(COALESCE(estado_evento, ''))) NOT IN ('cancelado', 'anulado', 'anulada', 'atendido', 'no_asistio')");
        if ($res) {
            $res->bind_param('is', $pacienteId, $hoy);
            $res->execute();
            $r = $res->get_result();
            while ($row = $r->fetch_assoc()) {
                $c = self::claveServicio($row['cotizacion_id'], $row['servicio_tipo'], $hoy);
                if ($c !== '') $claves[$c] = true;
            }
            $res->close();
        }
        $pendientes = [];
        foreach (array_keys($claves) as $c) {
            if (self::obtener($conn, $c) === null) {
                $pendientes[] = $c;
            }
        }
        return $pendientes;
    }

    /**
     * Agrega llegada_clave, llegada_en y espera_min a cada fila. $claveFn(array $fila): string devuelve la clave de la cita
     * de esa fila ('' si la fila no es una cita con llegada).
     */
    public static function adjuntar(mysqli $conn, array &$filas, callable $claveFn): void {
        $claves = [];
        foreach ($filas as $f) {
            $c = (string)$claveFn($f);
            if ($c !== '') $claves[$c] = true;
        }
        $mapa = [];
        if ($claves && self::asegurarEsquema($conn)) {
            foreach (array_chunk(array_keys($claves), 200) as $lote) {
                $ph = implode(',', array_fill(0, count($lote), '?'));
                $st = $conn->prepare("SELECT clave, llegada_en FROM llegadas_cita WHERE anulada_en IS NULL AND clave IN ($ph)");
                if (!$st) continue;
                $st->bind_param(str_repeat('s', count($lote)), ...$lote);
                $st->execute();
                $r = $st->get_result();
                while ($row = $r->fetch_assoc()) {
                    $mapa[(string)$row['clave']] = (string)$row['llegada_en'];
                }
                $st->close();
            }
        }
        $ahora = date('Y-m-d H:i:s');
        foreach ($filas as &$f) {
            $c = (string)$claveFn($f);
            $f['llegada_clave'] = $c !== '' ? $c : null;
            $f['llegada_en'] = $c !== '' ? ($mapa[$c] ?? null) : null;
            $f['espera_min'] = self::esperaMinutos($f['llegada_en'], $ahora);
        }
        unset($f);
    }
}
