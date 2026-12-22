<?php
/**
 * Identidad de los trabajadores de Salud Ocupacional.
 *
 * Antes cada trabajador era además un paciente de la clínica (pacientes.id = pacientes_ocupacionales.external_patient_id).
 * Con «Trabajadores aislados» la identidad vive en pacientes_ocupacionales (nombres, apellidos, sexo, fecha_nacimiento,
 * historia_clinica) y la clínica no ve a los trabajadores. Mientras la migración sql/2026-12-24 no esté aplicada, o para
 * trabajadores antiguos sin identidad propia, se sigue leyendo del paciente enlazado: ningún dato se pierde.
 */
final class OcupacionalTrabajadorIdentidad
{
    public const CLAVE_CONFIG = 'trabajadores_aislados';

    public static function propiaDisponible($conn): bool
    {
        return OcupacionalCacheEsquema::columnaExiste($conn, 'pacientes_ocupacionales', 'nombres')
            && OcupacionalCacheEsquema::columnaExiste($conn, 'pacientes_ocupacionales', 'apellidos');
    }

    /** ¿La clínica activó el modo aislado (y la BD ya está migrada)? Por defecto NO: se conserva el comportamiento anterior. */
    public static function aislados($conn): bool
    {
        if (!self::propiaDisponible($conn) || !OcupacionalCacheEsquema::tablaExiste($conn, 'ocupacional_configuracion')) {
            return false;
        }
        $stmt = $conn->prepare('SELECT valor FROM ocupacional_configuracion WHERE clave = ? LIMIT 1');
        if (!$stmt) {
            return false;
        }
        $clave = self::CLAVE_CONFIG;
        $stmt->bind_param('s', $clave);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row && trim((string)$row['valor']) === '1';
    }

    /** Identidad vacía con todas las claves. */
    public static function vacia(): array
    {
        return ['nombres' => '', 'apellidos' => '', 'sexo' => '', 'fecha_nacimiento' => '', 'historia_clinica' => ''];
    }

    /**
     * @param mysqli $conn      BD ocupacional
     * @param mysqli|null $core BD clínica (solo para trabajadores sin identidad propia)
     * @param array<int,int> $pares id del trabajador => external_patient_id (0 si no tiene)
     * @return array<int,array{nombres:string,apellidos:string,sexo:string,fecha_nacimiento:string,historia_clinica:string}>
     */
    public static function mapa($conn, $core, array $pares): array
    {
        $resultado = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', array_keys($pares)))));
        foreach ($ids as $id) {
            $resultado[$id] = self::vacia();
        }
        if (empty($ids)) {
            return $resultado;
        }

        $faltan = [];
        if (self::propiaDisponible($conn)) {
            $marcas = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $conn->prepare('SELECT id, nombres, apellidos, sexo, fecha_nacimiento, historia_clinica FROM pacientes_ocupacionales WHERE id IN (' . $marcas . ')');
            if ($stmt) {
                $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($r = $res->fetch_assoc()) {
                    $nombres = trim((string)($r['nombres'] ?? ''));
                    $apellidos = trim((string)($r['apellidos'] ?? ''));
                    if ($nombres !== '' || $apellidos !== '') {
                        $resultado[(int)$r['id']] = [
                            'nombres' => $nombres,
                            'apellidos' => $apellidos,
                            'sexo' => trim((string)($r['sexo'] ?? '')),
                            'fecha_nacimiento' => trim((string)($r['fecha_nacimiento'] ?? '')),
                            'historia_clinica' => trim((string)($r['historia_clinica'] ?? '')),
                        ];
                    } else {
                        $faltan[] = (int)$r['id'];
                    }
                }
                $stmt->close();
            }
        } else {
            $faltan = $ids;
        }

        // Trabajadores antiguos: identidad del paciente enlazado.
        $externos = [];
        foreach ($faltan as $id) {
            $ext = (int)($pares[$id] ?? 0);
            if ($ext > 0) {
                $externos[$id] = $ext;
            }
        }
        if (!empty($externos) && $core instanceof mysqli) {
            $extIds = array_values(array_unique($externos));
            $marcas = implode(',', array_fill(0, count($extIds), '?'));
            $stmt = $core->prepare('SELECT id, nombre, apellido, sexo, fecha_nacimiento, historia_clinica FROM pacientes WHERE id IN (' . $marcas . ')');
            if ($stmt) {
                $stmt->bind_param(str_repeat('i', count($extIds)), ...$extIds);
                $stmt->execute();
                $res = $stmt->get_result();
                $pacientes = [];
                while ($p = $res->fetch_assoc()) {
                    $pacientes[(int)$p['id']] = [
                        'nombres' => trim((string)($p['nombre'] ?? '')),
                        'apellidos' => trim((string)($p['apellido'] ?? '')),
                        'sexo' => trim((string)($p['sexo'] ?? '')),
                        'fecha_nacimiento' => trim((string)($p['fecha_nacimiento'] ?? '')),
                        'historia_clinica' => trim((string)($p['historia_clinica'] ?? '')),
                    ];
                }
                $stmt->close();
                foreach ($externos as $id => $ext) {
                    if (isset($pacientes[$ext])) {
                        $resultado[$id] = $pacientes[$ext];
                    }
                }
            }
        }
        return $resultado;
    }

    public static function nombreCompleto(array $identidad): string
    {
        // Sigue el orden de nombre configurado por la clinica (Configuracion). Sin conexion usa el clasico.
        require_once __DIR__ . '/NombrePacienteModule.php';
        $db = $GLOBALS['mysqli'] ?? null;
        $orden = $db instanceof \mysqli ? nombre_paciente_orden_config($db) : 'nombre_apellido';
        return nombre_paciente_formatear($identidad['nombres'] ?? '', $identidad['apellidos'] ?? '', $orden);
    }

    /** Código de historia ocupacional de un trabajador nuevo (único por id). */
    public static function codigoHistoria(int $id): string
    {
        return 'OC' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
    }
}
