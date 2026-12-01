<?php
/**
 * Candado de tarifas en uso.
 *
 * Desactivar o borrar una tarifa que usan paquetes activos los oculta de la cotización (un paquete solo se muestra si todas
 * sus tarifas están activas) y deja sin poder cobrarse las cotizaciones pendientes que la usan. Este módulo calcula dónde se
 * usa una tarifa para que Gestión de Tarifas pueda avisar o bloquear antes de desactivarla.
 *
 *  - Paquetes activos que la usan           -> BLOQUEA (hay que editar los paquetes o fusionar tarifas primero).
 *  - Tarifas fusionadas hacia esta (general) -> BLOQUEA (primero se deshace la fusión).
 *  - Cotizaciones pendientes o parciales     -> AVISA y exige confirmación explícita.
 */
require_once __DIR__ . '/FusionTarifasModule.php';

class TarifaUsoModule
{
    // source_id / servicio_id solo apuntan a `tarifas` en estos tipos (laboratorio y farmacia apuntan a otras tablas).
    private const TIPOS_CLINICOS = "('consulta','ecografia','rayosx','procedimiento','procedimientos','operacion','operaciones')";

    public static function analizar($conn, int $tarifaId): array
    {
        FusionTarifasModule::ensureColumna($conn);
        $tipos = self::TIPOS_CLINICOS;

        $paquetes = [];
        $st = $conn->prepare("SELECT DISTINCT p.id, p.nombre
            FROM paquetes_perfiles_items i
            JOIN paquetes_perfiles p ON p.id = i.paquete_id
            WHERE i.activo = 1 AND p.estado = 'activo' AND LOWER(i.source_type) IN $tipos AND i.source_id = ?
            ORDER BY p.nombre");
        $st->bind_param('i', $tarifaId);
        $st->execute();
        $res = $st->get_result();
        while ($row = $res->fetch_assoc()) $paquetes[] = ['id' => (int)$row['id'], 'nombre' => trim((string)$row['nombre'])];
        $st->close();

        $st = $conn->prepare("SELECT COUNT(DISTINCT c.id) AS n
            FROM cotizaciones c
            JOIN cotizaciones_detalle d ON d.cotizacion_id = c.id
            WHERE c.estado IN ('pendiente','parcial') AND d.servicio_id = ? AND LOWER(d.servicio_tipo) IN $tipos
              AND (d.estado_item IS NULL OR d.estado_item <> 'eliminado')");
        $st->bind_param('i', $tarifaId);
        $st->execute();
        $pendientes = (int)($st->get_result()->fetch_assoc()['n'] ?? 0);
        $st->close();

        $st = $conn->prepare('SELECT COUNT(*) AS n FROM tarifas WHERE fusionada_en = ?');
        $st->bind_param('i', $tarifaId);
        $st->execute();
        $fusionadas = (int)($st->get_result()->fetch_assoc()['n'] ?? 0);
        $st->close();

        return [
            'paquetes' => $paquetes,
            'n_paquetes' => count($paquetes),
            'cotizaciones_pendientes' => $pendientes,
            'tarifas_fusionadas' => $fusionadas,
        ];
    }

    /** Mensaje del bloqueo duro (paquetes activos o fusión), o null si no bloquea. */
    public static function mensajeBloqueo(array $uso): ?string
    {
        $partes = [];
        if ($uso['n_paquetes'] > 0) {
            $nombres = array_map(static function ($p) { return $p['nombre']; }, array_slice($uso['paquetes'], 0, 5));
            $resto = $uso['n_paquetes'] - count($nombres);
            $partes[] = 'La usan ' . $uso['n_paquetes'] . ' paquete(s) activo(s): ' . implode(', ', $nombres) . ($resto > 0 ? " y $resto más" : '')
                . '. Si la desactivas, esos paquetes dejan de aparecer al cotizar. Edita los paquetes o fusiona las tarifas primero.';
        }
        if ($uso['tarifas_fusionadas'] > 0) {
            $partes[] = 'Es la tarifa general de ' . $uso['tarifas_fusionadas'] . ' tarifa(s) fusionada(s). Deshaz primero esa fusión en "Fusionar duplicadas".';
        }
        return $partes ? implode(' ', $partes) : null;
    }

    public static function mensajePendientes(array $uso): ?string
    {
        if ($uso['cotizaciones_pendientes'] <= 0) return null;
        return 'La usan ' . $uso['cotizaciones_pendientes'] . ' cotización(es) pendiente(s) de cobro. Si la desactivas, esas cotizaciones no se podrán cobrar.';
    }

    /**
     * Revisa si se puede desactivar. Devuelve null si se puede, o el cuerpo de la respuesta (con 'codigo') si no.
     * $confirmarPendientes: el usuario aceptó desactivar aunque haya cotizaciones pendientes.
     */
    public static function revisarDesactivacion($conn, int $tarifaId, bool $confirmarPendientes): ?array
    {
        $uso = self::analizar($conn, $tarifaId);
        $bloqueo = self::mensajeBloqueo($uso);
        if ($bloqueo !== null) {
            return ['success' => false, 'codigo' => 'tarifa_en_uso', 'error' => $bloqueo, 'uso' => $uso];
        }
        $aviso = self::mensajePendientes($uso);
        if ($aviso !== null && !$confirmarPendientes) {
            return ['success' => false, 'codigo' => 'cotizaciones_pendientes', 'error' => $aviso, 'uso' => $uso];
        }
        return null;
    }
}
