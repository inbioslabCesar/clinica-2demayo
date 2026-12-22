<?php
/**
 * Conclusiones de la evaluación médica de una orden (diagnóstico, diagnósticos CIE-10 y recomendaciones), tal como las
 * imprime el certificado de retiro del sistema original. Se leen del resultado FINALIZADO del formato de evaluación médica.
 */
final class OcupacionalConclusiones
{
    /**
     * @return array{diagnostico_principal:string,diagnosticos:array<int,array{codigo:string,nombre:string,tipo:string}>,recomendaciones:string}|null
     */
    public static function deOrden($conn, int $ordenId): ?array
    {
        $stmt = $conn->prepare('SELECT datos_json FROM ocupacional_resultados_clinicos WHERE orden_id = ? AND estado = "finalizado" ORDER BY id DESC');
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('i', $ordenId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $datos = json_decode((string)$r['datos_json'], true);
            // La evaluación médica es la única que guarda «anamnesis».
            if (!is_array($datos) || !array_key_exists('anamnesis', $datos)) {
                continue;
            }
            $stmt->close();
            return self::desdeDatos($datos);
        }
        $stmt->close();
        return null;
    }

    public static function desdeDatos(array $datos): array
    {
        $diagnosticos = [];
        foreach ((is_array($datos['diagnosticos'] ?? null) ? $datos['diagnosticos'] : []) as $d) {
            if (!is_array($d)) {
                continue;
            }
            $nombre = trim((string)($d['nombre'] ?? $d['descripcion'] ?? ''));
            $codigo = trim((string)($d['codigo'] ?? $d['clave'] ?? ''));
            if ($nombre === '' && $codigo === '') {
                continue;
            }
            $diagnosticos[] = ['codigo' => $codigo, 'nombre' => $nombre, 'tipo' => trim((string)($d['tipo'] ?? ''))];
        }
        return [
            'diagnostico_principal' => trim((string)($datos['conclusion'] ?? '')),
            'diagnosticos' => $diagnosticos,
            'recomendaciones' => trim((string)($datos['recomendaciones'] ?? '')),
        ];
    }
}
