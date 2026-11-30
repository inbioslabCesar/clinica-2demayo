// Hora real de atencion de una consulta, distinta de la hora de la cita.
// atencion_inicio_en = primera edicion real del medico; atencion_apertura_en = primera apertura de la HC (respaldo).

const ESTADOS_ABIERTOS = ['pendiente', 'falta_cancelar'];

/** Una consulta puede registrar atencion si la BD ya tiene las columnas y la consulta sigue abierta. */
export function consultaAdmiteRegistroAtencion(consulta) {
  if (!consulta || typeof consulta !== 'object') return false;
  if (!('atencion_inicio_en' in consulta) || !('atencion_apertura_en' in consulta)) return false;
  return ESTADOS_ABIERTOS.includes(String(consulta.estado || ''));
}

/**
 * Decide si un evento del formulario de la HC cuenta como "el medico empezo a escribir".
 * Solo cuentan eventos reales del usuario (isTrusted) dentro de una seccion marcada con data-hc-clinico.
 * En secciones "seleccion" (diagnosticos, medicamentos) tambien cuenta el clic en un boton u opcion.
 */
export function esEdicionClinica(evento) {
  if (!evento) return false;
  const confiable = evento.nativeEvent ? evento.nativeEvent.isTrusted : evento.isTrusted;
  if (confiable !== true) return false;
  const objetivo = evento.target;
  if (!objetivo || typeof objetivo.closest !== 'function') return false;
  const seccion = objetivo.closest('[data-hc-clinico]');
  if (!seccion) return false;
  if (evento.type === 'click') {
    if (seccion.getAttribute('data-hc-clinico') !== 'seleccion') return false;
    return Boolean(objetivo.closest('button, [role="option"], li'));
  }
  return evento.type === 'input' || evento.type === 'change';
}

function aMinutos(fecha, hora) {
  const f = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(fecha || '').trim());
  const h = /^(\d{1,2}):(\d{2})/.exec(String(hora || '').trim());
  if (!f || !h) return null;
  return Date.UTC(Number(f[1]), Number(f[2]) - 1, Number(f[3]), Number(h[1]), Number(h[2])) / 60000;
}

function partesDatetime(valor) {
  const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{1,2}):(\d{2})/.exec(String(valor || '').trim());
  return m ? { fecha: `${m[1]}-${m[2]}-${m[3]}`, hora: `${m[4].padStart(2, '0')}:${m[5]}` } : null;
}

/**
 * @returns {{ origen: 'edicion'|'apertura', fecha: string, hora: string, esperaMin: number|null }|null}
 * esperaMin = minutos entre la hora de la cita y el inicio real; null si no hay cita valida o no hubo espera.
 */
export function resolverAtencionInicio(consulta) {
  if (!consulta) return null;
  const origen = consulta.atencion_inicio_en ? 'edicion' : (consulta.atencion_apertura_en ? 'apertura' : null);
  if (!origen) return null;
  const partes = partesDatetime(origen === 'edicion' ? consulta.atencion_inicio_en : consulta.atencion_apertura_en);
  if (!partes) return null;
  const inicio = aMinutos(partes.fecha, partes.hora);
  const cita = aMinutos(consulta.fecha, consulta.hora);
  const espera = inicio !== null && cita !== null ? inicio - cita : null;
  // Una HC abierta dias despues de la cita no es "espera"; solo se informa dentro del mismo dia.
  const mismoDia = String(consulta.fecha || '').slice(0, 10) === partes.fecha;
  return { origen, fecha: partes.fecha, hora: partes.hora, esperaMin: mismoDia && espera !== null && espera > 0 ? espera : null };
}

export function formatearEspera(minutos) {
  const total = Math.round(Number(minutos) || 0);
  if (total <= 0) return '';
  const h = Math.floor(total / 60);
  const m = total % 60;
  if (h === 0) return `${m} min`;
  return m === 0 ? `${h} h` : `${h} h ${m} min`;
}

/** Ej.: "30/11/2026 12:05 (espera 2 h 5 min)"; con origen apertura agrega "al abrir la HC". */
export function textoAtencionInicio(consulta) {
  const info = resolverAtencionInicio(consulta);
  if (!info) return '';
  const [y, mes, d] = info.fecha.split('-');
  const notas = [];
  if (info.esperaMin) notas.push(`espera ${formatearEspera(info.esperaMin)}`);
  if (info.origen === 'apertura') notas.push('al abrir la HC');
  return `${d}/${mes}/${y} ${info.hora}${notas.length ? ` (${notas.join(', ')})` : ''}`;
}
