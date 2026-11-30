<?php
// Lotes de medicamentos: consulta por medicamento, alertas de vencimiento (panel y cabecera) y administración de lotes.
// Reglas de stock en modules/StockMedicamentos.php (FEFO; el stock vendible excluye lotes vencidos, en cuarentena y dados de baja).
require_once __DIR__ . '/init_api.php';
require_once __DIR__ . '/auth_check.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/StockMedicamentos.php';
api_liberar_sesion_lectura();

header('Content-Type: application/json; charset=utf-8');

function lotes_responder(int $codigo, array $payload): void {
    http_response_code($codigo);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function lotes_usuario_id(): int {
    return (int)($_SESSION['usuario']['id'] ?? ($_SESSION['usuario_id'] ?? 0));
}

/** Registra un movimiento del historial del medicamento y, si mueve unidades, lo vincula a sus lotes. */
function lotes_registrar_movimiento(mysqli $conn, int $medId, string $tipo, int $cantidad, string $obs, array $asignaciones = []): void {
    $uid = lotes_usuario_id();
    $stmt = $conn->prepare('INSERT INTO movimientos_medicamento (medicamento_id, tipo_movimiento, cantidad, observaciones, usuario_id, fecha_hora) VALUES (?, ?, ?, ?, ?, NOW())');
    $obs = mb_substr($obs, 0, 255, 'UTF-8');
    $stmt->bind_param('isisi', $medId, $tipo, $cantidad, $obs, $uid);
    $stmt->execute();
    StockMedicamentos::vincular($conn, (int)$stmt->insert_id, $asignaciones);
    $stmt->close();
}

function lotes_fila(mysqli $conn, int $loteId): ?array {
    $stmt = $conn->prepare('SELECT l.*, m.nombre AS medicamento_nombre FROM medicamentos_lotes l JOIN medicamentos m ON m.id = l.medicamento_id WHERE l.id = ?');
    $stmt->bind_param('i', $loteId);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ?: null;
}

$method = $_SERVER['REQUEST_METHOD'];
$habilitado = StockMedicamentos::habilitado($conn);

if ($method === 'GET') {
    // Alertas de vencimiento por lote: lo consumen el panel de farmacia y el aviso de la cabecera del sistema.
    if (isset($_GET['alertas'])) {
        StockMedicamentos::sincronizarVencidos($conn);
        $dias = isset($_GET['dias']) ? (int)$_GET['dias'] : 90;
        $limite = isset($_GET['limite']) ? (int)$_GET['limite'] : 100;
        lotes_responder(200, ['success' => true] + StockMedicamentos::alertas($conn, $dias, $limite));
    }

    $medId = (int)($_GET['medicamento_id'] ?? 0);
    if ($medId <= 0) {
        lotes_responder(400, ['success' => false, 'error' => 'Falta medicamento_id']);
    }
    lotes_responder(200, [
        'success' => true,
        'habilitado' => $habilitado,
        'lotes' => StockMedicamentos::lotesDe($conn, $medId),
    ]);
}

if ($method !== 'POST') {
    lotes_responder(405, ['success' => false, 'error' => 'Metodo no permitido']);
}
if (!$habilitado) {
    lotes_responder(503, ['success' => false, 'error' => 'Los lotes aún no están habilitados en esta clínica']);
}

$body = json_decode(file_get_contents('php://input'), true);
$body = is_array($body) ? $body : [];
$accion = (string)($body['accion'] ?? '');

$conn->begin_transaction();
try {
    if ($accion === 'ingreso') {
        $medId = (int)($body['medicamento_id'] ?? 0);
        $unidades = (int)($body['cantidad'] ?? 0);
        $codigo = trim((string)($body['lote_codigo'] ?? ''));
        $fecha = trim((string)($body['fecha_vencimiento'] ?? ''));
        if ($medId <= 0 || $unidades <= 0) {
            throw new Exception('Indica el medicamento y una cantidad mayor a 0');
        }
        if ($codigo === '') {
            throw new Exception('El código de lote es obligatorio');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
            throw new Exception('La fecha de vencimiento es obligatoria');
        }
        $asig = StockMedicamentos::entrada($conn, $medId, $unidades, [
            'lote_codigo' => $codigo, 'fecha_vencimiento' => $fecha, 'usuario_id' => lotes_usuario_id(),
            'observaciones' => (string)($body['observaciones'] ?? ''),
        ]);
        lotes_registrar_movimiento($conn, $medId, 'entrada', $unidades, 'Ingreso de lote ' . $codigo . ' (vence ' . $fecha . ')', $asig);
    } elseif ($accion === 'editar') {
        $loteId = (int)($body['lote_id'] ?? 0);
        $antes = lotes_fila($conn, $loteId);
        if (!$antes) {
            throw new Exception('Lote no encontrado');
        }
        StockMedicamentos::editarLote($conn, $loteId, $body);
        lotes_registrar_movimiento(
            $conn,
            (int)$antes['medicamento_id'],
            'lote_editado',
            0,
            'Lote ' . $antes['lote_codigo'] . ' (vence ' . ($antes['fecha_vencimiento'] ?? 's/f') . ') -> ' . trim((string)$body['lote_codigo']) . ' (vence ' . (trim((string)($body['fecha_vencimiento'] ?? '')) ?: 's/f') . ')'
        );
    } elseif ($accion === 'ajustar') {
        $loteId = (int)($body['lote_id'] ?? 0);
        $antes = lotes_fila($conn, $loteId);
        if (!$antes) {
            throw new Exception('Lote no encontrado');
        }
        $motivo = trim((string)($body['motivo'] ?? ''));
        if ($motivo === '') {
            throw new Exception('Indica el motivo del ajuste (conteo físico, error de registro, etc.)');
        }
        $r = StockMedicamentos::ajustarCantidad($conn, $loteId, (int)($body['cantidad'] ?? -1));
        if ($r['delta'] !== 0) {
            lotes_registrar_movimiento(
                $conn,
                (int)$antes['medicamento_id'],
                'ajuste_lote',
                abs($r['delta']),
                'Ajuste del lote ' . $antes['lote_codigo'] . ': ' . (int)$antes['cantidad_actual'] . ' -> ' . (int)$body['cantidad'] . '. Motivo: ' . $motivo,
                [['lote_id' => $loteId, 'cantidad' => $r['delta']]]
            );
        }
    } elseif ($accion === 'estado') {
        $loteId = (int)($body['lote_id'] ?? 0);
        $estado = (string)($body['estado'] ?? '');
        $motivo = (string)($body['motivo'] ?? '');
        $antes = lotes_fila($conn, $loteId);
        if (!$antes) {
            throw new Exception('Lote no encontrado');
        }
        $r = StockMedicamentos::cambiarEstado($conn, $loteId, $estado, $motivo);
        $tipo = ['cuarentena' => 'lote_cuarentena', 'baja' => 'baja_lote', 'activo' => 'lote_reactivado'][$estado];
        lotes_registrar_movimiento(
            $conn,
            (int)$antes['medicamento_id'],
            $tipo,
            $r['unidades'],
            'Lote ' . $antes['lote_codigo'] . ' (vence ' . ($antes['fecha_vencimiento'] ?? 's/f') . ')' . ($motivo !== '' ? '. Motivo: ' . $motivo : ''),
            $estado === 'baja' ? [['lote_id' => $loteId, 'cantidad' => -$r['unidades']]] : []
        );
    } else {
        throw new Exception('Acción no válida');
    }
    $conn->commit();
    lotes_responder(200, ['success' => true]);
} catch (Exception $e) {
    $conn->rollback();
    lotes_responder(400, ['success' => false, 'error' => $e->getMessage()]);
}
