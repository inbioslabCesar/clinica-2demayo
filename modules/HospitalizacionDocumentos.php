<?php
// Documentos del egreso en HTML para el PDF (mPDF): epicrisis, informe de alta y hoja de retiro voluntario.
// Todas las hojas llevan nombre, historia clínica, servicio, número de cama y episodio de hospitalización (NTS 139, 4.2.6 y 5.3.2).

final class HospitalizacionDocumentos {
    private static function h($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
    private static function fecha(?string $f): string {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/', (string)$f, $m) ? "$m[3]/$m[2]/$m[1] $m[4]:$m[5]" : '';
    }
    private static function texto($v): string { return nl2br(self::h($v)); }
    private static function fila(string $et, $val): string {
        $val = trim((string)($val ?? ''));
        return $val === '' ? '' : '<tr><td class="et">' . self::h($et) . '</td><td>' . self::texto($val) . '</td></tr>';
    }

    private const CSS = 'body{font-family:sans-serif;font-size:10.5pt;color:#111} h1{font-size:15pt;margin:0 0 2px 0;text-align:center} h2{font-size:11pt;margin:10px 0 4px 0;border-bottom:1px solid #999}
        .sub{text-align:center;font-size:9pt;color:#444;margin-bottom:6px} table{width:100%;border-collapse:collapse} td{padding:3px 5px;vertical-align:top;border:1px solid #bbb} td.et{width:28%;background:#f2f2f2;font-weight:bold}
        .firma{margin-top:38px;text-align:center} .firma .linea{border-top:1px solid #000;width:60%;margin:0 auto;padding-top:3px} .pie{font-size:8pt;color:#555;margin-top:10px}';

    private static function edad(array $h): string {
        if (trim((string)($h['edad'] ?? '')) !== '') { return trim($h['edad'] . ' ' . ($h['edad_unidad'] ?? '')); }
        $n = strtotime((string)($h['fecha_nacimiento'] ?? ''));
        return $n ? (string)(int)floor((time() - $n) / 31557600) . ' años' : '';
    }

    /** Cabecera común: clínica y datos de identificación con servicio, cama y episodio. */
    private static function cabecera(array $d, string $titulo): string {
        $h = $d['hospitalizacion'];
        $c = $d['clinica'];
        $tipo = HospitalizacionEgreso::ETIQUETA_TIPO[$h['tipo_egreso'] ?? 'alta'] ?? 'Alta';
        return '<h1>' . self::h($titulo) . '</h1><div class="sub">' . self::h($c['nombre_clinica'] ?? '') . (!empty($c['ruc']) ? ' · RUC ' . self::h($c['ruc']) : '') . (!empty($c['direccion']) ? ' · ' . self::h($c['direccion']) : '') . '</div>'
            . '<table>'
            . self::fila('Paciente', trim($h['nombre'] . ' ' . $h['apellido']))
            . self::fila('N° de historia clínica / DNI', trim(($h['historia_clinica'] ?? '') . ' / ' . ($h['dni'] ?? ''), ' /'))
            . self::fila('Edad y sexo', trim(self::edad($h) . ' · ' . ($h['sexo'] ?? ''), ' ·'))
            . self::fila('Servicio · cama · episodio', 'Hospitalización · cama ' . $h['cama_codigo'] . ' · episodio N° ' . $h['id'])
            . self::fila('Fecha y hora de ingreso', self::fecha($h['ingreso_en']))
            . self::fila('Fecha y hora de egreso', self::fecha($h['alta_en'] ?: $h['alta_medica_en']))
            . self::fila('Estadía total', $d['dias'] . ' día(s)')
            . self::fila('Tipo de egreso', $tipo)
            . '</table>';
    }

    private static function firma(array $d, string $rotulo = 'Firma y sello del médico tratante'): string {
        $h = $d['hospitalizacion'];
        $e = $d['epicrisis'] ?? null;
        $nombre = $e['autor_nombre'] ?? trim(($h['med_nombre'] ?? '') . ' ' . ($h['med_apellido'] ?? ''));
        $cole = $e['autor_colegiatura'] ?? (trim((string)($h['med_cmp'] ?? '')) !== '' ? 'CMP ' . $h['med_cmp'] : '');
        $esp = $e['autor_especialidad'] ?? ($h['med_esp'] ?? '');
        return '<div class="firma"><div class="linea"><b>' . self::h($nombre) . '</b><br>' . self::h(trim($cole . ($esp !== '' ? ' · ' . $esp : ''), ' ·')) . '<br>' . self::h($rotulo) . '</div></div>';
    }

    private static function dxLista(array $e): string {
        $l = '<b>' . self::h(trim(($e['dx_principal_codigo'] ?? '') . ' ' . $e['dx_principal_nombre'])) . '</b> (' . self::h($e['dx_principal_tipo']) . ')';
        foreach ((array)($e['dx_secundarios'] ?? []) as $x) {
            $l .= '<br>' . self::h(trim(($x['codigo'] ?? '') . ' ' . $x['nombre'])) . ' (' . self::h($x['tipo'] ?? 'definitivo') . ')';
        }
        return $l;
    }

    public static function epicrisis(array $d): string {
        $h = $d['hospitalizacion'];
        $e = $d['epicrisis'];
        if (!$e) { throw new InvalidArgumentException('Todavía no hay epicrisis: el médico tratante debe elaborarla'); }
        $html = self::cabecera($d, 'EPICRISIS') . '<h2>Contenido</h2><table>'
            . self::fila('Diagnóstico de ingreso', $h['diagnostico'] ?: $h['motivo'])
            . '<tr><td class="et">Diagnóstico principal y secundarios (CIE-10)</td><td>' . self::dxLista($e) . '</td></tr>'
            . self::fila('Resumen: enfermedad actual, examen físico, exámenes auxiliares, evolución y tratamiento', $e['resumen'])
            . self::fila('Procedimientos terapéuticos y/o diagnósticos', $e['procedimientos'])
            . self::fila('Complicaciones', $e['complicaciones'])
            . self::fila('Tipo de alta / egreso', HospitalizacionEgreso::ETIQUETA_TIPO[$h['tipo_egreso'] ?? 'alta'] ?? '')
            . self::fila('Condición de egreso', $e['condicion_egreso'])
            . self::fila('Pronóstico', $e['pronostico'])
            . self::fila('Recomendaciones', $e['recomendaciones']);
        if (($h['tipo_egreso'] ?? '') === 'fallecimiento') {
            $html .= self::fila('Causa de muerte', $e['causa_muerte']) . self::fila('Necropsia', $e['necropsia'] === null ? '' : ((int)$e['necropsia'] === 1 ? 'Sí, se realizará' : 'No'));
        }
        if (($h['tipo_egreso'] ?? '') === 'traslado') { $html .= self::fila('IPRESS de destino', $h['destino_traslado']); }
        return $html . '</table>' . self::firma($d) . '<div class="pie">Epicrisis versión ' . (int)$e['version'] . ' · elaborada el ' . self::fecha($e['creado_en']) . '. Documento médico-legal: entrega obligatoria al paciente o su representante a su solicitud, dentro de 5 días.</div>';
    }

    /** Informe de alta: lenguaje claro y sin abreviaturas; se entrega al egreso, gratis. */
    public static function informeAlta(array $d): string {
        $h = $d['hospitalizacion'];
        $e = $d['epicrisis'];
        if (!$e) { throw new InvalidArgumentException('El informe de alta se arma con la epicrisis: el médico tratante debe elaborarla primero'); }
        return self::cabecera($d, 'INFORME DE ALTA') . '<h2>Contenido</h2><table>'
            . self::fila('Diagnóstico de ingreso', $h['diagnostico'] ?: $h['motivo'])
            . self::fila('Procedimientos efectuados', $e['procedimientos'])
            . self::fila('Tratamiento recibido', $e['resumen'])
            . '<tr><td class="et">Diagnóstico de alta</td><td>' . self::dxLista($e) . '</td></tr>'
            . self::fila('Condición al salir', $e['condicion_egreso'])
            . self::fila('Pronóstico', $e['pronostico'])
            . self::fila('Recomendaciones para el manejo de su problema de salud', $e['recomendaciones'] ?: $h['alta_indicaciones'])
            . '</table>' . self::firma($d) . '<div class="pie">Este informe se entrega gratuitamente al egreso del paciente.</div>';
    }

    /** Hoja de retiro voluntario: deja constancia de la información de riesgos y el descargo; se firma a mano (y huella si no sabe escribir). */
    public static function retiroVoluntario(array $d): string {
        $h = $d['hospitalizacion'];
        $linea = '<div style="border-bottom:1px solid #000;height:18px"></div>';
        $html = self::cabecera($d, 'HOJA DE RETIRO VOLUNTARIO')
            . '<h2>Declaración</h2><p style="text-align:justify">Se informó al paciente o a su representante legal de los <b>riesgos que implica la decisión de retirarse de la institución contra la indicación del médico</b>. '
            . 'Quien firma asume la responsabilidad de las consecuencias de esta decisión y <b>descarga de toda responsabilidad a los médicos tratantes y a la institución prestadora de servicios de salud</b>.</p>'
            . '<table>'
            . self::fila('Diagnóstico', $h['alta_diagnostico'] ?: $h['diagnostico'])
            . '<tr><td class="et">Condición de salud al momento de firmar</td><td>' . (trim((string)($h['condicion_egreso'] ?? '')) !== '' ? self::h($h['condicion_egreso']) : $linea) . '</td></tr>'
            . '<tr><td class="et">Persona responsable que solicita el alta (si no es el paciente): nombres, apellidos y DNI</td><td>' . $linea . '</td></tr>'
            . '<tr><td class="et">Paciente menor de edad: acta de entrega a padre, madre, tutor o apoderado (nombres y DNI)</td><td>' . $linea . '</td></tr>'
            . '</table>'
            . '<table style="margin-top:34px"><tr><td style="width:50%;height:90px;text-align:center;vertical-align:bottom">Firma del paciente o representante legal<br>DNI: ______________</td><td style="text-align:center;vertical-align:bottom">Huella digital (si no sabe escribir)</td></tr></table>'
            . self::firma($d, 'Firma y sello del médico que informó los riesgos');
        return $html;
    }

    /** Consentimiento informado para imprimir y firmar a mano (paciente o representante legal, con huella) y con el médico responsable. */
    public static function consentimiento(array $d, array $c): string {
        $h = $d['hospitalizacion'];
        $cl = $d['clinica'];
        $linea = '<div style="border-bottom:1px solid #000;height:20px"></div>';
        $rep = trim((string)($c['representante_nombre'] ?? ''));
        $html = '<h1>CONSENTIMIENTO INFORMADO</h1><div class="sub">' . self::h($cl['nombre_clinica'] ?? '') . (!empty($cl['ruc']) ? ' · RUC ' . self::h($cl['ruc']) : '') . (!empty($cl['direccion']) ? ' · ' . self::h($cl['direccion']) : '') . '</div>'
            . '<table>'
            . self::fila('Paciente', trim($h['nombre'] . ' ' . $h['apellido']))
            . self::fila('N° de historia clínica / DNI', trim(($h['historia_clinica'] ?? '') . ' / ' . ($h['dni'] ?? ''), ' /'))
            . self::fila('Servicio · cama · episodio', 'Hospitalización · cama ' . $h['cama_codigo'] . ' · episodio N° ' . $h['id'])
            . self::fila('Fecha y hora', self::fecha($c['emitido_en']))
            . self::fila('Intervención, procedimiento o modalidad de atención', $c['procedimiento'])
            . ($rep !== '' ? self::fila('Representante legal', trim($rep . (($c['representante_dni'] ?? '') !== '' ? ' · DNI ' . $c['representante_dni'] : '') . (($c['representante_parentesco'] ?? '') !== '' ? ' · ' . $c['representante_parentesco'] : ''))) : '')
            . '</table><h2>Información brindada al paciente</h2><table>'
            . self::fila('Descripción en términos sencillos', $c['descripcion'])
            . self::fila('Riesgos reales y potenciales', $c['riesgos'])
            . self::fila('Efectos adversos (antibióticos, analgesia y AINES, anestesia, corticoides y todo fármaco que se prevea usar)', $c['efectos_adversos'])
            . self::fila('Pronóstico', $c['pronostico'])
            . self::fila('Recomendaciones posteriores', $c['recomendaciones'])
            . '</table>'
            . '<h2>Conformidad del paciente o representante legal</h2>'
            . '<p style="text-align:justify">Declaro que el médico me informó en forma clara sobre lo anterior, que pude hacer preguntas y que otorgo mi consentimiento de manera libre, voluntaria y consciente. '
            . 'Sé que puedo negarme a recibir o continuar el tratamiento y revocar este consentimiento en cualquier momento.</p>'
            . '<table style="margin-top:6px"><tr><td style="width:34%;height:80px;text-align:center;vertical-align:bottom">Firma<br>Nombres y apellidos: ________________<br>DNI: ______________</td>'
            . '<td style="width:22%;text-align:center;vertical-align:bottom">Huella digital</td>'
            . '<td style="text-align:center;vertical-align:bottom">☐ Otorgo mi consentimiento<br>☐ NO otorgo mi consentimiento<br>(negativa al procedimiento)</td></tr></table>'
            . '<h2>Revocatoria (si corresponde)</h2><table><tr><td style="height:46px;vertical-align:bottom">Fecha: ______________ &nbsp; Firma o huella del paciente o representante y DNI: ______________________</td></tr></table>'
            . self::firma(['hospitalizacion' => $h, 'epicrisis' => ['autor_nombre' => $c['emitido_por_nombre'], 'autor_colegiatura' => $c['emitido_por_colegiatura'], 'autor_especialidad' => $c['emitido_por_especialidad']]], 'Firma y sello del médico responsable');
        return $html . '<div class="pie">Este consentimiento debe firmarse a mano (o con firma digital); la firma electrónica simple del paciente no es válida para el consentimiento informado. Se exceptúan las intervenciones de emergencia que ponen en peligro inminente la vida o la salud.</div>';
    }

    public static function css(): string { return self::CSS; }
}
