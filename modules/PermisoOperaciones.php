<?php
// Privilegio para ver la bandeja de operaciones de TODOS los médicos (solo lectura).
// El administrador siempre puede. La recepcionista solo si el administrador le marcó 'ver_operaciones'
// al crear o editar su usuario. El médico sigue viendo solo las suyas (Mis Operaciones).
require_once __DIR__ . '/PermisoAnulacion.php';

final class PermisoOperaciones {
    public const CLAVE = 'ver_operaciones';

    /** @param array<string,mixed>|null $usuario por defecto, el de la sesión */
    public static function permitido(?array $usuario = null): bool {
        $usuario = $usuario ?? ($_SESSION['usuario'] ?? null);
        if (!is_array($usuario)) {
            return false;
        }
        $rol = strtolower(trim((string)($usuario['rol'] ?? '')));
        if ($rol === 'administrador') {
            return true;
        }
        if ($rol !== 'recepcionista') {
            return false;
        }
        $permisos = $usuario['permisos'] ?? [];
        if (is_string($permisos)) {
            $decodificado = json_decode($permisos, true);
            $permisos = is_array($decodificado) ? $decodificado : explode(',', $permisos);
        }
        if (!is_array($permisos)) {
            return false;
        }
        foreach ($permisos as $p) {
            if (trim((string)$p) === self::CLAVE) {
                return true;
            }
        }
        return false;
    }
}
