<?php
// Contexto clínico transversal del paciente para la Historia Clínica:
//   - Alertas (signos vitales anormales, antecedentes/alergias de HC previas, laboratorio fuera de rango y alertas fijadas por el médico).
//   - Historial por categoría (laboratorio, imagenología, procedimientos) por paciente, sin depender de la consulta actual.
// Solo lectura salvo las alertas fijadas por el médico. No modifica ninguna tabla existente. Ver api_contexto_clinico.php.

require_once __DIR__ . '/LaboratorioReferencia.php';
require_once __DIR__ . '/LaboratorioResultadosDia.php';

class ContextoClinicoPaciente {
    public const POR_PAGINA = 10;
    public const MAX_POR_PAGINA = 30;
    public const SEVERIDADES = ['critica', 'alta', 'media', 'info'];
    public const TIPOS_ALERTA = ['alergia', 'enfermedad_cronica', 'medicacion', 'riesgo', 'otro'];

    // ---------------- Utilidades puras (con pruebas) ----------------

    /** Número desde texto clínico ("1,62", " 36.5 ", "134"). null si no hay número. */
    public static function numero($v): ?float {
        if ($v === null) return null;
        $s = str_replace(',', '.', trim((string)$v));
        if ($s === '' || !preg_match('/-?\d+(?:\.\d+)?/', $s, $m)) return null;
        return (float)$m[0];
    }

    /** Edad en años desde los datos del paciente (edad + unidad); null si se desconoce. */
    public static function edadEnAnios(?array $paciente): ?float {
        if (!$paciente) return null;
        $e = self::numero($paciente['edad'] ?? null);
        if ($e === null) return null;
        $u = strtolower(trim((string)($paciente['edad_unidad'] ?? 'años')));
        if (strpos($u, 'mes') === 0) return $e / 12;
        if (strpos($u, 'd') === 0) return $e / 365;
        return $e;
    }

    /**
     * Evalúa los signos vitales de un triaje. Umbrales de adulto (14 años o más o edad desconocida); en niños solo se evalúan
     * fiebre y saturación, porque los rangos de presión y frecuencia dependen de la edad.
     * @param array<string,mixed> $triaje datos del triaje (presion_arterial, frecuencia_cardiaca, ...)
     * @return array<int,array{codigo:string,titulo:string,detalle:string,severidad:string}>
     */
    public static function evaluarSignos(array $triaje, ?float $edadAnios = null): array {
        $out = [];
        $adulto = $edadAnios === null || $edadAnios >= 14;

        if ($adulto && preg_match('/(\d{2,3})\s*[\/\\\\]\s*(\d{2,3})/', (string)($triaje['presion_arterial'] ?? ''), $m)) {
            $sis = (int)$m[1]; $dia = (int)$m[2];
            $txt = "$sis/$dia mmHg";
            if ($sis >= 180 || $dia >= 120) $out[] = ['codigo' => 'pa_critica', 'titulo' => 'Presión muy elevada', 'detalle' => $txt, 'severidad' => 'critica'];
            elseif ($sis >= 140 || $dia >= 90) $out[] = ['codigo' => 'pa_alta', 'titulo' => 'Presión elevada', 'detalle' => $txt, 'severidad' => 'alta'];
            elseif ($sis < 90 || $dia < 60) $out[] = ['codigo' => 'pa_baja', 'titulo' => 'Presión baja', 'detalle' => $txt, 'severidad' => 'media'];
        }

        $fc = self::numero($triaje['frecuencia_cardiaca'] ?? null);
        if ($adulto && $fc !== null && $fc > 0) {
            if ($fc > 100) $out[] = ['codigo' => 'fc_alta', 'titulo' => 'Frecuencia cardíaca alta', 'detalle' => ((int)$fc) . ' lpm', 'severidad' => $fc > 130 ? 'alta' : 'media'];
            elseif ($fc < 50) $out[] = ['codigo' => 'fc_baja', 'titulo' => 'Frecuencia cardíaca baja', 'detalle' => ((int)$fc) . ' lpm', 'severidad' => 'media'];
        }

        $fr = self::numero($triaje['frecuencia_respiratoria'] ?? null);
        if ($adulto && $fr !== null && $fr > 24) {
            $out[] = ['codigo' => 'fr_alta', 'titulo' => 'Frecuencia respiratoria alta', 'detalle' => ((int)$fr) . ' rpm', 'severidad' => 'media'];
        }

        $t = self::numero($triaje['temperatura'] ?? null);
        if ($t !== null && $t > 30 && $t < 45) {
            if ($t >= 39.5) $out[] = ['codigo' => 'temp_alta', 'titulo' => 'Fiebre alta', 'detalle' => rtrim(rtrim(number_format($t, 1, '.', ''), '0'), '.') . ' °C', 'severidad' => 'alta'];
            elseif ($t >= 38) $out[] = ['codigo' => 'temp_fiebre', 'titulo' => 'Fiebre', 'detalle' => rtrim(rtrim(number_format($t, 1, '.', ''), '0'), '.') . ' °C', 'severidad' => 'media'];
            elseif ($t < 35) $out[] = ['codigo' => 'temp_baja', 'titulo' => 'Temperatura baja', 'detalle' => rtrim(rtrim(number_format($t, 1, '.', ''), '0'), '.') . ' °C', 'severidad' => 'media'];
        }

        $sat = self::numero($triaje['saturacion'] ?? null);
        if ($sat !== null && $sat > 0 && $sat <= 100) {
            if ($sat < 90) $out[] = ['codigo' => 'sat_critica', 'titulo' => 'Saturación muy baja', 'detalle' => ((int)$sat) . ' %', 'severidad' => 'critica'];
            elseif ($sat < 92) $out[] = ['codigo' => 'sat_baja', 'titulo' => 'Saturación baja', 'detalle' => ((int)$sat) . ' %', 'severidad' => 'alta'];
        }

        $peso = self::numero($triaje['peso'] ?? null);
        $talla = self::numero($triaje['talla'] ?? null);
        if ($adulto && $edadAnios !== null && $peso !== null && $talla !== null && $peso > 0 && $talla > 0) {
            $m = $talla <= 3 ? $talla : $talla / 100;
            if ($m >= 0.5) {
                $imc = $peso / ($m * $m);
                $txt = 'IMC ' . number_format($imc, 1, '.', '');
                if ($imc >= 35) $out[] = ['codigo' => 'imc_obesidad2', 'titulo' => 'Obesidad', 'detalle' => $txt, 'severidad' => 'media'];
                elseif ($imc >= 30) $out[] = ['codigo' => 'imc_obesidad', 'titulo' => 'Obesidad', 'detalle' => $txt, 'severidad' => 'info'];
                elseif ($imc > 0 && $imc < 18.5) $out[] = ['codigo' => 'imc_bajo', 'titulo' => 'Bajo peso', 'detalle' => $txt, 'severidad' => 'info'];
            }
        }
        return $out;
    }

    /** ¿El texto dice que NO hay (niega, ninguna, sin...)? */
    public static function esNegacion(string $texto): bool {
        $t = mb_strtolower(trim($texto), 'UTF-8');
        $t = preg_replace('/[\s\.\-_,;:]+$/u', '', $t);
        if ($t === '' || $t === '-' || $t === '--') return true;
        return (bool)preg_match('/^(no|ninguna?s?|ningun|niega|niegan|sin|nada|negativo|n\/?a|no refiere|no aplica|no presenta|no conocidas?|nkda|nka|ausente|s\/a)\b/u', $t)
            && !preg_match('/\b(y|pero|excepto|salvo)\b.*\b(alerg|a\s+\w{4,})/u', $t);
    }

