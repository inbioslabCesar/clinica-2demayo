<?php
// Ejecuta api_egresos.php como lo haría el servidor web, con sesión de administrador (solo para pruebas).
// Uso: php ep_egresos.php <METODO> <query-string>   (ej. DELETE "id=5")
$metodo = strtoupper($argv[1] ?? 'GET');
$_SERVER['REQUEST_METHOD'] = $metodo;
$_SERVER['REQUEST_URI'] = '/api_egresos.php';
$_SERVER['QUERY_STRING'] = $argv[2] ?? '';
parse_str($_SERVER['QUERY_STRING'], $_GET);
chdir(dirname(__DIR__, 3));
ob_start();
require 'init_api.php';
ob_end_clean();
$_SESSION['usuario'] = ['id' => 1, 'rol' => 'administrador', 'nombre' => 'PHPTEST'];
require 'api_egresos.php';
