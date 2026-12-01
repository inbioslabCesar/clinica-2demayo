<?php
/**
 * Asistente de fusión de paquetes IDÉNTICOS que solo difieren en el médico.
 *
 * Dos paquetes son idénticos si coinciden: precio global, modo de precio, descuento adicional, monto fijo de clínica,
 * y todos sus componentes (tipo, descripción, precio de lista, cantidad, derivación y regla de honorario).
 * Si el precio o cualquier monto difiere, NO se tocan (cada médico puede tener condiciones distintas).
 *
 * La fusión deja un paquete (el de menor id) en el que los componentes de imagen/procedimiento cuyo médico variaba pasan
 * a "médico del paquete" (se elige al cotizar). Los demás paquetes se inactivan (no se borran: hay cotizaciones que los
 * referencian) y todo queda en paquetes_fusion_log para poder deshacerlo.
 *
 * Seguridad: un componente cuyo médico o tarifa varía solo se convierte si el honorario no depende de la tarifa propia de
 * un médico: o existe una tarifa general equivalente (se fusionaron antes las tarifas), o el honorario está escrito en el
 * paquete (monto fijo / porcentaje). Si no, el grupo se muestra bloqueado con el motivo.
 */
require_once __DIR__ . '/FusionTarifasModule.php';

class FusionPaquetesModule
{
    private const TIPOS_CLINICOS = ['consulta', 'operacion', 'ecografia', 'rayosx', 'procedimiento'];

