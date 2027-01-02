<?php
// Evolución médica diaria del paciente hospitalizado (NTS 139-MINSA/2018, 3.6): como mínimo una vez al día, con fecha y hora,
// apreciación subjetiva y objetiva, verificación del tratamiento y la dieta, interpretación de exámenes, terapéutica y plan de trabajo,
// y firma con colegiatura del médico. Las indicaciones médicas del día (dieta, cuidados de enfermería, medicamentos con dosis,
// frecuencia y vía) las ve enfermería como "indicaciones vigentes". Nada se borra: se anula con motivo.

final class HospitalizacionEvoluciones {
    public static function asegurarEsquema(\mysqli $conn): bool {
        return (bool)@$conn->query("CREATE TABLE IF NOT EXISTS hospitalizacion_evoluciones (
            id INT NOT NULL AUTO_INCREMENT,
            hospitalizacion_id INT NOT NULL,
            registrado_en DATETIME NOT NULL,
            creado_en DATETIME NOT NULL,
            medico_id INT NULL,
            autor_nombre VARCHAR(120) NULL,
            autor_colegiatura VARCHAR(40) NULL,
            autor_especialidad VARCHAR(80) NULL,
            subjetivo TEXT NOT NULL,
            objetivo TEXT NOT NULL,
            verificacion TEXT NOT NULL,
            examenes TEXT NULL,
            plan TEXT NOT NULL,
            indicaciones TEXT NULL,
            anulado TINYINT(1) NOT NULL DEFAULT 0,
            anulado_motivo VARCHAR(160) NULL,
            PRIMARY KEY (id),
            KEY idx_hosp_evo (hospitalizacion_id, registrado_en)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    private const REQUERIDOS = ['subjetivo' => 'la apreciación subjetiva', 'objetivo' => 'la apreciación objetiva', 'verificacion' => 'la verificación del tratamiento y la dieta', 'plan' => 'la terapéutica y el plan de trabajo'];
    private const OPCIONALES = ['examenes', 'indicaciones'];

    /** Valida y normaliza. Lanza InvalidArgumentException con un mensaje legible. @return array<string,string> */
    public static function validar(array $d): array {
        $r = [];
        foreach (self::REQUERIDOS as $campo => $nombre) {
            $t = trim((string)($d[$campo] ?? ''));
            if ($t === '') { throw new InvalidArgumentException("Falta $nombre"); }
            if (mb_strlen($t) > 4000) { throw new InvalidArgumentException("El texto de $nombre es demasiado largo (máximo 4000 caracteres)"); }
            $r[$campo] = $t;
        }
        foreach (self::OPCIONALES as $campo) {
            $t = trim((string)($d[$campo] ?? ''));
            if (mb_strlen($t) > 4000) { throw new InvalidArgumentException("El texto de $campo es demasiado largo (máximo 4000 caracteres)"); }
            $r[$campo] = $t === '' ? '' : $t;
        }
        return $r;
    }

    public static function registrar(\mysqli $conn, int $hospId, array $datos, array $actor, ?string $cuando = null): int {
        $v = self::validar($datos);
        $h = $conn->query("SELECT estado FROM hospitalizaciones WHERE id = $hospId")->fetch_assoc();
        if (!$h || !in_array($h['estado'], ['ingresado', 'alta_medica'], true)) {
            throw new InvalidArgumentException('La hospitalización no existe o no está en curso');
        }
        $ahora = time();
        $ts = $ahora;
        if ($cuando !== null && trim($cuando) !== '') {
            $ts = strtotime($cuando);
            if ($ts === false || $ts > $ahora + 60 || $ts < $ahora - 3 * 86400) {
                throw new InvalidArgumentException('La fecha y hora de la evolución no son válidas (no puede ser futura ni de hace más de 3 días)');
            }
        }
        $reg = date('Y-m-d H:i:s', $ts);
        $cre = date('Y-m-d H:i:s', $ahora);
        $medico = ($actor['rol'] ?? '') === 'medico' ? (int)($actor['id'] ?? 0) : null;
        $nombre = mb_substr((string)($actor['nombre'] ?? ''), 0, 120);
        $cole = mb_substr((string)($actor['colegiatura'] ?? ''), 0, 40);
        $esp = mb_substr((string)($actor['especialidad'] ?? ''), 0, 80);
        $ex = $v['examenes'] === '' ? null : $v['examenes'];
        $ind = $v['indicaciones'] === '' ? null : $v['indicaciones'];
        $st = $conn->prepare('INSERT INTO hospitalizacion_evoluciones (hospitalizacion_id, registrado_en, creado_en, medico_id, autor_nombre, autor_colegiatura, autor_especialidad, subjetivo, objetivo, verificacion, examenes, plan, indicaciones) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $st->bind_param('ississsssssss', $hospId, $reg, $cre, $medico, $nombre, $cole, $esp, $v['subjetivo'], $v['objetivo'], $v['verificacion'], $ex, $v['plan'], $ind);
        $st->execute();
        return (int)$conn->insert_id;
    }

    public static function anular(\mysqli $conn, int $id, string $motivo): void {
        $motivo = trim($motivo);
        if ($motivo === '' || mb_strlen($motivo) > 160) { throw new InvalidArgumentException('Indique el motivo de la anulación (máximo 160 caracteres)'); }
        $st = $conn->prepare('UPDATE hospitalizacion_evoluciones SET anulado = 1, anulado_motivo = ? WHERE id = ? AND anulado = 0');
        $st->bind_param('si', $motivo, $id);
        $st->execute();
        if ($st->affected_rows < 1) { throw new InvalidArgumentException('La evolución no existe o ya está anulada'); }
    }

    /** Evoluciones (la más reciente primero) y si hoy ya hay una vigente. */
    public static function lista(\mysqli $conn, int $hospId, int $limite = 60): array {
        $limite = max(1, min(200, $limite));
        $res = $conn->query("SELECT * FROM hospitalizacion_evoluciones WHERE hospitalizacion_id = $hospId ORDER BY registrado_en DESC, id DESC LIMIT $limite");
        $l = [];
        $hoy = date('Y-m-d');
        $hayHoy = false;
        while ($e = $res->fetch_assoc()) {
            $e['anulado'] = (int)$e['anulado'] === 1;
            $e['tardia'] = strtotime((string)$e['creado_en']) - strtotime((string)$e['registrado_en']) > 600;
            if (!$e['anulado'] && substr((string)$e['registrado_en'], 0, 10) === $hoy) { $hayHoy = true; }
            $l[] = $e;
        }
        return ['evoluciones' => $l, 'hay_evolucion_hoy' => $hayHoy];
    }

    /** Última indicación médica vigente (de la evolución no anulada más reciente que la trae). */
    public static function indicacionesVigentes(\mysqli $conn, int $hospId): ?array {
        $r = $conn->query("SELECT indicaciones, registrado_en, autor_nombre FROM hospitalizacion_evoluciones WHERE hospitalizacion_id = $hospId AND anulado = 0 AND indicaciones IS NOT NULL AND indicaciones <> '' ORDER BY registrado_en DESC, id DESC LIMIT 1")->fetch_assoc();
        return $r ? ['texto' => $r['indicaciones'], 'desde' => $r['registrado_en'], 'autor' => (string)$r['autor_nombre']] : null;
    }

    /** Hospitalizados en curso de un médico (o de todos) con lo que necesita su panel: cama, días, si falta la evolución de hoy y el último control. */
    public static function misHospitalizados(\mysqli $conn, ?int $medicoId): array {
        $hoy = date('Y-m-d');
        $where = $medicoId !== null && $medicoId > 0 ? 'AND h.medico_id = ' . (int)$medicoId : '';
        $res = $conn->query("SELECT h.id, h.paciente_id, h.medico_id, h.estado, h.diagnostico, h.motivo, h.ingreso_en, h.frecuencia_controles_h, h.dieta_indicada, c.codigo AS cama,
                    p.nombre, p.apellido, p.dni,
                    (SELECT COUNT(*) FROM hospitalizacion_evoluciones e WHERE e.hospitalizacion_id = h.id AND e.anulado = 0 AND DATE(e.registrado_en) = '$hoy') AS evo_hoy,
                    (SELECT MAX(x.registrado_en) FROM hospitalizacion_controles x WHERE x.hospitalizacion_id = h.id AND x.anulado = 0) AS ult_control
                FROM hospitalizaciones h JOIN hospitalizacion_camas c ON c.id = h.cama_id JOIN pacientes p ON p.id = h.paciente_id
                WHERE h.estado IN ('ingresado','alta_medica') $where ORDER BY c.codigo");
        $l = [];
        while ($r = $res->fetch_assoc()) {
            $l[] = [
                'id' => (int)$r['id'], 'paciente_id' => (int)$r['paciente_id'], 'paciente' => trim($r['nombre'] . ' ' . $r['apellido']), 'dni' => (string)$r['dni'],
                'estado' => $r['estado'], 'cama' => $r['cama'], 'diagnostico' => (string)$r['diagnostico'], 'motivo' => (string)$r['motivo'],
                'ingreso_en' => $r['ingreso_en'], 'dias' => Hospitalizacion::diasEstancia((string)$r['ingreso_en']),
                'sin_evolucion_hoy' => (int)$r['evo_hoy'] === 0, 'dieta' => (string)$r['dieta_indicada'],
                'control' => HospitalizacionControles::estadoProximo($r['ult_control'] ?: $r['ingreso_en'], (int)$r['frecuencia_controles_h'] ?: 6) + ['ultimo' => $r['ult_control']],
            ];
        }
        return $l;
    }
}
