<?php
/**
 * Nombres de los servicios de una orden de imagen (para imprimir la solicitud desde la HC).
 * Misma regla que el listado completo de api_ordenes_imagen.php, pero sobre detalles ya cargados en lote:
 *   1) si las indicaciones traen «Detalle #123», se usa ese detalle exacto;
 *   2) si no, los detalles de la cotizacion que corresponden al tipo de la orden (ecografia, rx, tomografia).
 */

/** @param array<int,array{id:mixed,servicio_tipo:mixed,descripcion:mixed}> $detalles detalles de la cotizacion de la orden */
function oi_nombres_servicios_orden(array $detalles, string $tipoOrden, string $indicaciones): array {
    $min = static fn($s) => mb_strtolower(trim((string)$s), 'UTF-8');
    $descs = [];

    if ($indicaciones !== '' && preg_match('/detalle\s*#\s*(\d+)/i', $indicaciones, $m)) {
        $token = (int)$m[1];
        foreach ($detalles as $d) {
            if ((int)($d['id'] ?? 0) === $token) {
                $descs[] = (string)($d['descripcion'] ?? '');
                break;
            }
        }
    }
    if ($descs) {
        return $descs;
    }

    $tipoOrden = $min($tipoOrden);
    foreach ($detalles as $d) {
        $tipo = $min($d['servicio_tipo'] ?? '');
        $desc = $min($d['descripcion'] ?? '');
        $esProc = in_array($tipo, ['procedimiento', 'procedimientos'], true);
        if ($tipoOrden === 'ecografia') {
            $ok = $tipo === 'ecografia' || ($esProc && strpos($desc, 'ecograf') !== false);
        } elseif ($tipoOrden === 'rx') {
            $ok = in_array($tipo, ['rayosx', 'rayos_x', 'rayos x', 'rx'], true)
                || ($esProc && (strpos($desc, 'rayos x') !== false || preg_match('/(^|[^a-z])rx([^a-z]|$)/', $desc)));
        } elseif ($tipoOrden === 'tomografia') {
            $ok = $tipo === 'tomografia'
                || ($esProc && (strpos($desc, 'tomograf') !== false || strpos($desc, ' tac ') !== false || strpos($desc, 'tac ') === 0 || substr($desc, -4) === ' tac'));
        } else {
            $ok = true;
        }
        if ($ok) {
            $descs[] = (string)($d['descripcion'] ?? '');
        }
    }
    return $descs;
}

/**
 * Detalles de varias cotizaciones en una sola consulta: [cotizacion_id => [detalle, ...]].
 * @param int[] $cotizacionIds
 */
function oi_detalles_por_cotizacion(mysqli $conn, array $cotizacionIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $cotizacionIds), static fn($i) => $i > 0)));
    if (!$ids) {
        return [];
    }
    $res = $conn->query('SELECT id, cotizacion_id, servicio_tipo, descripcion FROM cotizaciones_detalle WHERE cotizacion_id IN (' . implode(',', $ids) . ') ORDER BY id ASC');
    $map = [];
    while ($res && ($d = $res->fetch_assoc())) {
        $map[(int)$d['cotizacion_id']][] = $d;
    }
    return $map;
}