    public const ENFERMEDADES = [
        ['hipertensión arterial', '/\b(hipertens\w*|hta)\b/u'],
        ['diabetes', '/\b(diabet\w*|dm\s?[12]|dm2|dmt2)\b/u'],
        ['asma', '/\basm\w+\b/u'],
        ['cardiopatía', '/\b(cardiopat\w*|insuficiencia cardi\w*|infarto|arritmia)\b/u'],
        ['enfermedad renal', '/\b(insuficiencia renal|enfermedad renal|erc|nefropat\w*)\b/u'],
        ['epilepsia', '/\b(epilep\w*|convulsion\w*)\b/u'],
        ['anticoagulación', '/\b(anticoagul\w*|warfarina|acenocumarol|rivaroxab\w*)\b/u'],
        ['embarazo de riesgo', '/\b(preeclampsia|eclampsia|diabetes gestacional)\b/u'],
    ];

    public const ROLES_CAMPO = ['alergia', 'antecedente', 'ignorar'];

    /** Rol que se le asigna a un campo de la HC por su NOMBRE cuando la clínica no lo configuró: 'alergia', 'antecedente' o ''. */
    public static function rolAutomatico(string $clave): string {
        $k = mb_strtolower($clave, 'UTF-8');
        if (preg_match('/alerg/u', $k)) return 'alergia';
        if (preg_match('/comorbilid|antecedente|patolog|enfermedad_?(previa|cronica)|cronic/u', $k) && !preg_match('/alerg|quirurg|familiar|ginec|obst|menstru/u', $k)) return 'antecedente';
        return '';
    }

    /**
     * Busca en los datos de una HC alergias y antecedentes relevantes. Las plantillas usan claves distintas
     * (alergias, antecedentes_alergicos, comorbilidades, antecedentes_personales...): se reconocen por el NOMBRE de la clave,
     * y cada clínica puede corregirlo con $mapa (clave => 'alergia' | 'antecedente' | 'ignorar').
     * @param array<string,mixed> $datos
     * @param array<string,string> $mapa
     * @return array<int,array{tipo:string,titulo:string,detalle:string,severidad:string,campo:string}>
     */
    public static function extraerDeHc(array $datos, array $mapa = []): array {
        $out = [];
        foreach ($datos as $clave => $valor) {
            if (!is_string($valor) || trim($valor) === '') continue;
            $rol = $mapa[(string)$clave] ?? self::rolAutomatico((string)$clave);
            if ($rol === '' || $rol === 'ignorar') continue;
            $texto = trim(preg_replace('/\s+/u', ' ', $valor));
            if ($rol === 'alergia') {
                if (self::esNegacion($texto)) continue;
                $out[] = ['tipo' => 'alergia', 'titulo' => 'Alergia', 'detalle' => mb_substr($texto, 0, 160, 'UTF-8'), 'severidad' => 'alta', 'campo' => (string)$clave];
            } elseif ($rol === 'antecedente') {
                $baja = mb_strtolower($texto, 'UTF-8');
                foreach (self::ENFERMEDADES as [$nombre, $regex]) {
                    if (!preg_match($regex, $baja, $m, PREG_OFFSET_CAPTURE)) continue;
                    // Descarta si justo antes dice "niega", "sin", "no" (ej. "niega HTA ni diabetes")
                    $antes = mb_strtolower(substr($baja, max(0, $m[0][1] - 40), min(40, $m[0][1])), 'UTF-8');
                    if (preg_match('/\b(niega|negativo|sin|no|ni|descarta|descartad\w+)\s+(\w+\s+){0,3}$/u', $antes)) continue;
                    $out[] = ['tipo' => 'enfermedad_cronica', 'titulo' => ucfirst($nombre), 'detalle' => mb_substr($texto, 0, 160, 'UTF-8'), 'severidad' => 'media', 'campo' => (string)$clave];
                }
            }
        }
        return $out;
    }

    // ---------------- Mapa de campos por clínica ----------------

