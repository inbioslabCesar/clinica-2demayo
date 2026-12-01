<?php
/**
 * Asistente de fusión de tarifas duplicadas por médico.
 *
 * Detecta servicios con la misma descripción y el mismo precio repetidos para varios médicos y los convierte en
 * UNA tarifa general + una regla de reparto por médico (medico_reglas_reparto). Las tarifas específicas no se
 * borran ni se desactivan: solo se OCULTAN de las listas de selección (columna tarifas.fusionada_en), de modo que
 * cotizaciones, cobros, paquetes y contratos antiguos que las buscan por id siguen funcionando igual.
 * Todo queda en tarifas_fusion_log y se puede deshacer.
 */
require_once __DIR__ . '/ReglaRepartoMedicoModule.php';

class FusionTarifasModule
{
    // Las consultas también se fusionan: el agendado expande la tarifa general en una entrada por médico (AgendarConsulta)
    // y los resolvedores del backend usan la tarifa visible o la general.
    private const TIPOS = ['consulta', 'ecografia', 'rayosx', 'procedimientos', 'operacion'];

    /** Columna que marca una tarifa como fusionada (oculta de las listas de selección). Idempotente y barata. */
    public static function ensureColumna($conn): void
    {
        static $hecho = false;
        if ($hecho) return;
        $r = $conn->query("SHOW COLUMNS FROM tarifas LIKE 'fusionada_en'");
        if ($r && $r->num_rows === 0) {
            $conn->query("ALTER TABLE tarifas ADD COLUMN fusionada_en INT NULL DEFAULT NULL, ADD INDEX idx_tarifas_fusionada_en (fusionada_en)");
        }
        $hecho = true;
    }

    public static function ensureColumnaPdo(PDO $pdo): void
    {
        static $hecho = false;
        if ($hecho) return;
        $existe = $pdo->query("SHOW COLUMNS FROM tarifas LIKE 'fusionada_en'")->fetch();
        if (!$existe) {
            $pdo->exec("ALTER TABLE tarifas ADD COLUMN fusionada_en INT NULL DEFAULT NULL, ADD INDEX idx_tarifas_fusionada_en (fusionada_en)");
        }
        $hecho = true;
    }

