<?php
// Egreso del paciente hospitalizado y sus documentos (NTS 139-MINSA/2018: egreso por alta, retiro voluntario, fallecimiento, traslado o fuga;
// epicrisis a cargo del médico tratante; informe de alta obligatorio y gratuito; hoja de retiro voluntario).
// La epicrisis no se sobrescribe: cada cambio crea una versión nueva y la anterior queda guardada.

final class HospitalizacionEgreso {
    public const TIPOS = ['alta', 'traslado', 'retiro_voluntario', 'fallecimiento', 'fuga'];
    public const TIPOS_MEDICO = ['alta', 'traslado', 'retiro_voluntario', 'fallecimiento'];
    public const ETIQUETA_TIPO = ['alta' => 'Alta', 'traslado' => 'Traslado a otra IPRESS', 'retiro_voluntario' => 'Retiro voluntario', 'fallecimiento' => 'Fallecimiento', 'fuga' => 'Fuga'];

    public static function asegurarEsquema(\mysqli $conn): bool {
        $ok = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS hospitalizacion_epicrisis (
            id INT NOT NULL AUTO_INCREMENT,
            hospitalizacion_id INT NOT NULL,
            version INT NOT NULL DEFAULT 1,
            vigente TINYINT(1) NOT NULL DEFAULT 1,
            creado_en DATETIME NOT NULL,
            autor_nombre VARCHAR(120) NULL,
            autor_colegiatura VARCHAR(40) NULL,
            autor_especialidad VARCHAR(80) NULL,
            dx_principal_codigo VARCHAR(12) NULL,
            dx_principal_nombre VARCHAR(255) NOT NULL,
            dx_principal_tipo VARCHAR(12) NOT NULL DEFAULT 'definitivo',
            dx_secundarios TEXT NULL,
            resumen TEXT NOT NULL,
            procedimientos TEXT NULL,
            complicaciones TEXT NULL,
            condicion_egreso VARCHAR(80) NOT NULL,
            pronostico VARCHAR(200) NULL,
            recomendaciones TEXT NULL,
            causa_muerte VARCHAR(255) NULL,
            necropsia TINYINT NULL,
            PRIMARY KEY (id),
            KEY idx_hosp_epi (hospitalizacion_id, vigente)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        try {
            foreach (['tipo_egreso' => "VARCHAR(20) NOT NULL DEFAULT 'alta'", 'condicion_egreso' => 'VARCHAR(80) NULL', 'destino_traslado' => 'VARCHAR(160) NULL'] as $col => $def) {
                $r = $conn->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hospitalizaciones' AND COLUMN_NAME = '$col'");
                if ($r && $r->num_rows === 0) { $conn->query("ALTER TABLE hospitalizaciones ADD COLUMN $col $def"); }
            }
        } catch (\Throwable $e) {
            error_log('HospitalizacionEgreso::asegurarEsquema ' . $e->getMessage());
            return false;
        }
        return $ok;
    }

    /** Valida y normaliza los datos de la epicrisis. Lanza InvalidArgumentException con un mensaje legible. @return array<string,mixed> */
    public static function validarEpicrisis(array $d): array {
        $t = static function ($v, int $max, string $nombre, bool $req) {
            $v = trim((string)($v ?? ''));
            if ($req && $v === '') { throw new InvalidArgumentException("Falta $nombre"); }
            if (mb_strlen($v) > $max) { throw new InvalidArgumentException("$nombre excede $max caracteres"); }
            return $v;
        };
        $tipo = strtolower(trim((string)($d['dx_principal_tipo'] ?? 'definitivo')));
        if (!in_array($tipo, ['presuntivo', 'definitivo', 'repetitivo'], true)) {
            throw new InvalidArgumentException('El tipo de diagnóstico debe ser presuntivo, definitivo o repetitivo');
        }
        $cod = strtoupper($t($d['dx_principal_codigo'] ?? '', 12, 'El código CIE-10', false));
        if ($cod !== '' && !preg_match('/^[A-Z]\d{2}(\.\d{1,2})?[A-Z0-9]?$/', $cod)) {
            throw new InvalidArgumentException('El código CIE-10 no tiene el formato esperado (ej. K35.8)');
        }
        $sec = [];
        foreach ((array)($d['dx_secundarios'] ?? []) as $x) {
            if (!is_array($x)) { continue; }
            $n = trim((string)($x['nombre'] ?? ''));
            if ($n === '') { continue; }
            $sec[] = ['codigo' => strtoupper(mb_substr(trim((string)($x['codigo'] ?? '')), 0, 12)), 'nombre' => mb_substr($n, 0, 255), 'tipo' => in_array(($x['tipo'] ?? ''), ['presuntivo', 'definitivo', 'repetitivo'], true) ? $x['tipo'] : 'definitivo'];
            if (count($sec) >= 10) { break; }
        }
        $necro = $d['necropsia'] ?? null;
        return [
            'dx_principal_codigo' => $cod,
            'dx_principal_nombre' => $t($d['dx_principal_nombre'] ?? '', 255, 'El diagnóstico principal', true),
            'dx_principal_tipo' => $tipo,
            'dx_secundarios' => $sec,
            'resumen' => $t($d['resumen'] ?? '', 6000, 'El resumen de la enfermedad, examen, exámenes auxiliares, evolución y tratamiento', true),
            'procedimientos' => $t($d['procedimientos'] ?? '', 3000, 'Los procedimientos', false),
            'complicaciones' => $t($d['complicaciones'] ?? '', 3000, 'Las complicaciones', false),
            'condicion_egreso' => $t($d['condicion_egreso'] ?? '', 80, 'La condición de egreso', true),
            'pronostico' => $t($d['pronostico'] ?? '', 200, 'El pronóstico', false),
            'recomendaciones' => $t($d['recomendaciones'] ?? '', 3000, 'Las recomendaciones', false),
            'causa_muerte' => $t($d['causa_muerte'] ?? '', 255, 'La causa de muerte', false),
            'necropsia' => $necro === null || $necro === '' ? null : (!empty($necro) ? 1 : 0),
        ];
    }

    public static function guardarEpicrisis(\mysqli $conn, int $hospId, array $datos, array $actor): int {
        $v = self::validarEpicrisis($datos);
        $h = $conn->query("SELECT estado FROM hospitalizaciones WHERE id = $hospId")->fetch_assoc();
        if (!$h || !in_array($h['estado'], ['alta_medica', 'alta'], true)) {
            throw new InvalidArgumentException('La epicrisis se elabora al egreso: indique primero el alta médica');
        }
        $conn->begin_transaction();
        try {
            $ver = (int)$conn->query("SELECT COALESCE(MAX(version), 0) n FROM hospitalizacion_epicrisis WHERE hospitalizacion_id = $hospId FOR UPDATE")->fetch_assoc()['n'] + 1;
            $conn->query("UPDATE hospitalizacion_epicrisis SET vigente = 0 WHERE hospitalizacion_id = $hospId");
            $ahora = date('Y-m-d H:i:s');
            $nombre = mb_substr((string)($actor['nombre'] ?? ''), 0, 120);
            $cole = mb_substr((string)($actor['colegiatura'] ?? ''), 0, 40);
            $esp = mb_substr((string)($actor['especialidad'] ?? ''), 0, 80);
            $sec = json_encode($v['dx_secundarios'], JSON_UNESCAPED_UNICODE);
            $nec = $v['necropsia'];
            $st = $conn->prepare('INSERT INTO hospitalizacion_epicrisis (hospitalizacion_id, version, vigente, creado_en, autor_nombre, autor_colegiatura, autor_especialidad, dx_principal_codigo, dx_principal_nombre, dx_principal_tipo, dx_secundarios, resumen, procedimientos, complicaciones, condicion_egreso, pronostico, recomendaciones, causa_muerte, necropsia) VALUES (?,?,1,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $st->bind_param('iisssssssssssssssi', $hospId, $ver, $ahora, $nombre, $cole, $esp, $v['dx_principal_codigo'], $v['dx_principal_nombre'], $v['dx_principal_tipo'], $sec, $v['resumen'], $v['procedimientos'], $v['complicaciones'], $v['condicion_egreso'], $v['pronostico'], $v['recomendaciones'], $v['causa_muerte'], $nec);
            $st->execute();
            $id = (int)$conn->insert_id;
            $conn->commit();
            return $id;
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }

    public static function epicrisisVigente(\mysqli $conn, int $hospId): ?array {
        $r = $conn->query("SELECT * FROM hospitalizacion_epicrisis WHERE hospitalizacion_id = $hospId AND vigente = 1 ORDER BY version DESC LIMIT 1")->fetch_assoc();
        if (!$r) { return null; }
        $r['dx_secundarios'] = json_decode((string)($r['dx_secundarios'] ?? '[]'), true) ?: [];
        return $r;
    }

    /** Fuga: no hay orden médica; la registra enfermería o administración con una observación obligatoria. Libera la cama y cierra la cuenta de días. */
    public static function registrarFuga(\mysqli $conn, int $hospId, string $observacion, int $usuarioId): void {
        $observacion = trim($observacion);
        if ($observacion === '') { throw new InvalidArgumentException('Describa las circunstancias de la fuga'); }
        Hospitalizacion::sincronizarCamas($conn, $hospId, date('Y-m-d H:i:s'));
        $ahora = date('Y-m-d H:i:s');
        $obs = mb_substr($observacion, 0, 255);
        $st = $conn->prepare("UPDATE hospitalizaciones SET estado='alta', tipo_egreso='fuga', alta_en=?, alta_por=?, observacion_alta=? WHERE id=? AND estado IN ('ingresado','alta_medica')");
        $st->bind_param('sisi', $ahora, $usuarioId, $obs, $hospId);
        $st->execute();
        if ($st->affected_rows < 1) { throw new InvalidArgumentException('La hospitalización no existe o ya tiene el egreso'); }
    }

    /** Egresos de los últimos `$dias` días (de un médico o de todos) con lo que se necesita para los documentos. */
    public static function egresosRecientes(\mysqli $conn, ?int $medicoId, int $dias = 60): array {
        $desde = date('Y-m-d', strtotime("-$dias days"));
        $where = $medicoId !== null && $medicoId > 0 ? 'AND h.medico_id = ' . (int)$medicoId : '';
        $res = $conn->query("SELECT h.id, h.estado, h.tipo_egreso, h.alta_en, h.ingreso_en, c.codigo AS cama, p.nombre, p.apellido, p.dni,
                    (SELECT COUNT(*) FROM hospitalizacion_epicrisis e WHERE e.hospitalizacion_id = h.id AND e.vigente = 1) AS tiene_epi
                FROM hospitalizaciones h JOIN hospitalizacion_camas c ON c.id = h.cama_id JOIN pacientes p ON p.id = h.paciente_id
                WHERE h.estado = 'alta' AND DATE(h.alta_en) >= '$desde' $where ORDER BY h.alta_en DESC LIMIT 60");
        $l = [];
        while ($r = $res->fetch_assoc()) {
            $l[] = ['id' => (int)$r['id'], 'paciente' => trim($r['nombre'] . ' ' . $r['apellido']), 'dni' => (string)$r['dni'], 'cama' => $r['cama'],
                'tipo_egreso' => $r['tipo_egreso'], 'tipo_etiqueta' => self::ETIQUETA_TIPO[$r['tipo_egreso']] ?? $r['tipo_egreso'], 'alta_en' => $r['alta_en'], 'tiene_epicrisis' => (int)$r['tiene_epi'] > 0];
        }
        return $l;
    }

    /** Datos para los documentos del egreso, leídos de la BD. */
    public static function datosDocumento(\mysqli $conn, int $hospId): array {
        $st = $conn->prepare("SELECT h.*, c.codigo AS cama_codigo, p.nombre, p.apellido, p.dni, p.historia_clinica, p.fecha_nacimiento, p.edad, p.edad_unidad, p.sexo, p.direccion,
                                     m.nombre AS med_nombre, m.apellido AS med_apellido, m.especialidad AS med_esp, m.cmp AS med_cmp
                              FROM hospitalizaciones h JOIN hospitalizacion_camas c ON c.id = h.cama_id JOIN pacientes p ON p.id = h.paciente_id LEFT JOIN medicos m ON m.id = h.medico_id
                              WHERE h.id = ? LIMIT 1");
        $st->bind_param('i', $hospId);
        $st->execute();
        $h = $st->get_result()->fetch_assoc();
        if (!$h) { throw new InvalidArgumentException('La hospitalización no existe'); }
        $cfg = $conn->query('SELECT nombre_clinica, direccion, telefono, ruc FROM configuracion_clinica ORDER BY created_at DESC LIMIT 1');
        $cfg = $cfg ? ($cfg->fetch_assoc() ?: []) : [];
        $fin = $h['alta_en'] ?: date('Y-m-d H:i:s');
        return [
            'clinica' => $cfg + ['nombre_clinica' => 'Clínica'],
            'hospitalizacion' => $h,
            'dias' => Hospitalizacion::diasEstancia((string)$h['ingreso_en'], $h['alta_en'] ?: null),
            'epicrisis' => self::epicrisisVigente($conn, $hospId),
            'evoluciones' => [],
            'fin' => $fin,
        ];
    }
}
