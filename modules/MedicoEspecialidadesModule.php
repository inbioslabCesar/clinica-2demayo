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

    /** ¿Existe la columna tarifas.especialidad? */
    public static function columnaTarifaExiste(\mysqli $conn, bool $recalcular = false): bool {
        static $existe = null;
        if ($existe === null || $recalcular) {
            $r = $conn->query("SHOW COLUMNS FROM tarifas LIKE 'especialidad'");
            $existe = (bool)($r && $r->num_rows > 0);
        }
        return $existe;
    }

    /** Crea tarifas.especialidad (opcional) y, junto con ella, consultas.especialidad. */
    public static function asegurarColumnaTarifa(\mysqli $conn): bool {
        if (!self::columnaTarifaExiste($conn)) {
            $cols = "ADD COLUMN especialidad VARCHAR(100) CHARACTER SET utf8mb4 NULL, ADD COLUMN especialidad_clave VARCHAR(100) CHARACTER SET utf8mb4 NULL";
            foreach (["ALTER TABLE tarifas $cols, ALGORITHM=INSTANT", "ALTER TABLE tarifas $cols"] as $sql) {
                try { $conn->query($sql); } catch (\Throwable $e) { continue; }
                if (self::columnaTarifaExiste($conn, true)) break;
            }
        }
        self::asegurarColumnaConsulta($conn);
        return self::columnaTarifaExiste($conn, true);
    }

    /**
     * Fragmento SQL de la especialidad con la que se atiende una consulta, en este orden:
     *   1) la fijada en la consulta (consultas.especialidad);
     *   2) la de la tarifa de consulta con la que se cotizó (tarifas.especialidad), siempre que el médico la tenga;
     *   3) la principal del médico.
     * Si faltan las columnas devuelve lo que corresponda, de modo que nada cambia hasta que se usen.
     * @param bool $conTarifa false = omite el paso 2 (para consultas masivas donde no hace falta y sería más lento)
     */
    public static function sqlEspecialidadConsulta(\mysqli $conn, string $alias = 'c', string $aliasMedico = 'm', bool $conTarifa = true): string {
        $partes = [];
        if (self::columnaConsultaExiste($conn)) $partes[] = "NULLIF(TRIM($alias.especialidad), '')";
        if ($conTarifa && self::columnaTarifaExiste($conn)) {
            // Se compara por clave (sin tildes ni mayúsculas) con collation explícita: tarifas y médicos pueden tener collations distintas.
            $partes[] = "(SELECT mex.especialidad FROM cotizaciones_detalle cdx
                INNER JOIN tarifas t ON t.id = cdx.servicio_id
                INNER JOIN medico_especialidades mex ON mex.medico_id = $alias.medico_id AND mex.activo = 1
                    AND mex.especialidad_clave COLLATE utf8mb4_unicode_ci = t.especialidad_clave COLLATE utf8mb4_unicode_ci
                WHERE cdx.consulta_id = $alias.id AND LOWER(TRIM(cdx.servicio_tipo)) = 'consulta' AND COALESCE(cdx.estado_item, 'activo') <> 'eliminado'
                  AND TRIM(COALESCE(t.especialidad_clave, '')) <> ''
                ORDER BY cdx.id DESC LIMIT 1)";
        }
        $partes[] = "$aliasMedico.especialidad";
        $partes[] = "''";
        return 'COALESCE(' . implode(', ', $partes) . ')';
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

    // ---------------- Especialidad de la tarifa de consulta (fase 3) ----------------

    /** Nombre (tal como lo tiene el médico) si el médico tiene esa especialidad; null si no. */
    public static function especialidadDelMedico(\mysqli $conn, int $medicoId, string $especialidad): ?string {
        $clave = self::clave($especialidad);
        if ($clave === '' || $medicoId <= 0) return null;
        self::sembrar($conn);
        foreach (self::listarPorMedicos($conn, [$medicoId])[$medicoId] ?? [] as $e) {
            if (self::clave($e['especialidad']) === $clave) return $e['especialidad'];
        }
        return null;
    }

    /**
     * Valida la especialidad de una tarifa. Solo cuenta en tarifas de consulta; vacío = sin especialidad (rige la principal del médico).
     * Con médico fijo debe ser una de las suyas; en una tarifa general, una del catálogo de la clínica.
     * Con $agregarAlMedico (pedido explícito de la pantalla), una especialidad de la clínica que el médico aún no tiene se le agrega.
     * @return array{ok:bool,error?:string,valor:?string,agregada_al_medico?:bool}
     */
    public static function validarEspecialidadTarifa(\mysqli $conn, string $servicioTipo, ?int $medicoId, $especialidad, bool $agregarAlMedico = false): array {
        $nombre = self::normalizarNombre($especialidad);
        if ($nombre === '' || strtolower(trim($servicioTipo)) !== 'consulta') return ['ok' => true, 'valor' => null];
        if ($medicoId !== null && $medicoId > 0) {
            $propia = self::especialidadDelMedico($conn, $medicoId, $nombre);
            if ($propia !== null) return ['ok' => true, 'valor' => $propia];
            if (!$agregarAlMedico) {
                return ['ok' => false, 'error' => 'El médico de esta tarifa no tiene la especialidad "' . $nombre . '"', 'valor' => null];
            }
            // Pedido explícito de la pantalla: la especialidad (de la clínica) se agrega al médico y la consulta queda con ella.
            $delCatalogo = null;
            foreach (self::catalogo($conn) as $c) {
                if (self::clave($c) === self::clave($nombre)) $delCatalogo = $c;
            }
            if ($delCatalogo === null) {
                return ['ok' => false, 'error' => 'La especialidad "' . $nombre . '" no existe en la clínica: regístrala primero en un médico', 'valor' => null];
            }
            $r = self::agregar($conn, $medicoId, $delCatalogo, null);
            return $r['ok'] ? ['ok' => true, 'valor' => $delCatalogo, 'agregada_al_medico' => true]
                            : ['ok' => false, 'error' => $r['error'] ?? 'No se pudo agregar la especialidad al médico', 'valor' => null];
        }
        self::sembrar($conn);
        foreach (self::catalogo($conn) as $c) {
            if (self::clave($c) === self::clave($nombre)) return ['ok' => true, 'valor' => $c];
        }
        return ['ok' => false, 'error' => 'La especialidad "' . $nombre . '" no existe en la clínica: regístrala primero en un médico', 'valor' => null];
    }

    /** Guarda (o quita, con null) la especialidad de una tarifa. Sin columna y sin valor no hace nada. */
    public static function guardarEspecialidadTarifa(\mysqli $conn, int $tarifaId, ?string $valor): bool {
        if ($valor !== null && !self::asegurarColumnaTarifa($conn)) return false;
        if (!self::columnaTarifaExiste($conn)) return true;
        $clave = $valor !== null ? self::clave($valor) : null;
        $st = $conn->prepare('UPDATE tarifas SET especialidad = ?, especialidad_clave = ? WHERE id = ?');
        $st->bind_param('ssi', $valor, $clave, $tarifaId);
        $ok = $st->execute();
        $st->close();
        return $ok;
    }

    /** Especialidad de una tarifa ('' si no tiene o si la columna aún no existe). */
    public static function especialidadDeTarifa(\mysqli $conn, int $tarifaId): string {
        if ($tarifaId <= 0 || !self::columnaTarifaExiste($conn)) return '';
        $st = $conn->prepare('SELECT especialidad FROM tarifas WHERE id = ? LIMIT 1');
        $st->bind_param('i', $tarifaId);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
        return trim((string)($r['especialidad'] ?? ''));
    }

    /**
     * Un control (próxima cita de la HC) continúa con la especialidad de la consulta que lo originó, si el médico es el mismo y la tiene.
     * No hace nada si la columna aún no existe o la nueva consulta ya tiene especialidad.
     */
    public static function copiarEspecialidadAControl(\mysqli $conn, int $consultaOrigenId, int $consultaNuevaId): void {
        if ($consultaOrigenId <= 0 || $consultaNuevaId <= 0 || !self::columnaConsultaExiste($conn)) return;
        $esp = self::especialidadDeConsulta($conn, $consultaOrigenId);
        if ($esp === '') return;
        $st = $conn->prepare('SELECT medico_id, especialidad FROM consultas WHERE id = ? LIMIT 1');
        $st->bind_param('i', $consultaNuevaId);
        $st->execute();
        $nueva = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$nueva || trim((string)($nueva['especialidad'] ?? '')) !== '') return;
        $propia = self::especialidadDelMedico($conn, (int)$nueva['medico_id'], $esp);
        if ($propia === null) return;
        $st = $conn->prepare('UPDATE consultas SET especialidad = ? WHERE id = ?');
        $st->bind_param('si', $propia, $consultaNuevaId);
        $st->execute();
        $st->close();
    }

    /**
     * Tarifa de consulta que ya tiene la cotización para esa consulta, si sigue siendo válida para el médico (activa, de consulta,
     * propia del médico o general). Un médico puede tener varias consultas con precios distintos (p. ej. Medicina General y
     * Ginecología): al reprogramar o cambiar datos de la cita NO se debe cambiar a otra consulta del mismo médico.
     * @return array{id:int|string,descripcion:string,precio_particular:float|string}|null
     */
    public static function tarifaConsultaDelDetalle(\mysqli $conn, int $cotizacionId, int $consultaId, int $medicoId): ?array {
        if ($cotizacionId <= 0 || $consultaId <= 0 || $medicoId <= 0) return null;
        $filtroEstado = '';
        $r = $conn->query("SHOW COLUMNS FROM cotizaciones_detalle LIKE 'estado_item'");
        if ($r && $r->num_rows > 0) $filtroEstado = " AND cd.estado_item <> 'eliminado'";
        $fusion = '';
        $r = $conn->query("SHOW COLUMNS FROM tarifas LIKE 'fusionada_en'");
        if ($r && $r->num_rows > 0) $fusion = ' AND t.fusionada_en IS NULL';
        $st = $conn->prepare("SELECT t.id, t.descripcion, t.precio_particular FROM cotizaciones_detalle cd
            INNER JOIN tarifas t ON t.id = cd.servicio_id
            WHERE cd.cotizacion_id = ? AND cd.consulta_id = ? AND LOWER(TRIM(cd.servicio_tipo)) = 'consulta'{$filtroEstado}
              AND t.servicio_tipo = 'consulta' AND t.activo = 1{$fusion}
              AND (t.medico_id = ? OR t.medico_id IS NULL OR t.medico_id = 0)
            ORDER BY cd.id DESC LIMIT 1");
        if (!$st) return null;
        $st->bind_param('iii', $cotizacionId, $consultaId, $medicoId);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        return $row ?: null;
    }

    // ---------------- Documentos: especialidad y R.N.E. de la consulta (fase 4) ----------------

    private static function tablaEspecialidadesExiste(\mysqli $conn): bool {
        static $existe = null;
        if ($existe === null) {
            $r = $conn->query("SHOW TABLES LIKE 'medico_especialidades'");
            $existe = (bool)($r && $r->num_rows > 0);
        }
        return $existe;
    }

    /**
     * Perfil con el que se firma lo que sale de una consulta: la especialidad de esa consulta y el R.N.E. DE ESA especialidad.
     * Solo existe para médicos con varias especialidades (para el resto nada cambia: sigue valiendo medicos.especialidad / medicos.rne).
     * @param array<int,array{id:int,especialidad:string,rne:string,es_principal:bool}> $especialidadesDelMedico
     * @return array{especialidad:string,rne:string}|null
     */
    public static function perfilDeConsulta(\mysqli $conn, int $consultaId, array $especialidadesDelMedico): ?array {
        if ($consultaId <= 0 || count($especialidadesDelMedico) < 2) return null;
        $actual = self::especialidadDeConsulta($conn, $consultaId);
        $clave = self::clave($actual);
        foreach ($especialidadesDelMedico as $e) {
            if (self::clave($e['especialidad']) === $clave) return ['especialidad' => $e['especialidad'], 'rne' => (string)$e['rne']];
        }
        return null;
    }

    /**
     * Ajusta filas de consultas (con medico_id, medico_especialidad, medico_rne) para que los documentos impresos muestren la
     * especialidad y el R.N.E. de la consulta cuando el médico tiene varias. Agrega 'especialidad_consulta'. Sin efecto en lo demás.
     * @param array<int,array<string,mixed>> $rows
     */
    public static function aplicarPerfilConsultas(\mysqli $conn, array &$rows): void {
        if (!$rows || !self::tablaEspecialidadesExiste($conn)) return;
        $lista = self::listarPorMedicos($conn, array_map(static fn($r) => (int)($r['medico_id'] ?? 0), $rows));
        foreach ($rows as &$r) {
            $perfil = self::perfilDeConsulta($conn, (int)($r['id'] ?? 0), $lista[(int)($r['medico_id'] ?? 0)] ?? []);
            if ($perfil === null) continue;
            $r['especialidad_consulta'] = $perfil['especialidad'];
            $r['medico_especialidad'] = $perfil['especialidad'];
            $r['medico_rne'] = $perfil['rne'];
        }
        unset($r);
    }

    /** Perfil para un informe firmado por $medicoId sobre la consulta $consultaId (solo si esa consulta es de ese médico). */
    public static function perfilParaInforme(\mysqli $conn, int $consultaId, int $medicoId): ?array {
        if ($consultaId <= 0 || $medicoId <= 0 || !self::tablaEspecialidadesExiste($conn)) return null;
        $st = $conn->prepare('SELECT medico_id FROM consultas WHERE id = ? LIMIT 1');
        $st->bind_param('i', $consultaId);
        $st->execute();
        $c = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$c || (int)$c['medico_id'] !== $medicoId) return null;
        return self::perfilDeConsulta($conn, $consultaId, self::listarPorMedicos($conn, [$medicoId])[$medicoId] ?? []);
    }

    public static function eliminarDeMedico(\mysqli $conn, int $medicoId): void {
        $conn->query('DELETE FROM medico_especialidades WHERE medico_id = ' . (int)$medicoId);
    }
}
