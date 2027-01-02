<?php
// Marca "paciente hospitalizado" para los listados (recordatorios, atenciones, cotizaciones): agrega hospitalizado_cama a cada fila cuya
// paciente_id tenga una hospitalización activa (ingresado o alta médica, es decir, ocupando cama). Solo dato operativo (la cama); nunca
// diagnósticos. Sin el módulo 'hospitalizacion' activo o sin la tabla no hace nada y las filas quedan iguales.

require_once __DIR__ . '/ModulosInstalacion.php';

final class HospitalizadoMarca {
    /** Agrega 'hospitalizado_cama' (string, vacío si la cama aún no está asignada) solo a las filas de pacientes hospitalizados. */
    public static function adjuntar(\mysqli $conn, array &$filas, string $campo = 'paciente_id'): void {
        try {
            $ids = [];
            foreach ($filas as $f) {
                $id = (int)($f[$campo] ?? 0);
                if ($id > 0) $ids[$id] = true;
            }
            if (!$ids || !ModulosInstalacion::habilitado($conn, 'hospitalizacion')) return;
            $t = $conn->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('hospitalizaciones','hospitalizacion_camas') HAVING COUNT(*) = 2");
            if (!$t || $t->num_rows === 0) return;
            $mapa = [];
            foreach (array_chunk(array_keys($ids), 300) as $lote) {
                $lista = implode(',', array_map('intval', $lote));
                $r = $conn->query("SELECT h.paciente_id, COALESCE(c.codigo, '') AS cama FROM hospitalizaciones h LEFT JOIN hospitalizacion_camas c ON c.id = h.cama_id WHERE h.estado IN ('ingresado','alta_medica') AND h.paciente_id IN ($lista)");
                while ($r && ($row = $r->fetch_assoc())) $mapa[(int)$row['paciente_id']] = (string)$row['cama'];
            }
            if (!$mapa) return;
            foreach ($filas as &$f) {
                $id = (int)($f[$campo] ?? 0);
                if ($id > 0 && isset($mapa[$id])) $f['hospitalizado_cama'] = $mapa[$id];
            }
            unset($f);
        } catch (\Throwable $e) {
            error_log('HospitalizadoMarca: ' . $e->getMessage());
        }
    }
}
