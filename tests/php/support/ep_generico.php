<?php
// Ejecuta un endpoint como administrador (solo pruebas).
// Uso: php ep_generico.php <archivo.php> "<query-string>" [METODO] ["<campos-post>"]
$archivo = $argv[1] ?? '';
$metodo = strtoupper($argv[3] ?? 'GET');
$_SERVER['REQUEST_METHOD'] = $metodo;
$_SERVER['REQUEST_URI'] = '/' . $archivo;
$_SERVER['QUERY_STRING'] = $argv[2] ?? '';
parse_str($_SERVER['QUERY_STRING'], $_GET);
if (in_array($metodo, ['POST', 'PUT'], true)) parse_str($argv[4] ?? '', $_POST);
chdir(dirname(__DIR__, 3));
// Sesión de administrador antes de que el endpoint la lea
require_once 'init_api.php';
if (getenv('EP_MEDICO_ID')) {
    // Sesión de médico (en lugar de administrador) cuando se pide con la variable EP_MEDICO_ID
    unset($_SESSION['usuario']);
    $_SESSION['medico_id'] = (int)getenv('EP_MEDICO_ID');
    $_SESSION['medico'] = ['nombre' => 'PHPTEST', 'apellido' => 'MEDICO'];
} else {
    $_SESSION['usuario'] = ['id' => 1, 'rol' => 'administrador', 'nombre' => 'PHPTEST', 'permisos' => []];
}
require $archivo;
