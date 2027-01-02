<?php
/**
 * Horario de atencion de la clinica, por dia de la semana (un rango por dia): abierto/cerrado, hora de inicio y de fin.
 *
 * NUNCA bloquea nada. Solo sirve para sugerir horas cuando el medico no tiene horario propio (inicio del dia, rango del selector),
 * como hora de referencia en el modo "Por orden de llegada" y como hora de inicio sugerida al crear la disponibilidad de un medico.
 * Por defecto: lunes a viernes 07:00-20:00 abierto; sabado y domingo cerrados. Tabla propia de una sola fila, autocreada.
 */
final class ConfiguracionHorario {
    public const DIAS = ['lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado', 'domingo'];
    public const INICIO_DEFECTO = '07:00';
    public const FIN_DEFECTO = '20:00';

    public static function asegurarEsquema(mysqli $conn): bool {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $ok = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS configuracion_horario (
            id TINYINT NOT NULL PRIMARY KEY,
            horario_json TEXT NOT NULL,
            updated_by INT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        return $ok;
    }

    /** @return array<string,array{abierto:bool,inicio:string,fin:string}> */
    public static function porDefecto(): array {
        $h = [];
        foreach (self::DIAS as $i => $dia) {
            $h[$dia] = ['abierto' => $i < 5, 'inicio' => self::INICIO_DEFECTO, 'fin' => self::FIN_DEFECTO];
        }
        return $h;
    }

    private static function horaValida($v): ?string {
        $t = trim((string)$v);
        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $t, $m)) {
            return null;
        }
        return sprintf('%02d:%s', (int)$m[1], $m[2]);
    }

    /** Normaliza lo recibido: un dia sin datos validos vuelve a su valor por defecto; nunca lanza error (no debe bloquear). */
    public static function normalizar($entrada): array {
        $base = self::porDefecto();
        $entrada = is_array($entrada) ? $entrada : [];
        foreach (self::DIAS as $dia) {
            $d = $entrada[$dia] ?? null;
            if (!is_array($d)) {
                continue;
            }
            $inicio = self::horaValida($d['inicio'] ?? null);
            $fin = self::horaValida($d['fin'] ?? null);
            if ($inicio !== null && $fin !== null && $inicio < $fin) {
                $base[$dia]['inicio'] = $inicio;
                $base[$dia]['fin'] = $fin;
            }
            if (array_key_exists('abierto', $d)) {
                $a = $d['abierto'];
                $base[$dia]['abierto'] = $a === true || $a === 1 || $a === '1' || $a === 'true';
            }
        }
        return $base;
    }

    public static function obtener(mysqli $conn): array {
        if (!self::asegurarEsquema($conn)) {
            return self::porDefecto();
        }
        try {
            $r = $conn->query('SELECT horario_json FROM configuracion_horario WHERE id = 1');
            $row = $r ? $r->fetch_assoc() : null;
            if ($row) {
                return self::normalizar(json_decode((string)$row['horario_json'], true));
            }
        } catch (Throwable $e) {
            // sin datos: valores por defecto
        }
        return self::porDefecto();
    }

    public static function guardar(mysqli $conn, $horario, int $usuarioId): bool {
        if (!self::asegurarEsquema($conn)) {
            return false;
        }
        $json = json_encode(self::normalizar($horario), JSON_UNESCAPED_UNICODE);
        $uid = $usuarioId > 0 ? $usuarioId : null;
        $st = $conn->prepare('INSERT INTO configuracion_horario (id, horario_json, updated_by) VALUES (1, ?, ?) ON DUPLICATE KEY UPDATE horario_json = VALUES(horario_json), updated_by = VALUES(updated_by)');
        if (!$st) {
            return false;
        }
        $st->bind_param('si', $json, $uid);
        $ok = $st->execute();
        $st->close();
        return $ok;
    }

    /** Horario de la fecha (YYYY-MM-DD): {abierto, inicio, fin}. Una fecha invalida devuelve el del lunes por defecto. */
    public static function delDia(array $horario, string $ymd): array {
        $ts = strtotime($ymd . ' 12:00:00');
        $n = $ts === false ? 1 : (int)date('N', $ts); // 1 = lunes ... 7 = domingo
        $dia = self::DIAS[$n - 1];
        return $horario[$dia] ?? self::porDefecto()[$dia];
    }
}
