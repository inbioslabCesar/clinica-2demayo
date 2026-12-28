<?php
/**
 * Agenda del dia (reemplaza la hoja diaria de Excel): todas las citas del dia (consultas y servicios agendados), con paciente,
 * servicio, precio, estado de pago, hora de llegada, quien registro y los totales cobrados ese dia por metodo de pago.
 *  GET ?fecha=YYYY-MM-DD   (por defecto hoy). Solo lectura. Roles: administrador, recepcionista.
 */
require_once __DIR__ . '/init_api.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/LlegadasPaciente.php';
require_once __DIR__ . '/modules/CanalCita.php';
api_liberar_sesion_lectura();

function ad_responder(int $codigo, array $cuerpo): void {
    http_response_code($codigo);
    echo json_encode($cuerpo);
    exit;
}

if (!isset($_SESSION['usuario']) || !is_array($_SESSION['usuario'])) {
    ad_responder(401, ['success' => false, 'error' => 'No autenticado']);
}
if (!in_array(trim((string)($_SESSION['usuario']['rol'] ?? '')), ['administrador', 'recepcionista'], true)) {
    ad_responder(403, ['success' => false, 'error' => 'No autorizado']);
}
$fecha = trim((string)($_GET['fecha'] ?? date('Y-m-d')));
if (!LlegadasPaciente::fechaValida($fecha)) {
    ad_responder(400, ['success' => false, 'error' => 'Fecha invalida']);
}

$filas = [];

