<?php
// Médico solicitante en los listados: si la fila de un servicio (p. ej. laboratorio agendado) no trae médico, se completa con quien pidió
// la orden de laboratorio enlazada a la misma cotización: solicitante_nombre (pedidos de hospitalización) o el médico de la consulta.
// Solo lectura y solo sobre filas sin médico; sin las columnas/tablas necesarias no hace nada.

final class SolicitanteLaboratorio {
    public static function completar(\mysqli $conn, array &$filas): void {
        try {
            $ids = [];
            foreach ($filas as $f) {
                if (trim((string)($f['medico_nombre'] ?? '')) === '' && (int)($f['cotizacion_id'] ?? 0) > 0) $ids[(int)$f['cotizacion_id']] = true;
            }
            if (!$ids) return;
            $c = $conn->query("SELECT COUNT(*) n FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'ordenes_laboratorio' AND column_name IN ('cotizacion_id','consulta_id','solicitante_nombre')");
            if (!$c || (int)$c->fetch_assoc()['n'] < 3) return;
            $mapa = [];
            foreach (array_chunk(array_keys($ids), 300) as $lote) {
                $lista = implode(',', array_map('intval', $lote));
                $r = $conn->query("SELECT o.cotizacion_id, COALESCE(NULLIF(TRIM(o.solicitante_nombre), ''), NULLIF(TRIM(m.nombre), '')) AS quien
                    FROM ordenes_laboratorio o LEFT JOIN consultas c ON c.id = o.consulta_id LEFT JOIN medicos m ON m.id = c.medico_id
                    WHERE o.cotizacion_id IN ($lista) ORDER BY o.id");
                while ($r && ($row = $r->fetch_assoc())) {
                    if ((string)$row['quien'] !== '') $mapa[(int)$row['cotizacion_id']] = (string)$row['quien'];
                }
            }
            if (!$mapa) return;
            foreach ($filas as &$f) {
                $cid = (int)($f['cotizacion_id'] ?? 0);
                if (trim((string)($f['medico_nombre'] ?? '')) === '' && isset($mapa[$cid])) $f['medico_nombre'] = $mapa[$cid];
            }
            unset($f);
        } catch (\Throwable $e) {
            error_log('SolicitanteLaboratorio: ' . $e->getMessage());
        }
    }
}
