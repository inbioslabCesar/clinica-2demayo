<?php
/**
 * Encabezado «estilo Dorcas» del informe de imagenología (opcional, por plantilla).
 *
 * Vive en estructura_json.encabezado_pdf de la plantilla; las plantillas que no lo traen (todas las de otras
 * clínicas) conservan el encabezado del sistema exactamente como siempre.
 *
 *   {"estilo":"dorcas","linea_superior":"Ultrasonido avanzado","titulo":"MORFOLOGIA FETAL",
 *    "logo_izq_asset_id":12,"logo_der_asset_id":13}
 *
 * Con logo derecho (estudios fetales: «Medicina Fetal»):  logo izquierdo + logo derecho arriba y el banner debajo del izquierdo.
 * Sin logo derecho (pélvico, mama…): el banner pasa a ese lado derecho, como en el original.
 */

const IMG_ENC_COLOR_BARRA = '#126C95';
const IMG_ENC_COLOR_LINEA = '#1f3a5f';
const IMG_ENC_COLOR_TITULO = '#0b1f66';

/** Devuelve la configuración limpia o null si la plantilla no usa el encabezado estilo Dorcas. */
function img_encabezado_normalizar($raw): ?array {
    if (!is_array($raw) || strtolower(trim((string)($raw['estilo'] ?? ''))) !== 'dorcas') {
        return null;
    }
    $corto = static function ($v, int $max): string {
        $s = trim((string)$v);
        return mb_strlen($s, 'UTF-8') > $max ? mb_substr($s, 0, $max, 'UTF-8') : $s;
    };
    return [
        'estilo' => 'dorcas',
        'linea_superior' => $corto($raw['linea_superior'] ?? '', 80),
        'titulo' => $corto($raw['titulo'] ?? '', 120),
        'logo_izq_asset_id' => max(0, (int)($raw['logo_izq_asset_id'] ?? 0)),
        'logo_der_asset_id' => max(0, (int)($raw['logo_der_asset_id'] ?? 0)),
    ];
}

function img_encabezado_esc($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/** Bloque banner: barra vertical, línea superior fina y título en mayúsculas. */
function img_encabezado_bloque_titulo(array $enc, bool $barras_ambos_lados): string {
    $titulo = mb_strtoupper(trim((string)($enc['titulo'] ?? '')), 'UTF-8');
    $linea = trim((string)($enc['linea_superior'] ?? ''));
    if ($titulo === '' && $linea === '') return '';
    $barra = '<td style="width:1.4mm;background-color:' . IMG_ENC_COLOR_BARRA . ';">&nbsp;</td>';
    $texto = '<td style="padding:1.8mm 4mm;text-align:' . ($barras_ambos_lados ? 'center' : 'left') . ';">'
        . ($linea !== '' ? '<div style="font-size:11px;color:' . IMG_ENC_COLOR_LINEA . ';">' . img_encabezado_esc($linea) . '</div>' : '')
        . ($titulo !== '' ? '<div style="font-size:18px;font-weight:bold;color:' . IMG_ENC_COLOR_TITULO . ';">' . img_encabezado_esc($titulo) . '</div>' : '')
        . '</td>';
    return '<table style="border-collapse:collapse;"><tr>' . $barra . $texto . ($barras_ambos_lados ? $barra : '') . '</tr></table>';
}

/**
 * HTML del encabezado. $logoIzq / $logoDer son data-URI (o ruta) ya resueltos; $logoClinica es el de la configuración,
 * que se usa si la plantilla no trae logo izquierdo propio; $nombreClinica es el último recurso (texto).
 */
function img_encabezado_html(array $enc, string $logoIzq, string $logoDer, string $logoClinica = '', string $nombreClinica = ''): string {
    $izq = $logoIzq !== '' ? $logoIzq : $logoClinica;
    $celdaIzq = $izq !== ''
        ? '<img src="' . img_encabezado_esc($izq) . '" style="height:19mm;" />'
        : '<div style="font-size:20px;font-weight:bold;color:' . IMG_ENC_COLOR_TITULO . ';">' . img_encabezado_esc($nombreClinica) . '</div>';

    if ($logoDer !== '') {
        // Con logo derecho: logos arriba y el banner debajo del logo izquierdo.
        $banner = img_encabezado_bloque_titulo($enc, true);
        return '<table style="width:100%;border-collapse:collapse;"><tr>'
            . '<td style="width:62%;vertical-align:middle;">' . $celdaIzq . '</td>'
            . '<td style="width:38%;text-align:right;vertical-align:middle;"><img src="' . img_encabezado_esc($logoDer) . '" style="height:16mm;" /></td>'
            . '</tr></table>'
            . ($banner !== '' ? '<div style="margin:2mm 0 0 2mm;">' . $banner . '</div>' : '')
            . '<div style="height:5mm;"></div>';
    }
    // Sin logo derecho: el banner ocupa ese lado.
    $banner = img_encabezado_bloque_titulo($enc, false);
    return '<table style="width:100%;border-collapse:collapse;"><tr>'
        . '<td style="width:55%;vertical-align:middle;">' . $celdaIzq . '</td>'
        . '<td style="width:45%;vertical-align:middle;text-align:right;">'
        . ($banner !== '' ? '<table style="border-collapse:collapse;margin-left:auto;"><tr><td>' . $banner . '</td></tr></table>' : '')
        . '</td></tr></table><div style="height:5mm;"></div>';
}
