<?php
// Ejecuta un endpoint GET como administrador (solo pruebas). Uso: php ep_generico.php <archivo.php> "<query-string>"
$archivo = $argv[1] ?? '';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/' . $archivo;
$_SERVER['QUERY_STRING'] = $argv[2] ?? '';
parse_str($_SERVER['QUERY_STRING'], $_GET);
chdir(dirname(__DIR__, 3));
// Sesión de administrador antes de que el endpoint la lea
require_once 'init_api.php';
$_SESSION['usuario'] = ['id' => 1, 'rol' => 'administrador', 'nombre' => 'PHPTEST', 'permisos' => []];
require $archivo;
