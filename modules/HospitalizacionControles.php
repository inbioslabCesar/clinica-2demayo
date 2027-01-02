<?php
// Hoja de control del paciente hospitalizado (módulo 'hospitalizacion'): signos vitales, oxigenación, balance de líquidos
// (diuresis y otros egresos), deposiciones, dieta y observaciones de enfermería. Cada control es un renglón con fecha y hora.
// Las alertas son solo avisos (nunca bloquean el registro).

final class HospitalizacionControles {
    public const FRECUENCIAS_H = [1, 2, 3, 4, 6, 8, 12, 24];

    public static function asegurarEsquema(\mysqli $conn): bool {
        return (bool)@$conn->query("CREATE TABLE IF NOT EXISTS hospitalizacion_controles (
            id INT NOT NULL AUTO_INCREMENT,
            hospitalizacion_id INT NOT NULL,
            registrado_en DATETIME NOT NULL,
            registrado_por INT NULL,
            pa_sistolica SMALLINT NULL,
            pa_diastolica SMALLINT NULL,
            fc SMALLINT NULL,
            fr SMALLINT NULL,
            temperatura DECIMAL(4,1) NULL,
            sato2 SMALLINT NULL,
            o2_litros DECIMAL(4,1) NULL,
            o2_dispositivo VARCHAR(30) NULL,
            dolor TINYINT NULL,
            glucemia SMALLINT NULL,
            ingreso_oral_ml INT NULL,
            ingreso_ev_ml INT NULL,
            diuresis_ml INT NULL,
            diuresis_obs VARCHAR(80) NULL,
            drenaje_ml INT NULL,
            vomito_ml INT NULL,
            deposiciones TINYINT NULL,
            deposiciones_obs VARCHAR(80) NULL,
            dieta VARCHAR(80) NULL,
            dieta_tolera TINYINT NULL,
            observaciones VARCHAR(500) NULL,
            anulado TINYINT(1) NOT NULL DEFAULT 0,
            anulado_motivo VARCHAR(160) NULL,
            PRIMARY KEY (id),
            KEY idx_hosp_ctrl (hospitalizacion_id, registrado_en)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** Campo => [mínimo, máximo, entero?]. Fuera de rango = casi seguro un error de digitación. */
    private const RANGOS = [
        'pa_sistolica' => [40, 300, true], 'pa_diastolica' => [20, 200, true], 'fc' => [20, 250, true], 'fr' => [4, 80, true],
        'temperatura' => [30, 45, false], 'sato2' => [30, 100, true], 'o2_litros' => [0, 60, false], 'dolor' => [0, 10, true],
        'glucemia' => [10, 900, true], 'ingreso_oral_ml' => [0, 10000, true], 'ingreso_ev_ml' => [0, 20000, true], 'diuresis_ml' => [0, 10000, true],
        'drenaje_ml' => [0, 10000, true], 'vomito_ml' => [0, 5000, true], 'deposiciones' => [0, 30, true],
    ];
    private const TEXTOS = ['o2_dispositivo' => 30, 'diuresis_obs' => 80, 'deposiciones_obs' => 80, 'dieta' => 80, 'observaciones' => 500];

    /**
     * Valida y normaliza un control. Lanza InvalidArgumentException con un mensaje legible.
     * Al menos un dato (medida, texto o dieta) es obligatorio; los campos vacíos quedan en null.
     * @return array<string,mixed>
     */
    public static function validar(array $d): array {
        $r = [];
        foreach (self::RANGOS as $campo => [$min, $max, $entero]) {
            $v = $d[$campo] ?? null;
            if ($v === null || $v === '') { $r[$campo] = null; continue; }
            if (!is_numeric($v)) { throw new InvalidArgumentException("El valor de $campo no es numérico"); }
            $v = $entero ? (int)round((float)$v) : round((float)$v, 1);
            if ($v < $min || $v > $max) { throw new InvalidArgumentException("El valor de $campo está fuera de rango ($min a $max)"); }
            $r[$campo] = $v;
        }
        foreach (self::TEXTOS as $campo => $max) {
            $t = trim((string)($d[$campo] ?? ''));
            if (mb_strlen($t) > $max) { throw new InvalidArgumentException("El texto de $campo excede $max caracteres"); }
            $r[$campo] = $t === '' ? null : $t;
        }
        $r['dieta_tolera'] = array_key_exists('dieta_tolera', $d) && $d['dieta_tolera'] !== null && $d['dieta_tolera'] !== '' ? (!empty($d['dieta_tolera']) ? 1 : 0) : null;
        if (($r['pa_sistolica'] === null) !== ($r['pa_diastolica'] === null)) {
            throw new InvalidArgumentException('La presión necesita sistólica y diastólica');
        }
        if ($r['pa_sistolica'] !== null && $r['pa_diastolica'] >= $r['pa_sistolica']) {
            throw new InvalidArgumentException('La diastólica debe ser menor que la sistólica');
        }
        $hayDato = false;
        foreach ($r as $v) { if ($v !== null) { $hayDato = true; break; } }
        if (!$hayDato) { throw new InvalidArgumentException('Registre al menos un dato del control'); }
        return $r;
    }

    /**
     * Avisos por valores fuera de lo esperado (valores por defecto para adultos; son orientativos).
     * @return array<int,array{nivel:string,texto:string}>
     */
    public static function alertas(array $c): array {
        $a = [];
        $add = static function (string $nivel, string $texto) use (&$a) { $a[] = ['nivel' => $nivel, 'texto' => $texto]; };
        $n = static fn ($k) => isset($c[$k]) && $c[$k] !== null && $c[$k] !== '' ? (float)$c[$k] : null;
        if (($s = $n('sato2')) !== null) {
            if ($s < 90) { $add('critico', "SatO₂ {$s}% (muy baja)"); } elseif ($s < 92) { $add('alerta', "SatO₂ {$s}% (baja)"); }
        }
        $ps = $n('pa_sistolica'); $pd = $n('pa_diastolica');
        if ($ps !== null) {
            if ($ps < 80) { $add('critico', "Presión {$ps}/{$pd} (hipotensión)"); }
            elseif ($ps < 90) { $add('alerta', "Presión {$ps}/{$pd} (baja)"); }
            elseif ($ps >= 180 || $pd >= 110) { $add('critico', "Presión {$ps}/{$pd} (muy alta)"); }
            elseif ($ps >= 160 || $pd >= 100) { $add('alerta', "Presión {$ps}/{$pd} (alta)"); }
        }
        if (($f = $n('fc')) !== null && ($f > 130 || $f < 40)) { $add('critico', "FC {$f} (muy " . ($f > 130 ? 'alta' : 'baja') . ')'); }
        elseif ($f !== null && ($f > 110 || $f < 50)) { $add('alerta', "FC {$f} (" . ($f > 110 ? 'alta' : 'baja') . ')'); }
        if (($r = $n('fr')) !== null && ($r > 30 || $r < 8)) { $add('critico', "FR {$r} (" . ($r > 30 ? 'muy alta' : 'muy baja') . ')'); }
        elseif ($r !== null && ($r > 24 || $r < 10)) { $add('alerta', "FR {$r} (" . ($r > 24 ? 'alta' : 'baja') . ')'); }
        if (($t = $n('temperatura')) !== null) {
            if ($t >= 39.5 || $t < 35) { $add('critico', "Temperatura {$t}°C"); } elseif ($t >= 38 || $t < 35.5) { $add('alerta', "Temperatura {$t}°C"); }
        }
        if (($d = $n('dolor')) !== null && $d >= 7) { $add('alerta', "Dolor {$d}/10"); }
        if (($g = $n('glucemia')) !== null) {
            if ($g < 54 || $g > 400) { $add('critico', "Glucemia {$g}"); } elseif ($g < 70 || $g > 250) { $add('alerta', "Glucemia {$g}"); }
        }
        return $a;
    }

    /** Frecuencia de control (horas) y dieta que indica el médico. */
    public static function indicar(\mysqli $conn, int $hospId, int $frecuenciaH, string $dieta): void {
        if (!in_array($frecuenciaH, self::FRECUENCIAS_H, true)) {
            throw new InvalidArgumentException('La frecuencia debe ser cada ' . implode(', ', self::FRECUENCIAS_H) . ' horas');
        }
        $dieta = trim($dieta);
        if (mb_strlen($dieta) > 80) { throw new InvalidArgumentException('La dieta excede 80 caracteres'); }
        $d = $dieta === '' ? null : $dieta;
        $st = $conn->prepare("UPDATE hospitalizaciones SET frecuencia_controles_h = ?, dieta_indicada = ? WHERE id = ? AND estado IN ('ingresado','alta_medica')");
        $st->bind_param('isi', $frecuenciaH, $d, $hospId);
        $st->execute();
        if ($st->affected_rows < 1 && (int)$conn->query("SELECT COUNT(*) n FROM hospitalizaciones WHERE id = $hospId AND estado IN ('ingresado','alta_medica')")->fetch_assoc()['n'] === 0) {
            throw new InvalidArgumentException('La hospitalización no existe o no está en curso');
        }
    }

    /** Registra un control. `$cuando` (opcional) permite cargar un control tardío; no puede ser futuro ni tener más de 3 días. */
    public static function registrar(\mysqli $conn, int $hospId, array $datos, int $usuarioId, ?string $cuando = null): int {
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
                throw new InvalidArgumentException('La fecha y hora del control no son válidas (no puede ser futura ni de hace más de 3 días)');
            }
        }
        $fecha = date('Y-m-d H:i:s', $ts);
        $campos = array_merge(['hospitalizacion_id' => $hospId, 'registrado_en' => $fecha, 'registrado_por' => $usuarioId], $v);
        $cols = implode(',', array_keys($campos));
        $marcas = implode(',', array_fill(0, count($campos), '?'));
        $tipos = '';
        foreach ($campos as $k => $val) {
            $tipos .= in_array($k, ['hospitalizacion_id', 'registrado_por', 'dieta_tolera'], true) || (isset(self::RANGOS[$k]) && self::RANGOS[$k][2]) ? 'i'
                : ((isset(self::RANGOS[$k]) && !self::RANGOS[$k][2]) ? 'd' : 's');
        }
        $st = $conn->prepare("INSERT INTO hospitalizacion_controles ($cols) VALUES ($marcas)");
        $vals = array_values($campos);
        $st->bind_param($tipos, ...$vals);
        $st->execute();
        return (int)$conn->insert_id;
    }

