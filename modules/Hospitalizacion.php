<?php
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
        return $ok = ($a && $b);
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
                       h.id AS hosp_id, h.paciente_id, h.medico_id, h.motivo, h.ingreso_en,
                       p.nombre AS pac_nombre, p.apellido AS pac_apellido, p.dni AS pac_dni,
                       m.nombre AS med_nombre, m.apellido AS med_apellido
                FROM hospitalizacion_camas c
                LEFT JOIN hospitalizaciones h ON h.cama_id = c.id AND h.estado = 'ingresado'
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
                    'motivo' => $r['motivo'], 'ingreso_en' => $r['ingreso_en'],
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
            if ((int)$conn->query("SELECT COUNT(*) n FROM hospitalizaciones WHERE cama_id = $camaId AND estado = 'ingresado'")->fetch_assoc()['n'] > 0) {
                throw new InvalidArgumentException('La cama ya está ocupada');
            }
            if ((int)$conn->query("SELECT COUNT(*) n FROM hospitalizaciones WHERE paciente_id = $pacienteId AND estado = 'ingresado'")->fetch_assoc()['n'] > 0) {
                throw new InvalidArgumentException('El paciente ya está hospitalizado');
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

    public static function darAlta(\mysqli $conn, int $hospId, string $observacion, int $usuarioId): void {
        $observacion = mb_substr(trim($observacion), 0, 255);
        $ahora = date('Y-m-d H:i:s');
        $st = $conn->prepare("UPDATE hospitalizaciones SET estado='alta', alta_en=?, alta_por=?, observacion_alta=? WHERE id=? AND estado='ingresado'");
        $st->bind_param('sisi', $ahora, $usuarioId, $observacion, $hospId);
        $st->execute();
        if ($st->affected_rows < 1) {
            throw new InvalidArgumentException('La hospitalización no existe o ya tiene el alta');
        }
    }

    /** Traslado a otra cama libre y activa (la estancia sigue siendo la misma). */
    public static function trasladar(\mysqli $conn, int $hospId, int $camaDestino): void {
        $conn->begin_transaction();
        try {
            $cama = $conn->query('SELECT id, activa FROM hospitalizacion_camas WHERE id = ' . $camaDestino . ' FOR UPDATE')->fetch_assoc();
            if (!$cama || (int)$cama['activa'] !== 1) {
                throw new InvalidArgumentException('La cama destino no existe o está desactivada');
            }
            if ((int)$conn->query("SELECT COUNT(*) n FROM hospitalizaciones WHERE cama_id = $camaDestino AND estado = 'ingresado'")->fetch_assoc()['n'] > 0) {
                throw new InvalidArgumentException('La cama destino ya está ocupada');
            }
            $st = $conn->prepare("UPDATE hospitalizaciones SET cama_id=? WHERE id=? AND estado='ingresado'");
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
        return (int)$conn->query("SELECT COUNT(*) n FROM hospitalizaciones WHERE cama_id = $camaId AND estado = 'ingresado'")->fetch_assoc()['n'] > 0;
    }
}
