<?php
/**
 * Plantillas de mensajes de WhatsApp de Recordatorios, por tipo de servicio. Editables por el administrador; si no hay una
 * guardada se usa la de fabrica. Marcadores: {clinica} {paciente} {servicio} {cuando} {hora} {medico} {saldo} {promesa} {indicaciones}.
 * Una linea cuyo marcador queda vacio se omite al armar el mensaje (ej. sin medico, sin hora).
 */
final class PlantillasWhatsApp {
    public const CLAVES = ['consulta', 'laboratorio', 'imagen', 'procedimiento', 'otro', 'cobro_saldo'];

    public static function etiquetas(): array {
        return [
            'consulta' => 'Consulta médica',
            'laboratorio' => 'Laboratorio',
            'imagen' => 'Imagenología (ecografía, rayos X, tomografía)',
            'procedimiento' => 'Procedimiento',
            'otro' => 'Otros servicios',
            'cobro_saldo' => 'Cobro de saldo pendiente',
        ];
    }

    public static function defaults(): array {
        $cierre = "Por favor, confirme su asistencia respondiendo a este mensaje.\nGracias.";
        return [
            'consulta' => "{clinica}\nHola {paciente},\nLe recordamos su cita {cuando}[ a las {hora}][ con {medico}].\n{indicaciones}\n" . $cierre,
            'laboratorio' => "{clinica}\nHola {paciente},\nLe recordamos su toma de muestra de {servicio} {cuando}[ a las {hora}].\n{indicaciones}\n" . $cierre,
            'imagen' => "{clinica}\nHola {paciente},\nLe recordamos su estudio de {servicio} {cuando}[ a las {hora}][ con {medico}].\n{indicaciones}\n" . $cierre,
            'procedimiento' => "{clinica}\nHola {paciente},\nLe recordamos su procedimiento de {servicio} {cuando}[ a las {hora}][ con {medico}].\n{indicaciones}\n" . $cierre,
            'otro' => "{clinica}\nHola {paciente},\nLe recordamos su cita de {servicio} {cuando}[ a las {hora}].\n{indicaciones}\n" . $cierre,
            'cobro_saldo' => "{clinica}\nHola {paciente},\nLe recordamos que tiene un saldo pendiente de S/ {saldo} por {servicio}.\n{promesa}\nPuede cancelarlo en recepción. Gracias.",
        ];
    }

    public static function asegurarEsquema(mysqli $conn): bool {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $ok = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS recordatorios_plantillas_wa (
            clave VARCHAR(30) NOT NULL PRIMARY KEY,
            texto TEXT NOT NULL,
            updated_by INT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        return $ok;
    }

    /** @return array<string,string> clave => texto vigente (guardado o de fabrica) */
    public static function todas(mysqli $conn): array {
        $plantillas = self::defaults();
        if (self::asegurarEsquema($conn)) {
            $r = $conn->query('SELECT clave, texto FROM recordatorios_plantillas_wa');
            while ($r && ($row = $r->fetch_assoc())) {
                if (isset($plantillas[$row['clave']]) && trim((string)$row['texto']) !== '') {
                    $plantillas[$row['clave']] = (string)$row['texto'];
                }
            }
        }
        return $plantillas;
    }

    public static function guardar(mysqli $conn, string $clave, string $texto, int $usuarioId): bool {
        $texto = trim($texto);
        if (!in_array($clave, self::CLAVES, true) || $texto === '' || mb_strlen($texto, 'UTF-8') > 1500 || !self::asegurarEsquema($conn)) {
            return false;
        }
        $uid = $usuarioId > 0 ? $usuarioId : null;
        $st = $conn->prepare('INSERT INTO recordatorios_plantillas_wa (clave, texto, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE texto = VALUES(texto), updated_by = VALUES(updated_by)');
        if (!$st) {
            return false;
        }
        $st->bind_param('ssi', $clave, $texto, $uid);
        $ok = $st->execute();
        $st->close();
        return $ok;
    }

    public static function restaurar(mysqli $conn, string $clave): bool {
        if (!in_array($clave, self::CLAVES, true) || !self::asegurarEsquema($conn)) {
            return false;
        }
        $st = $conn->prepare('DELETE FROM recordatorios_plantillas_wa WHERE clave = ?');
        $st->bind_param('s', $clave);
        $ok = $st->execute();
        $st->close();
        return $ok;
    }

    /** Reemplaza marcadores; los tramos [ opcionales {x}] y las lineas con marcador vacio se omiten si quedan sin contenido. */
    public static function renderizar(string $plantilla, array $vars): string {
        $valor = fn(string $n): string => trim((string)($vars[$n] ?? ''));
        $lineas = [];
        foreach (preg_split('/\r?\n/', $plantilla) as $linea) {
            $out = preg_replace_callback('/\[([^\[\]]*)\]/', function ($m) use ($valor) {
                preg_match_all('/\{([a-z_]+)\}/', $m[1], $nombres);
                foreach ($nombres[1] as $n) {
                    if ($valor($n) === '') {
                        return '';
                    }
                }
                return preg_replace_callback('/\{([a-z_]+)\}/', fn($mm) => $valor($mm[1]), $m[1]);
            }, $linea);
            $vacia = false;
            $out = preg_replace_callback('/\{([a-z_]+)\}/', function ($m) use ($valor, &$vacia) {
                $v = $valor($m[1]);
                if ($v === '') {
                    $vacia = true;
                }
                return $v;
            }, (string)$out);
            $out = trim(preg_replace('/\s+([.,;:])/u', '$1', preg_replace('/[ \t]{2,}/', ' ', (string)$out)));
            if ($vacia && (preg_replace('/[\s\.,;:\-]+/u', '', $out) === '' || mb_strlen($out, 'UTF-8') < 3)) {
                continue;
            }
            $lineas[] = $out;
        }
        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lineas)));
    }
}
