<?php
require_once __DIR__ . '/HospitalizacionControles.php';
require_once __DIR__ . '/HospitalizacionEvoluciones.php';
require_once __DIR__ . '/HospitalizacionEgreso.php';
require_once __DIR__ . '/HospitalizacionMedicacion.php';
require_once __DIR__ . '/HospitalizacionNotas.php';
require_once __DIR__ . '/HospitalizacionConsentimientos.php';
require_once __DIR__ . '/HospitalizacionAccesos.php';
require_once __DIR__ . '/HospitalizacionLaboratorio.php';
require_once __DIR__ . '/HospitalizacionOperaciones.php';
// Hospitalización (módulo opcional 'hospitalizacion'): camas configurables, ingreso, traslado y alta del paciente.
// Fase 2: solo ocupación de camas. La cuenta diaria, los consumos y la visita médica vienen en fases siguientes.
// Tablas autocreadas y aditivas; sin el módulo activo nada de esto se usa.

final class Hospitalizacion {
    public const ESTADO_INGRESADO = 'ingresado';
    public const ESTADO_ALTA = 'alta';

    public static function asegurarEsquema(\mysqli $conn): bool {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $a = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS hospitalizacion_camas (
            id INT NOT NULL AUTO_INCREMENT,
            codigo VARCHAR(20) NOT NULL,
            nombre VARCHAR(80) NOT NULL DEFAULT '',
            area VARCHAR(60) NOT NULL DEFAULT '',
            tipo VARCHAR(40) NOT NULL DEFAULT 'general',
            precio_dia DECIMAL(10,2) NOT NULL DEFAULT 0,
            activa TINYINT(1) NOT NULL DEFAULT 1,
            creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_hosp_cama_codigo (codigo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $b = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS hospitalizaciones (
            id INT NOT NULL AUTO_INCREMENT,
            paciente_id INT NOT NULL,
            cama_id INT NOT NULL,
            medico_id INT NULL,
            cotizacion_id INT NULL,
            estado VARCHAR(12) NOT NULL DEFAULT 'ingresado',
            motivo VARCHAR(255) NOT NULL DEFAULT '',
            ingreso_en DATETIME NOT NULL,
            alta_en DATETIME NULL,
            ingresado_por INT NULL,
            alta_por INT NULL,
            observacion_alta VARCHAR(255) NULL,
            PRIMARY KEY (id),
            KEY idx_hosp_estado (estado),
            KEY idx_hosp_cama_estado (cama_id, estado),
            KEY idx_hosp_paciente_estado (paciente_id, estado)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $c = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS hospitalizacion_cargos (
            id INT NOT NULL AUTO_INCREMENT,
            hospitalizacion_id INT NOT NULL,
            tipo VARCHAR(10) NOT NULL DEFAULT 'extra',
            clave VARCHAR(30) NULL,
            fecha DATE NOT NULL,
            descripcion VARCHAR(160) NOT NULL,
            cantidad INT NOT NULL DEFAULT 1,
            precio_unitario DECIMAL(10,2) NOT NULL DEFAULT 0,
            subtotal DECIMAL(10,2) NOT NULL DEFAULT 0,
            cotizacion_id INT NULL,
            creado_por INT NULL,
            creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_hosp_cargo_clave (hospitalizacion_id, clave),
            KEY idx_hosp_cargo_cot (hospitalizacion_id, cotizacion_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        return $ok = ($a && $b && $c && self::migrarOrdenMedica($conn) && HospitalizacionControles::asegurarEsquema($conn) && HospitalizacionEvoluciones::asegurarEsquema($conn) && HospitalizacionEgreso::asegurarEsquema($conn) && HospitalizacionMedicacion::asegurarEsquema($conn) && HospitalizacionNotas::asegurarEsquema($conn) && HospitalizacionConsentimientos::asegurarEsquema($conn) && HospitalizacionAccesos::asegurarEsquema($conn) && HospitalizacionOperaciones::asegurarEsquema($conn) && HospitalizacionLaboratorio::asegurarEsquema($conn));
    }


    public const OCUPAN_CAMA = "('ingresado','alta_medica')";
    public const ACTIVAS = "('indicada','ingresado','alta_medica')";
    public const PRIORIDADES = ['emergencia', 'urgente', 'programada'];

    /** Orden médica (indicada → ingresado → alta médica → alta): columnas nuevas y cama/ingreso opcionales mientras la orden espera cama. */
    private static function migrarOrdenMedica(\mysqli $conn): bool {
        $col = static function (string $c) use ($conn) {
            $r = $conn->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hospitalizaciones' AND COLUMN_NAME = '" . $conn->real_escape_string($c) . "'");
            $f = $r ? $r->fetch_assoc() : null;
            return $f ? (string)$f['IS_NULLABLE'] : null;
        };
        try {
            if ($col('cama_id') === 'NO') { $conn->query('ALTER TABLE hospitalizaciones MODIFY cama_id INT NULL'); }
            if ($col('ingreso_en') === 'NO') { $conn->query('ALTER TABLE hospitalizaciones MODIFY ingreso_en DATETIME NULL'); }
            $nuevas = [
                'consulta_id' => 'INT NULL',
                'diagnostico' => 'VARCHAR(255) NULL',
                'prioridad' => "VARCHAR(12) NOT NULL DEFAULT 'programada'",
                'tipo_cama_sugerido' => 'VARCHAR(40) NULL',
                'indicado_en' => 'DATETIME NULL',
                'alta_medica_en' => 'DATETIME NULL',
                'alta_medica_medico_id' => 'INT NULL',
                'alta_diagnostico' => 'VARCHAR(255) NULL',
                'alta_indicaciones' => 'VARCHAR(500) NULL',
                'alta_con_saldo' => 'TINYINT(1) NOT NULL DEFAULT 0',
                'frecuencia_controles_h' => 'INT NOT NULL DEFAULT 6',
                'dieta_indicada' => 'VARCHAR(80) NULL',
            ];
            foreach ($nuevas as $nombre => $def) {
                if ($col($nombre) === null) { $conn->query("ALTER TABLE hospitalizaciones ADD COLUMN $nombre $def"); }
            }
            return true;
        } catch (\Throwable $e) {
            error_log('Hospitalizacion::migrarOrdenMedica ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Valida y normaliza los datos de una cama. Lanza InvalidArgumentException con un mensaje legible.
     * @return array{codigo:string,nombre:string,area:string,tipo:string,precio_dia:float,activa:int}
     */
    public static function validarCama(array $d): array {
        $codigo = strtoupper(trim((string)($d['codigo'] ?? '')));
        if ($codigo === '' || mb_strlen($codigo) > 20 || !preg_match('/^[A-Z0-9][A-Z0-9 _\-\.]*$/u', $codigo)) {
            throw new InvalidArgumentException('El código de la cama es obligatorio (letras, números, guion; máximo 20)');
        }
        $texto = static function ($v, int $max, string $nombre): string {
            $v = trim((string)($v ?? ''));
            if (mb_strlen($v) > $max) {
                throw new InvalidArgumentException("$nombre excede $max caracteres");
            }
            return $v;
        };
        $tipo = $texto($d['tipo'] ?? 'general', 40, 'El tipo');
        $precio = $d['precio_dia'] ?? 0;
        if ($precio === '' || $precio === null) {
            $precio = 0;
        }
        if (!is_numeric($precio) || (float)$precio < 0 || (float)$precio > 99999999.99) {
            throw new InvalidArgumentException('El precio por día no es válido');
        }
        return [
            'codigo' => $codigo,
            'nombre' => $texto($d['nombre'] ?? '', 80, 'El nombre'),
            'area' => $texto($d['area'] ?? '', 60, 'El área'),
            'tipo' => $tipo === '' ? 'general' : $tipo,
            'precio_dia' => round((float)$precio, 2),
            'activa' => !empty($d['activa']) || !array_key_exists('activa', $d) ? 1 : 0,
        ];
    }

    /** Días de estancia contando cada fecha del calendario tocada (ingreso y alta el mismo día = 1). */
    public static function diasEstancia(string $ingreso, ?string $hasta = null): int {
        $i = strtotime(substr($ingreso, 0, 10));
        $f = strtotime(substr($hasta ?? date('Y-m-d'), 0, 10));
        if ($i === false || $f === false || $f < $i) {
            return 1;
        }
        return (int)round(($f - $i) / 86400) + 1;
    }

    public static function guardarCama(\mysqli $conn, array $d, int $id = 0): int {
        $v = self::validarCama($d);
        if ($id > 0) {
            $st = $conn->prepare('UPDATE hospitalizacion_camas SET codigo=?, nombre=?, area=?, tipo=?, precio_dia=?, activa=? WHERE id=?');
            $st->bind_param('ssssdii', $v['codigo'], $v['nombre'], $v['area'], $v['tipo'], $v['precio_dia'], $v['activa'], $id);
        } else {
            $st = $conn->prepare('INSERT INTO hospitalizacion_camas (codigo, nombre, area, tipo, precio_dia, activa) VALUES (?,?,?,?,?,?)');
            $st->bind_param('ssssdi', $v['codigo'], $v['nombre'], $v['area'], $v['tipo'], $v['precio_dia'], $v['activa']);
        }
        try {
            $st->execute();
        } catch (\mysqli_sql_exception $e) {
            if ((int)$e->getCode() === 1062) {
                throw new InvalidArgumentException('Ya existe una cama con ese código');
            }
            throw $e;
        }
        return $id > 0 ? $id : (int)$conn->insert_id;
    }

    /** Camas con su ocupante actual (si lo hay) y los días que lleva. */
    public static function tablero(\mysqli $conn): array {
        $sql = "SELECT c.id, c.codigo, c.nombre, c.area, c.tipo, c.precio_dia, c.activa,
                       h.id AS hosp_id, h.operacion_nombre, h.fecha_prevista, h.tipo_egreso, h.frecuencia_controles_h, h.dieta_indicada, (SELECT MAX(x.registrado_en) FROM hospitalizacion_controles x WHERE x.hospitalizacion_id = h.id AND x.anulado = 0) AS ult_control, (SELECT COUNT(*) FROM hospitalizacion_evoluciones ev WHERE ev.hospitalizacion_id = h.id AND ev.anulado = 0 AND DATE(ev.registrado_en) = '" . date('Y-m-d') . "') AS evo_hoy, h.estado AS hosp_estado, h.diagnostico AS hosp_diagnostico, h.alta_medica_en, h.paciente_id, h.medico_id, h.motivo, h.ingreso_en,
                       p.nombre AS pac_nombre, p.apellido AS pac_apellido, p.dni AS pac_dni,
                       m.nombre AS med_nombre, m.apellido AS med_apellido
                FROM hospitalizacion_camas c
                LEFT JOIN hospitalizaciones h ON h.cama_id = c.id AND h.estado IN ('ingresado','alta_medica')
                LEFT JOIN pacientes p ON p.id = h.paciente_id
                LEFT JOIN medicos m ON m.id = h.medico_id
                ORDER BY c.area, c.codigo";
        $res = $conn->query($sql);
        $camas = [];
        while ($r = $res->fetch_assoc()) {
            $ocupada = (int)($r['hosp_id'] ?? 0) > 0;
            $camas[] = [
                'id' => (int)$r['id'], 'codigo' => $r['codigo'], 'nombre' => $r['nombre'], 'area' => $r['area'],
                'tipo' => $r['tipo'], 'precio_dia' => (float)$r['precio_dia'], 'activa' => (int)$r['activa'] === 1,
                'ocupada' => $ocupada,
                'hospitalizacion' => $ocupada ? [
                    'id' => (int)$r['hosp_id'], 'paciente_id' => (int)$r['paciente_id'],
                    'paciente' => trim($r['pac_nombre'] . ' ' . $r['pac_apellido']), 'dni' => (string)$r['pac_dni'],
                    'medico_id' => (int)$r['medico_id'], 'medico' => trim((string)$r['med_nombre'] . ' ' . (string)$r['med_apellido']),
                    'motivo' => $r['motivo'], 'ingreso_en' => $r['ingreso_en'], 'estado' => $r['hosp_estado'], 'operacion' => (string)$r['operacion_nombre'], 'fecha_prevista' => $r['fecha_prevista'], 'lab_muestras_pendientes' => HospitalizacionLaboratorio::muestrasPendientes($conn, (int)$r['hosp_id']), 'consentimientos_pendientes' => HospitalizacionConsentimientos::contarPendientes($conn, (int)$r['hosp_id']), 'meds_atrasadas' => $r['hosp_estado'] === 'ingresado' ? HospitalizacionMedicacion::contarAtrasadas($conn, (int)$r['hosp_id']) : 0, 'tipo_egreso' => (string)$r['tipo_egreso'], 'sin_evolucion_hoy' => (int)$r['evo_hoy'] === 0, 'dieta' => (string)$r['dieta_indicada'], 'control' => ['frecuencia_h' => (int)$r['frecuencia_controles_h'] ?: 6, 'ultimo' => $r['ult_control']] + HospitalizacionControles::estadoProximo($r['ult_control'] ?: $r['ingreso_en'], (int)$r['frecuencia_controles_h'] ?: 6), 'diagnostico' => (string)$r['hosp_diagnostico'], 'alta_medica_en' => $r['alta_medica_en'],
                    'dias' => self::diasEstancia((string)$r['ingreso_en']),
                ] : null,
            ];
        }
        return $camas;
    }

    /** Ingresa al paciente en una cama libre y activa. El paciente no puede estar ya hospitalizado. */
    public static function ingresar(\mysqli $conn, int $pacienteId, int $camaId, ?int $medicoId, string $motivo, int $usuarioId): int {
        if ($pacienteId <= 0 || $camaId <= 0) {
            throw new InvalidArgumentException('Elija el paciente y la cama');
        }
        $motivo = trim($motivo);
        if (mb_strlen($motivo) > 255) {
            throw new InvalidArgumentException('El motivo excede 255 caracteres');
        }
        $conn->begin_transaction();
        try {
            $cama = $conn->query('SELECT id, activa FROM hospitalizacion_camas WHERE id = ' . $camaId . ' FOR UPDATE')->fetch_assoc();
            if (!$cama || (int)$cama['activa'] !== 1) {
                throw new InvalidArgumentException('La cama no existe o está desactivada');
            }
            if ((int)$conn->query("SELECT COUNT(*) n FROM hospitalizaciones WHERE cama_id = $camaId AND estado IN ('ingresado','alta_medica')")->fetch_assoc()['n'] > 0) {
                throw new InvalidArgumentException('La cama ya está ocupada');
            }
            if ((int)$conn->query("SELECT COUNT(*) n FROM hospitalizaciones WHERE paciente_id = $pacienteId AND estado IN ('indicada','ingresado','alta_medica')")->fetch_assoc()['n'] > 0) {
                throw new InvalidArgumentException('El paciente ya tiene una hospitalización activa (indicada o en curso)');
            }
            if ((int)$conn->query("SELECT COUNT(*) n FROM pacientes WHERE id = $pacienteId")->fetch_assoc()['n'] === 0) {
                throw new InvalidArgumentException('El paciente no existe');
            }
            $ahora = date('Y-m-d H:i:s');
            $medico = ($medicoId ?? 0) > 0 ? $medicoId : null;
            $st = $conn->prepare("INSERT INTO hospitalizaciones (paciente_id, cama_id, medico_id, estado, motivo, ingreso_en, ingresado_por) VALUES (?,?,?,'ingresado',?,?,?)");
            $st->bind_param('iiissi', $pacienteId, $camaId, $medico, $motivo, $ahora, $usuarioId);
            $st->execute();
            $id = (int)$conn->insert_id;
            $conn->commit();
            return $id;
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }

    /**
     * Alta efectiva: libera la cama y cierra la estancia (los días de cama se cuentan hasta hoy).
     * Requiere la orden de alta médica; el administrador puede darla directo (`$directo`).
     * `$conSaldo` deja constancia de que se autorizó con saldos pendientes.
     */
    public static function darAlta(\mysqli $conn, int $hospId, string $observacion, int $usuarioId, bool $directo = false, bool $conSaldo = false): void {
        $observacion = mb_substr(trim($observacion), 0, 255);
        $ahora = date('Y-m-d H:i:s');
        self::sincronizarCamas($conn, $hospId, $ahora);
        $estados = $directo ? "('ingresado','alta_medica')" : "('alta_medica')";
        $cs = $conn->query('SELECT estado FROM hospitalizaciones WHERE id = ' . $hospId)->fetch_assoc();
        if ($cs && $cs['estado'] === 'ingresado' && !$directo) {
            throw new InvalidArgumentException('Falta la orden de alta del médico');
        }
        $flag = $conSaldo ? 1 : 0;
        $st = $conn->prepare("UPDATE hospitalizaciones SET estado='alta', alta_en=?, alta_por=?, observacion_alta=?, alta_con_saldo=? WHERE id=? AND estado IN $estados");
        $st->bind_param('sisii', $ahora, $usuarioId, $observacion, $flag, $hospId);
        $st->execute();
        if ($st->affected_rows < 1) {
            throw new InvalidArgumentException('La hospitalización no existe o ya tiene el alta');
        }
    }

    // ---------------- Orden médica: indicar hospitalización y alta (desde la HC o el panel del médico) ----------------

    /** El médico indica la hospitalización (queda "indicada", sin cama). El paciente no puede tener otra activa. */
    public static function indicar(\mysqli $conn, int $pacienteId, ?int $medicoId, ?int $consultaId, string $diagnostico, string $prioridad, string $tipoCama, string $motivo): int {
        if ($pacienteId <= 0) {
            throw new InvalidArgumentException('Falta el paciente');
        }
        $prioridad = strtolower(trim($prioridad));
        if (!in_array($prioridad, self::PRIORIDADES, true)) {
            throw new InvalidArgumentException('La prioridad debe ser emergencia, urgente o programada');
        }
        $diagnostico = trim($diagnostico);
        $motivo = trim($motivo);
        $tipoCama = trim($tipoCama);
        if (mb_strlen($diagnostico) > 255 || mb_strlen($motivo) > 255 || mb_strlen($tipoCama) > 40) {
            throw new InvalidArgumentException('Algún texto es demasiado largo');
        }
        if ($diagnostico === '' && $motivo === '') {
            throw new InvalidArgumentException('Indique el diagnóstico o el motivo de la hospitalización');
        }
        $conn->begin_transaction();
        try {
            $conn->query("SELECT id FROM pacientes WHERE id = $pacienteId FOR UPDATE");
            if ((int)$conn->query("SELECT COUNT(*) n FROM pacientes WHERE id = $pacienteId")->fetch_assoc()['n'] === 0) {
                throw new InvalidArgumentException('El paciente no existe');
            }
            if ((int)$conn->query("SELECT COUNT(*) n FROM hospitalizaciones WHERE paciente_id = $pacienteId AND estado IN " . self::ACTIVAS)->fetch_assoc()['n'] > 0) {
                throw new InvalidArgumentException('El paciente ya tiene una hospitalización activa (indicada o en curso)');
            }
            $ahora = date('Y-m-d H:i:s');
            $med = ($medicoId ?? 0) > 0 ? $medicoId : null;
            $con = ($consultaId ?? 0) > 0 ? $consultaId : null;
            $tc = $tipoCama === '' ? null : $tipoCama;
            $st = $conn->prepare("INSERT INTO hospitalizaciones (paciente_id, cama_id, medico_id, consulta_id, estado, diagnostico, motivo, prioridad, tipo_cama_sugerido, indicado_en) VALUES (?, NULL, ?, ?, 'indicada', ?, ?, ?, ?, ?)");
            $st->bind_param('iiisssss', $pacienteId, $med, $con, $diagnostico, $motivo, $prioridad, $tc, $ahora);
            $st->execute();
            $id = (int)$conn->insert_id;
            $conn->commit();
            return $id;
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }

    /** Anula una indicación que aún no tiene cama. */
    public static function cancelarIndicacion(\mysqli $conn, int $hospId): void {
        $st = $conn->prepare("UPDATE hospitalizaciones SET estado='cancelada' WHERE id=? AND estado='indicada'");
        $st->bind_param('i', $hospId);
        $st->execute();
        if ($st->affected_rows < 1) {
            throw new InvalidArgumentException('La indicación no existe o ya tiene cama');
        }
    }

    /** Admisión/enfermería asigna una cama libre a una indicación: pasa a "ingresado" y empieza la estancia. */
    public static function asignarCama(\mysqli $conn, int $hospId, int $camaId, int $usuarioId): void {
        $conn->begin_transaction();
        try {
            $cama = $conn->query('SELECT id, activa FROM hospitalizacion_camas WHERE id = ' . $camaId . ' FOR UPDATE')->fetch_assoc();
            if (!$cama || (int)$cama['activa'] !== 1) {
                throw new InvalidArgumentException('La cama no existe o está desactivada');
            }
            if ((int)$conn->query("SELECT COUNT(*) n FROM hospitalizaciones WHERE cama_id = $camaId AND estado IN " . self::OCUPAN_CAMA)->fetch_assoc()['n'] > 0) {
                throw new InvalidArgumentException('La cama ya está ocupada');
            }
            $ahora = date('Y-m-d H:i:s');
            $st = $conn->prepare("UPDATE hospitalizaciones SET estado='ingresado', cama_id=?, ingreso_en=?, ingresado_por=? WHERE id=? AND estado='indicada'");
            $st->bind_param('isii', $camaId, $ahora, $usuarioId, $hospId);
            $st->execute();
            if ($st->affected_rows < 1) {
                throw new InvalidArgumentException('La indicación no existe o ya fue atendida');
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }

    /**
     * El médico indica el egreso (la orden): alta, traslado, retiro voluntario o fallecimiento. La cama sigue ocupada hasta que enfermería
     * o administración ejecuten el egreso. La fuga no tiene orden médica (ver HospitalizacionEgreso::registrarFuga).
     */
    public static function indicarAlta(\mysqli $conn, int $hospId, ?int $medicoId, string $diagnosticoEgreso, string $indicaciones, string $tipoEgreso = 'alta', string $condicion = '', string $destino = ''): void {
        $diagnosticoEgreso = trim($diagnosticoEgreso);
        $indicaciones = trim($indicaciones);
        $tipoEgreso = strtolower(trim($tipoEgreso)) ?: 'alta';
        if (!in_array($tipoEgreso, HospitalizacionEgreso::TIPOS_MEDICO, true)) {
            throw new InvalidArgumentException('El tipo de egreso debe ser alta, traslado, retiro voluntario o fallecimiento');
        }
        $condicion = trim($condicion);
        $destino = trim($destino);
        if ($diagnosticoEgreso === '') {
            throw new InvalidArgumentException('Indique el diagnóstico de egreso');
        }
        if ($tipoEgreso === 'traslado' && $destino === '') {
            throw new InvalidArgumentException('Indique la IPRESS de destino del traslado');
        }
        if (mb_strlen($diagnosticoEgreso) > 255 || mb_strlen($indicaciones) > 500 || mb_strlen($condicion) > 80 || mb_strlen($destino) > 160) {
            throw new InvalidArgumentException('Algún texto es demasiado largo');
        }
        $ahora = date('Y-m-d H:i:s');
        $med = ($medicoId ?? 0) > 0 ? $medicoId : null;
        $cond = $condicion === '' ? null : $condicion;
        $dest = $destino === '' ? null : $destino;
        $st = $conn->prepare("UPDATE hospitalizaciones SET estado='alta_medica', alta_medica_en=?, alta_medica_medico_id=?, alta_diagnostico=?, alta_indicaciones=?, tipo_egreso=?, condicion_egreso=?, destino_traslado=? WHERE id=? AND estado='ingresado'");
        $st->bind_param('sisssssi', $ahora, $med, $diagnosticoEgreso, $indicaciones, $tipoEgreso, $cond, $dest, $hospId);
        $st->execute();
        if ($st->affected_rows < 1) {
            throw new InvalidArgumentException('La hospitalización no existe o no está en curso');
        }
    }

    /** Revisión de saldos antes del alta efectiva: cargos sin cotizar y cotizaciones con saldo pendiente desde el ingreso. */
    public static function revisarSaldos(\mysqli $conn, int $hospId): array {
        $cuenta = self::cuenta($conn, $hospId);
        $pid = (int)$cuenta['hospitalizacion']['paciente_id'];
        $desde = substr((string)$cuenta['hospitalizacion']['ingreso_en'], 0, 10);
        $st = $conn->prepare("SELECT id, total, saldo_pendiente, estado FROM cotizaciones WHERE paciente_id = ? AND DATE(fecha) >= ? AND LOWER(COALESCE(estado,'')) NOT IN ('anulado','anulada','pagado','pagada') AND COALESCE(saldo_pendiente, 0) > 0 ORDER BY id DESC LIMIT 30");
        $st->bind_param('is', $pid, $desde);
        $st->execute();
        $impagas = [];
        $saldo = 0.0;
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $c) {
            $impagas[] = ['id' => (int)$c['id'], 'total' => (float)$c['total'], 'saldo' => (float)$c['saldo_pendiente'], 'estado' => (string)$c['estado']];
            $saldo += (float)$c['saldo_pendiente'];
        }
        // Pedidos de laboratorio hechos desde la hospitalización: se rotulan para que el alta los distinga de una deuda común.
        $porLab = [];
        $col = $conn->query("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'ordenes_laboratorio' AND column_name = 'hospitalizacion_id'");
        if ($col && $col->num_rows > 0) {
            $rl = $conn->query('SELECT DISTINCT cotizacion_id FROM ordenes_laboratorio WHERE hospitalizacion_id = ' . (int)$hospId . ' AND cotizacion_id IS NOT NULL');
            while ($rl && ($x = $rl->fetch_assoc())) { $porLab[(int)$x['cotizacion_id']] = true; }
        }
        foreach ($impagas as &$imp) { $imp['origen'] = isset($porLab[$imp['id']]) ? 'laboratorio' : ''; }
        unset($imp);
        $sinCotizar = (float)$cuenta['total_pendiente'];
        return [
            'cargos_sin_cotizar' => round($sinCotizar, 2),
            'cotizaciones_impagas' => $impagas,
            'saldo_cotizaciones' => round($saldo, 2),
            'hay_pendientes' => $sinCotizar > 0 || $saldo > 0,
        ];
    }

    private const ORDEN_PRIORIDAD = "CASE h.prioridad WHEN 'emergencia' THEN 1 WHEN 'urgente' THEN 2 ELSE 3 END";

    /** Indicaciones esperando cama, primero las más urgentes. */
    public static function colaPorIngresar(\mysqli $conn): array {
        $res = $conn->query("SELECT h.id, h.paciente_id, h.prioridad, h.diagnostico, h.motivo, h.tipo_cama_sugerido, h.indicado_en, h.medico_id, h.consulta_id, h.operacion_nombre, h.fecha_prevista,
                                    p.nombre, p.apellido, p.dni, m.nombre AS med_nombre, m.apellido AS med_apellido
                             FROM hospitalizaciones h JOIN pacientes p ON p.id = h.paciente_id LEFT JOIN medicos m ON m.id = h.medico_id
                             WHERE h.estado = 'indicada' ORDER BY " . self::ORDEN_PRIORIDAD . ", h.indicado_en LIMIT 50");
        $l = [];
        while ($r = $res->fetch_assoc()) {
            $l[] = ['id' => (int)$r['id'], 'paciente_id' => (int)$r['paciente_id'], 'paciente' => trim($r['nombre'] . ' ' . $r['apellido']), 'dni' => (string)$r['dni'],
                'prioridad' => $r['prioridad'], 'diagnostico' => (string)$r['diagnostico'], 'motivo' => (string)$r['motivo'], 'tipo_cama_sugerido' => (string)$r['tipo_cama_sugerido'], 'operacion' => (string)$r['operacion_nombre'], 'fecha_prevista' => $r['fecha_prevista'],
                'indicado_en' => $r['indicado_en'], 'medico_id' => (int)$r['medico_id'], 'medico' => trim((string)$r['med_nombre'] . ' ' . (string)$r['med_apellido']), 'consulta_id' => (int)$r['consulta_id']];
        }
        return $l;
    }

    /** Altas médicas esperando que enfermería las ejecute. */
    public static function altasPorEjecutar(\mysqli $conn): array {
        $res = $conn->query("SELECT h.id, h.alta_medica_en, h.alta_diagnostico, h.alta_indicaciones, h.tipo_egreso, h.condicion_egreso, h.destino_traslado, c.codigo AS cama, p.nombre, p.apellido
                             FROM hospitalizaciones h JOIN hospitalizacion_camas c ON c.id = h.cama_id JOIN pacientes p ON p.id = h.paciente_id
                             WHERE h.estado = 'alta_medica' ORDER BY h.alta_medica_en LIMIT 50");
        $l = [];
        while ($r = $res->fetch_assoc()) {
            $l[] = ['id' => (int)$r['id'], 'paciente' => trim($r['nombre'] . ' ' . $r['apellido']), 'cama' => $r['cama'], 'alta_medica_en' => $r['alta_medica_en'],
                'diagnostico' => (string)$r['alta_diagnostico'], 'indicaciones' => (string)$r['alta_indicaciones'], 'tipo_egreso' => (string)$r['tipo_egreso'], 'tipo_etiqueta' => HospitalizacionEgreso::ETIQUETA_TIPO[$r['tipo_egreso']] ?? (string)$r['tipo_egreso'], 'condicion' => (string)$r['condicion_egreso'], 'destino' => (string)$r['destino_traslado']];
        }
        return $l;
    }

    /** Estado de hospitalización activa de un paciente (para la HC): null si no tiene. */
    public static function estadoDePaciente(\mysqli $conn, int $pacienteId): ?array {
        $st = $conn->prepare("SELECT h.id, h.estado, h.prioridad, h.diagnostico, h.indicado_en, h.ingreso_en, h.alta_medica_en, c.codigo AS cama
                              FROM hospitalizaciones h LEFT JOIN hospitalizacion_camas c ON c.id = h.cama_id
                              WHERE h.paciente_id = ? AND h.estado IN " . self::ACTIVAS . " ORDER BY h.id DESC LIMIT 1");
        $st->bind_param('i', $pacienteId);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        return $r ? ['id' => (int)$r['id'], 'estado' => $r['estado'], 'prioridad' => $r['prioridad'], 'diagnostico' => (string)$r['diagnostico'], 'cama' => $r['cama'], 'indicado_en' => $r['indicado_en'], 'ingreso_en' => $r['ingreso_en'], 'alta_medica_en' => $r['alta_medica_en']] : null;
    }

    /** Traslado a otra cama libre y activa (la estancia sigue siendo la misma). */
    public static function trasladar(\mysqli $conn, int $hospId, int $camaDestino): void {
        $conn->begin_transaction();
        try {
            $cama = $conn->query('SELECT id, activa FROM hospitalizacion_camas WHERE id = ' . $camaDestino . ' FOR UPDATE')->fetch_assoc();
            if (!$cama || (int)$cama['activa'] !== 1) {
                throw new InvalidArgumentException('La cama destino no existe o está desactivada');
            }
            if ((int)$conn->query("SELECT COUNT(*) n FROM hospitalizaciones WHERE cama_id = $camaDestino AND estado IN ('ingresado','alta_medica')")->fetch_assoc()['n'] > 0) {
                throw new InvalidArgumentException('La cama destino ya está ocupada');
            }
            $st = $conn->prepare("UPDATE hospitalizaciones SET cama_id=? WHERE id=? AND estado IN ('ingresado','alta_medica')");
            $st->bind_param('ii', $camaDestino, $hospId);
            $st->execute();
            if ($st->affected_rows < 1) {
                throw new InvalidArgumentException('La hospitalización no existe o ya tiene el alta');
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }

    /** No se puede desactivar ni cambiar de código una cama con un paciente dentro. */
    public static function camaOcupada(\mysqli $conn, int $camaId): bool {
        return (int)$conn->query("SELECT COUNT(*) n FROM hospitalizaciones WHERE cama_id = $camaId AND estado IN ('ingresado','alta_medica')")->fetch_assoc()['n'] > 0;
    }

    // ---------------- Cuenta del paciente hospitalizado (fase 3) ----------------

    /** Lista de fechas (Y-m-d) del calendario desde el ingreso hasta `$hasta`, ambas incluidas. */
    public static function fechasEstancia(string $ingreso, string $hasta): array {
        $i = strtotime(substr($ingreso, 0, 10));
        $f = strtotime(substr($hasta, 0, 10));
        if ($i === false || $f === false || $f < $i) {
            return $i === false ? [] : [date('Y-m-d', $i)];
        }
        $fechas = [];
        for ($t = $i; $t <= $f && count($fechas) < 1000; $t = strtotime('+1 day', $t)) {
            $fechas[] = date('Y-m-d', $t);
        }
        return $fechas;
    }

    /**
     * Genera el cargo de cama de cada día de la estancia (hasta hoy, o hasta el alta). Es idempotente: cada día se crea una sola vez
     * (clave única), así que puede llamarse cuantas veces haga falta. El precio queda fijado al generarse cada día.
     */
    public static function sincronizarCamas(\mysqli $conn, int $hospId, ?string $hasta = null): void {
        $st = $conn->prepare("SELECT h.ingreso_en, h.alta_en, h.estado, c.codigo, c.precio_dia FROM hospitalizaciones h JOIN hospitalizacion_camas c ON c.id = h.cama_id WHERE h.id = ? LIMIT 1");
        $st->bind_param('i', $hospId);
        $st->execute();
        $h = $st->get_result()->fetch_assoc();
        if (!$h) {
            return;
        }
        $fin = $h['alta_en'] ?: ($hasta ?? date('Y-m-d H:i:s'));
        $desc = 'Cama ' . $h['codigo'];
        $precio = (float)$h['precio_dia'];
        $ins = $conn->prepare("INSERT IGNORE INTO hospitalizacion_cargos (hospitalizacion_id, tipo, clave, fecha, descripcion, cantidad, precio_unitario, subtotal) VALUES (?, 'cama', ?, ?, ?, 1, ?, ?)");
        foreach (self::fechasEstancia((string)$h['ingreso_en'], (string)$fin) as $fecha) {
            $clave = 'cama:' . $fecha;
            $ins->bind_param('isssdd', $hospId, $clave, $fecha, $desc, $precio, $precio);
            $ins->execute();
        }
    }

    public static function agregarCargo(\mysqli $conn, int $hospId, string $descripcion, int $cantidad, $precio, int $usuarioId): int {
        $descripcion = trim($descripcion);
        if ($descripcion === '' || mb_strlen($descripcion) > 160) {
            throw new InvalidArgumentException('La descripción es obligatoria (máximo 160 caracteres)');
        }
        if ($cantidad < 1 || $cantidad > 9999) {
            throw new InvalidArgumentException('La cantidad no es válida');
        }
        if (!is_numeric($precio) || (float)$precio < 0 || (float)$precio > 99999999.99) {
            throw new InvalidArgumentException('El precio no es válido');
        }
        if ((int)$conn->query('SELECT COUNT(*) n FROM hospitalizaciones WHERE id = ' . $hospId)->fetch_assoc()['n'] === 0) {
            throw new InvalidArgumentException('La hospitalización no existe');
        }
        $precio = round((float)$precio, 2);
        $sub = round($precio * $cantidad, 2);
        $hoy = date('Y-m-d');
        $st = $conn->prepare("INSERT INTO hospitalizacion_cargos (hospitalizacion_id, tipo, fecha, descripcion, cantidad, precio_unitario, subtotal, creado_por) VALUES (?, 'extra', ?, ?, ?, ?, ?, ?)");
        $st->bind_param('issiddi', $hospId, $hoy, $descripcion, $cantidad, $precio, $sub, $usuarioId);
        $st->execute();
        return (int)$conn->insert_id;
    }

    /** Solo se quitan cargos adicionales que aún no se han cotizado. Los días de cama no se quitan. */
    public static function eliminarCargo(\mysqli $conn, int $cargoId): void {
        $st = $conn->prepare("DELETE FROM hospitalizacion_cargos WHERE id = ? AND tipo = 'extra' AND cotizacion_id IS NULL");
        $st->bind_param('i', $cargoId);
        $st->execute();
        if ($st->affected_rows < 1) {
            throw new InvalidArgumentException('Solo se pueden quitar cargos adicionales que aún no se cotizaron');
        }
    }

    /** La cuenta: datos de la estancia, cargos (con su estado) y totales. Genera los días de cama pendientes antes de leer. */
    public static function cuenta(\mysqli $conn, int $hospId): array {
        self::sincronizarCamas($conn, $hospId);
        $st = $conn->prepare("SELECT h.id, h.paciente_id, h.cama_id, h.estado, h.motivo, h.ingreso_en, h.alta_en, c.codigo AS cama, p.nombre, p.apellido, p.dni
                              FROM hospitalizaciones h JOIN hospitalizacion_camas c ON c.id = h.cama_id JOIN pacientes p ON p.id = h.paciente_id WHERE h.id = ? LIMIT 1");
        $st->bind_param('i', $hospId);
        $st->execute();
        $h = $st->get_result()->fetch_assoc();
        if (!$h) {
            throw new InvalidArgumentException('La hospitalización no existe');
        }
        $cs = $conn->prepare("SELECT id, tipo, fecha, descripcion, cantidad, precio_unitario, subtotal, cotizacion_id FROM hospitalizacion_cargos WHERE hospitalizacion_id = ? ORDER BY fecha, id");
        $cs->bind_param('i', $hospId);
        $cs->execute();
        $cargos = [];
        $pendiente = 0.0;
        $cotizado = 0.0;
        foreach ($cs->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $r['id'] = (int)$r['id'];
            $r['cantidad'] = (int)$r['cantidad'];
            $r['precio_unitario'] = (float)$r['precio_unitario'];
            $r['subtotal'] = (float)$r['subtotal'];
            $r['cotizacion_id'] = $r['cotizacion_id'] !== null ? (int)$r['cotizacion_id'] : null;
            if ($r['cotizacion_id'] === null) { $pendiente += $r['subtotal']; } else { $cotizado += $r['subtotal']; }
            $cargos[] = $r;
        }
        // Otros servicios cotizados al paciente durante la estancia (farmacia, laboratorio…): solo informativo, se cobran aparte.
        $desde = substr((string)$h['ingreso_en'], 0, 10);
        $propias = array_values(array_unique(array_filter(array_column($cargos, 'cotizacion_id'))));
        $otras = [];
        $pid = (int)$h['paciente_id'];
        $q = $conn->prepare("SELECT id, fecha, total, estado FROM cotizaciones WHERE paciente_id = ? AND DATE(fecha) >= ? AND LOWER(COALESCE(estado,'')) NOT IN ('anulado','anulada') ORDER BY id DESC LIMIT 30");
        $q->bind_param('is', $pid, $desde);
        $q->execute();
        foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $c) {
            if (!in_array((int)$c['id'], $propias, true)) {
                $otras[] = ['id' => (int)$c['id'], 'fecha' => $c['fecha'], 'total' => (float)$c['total'], 'estado' => (string)$c['estado']];
            }
        }
        return [
            'hospitalizacion' => [
                'id' => (int)$h['id'], 'paciente_id' => $pid, 'paciente' => trim($h['nombre'] . ' ' . $h['apellido']), 'dni' => (string)$h['dni'],
                'cama' => $h['cama'], 'estado' => $h['estado'], 'motivo' => $h['motivo'], 'ingreso_en' => $h['ingreso_en'], 'alta_en' => $h['alta_en'],
                'dias' => self::diasEstancia((string)$h['ingreso_en'], $h['alta_en'] ?: null),
            ],
            'cargos' => $cargos,
            'total_pendiente' => round($pendiente, 2),
            'total_cotizado' => round($cotizado, 2),
            'otras_cotizaciones' => $otras,
        ];
    }

    /**
     * Líneas para cotizar lo pendiente: los días de cama se agrupan por cama y precio ("Cama H-01 (3 días)"); los adicionales van uno a uno.
     * `client_request_id` es estable para el mismo conjunto de cargos: un doble clic no crea dos cotizaciones.
     * @return array{detalles:array,total:float,cargo_ids:int[],client_request_id:string}
     */
    public static function lineasParaCotizar(\mysqli $conn, int $hospId): array {
        self::sincronizarCamas($conn, $hospId);
        $st = $conn->prepare("SELECT id, tipo, descripcion, cantidad, precio_unitario, subtotal FROM hospitalizacion_cargos WHERE hospitalizacion_id = ? AND cotizacion_id IS NULL ORDER BY fecha, id");
        $st->bind_param('i', $hospId);
        $st->execute();
        $filas = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $grupos = [];
        $ids = [];
        foreach ($filas as $f) {
            $ids[] = (int)$f['id'];
            $clave = $f['tipo'] === 'cama' ? 'cama|' . $f['descripcion'] . '|' . $f['precio_unitario'] : 'extra|' . $f['id'];
            if (!isset($grupos[$clave])) {
                $grupos[$clave] = ['descripcion' => $f['descripcion'], 'cantidad' => 0, 'precio_unitario' => (float)$f['precio_unitario'], 'tipo' => $f['tipo']];
            }
            $grupos[$clave]['cantidad'] += (int)$f['cantidad'];
        }
        $detalles = [];
        $total = 0.0;
        foreach ($grupos as $g) {
            $sub = round($g['precio_unitario'] * $g['cantidad'], 2);
            $desc = $g['tipo'] === 'cama' ? $g['descripcion'] . ' (' . $g['cantidad'] . ($g['cantidad'] === 1 ? ' día)' : ' días)') : $g['descripcion'];
            $detalles[] = ['servicio_tipo' => 'hospitalizacion', 'servicio_id' => 0, 'descripcion' => $desc, 'cantidad' => $g['cantidad'], 'precio_unitario' => $g['precio_unitario'], 'subtotal' => $sub];
            $total += $sub;
        }
        return ['detalles' => $detalles, 'total' => round($total, 2), 'cargo_ids' => $ids, 'client_request_id' => 'hosp:' . $hospId . ':' . md5(implode(',', $ids))];
    }

    /** Marca como cotizados esos cargos (solo los que aún no lo estaban). @return int cargos marcados */
    public static function marcarCotizado(\mysqli $conn, int $hospId, array $cargoIds, int $cotizacionId): int {
        $ids = array_values(array_filter(array_map('intval', $cargoIds), fn ($n) => $n > 0));
        if ($cotizacionId <= 0 || $ids === []) {
            throw new InvalidArgumentException('Faltan la cotización o los cargos');
        }
        $lista = implode(',', $ids);
        $conn->query("UPDATE hospitalizacion_cargos SET cotizacion_id = $cotizacionId WHERE hospitalizacion_id = $hospId AND cotizacion_id IS NULL AND id IN ($lista)");
        return (int)$conn->affected_rows;
    }

    /** Altas que todavía tienen cargos sin cotizar (para no olvidar cobrarlas). */
    public static function altasConCuentaPendiente(\mysqli $conn): array {
        $res = $conn->query("SELECT h.id, h.alta_en, c.codigo AS cama, p.nombre, p.apellido, SUM(g.subtotal) AS pendiente
                             FROM hospitalizaciones h
                             JOIN hospitalizacion_cargos g ON g.hospitalizacion_id = h.id AND g.cotizacion_id IS NULL
                             JOIN hospitalizacion_camas c ON c.id = h.cama_id
                             JOIN pacientes p ON p.id = h.paciente_id
                             WHERE h.estado = 'alta' GROUP BY h.id, h.alta_en, c.codigo, p.nombre, p.apellido ORDER BY h.alta_en DESC LIMIT 30");
        $lista = [];
        while ($r = $res->fetch_assoc()) {
            $lista[] = ['id' => (int)$r['id'], 'alta_en' => $r['alta_en'], 'cama' => $r['cama'], 'paciente' => trim($r['nombre'] . ' ' . $r['apellido']), 'pendiente' => round((float)$r['pendiente'], 2)];
        }
        return $lista;
    }
}