    public static function ensureLogTable($conn): void
    {
        $conn->query("CREATE TABLE IF NOT EXISTS paquetes_fusion_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            superviviente_id BIGINT UNSIGNED NOT NULL,
            paquetes_inactivados TEXT NOT NULL,
            items_backup LONGTEXT NOT NULL,
            nombre_anterior VARCHAR(160) NOT NULL DEFAULT '',
            nombre_nuevo VARCHAR(160) NOT NULL DEFAULT '',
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

    private static function dec($v): string
    {
        return number_format((float)($v ?? 0), 2, '.', '');
    }

    /** Quita del final del nombre el médico ("... DR FREDDI", "... DRA. PILAR", "... - DR. LECCA"). */
    public static function nombreSinMedico(string $nombre): string
    {
        $limpio = preg_replace('/\s*[-–—]?\s*\bDRA?\b\.?\s+[\p{L} .]+$/iu', '', trim($nombre));
        $limpio = trim((string)$limpio, " \t-–—");
        return $limpio !== '' ? $limpio : trim($nombre);
    }

    private static function tipoItem(string $t): string
    {
        $t = strtolower(trim($t));
        return $t === 'procedimientos' ? 'procedimiento' : $t;
    }

    /** Firma de un componente: lo que tiene que coincidir. En imagen/procedimiento/consulta/operación no cuentan el médico ni la tarifa. */
    private static function firmaItem(array $it): string
    {
        $tipo = self::tipoItem((string)$it['source_type']);
        $clinico = in_array($tipo, self::TIPOS_CLINICOS, true);
        return implode('~', [
            $tipo,
            self::normalizar((string)$it['descripcion_snapshot']),
            self::dec($it['precio_lista_snapshot']),
            self::dec($it['cantidad']),
            (int)($it['es_derivado'] ?? 0),
            self::normalizar((string)($it['laboratorio_referencia'] ?? '')),
            (string)($it['tipo_derivacion'] ?? ''),
            self::dec($it['valor_derivacion'] ?? 0),
            (string)($it['modo_honorario'] ?? 'usar_configuracion_medico'),
            self::dec($it['monto_fijo_medico'] ?? 0),
            self::dec($it['porcentaje_medico'] ?? 0),
            $clinico ? '' : (int)($it['source_id'] ?? 0),
        ]);
    }

    private static function reglasItem($raw): array
    {
        if (is_array($raw)) return $raw;
        if (is_string($raw) && trim($raw) !== '') {
            $d = json_decode($raw, true);
            if (is_array($d)) return $d;
        }
        return [];
    }

    /** Tarifa general (sin médico) equivalente a un componente, si existe una sola. */
    private static function tarifaGeneralPara($conn, string $tipo, string $descripcion, float $precio): int
    {
        $tipos = $tipo === 'procedimiento' ? "'procedimiento','procedimientos'" : "'" . $conn->real_escape_string($tipo) . "'";
        $res = $conn->query("SELECT id, descripcion FROM tarifas WHERE activo = 1 AND fusionada_en IS NULL AND (medico_id IS NULL OR medico_id = 0)
            AND servicio_tipo IN ($tipos) AND ABS(precio_particular - " . (float)$precio . ") < 0.005");
        $ids = [];
        while ($res && ($t = $res->fetch_assoc())) {
            if (self::normalizar((string)$t['descripcion']) === self::normalizar($descripcion)) $ids[] = (int)$t['id'];
        }
        return count($ids) === 1 ? $ids[0] : 0;
    }

    public static function listarGrupos($conn): array
    {
        FusionTarifasModule::ensureColumna($conn);
        $paquetes = [];
        $res = $conn->query("SELECT * FROM paquetes_perfiles WHERE estado = 'activo' AND tipo = 'paquete' ORDER BY id");
        while ($res && ($p = $res->fetch_assoc())) $paquetes[(int)$p['id']] = $p;
        if (count($paquetes) < 2) return [];

        $items = [];
        $res = $conn->query("SELECT i.*, hr.modo_honorario, hr.monto_fijo_medico, hr.porcentaje_medico
            FROM paquetes_perfiles_items i
            LEFT JOIN paquetes_perfiles_items_honorario_reglas hr ON hr.paquete_item_id = i.id AND hr.activo = 1
            WHERE i.activo = 1 ORDER BY i.paquete_id, i.item_orden, i.id");
        while ($res && ($it = $res->fetch_assoc())) {
            if (isset($paquetes[(int)$it['paquete_id']])) $items[(int)$it['paquete_id']][] = $it;
        }

        $grupos = [];
        foreach ($paquetes as $id => $p) {
            $lista = $items[$id] ?? [];
            if (!$lista) continue;
            usort($lista, static function ($a, $b) {
                return strcmp(self::firmaItem($a), self::firmaItem($b)) ?: ((int)$a['item_orden'] <=> (int)$b['item_orden']);
            });
            $meta = json_decode((string)$p['meta'], true) ?: [];
            $firmas = array_map([self::class, 'firmaItem'], $lista);
            $clave = md5(json_encode([
                self::dec($p['precio_global_venta']), $p['modo_precio'], (int)$p['permite_descuento_adicional'], $p['moneda'] ?? '',
                $meta['reparto_campana']['monto_clinica_fijo'] ?? null, $p['vigencia_desde'] ?? null, $p['vigencia_hasta'] ?? null, $firmas,
            ]));
            $grupos[$clave][] = ['paquete' => $p, 'items' => $lista];
        }

        $medicosNombre = [];
        $r = $conn->query("SELECT id, TRIM(CONCAT(COALESCE(nombre,''), ' ', COALESCE(apellido,''))) AS n FROM medicos");
        while ($r && ($m = $r->fetch_assoc())) $medicosNombre[(int)$m['id']] = $m['n'];

        $out = [];
        foreach ($grupos as $clave => $miembros) {
            if (count($miembros) < 2) continue;
            $superviviente = $miembros[0]['paquete'];
            $nItems = count($miembros[0]['items']);
            $bloqueos = [];
            $aConvertir = [];
            for ($i = 0; $i < $nItems; $i++) {
                $medicos = [];
                $fuentes = [];
                foreach ($miembros as $m) {
                    $medicos[(int)($m['items'][$i]['medico_id'] ?? 0)] = true;
                    $fuentes[(int)($m['items'][$i]['source_id'] ?? 0)] = true;
                }
                $it0 = $miembros[0]['items'][$i];
                $tipo = self::tipoItem((string)$it0['source_type']);
                $varia = count($medicos) > 1 || count($fuentes) > 1;
                if (!$varia) continue;
                if (in_array($tipo, self::TIPOS_CLINICOS, true)) {
                    $generalId = self::tarifaGeneralPara($conn, $tipo, (string)$it0['descripcion_snapshot'], (float)$it0['precio_lista_snapshot']);
                    $explicito = in_array((string)($it0['modo_honorario'] ?? 'usar_configuracion_medico'), ['monto_fijo_medico_paquete', 'porcentaje_medico_paquete'], true);
                    if ($generalId <= 0 && !$explicito) {
                        $bloqueos[] = 'Primero fusiona las tarifas de "' . trim((string)$it0['descripcion_snapshot']) . '" (' . $tipo . '): hoy cada médico tiene su tarifa con su propio reparto y este paquete usa ese reparto.';
                    } else {
                        $aConvertir[] = [
                            'item_id' => (int)$it0['id'],
                            'descripcion' => trim((string)$it0['descripcion_snapshot']),
                            'tipo' => $tipo,
                            'tarifa_general_id' => $generalId,
                        ];
                    }
                } else {
                    $bloqueos[] = 'El componente "' . trim((string)$it0['descripcion_snapshot']) . '" difiere entre los paquetes.';
                }
            }
            $out[] = [
                'key' => $clave,
                'nombre_propuesto' => self::nombreSinMedico((string)$superviviente['nombre']),
                'precio' => (float)$superviviente['precio_global_venta'],
                'superviviente_id' => (int)$superviviente['id'],
                'ids' => array_map(static function ($m) { return (int)$m['paquete']['id']; }, $miembros),
                'paquetes' => array_map(static function ($m) use ($medicosNombre) {
                    $meds = [];
                    foreach ($m['items'] as $it) {
                        $mid = (int)($it['medico_id'] ?? 0);
                        if ($mid > 0) $meds[$mid] = $medicosNombre[$mid] ?? ('#' . $mid);
                    }
                    return ['id' => (int)$m['paquete']['id'], 'codigo' => $m['paquete']['codigo'], 'nombre' => $m['paquete']['nombre'], 'medicos' => array_values($meds)];
                }, $miembros),
                'componentes' => array_map(static function ($it) {
                    return trim((string)$it['descripcion_snapshot']) . ' (' . $it['source_type'] . ')';
                }, $miembros[0]['items']),
                'a_convertir' => $aConvertir,
                'fusionable' => count($bloqueos) === 0,
                'bloqueos' => array_values(array_unique($bloqueos)),
            ];
        }
        return $out;
    }

    public static function fusionar($conn, array $ids, string $nombre, int $usuarioId, string $usuarioNombre): array
    {
        self::ensureLogTable($conn);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function ($v) { return $v > 0; })));
        if (count($ids) < 2) return ['success' => false, 'error' => 'Selecciona un grupo de paquetes idénticos'];

        $grupo = null;
        foreach (self::listarGrupos($conn) as $g) {
            if (!array_diff($ids, $g['ids']) && !array_diff($g['ids'], $ids)) { $grupo = $g; break; }
        }
        if (!$grupo) return ['success' => false, 'error' => 'El grupo cambió o ya no es fusionable. Actualiza la lista.'];
        if (!$grupo['fusionable']) return ['success' => false, 'error' => 'Este grupo no se puede fusionar todavía: ' . implode(' ', $grupo['bloqueos'])];

        $nombre = trim($nombre) !== '' ? trim($nombre) : $grupo['nombre_propuesto'];
        $nombre = mb_substr($nombre, 0, 160);
        $superId = (int)$grupo['superviviente_id'];
        $otros = array_values(array_diff($grupo['ids'], [$superId]));

        $conn->begin_transaction();
        try {
            $st = $conn->prepare('SELECT nombre FROM paquetes_perfiles WHERE id = ?');
            $st->bind_param('i', $superId);
            $st->execute();
            $nombreAnterior = (string)($st->get_result()->fetch_assoc()['nombre'] ?? '');
            $st->close();

            $backup = [];
            foreach ($grupo['a_convertir'] as $conv) {
                $st = $conn->prepare('SELECT id, source_id, medico_id, reglas_json FROM paquetes_perfiles_items WHERE id = ?');
                $itemId = (int)$conv['item_id'];
                $st->bind_param('i', $itemId);
                $st->execute();
                $orig = $st->get_result()->fetch_assoc();
                $st->close();
                if (!$orig) continue;
                $backup[] = $orig;

                $reglas = self::reglasItem($orig['reglas_json']);
                $reglas['medico_modo'] = 'paquete';
                $json = json_encode($reglas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $nuevoSource = (int)$conv['tarifa_general_id'] > 0 ? (int)$conv['tarifa_general_id'] : (int)$orig['source_id'];
                $stU = $conn->prepare('UPDATE paquetes_perfiles_items SET medico_id = NULL, reglas_json = ?, source_id = ? WHERE id = ?');
                $stU->bind_param('sii', $json, $nuevoSource, $itemId);
                $stU->execute();
                $stU->close();
            }

            $stN = $conn->prepare('UPDATE paquetes_perfiles SET nombre = ?, updated_by = ? WHERE id = ?');
            $stN->bind_param('sii', $nombre, $usuarioId, $superId);
            $stN->execute();
            $stN->close();

            if ($otros) {
                $in = implode(',', array_map('intval', $otros));
                $conn->query("UPDATE paquetes_perfiles SET estado = 'inactivo', updated_by = " . (int)$usuarioId . " WHERE id IN ($in) AND estado = 'activo'");
            }

            $stL = $conn->prepare('INSERT INTO paquetes_fusion_log (superviviente_id, paquetes_inactivados, items_backup, nombre_anterior, nombre_nuevo, usuario_id, usuario_nombre) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $jOtros = json_encode($otros);
            $jBackup = json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $nom = mb_substr($usuarioNombre, 0, 150);
            $stL->bind_param('issssis', $superId, $jOtros, $jBackup, $nombreAnterior, $nombre, $usuarioId, $nom);
            $stL->execute();
            $stL->close();
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            return ['success' => false, 'error' => 'No se pudo fusionar: ' . $e->getMessage()];
        }

        return ['success' => true, 'superviviente_id' => $superId, 'paquetes_inactivados' => count($otros), 'componentes_convertidos' => count($grupo['a_convertir']), 'nombre' => $nombre];
    }

    public static function historial($conn, int $limite = 15): array
    {
        self::ensureLogTable($conn);
        $res = $conn->query("SELECT id, superviviente_id, nombre_nuevo, usuario_nombre, deshecho_at, created_at, JSON_LENGTH(paquetes_inactivados) AS n_inactivados
            FROM paquetes_fusion_log ORDER BY id DESC LIMIT " . (int)$limite);
        $out = [];
        while ($res && ($r = $res->fetch_assoc())) $out[] = $r;
        return $out;
    }

    public static function deshacer($conn, int $logId): array
    {
        self::ensureLogTable($conn);
        $st = $conn->prepare('SELECT * FROM paquetes_fusion_log WHERE id = ? LIMIT 1');
        $st->bind_param('i', $logId);
        $st->execute();
        $log = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$log) return ['success' => false, 'error' => 'Fusión no encontrada'];
        if (!empty($log['deshecho_at'])) return ['success' => false, 'error' => 'Esta fusión ya fue deshecha'];

        $otros = array_map('intval', (array)json_decode((string)$log['paquetes_inactivados'], true));
        $backup = (array)json_decode((string)$log['items_backup'], true);
        $superId = (int)$log['superviviente_id'];

        $conn->begin_transaction();
        try {
            foreach ($backup as $b) {
                $st = $conn->prepare('UPDATE paquetes_perfiles_items SET medico_id = ?, reglas_json = ?, source_id = ? WHERE id = ?');
                $medico = ($b['medico_id'] === null || $b['medico_id'] === '') ? null : (int)$b['medico_id'];
                $reglas = $b['reglas_json'];
                $source = ($b['source_id'] === null || $b['source_id'] === '') ? null : (int)$b['source_id'];
                $itemId = (int)$b['id'];
                $st->bind_param('isii', $medico, $reglas, $source, $itemId);
                $st->execute();
                $st->close();
            }
            $stN = $conn->prepare('UPDATE paquetes_perfiles SET nombre = ? WHERE id = ?');
            $nombreAnterior = (string)$log['nombre_anterior'];
            $stN->bind_param('si', $nombreAnterior, $superId);
            $stN->execute();
            $stN->close();
            if ($otros) {
                $conn->query("UPDATE paquetes_perfiles SET estado = 'activo' WHERE id IN (" . implode(',', $otros) . ") AND estado = 'inactivo'");
            }
            $conn->query("UPDATE paquetes_fusion_log SET deshecho_at = NOW() WHERE id = " . (int)$logId);
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            return ['success' => false, 'error' => 'No se pudo deshacer: ' . $e->getMessage()];
        }
        return ['success' => true];
    }
}