    public static function asegurarTablaClaves(\mysqli $conn): bool {
        return (bool)$conn->query("CREATE TABLE IF NOT EXISTS contexto_clinico_claves (
            clave VARCHAR(80) NOT NULL,
            rol VARCHAR(20) NOT NULL,
            actualizado_por VARCHAR(150) NULL,
            actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (clave)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** @return array<string,string> clave => rol configurado por la clínica (vacío si no configuró nada) */
    public static function mapaClaves(\mysqli $conn): array {
        if (!self::asegurarTablaClaves($conn)) return [];
        $r = $conn->query('SELECT clave, rol FROM contexto_clinico_claves');
        $m = [];
        while ($r && ($f = $r->fetch_assoc())) {
            if (in_array($f['rol'], self::ROLES_CAMPO, true)) $m[$f['clave']] = $f['rol'];
        }
        return $m;
    }

    /**
     * Guarda la configuración de campos. Rol 'auto' (o vacío) vuelve al reconocimiento por nombre.
     * @param array<string,string> $cambios clave => rol
     * @return array{ok:bool,error?:string,guardados?:int}
     */
    public static function guardarMapaClaves(\mysqli $conn, array $actor, array $cambios): array {
        if (!self::asegurarTablaClaves($conn)) return ['ok' => false, 'error' => 'No se pudo preparar la configuración'];
        $nombre = mb_substr((string)$actor['nombre'], 0, 150, 'UTF-8');
        $n = 0;
        foreach ($cambios as $clave => $rol) {
            $clave = trim((string)$clave);
            if ($clave === '' || mb_strlen($clave, 'UTF-8') > 80 || !preg_match('/^[\p{L}\p{N}_\-]+$/u', $clave)) continue;
            $rol = trim((string)$rol);
            if ($rol === '' || $rol === 'auto') {
                $st = $conn->prepare('DELETE FROM contexto_clinico_claves WHERE clave = ?');
                $st->bind_param('s', $clave);
            } elseif (in_array($rol, self::ROLES_CAMPO, true)) {
                $st = $conn->prepare('INSERT INTO contexto_clinico_claves (clave, rol, actualizado_por) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE rol = VALUES(rol), actualizado_por = VALUES(actualizado_por)');
                $st->bind_param('sss', $clave, $rol, $nombre);
            } else {
                return ['ok' => false, 'error' => 'Rol no válido para el campo ' . $clave];
            }
            if (!$st || !$st->execute()) return ['ok' => false, 'error' => 'No se pudo guardar'];
            $st->close();
            $n++;
        }
        return ['ok' => true, 'guardados' => $n];
    }

    /**
     * Campos de texto de las plantillas de HC de la clínica, con el rol que hoy tienen (configurado o automático).
     * @return array<int,array{clave:string,etiqueta:string,automatico:string,rol:string}>
     */
    public static function camposDePlantillas(\mysqli $conn): array {
        $mapa = self::mapaClaves($conn);
        $campos = [];
        $r = @$conn->query('SELECT schema_json FROM hc_templates WHERE activo = 1');
        while ($r && ($f = $r->fetch_assoc())) {
            $j = self::json($f['schema_json']);
            foreach ((array)($j['sections'] ?? []) as $seccion => $cs) {
                if (!is_array($cs) || in_array($seccion, ['plan', 'tratamiento', 'receta'], true)) continue;
                foreach ($cs as $clave => $meta) {
                    if (!is_array($meta) || in_array($clave, ['tratamiento', 'receta', 'diagnosticos', 'template'], true)) continue;
                    $tipo = strtolower((string)($meta['type'] ?? 'textarea'));
                    if (!in_array($tipo, ['text', 'textarea'], true) || isset($campos[$clave])) continue;
                    $auto = self::rolAutomatico((string)$clave);
                    $campos[$clave] = [
                        'clave' => (string)$clave,
                        'etiqueta' => trim((string)($meta['label'] ?? '')) !== '' ? trim((string)$meta['label']) : (string)$clave,
                        'seccion' => (string)$seccion,
                        'automatico' => $auto,
                        'rol' => $mapa[$clave] ?? 'auto',
                    ];
                }
            }
        }
        $lista = array_values($campos);
        // Primero los que ya generan alertas o fueron configurados; luego el resto por nombre.
        usort($lista, static function ($a, $b) {
            $pa = ($a['rol'] !== 'auto' || $a['automatico'] !== '') ? 0 : 1;
            $pb = ($b['rol'] !== 'auto' || $b['automatico'] !== '') ? 0 : 1;
            return $pa <=> $pb ?: strcmp($a['etiqueta'], $b['etiqueta']);
        });
        return $lista;
    }

    /**
     * Interpreta un valor de referencia de laboratorio ("70 - 110", "< 200", ">= 40", "3,5-5,0") y dice si el valor está fuera de rango.
     * @return array{fuera:bool,sentido:string}|null null si no se puede interpretar (no se alerta)
     */
    public static function fueraDeRango($valor, string $referencia): ?array {
        $v = self::numero($valor);
        if ($v === null) return null;
        $ref = str_replace(',', '.', trim($referencia));
        if ($ref === '') return null;
        $n = '(-?\d+(?:\.\d+)?)';
        if (preg_match('/^' . $n . '\s*(?:-|–|a|hasta)\s*' . $n . '/u', $ref, $m)) {
            $lo = (float)$m[1]; $hi = (float)$m[2];
            if ($lo > $hi) return null;
            if ($v < $lo) return ['fuera' => true, 'sentido' => 'bajo'];
            if ($v > $hi) return ['fuera' => true, 'sentido' => 'alto'];
            return ['fuera' => false, 'sentido' => ''];
        }
        if (preg_match('/^(?:<|≤|<=|menor(?: que)?|hasta)\s*=?\s*' . $n . '/u', $ref, $m)) {
            $ok = (strpos($ref, '=') !== false || strpos($ref, '≤') !== false || stripos($ref, 'hasta') === 0) ? $v <= (float)$m[1] : $v < (float)$m[1];
            return $ok ? ['fuera' => false, 'sentido' => ''] : ['fuera' => true, 'sentido' => 'alto'];
        }
        if (preg_match('/^(?:>|≥|>=|mayor(?: que)?)\s*=?\s*' . $n . '/u', $ref, $m)) {
            $ok = (strpos($ref, '=') !== false || strpos($ref, '≥') !== false) ? $v >= (float)$m[1] : $v > (float)$m[1];
            return $ok ? ['fuera' => false, 'sentido' => ''] : ['fuera' => true, 'sentido' => 'bajo'];
        }
        return null;
    }

    /** Nombre del estudio de imagenología desde el texto de indicaciones ("Detalle #6105 - ECOGRAFIA | Orden creada..."). */
    public static function nombreEstudioImagen(string $indicaciones, string $tipo): string {
        if (preg_match('/^Detalle\s*#\d+\s*-\s*(.+?)(?:\s*\||$)/u', trim($indicaciones), $m) && trim($m[1]) !== '') return trim($m[1]);
        $t = trim($tipo);
        return $t !== '' ? mb_strtoupper(mb_substr($t, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($t, 1, null, 'UTF-8') : 'Estudio de imagen';
    }

    public static function paginar($pagina, $porPagina): array {
        $pg = max(1, (int)$pagina);
        $pp = (int)$porPagina;
        if ($pp <= 0) $pp = self::POR_PAGINA;
        $pp = min($pp, self::MAX_POR_PAGINA);
        return ['pagina' => $pg, 'por_pagina' => $pp, 'offset' => ($pg - 1) * $pp];
    }

    private static function json($j): array {
        if (!is_string($j) || trim($j) === '') return [];
        $d = json_decode($j, true);
        return is_array($d) ? $d : [];
    }

    private static function nombreMedico(?string $n, ?string $a): string {
        $s = trim(trim((string)$n) . ' ' . trim((string)$a));
        return $s;
    }

    private static function tablaExiste(\mysqli $conn, string $t): bool {
        $stmt = $conn->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
        if (!$stmt) return false;
        $stmt->bind_param('s', $t);
        $stmt->execute();
        $ok = (bool)$stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $ok;
    }

    private static function columnaExiste(\mysqli $conn, string $t, string $c): bool {
        $stmt = $conn->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
        if (!$stmt) return false;
        $stmt->bind_param('ss', $t, $c);
        $stmt->execute();
        $ok = (bool)$stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $ok;
    }

    // ---------------- Paciente ----------------

    public static function paciente(\mysqli $conn, int $pacienteId): ?array {
        $stmt = $conn->prepare('SELECT id, nombre, apellido, dni, sexo, edad, edad_unidad, fecha_nacimiento, creado_en FROM pacientes WHERE id = ? LIMIT 1');
        if (!$stmt) return null;
        $stmt->bind_param('i', $pacienteId);
        $stmt->execute();
        $p = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $p ?: null;
    }

    // ---------------- Alertas fijadas por el médico (tabla propia) ----------------

    public static function asegurarTablaAlertas(\mysqli $conn): bool {
        return (bool)$conn->query("CREATE TABLE IF NOT EXISTS paciente_alertas_clinicas (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            paciente_id INT NOT NULL,
            tipo VARCHAR(30) NOT NULL DEFAULT 'otro',
            severidad VARCHAR(10) NOT NULL DEFAULT 'media',
            texto VARCHAR(255) NOT NULL,
            consulta_id INT NULL,
            creado_por_medico_id INT NULL,
            creado_por_usuario_id INT NULL,
            creado_por_nombre VARCHAR(150) NULL,
            creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            vigente TINYINT(1) NOT NULL DEFAULT 1,
            resuelto_en DATETIME NULL,
            resuelto_por_nombre VARCHAR(150) NULL,
            PRIMARY KEY (id),
            KEY idx_pac_alertas (paciente_id, vigente)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** @return array<int,array<string,mixed>> */
    public static function alertasFijadas(\mysqli $conn, int $pacienteId): array {
        if (!self::asegurarTablaAlertas($conn)) return [];
        $stmt = $conn->prepare('SELECT id, tipo, severidad, texto, consulta_id, creado_por_nombre, creado_en FROM paciente_alertas_clinicas WHERE paciente_id = ? AND vigente = 1 ORDER BY FIELD(severidad, "critica", "alta", "media", "info"), id DESC LIMIT 50');
        if (!$stmt) return [];
        $stmt->bind_param('i', $pacienteId);
        $stmt->execute();
        $filas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return array_map(static fn($f) => [
            'id' => (int)$f['id'], 'tipo' => $f['tipo'], 'severidad' => $f['severidad'], 'texto' => $f['texto'],
            'consulta_id' => $f['consulta_id'] !== null ? (int)$f['consulta_id'] : null,
            'creado_por' => (string)($f['creado_por_nombre'] ?? ''), 'creado_en' => $f['creado_en'],
        ], $filas);
    }

    /** @return array{ok:bool,error?:string,id?:int} */
    public static function fijarAlerta(\mysqli $conn, array $actor, int $pacienteId, array $in): array {
        $texto = trim(preg_replace('/\s+/u', ' ', (string)($in['texto'] ?? '')));
        if (mb_strlen($texto, 'UTF-8') < 3) return ['ok' => false, 'error' => 'Escribe el texto de la alerta (mínimo 3 caracteres)'];
        $texto = mb_substr($texto, 0, 255, 'UTF-8');
        $tipo = in_array($in['tipo'] ?? '', self::TIPOS_ALERTA, true) ? $in['tipo'] : 'otro';
        $sev = in_array($in['severidad'] ?? '', self::SEVERIDADES, true) ? $in['severidad'] : 'media';
        $consultaId = (int)($in['consulta_id'] ?? 0) ?: null;
        if (!self::asegurarTablaAlertas($conn)) return ['ok' => false, 'error' => 'No se pudo preparar la tabla de alertas'];
        // Evita duplicados exactos vigentes
        $stmt = $conn->prepare('SELECT id FROM paciente_alertas_clinicas WHERE paciente_id = ? AND vigente = 1 AND LOWER(texto) = LOWER(?) LIMIT 1');
        $stmt->bind_param('is', $pacienteId, $texto);
        $stmt->execute();
        $ya = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($ya) return ['ok' => true, 'id' => (int)$ya['id']];
        $medicoId = $actor['medico_id'] > 0 ? (int)$actor['medico_id'] : null;
        $usuarioId = $actor['usuario_id'] > 0 ? (int)$actor['usuario_id'] : null;
        $nombre = mb_substr((string)$actor['nombre'], 0, 150, 'UTF-8');
        $stmt = $conn->prepare('INSERT INTO paciente_alertas_clinicas (paciente_id, tipo, severidad, texto, consulta_id, creado_por_medico_id, creado_por_usuario_id, creado_por_nombre) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        if (!$stmt) return ['ok' => false, 'error' => 'No se pudo guardar'];
        $stmt->bind_param('isssiiis', $pacienteId, $tipo, $sev, $texto, $consultaId, $medicoId, $usuarioId, $nombre);
        $ok = $stmt->execute();
        $id = (int)$stmt->insert_id;
        $stmt->close();
        return $ok ? ['ok' => true, 'id' => $id] : ['ok' => false, 'error' => 'No se pudo guardar'];
    }

    public static function resolverAlerta(\mysqli $conn, array $actor, int $alertaId, int $pacienteId): bool {
        if (!self::asegurarTablaAlertas($conn)) return false;
        $nombre = mb_substr((string)$actor['nombre'], 0, 150, 'UTF-8');
        $stmt = $conn->prepare('UPDATE paciente_alertas_clinicas SET vigente = 0, resuelto_en = NOW(), resuelto_por_nombre = ? WHERE id = ? AND paciente_id = ? AND vigente = 1');
        if (!$stmt) return false;
        $stmt->bind_param('sii', $nombre, $alertaId, $pacienteId);
        $stmt->execute();
        $n = $stmt->affected_rows;
        $stmt->close();
        return $n > 0;
    }

    // ---------------- Alertas automáticas ----------------

    /** Últimos triajes del paciente (más reciente primero) con la fecha de su consulta. */
    public static function triajesRecientes(\mysqli $conn, int $pacienteId, int $limite = 6): array {
        $stmt = $conn->prepare('SELECT t.consulta_id, t.datos, t.fecha_registro, c.fecha AS consulta_fecha
            FROM triaje t INNER JOIN consultas c ON c.id = t.consulta_id
            WHERE c.paciente_id = ? AND c.estado <> "cancelada"
            ORDER BY c.fecha DESC, c.id DESC, t.id DESC LIMIT ?');
        if (!$stmt) return [];
        $stmt->bind_param('ii', $pacienteId, $limite);
        $stmt->execute();
        $filas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $out = []; $vistos = [];
        foreach ($filas as $f) {
            if (isset($vistos[$f['consulta_id']])) continue; // un triaje por consulta
            $vistos[$f['consulta_id']] = true;
            $d = self::json($f['datos']);
            $out[] = ['consulta_id' => (int)$f['consulta_id'], 'fecha' => $f['consulta_fecha'], 'datos' => $d];
        }
        return $out;
    }

    // ---------------- Precarga de antecedentes en una consulta nueva ----------------

    /**
     * Concepto de antecedente que se precarga para un campo de la HC: 'alergias', 'quirurgicos', 'comorbilidades' o ''.
     * Se reconoce por el nombre de la clave (como en las alertas) y la clínica puede corregirlo con el mapa
     * (alergia -> alergias, antecedente -> comorbilidades, ignorar -> no se precarga). Familiares, ginecológicos y los
     * campos propios de la atención (motivo, enfermedad actual, examen físico...) nunca se precargan.
     * @param array<string,string> $mapa
     */
    public static function categoriaPrecarga(string $clave, array $mapa = []): string {
        $cfg = $mapa[$clave] ?? '';
        if ($cfg === 'ignorar') return '';
        if ($cfg === 'alergia') return 'alergias';
        if ($cfg === 'antecedente') return 'comorbilidades';
        $k = mb_strtolower($clave, 'UTF-8');
        if (preg_match('/familiar|ginec|obst|menstru|gesta|fur\b/u', $k)) return '';
        if (preg_match('/alerg/u', $k)) return 'alergias';
        if (preg_match('/quirurg/u', $k)) return 'quirurgicos';
        if (preg_match('/comorbilid|antecedentes?_?personales|patolog/u', $k)) return 'comorbilidades';
        return '';
    }

    /** ¿El texto de la alerta fijada ya está dentro del texto del campo? (sin distinguir mayúsculas ni el prefijo "Alergia:") */
    private static function textoYaIncluye(string $campo, string $alerta): bool {
        $limpia = trim(preg_replace('/^alergia\s*:\s*/iu', '', trim($alerta)));
        if ($limpia === '') return true;
        return mb_stripos($campo, $limpia, 0, 'UTF-8') !== false;
    }

    /**
     * Valores sugeridos para los campos de antecedentes de una consulta nueva.
     * Por cada campo de la plantilla actual: el último valor no vacío de ese concepto en las HC previas del paciente
     * (no de la consulta actual) y, en alergias y comorbilidades, las alertas fijadas vigentes que el texto aún no incluya.
     * @param array<int,string> $claves claves de los campos de texto de la plantilla actual
     * @return array<string,array{texto:string,fecha:?string,origen:string}> solo los campos con algo que sugerir
     */
    public static function precarga(\mysqli $conn, int $pacienteId, int $consultaActualId, array $claves): array {
        $mapa = self::mapaClaves($conn);
        $objetivo = [];
        foreach ($claves as $c) {
            $c = (string)$c;
            if (!preg_match('/^[A-Za-z0-9_\-]{1,80}$/', $c)) continue;
            $cat = self::categoriaPrecarga($c, $mapa);
            if ($cat !== '') $objetivo[$c] = $cat;
        }
        if (!$objetivo) return [];

        $stmt = $conn->prepare('SELECT h.datos, c.fecha, c.id AS consulta_id FROM historia_clinica h INNER JOIN consultas c ON c.id = h.consulta_id
            WHERE c.paciente_id = ? AND c.id <> ? ORDER BY c.fecha DESC, c.hora DESC, h.id DESC LIMIT 25');
        if (!$stmt) return [];
        $stmt->bind_param('ii', $pacienteId, $consultaActualId);
        $stmt->execute();
        $hcs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $hcs = array_map(static fn($h) => ['datos' => self::json($h['datos']), 'fecha' => $h['fecha']], $hcs);

        $fijadas = self::alertasFijadas($conn, $pacienteId);
        $out = [];
        foreach ($objetivo as $clave => $cat) {
            $texto = ''; $fecha = null; $origen = '';
            foreach ($hcs as $h) {
                // Primero la misma clave; si no, otro campo del mismo concepto (otra plantilla / otra especialidad).
                $candidatas = array_merge([$clave], array_keys($h['datos']));
                foreach ($candidatas as $k) {
                    $v = $h['datos'][$k] ?? null;
                    if (!is_string($v) || trim($v) === '' || trim($v) === '-') continue;
                    if (self::categoriaPrecarga((string)$k, $mapa) !== $cat) continue;
                    $texto = trim($v); $fecha = $h['fecha']; $origen = 'hc';
                    break 2;
                }
            }
            $tipoAlerta = $cat === 'alergias' ? 'alergia' : ($cat === 'comorbilidades' ? 'enfermedad_cronica' : '');
            if ($tipoAlerta !== '') {
                $extras = [];
                foreach ($fijadas as $a) {
                    if ($a['tipo'] !== $tipoAlerta) continue;
                    $t = trim(preg_replace('/^alergia\s*:\s*/iu', '', (string)$a['texto']));
                    if ($t !== '' && !self::textoYaIncluye($texto, (string)$a['texto'])) $extras[] = $t;
                    $fechaAlerta = substr((string)$a['creado_en'], 0, 10);
                    if ($fecha === null && $t !== '') $fecha = $fechaAlerta;
                }
                if ($extras) {
                    // "Niega" junto a una alergia fijada sería contradictorio: manda lo fijado.
                    $texto = ($texto === '' || self::esNegacion($texto)) ? implode('; ', $extras) : $texto . '; ' . implode('; ', $extras);
                    if ($origen === '') $origen = 'alertas';
                }
            }
            if (trim($texto) !== '') {
                $out[$clave] = ['texto' => mb_substr($texto, 0, 2000, 'UTF-8'), 'fecha' => $fecha ? substr((string)$fecha, 0, 10) : null, 'origen' => $origen ?: 'hc'];
            }
        }
        return $out;
    }

    /** Antecedentes y alergias detectados en las HC del paciente (la más reciente de cada campo gana). */
    public static function antecedentesDeHc(\mysqli $conn, int $pacienteId, int $limite = 8, ?array $mapa = null): array {
        $mapa = $mapa ?? self::mapaClaves($conn);
        $stmt = $conn->prepare('SELECT h.datos, h.consulta_id, c.fecha FROM historia_clinica h INNER JOIN consultas c ON c.id = h.consulta_id
            WHERE c.paciente_id = ? ORDER BY c.fecha DESC, h.id DESC LIMIT ?');
        if (!$stmt) return [];
        $stmt->bind_param('ii', $pacienteId, $limite);
        $stmt->execute();
        $filas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $porTitulo = [];
        foreach ($filas as $f) {
            foreach (self::extraerDeHc(self::json($f['datos']), $mapa) as $a) {
                $clave = $a['tipo'] . '|' . mb_strtolower($a['titulo'], 'UTF-8') . ($a['tipo'] === 'alergia' ? '|' . mb_strtolower($a['detalle'], 'UTF-8') : '');
                if (isset($porTitulo[$clave])) continue;
                $a['fecha'] = $f['fecha'];
                $a['consulta_id'] = (int)$f['consulta_id'];
                $porTitulo[$clave] = $a;
            }
        }
        return array_values($porTitulo);
    }

    /** Parámetros de laboratorio fuera de rango en los últimos meses (el más reciente de cada parámetro). */
    public static function laboratorioFueraDeRango(\mysqli $conn, int $pacienteId, int $dias = 180, int $maxOrdenes = 6, ?array $paciente = null): array {
        $paciente = $paciente ?? (self::paciente($conn, $pacienteId) ?? []);
        $desde = date('Y-m-d H:i:s', strtotime("-$dias days"));
        $stmt = $conn->prepare('SELECT o.id, o.examenes, o.fecha FROM ordenes_laboratorio o LEFT JOIN consultas c ON c.id = o.consulta_id
            WHERE IFNULL(o.paciente_id, c.paciente_id) = ? AND LOWER(COALESCE(o.estado, "")) <> "cancelada" AND o.fecha >= ?
            ORDER BY o.fecha DESC, o.id DESC LIMIT ?');
        if (!$stmt) return [];
        $stmt->bind_param('isi', $pacienteId, $desde, $maxOrdenes);
        $stmt->execute();
        $ordenes = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $out = []; $vistos = [];
        foreach ($ordenes as $o) {
            $resultados = self::resultadosDeOrden($conn, (int)$o['id']);
            if (!$resultados) continue;
            foreach (SeguimientoClinico::resultadosLaboratorio(self::json($o['examenes']), $resultados, LaboratorioReferencia::resolutorParaPaciente($paciente, (string)$o['fecha'])) as $ex) {
                foreach ($ex['parametros'] as $p) {
                    $k = mb_strtolower($p['nombre'], 'UTF-8');
                    if (isset($vistos[$k])) continue;
                    $vistos[$k] = true;
                    $r = self::fueraDeRango($p['valor'], $p['referencia']);
                    if ($r && $r['fuera']) {
                        $out[] = [
                            'titulo' => $p['nombre'] . ($r['sentido'] === 'alto' ? ' alto' : ' bajo'),
                            'detalle' => trim($p['valor'] . ' ' . $p['unidad']) . ' (ref. ' . $p['referencia'] . ')',
                            'severidad' => 'media', 'fecha' => $o['fecha'], 'orden_id' => (int)$o['id'],
                        ];
                    }
                }
            }
        }
        return array_slice($out, 0, 12);
    }

    /**
     * Todos los resultados de laboratorio del paciente en un día (fecha de la orden): cada examen con TODOS sus parámetros,
     * la referencia aplicable por sexo y edad, el estado de cada uno y los resultados de texto. Pensado para abrirse al pedirlo
     * (no va en la lista).
     * @return array<string,mixed>|null null si la fecha no es válida
     */
    public static function laboratorioDelDia(\mysqli $conn, int $pacienteId, string $fecha): ?array {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || strtotime($fecha) === false) return null;
        $paciente = self::paciente($conn, $pacienteId) ?? [];
        $stmt = $conn->prepare("SELECT o.id, o.examenes, o.fecha, o.estado, o.consulta_id, m.nombre AS med_nombre, m.apellido AS med_apellido
            FROM ordenes_laboratorio o LEFT JOIN consultas c ON c.id = o.consulta_id LEFT JOIN medicos m ON m.id = c.medico_id
            WHERE IFNULL(o.paciente_id, c.paciente_id) = ? AND DATE(o.fecha) = ? AND LOWER(COALESCE(o.estado, '')) <> 'cancelada'
            ORDER BY o.fecha ASC, o.id ASC LIMIT 40");
        if (!$stmt) return null;
        $stmt->bind_param('is', $pacienteId, $fecha);
        $stmt->execute();
        $ordenes = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $salida = [];
        $tot = ['examenes' => 0, 'parametros' => 0, 'fuera_de_rango' => 0, 'sin_referencia' => 0, 'sin_validar' => 0, 'pendientes' => 0];
        foreach ($ordenes as $o) {
            $resultados = self::resultadosDeOrden($conn, (int)$o['id']);
            $examenes = [];
            foreach (self::json($o['examenes']) as $ex) {
                if (!is_array($ex)) continue;
                $e = LaboratorioResultadosDia::examen($ex, $resultados, $paciente, (string)$o['fecha']);
                $examenes[] = $e;
                $tot['examenes']++;
                $tot['parametros'] += $e['total_con_resultado'];
                $tot['fuera_de_rango'] += $e['fuera_de_rango'];
                $tot['sin_referencia'] += $e['sin_referencia'];
                $tot['sin_validar'] += $e['sin_validar'];
                if ($e['estado'] === 'sin_resultados') $tot['pendientes']++;
            }
            $firmado = '';
            $fechaResultado = null;
            $st = $conn->prepare('SELECT r.fecha, u.nombre FROM resultados_laboratorio r LEFT JOIN usuarios u ON u.id = r.firmado_por_usuario_id WHERE r.orden_id = ? ORDER BY r.id DESC LIMIT 1');
            if ($st) {
                $oid = (int)$o['id'];
                $st->bind_param('i', $oid);
                $st->execute();
                $r = $st->get_result()->fetch_assoc();
                $st->close();
                if ($r) { $fechaResultado = $r['fecha']; $firmado = trim((string)($r['nombre'] ?? '')); }
            }
            $salida[] = [
                'orden_id' => (int)$o['id'],
                'fecha' => $o['fecha'],
                'estado' => (string)$o['estado'],
                'consulta_id' => $o['consulta_id'] !== null ? (int)$o['consulta_id'] : null,
                'solicito' => self::nombreMedico($o['med_nombre'], $o['med_apellido']),
                'firmado_por' => $firmado,
                'fecha_resultado' => $fechaResultado,
                'examenes' => $examenes,
            ];
        }
        return ['fecha' => $fecha, 'ordenes' => $salida, 'resumen' => $tot];
    }

    private static function resultadosDeOrden(\mysqli $conn, int $ordenId): array {
        $stmt = $conn->prepare('SELECT resultados FROM resultados_laboratorio WHERE orden_id = ? ORDER BY id');
        if (!$stmt) return [];
        $stmt->bind_param('i', $ordenId);
        $stmt->execute();
        $filas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $res = [];
        foreach ($filas as $f) $res = array_merge($res, self::json($f['resultados']));
        return $res;
    }

    /**
     * Resumen para la HC: alertas (fijadas + automáticas), signos recientes y conteos por categoría.
     * @return array<string,mixed>
     */
    public static function resumen(\mysqli $conn, int $pacienteId): array {
        $paciente = self::paciente($conn, $pacienteId);
        $edad = self::edadEnAnios($paciente);

        $triajes = self::triajesRecientes($conn, $pacienteId, 6);
        $signosAlertas = [];
        if ($triajes) {
            foreach (self::evaluarSignos($triajes[0]['datos'], $edad) as $a) {
                $a['origen'] = 'signos'; $a['fecha'] = $triajes[0]['fecha']; $a['consulta_id'] = $triajes[0]['consulta_id'];
                $signosAlertas[] = $a;
            }
        }
        $antecedentes = array_map(static fn($a) => $a + ['origen' => 'hc'], self::antecedentesDeHc($conn, $pacienteId));
        $laboratorio = array_map(static fn($a) => $a + ['origen' => 'laboratorio'], self::laboratorioFueraDeRango($conn, $pacienteId, 180, 6, $paciente ?? []));

        $tendencia = [];
        foreach (array_reverse($triajes) as $t) {
            $d = $t['datos'];
            $pa = (string)($d['presion_arterial'] ?? '');
            $sis = null; $dia = null;
            if (preg_match('/(\d{2,3})\s*[\/\\\\]\s*(\d{2,3})/', $pa, $m)) { $sis = (int)$m[1]; $dia = (int)$m[2]; }
            $tendencia[] = [
                'fecha' => $t['fecha'], 'consulta_id' => $t['consulta_id'],
                'presion_arterial' => $pa, 'sistolica' => $sis, 'diastolica' => $dia,
                'frecuencia_cardiaca' => self::numero($d['frecuencia_cardiaca'] ?? null),
                'temperatura' => self::numero($d['temperatura'] ?? null),
                'saturacion' => self::numero($d['saturacion'] ?? null),
                'peso' => self::numero($d['peso'] ?? null),
            ];
        }

        return [
            'paciente' => $paciente ? ['id' => (int)$paciente['id'], 'edad_anios' => $edad !== null ? round($edad, 1) : null, 'sexo' => (string)($paciente['sexo'] ?? '')] : null,
            'fijadas' => self::alertasFijadas($conn, $pacienteId),
            'signos' => $signosAlertas,
            'antecedentes' => $antecedentes,
            'laboratorio' => $laboratorio,
            'claves_mapa' => self::mapaClaves($conn),
            'tendencia_signos' => $tendencia,
            'categorias' => self::categoriasDisponibles($conn),
        ];
    }

    // ---------------- Historial por categoría (extensible) ----------------

    /** Categorías disponibles: se agregan aquí (con su proveedor) hospitalización, cirugías, etc. */
    public static function categoriasDisponibles(\mysqli $conn): array {
        $cats = [];
        if (self::tablaExiste($conn, 'ordenes_laboratorio')) $cats[] = ['clave' => 'laboratorio', 'etiqueta' => 'Laboratorio'];
        if (self::tablaExiste($conn, 'ordenes_imagen')) $cats[] = ['clave' => 'imagenologia', 'etiqueta' => 'Imagenología'];
        if (self::tablaExiste($conn, 'cotizaciones_detalle')) $cats[] = ['clave' => 'procedimientos', 'etiqueta' => 'Procedimientos'];
        return $cats;
    }

    /** @return array{total:int,pagina:int,por_pagina:int,items:array<int,array<string,mixed>>}|null null si la categoría no existe */
    public static function historial(\mysqli $conn, int $pacienteId, string $categoria, $pagina, $porPagina): ?array {
        $pg = self::paginar($pagina, $porPagina);
        switch ($categoria) {
            case 'laboratorio': return self::historialLaboratorio($conn, $pacienteId, $pg);
            case 'imagenologia': return self::historialImagen($conn, $pacienteId, $pg);
            case 'procedimientos': return self::historialProcedimientos($conn, $pacienteId, $pg);
        }
        return null;
    }

    private static function historialLaboratorio(\mysqli $conn, int $pacienteId, array $pg): array {
        $paciente = self::paciente($conn, $pacienteId) ?? [];
        $base = 'FROM ordenes_laboratorio o LEFT JOIN consultas c ON c.id = o.consulta_id
                 WHERE IFNULL(o.paciente_id, c.paciente_id) = ? AND LOWER(COALESCE(o.estado, "")) <> "cancelada"';
        $stmt = $conn->prepare("SELECT COUNT(*) n $base");
        $stmt->bind_param('i', $pacienteId);
        $stmt->execute();
        $total = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
        $stmt->close();

        $stmt = $conn->prepare("SELECT o.id, o.examenes, o.fecha, o.estado, o.consulta_id, c.medico_id,
                m.nombre AS med_nombre, m.apellido AS med_apellido
            FROM ordenes_laboratorio o LEFT JOIN consultas c ON c.id = o.consulta_id LEFT JOIN medicos m ON m.id = c.medico_id
            WHERE IFNULL(o.paciente_id, c.paciente_id) = ? AND LOWER(COALESCE(o.estado, '')) <> 'cancelada'
            ORDER BY o.fecha DESC, o.id DESC LIMIT ? OFFSET ?");
        $stmt->bind_param('iii', $pacienteId, $pg['por_pagina'], $pg['offset']);
        $stmt->execute();
        $filas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $items = [];
        foreach ($filas as $o) {
            $examenes = self::json($o['examenes']);
            $nombres = array_values(array_filter(array_map(static fn($e) => is_array($e) ? trim((string)($e['nombre'] ?? '')) : '', $examenes)));
            $resultados = self::resultadosDeOrden($conn, (int)$o['id']);
            $conResultado = 0; $anormales = []; $sinReferencia = 0;
            if ($resultados) {
                foreach (SeguimientoClinico::resultadosLaboratorio($examenes, $resultados, LaboratorioReferencia::resolutorParaPaciente($paciente, (string)$o['fecha'])) as $ex) {
                    foreach ($ex['parametros'] as $p) {
                        $conResultado++;
                        $r = self::fueraDeRango($p['valor'], $p['referencia']);
                        // Valor numérico sin referencia aplicable (p. ej. paciente sin edad y rangos distintos): no se afirma que esté en rango.
                        if ($r === null && $p['referencia'] === '' && LaboratorioReferencia::numero($p['valor']) !== null && !empty($p['referencias'])) $sinReferencia++;
                        if ($r && $r['fuera']) $anormales[] = $p['nombre'] . ' ' . trim($p['valor'] . ' ' . $p['unidad']) . ($r['sentido'] === 'alto' ? ' ↑' : ' ↓');
                    }
                }
            }
            $items[] = [
                'id' => (int)$o['id'],
                'categoria' => 'laboratorio',
                'titulo' => $nombres ? implode(', ', array_slice($nombres, 0, 3)) . (count($nombres) > 3 ? ' +' . (count($nombres) - 3) : '') : 'Orden de laboratorio',
                'fecha' => $o['fecha'],
                'dia' => substr((string)$o['fecha'], 0, 10),
                'estado' => (string)$o['estado'],
                'consulta_id' => $o['consulta_id'] !== null ? (int)$o['consulta_id'] : null,
                'solicito' => self::nombreMedico($o['med_nombre'], $o['med_apellido']),
                'realizo' => '',
                'resumen' => $conResultado > 0 ? ($conResultado . ' parámetros' . ($anormales ? ', ' . count($anormales) . ' fuera de rango' : ($sinReferencia > 0 ? ', ninguno fuera de rango' : ', todos en rango')) . ($sinReferencia > 0 ? ' (' . $sinReferencia . ' sin referencia determinada)' : '')) : 'Sin resultados registrados',
                'destacados' => array_slice($anormales, 0, 6),
                'tiene_resultado' => $conResultado > 0,
            ];
        }
        return $pg + ['total' => $total, 'items' => $items];
    }

    private static function historialImagen(\mysqli $conn, int $pacienteId, array $pg): array {
        $stmt = $conn->prepare('SELECT COUNT(*) n FROM ordenes_imagen o WHERE o.paciente_id = ? AND LOWER(COALESCE(o.estado, "")) <> "cancelado" AND LOWER(COALESCE(o.estado, "")) <> "cancelada"');
        $stmt->bind_param('i', $pacienteId);
        $stmt->execute();
        $total = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
        $stmt->close();

        $stmt = $conn->prepare("SELECT o.id, o.tipo, o.indicaciones, o.estado, o.fecha, o.consulta_id, o.medico_id AS orden_medico_id,
                ms.nombre AS sol_nombre, ms.apellido AS sol_apellido,
                inf.id AS informe_id, inf.estado AS informe_estado, inf.titulo AS informe_titulo, inf.medico_id AS informe_medico_id,
                mr.nombre AS rea_nombre, mr.apellido AS rea_apellido, mo.nombre AS ord_nombre, mo.apellido AS ord_apellido
            FROM ordenes_imagen o
            LEFT JOIN consultas c ON c.id = o.consulta_id
            LEFT JOIN medicos ms ON ms.id = c.medico_id
            LEFT JOIN imagenologia_informes inf ON inf.id = (SELECT MAX(i2.id) FROM imagenologia_informes i2 WHERE i2.orden_imagen_id = o.id AND i2.estado <> 'archivado')
            LEFT JOIN medicos mr ON mr.id = inf.medico_id
            LEFT JOIN medicos mo ON mo.id = o.medico_id
            WHERE o.paciente_id = ? AND LOWER(COALESCE(o.estado, '')) NOT IN ('cancelado', 'cancelada')
            ORDER BY o.fecha DESC, o.id DESC LIMIT ? OFFSET ?");
        $stmt->bind_param('iii', $pacienteId, $pg['por_pagina'], $pg['offset']);
        $stmt->execute();
        $filas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $items = [];
        foreach ($filas as $o) {
            $realizo = self::nombreMedico($o['rea_nombre'], $o['rea_apellido']);
            if ($realizo === '') $realizo = self::nombreMedico($o['ord_nombre'], $o['ord_apellido']);
            $tieneInforme = $o['informe_id'] !== null && in_array(strtolower((string)$o['informe_estado']), ['completado', 'firmado', 'finalizado', 'borrador'], true);
            $items[] = [
                'id' => (int)$o['id'],
                'categoria' => 'imagenologia',
                'titulo' => self::nombreEstudioImagen((string)$o['indicaciones'], (string)$o['tipo']),
                'fecha' => $o['fecha'],
                'estado' => (string)$o['estado'],
                'consulta_id' => $o['consulta_id'] !== null ? (int)$o['consulta_id'] : null,
                'solicito' => self::nombreMedico($o['sol_nombre'], $o['sol_apellido']),
                'realizo' => $realizo,
                'resumen' => $o['informe_id'] !== null ? ('Informe ' . strtolower((string)$o['informe_estado'])) : 'Sin informe',
                'destacados' => [],
                'informe_id' => $o['informe_id'] !== null ? (int)$o['informe_id'] : null,
                'tiene_resultado' => $tieneInforme,
            ];
        }
        return $pg + ['total' => $total, 'items' => $items];
    }

    /** Estados de un informe de imagenologia que ya puede leer otro medico (los borradores siguen siendo del autor). */
    public const INFORME_ESTADOS_LEIBLES = ['completado', 'firmado', 'finalizado'];

    /**
     * Informe de imagenologia emitido, en solo lectura: titulo, quien lo realizo, secciones legibles y ruta del PDF emitido.
     * null si no existe, no es de ese paciente o aun esta en borrador. No genera ni cambia nada.
     * @return array<string,mixed>|null
     */
    public static function informeImagenLegible(\mysqli $conn, int $pacienteId, int $informeId): ?array {
        $st = $conn->prepare("SELECT ii.id, ii.titulo, ii.estado, ii.contenido_json, ii.plantilla_json, ii.pdf_path, ii.fecha_redaccion, ii.created_at,
                oi.fecha AS orden_fecha, mi.nombre AS mn, mi.apellido AS ma, mo.nombre AS on_, mo.apellido AS oa
            FROM imagenologia_informes ii INNER JOIN ordenes_imagen oi ON oi.id = ii.orden_imagen_id
            LEFT JOIN medicos mi ON mi.id = ii.medico_id LEFT JOIN medicos mo ON mo.id = oi.medico_id
            WHERE ii.id = ? AND oi.paciente_id = ? LIMIT 1");
        $st->bind_param('ii', $informeId, $pacienteId);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$r || !in_array(strtolower((string)$r['estado']), self::INFORME_ESTADOS_LEIBLES, true)) return null;

        require_once __DIR__ . '/ImagenologiaCamposModule.php';
        $contenido = json_decode((string)$r['contenido_json'], true);
        $plantilla = json_decode((string)$r['plantilla_json'], true);
        $contenido = is_array($contenido) ? $contenido : [];
        $secciones = [];
        $defs = is_array($plantilla) ? ($plantilla['estructura_json']['sections'] ?? $plantilla['sections'] ?? []) : [];
        foreach (is_array($defs) ? $defs : [] as $sec) {
            $sid = (string)($sec['id'] ?? '');
            $vals = is_array($contenido[$sid] ?? null) ? $contenido[$sid] : [];
            $campos = [];
            foreach ((array)($sec['campos'] ?? []) as $campo) {
                if (!is_array($campo)) continue;
                $texto = trim(img_campos_texto_legible($campo, $vals[(string)($campo['id'] ?? '')] ?? ''));
                if ($texto !== '') $campos[] = ['label' => trim((string)($campo['label'] ?? '')), 'texto' => $texto];
            }
            if ($campos) $secciones[] = ['titulo' => empty($sec['sin_titulo']) ? trim((string)($sec['nombre'] ?? '')) : '', 'campos' => $campos];
        }
        $realizo = self::nombreMedico($r['mn'], $r['ma']);
        if ($realizo === '') $realizo = self::nombreMedico($r['on_'], $r['oa']);

        // El PDF solo se entrega si esta dentro de la carpeta de informes (nada de rutas arbitrarias).
        $pdfRel = '';
        $ruta = trim((string)($r['pdf_path'] ?? ''));
        if ($ruta !== '') {
            $base = realpath(dirname(__DIR__) . '/uploads/informes_imagenologia');
            $real = realpath(dirname(__DIR__) . '/' . ltrim($ruta, '/\\'));
            if ($base !== false && $real !== false && strpos($real, $base . DIRECTORY_SEPARATOR) === 0 && is_file($real)) $pdfRel = $real;
        }
        return [
            'informe_id' => (int)$r['id'],
            'titulo' => (string)$r['titulo'],
            'estado' => (string)$r['estado'],
            'fecha' => $r['fecha_redaccion'] ?: ($r['orden_fecha'] ?: $r['created_at']),
            'realizo' => $realizo,
            'secciones' => $secciones,
            'tiene_pdf' => $pdfRel !== '',
            '_pdf_ruta' => $pdfRel,
        ];
    }

    private static function historialProcedimientos(\mysqli $conn, int $pacienteId, array $pg): array {
        $conPa = self::tablaExiste($conn, 'procedimientos_atenciones');
        $filtroItem = self::columnaExiste($conn, 'cotizaciones_detalle', 'estado_item') ? " AND cd.estado_item <> 'eliminado'" : '';
        $where = "FROM cotizaciones_detalle cd
                  INNER JOIN cotizaciones ct ON ct.id = cd.cotizacion_id
                  WHERE ct.paciente_id = ? AND LOWER(TRIM(cd.servicio_tipo)) IN ('procedimiento', 'procedimientos')
                    AND LOWER(TRIM(ct.estado)) NOT IN ('anulado', 'anulada'){$filtroItem}";
        $stmt = $conn->prepare("SELECT COUNT(*) n $where");
        $stmt->bind_param('i', $pacienteId);
        $stmt->execute();
        $total = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
        $stmt->close();

        $joinPa = $conPa ? 'LEFT JOIN procedimientos_atenciones pa ON pa.cotizacion_detalle_id = cd.id' : '';
        $colsPa = $conPa ? 'pa.estado AS pa_estado, pa.atendido_en, pa.observacion' : 'NULL AS pa_estado, NULL AS atendido_en, NULL AS observacion';
        $stmt = $conn->prepare("SELECT cd.id, cd.descripcion, cd.consulta_id, cd.medico_id, ct.fecha AS cot_fecha, ct.estado AS cot_estado, $colsPa,
                mr.nombre AS rea_nombre, mr.apellido AS rea_apellido, ms.nombre AS sol_nombre, ms.apellido AS sol_apellido
            FROM cotizaciones_detalle cd
            INNER JOIN cotizaciones ct ON ct.id = cd.cotizacion_id
            $joinPa
            LEFT JOIN medicos mr ON mr.id = cd.medico_id
            LEFT JOIN consultas c ON c.id = cd.consulta_id
            LEFT JOIN medicos ms ON ms.id = c.medico_id
            WHERE ct.paciente_id = ? AND LOWER(TRIM(cd.servicio_tipo)) IN ('procedimiento', 'procedimientos')
              AND LOWER(TRIM(ct.estado)) NOT IN ('anulado', 'anulada'){$filtroItem}
            ORDER BY COALESCE(" . ($conPa ? 'pa.atendido_en, ' : '') . "ct.fecha) DESC, cd.id DESC LIMIT ? OFFSET ?");
        $stmt->bind_param('iii', $pacienteId, $pg['por_pagina'], $pg['offset']);
        $stmt->execute();
        $filas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $items = [];
        foreach ($filas as $r) {
            $atendido = strtolower((string)($r['pa_estado'] ?? '')) === 'atendido';
            $items[] = [
                'id' => (int)$r['id'],
                'categoria' => 'procedimientos',
                'titulo' => trim((string)$r['descripcion']) !== '' ? trim((string)$r['descripcion']) : 'Procedimiento',
                'fecha' => $r['atendido_en'] ?: $r['cot_fecha'],
                'estado' => $atendido ? 'atendido' : 'pendiente',
                'consulta_id' => $r['consulta_id'] !== null ? (int)$r['consulta_id'] : null,
                'solicito' => self::nombreMedico($r['sol_nombre'], $r['sol_apellido']),
                'realizo' => self::nombreMedico($r['rea_nombre'], $r['rea_apellido']),
                'resumen' => $atendido ? 'Realizado' : 'Pendiente de realizar',
                'destacados' => (isset($r['observacion']) && trim((string)$r['observacion']) !== '') ? [mb_substr(trim((string)$r['observacion']), 0, 200, 'UTF-8')] : [],
                'tiene_resultado' => false,
            ];
        }
        return $pg + ['total' => $total, 'items' => $items];
    }
}
