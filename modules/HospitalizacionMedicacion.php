<?php
// Hoja de control de medicamentos del paciente hospitalizado (NTS 139-MINSA/2018, 5.2.2 punto 3): nombre (denominación común internacional),
// horario de administración, fecha de inicio y de suspensión, y firma de la enfermera (nombre y colegiatura) en cada dosis.
// El médico indica el medicamento (dosis, vía, frecuencia); los horarios se calculan a partir del inicio y la frecuencia;
// enfermería registra cada dosis como administrada u omitida. Nada se borra: un medicamento se suspende con motivo.

final class HospitalizacionMedicacion {
    public const FRECUENCIAS_H = [0, 1, 2, 3, 4, 6, 8, 12, 24]; // 0 = dosis única
    public const VIAS = ['oral', 'endovenosa', 'intramuscular', 'subcutánea', 'tópica', 'inhalatoria', 'sublingual', 'rectal', 'otra'];
    public const MARGEN_ATRASO_MIN = 30;

    public static function asegurarEsquema(\mysqli $conn): bool {
        $a = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS hospitalizacion_medicamentos (
            id INT NOT NULL AUTO_INCREMENT,
            hospitalizacion_id INT NOT NULL,
            medicamento VARCHAR(160) NOT NULL,
            presentacion VARCHAR(80) NULL,
            dosis VARCHAR(80) NOT NULL,
            via VARCHAR(20) NOT NULL,
            frecuencia_h SMALLINT NOT NULL DEFAULT 8,
            indicaciones VARCHAR(200) NULL,
            inicio_en DATETIME NOT NULL,
            fin_en DATETIME NULL,
            creado_en DATETIME NOT NULL,
            indicado_por_nombre VARCHAR(120) NULL,
            indicado_por_colegiatura VARCHAR(40) NULL,
            suspendido_en DATETIME NULL,
            suspendido_motivo VARCHAR(160) NULL,
            PRIMARY KEY (id),
            KEY idx_hosp_med (hospitalizacion_id, suspendido_en)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $b = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS hospitalizacion_administraciones (
            id INT NOT NULL AUTO_INCREMENT,
            medicamento_id INT NOT NULL,
            programada_en DATETIME NOT NULL,
            administrada_en DATETIME NOT NULL,
            estado VARCHAR(12) NOT NULL,
            observacion VARCHAR(200) NULL,
            registrado_por INT NULL,
            registrado_por_nombre VARCHAR(120) NULL,
            registrado_por_colegiatura VARCHAR(40) NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_hosp_admin_dosis (medicamento_id, programada_en)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        return $a && $b;
    }

    /** Valida y normaliza una indicación. Lanza InvalidArgumentException con un mensaje legible. @return array<string,mixed> */
    public static function validar(array $d, ?int $ahora = null): array {
        $ahora = $ahora ?? time();
        $t = static function ($v, int $max, string $nombre, bool $req) {
            $v = trim((string)($v ?? ''));
            if ($req && $v === '') { throw new InvalidArgumentException("Falta $nombre"); }
            if (mb_strlen($v) > $max) { throw new InvalidArgumentException("$nombre excede $max caracteres"); }
            return $v;
        };
        $via = mb_strtolower(trim((string)($d['via'] ?? '')));
        if (!in_array($via, self::VIAS, true)) { throw new InvalidArgumentException('La vía debe ser ' . implode(', ', self::VIAS)); }
        $frec = (int)($d['frecuencia_h'] ?? -1);
        if (!in_array($frec, self::FRECUENCIAS_H, true)) { throw new InvalidArgumentException('La frecuencia debe ser dosis única o cada ' . implode(', ', array_slice(self::FRECUENCIAS_H, 1)) . ' horas'); }
        $ini = trim((string)($d['inicio_en'] ?? '')) === '' ? $ahora : strtotime((string)$d['inicio_en']);
        if ($ini === false || $ini < $ahora - 86400 || $ini > $ahora + 7 * 86400) {
            throw new InvalidArgumentException('La fecha de inicio no es válida (desde hace 24 horas hasta 7 días adelante)');
        }
        $fin = trim((string)($d['fin_en'] ?? '')) === '' ? null : strtotime((string)$d['fin_en']);
        if ($fin === false || ($fin !== null && $fin <= $ini)) { throw new InvalidArgumentException('La fecha de fin debe ser posterior al inicio'); }
        return [
            'medicamento' => $t($d['medicamento'] ?? '', 160, 'El medicamento (denominación común)', true),
            'presentacion' => $t($d['presentacion'] ?? '', 80, 'La presentación', false),
            'dosis' => $t($d['dosis'] ?? '', 80, 'La dosis', true),
            'via' => $via,
            'frecuencia_h' => $frec,
            'indicaciones' => $t($d['indicaciones'] ?? '', 200, 'Las indicaciones', false),
            'inicio_en' => date('Y-m-d H:i:s', $ini),
            'fin_en' => $fin === null ? null : date('Y-m-d H:i:s', $fin),
        ];
    }

    /**
     * Horarios de administración de un medicamento dentro de una ventana (timestamps). Dosis única: un solo horario.
     * Se respeta el fin programado y la suspensión (no hay horarios después). @return int[] timestamps
     */
    public static function horarios(string $inicio, int $frecH, ?string $fin, ?string $suspendido, int $desde, int $hasta): array {
        $ini = strtotime($inicio);
        if ($ini === false) { return []; }
        $tope = $hasta;
        foreach ([$fin, $suspendido] as $lim) {
            $l = $lim ? strtotime($lim) : false;
            if ($l !== false && $l < $tope) { $tope = $l; }
        }
        $r = [];
        if ($frecH <= 0) { return $ini >= $desde && $ini <= $tope ? [$ini] : []; }
        $paso = $frecH * 3600;
        $k = $ini >= $desde ? 0 : (int)ceil(($desde - $ini) / $paso);
        for ($t = $ini + $k * $paso; $t <= $tope && count($r) < 200; $t += $paso) { $r[] = $t; }
        return $r;
    }

    public static function indicar(\mysqli $conn, int $hospId, array $datos, array $actor): int {
        $v = self::validar($datos);
        $h = $conn->query("SELECT estado FROM hospitalizaciones WHERE id = $hospId")->fetch_assoc();
        if (!$h || !in_array($h['estado'], ['ingresado', 'alta_medica'], true)) { throw new InvalidArgumentException('La hospitalización no existe o no está en curso'); }
        $ahora = date('Y-m-d H:i:s');
        $nom = mb_substr((string)($actor['nombre'] ?? ''), 0, 120);
        $cole = mb_substr((string)($actor['colegiatura'] ?? ''), 0, 40);
        $pres = $v['presentacion'] === '' ? null : $v['presentacion'];
        $ind = $v['indicaciones'] === '' ? null : $v['indicaciones'];
        $st = $conn->prepare('INSERT INTO hospitalizacion_medicamentos (hospitalizacion_id, medicamento, presentacion, dosis, via, frecuencia_h, indicaciones, inicio_en, fin_en, creado_en, indicado_por_nombre, indicado_por_colegiatura) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $st->bind_param('issssissssss', $hospId, $v['medicamento'], $pres, $v['dosis'], $v['via'], $v['frecuencia_h'], $ind, $v['inicio_en'], $v['fin_en'], $ahora, $nom, $cole);
        $st->execute();
        return (int)$conn->insert_id;
    }

    public static function suspender(\mysqli $conn, int $medId, string $motivo): void {
        $motivo = trim($motivo);
        if ($motivo === '' || mb_strlen($motivo) > 160) { throw new InvalidArgumentException('Indique el motivo de la suspensión (máximo 160 caracteres)'); }
        $ahora = date('Y-m-d H:i:s');
        $st = $conn->prepare('UPDATE hospitalizacion_medicamentos SET suspendido_en = ?, suspendido_motivo = ? WHERE id = ? AND suspendido_en IS NULL');
        $st->bind_param('ssi', $ahora, $motivo, $medId);
        $st->execute();
        if ($st->affected_rows < 1) { throw new InvalidArgumentException('El medicamento no existe o ya está suspendido'); }
    }

    /**
     * Registra una dosis como administrada u omitida (omitida exige la razón). El horario debe ser uno de los calculados para el medicamento.
     */
    public static function registrarAdministracion(\mysqli $conn, int $medId, string $programada, string $estado, string $observacion, array $actor, ?int $ahora = null): int {
        $ahora = $ahora ?? time();
        $estado = strtolower(trim($estado));
        if (!in_array($estado, ['administrada', 'omitida'], true)) { throw new InvalidArgumentException('El estado debe ser administrada u omitida'); }
        $observacion = trim($observacion);
        if ($estado === 'omitida' && $observacion === '') { throw new InvalidArgumentException('Indique por qué se omitió la dosis'); }
        if (mb_strlen($observacion) > 200) { throw new InvalidArgumentException('La observación excede 200 caracteres'); }
        $m = $conn->query("SELECT m.*, h.estado AS hosp_estado FROM hospitalizacion_medicamentos m JOIN hospitalizaciones h ON h.id = m.hospitalizacion_id WHERE m.id = $medId")->fetch_assoc();
        if (!$m || !in_array($m['hosp_estado'], ['ingresado', 'alta_medica'], true)) { throw new InvalidArgumentException('El medicamento no existe o el paciente ya no está hospitalizado'); }
        $p = strtotime($programada);
        if ($p === false || !in_array($p, self::horarios($m['inicio_en'], (int)$m['frecuencia_h'], $m['fin_en'], $m['suspendido_en'], $p, $p), true)) {
            throw new InvalidArgumentException('Ese horario no corresponde a este medicamento (o ya fue suspendido)');
        }
        if ($p > $ahora + 3600) { throw new InvalidArgumentException('No se puede registrar una dosis programada para más de 1 hora adelante'); }
        $prog = date('Y-m-d H:i:s', $p);
        $adm = date('Y-m-d H:i:s', $ahora);
        $obs = $observacion === '' ? null : $observacion;
        $uid = (int)($actor['id'] ?? 0) ?: null;
        $nom = mb_substr((string)($actor['nombre'] ?? ''), 0, 120);
        $cole = mb_substr((string)($actor['colegiatura'] ?? ''), 0, 40);
        try {
            $st = $conn->prepare('INSERT INTO hospitalizacion_administraciones (medicamento_id, programada_en, administrada_en, estado, observacion, registrado_por, registrado_por_nombre, registrado_por_colegiatura) VALUES (?,?,?,?,?,?,?,?)');
            $st->bind_param('issssiss', $medId, $prog, $adm, $estado, $obs, $uid, $nom, $cole);
            $st->execute();
        } catch (\mysqli_sql_exception $e) {
            if ((int)$e->getCode() === 1062) { throw new InvalidArgumentException('Esa dosis ya fue registrada'); }
            throw $e;
        }
        return (int)$conn->insert_id;
    }

    /**
     * Hoja: medicamentos con sus dosis de las últimas 24 h y las próximas 12 h, cada una pendiente, atrasada (más de 30 min sin registrar),
     * administrada u omitida; y el total de dosis atrasadas.
     */
    public static function hoja(\mysqli $conn, int $hospId, ?int $ahora = null): array {
        $ahora = $ahora ?? time();
        $res = $conn->query("SELECT * FROM hospitalizacion_medicamentos WHERE hospitalizacion_id = $hospId ORDER BY (suspendido_en IS NOT NULL), inicio_en DESC, id DESC");
        $meds = [];
        $atrasadas = 0;
        while ($m = $res->fetch_assoc()) {
            $id = (int)$m['id'];
            $reg = [];
            $rr = $conn->query("SELECT * FROM hospitalizacion_administraciones WHERE medicamento_id = $id AND programada_en >= '" . date('Y-m-d H:i:s', $ahora - 172800) . "' ORDER BY programada_en DESC");
            while ($a = $rr->fetch_assoc()) { $reg[strtotime($a['programada_en'])] = $a; }
            $dosis = [];
            foreach (self::horarios($m['inicio_en'], (int)$m['frecuencia_h'], $m['fin_en'], $m['suspendido_en'], $ahora - 86400, $ahora + 43200) as $t) {
                $a = $reg[$t] ?? null;
                $estado = $a ? $a['estado'] : ($t < $ahora - self::MARGEN_ATRASO_MIN * 60 ? 'atrasada' : 'pendiente');
                if ($estado === 'atrasada') { $atrasadas++; }
                $dosis[] = ['programada_en' => date('Y-m-d H:i:s', $t), 'estado' => $estado, 'administrada_en' => $a['administrada_en'] ?? null, 'observacion' => $a['observacion'] ?? null, 'por' => $a ? trim(($a['registrado_por_nombre'] ?? '') . (($a['registrado_por_colegiatura'] ?? '') !== '' ? ' · ' . $a['registrado_por_colegiatura'] : '')) : null];
            }
            $m['id'] = $id;
            $m['frecuencia_h'] = (int)$m['frecuencia_h'];
            $m['suspendido'] = $m['suspendido_en'] !== null;
            $m['dosis'] = array_reverse($dosis);
            $meds[] = $m;
        }
        return ['medicamentos' => $meds, 'atrasadas' => $atrasadas];
    }

    /** Solo el número de dosis atrasadas (para el tablero). */
    public static function contarAtrasadas(\mysqli $conn, int $hospId, ?int $ahora = null): int {
        return self::hoja($conn, $hospId, $ahora)['atrasadas'];
    }
}
