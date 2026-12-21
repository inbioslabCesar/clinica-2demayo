<?php
// Elección del valor de referencia de un parámetro de laboratorio.
//
// Cada parámetro trae varias referencias según sexo y edad (por ejemplo hemoglobina: "al nacer", "1 mes - 1 año", "adultos varones",
// "adultas mujeres"). Tomar la primera de la lista compara a una adulta contra el rango de un recién nacido y marca falsas
// alarmas. Aquí se elige la que corresponde al paciente a la fecha del examen y, cuando no se puede decidir con seguridad
// (por ejemplo, sin edad registrada y con rangos distintos), se dice que NO está determinada: el valor se muestra pero no se marca.

class LaboratorioReferencia {
    /** 'masculino', 'femenino' o '' (no se sabe / cualquiera). */
    public static function normalizarSexo($v): string {
        $s = strtolower(trim((string)$v));
        $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
        if ($s === 'm' || strpos($s, 'masc') === 0 || $s === 'hombre' || $s === 'varon') return 'masculino';
        if ($s === 'f' || strpos($s, 'fem') === 0 || $s === 'mujer') return 'femenino';
        return '';
    }

    /** Número desde texto de laboratorio: "22.5 (Al nacer)" -> 22.5; "3,5" -> 3.5; vacío -> null. */
    public static function numero($v): ?float {
        if ($v === null) return null;
        $s = str_replace(',', '.', trim((string)$v));
        if ($s === '' || !preg_match('/-?\d+(?:\.\d+)?/', $s, $m)) return null;
        return (float)$m[0];
    }

    /** Edad en años del paciente a la fecha del examen (fecha de nacimiento; si no, la edad registrada avanzada hasta esa fecha). */
    public static function edadEnAnios(array $paciente, ?string $fechaExamen): ?float {
        $fechaRef = self::fecha($fechaExamen) ?? new DateTime('today');
        $nac = self::fecha($paciente['fecha_nacimiento'] ?? null);
        if ($nac !== null) {
            if ($nac > $fechaRef) return null;
            $d = $nac->diff($fechaRef);
            return $d->y + $d->m / 12 + $d->d / 365.25;
        }
        $base = $paciente['edad'] ?? null;
        if ($base === null || $base === '' || !is_numeric($base)) return null;
        $edad = max(0.0, (float)$base);
        $unidad = strtolower(trim((string)($paciente['edad_unidad'] ?? 'años')));
        if (strpos($unidad, 'mes') === 0) $edad /= 12;
        elseif (strpos($unidad, 'd') === 0) $edad /= 365.25;
        // La edad se registró en la fecha de creación del paciente: se avanza hasta la fecha del examen.
        $registro = self::fecha($paciente['creado_en'] ?? null);
        if ($registro !== null && $registro <= $fechaRef) {
            $edad += ($fechaRef->getTimestamp() - $registro->getTimestamp()) / (365.25 * 86400);
        }
        return $edad;
    }

    private static function fecha($v): ?DateTime {
        $s = trim((string)($v ?? ''));
        if ($s === '' || strpos($s, '0000-00-00') === 0) return null;
        try {
            $d = new DateTime(substr($s, 0, 10));
        } catch (Throwable $e) {
            return null;
        }
        $d->setTime(0, 0, 0);
        return $d;
    }

    /** Texto del rango de una referencia: su "valor"; si falta, "mín - máx" a partir de los campos numéricos. */
    public static function textoReferencia(array $ref): string {
        $valor = trim((string)($ref['valor'] ?? ''));
        if ($valor !== '') return $valor;
        $min = self::numero($ref['valor_min'] ?? null);
        $max = self::numero($ref['valor_max'] ?? null);
        if ($min !== null && $max !== null) return rtrim(rtrim(number_format($min, 4, '.', ''), '0'), '.') . ' - ' . rtrim(rtrim(number_format($max, 4, '.', ''), '0'), '.');
        return '';
    }

