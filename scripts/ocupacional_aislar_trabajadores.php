<?php
/**
 * Salud ocupacional · copia la identidad de cada trabajador (hoy en la tabla de pacientes de la clínica) a su propio registro
 * ocupacional, para que la medicina ocupacional quede aislada de los pacientes de la clínica.
 *
 *   php scripts/ocupacional_aislar_trabajadores.php            (simulación: solo cuenta y muestra qué haría)
 *   php scripts/ocupacional_aislar_trabajadores.php --aplicar  (copia nombres, apellidos, sexo, fecha de nacimiento e historia)
 *
 * - Requiere la migración sql/2026-12-24 aplicada (columnas nombres, apellidos…). Idempotente.
 * - Solo COPIA hacia pacientes_ocupacionales y solo donde aún no hay identidad propia. No modifica ni borra nada de `pacientes`.
 * - No imprime nombres ni documentos: solo cantidades.
 * - Al final informa cuántos pacientes de la clínica quedaron «solo como trabajador» (sin consultas ni cotizaciones propias),
 *   que son los que la clínica podrá ocultar o depurar si lo decide; el script NO los toca.
 */
require_once __DIR__ . '/../config/db_resolver.php';
require_once __DIR__ . '/../modules/OcupacionalTrabajadorIdentidad.php';

$aplicar = in_array('--aplicar', array_slice($argv, 1), true);
$cfg = resolve_db_runtime_config(dirname(__DIR__));
$conectar = function (string $prefijo) use ($cfg) {
    $host = (string)(getenv("{$prefijo}_HOST") ?: ($cfg["{$prefijo}_HOST"] ?? ''));
    $name = (string)(getenv("{$prefijo}_NAME") ?: ($cfg["{$prefijo}_NAME"] ?? ''));
    $user = (string)(getenv("{$prefijo}_USER") ?: ($cfg["{$prefijo}_USER"] ?? ''));
    $pass = (string)(getenv("{$prefijo}_PASS") ?: ($cfg["{$prefijo}_PASS"] ?? ''));
    $port = (int)(getenv("{$prefijo}_PORT") ?: ($cfg["{$prefijo}_PORT"] ?? 3306));
    return [$host, $name, $user, $pass, $port];
};
[$h, $n, $u, $p, $pt] = $conectar('DB');
$core = new mysqli($h, $u, $p, $n, $pt ?: 3306);
$core->set_charset('utf8mb4');
[$oh, $on, $ou, $op, $opt] = $conectar('DB_OCUP');
$ocup = new mysqli($oh ?: $h, $ou ?: $u, $op ?: $p, $on ?: $n, $opt ?: ($pt ?: 3306));
$ocup->set_charset('utf8mb4');
echo 'BD clínica: ' . $n . ' · BD ocupacional: ' . ($on ?: $n) . ($aplicar ? "  (SE ESCRIBIRÁ)\n" : "  (simulación)\n");

$col = $ocup->query("SHOW COLUMNS FROM pacientes_ocupacionales LIKE 'nombres'");
if (!$col || $col->num_rows === 0) {
    fwrite(STDERR, "Falta aplicar la migración sql/2026-12-24/001_trabajadores_identidad_propia.sql\n");
    exit(2);
}

$res = $ocup->query("SELECT id, external_patient_id FROM pacientes_ocupacionales WHERE (nombres IS NULL OR TRIM(nombres) = '') AND external_patient_id IS NOT NULL AND external_patient_id > 0");
$pendientes = [];
while ($r = $res->fetch_assoc()) {
    $pendientes[(int)$r['id']] = (int)$r['external_patient_id'];
}
$total = $ocup->query('SELECT COUNT(*) FROM pacientes_ocupacionales')->fetch_row()[0];
echo "Trabajadores: $total · sin identidad propia y con paciente enlazado: " . count($pendientes) . "\n";

$copiados = 0;
$sinPaciente = 0;
$upd = $ocup->prepare('UPDATE pacientes_ocupacionales SET nombres = ?, apellidos = ?, sexo = ?, fecha_nacimiento = ?, historia_clinica = ? WHERE id = ? AND (nombres IS NULL OR TRIM(nombres) = \'\') LIMIT 1');
foreach (array_chunk($pendientes, 200, true) as $lote) {
    $ids = array_values(array_unique($lote));
    $marcas = implode(',', array_fill(0, count($ids), '?'));
    $st = $core->prepare("SELECT id, nombre, apellido, sexo, fecha_nacimiento, historia_clinica FROM pacientes WHERE id IN ($marcas)");
    $st->bind_param(str_repeat('i', count($ids)), ...$ids);
    $st->execute();
    $pacientes = [];
    $rs = $st->get_result();
    while ($pac = $rs->fetch_assoc()) {
        $pacientes[(int)$pac['id']] = $pac;
    }
    $st->close();
    foreach ($lote as $trabId => $ext) {
        $pac = $pacientes[$ext] ?? null;
        if (!$pac || trim((string)$pac['nombre'] . (string)$pac['apellido']) === '') {
            $sinPaciente++;
            continue;
        }
        $copiados++;
        if ($aplicar) {
            $nombres = trim((string)$pac['nombre']);
            $apellidos = trim((string)$pac['apellido']);
            $sexo = in_array($pac['sexo'], ['M', 'F'], true) ? $pac['sexo'] : null;
            $fnac = trim((string)$pac['fecha_nacimiento']) !== '' ? $pac['fecha_nacimiento'] : null;
            $hc = trim((string)$pac['historia_clinica']) !== '' ? trim((string)$pac['historia_clinica']) : OcupacionalTrabajadorIdentidad::codigoHistoria($trabId);
            $upd->bind_param('sssssi', $nombres, $apellidos, $sexo, $fnac, $hc, $trabId);
            $upd->execute();
        }
    }
}
$upd->close();
echo ($aplicar ? 'Copiados: ' : 'Se copiarían: ') . "$copiados · enlace sin paciente encontrado: $sinPaciente\n";

// Pacientes de la clínica que existen solo por ser trabajadores (informativo; no se modifica nada).
$enlaces = array_values(array_unique(array_filter($pendientes)));
$soloTrabajador = 0;
$tablasActividad = [];
foreach (['consultas', 'cotizaciones', 'atenciones', 'ordenes_laboratorio', 'ordenes_imagen'] as $t) {
    $c = $core->query("SHOW COLUMNS FROM `$t` LIKE 'paciente_id'");
    if ($c && $c->num_rows > 0) {
        $tablasActividad[] = $t;
    }
}
foreach ($enlaces as $ext) {
    $tiene = false;
    foreach ($tablasActividad as $t) {
        $q = $core->query("SELECT 1 FROM `$t` WHERE paciente_id = " . (int)$ext . ' LIMIT 1');
        if ($q && $q->num_rows > 0) {
            $tiene = true;
            break;
        }
    }
    if (!$tiene) {
        $soloTrabajador++;
    }
}
echo "Pacientes de la clínica enlazados solo como trabajador (sin actividad clínica en: " . implode(', ', $tablasActividad) . "): $soloTrabajador de " . count($enlaces) . "\n";
echo "Siguiente paso: activar «Trabajadores aislados» en Salud Ocupacional → Configuración.\n";
