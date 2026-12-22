<?php
/**
 * Orden en que se muestra el nombre del paciente, configurable por clinica
 * (configuracion_clinica.orden_nombre_paciente):
 *   - nombre_apellido (por defecto): "JUAN PEREZ"
 *   - apellido_nombre: "PEREZ JUAN"
 */

function nombre_paciente_normalizar_orden($valor): string {
    return strtolower(trim((string)$valor)) === 'apellido_nombre' ? 'apellido_nombre' : 'nombre_apellido';
}

function nombre_paciente_formatear($nombre, $apellido, ?string $orden = null): string {
    $n = trim((string)$nombre);
    $a = trim((string)$apellido);
    $partes = nombre_paciente_normalizar_orden($orden ?? 'nombre_apellido') === 'apellido_nombre' ? [$a, $n] : [$n, $a];
    return trim(implode(' ', array_filter($partes, static fn($p) => $p !== '')));
}

/** Lee el orden configurado (mysqli). Si la columna aun no existe, devuelve el orden clasico. */
function nombre_paciente_orden_config($mysqli): string {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = 'nombre_apellido';
    try {
        $col = $mysqli->query("SHOW COLUMNS FROM configuracion_clinica LIKE 'orden_nombre_paciente'");
        if ($col && $col->num_rows > 0) {
            $r = $mysqli->query('SELECT orden_nombre_paciente FROM configuracion_clinica ORDER BY created_at DESC LIMIT 1');
            $row = $r ? $r->fetch_assoc() : null;
            $cache = nombre_paciente_normalizar_orden($row['orden_nombre_paciente'] ?? '');
        }
    } catch (Throwable $e) {
        // se mantiene el orden clasico
    }
    return $cache;
}
