<?php
/**
 * Vigencia de las evaluaciones ocupacionales y aviso de vencimiento por WhatsApp (funciones PURAS, sin base de datos).
 * La vigencia = fecha de la evaluación + N meses (configurable). Estados: vencido / por_vencer / vigente.
 */
final class OcupacionalVigencia
{
    public const MESES_DEFECTO = 12;
    public const DIAS_AVISO_DEFECTO = 30;
    public const PLANTILLA_DEFECTO = 'Estimado(a) {contacto}: la evaluación ocupacional de {trabajador} ({tipo}) {estado_texto} el {fecha}. Para programar su reevaluación comuníquese con {clinica}.';

    public static function normalizarMeses($valor): int
    {
        $n = (int)$valor;
        return ($n >= 1 && $n <= 60) ? $n : self::MESES_DEFECTO;
    }

    public static function normalizarDiasAviso($valor): int
    {
        $n = (int)$valor;
        return ($n >= 1 && $n <= 180) ? $n : self::DIAS_AVISO_DEFECTO;
    }

    /** Fecha (YYYY-MM-DD) en que vence una evaluación hecha en $fechaEvaluacion, o '' si la fecha no es válida. */
    public static function fechaVencimiento(string $fechaEvaluacion, int $meses): string
    {
        $d = DateTime::createFromFormat('Y-m-d', substr(trim($fechaEvaluacion), 0, 10));
        if (!$d || $d->format('Y-m-d') !== substr(trim($fechaEvaluacion), 0, 10)) {
            return '';
        }
        $dia = (int)$d->format('j');
        $d->modify('first day of this month')->modify('+' . max(1, $meses) . ' months');
        $ultimo = (int)$d->format('t');
        $d->setDate((int)$d->format('Y'), (int)$d->format('n'), min($dia, $ultimo));
        return $d->format('Y-m-d');
    }

    /** Días que faltan (negativo = ya venció). */
    public static function diasRestantes(string $vence, string $hoy): int
    {
        $a = DateTime::createFromFormat('Y-m-d', $vence);
        $b = DateTime::createFromFormat('Y-m-d', $hoy);
        if (!$a || !$b) {
            return 0;
        }
        return (int)$b->diff($a)->format('%r%a');
    }

    public static function clasificar(int $dias, int $diasAviso): string
    {
        if ($dias < 0) {
            return 'vencido';
        }
        return $dias <= $diasAviso ? 'por_vencer' : 'vigente';
    }

    /** Teléfono para wa.me (solo dígitos; 9 dígitos = móvil de Perú → antepone 51). '' si no sirve. */
    public static function normalizarTelefono(string $telefono): string
    {
        $t = preg_replace('/\D+/', '', $telefono) ?? '';
        if (strlen($t) === 9) {
            $t = '51' . $t;
        }
        return strlen($t) >= 11 ? $t : '';
    }

    public static function urlWhatsapp(string $telefono, string $mensaje): string
    {
        $t = self::normalizarTelefono($telefono);
        return $t === '' ? '' : 'https://wa.me/' . $t . '?text=' . rawurlencode($mensaje);
    }

    /** Primer teléfono utilizable entre varios candidatos. */
    public static function primerTelefono(array $candidatos): string
    {
        foreach ($candidatos as $c) {
            $n = self::normalizarTelefono((string)$c);
            if ($n !== '') {
                return $n;
            }
        }
        return '';
    }

    /** Reemplaza {variables} de la plantilla; las que no existen quedan vacías. */
    public static function renderPlantilla(string $plantilla, array $vars): string
    {
        $plantilla = trim($plantilla) !== '' ? $plantilla : self::PLANTILLA_DEFECTO;
        return trim((string)preg_replace('/\s{2,}/', ' ', (string)preg_replace_callback('/\{([a-z_]+)\}/', function ($m) use ($vars) {
            return (string)($vars[$m[1]] ?? '');
        }, $plantilla)));
    }

    public static function fechaLegible(string $fecha): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $fecha, $m) ? $m[3] . '/' . $m[2] . '/' . $m[1] : $fecha;
    }
}
