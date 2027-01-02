<?php
/**
 * Ranking de médicos para el asistente de atención. GET ?paciente_id=N (opcional). Solo lectura, usuario autenticado.
 */
require_once __DIR__ . '/init_api.php';
if (!defined('SKIP_PDO_INIT')) {
    define('SKIP_PDO_INIT', true);
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/modules/RankingMedicos.php';

if (!isset($_SESSION['usuario']) || !is_array($_SESSION['usuario'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'No autenticado']);
    exit;
}
$pacienteId = (int)($_GET['paciente_id'] ?? 0);
try {
    echo json_encode([
        'success' => true,
        'ranking' => (object)RankingMedicos::porMedico($conn),
        'atendido_antes' => RankingMedicos::atendidoAntes($conn, $pacienteId),
        'por_servicio' => (object)array_map(static fn($m) => (object)$m, RankingMedicos::porServicio($conn)),
    ]);
} catch (Throwable $e) {
    // El ranking es una ayuda: si falla, el asistente ordena por nombre (el error queda en el log del servidor).
    error_log('api_mesa_ranking: ' . $e->getMessage());
    echo json_encode(['success' => true, 'ranking' => (object)[], 'atendido_antes' => [], 'por_servicio' => (object)[]]);
}
