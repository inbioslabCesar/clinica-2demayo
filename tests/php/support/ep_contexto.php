<?php
// Ejecuta api_contexto_clinico.php (GET) como médico, solo para pruebas.
// Uso: php ep_contexto.php "<query-string>"
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api_contexto_clinico.php';
$_SERVER['QUERY_STRING'] = $argv[1] ?? '';
parse_str($_SERVER['QUERY_STRING'], $_GET);
chdir(dirname(__DIR__, 3));
define('SKIP_PDO_INIT', true);
ob_start();
require 'init_api.php';
require 'config.php';
ob_end_clean();
$_SESSION['medico_id'] = 1;
$_SESSION['medico'] = ['nombre' => 'PHPTEST', 'apellido' => 'CTX'];
require 'api_contexto_clinico.php';
