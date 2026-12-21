<?php
// Resultados de laboratorio completos de un examen (o de todo un día) listos para mostrar en la Historia Clínica:
// TODOS los parámetros con su valor, unidad, referencia aplicable (por sexo y edad) y estado, más los títulos/subtítulos del
// examen y los resultados de texto (cultivos, biopsias, observaciones). Solo lectura. Ver ContextoClinicoPaciente::laboratorioDelDia().

require_once __DIR__ . '/LaboratorioReferencia.php';
require_once __DIR__ . '/ContextoClinicoPaciente.php';

class LaboratorioResultadosDia {
    /** Repara texto con la codificación dañada ("ParÃ¡metro" -> "Parámetro"); si no está dañado lo devuelve igual. */
    public static function repararTexto($v): string {
        $s = (string)$v;
        if ($s === '' || !preg_match('/Ã|Â/u', $s)) return $s;
        $arreglado = @mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8');
        return (is_string($arreglado) && $arreglado !== '' && mb_check_encoding($arreglado, 'UTF-8')) ? $arreglado : $s;
    }

    /**
     * Clase de fila de un examen: 'parametro', 'titulo', 'subtitulo', 'texto' (Texto Largo / Campo) o ''.
     * Los exámenes importados con la codificación dañada traen "ParÃ¡metro", "TÃ­tulo": antes esas filas se descartaban y el examen
     * aparecía sin parámetros.
     */
    public static function tipoFila($tipo): string {
        $t = mb_strtolower(trim(self::repararTexto($tipo)), 'UTF-8');
        $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
        if ($t === '' || $t === 'parametro') return 'parametro';
        if ($t === 'titulo') return 'titulo';
        if ($t === 'subtitulo') return 'subtitulo';
        if (strpos($t, 'texto') === 0 || $t === 'campo') return 'texto';
        return '';
    }

    /** Valor cargado para un parámetro: por nombre (tal cual, sin espacios o reparado) y, si no, por código interno. */
    public static function valorDe(array $resultados, string $examId, string $nombre, string $codigo) {
        $candidatos = array_unique([$nombre, trim($nombre), self::repararTexto($nombre), trim(self::repararTexto($nombre))]);
        foreach ($candidatos as $n) {
            if ($n !== '' && array_key_exists($examId . '__' . $n, $resultados)) {
                $v = $resultados[$examId . '__' . $n];
                if (!(is_string($v) && trim($v) === '') && $v !== null) return $v;
            }
        }
        if ($codigo !== '' && array_key_exists($examId . '__' . $codigo, $resultados)) {
            $v = $resultados[$examId . '__' . $codigo];
            if (!(is_string($v) && trim($v) === '') && $v !== null) return $v;
        }
        // Último recurso: la clave guardada puede diferir solo en espacios o mayúsculas del nombre actual.
        $buscado = mb_strtolower(trim(self::repararTexto($nombre)), 'UTF-8');
        $prefijo = $examId . '__';
        if ($buscado !== '') {
            foreach ($resultados as $k => $v) {
                if (strpos((string)$k, $prefijo) !== 0) continue;
                $resto = substr((string)$k, strlen($prefijo));
                if (strpos($resto, 'param_') === 0 || strpos($resto, 'alarma_') === 0 || strpos($resto, 'seccion_') === 0 || strpos($resto, 'imprimir_') === 0) continue;
                if (mb_strtolower(trim(self::repararTexto($resto)), 'UTF-8') === $buscado && $v !== null && !(is_string($v) && trim($v) === '')) return $v;
            }
        }
        return null;
    }

