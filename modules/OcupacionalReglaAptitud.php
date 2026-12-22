<?php
/**
 * Regla de aptitud de Salud Ocupacional (iteración 1).
 * Ver docs/2026-12-22_ocupacional_iteracion1_estados_aptitud_confidencialidad.md
 *
 * Funciones PURAS (sin base de datos): reciben los exámenes de una orden y el modo de la regla y dicen si se puede dar el
 * dictamen. Las usan la API y las pruebas.
 *
 * Modos:
 *  - libre:    no revisa nada (comportamiento anterior).
 *  - aviso:    con exámenes obligatorios sin estado final se detiene y pide un MOTIVO escrito para continuar.
 *  - estricta: con exámenes obligatorios sin estado final no se permite el dictamen.
 */
final class OcupacionalReglaAptitud
{
    public const MODOS = ['libre', 'aviso', 'estricta'];
    /** Estados en los que un examen se considera resuelto. */
    public const ESTADOS_FINALES = ['realizado', 'convalidado', 'exonerado', 'no_aplica'];
    /** Estados nuevos que se pueden marcar a mano (realizado solo se obtiene al finalizar el resultado clínico). */
    public const ESTADOS_MANUALES = ['pendiente', 'en_proceso', 'observado', 'referido', 'convalidado', 'exonerado', 'no_aplica'];
    public const MOTIVO_MIN = 10;

    public static function normalizarModo($valor, string $defecto = 'libre'): string
    {
        $v = strtolower(trim((string)$valor));
        return in_array($v, self::MODOS, true) ? $v : $defecto;
    }

    public static function motivoValido($motivo): bool
    {
        return mb_strlen(trim((string)$motivo), 'UTF-8') >= self::MOTIVO_MIN;
    }

    /**
     * ¿El examen está resuelto? `realizado` solo cuenta si su resultado clínico está finalizado
     * (resultado_finalizado = false lo descarta; null = no aplica formato clínico).
     */
    public static function esFinal(array $detalle): bool
    {
        $estado = (string)($detalle['estado_ejecucion'] ?? 'pendiente');
        if (!in_array($estado, self::ESTADOS_FINALES, true)) {
            return false;
        }
        if ($estado === 'realizado' && array_key_exists('resultado_finalizado', $detalle) && $detalle['resultado_finalizado'] !== null) {
            return (bool)$detalle['resultado_finalizado'];
        }
        // Convalidado exige el documento del examen externo (sin dato = instalaciones sin esa columna, se acepta).
        if ($estado === 'convalidado' && array_key_exists('tiene_documento', $detalle) && $detalle['tiene_documento'] !== null) {
            return (bool)$detalle['tiene_documento'];
        }
        return true;
    }

    public static function esObligatorio(array $detalle): bool
    {
        // Sin dato (instalaciones sin la migración) = obligatorio, como siempre.
        return !array_key_exists('obligatorio', $detalle) || $detalle['obligatorio'] === null || (int)$detalle['obligatorio'] === 1;
    }

    /**
     * @param array<int,array<string,mixed>> $detalles filas con id, examen_descripcion, estado_ejecucion, obligatorio, resultado_finalizado
     * @return array{modo:string,total_obligatorios:int,finales:int,pendientes:array,bloquea:bool,requiere_motivo:bool,cumple:bool}
     */
    public static function evaluar(array $detalles, string $modo): array
    {
        $modo = self::normalizarModo($modo);
        $totalObligatorios = 0;
        $finales = 0;
        $pendientes = [];
        foreach ($detalles as $d) {
            if (!is_array($d) || !self::esObligatorio($d)) {
                continue;
            }
            $totalObligatorios++;
            if (self::esFinal($d)) {
                $finales++;
                continue;
            }
            $pendientes[] = [
                'id' => (int)($d['id'] ?? 0),
                'descripcion' => (string)($d['examen_descripcion'] ?? ''),
                'estado' => (string)($d['estado_ejecucion'] ?? 'pendiente') === 'convalidado' ? 'convalidado sin documento' : (string)($d['estado_ejecucion'] ?? 'pendiente'),
            ];
        }
        $hayPendientes = count($pendientes) > 0;
        return [
            'modo' => $modo,
            'total_obligatorios' => $totalObligatorios,
            'finales' => $finales,
            'pendientes' => $pendientes,
            'bloquea' => $modo === 'estricta' && $hayPendientes,
            'requiere_motivo' => $modo === 'aviso' && $hayPendientes,
            'cumple' => !$hayPendientes,
        ];
    }

    /**
     * Estado sugerido de la orden según sus exámenes (no decide `observada`, `cerrada` ni `anulada`).
     * completada = todos los exámenes OBLIGATORIOS resueltos; en_proceso = hay avance; emitida = sin avance.
     */
    public static function estadoOrdenSugerido(array $detalles): string
    {
        $total = count($detalles);
        if ($total === 0) {
            return 'emitida';
        }
        $obligatorios = array_values(array_filter($detalles, fn($d) => is_array($d) && self::esObligatorio($d)));
        $base = $obligatorios ?: $detalles; // si ninguno es obligatorio, se exige todo (comportamiento seguro)
        $todosFinales = true;
        foreach ($base as $d) {
            if (!self::esFinal($d)) {
                $todosFinales = false;
                break;
            }
        }
        if ($todosFinales) {
            return 'completada';
        }
        foreach ($detalles as $d) {
            if (is_array($d) && (string)($d['estado_ejecucion'] ?? 'pendiente') !== 'pendiente') {
                return 'en_proceso';
            }
        }
        return 'emitida';
    }

    /**
     * Datos mínimos que exige cada estado manual nuevo. Devuelve el mensaje de error o '' si está completo.
     */
    public static function validarDatosEstado(string $estado, array $datos): string
    {
        $centro = trim((string)($datos['centro'] ?? ''));
        $motivo = trim((string)($datos['motivo'] ?? ''));
        $fecha = trim((string)($datos['fecha_evento'] ?? ''));
        switch ($estado) {
            case 'referido':
                if ($centro === '') return 'Indique el centro al que se refiere el examen';
                return '';
            case 'convalidado':
                if ($centro === '') return 'Indique el centro donde se realizó el examen convalidado';
                if ($fecha === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) return 'Indique la fecha del resultado convalidado (AAAA-MM-DD)';
                return '';
            case 'exonerado':
            case 'no_aplica':
                if (!self::motivoValido($motivo)) return 'Este estado requiere un motivo escrito de al menos ' . self::MOTIVO_MIN . ' caracteres';
                return '';
            case 'observado':
                if ($motivo === '' && trim((string)($datos['observacion'] ?? '')) === '') return 'La observación es obligatoria para marcar un examen como observado';
                return '';
            default:
                return '';
        }
    }
}