    /**
     * Elige la referencia aplicable.
     * Con edad conocida: entre las que cuadran con el sexo y la edad, la más específica (con sexo propio antes que "cualquiera" y el
     * rango de edad más angosto). Sin edad: solo si todas las que cuadran con el sexo dicen lo mismo.
     * @param array<int,mixed> $refs referencias del parámetro
     * @return array{ref:?array,texto:string,determinada:bool,candidatas:array<int,string>}
     */
    public static function elegir(array $refs, ?string $sexo, ?float $edadAnios): array {
        $sexo = self::normalizarSexo($sexo);
        $cands = [];
        foreach (array_values($refs) as $i => $ref) {
            if (!is_array($ref)) continue;
            $texto = self::textoReferencia($ref);
            if ($texto === '') continue;
            $refSexo = self::normalizarSexo($ref['sexo'] ?? '');
            // Una referencia propia de un sexo solo vale si el paciente es de ese sexo.
            if ($refSexo !== '' && $refSexo !== $sexo) continue;
            $min = self::numero($ref['edad_min'] ?? null);
            $max = self::numero($ref['edad_max'] ?? null);
            if ($edadAnios !== null && (($min !== null && $edadAnios < $min) || ($max !== null && $edadAnios > $max))) continue;
            $span = ($min !== null && $max !== null) ? ($max - $min) : 1000.0;
            $cands[] = ['ref' => $ref, 'texto' => $texto, 'especifica' => $refSexo !== '' ? 1 : 0, 'span' => $span, 'orden' => $i];
        }
        $textos = array_values(array_unique(array_map(static fn($c) => $c['texto'], $cands)));
        if (!$cands) return ['ref' => null, 'texto' => '', 'determinada' => false, 'candidatas' => []];

        if ($edadAnios === null) {
            // Sin edad: solo se decide si todas las candidatas coinciden.
            $normal = static fn($t) => preg_replace('/\s+/', '', strtolower($t));
            $distintas = array_unique(array_map(static fn($c) => $normal($c['texto']), $cands));
            if (count($distintas) === 1) return ['ref' => $cands[0]['ref'], 'texto' => $cands[0]['texto'], 'determinada' => true, 'candidatas' => $textos];
            return ['ref' => null, 'texto' => '', 'determinada' => false, 'candidatas' => $textos];
        }

        usort($cands, static fn($a, $b) => [$b['especifica'], $a['span'], $a['orden']] <=> [$a['especifica'], $b['span'], $b['orden']]);
        $mejor = $cands[0];
        // Empate real (misma especificidad y mismo ancho) con rangos distintos: no se adivina.
        if (isset($cands[1]) && $cands[1]['especifica'] === $mejor['especifica'] && $cands[1]['span'] === $mejor['span']
            && preg_replace('/\s+/', '', strtolower($cands[1]['texto'])) !== preg_replace('/\s+/', '', strtolower($mejor['texto']))) {
            return ['ref' => null, 'texto' => '', 'determinada' => false, 'candidatas' => $textos];
        }
        return ['ref' => $mejor['ref'], 'texto' => $mejor['texto'], 'determinada' => true, 'candidatas' => $textos];
    }

    /**
     * Resolutor listo para SeguimientoClinico::resultadosLaboratorio: elige la referencia para ese paciente a la fecha del examen.
     * @param array<string,mixed> $paciente sexo, fecha_nacimiento, edad, edad_unidad, creado_en
     */
    public static function resolutorParaPaciente(array $paciente, ?string $fechaExamen): callable {
        $sexo = (string)($paciente['sexo'] ?? '');
        $edad = self::edadEnAnios($paciente, $fechaExamen);
        return static function (array $refs) use ($sexo, $edad): array {
            $r = self::elegir($refs, $sexo, $edad);
            return ['texto' => $r['texto'], 'determinada' => $r['determinada'], 'candidatas' => $r['candidatas']];
        };
    }
}
