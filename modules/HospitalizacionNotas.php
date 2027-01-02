<?php
// Notas de enfermería del paciente hospitalizado (NTS 139-MINSA/2018, 5.2.2 punto 2): nota de ingreso (fecha, hora, forma de ingreso y condición:
// funciones vitales y biológicas, estado general) y notas de evolución (signos y síntomas significativos, tratamiento aplicado), con nombre y colegiatura.
// Nada se borra: se anula con motivo. Se guarda la hora real de digitación y si el registro fue tardío.

final class HospitalizacionNotas {
    public const TIPOS = ['ingreso' => 'Nota de ingreso', 'evolucion' => 'Evolución de enfermería'];

    public static function asegurarEsquema(\mysqli $conn): bool {
        return (bool)@$conn->query("CREATE TABLE IF NOT EXISTS hospitalizacion_notas_enfermeria (
            id INT NOT NULL AUTO_INCREMENT,
            hospitalizacion_id INT NOT NULL,
            tipo VARCHAR(12) NOT NULL DEFAULT 'evolucion',
            registrado_en DATETIME NOT NULL,
            creado_en DATETIME NOT NULL,
            tardia TINYINT(1) NOT NULL DEFAULT 0,
            forma_ingreso VARCHAR(40) NULL,
            texto TEXT NOT NULL,
            autor_nombre VARCHAR(120) NULL,
            autor_rol VARCHAR(20) NULL,
            autor_colegiatura VARCHAR(40) NULL,
            anulado TINYINT(1) NOT NULL DEFAULT 0,
            anulado_motivo VARCHAR(160) NULL,
            PRIMARY KEY (id),
            KEY idx_hosp_nota (hospitalizacion_id, registrado_en)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public static function registrar(\mysqli $conn, int $hospId, string $tipo, string $texto, string $formaIngreso, array $actor, ?string $cuando = null): int {
        $tipo = strtolower(trim($tipo));
        if (!isset(self::TIPOS[$tipo])) { throw new InvalidArgumentException('El tipo de nota debe ser ingreso o evolución'); }
        $texto = trim($texto);
        if ($texto === '') { throw new InvalidArgumentException('Escriba la nota'); }
        if (mb_strlen($texto) > 4000) { throw new InvalidArgumentException('La nota excede 4000 caracteres'); }
        $forma = trim($formaIngreso);
        if ($tipo === 'ingreso' && $forma === '') { throw new InvalidArgumentException('Indique la forma en que el paciente ingresa (caminando, silla de ruedas, camilla…)'); }
        if (mb_strlen($forma) > 40) { throw new InvalidArgumentException('La forma de ingreso excede 40 caracteres'); }
        $h = $conn->query("SELECT estado FROM hospitalizaciones WHERE id = $hospId")->fetch_assoc();
        if (!$h || !in_array($h['estado'], ['ingresado', 'alta_medica'], true)) { throw new InvalidArgumentException('La hospitalización no existe o no está en curso'); }
        $ahora = time();
        $ts = $ahora;
        if ($cuando !== null && trim($cuando) !== '') {
            $ts = strtotime($cuando);
            if ($ts === false || $ts > $ahora + 60 || $ts < $ahora - 3 * 86400) { throw new InvalidArgumentException('La fecha y hora de la nota no son válidas (no puede ser futura ni de hace más de 3 días)'); }
        }
        $reg = date('Y-m-d H:i:s', $ts);
        $cre = date('Y-m-d H:i:s', $ahora);
        $tardia = $ts < $ahora - 600 ? 1 : 0;
        $f = $forma === '' ? null : $forma;
        $nom = mb_substr((string)($actor['nombre'] ?? ''), 0, 120);
        $rol = mb_substr((string)($actor['rol'] ?? ''), 0, 20);
        $cole = mb_substr((string)($actor['colegiatura'] ?? ''), 0, 40);
        $st = $conn->prepare('INSERT INTO hospitalizacion_notas_enfermeria (hospitalizacion_id, tipo, registrado_en, creado_en, tardia, forma_ingreso, texto, autor_nombre, autor_rol, autor_colegiatura) VALUES (?,?,?,?,?,?,?,?,?,?)');
        $st->bind_param('isssisssss', $hospId, $tipo, $reg, $cre, $tardia, $f, $texto, $nom, $rol, $cole);
        $st->execute();
        return (int)$conn->insert_id;
    }

    public static function anular(\mysqli $conn, int $id, string $motivo): void {
        $motivo = trim($motivo);
        if ($motivo === '' || mb_strlen($motivo) > 160) { throw new InvalidArgumentException('Indique el motivo de la anulación (máximo 160 caracteres)'); }
        $st = $conn->prepare('UPDATE hospitalizacion_notas_enfermeria SET anulado = 1, anulado_motivo = ? WHERE id = ? AND anulado = 0');
        $st->bind_param('si', $motivo, $id);
        $st->execute();
        if ($st->affected_rows < 1) { throw new InvalidArgumentException('La nota no existe o ya está anulada'); }
    }

    public static function lista(\mysqli $conn, int $hospId, int $limite = 80): array {
        $limite = max(1, min(200, $limite));
        $res = $conn->query("SELECT * FROM hospitalizacion_notas_enfermeria WHERE hospitalizacion_id = $hospId ORDER BY registrado_en DESC, id DESC LIMIT $limite");
        $l = [];
        $hayIngreso = false;
        while ($n = $res->fetch_assoc()) {
            $n['anulado'] = (int)$n['anulado'] === 1;
            $n['tardia'] = (int)$n['tardia'] === 1;
            if ($n['tipo'] === 'ingreso' && !$n['anulado']) { $hayIngreso = true; }
            $l[] = $n;
        }
        return ['notas' => $l, 'hay_nota_ingreso' => $hayIngreso];
    }
}
