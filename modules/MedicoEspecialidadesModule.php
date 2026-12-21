<?php
// Varias especialidades por médico (fase 1): un solo registro de médico con su lista de especialidades, una marcada como principal y
// cada una con su propio R.N.E. La especialidad principal se copia siempre a medicos.especialidad / medicos.rne, de modo que todo lo
// que hoy lee esas columnas (plantilla de HC, protocolos, documentos, tarifas...) sigue funcionando igual.
// Un médico sin filas aquí se siembra con la especialidad que ya tenía (idempotente).

class MedicoEspecialidadesModule {
    public const MAX_ESPECIALIDADES = 10;

    // ---------------- Texto ----------------

    /** Nombre limpio: sin espacios dobles ni de los lados, hasta 100 caracteres. */
    public static function normalizarNombre($v): string {
        $s = trim(preg_replace('/\s+/u', ' ', (string)$v));
        return mb_substr($s, 0, 100, 'UTF-8');
    }

    /** Clave para comparar nombres: minúsculas, sin tildes ni espacios dobles ("GINECOLOGÍA" = "ginecologia"). */
    public static function clave($v): string {
        $s = mb_strtolower(self::normalizarNombre($v), 'UTF-8');
        return strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    }

    /**
     * Valida y deja en forma canónica la lista de especialidades de un médico.
     * Reglas: al menos una, sin repetidas (sin distinguir tildes/mayúsculas), R.N.E. con letras y números (máx. 20) o vacío,
     * y exactamente una principal (si no hay ninguna, la primera; si hay varias, la primera marcada).
     * @param array<int,mixed> $items [{especialidad, rne, es_principal}]
     * @return array{ok:bool,error?:string,items?:array<int,array{especialidad:string,rne:string,es_principal:int}>}
     */
    public static function normalizarLista(array $items): array {
        $salida = [];
        $vistas = [];
        $principal = -1;
        foreach (array_values($items) as $it) {
            if (!is_array($it)) continue;
            $nombre = self::normalizarNombre($it['especialidad'] ?? '');
            if ($nombre === '') continue;   // filas vacías de la pantalla se ignoran
            $clave = self::clave($nombre);
            if (isset($vistas[$clave])) return ['ok' => false, 'error' => 'La especialidad "' . $nombre . '" está repetida'];
            $vistas[$clave] = true;
            $rne = strtoupper(trim((string)($it['rne'] ?? '')));
            if ($rne !== '' && !preg_match('/^[A-Za-z0-9]{1,20}$/', $rne)) {
                return ['ok' => false, 'error' => 'R.N.E. inválido en "' . $nombre . '": solo letras y números, máximo 20 caracteres'];
            }
            if ($principal < 0 && !empty($it['es_principal'])) $principal = count($salida);
            $salida[] = ['especialidad' => $nombre, 'rne' => $rne, 'es_principal' => 0];
        }
        if (!$salida) return ['ok' => false, 'error' => 'Indica al menos una especialidad'];
        if (count($salida) > self::MAX_ESPECIALIDADES) return ['ok' => false, 'error' => 'Máximo ' . self::MAX_ESPECIALIDADES . ' especialidades por médico'];
        $salida[$principal >= 0 ? $principal : 0]['es_principal'] = 1;
        return ['ok' => true, 'items' => $salida];
    }

    // ---------------- Tablas ----------------

