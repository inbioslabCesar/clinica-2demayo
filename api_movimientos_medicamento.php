<?php
require_once __DIR__ . '/init_api.php';
// --- Verificación de sesión ---
require_once __DIR__ . '/auth_check.php';
// --- Lógica principal ---
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/StockMedicamentos.php';

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'GET') {
    api_liberar_sesion_lectura();
    $medicamento_id = isset($_GET['medicamento_id']) ? intval($_GET['medicamento_id']) : 0;
    $lotesActivos = StockMedicamentos::habilitado($conn);
    $colLotes = $lotesActivos
        ? ", (SELECT GROUP_CONCAT(CONCAT(l.lote_codigo, ' (', ABS(ml.cantidad), ')') ORDER BY ml.id SEPARATOR ', ') FROM movimientos_medicamento_lotes ml JOIN medicamentos_lotes l ON l.id = ml.lote_id WHERE ml.movimiento_id = m.id) AS lotes_txt"
        : '';
    $sql = "SELECT m.*, u.nombre as usuario_nombre, CONCAT(md.nombre, ' ', md.apellido) as medico_nombre{$colLotes} FROM movimientos_medicamento m LEFT JOIN usuarios u ON m.usuario_id = u.id LEFT JOIN medicos md ON m.medico_id = md.id WHERE m.medicamento_id = ? ORDER BY m.fecha_hora DESC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $medicamento_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $movimientos = [];
    while ($row = $result->fetch_assoc()) {
        $movimientos[] = $row;
    }
    echo json_encode($movimientos);
} elseif ($method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    $medicamentoId = (int)($data['medicamento_id'] ?? 0);
    $cantidad = (int)($data['cantidad'] ?? 0);
    $tipo = (string)($data['tipo'] ?? '');
    if ($medicamentoId <= 0 || $cantidad <= 0 || !in_array($tipo, ['entrada', 'salida'], true)) {
        echo json_encode(["success" => false, "error" => "Datos del movimiento no válidos"]);
        exit;
    }
    $usuarioId = (int)($data['usuario_id'] ?? 0);
    $medicoId = isset($data['medico_id']) && $data['medico_id'] !== null ? (int)$data['medico_id'] : null;
    $observaciones = (string)($data['observaciones'] ?? '');
    $conn->begin_transaction();
    try {
        // Entrada: crea o suma al lote indicado; salida: descuenta por FEFO. Sin lotes se usa el stock simple.
        $asig = $tipo === 'entrada'
            ? StockMedicamentos::entrada($conn, $medicamentoId, $cantidad, [
                'lote_codigo' => (string)($data['lote_codigo'] ?? ''),
                'fecha_vencimiento' => $data['fecha_vencimiento'] ?? null,
                'usuario_id' => $usuarioId,
            ])
            : StockMedicamentos::salida($conn, $medicamentoId, $cantidad);
        $stmt = $conn->prepare("INSERT INTO movimientos_medicamento (medicamento_id, tipo_movimiento, cantidad, usuario_id, medico_id, observaciones) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('isiiis', $medicamentoId, $tipo, $cantidad, $usuarioId, $medicoId, $observaciones);
        $ok = $stmt->execute();
        if ($ok) {
            StockMedicamentos::vincular($conn, (int)$stmt->insert_id, $asig);
        }
        $conn->commit();
        echo json_encode(["success" => $ok]);
    } catch (Exception $e) {
        $conn->rollback();
        echo json_encode(["success" => false, "error" => $e->getMessage()]);
    }
} elseif ($method === 'DELETE') {
    $data = json_decode(file_get_contents('php://input'), true);
    if (isset($data['id'])) {
        // Obtener cantidad y tipo para revertir stock
        $stmt = $conn->prepare("SELECT medicamento_id, cantidad, tipo_movimiento FROM movimientos_medicamento WHERE id=?");
        $stmt->bind_param('i', $data['id']);
        $stmt->execute();
        $res = $stmt->get_result();
        $mov = $res->fetch_assoc();
        if ($mov) {
            if (in_array($mov['tipo_movimiento'], ['lote_editado', 'lote_cuarentena', 'baja_lote', 'lote_reactivado', 'ajuste_lote'], true)) {
                echo json_encode(["success" => false, "error" => "Este movimiento corresponde a la gestión de un lote y no se elimina: corrígelo desde el botón Lotes del medicamento."]);
                exit;
            }
            $conn->begin_transaction();
            try {
                // Revertir stock (en los lotes con los que se registró el movimiento) y eliminar el movimiento
                StockMedicamentos::revertirMovimiento($conn, (int)$data['id'], (int)$mov['medicamento_id'], (int)$mov['cantidad'], $mov['tipo_movimiento'] === 'entrada');
                $stmtDel = $conn->prepare("DELETE FROM movimientos_medicamento WHERE id=?");
                $stmtDel->bind_param('i', $data['id']);
                $ok = $stmtDel->execute();
                $conn->commit();
                echo json_encode(["success" => $ok]);
            } catch (Exception $e) {
                $conn->rollback();
                echo json_encode(["success" => false, "error" => $e->getMessage()]);
            }
        } else {
            echo json_encode(["success" => false, "error" => "Movimiento no encontrado"]);
        }
    } else {
        echo json_encode(["success" => false, "error" => "ID requerido"]);
    }
} else {
    http_response_code(405);
    echo json_encode(["error" => "Método no permitido"]);
}
