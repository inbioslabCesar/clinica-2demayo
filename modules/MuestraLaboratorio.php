<?php
/**
 * "Muestra tomada" de una orden de laboratorio: hora en que se tomó la muestra y quién.
 * Junto con la llegada del paciente (agenda_llegadas) permite medir: llegada -> muestra y llegada -> resultado.
 * Columnas autocreadas; no cambia nada para las clínicas hasta que se use el botón.
 */
final class MuestraLaboratorio {
    public static function asegurarEsquema(mysqli $conn): bool {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $ok = true;
        $cols = [
            'muestra_tomada_en' => 'ALTER TABLE ordenes_laboratorio ADD COLUMN muestra_tomada_en DATETIME NULL DEFAULT NULL',
            'muestra_tomada_por' => 'ALTER TABLE ordenes_laboratorio ADD COLUMN muestra_tomada_por INT NULL DEFAULT NULL',
        ];
        foreach ($cols as $col => $sql) {
            $st = $conn->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
            if (!$st) { return $ok = false; }
            $t = 'ordenes_laboratorio';
            $st->bind_param('ss', $t, $col);
            $st->execute();
            $existe = $st->get_result()->num_rows > 0;
            $st->close();
            if (!$existe && !@$conn->query($sql)) {
                return $ok = false;
            }
        }
        return $ok;
    }

    /** Marca (o deshace) la muestra tomada. Idempotente: marcar dos veces no cambia la hora. */
    public static function marcar(mysqli $conn, int $ordenId, int $usuarioId, bool $deshacer = false, ?string $cuando = null): ?array {
        if ($ordenId <= 0 || !self::asegurarEsquema($conn)) {
            return null;
        }
        if ($deshacer) {
            $st = $conn->prepare('UPDATE ordenes_laboratorio SET muestra_tomada_en = NULL, muestra_tomada_por = NULL WHERE id = ?');
            $st->bind_param('i', $ordenId);
            $st->execute();
            $st->close();
            return ['muestra_tomada_en' => null, 'muestra_tomada_por' => null];
        }
        $cuando = $cuando !== null && strtotime($cuando) !== false ? date('Y-m-d H:i:s', strtotime($cuando)) : date('Y-m-d H:i:s');
        $uid = $usuarioId > 0 ? $usuarioId : null;
        $st = $conn->prepare('UPDATE ordenes_laboratorio SET muestra_tomada_en = ?, muestra_tomada_por = ? WHERE id = ? AND muestra_tomada_en IS NULL');
        $st->bind_param('sii', $cuando, $uid, $ordenId);
        $st->execute();
        $st->close();
        $st = $conn->prepare('SELECT muestra_tomada_en, muestra_tomada_por FROM ordenes_laboratorio WHERE id = ? LIMIT 1');
        $st->bind_param('i', $ordenId);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
        return $r ?: null;
    }

    public static function minutosEntre(?string $desde, ?string $hasta): ?int {
        if ($desde === null || $hasta === null || trim($desde) === '' || trim($hasta) === '') {
            return null;
        }
        $a = strtotime($desde);
        $b = strtotime($hasta);
        if ($a === false || $b === false || $b < $a) {
            return null;
        }
        return (int)floor(($b - $a) / 60);
    }

    /**
     * Agrega muestra_tomada_en, muestra_min (llegada -> muestra) y resultado_min (llegada -> ultimo resultado)
     * a las filas que ya traen llegada_en (ver LlegadasPaciente::adjuntar). Cada fila debe traer 'id' de la orden.
     */
    public static function adjuntar(mysqli $conn, array &$filas): void {
        if (!$filas || !self::asegurarEsquema($conn)) {
            return;
        }
        $ids = array_values(array_unique(array_filter(array_map(fn($f) => (int)($f['id'] ?? 0), $filas))));
        if (!$ids) {
            return;
        }
        $in = implode(',', $ids);
        $muestras = [];
        $res = $conn->query("SELECT id, muestra_tomada_en FROM ordenes_laboratorio WHERE id IN ($in)");
        while ($res && ($r = $res->fetch_assoc())) {
            $muestras[(int)$r['id']] = $r['muestra_tomada_en'];
        }
        $resultados = [];
        $res = $conn->query("SELECT orden_id, MAX(fecha) AS ultimo FROM resultados_laboratorio WHERE orden_id IN ($in) GROUP BY orden_id");
        while ($res && ($r = $res->fetch_assoc())) {
            $resultados[(int)$r['orden_id']] = $r['ultimo'];
        }
        foreach ($filas as &$f) {
            $id = (int)($f['id'] ?? 0);
            $m = $muestras[$id] ?? null;
            $f['muestra_tomada_en'] = $m;
            $f['muestra_min'] = self::minutosEntre($f['llegada_en'] ?? null, $m);
            $estado = strtolower((string)($f['estado'] ?? ''));
            $f['resultado_min'] = ($estado === 'completado') ? self::minutosEntre($f['llegada_en'] ?? null, $resultados[$id] ?? null) : null;
        }
        unset($f);
    }
}