    private static function texto($v): string {
        if ($v === null) return '';
        return is_scalar($v) ? trim((string)$v) : trim((string)json_encode($v, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Un examen completo.
     * @param array<string,mixed> $examen   examen de la orden (id, nombre, valores_referenciales)
     * @param array<string,mixed> $resultados resultados cargados de la orden (clave "{examId}__{parámetro}")
     * @param array<string,mixed> $paciente sexo, fecha_nacimiento, edad, edad_unidad, creado_en
     * @return array<string,mixed>
     */
    public static function examen(array $examen, array $resultados, array $paciente, ?string $fecha): array {
        $examId = (string)($examen['id'] ?? '');
        $resolutor = LaboratorioReferencia::resolutorParaPaciente($paciente, $fecha);
        $filas = [];
        $definidos = 0; $conValor = 0; $fuera = 0; $sinRef = 0; $sinValidar = 0;

        foreach ((array)($examen['valores_referenciales'] ?? []) as $def) {
            if (!is_array($def)) continue;
            $clase = self::tipoFila($def['tipo'] ?? '');
            $nombre = trim(self::repararTexto($def['nombre'] ?? ''));
            if ($clase === '' || $nombre === '') continue;
            if ($clase === 'titulo' || $clase === 'subtitulo') {
                $filas[] = ['tipo' => $clase, 'nombre' => $nombre];
                continue;
            }
            $codigo = trim((string)($def['codigo_interno'] ?? ''));
            $definidos++;
            $valor = self::valorDe($resultados, $examId, (string)($def['nombre'] ?? ''), $codigo);
            if ($valor === null) continue;   // sin resultado cargado: no se inventa una fila; se informa en el conteo
            $conValor++;
            $valorTxt = self::texto($valor);
            if ($valorTxt === '') { $conValor--; continue; }

            $validado = null; $validadoEn = null;
            if ($codigo !== '' && array_key_exists($examId . '__param_validado__' . $codigo, $resultados)) {
                $validado = (int)$resultados[$examId . '__param_validado__' . $codigo] === 1;
                $validadoEn = $resultados[$examId . '__param_validado_at__' . $codigo] ?? null;
                if (!$validado) $sinValidar++;
            }

            if ($clase === 'texto') {
                $filas[] = ['tipo' => 'texto', 'nombre' => $nombre, 'valor' => $valorTxt, 'estado' => 'texto', 'validado' => $validado, 'validado_en' => $validadoEn];
                continue;
            }

            $sel = $resolutor(array_values((array)($def['referencias'] ?? [])));
            $referencia = (string)($sel['texto'] ?? '');
            // normal | alto | bajo | sin_referencia (el parámetro no trae un rango evaluable) | referencia_no_determinada (trae
            // referencias, pero ninguna se puede aplicar con seguridad a este paciente: p. ej. sin edad registrada)
            $estado = 'sin_referencia';
            $r = $referencia !== '' ? self::rango($valorTxt, $referencia) : null;
            if ($r !== null) {
                $estado = $r['fuera'] ? ($r['sentido'] === 'alto' ? 'alto' : 'bajo') : 'normal';
                if ($r['fuera']) $fuera++;
            } elseif ($referencia === '' && !empty($sel['candidatas'])) {
                $estado = 'referencia_no_determinada';
                if (LaboratorioReferencia::numero($valorTxt) !== null) $sinRef++;
            }
            $filas[] = [
                'tipo' => 'parametro', 'nombre' => $nombre, 'valor' => $valorTxt,
                'unidad' => trim(self::repararTexto($def['unidad'] ?? '')),
                'referencia' => $referencia,
                'referencia_determinada' => (bool)($sel['determinada'] ?? false),
                'referencias' => array_values((array)($sel['candidatas'] ?? [])),
                'estado' => $estado,
                'validado' => $validado, 'validado_en' => $validadoEn,
            ];
        }

        // Títulos sin ninguna fila de resultado debajo (hasta el siguiente título del mismo o mayor nivel) no aportan nada.
        $filas = self::podarTitulos($filas);

        return [
            'id' => $examId !== '' ? $examId : null,
            'nombre' => trim(self::repararTexto($examen['nombre'] ?? 'Examen')),
            'estado' => $conValor === 0 ? 'sin_resultados' : ($conValor < $definidos ? 'parcial' : 'completo'),
            'total_definidos' => $definidos,
            'total_con_resultado' => $conValor,
            'fuera_de_rango' => $fuera,
            'sin_referencia' => $sinRef,
            'sin_validar' => $sinValidar,
            'filas' => $filas,
        ];
    }

    /** Valor numérico contra una referencia ("70 - 110", "< 200"). null si no se puede evaluar. */
    private static function rango($valor, string $referencia): ?array {
        return ContextoClinicoPaciente::fueraDeRango($valor, $referencia);
    }

    /** @param array<int,array<string,mixed>> $filas */
    private static function podarTitulos(array $filas): array {
        $nivel = static fn($f) => $f['tipo'] === 'titulo' ? 1 : ($f['tipo'] === 'subtitulo' ? 2 : 3);
        $salida = [];
        $n = count($filas);
        for ($i = 0; $i < $n; $i++) {
            $f = $filas[$i];
            if ($nivel($f) === 3) { $salida[] = $f; continue; }
            $mio = $nivel($f);
            $tiene = false;
            for ($j = $i + 1; $j < $n; $j++) {
                if ($nivel($filas[$j]) <= $mio) break;
                if ($nivel($filas[$j]) === 3) { $tiene = true; break; }
            }
            if ($tiene) $salida[] = $f;
        }
        return $salida;
    }
}
