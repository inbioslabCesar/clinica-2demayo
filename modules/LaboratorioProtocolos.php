<?php

/**
 * Reglas de los protocolos de laboratorio (api_laboratorio_protocolos.php): listas guardadas de exámenes
 * que el médico aplica con un clic en la solicitud de laboratorio.
 *
 * Alcance, quién ve, edita y elimina: las mismas reglas de RecetaProtocolos (personal, especialidad o general).
 * No guardan precios: siempre se usa el catálogo vigente de examenes_laboratorio.
 * items_json guarda [{"id": 3, "nombre": "HEMOGRAMA COMPLETO"}]; el nombre es solo respaldo si el examen se desactiva.
 */
final class LaboratorioProtocolos {
    public const MAX_ITEMS = 80;

    /** Ids positivos y distintos, en el orden recibido y con tope. Acepta ids sueltos o arreglos con "id". */
    public static function limpiarIds($items): array {
        if (!is_array($items)) {
            return [];
        }
        $ids = [];
        foreach ($items as $it) {
            $id = (int)(is_array($it) ? ($it['id'] ?? 0) : $it);
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
            if (count($ids) >= self::MAX_ITEMS) {
                break;
            }
        }
        return $ids;
    }

    /**
     * Items a guardar: solo exámenes activos del catálogo, con el nombre del catálogo.
     *
     * @param int[] $ids
     * @param array<int, array{nombre:string, activo:bool}> $catalogo por id
     * @return array{items: array<int, array{id:int, nombre:string}>, rechazados: int[]}
     */
    public static function itemsParaGuardar(array $ids, array $catalogo): array {
        $items = [];
        $rechazados = [];
        foreach ($ids as $id) {
            $ex = $catalogo[$id] ?? null;
            if ($ex === null || empty($ex['activo'])) {
                $rechazados[] = $id;
                continue;
            }
            $items[] = ['id' => $id, 'nombre' => $ex['nombre']];
        }
        return ['items' => $items, 'rechazados' => $rechazados];
    }

    /**
     * Items para mostrar: nombre actual del catálogo y si el examen sigue disponible.
     *
     * @param mixed $guardados items_json decodificado
     * @param array<int, array{nombre:string, activo:bool}> $catalogo por id
     */
    public static function itemsParaMostrar($guardados, array $catalogo): array {
        $out = [];
        foreach (is_array($guardados) ? $guardados : [] as $it) {
            $id = (int)(is_array($it) ? ($it['id'] ?? 0) : 0);
            if ($id <= 0) {
                continue;
            }
            $ex = $catalogo[$id] ?? null;
            $out[] = [
                'id' => $id,
                'nombre' => $ex !== null ? $ex['nombre'] : trim((string)($it['nombre'] ?? '')),
                'disponible' => $ex !== null && !empty($ex['activo']),
            ];
        }
        return $out;
    }

    /** @param int[] $ids @return array<int, array{nombre:string, activo:bool}> */
    public static function cargarCatalogo(mysqli $conn, array $ids): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($i) => $i > 0)));
        if (!$ids) {
            return [];
        }
        $res = $conn->query('SELECT id, nombre, activo FROM examenes_laboratorio WHERE id IN (' . implode(',', $ids) . ')');
        $catalogo = [];
        while ($res && ($r = $res->fetch_assoc())) {
            $catalogo[(int)$r['id']] = ['nombre' => trim((string)$r['nombre']), 'activo' => (int)$r['activo'] === 1];
        }
        return $catalogo;
    }

    public static function tablaExiste(mysqli $conn): bool {
        $res = $conn->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'laboratorio_protocolos' LIMIT 1");
        return (bool)($res && $res->fetch_row());
    }
}