    public static function asegurarTablas(\mysqli $conn): void {
        $conn->query("CREATE TABLE IF NOT EXISTS medico_especialidades (
            id INT AUTO_INCREMENT PRIMARY KEY,
            medico_id INT NOT NULL,
            especialidad VARCHAR(100) NOT NULL,
            especialidad_clave VARCHAR(100) NOT NULL,
            rne VARCHAR(20) NULL,
            es_principal TINYINT(1) NOT NULL DEFAULT 0,
            activo TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uk_medico_especialidad (medico_id, especialidad_clave),
            KEY idx_me_medico (medico_id),
            KEY idx_me_clave (especialidad_clave)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $conn->query("CREATE TABLE IF NOT EXISTS especialidades_catalogo (
            id INT AUTO_INCREMENT PRIMARY KEY,
            nombre VARCHAR(100) NOT NULL,
            nombre_clave VARCHAR(100) NOT NULL,
            activo TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_catalogo_clave (nombre_clave)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** Da a cada médico sin filas su especialidad actual como principal (con su R.N.E.). Idempotente. @return int médicos sembrados */
    public static function sembrar(\mysqli $conn): int {
        self::asegurarTablas($conn);
        $res = $conn->query("SELECT m.id, m.especialidad, m.rne FROM medicos m
            WHERE TRIM(COALESCE(m.especialidad, '')) <> ''
              AND NOT EXISTS (SELECT 1 FROM medico_especialidades me WHERE me.medico_id = m.id)");
        $n = 0;
        while ($res && ($m = $res->fetch_assoc())) {
            $nombre = self::normalizarNombre($m['especialidad']);
            if ($nombre === '') continue;
            $clave = self::clave($nombre);
            $rne = strtoupper(trim((string)($m['rne'] ?? '')));
            $rne = preg_match('/^[A-Za-z0-9]{1,20}$/', $rne) ? $rne : '';
            $id = (int)$m['id'];
            $st = $conn->prepare('INSERT IGNORE INTO medico_especialidades (medico_id, especialidad, especialidad_clave, rne, es_principal) VALUES (?, ?, ?, ?, 1)');
            $st->bind_param('isss', $id, $nombre, $clave, $rne);
            $st->execute();
            $n += $st->affected_rows > 0 ? 1 : 0;
            $st->close();
            self::agregarAlCatalogo($conn, $nombre);
        }
        return $n;
    }

    // ---------------- Lectura ----------------

    /**
     * Especialidades de varios médicos (principal primero).
     * @param array<int,int> $ids
     * @return array<int,array<int,array{id:int,especialidad:string,rne:string,es_principal:bool}>> medico_id => lista
     */
    public static function listarPorMedicos(\mysqli $conn, array $ids): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $in = implode(',', $ids);
        $res = $conn->query("SELECT id, medico_id, especialidad, rne, es_principal FROM medico_especialidades WHERE activo = 1 AND medico_id IN ($in) ORDER BY medico_id, es_principal DESC, id");
        $out = [];
        while ($res && ($r = $res->fetch_assoc())) {
            $out[(int)$r['medico_id']][] = ['id' => (int)$r['id'], 'especialidad' => $r['especialidad'], 'rne' => (string)($r['rne'] ?? ''), 'es_principal' => (int)$r['es_principal'] === 1];
        }
        return $out;
    }

    /** Catálogo de la clínica: lo agregado a mano más todo lo que ya usan sus médicos (sin repetidas, ordenado). @return array<int,string> */
    public static function catalogo(\mysqli $conn): array {
        self::asegurarTablas($conn);
        $mapa = [];
        foreach (["SELECT nombre FROM especialidades_catalogo WHERE activo = 1", "SELECT DISTINCT especialidad AS nombre FROM medico_especialidades WHERE activo = 1"] as $sql) {
            $res = $conn->query($sql);
            while ($res && ($r = $res->fetch_assoc())) {
                $n = self::normalizarNombre($r['nombre']);
                if ($n !== '' && !isset($mapa[self::clave($n)])) $mapa[self::clave($n)] = $n;
            }
        }
        $lista = array_values($mapa);
        usort($lista, static fn($a, $b) => strcmp(self::clave($a), self::clave($b)));
        return $lista;
    }

    public static function agregarAlCatalogo(\mysqli $conn, string $nombre): bool {
        $n = self::normalizarNombre($nombre);
        if ($n === '') return false;
        $clave = self::clave($n);
        $st = $conn->prepare('INSERT IGNORE INTO especialidades_catalogo (nombre, nombre_clave) VALUES (?, ?)');
        $st->bind_param('ss', $n, $clave);
        $ok = $st->execute();
        $st->close();
        return $ok;
    }

    /**
     * Médico ya registrado con ese email, CMP o número de colegiatura (para ofrecer "agregar especialidad" en vez de duplicarlo).
     * @return array{id:int,nombre:string,apellido:string,email:string,motivo:string}|null
     */
    public static function buscarExistente(\mysqli $conn, string $email, string $cmp, string $nroColegiatura): ?array {
        $email = trim($email); $cmp = trim($cmp); $nro = trim($nroColegiatura);
        $st = $conn->prepare("SELECT id, nombre, apellido, email, cmp, nro_colegiatura FROM medicos
            WHERE (? <> '' AND email = ?) OR (? <> '' AND cmp = ?) OR (? <> '' AND nro_colegiatura = ?) ORDER BY id LIMIT 1");
        $st->bind_param('ssssss', $email, $email, $cmp, $cmp, $nro, $nro);
        $st->execute();
        $m = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$m) return null;
        $motivo = ($email !== '' && strcasecmp($email, (string)$m['email']) === 0) ? 'email' : 'colegiatura';
        return ['id' => (int)$m['id'], 'nombre' => (string)$m['nombre'], 'apellido' => (string)$m['apellido'], 'email' => (string)$m['email'], 'motivo' => $motivo];
    }

    /** Otro médico (distinto de $idActual) que ya usa ese email. */
    public static function emailUsadoPorOtro(\mysqli $conn, string $email, int $idActual): ?array {
        $st = $conn->prepare('SELECT id, nombre, apellido FROM medicos WHERE email = ? AND id <> ? LIMIT 1');
        $st->bind_param('si', $email, $idActual);
        $st->execute();
        $m = $st->get_result()->fetch_assoc();
        $st->close();
        return $m ?: null;
    }

    // ---------------- Escritura ----------------

    /**
     * Reemplaza la lista de especialidades del médico y sincroniza medicos.especialidad / medicos.rne con la principal.
     * @param array<int,mixed> $items
     * @return array{ok:bool,error?:string,items?:array}
     */
    public static function guardar(\mysqli $conn, int $medicoId, array $items): array {
        $v = self::normalizarLista($items);
        if (!$v['ok']) return $v;
        self::asegurarTablas($conn);
        $conn->begin_transaction();
        try {
            $claves = [];
            foreach ($v['items'] as $it) {
                $clave = self::clave($it['especialidad']);
                $claves[] = $clave;
                $st = $conn->prepare('INSERT INTO medico_especialidades (medico_id, especialidad, especialidad_clave, rne, es_principal, activo) VALUES (?, ?, ?, ?, ?, 1)
                    ON DUPLICATE KEY UPDATE especialidad = VALUES(especialidad), rne = VALUES(rne), es_principal = VALUES(es_principal), activo = 1');
                $esp = $it['especialidad']; $rne = $it['rne']; $pr = (int)$it['es_principal'];
                $st->bind_param('isssi', $medicoId, $esp, $clave, $rne, $pr);
                $st->execute();
                $st->close();
                self::agregarAlCatalogo($conn, $esp);
            }
            // Las que ya no están en la lista se quitan
            $placeholders = implode(',', array_fill(0, count($claves), '?'));
            $st = $conn->prepare("DELETE FROM medico_especialidades WHERE medico_id = ? AND especialidad_clave NOT IN ($placeholders)");
            $st->bind_param('i' . str_repeat('s', count($claves)), $medicoId, ...$claves);
            $st->execute();
            $st->close();
            // La principal se copia a las columnas de siempre
            $principal = array_values(array_filter($v['items'], static fn($i) => $i['es_principal'] === 1))[0];
            $st = $conn->prepare('UPDATE medicos SET especialidad = ?, rne = ? WHERE id = ?');
            $esp = $principal['especialidad']; $rne = $principal['rne'];
            $st->bind_param('ssi', $esp, $rne, $medicoId);
            $st->execute();
            $st->close();
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            return ['ok' => false, 'error' => 'No se pudieron guardar las especialidades'];
        }
        return ['ok' => true, 'items' => $v['items']];
    }

    /** Agrega una especialidad a un médico existente (si ya la tiene, actualiza su R.N.E.). La principal no cambia. */
    public static function agregar(\mysqli $conn, int $medicoId, string $especialidad, ?string $rne = null): array {
        self::sembrar($conn);
        $actuales = self::listarPorMedicos($conn, [$medicoId])[$medicoId] ?? [];
        $items = array_map(static fn($a) => ['especialidad' => $a['especialidad'], 'rne' => $a['rne'], 'es_principal' => $a['es_principal'] ? 1 : 0], $actuales);
        $clave = self::clave($especialidad);
        $encontrada = false;
        foreach ($items as &$it) {
            if (self::clave($it['especialidad']) === $clave) {
                $encontrada = true;
                if ($rne !== null && trim($rne) !== '') $it['rne'] = $rne;
            }
        }
        unset($it);
        if (!$encontrada) $items[] = ['especialidad' => $especialidad, 'rne' => (string)$rne, 'es_principal' => $items ? 0 : 1];
        return self::guardar($conn, $medicoId, $items);
    }

    /**
     * Para quien sigue mandando solo "especialidad" y "rne" (pantallas o integraciones antiguas): actualiza la principal sin tocar
     * las demás especialidades del médico.
     */
    public static function actualizarPrincipalLegacy(\mysqli $conn, int $medicoId, string $especialidad, ?string $rne): array {
        self::sembrar($conn);
        $actuales = self::listarPorMedicos($conn, [$medicoId])[$medicoId] ?? [];
        $nombre = self::normalizarNombre($especialidad);
        if ($nombre === '') return ['ok' => true];
        $clave = self::clave($nombre);
        $coincide = false;
        foreach ($actuales as $a) {
            if (self::clave($a['especialidad']) === $clave) $coincide = true;
        }
        $items = [];
        $hayPrincipal = false;
        foreach ($actuales as $a) {
            // Si ya la tiene (aunque sea secundaria), pasa a ser la principal; si no, la principal actual se renombra.
            $esLaNueva = $coincide ? self::clave($a['especialidad']) === $clave : (bool)$a['es_principal'];
            $items[] = [
                'especialidad' => ($esLaNueva && !$coincide) ? $nombre : $a['especialidad'],   // si ya la tenía, se respeta cómo estaba escrita
                'rne' => ($esLaNueva && $rne !== null && (!$coincide || trim($rne) !== '')) ? $rne : $a['rne'],
                'es_principal' => $esLaNueva ? 1 : 0,
            ];
            if ($esLaNueva) $hayPrincipal = true;
        }
        if (!$hayPrincipal) $items[] = ['especialidad' => $nombre, 'rne' => (string)$rne, 'es_principal' => 1];
        return self::guardar($conn, $medicoId, $items);
    }

    // ---------------- Especialidad de la consulta (fase 2) ----------------
    // Cada consulta puede guardar con qué especialidad se atiende (consultas.especialidad). Si está vacía (consultas antiguas o
    // médicos de una sola especialidad) se usa la principal del médico, como siempre.

    /** ¿Existe la columna consultas.especialidad? (se consulta una vez por petición) */
    public static function columnaConsultaExiste(\mysqli $conn, bool $recalcular = false): bool {
        static $existe = null;
        if ($existe === null || $recalcular) {
            $r = $conn->query("SHOW COLUMNS FROM consultas LIKE 'especialidad'");
            $existe = (bool)($r && $r->num_rows > 0);
        }
        return $existe;
    }

    /** Crea consultas.especialidad si falta (columna opcional al final de la tabla; no reescribe las filas existentes). */
    public static function asegurarColumnaConsulta(\mysqli $conn): bool {
        if (self::columnaConsultaExiste($conn)) return true;
        foreach (["ALTER TABLE consultas ADD COLUMN especialidad VARCHAR(100) NULL, ALGORITHM=INSTANT", "ALTER TABLE consultas ADD COLUMN especialidad VARCHAR(100) NULL"] as $sql) {
            try {
                $conn->query($sql);
            } catch (\Throwable $e) {
                continue;   // p. ej. la versión no admite INSTANT: se prueba sin eso
            }
            if (self::columnaConsultaExiste($conn, true)) return true;
        }
        return self::columnaConsultaExiste($conn, true);
    }

    /**
     * Fragmento SQL de la especialidad con la que se atiende una consulta: la de la consulta si la tiene y, si no, la del médico.
     * Si la columna aún no existe devuelve solo la del médico (nada cambia hasta que se use la función).
     */
    public static function sqlEspecialidadConsulta(\mysqli $conn, string $alias = 'c', string $aliasMedico = 'm'): string {
        return self::columnaConsultaExiste($conn)
            ? "COALESCE(NULLIF(TRIM($alias.especialidad), ''), $aliasMedico.especialidad, '')"
            : "COALESCE($aliasMedico.especialidad, '')";
    }

    public static function especialidadDeConsulta(\mysqli $conn, int $consultaId): string {
        $expr = self::sqlEspecialidadConsulta($conn);
        $st = $conn->prepare("SELECT $expr AS esp FROM consultas c LEFT JOIN medicos m ON m.id = c.medico_id WHERE c.id = ? LIMIT 1");
        if (!$st) return '';
        $st->bind_param('i', $consultaId);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
        return trim((string)($r['esp'] ?? ''));
    }

    /**
     * Especialidades con las que se puede atender la consulta (las de su médico, principal primero) y la que tiene ahora.
     * @return array{medico_id:int,actual:string,opciones:array<int,array{especialidad:string,es_principal:bool}>}|null null si no existe la consulta
     */
    public static function opcionesConsulta(\mysqli $conn, int $consultaId): ?array {
        $st = $conn->prepare('SELECT c.medico_id FROM consultas c WHERE c.id = ? LIMIT 1');
        $st->bind_param('i', $consultaId);
        $st->execute();
        $c = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$c) return null;
        $medicoId = (int)$c['medico_id'];
        self::sembrar($conn);
        $lista = self::listarPorMedicos($conn, [$medicoId])[$medicoId] ?? [];
        $opciones = array_map(static fn($e) => ['especialidad' => $e['especialidad'], 'es_principal' => $e['es_principal']], $lista);
        return ['medico_id' => $medicoId, 'actual' => self::especialidadDeConsulta($conn, $consultaId), 'opciones' => $opciones];
    }

    /**
     * Fija la especialidad de la consulta. Debe ser una de las de su médico (se guarda con la escritura registrada en el médico);
     * vacío vuelve a la principal del médico.
     * @return array{ok:bool,error?:string,actual?:string}
     */
    public static function fijarEnConsulta(\mysqli $conn, int $consultaId, string $especialidad): array {
        $info = self::opcionesConsulta($conn, $consultaId);
        if ($info === null) return ['ok' => false, 'error' => 'Consulta no encontrada'];
        if (!self::asegurarColumnaConsulta($conn)) return ['ok' => false, 'error' => 'No se pudo preparar el registro de la especialidad'];
        $nombre = self::normalizarNombre($especialidad);
        $guardar = null;
        if ($nombre !== '') {
            foreach ($info['opciones'] as $o) {
                if (self::clave($o['especialidad']) === self::clave($nombre)) $guardar = $o['especialidad'];
            }
            if ($guardar === null) return ['ok' => false, 'error' => 'Esa especialidad no está registrada para el médico de esta consulta'];
        }
        $st = $conn->prepare('UPDATE consultas SET especialidad = ? WHERE id = ?');
        $st->bind_param('si', $guardar, $consultaId);
        $st->execute();
        $st->close();
        return ['ok' => true, 'actual' => self::especialidadDeConsulta($conn, $consultaId)];
    }

    public static function eliminarDeMedico(\mysqli $conn, int $medicoId): void {
        $conn->query('DELETE FROM medico_especialidades WHERE medico_id = ' . (int)$medicoId);
    }
}