    public static function anular(\mysqli $conn, int $controlId, string $motivo): void {
        $motivo = trim($motivo);
        if ($motivo === '' || mb_strlen($motivo) > 160) { throw new InvalidArgumentException('Indique el motivo de la anulación (máximo 160 caracteres)'); }
        $st = $conn->prepare('UPDATE hospitalizacion_controles SET anulado = 1, anulado_motivo = ? WHERE id = ? AND anulado = 0');
        $st->bind_param('si', $motivo, $controlId);
        $st->execute();
        if ($st->affected_rows < 1) { throw new InvalidArgumentException('El control no existe o ya está anulado'); }
    }

    /**
     * Hoja: indicaciones (frecuencia, dieta), controles con sus alertas, estado del próximo control y balance de líquidos de las últimas 24 h.
     * Balance: ingresos (oral + endovenoso) menos egresos (diuresis + drenaje + vómito). Los controles anulados no cuentan.
     */
    public static function hoja(\mysqli $conn, int $hospId, int $limite = 100): array {
        $h = $conn->query("SELECT id, estado, ingreso_en, frecuencia_controles_h, dieta_indicada FROM hospitalizaciones WHERE id = $hospId")->fetch_assoc();
        if (!$h) { throw new InvalidArgumentException('La hospitalización no existe'); }
        $limite = max(1, min(300, $limite));
        $res = $conn->query("SELECT * FROM hospitalizacion_controles WHERE hospitalizacion_id = $hospId ORDER BY registrado_en DESC, id DESC LIMIT $limite");
        $controles = [];
        $ult = null;
        $bal = ['ingresos_ml' => 0, 'egresos_ml' => 0, 'diuresis_ml' => 0, 'deposiciones' => 0];
        $corte = time() - 86400;
        while ($c = $res->fetch_assoc()) {
            $anulado = (int)$c['anulado'] === 1;
            $c['anulado'] = $anulado;
            $c['alertas'] = $anulado ? [] : self::alertas($c);
            if (!$anulado) {
                if ($ult === null) { $ult = $c['registrado_en']; }
                if (strtotime($c['registrado_en']) >= $corte) {
                    $bal['ingresos_ml'] += (int)$c['ingreso_oral_ml'] + (int)$c['ingreso_ev_ml'];
                    $bal['egresos_ml'] += (int)$c['diuresis_ml'] + (int)$c['drenaje_ml'] + (int)$c['vomito_ml'];
                    $bal['diuresis_ml'] += (int)$c['diuresis_ml'];
                    $bal['deposiciones'] += (int)$c['deposiciones'];
                }
            }
            $controles[] = $c;
        }
        $bal['balance_ml'] = $bal['ingresos_ml'] - $bal['egresos_ml'];
        $frec = (int)$h['frecuencia_controles_h'] ?: 6;
        return [
            'hospitalizacion_id' => (int)$h['id'], 'estado' => $h['estado'], 'frecuencia_controles_h' => $frec, 'dieta_indicada' => (string)$h['dieta_indicada'],
            'controles' => $controles, 'balance_24h' => $bal, 'estado_control' => self::estadoProximo($ult ?? $h['ingreso_en'], $frec),
        ];
    }

    /** Próximo control (último + frecuencia) y si ya está atrasado. */
    public static function estadoProximo(?string $ultimo, int $frecuenciaH, ?int $ahora = null): array {
        $ahora = $ahora ?? time();
        $base = $ultimo ? strtotime($ultimo) : false;
        if ($base === false) { return ['proximo' => null, 'atrasado' => false]; }
        $prox = $base + $frecuenciaH * 3600;
        return ['proximo' => date('Y-m-d H:i:s', $prox), 'atrasado' => $ahora > $prox];
    }
}
