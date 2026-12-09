<?php

function caja_obtener_estado_actual(PDO $pdo, int $usuarioId, ?string $fechaHoy = null): array
{
    $fecha = $fechaHoy ?: date('Y-m-d');

    $stmt = $pdo->prepare(
        "SELECT 
            id,
            fecha,
            estado,
            turno,
            monto_apertura,
            hora_apertura,
            total_efectivo,
            total_tarjetas,
            total_transferencias,
            total_otros,
            observaciones_apertura,
            COALESCE((SELECT SUM(ing.monto) FROM ingresos_diarios ing WHERE ing.caja_id = cajas.id AND LOWER(TRIM(ing.metodo_pago)) = 'efectivo'), 0) AS total_efectivo_rt,
            COALESCE((SELECT SUM(ing.monto) FROM ingresos_diarios ing WHERE ing.caja_id = cajas.id AND LOWER(TRIM(ing.metodo_pago)) = 'tarjeta'), 0) AS total_tarjetas_rt,
            COALESCE((SELECT SUM(ing.monto) FROM ingresos_diarios ing WHERE ing.caja_id = cajas.id AND LOWER(TRIM(ing.metodo_pago)) IN ('transferencia','yape','plin')), 0) AS total_transferencias_rt,
            COALESCE((SELECT SUM(ing.monto) FROM ingresos_diarios ing WHERE ing.caja_id = cajas.id AND LOWER(TRIM(ing.metodo_pago)) NOT IN ('efectivo','tarjeta','transferencia','yape','plin')), 0) AS total_otros_rt
        FROM cajas
        WHERE fecha = ? AND usuario_id = ? AND estado != 'cerrada'
        ORDER BY created_at DESC
        LIMIT 1"
    );

    $stmt->execute([$fecha, $usuarioId]);
    $caja = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if (!$caja) {
        return [
            'fecha_hoy' => $fecha,
            'estado' => 'cerrada',
            'caja' => null,
            'caja_abierta' => false,
        ];
    }

    $caja['total_efectivo'] = round((float)($caja['total_efectivo_rt'] ?? $caja['total_efectivo'] ?? 0), 2);
    $caja['total_tarjetas'] = round((float)($caja['total_tarjetas_rt'] ?? $caja['total_tarjetas'] ?? 0), 2);
    $caja['total_transferencias'] = round((float)($caja['total_transferencias_rt'] ?? $caja['total_transferencias'] ?? 0), 2);
    $caja['total_otros'] = round((float)($caja['total_otros_rt'] ?? $caja['total_otros'] ?? 0), 2);
    $caja['total_dia'] = round(
        $caja['total_efectivo'] +
        $caja['total_tarjetas'] +
        $caja['total_transferencias'] +
        $caja['total_otros'],
        2
    );

    unset($caja['total_efectivo_rt'], $caja['total_tarjetas_rt'], $caja['total_transferencias_rt'], $caja['total_otros_rt']);

    if (!empty($caja['hora_apertura'])) {
        $hora = strtotime((string)$caja['hora_apertura']);
        if ($hora !== false) {
            $caja['hora_apertura'] = date('H:i', $hora);
        }
    }

    return [
        'fecha_hoy' => $fecha,
        'estado' => 'abierta',
        'caja' => $caja,
        'caja_abierta' => true,
    ];
}

/**
 * Respuesta de api_caja_abrir cuando el usuario YA tiene una caja en la fecha dada (la última del día, en cualquier estado).
 * Devuelve null si no tiene ninguna (puede abrir). Es la única regla de "ya tiene caja hoy": la usan la validación previa y el
 * manejo del índice único, y trae los datos de la caja abierta para que la pantalla se actualice sola en lugar de quedarse
 * mostrando "Abrir Caja".
 * @return array<string,mixed>|null
 */
function caja_respuesta_si_ya_tiene_caja(PDO $pdo, int $usuarioId, string $fecha): ?array
{
    $stmt = $pdo->prepare(
        "SELECT id, estado, fecha, turno, hora_apertura, monto_apertura
         FROM cajas
         WHERE DATE(fecha) = ? AND usuario_id = ?
         ORDER BY created_at DESC, id DESC
         LIMIT 1"
    );
    $stmt->execute([$fecha, $usuarioId]);
    $caja = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$caja) {
        return null;
    }

    $estado = strtolower(trim((string)($caja['estado'] ?? '')));
    if ($estado === 'abierta') {
        $hora = !empty($caja['hora_apertura']) ? strtotime((string)$caja['hora_apertura']) : false;
        return [
            'success' => false,
            'error' => 'Ya tienes una caja abierta para hoy. Cierra la caja actual antes de abrir otra.',
            'caja_id' => (int)$caja['id'],
            'estado_actual' => 'abierta',
            'requiere_reapertura' => false,
            // La caja ya está abierta: la pantalla debe mostrarla, no pedir abrir otra.
            'ya_abierta' => true,
            'turno' => (string)($caja['turno'] ?? ''),
            'hora_apertura' => $hora !== false ? date('H:i', $hora) : '',
            'monto_apertura' => round((float)($caja['monto_apertura'] ?? 0), 2),
        ];
    }

    return [
        'success' => false,
        'error' => 'Ya registraste una caja en la fecha actual y se encuentra cerrada. Para continuar, usa Reabrir Cajas sobre ese registro.',
        'caja_id' => (int)$caja['id'],
        'estado_actual' => $estado !== '' ? $estado : 'cerrada',
        'requiere_reapertura' => true,
    ];
}

