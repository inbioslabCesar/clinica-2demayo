<?php
// Consentimiento informado de intervenciones y procedimientos del paciente hospitalizado (NTS 139-MINSA/2018, formatos especiales 16).
// El sistema emite el documento para imprimir y FIRMAR A MANO: la norma no admite la firma electrónica simple del paciente para el
// consentimiento informado. Aquí solo se lleva el estado (emitido, firmado, negado, revocado, anulado) y quién lo registró.
// Nada se borra: un documento emitido por error se anula con motivo.

final class HospitalizacionConsentimientos {
    public const ESTADOS = ['emitido', 'firmado', 'negado', 'revocado', 'anulado'];
    public const FIRMAS = ['manuscrita' => 'Firma manuscrita', 'huella' => 'Huella digital', 'firma_digital' => 'Firma digital'];

    public static function asegurarEsquema(\mysqli $conn): bool {
        return (bool)@$conn->query("CREATE TABLE IF NOT EXISTS hospitalizacion_consentimientos (
            id INT NOT NULL AUTO_INCREMENT,
            hospitalizacion_id INT NOT NULL,
            procedimiento VARCHAR(200) NOT NULL,
            descripcion TEXT NOT NULL,
            riesgos TEXT NOT NULL,
            efectos_adversos TEXT NULL,
            pronostico TEXT NULL,
            recomendaciones TEXT NULL,
            representante_nombre VARCHAR(160) NULL,
            representante_dni VARCHAR(20) NULL,
            representante_parentesco VARCHAR(60) NULL,
            estado VARCHAR(10) NOT NULL DEFAULT 'emitido',
            emitido_en DATETIME NOT NULL,
            emitido_por_nombre VARCHAR(120) NULL,
            emitido_por_colegiatura VARCHAR(40) NULL,
            emitido_por_especialidad VARCHAR(80) NULL,
            firmado_en DATETIME NULL,
            firma_tipo VARCHAR(16) NULL,
            decision_registrada_por VARCHAR(160) NULL,
            decision_motivo VARCHAR(200) NULL,
            PRIMARY KEY (id),
            KEY idx_hosp_cons (hospitalizacion_id, estado)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** Valida y normaliza el contenido del consentimiento. Lanza InvalidArgumentException con un mensaje legible. @return array<string,string> */
    public static function validar(array $d): array {
        $t = static function ($v, int $max, string $nombre, bool $req) {
            $v = trim((string)($v ?? ''));
            if ($req && $v === '') { throw new InvalidArgumentException("Falta $nombre"); }
            if (mb_strlen($v) > $max) { throw new InvalidArgumentException("$nombre excede $max caracteres"); }
            return $v;
        };
        $dni = $t($d['representante_dni'] ?? '', 20, 'El DNI del representante', false);
        if ($dni !== '' && !preg_match('/^[A-Za-z0-9\-]{6,20}$/', $dni)) { throw new InvalidArgumentException('El documento del representante no es válido'); }
        $nom = $t($d['representante_nombre'] ?? '', 160, 'El nombre del representante', false);
        if ($dni !== '' && $nom === '') { throw new InvalidArgumentException('Indique el nombre del representante legal'); }
        return [
            'procedimiento' => $t($d['procedimiento'] ?? '', 200, 'El nombre de la intervención o procedimiento', true),
            'descripcion' => $t($d['descripcion'] ?? '', 4000, 'La descripción en términos sencillos', true),
            'riesgos' => $t($d['riesgos'] ?? '', 4000, 'Los riesgos reales y potenciales', true),
            'efectos_adversos' => $t($d['efectos_adversos'] ?? '', 4000, 'Los efectos adversos', false),
            'pronostico' => $t($d['pronostico'] ?? '', 2000, 'El pronóstico', false),
            'recomendaciones' => $t($d['recomendaciones'] ?? '', 2000, 'Las recomendaciones', false),
            'representante_nombre' => $nom,
            'representante_dni' => $dni,
            'representante_parentesco' => $t($d['representante_parentesco'] ?? '', 60, 'El parentesco', false),
        ];
    }

    public static function emitir(\mysqli $conn, int $hospId, array $datos, array $actor): int {
        $v = self::validar($datos);
        $h = $conn->query("SELECT estado FROM hospitalizaciones WHERE id = $hospId")->fetch_assoc();
        if (!$h || !in_array($h['estado'], ['ingresado', 'alta_medica'], true)) { throw new InvalidArgumentException('La hospitalización no existe o no está en curso'); }
        $ahora = date('Y-m-d H:i:s');
        $nom = mb_substr((string)($actor['nombre'] ?? ''), 0, 120);
        $cole = mb_substr((string)($actor['colegiatura'] ?? ''), 0, 40);
        $esp = mb_substr((string)($actor['especialidad'] ?? ''), 0, 80);
        $n = static fn ($s) => $s === '' ? null : $s;
        $st = $conn->prepare("INSERT INTO hospitalizacion_consentimientos (hospitalizacion_id, procedimiento, descripcion, riesgos, efectos_adversos, pronostico, recomendaciones, representante_nombre, representante_dni, representante_parentesco, estado, emitido_en, emitido_por_nombre, emitido_por_colegiatura, emitido_por_especialidad) VALUES (?,?,?,?,?,?,?,?,?,?, 'emitido', ?,?,?,?)");
        $ef = $n($v['efectos_adversos']); $pr = $n($v['pronostico']); $re = $n($v['recomendaciones']); $rn = $n($v['representante_nombre']); $rd = $n($v['representante_dni']); $rp = $n($v['representante_parentesco']);
        $st->bind_param('issssssssssss' . 's', $hospId, $v['procedimiento'], $v['descripcion'], $v['riesgos'], $ef, $pr, $re, $rn, $rd, $rp, $ahora, $nom, $cole, $esp);
        $st->execute();
        return (int)$conn->insert_id;
    }

    /**
     * Registra lo que pasó con el documento impreso: firmado (con el tipo de firma), negado por el paciente o revocado después.
     * Transiciones válidas: emitido → firmado | negado; firmado → revocado.
     */
    public static function registrarDecision(\mysqli $conn, int $id, string $decision, string $firmaTipo, string $motivo, string $registradoPor): void {
        $decision = strtolower(trim($decision));
        if (!in_array($decision, ['firmado', 'negado', 'revocado'], true)) { throw new InvalidArgumentException('La decisión debe ser firmado, negado o revocado'); }
        $motivo = trim($motivo);
        if (mb_strlen($motivo) > 200) { throw new InvalidArgumentException('El motivo excede 200 caracteres'); }
        if (in_array($decision, ['negado', 'revocado'], true) && $motivo === '') { throw new InvalidArgumentException('Indique el motivo (o la constancia) de la ' . ($decision === 'negado' ? 'negativa' : 'revocatoria')); }
        $firma = null;
        if ($decision === 'firmado') {
            if (!isset(self::FIRMAS[$firmaTipo])) { throw new InvalidArgumentException('Indique cómo se firmó: firma manuscrita, huella digital o firma digital'); }
            $firma = $firmaTipo;
        }
        $previo = $decision === 'revocado' ? 'firmado' : 'emitido';
        $ahora = date('Y-m-d H:i:s');
        $m = $motivo === '' ? null : $motivo;
        $reg = mb_substr($registradoPor, 0, 160);
        $st = $conn->prepare('UPDATE hospitalizacion_consentimientos SET estado = ?, firmado_en = ?, firma_tipo = COALESCE(?, firma_tipo), decision_registrada_por = ?, decision_motivo = ? WHERE id = ? AND estado = ?');
        $st->bind_param('sssssis', $decision, $ahora, $firma, $reg, $m, $id, $previo);
        $st->execute();
        if ($st->affected_rows < 1) { throw new InvalidArgumentException($decision === 'revocado' ? 'Solo se revoca un consentimiento firmado' : 'El documento no existe o ya tiene una decisión registrada'); }
    }

    public static function anular(\mysqli $conn, int $id, string $motivo, string $registradoPor): void {
        $motivo = trim($motivo);
        if ($motivo === '' || mb_strlen($motivo) > 200) { throw new InvalidArgumentException('Indique el motivo de la anulación (máximo 200 caracteres)'); }
        $reg = mb_substr($registradoPor, 0, 160);
        $st = $conn->prepare("UPDATE hospitalizacion_consentimientos SET estado = 'anulado', decision_registrada_por = ?, decision_motivo = ? WHERE id = ? AND estado = 'emitido'");
        $st->bind_param('ssi', $reg, $motivo, $id);
        $st->execute();
        if ($st->affected_rows < 1) { throw new InvalidArgumentException('Solo se anula un documento emitido que aún no tiene decisión'); }
    }

    public static function lista(\mysqli $conn, int $hospId): array {
        $res = $conn->query("SELECT * FROM hospitalizacion_consentimientos WHERE hospitalizacion_id = $hospId ORDER BY emitido_en DESC, id DESC");
        $l = [];
        $pendientes = 0;
        while ($c = $res->fetch_assoc()) {
            $c['id'] = (int)$c['id'];
            if ($c['estado'] === 'emitido') { $pendientes++; }
            $l[] = $c;
        }
        return ['consentimientos' => $l, 'pendientes' => $pendientes];
    }

    public static function obtener(\mysqli $conn, int $id): ?array {
        $c = $conn->query("SELECT * FROM hospitalizacion_consentimientos WHERE id = $id")->fetch_assoc();
        return $c ?: null;
    }

    public static function contarPendientes(\mysqli $conn, int $hospId): int {
        return (int)$conn->query("SELECT COUNT(*) n FROM hospitalizacion_consentimientos WHERE hospitalizacion_id = $hospId AND estado = 'emitido'")->fetch_assoc()['n'];
    }
}
