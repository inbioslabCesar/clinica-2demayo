<?php
require_once __DIR__ . '/init_api.php';
// --- Verificación de sesión ---
require_once __DIR__ . '/auth_check.php';
// --- Lógica principal ---
require_once "config.php";
require_once __DIR__ . '/modules/StockMedicamentos.php';
api_liberar_sesion_lectura();

error_reporting(E_ALL);

$method = $_SERVER['REQUEST_METHOD'];

/**
 * Obtiene entero positivo desde query string con límites seguros.
 */
function get_int_query_param(string $key, int $default, int $min = 1, int $max = 500): int {
    if (!isset($_GET[$key])) return $default;
    $value = filter_var($_GET[$key], FILTER_VALIDATE_INT);
    if ($value === false) return $default;
    if ($value < $min) return $min;
    if ($value > $max) return $max;
    return $value;
}

/**
 * SELECT de la lista. Con lotes agrega el resumen de cada medicamento:
 * lotes con stock, unidades vencidas (para dar de baja), unidades en cuarentena y el lote que vence antes.
 */
function medicamentos_select_base($conn): string {
    if (!StockMedicamentos::habilitado($conn)) {
        return 'SELECT m.* FROM medicamentos m';
    }
    $vend = "l.estado = 'activo' AND l.cantidad_actual > 0 AND (l.fecha_vencimiento IS NULL OR l.fecha_vencimiento >= CURDATE())";
    return "SELECT m.*, 1 AS usa_lotes,
        (SELECT COUNT(*) FROM medicamentos_lotes l WHERE l.medicamento_id = m.id AND l.estado <> 'baja' AND l.cantidad_actual > 0) AS lotes_con_stock,
        (SELECT COALESCE(SUM(l.cantidad_actual), 0) FROM medicamentos_lotes l WHERE l.medicamento_id = m.id AND l.estado IN ('activo', 'cuarentena') AND l.fecha_vencimiento < CURDATE()) AS stock_vencido,
        (SELECT COALESCE(SUM(l.cantidad_actual), 0) FROM medicamentos_lotes l WHERE l.medicamento_id = m.id AND l.estado = 'cuarentena') AS stock_lotes_cuarentena,
        (SELECT l.lote_codigo FROM medicamentos_lotes l WHERE l.medicamento_id = m.id AND $vend ORDER BY l.fecha_vencimiento IS NULL, l.fecha_vencimiento, l.id LIMIT 1) AS lote_proximo
        FROM medicamentos m";
}

function medicamentos_normalizar_fila(array $row): array {
    $row['stock'] = isset($row['stock']) ? (int)$row['stock'] : 0;
    if (!empty($row['fecha_vencimiento'])) {
        $row['fecha_vencimiento'] = date('Y-m-d', strtotime($row['fecha_vencimiento']));
    }
    if (isset($row['usa_lotes'])) {
        $row['usa_lotes'] = true;
        $row['lotes_con_stock'] = (int)$row['lotes_con_stock'];
        $row['stock_vencido'] = (int)$row['stock_vencido'];
        $row['stock_lotes_cuarentena'] = (int)$row['stock_lotes_cuarentena'];
    }
    return $row;
}

