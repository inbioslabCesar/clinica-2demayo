<?php
/**
 * Canal por el que se reservo una cita (WhatsApp, llamada, presencial...). Se guarda por clave de cita (la misma de LlegadasPaciente)
 * para medir de donde llegan los pacientes. Opcional: si nadie lo elige, la cita queda sin canal.
 */
final class CanalCita {
    public const CANALES = ['whatsapp', 'llamada', 'presencial', 'instagram', 'facebook', 'referido', 'otro'];

    public static function etiquetas(): array {
        return ['whatsapp' => 'WhatsApp', 'llamada' => 'Llamada', 'presencial' => 'Presencial', 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'referido' => 'Referido', 'otro' => 'Otro'];
    }

    public static function asegurarEsquema(mysqli $conn): bool {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $ok = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS citas_canal (
            clave VARCHAR(80) NOT NULL PRIMARY KEY,
            canal VARCHAR(20) NOT NULL,
            registrado_por INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_canal (canal)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        return $ok;
    }

    public static function guardar(mysqli $conn, string $clave, string $canal, int $usuarioId): bool {
        $canal = strtolower(trim($canal));
        if ($clave === '' || !in_array($canal, self::CANALES, true) || !self::asegurarEsquema($conn)) {
            return false;
        }
        $uid = $usuarioId > 0 ? $usuarioId : null;
        $st = $conn->prepare('INSERT INTO citas_canal (clave, canal, registrado_por) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE canal = VALUES(canal), registrado_por = VALUES(registrado_por)');
        if (!$st) {
            return false;
        }
        $st->bind_param('ssi', $clave, $canal, $uid);
        $ok = $st->execute();
        $st->close();
        return $ok;
    }

    /** Agrega 'canal' a cada fila segun la clave que devuelva $claveFn. */
    public static function adjuntar(mysqli $conn, array &$filas, callable $claveFn): void {
        $claves = [];
        foreach ($filas as $f) {
            $c = (string)$claveFn($f);
            if ($c !== '') $claves[$c] = true;
        }
        $mapa = [];
        if ($claves && self::asegurarEsquema($conn)) {
            foreach (array_chunk(array_keys($claves), 200) as $lote) {
                $st = $conn->prepare('SELECT clave, canal FROM citas_canal WHERE clave IN (' . implode(',', array_fill(0, count($lote), '?')) . ')');
                if (!$st) continue;
                $st->bind_param(str_repeat('s', count($lote)), ...$lote);
                $st->execute();
                $r = $st->get_result();
                while ($row = $r->fetch_assoc()) {
                    $mapa[(string)$row['clave']] = (string)$row['canal'];
                }
                $st->close();
            }
        }
        foreach ($filas as &$f) {
            $c = (string)$claveFn($f);
            $f['canal'] = $c !== '' ? ($mapa[$c] ?? null) : null;
        }
        unset($f);
    }
}
