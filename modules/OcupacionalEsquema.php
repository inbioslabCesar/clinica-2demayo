<?php
// Comprobaciones de esquema para columnas opcionales de las tablas clínicas que usa salud ocupacional.
// El esquema clínico base no incluye algunas columnas del sistema ocupacional original (p. ej. medicos.rna);
// las consultas deben seguir funcionando sin ellas.
class OcupacionalEsquema {
    public static function columnaExiste($conn, string $tabla, string $columna): bool {
        if (!($conn instanceof mysqli)) {
            return false;
        }
        require_once __DIR__ . '/OcupacionalCacheEsquema.php';
        return OcupacionalCacheEsquema::columnaExiste($conn, $tabla, $columna);
    }

    /** Expresión SQL para leer medicos.rna: la columna si existe o '' (vacío) si no. */
    public static function exprMedicosRna($conn): string {
        return self::columnaExiste($conn, 'medicos', 'rna') ? 'rna' : "'' AS rna";
    }
}