switch ($method) {
    case 'GET':
    $limite = get_int_query_param('limite', 0, 1, 500);
    $pagina = get_int_query_param('pagina', 1, 1, 1000000);
    $offset = ($pagina - 1) * $limite;
    // Los lotes que vencieron desde la última vez dejan de contar en el stock vendible.
    StockMedicamentos::sincronizarVencidos($conn);
    $base = medicamentos_select_base($conn);

    // Buscar medicamentos por coincidencia
    if (isset($_GET['busqueda']) && strlen($_GET['busqueda']) > 1) {
        $busqueda = '%' . $_GET['busqueda'] . '%';
        if ($limite > 0) {
            $stmt = $conn->prepare("$base WHERE m.nombre LIKE ? OR m.codigo LIKE ? ORDER BY m.nombre LIMIT ? OFFSET ?");
            $stmt->bind_param("ssii", $busqueda, $busqueda, $limite, $offset);
        } else {
            $stmt = $conn->prepare("$base WHERE m.nombre LIKE ? OR m.codigo LIKE ? ORDER BY m.nombre");
            $stmt->bind_param("ss", $busqueda, $busqueda);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        $medicamentos = [];
        while ($row = $result->fetch_assoc()) {
            $medicamentos[] = medicamentos_normalizar_fila($row);
        }
        echo json_encode($medicamentos);
        $stmt->close();
        break;
    }
    // Si no hay búsqueda, devuelve toda la lista (opcional)
    $sql = "$base ORDER BY m.nombre";
    if ($limite > 0) {
        $sql .= " LIMIT " . (int)$limite . " OFFSET " . (int)$offset;
    }
    $result = $conn->query($sql);
    $medicamentos = [];
    while ($row = $result->fetch_assoc()) {
        $medicamentos[] = medicamentos_normalizar_fila($row);
    }
    echo json_encode($medicamentos);
    break;
    case 'POST':
        // Crear o actualizar medicamento
        $data = json_decode(file_get_contents('php://input'), true);
        $usaLotes = StockMedicamentos::habilitado($conn);
        if (isset($data['id'])) {
            // Actualizar
            if ($usaLotes) {
                // Con lotes, el stock y el vencimiento los administran los lotes (botón "Lotes"); aquí solo se editan los datos del producto.
                $stmt = $conn->prepare("UPDATE medicamentos SET codigo=?, nombre=?, presentacion=?, concentracion=?, laboratorio=?, unidades_por_caja=?, estado=?, precio_compra=?, margen_ganancia=? WHERE id=?");
                $stmt->bind_param("sssssisddi", $data['codigo'], $data['nombre'], $data['presentacion'], $data['concentracion'], $data['laboratorio'], $data['unidades_por_caja'], $data['estado'], $data['precio_compra'], $data['margen_ganancia'], $data['id']);
                $ok = $stmt->execute();
                // Un medicamento aún sin lotes (stock simple) los adopta si se está registrando stock.
                if ($ok && !StockMedicamentos::tieneLotes($conn, (int)$data['id']) && (int)($data['stock'] ?? 0) > 0) {
                    $conn->begin_transaction();
                    try {
                        StockMedicamentos::entrada($conn, (int)$data['id'], (int)$data['stock'], [
                            'lote_codigo' => (string)($data['lote_codigo'] ?? ''),
                            'fecha_vencimiento' => $data['fecha_vencimiento'] ?? null,
                            'usuario_id' => (int)($_SESSION['usuario']['id'] ?? 0),
                        ]);
                        $conn->commit();
                    } catch (Exception $e) {
                        $conn->rollback();
                        echo json_encode(["success" => false, "error" => $e->getMessage()]);
                        break;
                    }
                }
                echo json_encode(["success" => $ok]);
                break;
            }
            $stmt = $conn->prepare("UPDATE medicamentos SET codigo=?, nombre=?, presentacion=?, concentracion=?, laboratorio=?, stock=?, unidades_por_caja=?, fecha_vencimiento=?, estado=?, precio_compra=?, margen_ganancia=? WHERE id=?");
            $stmt->bind_param("ssssssissddi", $data['codigo'], $data['nombre'], $data['presentacion'], $data['concentracion'], $data['laboratorio'], $data['stock'], $data['unidades_por_caja'], $data['fecha_vencimiento'], $data['estado'], $data['precio_compra'], $data['margen_ganancia'], $data['id']);
            $ok = $stmt->execute();
            echo json_encode(["success" => $ok]);
        } else {
            // Validar código único
            $stmt_check = $conn->prepare("SELECT id FROM medicamentos WHERE codigo = ?");
            $stmt_check->bind_param("s", $data['codigo']);
            $stmt_check->execute();
            $stmt_check->store_result();
            if ($stmt_check->num_rows > 0) {
                echo json_encode(["success" => false, "error" => "El código ya existe. Usa uno diferente."]);
                $stmt_check->close();
                break;
            }
            $stmt_check->close();
            // Crear
            $stmt = $conn->prepare("INSERT INTO medicamentos (codigo, nombre, presentacion, concentracion, laboratorio, stock, unidades_por_caja, fecha_vencimiento, estado, precio_compra, margen_ganancia) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            // Con lotes el stock inicial entra como el primer lote (el stock se calcula desde los lotes).
            $stockInicial = $usaLotes ? 0 : $data['stock'];
            $stmt->bind_param("ssssssissdd", $data['codigo'], $data['nombre'], $data['presentacion'], $data['concentracion'], $data['laboratorio'], $stockInicial, $data['unidades_por_caja'], $data['fecha_vencimiento'], $data['estado'], $data['precio_compra'], $data['margen_ganancia']);
            $ok = $stmt->execute();
            $nuevoId = $conn->insert_id;
            if ($ok && $usaLotes && (int)($data['stock'] ?? 0) > 0) {
                $conn->begin_transaction();
                try {
                    StockMedicamentos::entrada($conn, (int)$nuevoId, (int)$data['stock'], [
                        'lote_codigo' => (string)($data['lote_codigo'] ?? ''),
                        'fecha_vencimiento' => $data['fecha_vencimiento'] ?? null,
                        'usuario_id' => (int)($_SESSION['usuario']['id'] ?? 0),
                    ]);
                    $conn->commit();
                } catch (Exception $e) {
                    $conn->rollback();
                    echo json_encode(["success" => false, "error" => $e->getMessage()]);
                    break;
                }
            }
            echo json_encode(["success" => $ok, "id" => $nuevoId]);
        }
        break;
    case 'DELETE':
        // Eliminar medicamento (leer JSON body)
        $data = json_decode(file_get_contents('php://input'), true);
        if (isset($data['id'])) {
            $fotoAnterior = null;
            try {
                $stmtFoto = $conn->prepare("SELECT imagen_url FROM medicamentos WHERE id=?");
                $stmtFoto->bind_param("i", $data['id']);
                $stmtFoto->execute();
                $fotoAnterior = $stmtFoto->get_result()->fetch_assoc()['imagen_url'] ?? null;
                $stmtFoto->close();
            } catch (Throwable $e) {
                $fotoAnterior = null; // sin columna imagen_url todavia
            }
            $stmt = $conn->prepare("DELETE FROM medicamentos WHERE id=?");
            $stmt->bind_param("i", $data['id']);
            $ok = $stmt->execute();
            if ($ok && $fotoAnterior) {
                require_once __DIR__ . '/modules/MedicamentoImagen.php';
                MedicamentoImagen::eliminarArchivos($fotoAnterior, __DIR__);
            }
            echo json_encode(["success" => $ok]);
        } else {
            echo json_encode(["success" => false, "error" => "ID requerido"]);
        }
        break;
    default:
        http_response_code(405);
        echo json_encode(["error" => "Método no permitido"]);
}
