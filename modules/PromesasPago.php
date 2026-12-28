<?php
/**
 * Fecha prometida de pago de un saldo pendiente: recepcion pregunta "¿cuando pagaria?" y la registra.
 * Una promesa vigente por cotizacion. No cambia el estado financiero: solo sirve para recordar el cobro y ver las vencidas.
 */
final class PromesasPago {
    public static function fechaValida($fecha): bool {
        $f = trim((string)$fecha);
        return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) && checkdate((int)substr($f, 5, 2), (int)substr($f, 8, 2), (int)substr($f, 0, 4));
    }

    public static function asegurarEsquema(mysqli $conn): bool {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $ok = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS cotizacion_promesas_pago (
            cotizacion_id INT NOT NULL,
            fecha_promesa DATE NOT NULL,
            nota VARCHAR(255) NULL,
            registrado_por INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (cotizacion_id),
            KEY idx_promesa_fecha (fecha_promesa)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        return $ok;
    }

    public static function guardar(mysqli $conn, int $cotizacionId, string $fecha, string $nota, int $usuarioId): bool {
        if ($cotizacionId <= 0 || !self::fechaValida($fecha) || !self::asegurarEsquema($conn)) {
            return false;
        }
        $nota = mb_substr(trim($nota), 0, 255, 'UTF-8');
        $uid = $usuarioId > 0 ? $usuarioId : null;
        $st = $conn->prepare('INSERT INTO cotizacion_promesas_pago (cotizacion_id, fecha_promesa, nota, registrado_por) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE fecha_promesa = VALUES(fecha_promesa), nota = VALUES(nota), registrado_por = VALUES(registrado_por)');
        if (!$st) {
            return false;
        }
        $st->bind_param('issi', $cotizacionId, $fecha, $nota, $uid);
        $ok = $st->execute();
        $st->close();
        return $ok;
    }

    public static function quitar(mysqli $conn, int $cotizacionId): bool {
        if ($cotizacionId <= 0 || !self::asegurarEsquema($conn)) {
            return false;
        }
        $st = $conn->prepare('DELETE FROM cotizacion_promesas_pago WHERE cotizacion_id = ?');
        if (!$st) {
            return false;
        }
        $st->bind_param('i', $cotizacionId);
        $ok = $st->execute();
        $st->close();
        return $ok;
    }

    /** Una promesa esta vencida si su fecha ya paso y aun hay saldo. */
    public static function estaVencida(?string $fechaPromesa, float $saldo, ?string $hoy = null): bool {
        if ($fechaPromesa === null || $fechaPromesa === '' || $saldo <= 0) {
            return false;
        }
        return substr($fechaPromesa, 0, 10) < ($hoy ?? date('Y-m-d'));
    }

    /** Agrega promesa_fecha, promesa_nota y promesa_vencida a las filas con cotizacion_id y saldo_pendiente. */
    public static function adjuntar(mysqli $conn, array &$filas): void {
        if (!$filas || !self::asegurarEsquema($conn)) {
            return;
        }
        $ids = array_values(array_unique(array_filter(array_map(fn($f) => (int)($f['cotizacion_id'] ?? 0), $filas))));
        $mapa = [];
        if ($ids) {
            $res = $conn->query('SELECT cotizacion_id, fecha_promesa, nota FROM cotizacion_promesas_pago WHERE cotizacion_id IN (' . implode(',', $ids) . ')');
            while ($res && ($r = $res->fetch_assoc())) {
                $mapa[(int)$r['cotizacion_id']] = $r;
            }
        }
        $hoy = date('Y-m-d');
        foreach ($filas as &$f) {
            $saldo = (float)($f['saldo_pendiente'] ?? 0);
            $p = $mapa[(int)($f['cotizacion_id'] ?? 0)] ?? null;
            $vigente = $p !== null && $saldo > 0;
            $f['promesa_fecha'] = $vigente ? (string)$p['fecha_promesa'] : null;
            $f['promesa_nota'] = $vigente ? (string)($p['nota'] ?? '') : null;
            $f['promesa_vencida'] = $vigente && self::estaVencida((string)$p['fecha_promesa'], $saldo, $hoy) ? 1 : 0;
        }
        unset($f);
    }
}