    public static function ensureLogTable($conn): void
    {
        self::ensureColumna($conn);
        $conn->query("CREATE TABLE IF NOT EXISTS tarifas_fusion_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            general_id INT NOT NULL,
            general_creada TINYINT(1) NOT NULL DEFAULT 0,
            tarifas_desactivadas TEXT NOT NULL,
            reglas_creadas TEXT NOT NULL,
            descripcion VARCHAR(255) NOT NULL DEFAULT '',
            usuario_id INT NOT NULL DEFAULT 0,
            usuario_nombre VARCHAR(150) NOT NULL DEFAULT '',
            deshecho_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    private static function normalizar(string $texto): string
    {
        $t = mb_strtolower(trim($texto), 'UTF-8');
        $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        return trim(preg_replace('/\s+/', ' ', $t));
    }

    /** Regla de reparto equivalente al reparto propio de una tarifa por médico (o null si no tenía). */
    public static function reglaDesdeTarifa(array $t, float $precio): array
    {
        $mm = (float)($t['monto_medico'] ?? 0);
        $mc = (float)($t['monto_clinica'] ?? 0);
        $pm = (float)($t['porcentaje_medico'] ?? 0);
        $adv = [];
        $regla = null;
        if ($mm > 0) {
            $regla = ['modo' => 'monto_fijo_medico', 'valor' => $mm];
            if ($mc > 0 && abs($mm + $mc - $precio) > 0.01) {
                $adv[] = 'Médico y clínica no suman el precio: la clínica recibirá la diferencia.';
            }
        } elseif ($mc > 0) {
            $regla = ['modo' => 'monto_fijo_clinica', 'valor' => $mc];
        } elseif ($pm > 0) {
            $regla = ['modo' => 'porcentaje_medico', 'valor' => $pm];
        }
        return ['regla' => $regla, 'advertencias' => $adv];
    }

    public static function listarGrupos($conn): array
    {
        self::ensureColumna($conn);
        ReglaRepartoMedicoModule::ensureTable($conn);
        $tipos = "'" . implode("','", array_merge(self::TIPOS, ['procedimiento'])) . "'";
        $res = $conn->query("SELECT t.id, t.servicio_tipo, t.descripcion, t.precio_particular, t.medico_id,
                t.porcentaje_medico, t.porcentaje_clinica, t.monto_medico, t.monto_clinica, m.nombre AS medico_nombre, m.apellido AS medico_apellido
            FROM tarifas t LEFT JOIN medicos m ON m.id = t.medico_id
            WHERE t.activo = 1 AND t.fusionada_en IS NULL AND t.servicio_tipo IN ($tipos) ORDER BY t.servicio_tipo, t.descripcion, t.id");
        $usos = [];
        $resUso = $conn->query("SELECT servicio_id, COUNT(*) AS n FROM cotizaciones_detalle WHERE servicio_id IS NOT NULL AND servicio_tipo IN ($tipos, 'procedimiento') GROUP BY servicio_id");
        while ($resUso && ($u = $resUso->fetch_assoc())) $usos[(int)$u['servicio_id']] = (int)$u['n'];

        $grupos = [];
        while ($res && ($t = $res->fetch_assoc())) {
            $tipo = $t['servicio_tipo'] === 'procedimiento' ? 'procedimientos' : $t['servicio_tipo'];
            $precio = round((float)$t['precio_particular'], 2);
            $key = $tipo . '|' . self::normalizar((string)$t['descripcion']) . '|' . number_format($precio, 2, '.', '');
            $t['id'] = (int)$t['id'];
            $t['medico_id'] = (int)($t['medico_id'] ?? 0);
            $t['usos'] = $usos[$t['id']] ?? 0;
            $grupos[$key]['servicio_tipo'] = $tipo;
            $grupos[$key]['descripcion'] = $grupos[$key]['descripcion'] ?? trim((string)$t['descripcion']);
            $grupos[$key]['precio'] = $precio;
            $grupos[$key]['tarifas'][] = $t;
        }

        $out = [];
        foreach ($grupos as $key => $g) {
            $especificas = array_filter($g['tarifas'], fn($t) => $t['medico_id'] > 0);
            if (count($g['tarifas']) < 2 || !$especificas) continue;

            $general = null;
            foreach ($g['tarifas'] as $t) if ($t['medico_id'] <= 0) { $general = $t; break; }

            $reglas = [];
            $vistos = [];
            foreach ($especificas as $t) {
                $info = self::reglaDesdeTarifa($t, $g['precio']);
                $adv = $info['advertencias'];
                $dup = isset($vistos[$t['medico_id']]);
                $vistos[$t['medico_id']] = true;
                if ($dup) $adv[] = 'El médico tiene otra tarifa igual en este grupo: se usa la primera.';
                $existe = false;
                if ($general) {
                    $st = $conn->prepare("SELECT 1 FROM medico_reglas_reparto WHERE medico_id = ? AND tarifa_id = ? AND servicio_tipo = '' AND activo = 1 LIMIT 1");
                    $st->bind_param('ii', $t['medico_id'], $general['id']);
                    $st->execute();
                    $existe = $st->get_result()->num_rows > 0;
                    $st->close();
                    if ($existe) $adv[] = 'Ya tiene una regla para esta tarifa general: no se sobrescribe.';
                }
                $reglas[] = [
                    'tarifa_id' => $t['id'],
                    'medico_id' => $t['medico_id'],
                    'medico' => trim(($t['medico_nombre'] ?? '') . ' ' . ($t['medico_apellido'] ?? '')),
                    'regla' => $info['regla'],
                    'existe' => $existe,
                    'duplicada' => $dup,
                    'advertencias' => $adv,
                    'usos' => $t['usos'],
                ];
            }

            $out[] = [
                'key' => $key,
                'servicio_tipo' => $g['servicio_tipo'],
                'descripcion' => $g['descripcion'],
                'precio' => $g['precio'],
                'general_id' => $general['id'] ?? 0,
                'ids' => array_map(fn($t) => $t['id'], $g['tarifas']),
                'reglas' => $reglas,
            ];
        }
        return $out;
    }

    public static function fusionar($conn, array $ids, int $usuarioId, string $usuarioNombre): array
    {
        self::ensureLogTable($conn);
        ReglaRepartoMedicoModule::ensureTable($conn);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($v) => $v > 0)));
        if (count($ids) < 2) return ['success' => false, 'error' => 'Selecciona un grupo de tarifas duplicadas'];

        // Se recalcula el grupo en el servidor: nunca se confía en lo que envía el navegador.
        $grupo = null;
        foreach (self::listarGrupos($conn) as $g) {
            if (!array_diff($ids, $g['ids']) && !array_diff($g['ids'], $ids)) { $grupo = $g; break; }
        }
        if (!$grupo) return ['success' => false, 'error' => 'El grupo cambió o ya no es fusionable. Actualiza la lista.'];

        $conn->begin_transaction();
        try {
            $generalId = (int)$grupo['general_id'];
            $generalCreada = 0;
            if ($generalId <= 0) {
                $primera = null;
                foreach ($grupo['reglas'] as $r) { $primera = $r['tarifa_id']; break; }
                $tipoDb = $grupo['servicio_tipo'];
                $stT = $conn->prepare('SELECT servicio_tipo, descripcion, precio_particular FROM tarifas WHERE id = ?');
                $stT->bind_param('i', $primera);
                $stT->execute();
                $base = $stT->get_result()->fetch_assoc();
                $stT->close();
                $stI = $conn->prepare('INSERT INTO tarifas (servicio_tipo, descripcion, precio_particular, precio_seguro, precio_convenio, medico_id, porcentaje_medico, porcentaje_clinica, monto_medico, monto_clinica) VALUES (?, ?, ?, 0, 0, NULL, 0, 0, 0, 0)');
                $descGeneral = trim((string)$base['descripcion']);
                $stI->bind_param('ssd', $base['servicio_tipo'], $descGeneral, $base['precio_particular']);
                $stI->execute();
                $generalId = (int)$stI->insert_id;
                $stI->close();
                $generalCreada = 1;
            }

            $reglasCreadas = [];
            $desactivadas = [];
            $vistos = [];
            foreach ($grupo['reglas'] as $r) {
                $desactivadas[] = (int)$r['tarifa_id'];
                if (isset($vistos[$r['medico_id']]) || $r['existe'] || !$r['regla']) continue;
                $vistos[$r['medico_id']] = true;
                $st = $conn->prepare("INSERT INTO medico_reglas_reparto (medico_id, tarifa_id, servicio_tipo, modo, valor, activo) VALUES (?, ?, '', ?, ?, 1)
                    ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
                $st->bind_param('iisd', $r['medico_id'], $generalId, $r['regla']['modo'], $r['regla']['valor']);
                $st->execute();
                $reglasCreadas[] = (int)$st->insert_id;
                $st->close();
            }

            if ($desactivadas) {
                $in = implode(',', array_map('intval', $desactivadas));
                $conn->query("UPDATE tarifas SET fusionada_en = $generalId WHERE id IN ($in)");
            }

            $stL = $conn->prepare('INSERT INTO tarifas_fusion_log (general_id, general_creada, tarifas_desactivadas, reglas_creadas, descripcion, usuario_id, usuario_nombre) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $jd = json_encode($desactivadas);
            $jr = json_encode($reglasCreadas);
            $desc = mb_substr($grupo['descripcion'], 0, 255);
            $nom = mb_substr($usuarioNombre, 0, 150);
            $stL->bind_param('iisssis', $generalId, $generalCreada, $jd, $jr, $desc, $usuarioId, $nom);
            $stL->execute();
            $stL->close();
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            return ['success' => false, 'error' => 'No se pudo fusionar: ' . $e->getMessage()];
        }

        return ['success' => true, 'general_id' => $generalId, 'general_creada' => (bool)$generalCreada, 'tarifas_desactivadas' => count($desactivadas), 'reglas_creadas' => count($reglasCreadas)];
    }

    public static function historial($conn, int $limite = 15): array
    {
        self::ensureLogTable($conn);
        $res = $conn->query("SELECT id, general_id, general_creada, descripcion, usuario_nombre, deshecho_at, created_at,
                JSON_LENGTH(tarifas_desactivadas) AS n_tarifas, JSON_LENGTH(reglas_creadas) AS n_reglas
            FROM tarifas_fusion_log ORDER BY id DESC LIMIT " . (int)$limite);
        $out = [];
        while ($res && ($r = $res->fetch_assoc())) $out[] = $r;
        return $out;
    }

    public static function deshacer($conn, int $logId): array
    {
        self::ensureLogTable($conn);
        $st = $conn->prepare('SELECT * FROM tarifas_fusion_log WHERE id = ? LIMIT 1');
        $st->bind_param('i', $logId);
        $st->execute();
        $log = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$log) return ['success' => false, 'error' => 'Fusión no encontrada'];
        if (!empty($log['deshecho_at'])) return ['success' => false, 'error' => 'Esta fusión ya fue deshecha'];

        $tarifas = array_map('intval', (array)json_decode((string)$log['tarifas_desactivadas'], true));
        $reglas = array_map('intval', (array)json_decode((string)$log['reglas_creadas'], true));
        $generalId = (int)$log['general_id'];

        // Si la tarifa general la creó esta fusión y ya se usó en cotizaciones, deshacer dejaría esos cobros sin sus reglas de reparto.
        $usos = 0;
        if ((int)$log['general_creada'] === 1) {
            $rUso = $conn->query("SELECT COUNT(*) AS n FROM cotizaciones_detalle WHERE servicio_id = $generalId AND servicio_tipo IN ('consulta','ecografia','rayosx','procedimiento','procedimientos','operacion')");
            $usos = $rUso ? (int)$rUso->fetch_assoc()['n'] : 0;
        }
        if ($usos > 0) {
            return ['success' => false, 'error' => "No se puede deshacer: la tarifa general ya se usó en $usos cotización(es). Ajusta las reglas de los médicos en su ficha."];
        }

        $conn->begin_transaction();
        try {
            if ($tarifas) $conn->query('UPDATE tarifas SET fusionada_en = NULL WHERE id IN (' . implode(',', $tarifas) . ')');
            if ($reglas) $conn->query('DELETE FROM medico_reglas_reparto WHERE id IN (' . implode(',', $reglas) . ')');
            if ((int)$log['general_creada'] === 1) {
                $conn->query("DELETE FROM medico_reglas_reparto WHERE tarifa_id = $generalId");
                $conn->query("DELETE FROM tarifas WHERE id = $generalId");
            }
            $conn->query("UPDATE tarifas_fusion_log SET deshecho_at = NOW() WHERE id = $logId");
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            return ['success' => false, 'error' => 'No se pudo deshacer: ' . $e->getMessage()];
        }
        return ['success' => true];
    }
}