// 1) Consultas del dia (no canceladas)
$st = $conn->prepare("SELECT c.id, c.hora, c.estado, c.tipo_consulta, c.origen_creacion, c.es_reprogramada, c.es_control, c.hc_origen_id,
        p.id AS paciente_id, p.nombre AS pac_nombre, p.apellido AS pac_apellido, p.dni, p.telefono, p.fecha_nacimiento,
        m.nombre AS med_nombre, m.apellido AS med_apellido,
        d.cotizacion_id, d.descripcion AS servicio, d.subtotal AS precio,
        cot.estado AS cot_estado, cot.total AS cot_total, cot.total_pagado AS cot_pagado, cot.saldo_pendiente AS cot_saldo, cot.fecha AS cot_fecha,
        u.nombre AS registrado_por
    FROM consultas c
    JOIN pacientes p ON p.id = c.paciente_id
    LEFT JOIN medicos m ON m.id = c.medico_id
    LEFT JOIN cotizaciones_detalle d ON d.consulta_id = c.id AND LOWER(TRIM(d.servicio_tipo)) = 'consulta' AND COALESCE(d.estado_item, 'activo') <> 'eliminado'
    LEFT JOIN cotizaciones cot ON cot.id = d.cotizacion_id
    LEFT JOIN usuarios u ON u.id = cot.usuario_id
    WHERE c.fecha = ? AND LOWER(TRIM(COALESCE(c.estado, ''))) NOT IN ('cancelada', 'cancelado', 'anulada', 'anulado')
    ORDER BY c.hora ASC, c.id ASC");
$st->bind_param('s', $fecha);
$st->execute();
$res = $st->get_result();
$vistas = [];
while ($r = $res->fetch_assoc()) {
    if (isset($vistas[(int)$r['id']])) { continue; } // una consulta con dos items de consulta: se muestra una vez
    $vistas[(int)$r['id']] = true;
    $filas[] = [
        'tipo' => 'consulta',
        'ref_id' => (int)$r['id'],
        'paciente_id' => (int)$r['paciente_id'],
        'hora' => substr((string)$r['hora'], 0, 5),
        'paciente' => trim($r['pac_nombre'] . ' ' . $r['pac_apellido']),
        'dni' => $r['dni'],
        'telefono' => $r['telefono'],
        'servicio' => $r['servicio'] ?: 'Consulta',
        'medico' => trim(($r['med_nombre'] ?? '') . ' ' . ($r['med_apellido'] ?? '')),
        'precio' => $r['precio'] !== null ? (float)$r['precio'] : null,
        'cotizacion_id' => (int)($r['cotizacion_id'] ?? 0),
        'pago_estado' => $r['cot_estado'],
        'saldo' => $r['cot_saldo'] !== null ? (float)$r['cot_saldo'] : null,
        'registrado_por' => $r['registrado_por'],
        'registrada_el' => $r['cot_fecha'],
        'reservada_antes' => $r['cot_fecha'] !== null && substr((string)$r['cot_fecha'], 0, 10) < $fecha,
        'reprogramada' => (int)$r['es_reprogramada'] === 1,
        'control' => (int)$r['es_control'] === 1,
        'proxima_cita' => (int)$r['hc_origen_id'] > 0,
        'espontanea' => strtolower((string)$r['tipo_consulta']) === 'espontanea',
        'observacion' => null,
        'estado' => $r['estado'],
        'servicio_tipo' => 'consulta',
        'consulta_id' => (int)$r['id'],
    ];
}
$st->close();

// 2) Servicios agendados del dia (laboratorio, imagen, procedimientos...)
$st = $conn->prepare("SELECT a.id, a.cotizacion_id, a.servicio_tipo, a.titulo_evento, a.hora_programada, a.estado_evento, a.observaciones,
        p.id AS paciente_id, p.nombre AS pac_nombre, p.apellido AS pac_apellido, p.dni, p.telefono,
        m.nombre AS med_nombre, m.apellido AS med_apellido,
        d.subtotal AS precio,
        cot.estado AS cot_estado, cot.saldo_pendiente AS cot_saldo, cot.fecha AS cot_fecha,
        uc.nombre AS registrado_por
    FROM agenda_servicios_cotizacion a
    JOIN pacientes p ON p.id = a.paciente_id
    LEFT JOIN cotizaciones_detalle d ON d.id = a.cotizacion_detalle_id
    LEFT JOIN medicos m ON m.id = NULLIF(COALESCE(a.medico_id, d.medico_id, 0), 0)
    LEFT JOIN cotizaciones cot ON cot.id = a.cotizacion_id
    LEFT JOIN usuarios uc ON uc.id = COALESCE(a.created_by, cot.usuario_id)
    WHERE a.fecha_programada = ? AND LOWER(TRIM(COALESCE(a.estado_evento, ''))) NOT IN ('cancelado', 'anulado', 'anulada')
    ORDER BY a.hora_programada ASC, a.id ASC");
$st->bind_param('s', $fecha);
$st->execute();
$res = $st->get_result();
while ($r = $res->fetch_assoc()) {
    $filas[] = [
        'tipo' => 'servicio',
        'ref_id' => (int)$r['id'],
        'paciente_id' => (int)$r['paciente_id'],
        'hora' => substr((string)$r['hora_programada'], 0, 5),
        'paciente' => trim($r['pac_nombre'] . ' ' . $r['pac_apellido']),
        'dni' => $r['dni'],
        'telefono' => $r['telefono'],
        'servicio' => $r['titulo_evento'],
        'medico' => trim(($r['med_nombre'] ?? '') . ' ' . ($r['med_apellido'] ?? '')),
        'precio' => $r['precio'] !== null ? (float)$r['precio'] : null,
        'cotizacion_id' => (int)$r['cotizacion_id'],
        'pago_estado' => $r['cot_estado'],
        'saldo' => $r['cot_saldo'] !== null ? (float)$r['cot_saldo'] : null,
        'registrado_por' => $r['registrado_por'],
        'registrada_el' => $r['cot_fecha'],
        'reservada_antes' => $r['cot_fecha'] !== null && substr((string)$r['cot_fecha'], 0, 10) < $fecha,
        'reprogramada' => false,
        'control' => false,
        'proxima_cita' => false,
        'espontanea' => false,
        'observacion' => $r['observaciones'],
        'estado' => $r['estado_evento'],
        'servicio_tipo' => $r['servicio_tipo'],
        'consulta_id' => 0,
    ];
}
$st->close();

// Llegada a cada cita (la marca recepcion)
LlegadasPaciente::adjuntar($conn, $filas, function ($f) use ($fecha) {
    return $f['tipo'] === 'consulta'
        ? LlegadasPaciente::claveConsulta($f['ref_id'])
        : LlegadasPaciente::claveServicio($f['cotizacion_id'], $f['servicio_tipo'], $fecha);
});

CanalCita::adjuntar($conn, $filas, function ($f) use ($fecha) {
    return $f['tipo'] === 'consulta'
        ? LlegadasPaciente::claveConsulta($f['ref_id'])
        : LlegadasPaciente::claveServicio($f['cotizacion_id'], $f['servicio_tipo'], $fecha);
});

usort($filas, fn($a, $b) => [$a['hora'], $a['tipo'], $a['ref_id']] <=> [$b['hora'], $b['tipo'], $b['ref_id']]);

// Totales cobrados ese dia por metodo de pago (cobros no anulados)
$cobros = [];
$totalCobrado = 0.0;
$st = $conn->prepare("SELECT LOWER(TRIM(COALESCE(tipo_pago, 'otro'))) AS metodo, COUNT(*) AS n, COALESCE(SUM(total), 0) AS monto
    FROM cobros WHERE DATE(fecha_cobro) = ? AND LOWER(COALESCE(estado, '')) = 'pagado' GROUP BY metodo ORDER BY monto DESC");
$st->bind_param('s', $fecha);
$st->execute();
$res = $st->get_result();
while ($r = $res->fetch_assoc()) {
    $cobros[] = ['metodo' => $r['metodo'], 'cantidad' => (int)$r['n'], 'monto' => round((float)$r['monto'], 2)];
    $totalCobrado += (float)$r['monto'];
}
$st->close();

// 3) Ventas de mostrador (farmacia): cotizaciones con items de farmacia hechas ese dia (no informativas ni anuladas)
$ventas = [];
$st = $conn->prepare("SELECT c.id, TIME(c.fecha) AS hora, c.estado, c.total, c.total_pagado, c.saldo_pendiente,
        p.nombre AS pac_nombre, p.apellido AS pac_apellido, u.nombre AS registrado_por,
        (SELECT GROUP_CONCAT(CONCAT(COALESCE(NULLIF(d.cantidad, 0), 1), ' x ', d.descripcion) SEPARATOR ' · ')
           FROM cotizaciones_detalle d WHERE d.cotizacion_id = c.id AND LOWER(TRIM(d.servicio_tipo)) IN ('farmacia', 'medicamento', 'medicamentos') AND COALESCE(d.estado_item, 'activo') <> 'eliminado') AS productos,
        (SELECT GROUP_CONCAT(DISTINCT LOWER(TRIM(b.tipo_pago)) SEPARATOR ', ')
           FROM cotizacion_movimientos m JOIN cobros b ON b.id = m.cobro_id AND LOWER(COALESCE(b.estado, '')) = 'pagado' WHERE m.cotizacion_id = c.id) AS metodos
    FROM cotizaciones c
    LEFT JOIN pacientes p ON p.id = c.paciente_id
    LEFT JOIN usuarios u ON u.id = c.usuario_id
    WHERE DATE(c.fecha) = ? AND LOWER(COALESCE(c.estado, '')) NOT IN ('anulada', 'informativo')
      AND EXISTS (SELECT 1 FROM cotizaciones_detalle d2 WHERE d2.cotizacion_id = c.id AND LOWER(TRIM(d2.servicio_tipo)) IN ('farmacia', 'medicamento', 'medicamentos') AND COALESCE(d2.estado_item, 'activo') <> 'eliminado')
    ORDER BY c.fecha ASC, c.id ASC");
$st->bind_param('s', $fecha);
$st->execute();
$res = $st->get_result();
$ventasTotal = 0.0; $ventasCobrado = 0.0; $ventasSaldo = 0.0;
while ($r = $res->fetch_assoc()) {
    $nombre = trim(($r['pac_nombre'] ?? '') . ' ' . ($r['pac_apellido'] ?? ''));
    $ventas[] = [
        'cotizacion_id' => (int)$r['id'],
        'hora' => substr((string)$r['hora'], 0, 5),
        'paciente' => $nombre !== '' ? $nombre : 'Particular',
        'productos' => $r['productos'],
        'total' => (float)$r['total'],
        'cobrado' => (float)$r['total_pagado'],
        'saldo' => (float)$r['saldo_pendiente'],
        'estado' => $r['estado'],
        'metodos' => $r['metodos'],
        'registrado_por' => $r['registrado_por'],
    ];
    $ventasTotal += (float)$r['total'];
    $ventasCobrado += (float)$r['total_pagado'];
    $ventasSaldo += (float)$r['saldo_pendiente'];
}
$st->close();

// 4) Pagos recibidos ese dia de cuentas de otros dias (las "CANCELO" de la hoja): abonos de cotizaciones anteriores
$pagosAnteriores = [];
$pagosAnterioresTotal = 0.0;
$st = $conn->prepare("SELECT m.cotizacion_id, m.monto, TIME(m.created_at) AS hora, LOWER(TRIM(COALESCE(b.tipo_pago, 'otro'))) AS metodo,
        c.fecha AS cot_fecha, c.saldo_pendiente, p.nombre AS pac_nombre, p.apellido AS pac_apellido, u.nombre AS usuario,
        (SELECT d.descripcion FROM cotizaciones_detalle d WHERE d.cotizacion_id = c.id AND COALESCE(d.estado_item, 'activo') <> 'eliminado' ORDER BY d.id ASC LIMIT 1) AS concepto
    FROM cotizacion_movimientos m
    JOIN cobros b ON b.id = m.cobro_id AND LOWER(COALESCE(b.estado, '')) = 'pagado'
    JOIN cotizaciones c ON c.id = m.cotizacion_id
    LEFT JOIN pacientes p ON p.id = c.paciente_id
    LEFT JOIN usuarios u ON u.id = m.usuario_id
    WHERE DATE(m.created_at) = ? AND DATE(c.fecha) < ? AND COALESCE(m.monto, 0) > 0
    ORDER BY m.created_at ASC, m.id ASC");
$st->bind_param('ss', $fecha, $fecha);
$st->execute();
$res = $st->get_result();
while ($r = $res->fetch_assoc()) {
    $nombre = trim(($r['pac_nombre'] ?? '') . ' ' . ($r['pac_apellido'] ?? ''));
    $pagosAnteriores[] = [
        'cotizacion_id' => (int)$r['cotizacion_id'],
        'hora' => substr((string)$r['hora'], 0, 5),
        'paciente' => $nombre !== '' ? $nombre : 'Particular',
        'concepto' => $r['concepto'],
        'monto' => round((float)$r['monto'], 2),
        'metodo' => $r['metodo'],
        'cotizacion_fecha' => $r['cot_fecha'],
        'saldo_restante' => round((float)$r['saldo_pendiente'], 2),
        'registrado_por' => $r['usuario'],
    ];
    $pagosAnterioresTotal += (float)$r['monto'];
}
$st->close();

$pacientes = [];
$porCobrar = [];
$llegaron = 0;
foreach ($filas as $f) {
    $pacientes[$f['paciente_id']] = true;
    if ($f['llegada_en'] !== null) $llegaron++;
    if ($f['cotizacion_id'] > 0 && ($f['saldo'] ?? 0) > 0) $porCobrar[$f['cotizacion_id']] = (float)$f['saldo'];
}

ad_responder(200, [
    'success' => true,
    'fecha' => $fecha,
    'ahora' => date('Y-m-d H:i:s'),
    'citas' => $filas,
    'ventas_mostrador' => $ventas,
    'pagos_cuentas_anteriores' => $pagosAnteriores,
    'resumen' => [
        'total_citas' => count($filas),
        'pacientes' => count($pacientes),
        'llegaron' => $llegaron,
        'por_cobrar_cotizaciones' => count($porCobrar),
        'por_cobrar_monto' => round(array_sum($porCobrar), 2),
        'cobrado_total' => round($totalCobrado, 2),
        'cobrado_por_metodo' => $cobros,
        'ventas_mostrador_total' => round($ventasTotal, 2),
        'ventas_mostrador_cobrado' => round($ventasCobrado, 2),
        'ventas_mostrador_saldo' => round($ventasSaldo, 2),
        'pagos_anteriores_total' => round($pagosAnterioresTotal, 2),
    ],
]);
