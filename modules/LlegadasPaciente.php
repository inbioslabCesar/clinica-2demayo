<?php
/**
 * Llegada del paciente a la clinica (un registro por paciente y dia).
 * La llegada es a la clinica, no a una cita: cada area (medico, laboratorio, imagenologia) la ve solo si el paciente
 * tiene algo agendado u ordenado alli ese dia. La hora se guarda UNA vez y no se sobrescribe al avanzar estados.
 * Ver docs/2026-12-28_recordatorios_agenda_del_dia_diseno.md.
 */
final class LlegadasPaciente {
    public const ORIGENES = ['boton', 'espontaneo', 'cobro', 'triaje'];

    public static function normalizarOrigen($origen): string {
        $o = strtolower(trim((string)$origen));
        return in_array($o, self::ORIGENES, true) ? $o : 'boton';
    }

    public static function fechaValida($fecha): bool {
        $f = trim((string)$fecha);
        return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) && checkdate((int)substr($f, 5, 2), (int)substr($f, 8, 2), (int)substr($f, 0, 4));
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

    /** Color de la espera: verde < 20 min, amarillo 20-39, rojo >= 40 (umbrales configurables por quien lo llame). */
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
        $ok = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS agenda_llegadas (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            paciente_id INT NOT NULL,
            fecha DATE NOT NULL,
            llegada_en DATETIME NOT NULL,
            registrado_por INT NULL,
            origen VARCHAR(16) NOT NULL DEFAULT 'boton',
            estimada TINYINT(1) NOT NULL DEFAULT 0,
            anulada_en DATETIME NULL,
            anulada_por INT NULL,
            anulada_motivo VARCHAR(255) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_llegada_paciente_fecha (paciente_id, fecha),
            KEY idx_llegada_fecha (fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        return $ok;
    }

    /**
     * Registra la llegada. Idempotente: si ya hay una llegada vigente no cambia su hora. Una llegada manual («boton»/«espontaneo»)
     * reemplaza a una estimada (cobro/triaje); una estimada nunca pisa a una real. Devuelve la llegada vigente.
     * @return array{llegada_en:string,origen:string,estimada:int,registrado_por:?int,nueva:bool}|null
     */
    public static function registrar(mysqli $conn, int $pacienteId, string $fecha, int $usuarioId, string $origen = 'boton', ?string $cuando = null): ?array {
        if ($pacienteId <= 0 || !self::fechaValida($fecha) || !self::asegurarEsquema($conn)) {
            return null;
        }
        $origen = self::normalizarOrigen($origen);
        $estimada = in_array($origen, ['cobro', 'triaje'], true) ? 1 : 0;
        $cuando = $cuando !== null && strtotime($cuando) !== false ? date('Y-m-d H:i:s', strtotime($cuando)) : date('Y-m-d H:i:s');

        $actual = self::obtener($conn, $pacienteId, $fecha);
        if ($actual !== null) {
            $reemplazaEstimada = ((int)$actual['estimada'] === 1 && $estimada === 0);
            if (!$reemplazaEstimada) {
                $actual['nueva'] = false;
                return $actual;
            }
        }

        $uid = $usuarioId > 0 ? $usuarioId : null;
        $st = $conn->prepare("INSERT INTO agenda_llegadas (paciente_id, fecha, llegada_en, registrado_por, origen, estimada)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE llegada_en = VALUES(llegada_en), registrado_por = VALUES(registrado_por), origen = VALUES(origen),
                estimada = VALUES(estimada), anulada_en = NULL, anulada_por = NULL, anulada_motivo = NULL");
        if (!$st) {
            return null;
        }
        $st->bind_param('issisi', $pacienteId, $fecha, $cuando, $uid, $origen, $estimada);
        $ok = $st->execute();
        $st->close();
        if (!$ok) {
            return null;
        }
        $nueva = self::obtener($conn, $pacienteId, $fecha);
        if ($nueva !== null) {
            $nueva['nueva'] = true;
        }
        return $nueva;
    }

    /** Deshace la llegada vigente (queda auditada con motivo). */
    public static function anular(mysqli $conn, int $pacienteId, string $fecha, int $usuarioId, string $motivo): bool {
        $motivo = trim($motivo);
        if ($pacienteId <= 0 || !self::fechaValida($fecha) || $motivo === '' || !self::asegurarEsquema($conn)) {
            return false;
        }
        $motivo = mb_substr($motivo, 0, 255, 'UTF-8');
        $uid = $usuarioId > 0 ? $usuarioId : null;
        $ahora = date('Y-m-d H:i:s');
        $st = $conn->prepare('UPDATE agenda_llegadas SET anulada_en = ?, anulada_por = ?, anulada_motivo = ? WHERE paciente_id = ? AND fecha = ? AND anulada_en IS NULL');
        if (!$st) {
            return false;
        }
        $st->bind_param('sisis', $ahora, $uid, $motivo, $pacienteId, $fecha);
        $st->execute();
        $afectadas = $st->affected_rows;
        $st->close();
        return $afectadas > 0;
    }

    /** @return array{llegada_en:string,origen:string,estimada:int,registrado_por:?int}|null llegada vigente (no anulada) */
    public static function obtener(mysqli $conn, int $pacienteId, string $fecha): ?array {
        if (!self::asegurarEsquema($conn)) {
            return null;
        }
        $st = $conn->prepare('SELECT llegada_en, origen, estimada, registrado_por FROM agenda_llegadas WHERE paciente_id = ? AND fecha = ? AND anulada_en IS NULL LIMIT 1');
        if (!$st) {
            return null;
        }
        $st->bind_param('is', $pacienteId, $fecha);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
        return $r ? ['llegada_en' => (string)$r['llegada_en'], 'origen' => (string)$r['origen'], 'estimada' => (int)$r['estimada'], 'registrado_por' => $r['registrado_por'] !== null ? (int)$r['registrado_por'] : null] : null;
    }

    /**
     * Llegadas vigentes de un conjunto de (paciente, fecha). Devuelve ['<paciente_id>|<fecha>' => llegada].
     * @param array<int,array{paciente_id:mixed,fecha:mixed}> $filas
     */
    public static function mapaPorFilas(mysqli $conn, array $filas, string $campoFecha = 'fecha'): array {
        $porFecha = [];
        foreach ($filas as $f) {
            $pid = (int)($f['paciente_id'] ?? 0);
            $fecha = substr((string)($f[$campoFecha] ?? ''), 0, 10);
            if ($pid > 0 && self::fechaValida($fecha)) {
                $porFecha[$fecha][$pid] = true;
            }
        }
        if (!$porFecha || !self::asegurarEsquema($conn)) {
            return [];
        }
        $mapa = [];
        foreach ($porFecha as $fecha => $ids) {
            $lista = implode(',', array_map('intval', array_keys($ids)));
            $st = $conn->prepare("SELECT paciente_id, llegada_en, origen, estimada FROM agenda_llegadas WHERE fecha = ? AND anulada_en IS NULL AND paciente_id IN ($lista)");
            if (!$st) {
                continue;
            }
            $st->bind_param('s', $fecha);
            $st->execute();
            $res = $st->get_result();
            while ($r = $res->fetch_assoc()) {
                $mapa[(int)$r['paciente_id'] . '|' . $fecha] = ['llegada_en' => (string)$r['llegada_en'], 'origen' => (string)$r['origen'], 'estimada' => (int)$r['estimada']];
            }
            $st->close();
        }
        return $mapa;
    }

    /** Agrega llegada_en/llegada_origen/llegada_estimada a cada fila (en sitio). */
    public static function adjuntar(mysqli $conn, array &$filas, string $campoFecha = 'fecha', ?string $campoDesde = null): void {
        $mapa = self::mapaPorFilas($conn, $filas, $campoFecha);
        foreach ($filas as &$f) {
            $k = (int)($f['paciente_id'] ?? 0) . '|' . substr((string)($f[$campoFecha] ?? ''), 0, 10);
            $l = $mapa[$k] ?? null;
            $f['llegada_en'] = $l['llegada_en'] ?? null;
            $f['llegada_origen'] = $l['origen'] ?? null;
            $f['llegada_estimada'] = $l ? (int)$l['estimada'] : 0;
            // La espera de un servicio cuenta desde que se pidio/cotizo si eso fue despues de llegar (ej. llego a las 9, a las 10
            // le cotizan una ecografia: espera 0 min por la ecografia, no 60).
            $desde = $f['llegada_en'];
            if ($campoDesde !== null && $f['llegada_en'] !== null && !empty($f[$campoDesde]) && strtotime((string)$f[$campoDesde]) > strtotime((string)$f['llegada_en'])) {
                $desde = (string)$f[$campoDesde];
                $f['espera_desde_pedido'] = 1;
            }
            $f['espera_min'] = self::esperaMinutos($desde);
        }
        unset($f);
    }
}
