<?php
// Laboratorio del paciente hospitalizado: los pedidos del médico (una orden por pedido, con cama, prioridad y diagnóstico presuntivo) se ven en
// el panel del laboratorista con el número de cama; aquí se listan por hospitalización, con la toma de muestra y los resultados.
// Las órdenes se crean en api_ordenes_laboratorio.php (acción solicitar_hospitalizacion), que reutiliza la cotización normal de laboratorio.

final class HospitalizacionLaboratorio {
    public static function asegurarEsquema(\mysqli $conn): bool {
        try {
            $cols = [
                'hospitalizacion_id' => 'INT DEFAULT NULL', 'prioridad' => 'VARCHAR(10) DEFAULT NULL', 'diagnostico_presuntivo' => 'VARCHAR(255) DEFAULT NULL',
                'solicitante_nombre' => 'VARCHAR(120) DEFAULT NULL', 'solicitante_colegiatura' => 'VARCHAR(40) DEFAULT NULL',
            ];
            foreach ($cols as $col => $def) {
                $r = $conn->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ordenes_laboratorio' AND COLUMN_NAME = '$col'");
                if ($r && $r->num_rows === 0) { $conn->query("ALTER TABLE ordenes_laboratorio ADD COLUMN $col $def"); }
            }
            return true;
        } catch (\Throwable $e) {
            error_log('HospitalizacionLaboratorio::asegurarEsquema ' . $e->getMessage());
            return false;
        }
    }

    /** Nombres de los exámenes de una orden (del JSON guardado en la orden). @return string[] */
    public static function nombresExamenes($json): array {
        $d = json_decode((string)$json, true);
        $n = [];
        foreach (is_array($d) ? $d : [] as $e) {
            $nom = is_array($e) ? trim((string)($e['nombre'] ?? $e['descripcion'] ?? '')) : '';
            if ($nom !== '') { $n[] = $nom; }
        }
        return $n;
    }

    /** Órdenes de laboratorio de una hospitalización, la más reciente primero. */
    public static function ordenes(\mysqli $conn, int $hospId): array {
        $res = $conn->query("SELECT o.id, o.fecha, o.estado, o.prioridad, o.diagnostico_presuntivo, o.solicitante_nombre, o.solicitante_colegiatura, o.muestra_tomada_en, o.examenes, o.cotizacion_id,
                    ct.numero_comprobante, ct.estado AS cot_estado, COALESCE(ct.saldo_pendiente, 0) AS cot_saldo,
                    (SELECT COUNT(*) FROM resultados_laboratorio r WHERE r.orden_id = o.id) AS n_res
                FROM ordenes_laboratorio o LEFT JOIN cotizaciones ct ON ct.id = o.cotizacion_id
                WHERE o.hospitalizacion_id = $hospId ORDER BY o.id DESC LIMIT 100");
        $l = [];
        while ($r = $res->fetch_assoc()) {
            $l[] = [
                'id' => (int)$r['id'], 'fecha' => $r['fecha'], 'estado' => $r['estado'], 'prioridad' => $r['prioridad'] ?: 'rutina',
                'diagnostico_presuntivo' => (string)$r['diagnostico_presuntivo'], 'solicitante' => trim((string)$r['solicitante_nombre'] . ((string)$r['solicitante_colegiatura'] !== '' ? ' · ' . $r['solicitante_colegiatura'] : '')),
                'muestra_tomada_en' => $r['muestra_tomada_en'], 'examenes' => self::nombresExamenes($r['examenes']),
                'cotizacion' => $r['numero_comprobante'] ? ['id' => (int)$r['cotizacion_id'], 'numero' => $r['numero_comprobante'], 'estado' => $r['cot_estado'], 'saldo' => round((float)$r['cot_saldo'], 2)] : null,
                'tiene_resultados' => (int)$r['n_res'] > 0,
            ];
        }
        return $l;
    }

    /** Muestras por tomar: órdenes pendientes sin hora de muestra (para avisar a enfermería en el tablero). */
    public static function muestrasPendientes(\mysqli $conn, int $hospId): int {
        return (int)$conn->query("SELECT COUNT(*) n FROM ordenes_laboratorio WHERE hospitalizacion_id = $hospId AND LOWER(COALESCE(estado, 'pendiente')) = 'pendiente' AND muestra_tomada_en IS NULL")->fetch_assoc()['n'];
    }

    /**
     * Resultados de una orden, legibles: por examen, cada parámetro (nombre, valor, unidad) tomado del detalle guardado en la orden.
     * Solo de órdenes de esa hospitalización. @return array<int,array{examen:string,parametros:array}>
     */
    public static function resultados(\mysqli $conn, int $hospId, int $ordenId): array {
        $o = $conn->query("SELECT id, examenes FROM ordenes_laboratorio WHERE id = $ordenId AND hospitalizacion_id = $hospId")->fetch_assoc();
        if (!$o) { throw new InvalidArgumentException('La orden no existe en esta hospitalización'); }
        $r = $conn->query("SELECT resultados FROM resultados_laboratorio WHERE orden_id = $ordenId ORDER BY id DESC LIMIT 1")->fetch_assoc();
        $valores = $r ? (json_decode((string)$r['resultados'], true) ?: []) : [];
        $examenes = json_decode((string)$o['examenes'], true);
        $salida = [];
        foreach (is_array($examenes) ? $examenes : [] as $e) {
            if (!is_array($e)) { continue; }
            $id = (int)($e['id'] ?? 0);
            $refs = $e['snapshot_json']['valores_referenciales'] ?? $e['valores_referenciales'] ?? [];
            $params = [];
            foreach (is_array($refs) ? $refs : [] as $p) {
                if (!is_array($p)) { continue; }
                $cod = (string)($p['codigo_interno'] ?? '');
                $nom = trim((string)($p['nombre'] ?? ''));
                if ($cod === '' && $nom === '') { continue; }
                $v = null;
                foreach (["{$id}__{$cod}", "{$id}__{$nom}", "{$id}__" . $nom . ' '] as $clave) {
                    if ($clave !== "{$id}__" && isset($valores[$clave]) && trim((string)$valores[$clave]) !== '') { $v = (string)$valores[$clave]; break; }
                }
                if ($v === null) { continue; }
                $params[] = ['nombre' => $nom !== '' ? $nom : $cod, 'valor' => $v, 'unidad' => trim((string)($p['unidad'] ?? ''))];
            }
            $salida[] = ['examen' => trim((string)($e['nombre'] ?? $e['descripcion'] ?? '')), 'parametros' => $params];
        }
        return $salida;
    }
}
