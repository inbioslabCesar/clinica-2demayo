// Lógica pura del asistente de atención (preguntas una por una): sin React ni red, con pruebas en tests/js/asistenteAtencion.test.js.

/** Suma días a una fecha YYYY-MM-DD (sin depender de la zona horaria del equipo). */
export function sumarDias(ymd, dias) {
  const m = String(ymd || "").match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (!m) return "";
  const d = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]) + Number(dias || 0)));
  return d.toISOString().slice(0, 10);
}

/** Botones de "¿Para cuándo?": hoy, mañana y pasado mañana. */
export function opcionesDia(hoy) {
  return [
    { id: "hoy", etiqueta: "Hoy", fecha: hoy },
    { id: "manana", etiqueta: "Mañana", fecha: sumarDias(hoy, 1) },
    { id: "pasado", etiqueta: "Pasado mañana", fecha: sumarDias(hoy, 2) },
  ];
}

/**
 * Tipo de consulta según el día y los turnos del médico (misma regla que "Agendar consulta").
 * Por orden de llegada no hay turnos: hoy es espontánea y otro día reservada sin turno.
 */
export function decidirTipoConsulta({ fecha, hoy, hayTurnos, ordenLlegada }) {
  const dia = String(fecha || "").slice(0, 10);
  if (!dia || dia < hoy) return { tipo: null, error: "pasada" };
  if (ordenLlegada || !hayTurnos) {
    return { tipo: dia === hoy ? "espontanea" : "reservada_sin_turno", error: "" };
  }
  return { tipo: "programada", error: "" };
}

/** Médicos: primero con quienes ya se atendió el paciente, luego los más solicitados y al final por nombre. */
export function ordenarMedicos(medicos, ranking = {}, atendidoAntes = []) {
  const prioridad = new Map((atendidoAntes || []).map((id, i) => [Number(id), i]));
  return [...(medicos || [])].sort((a, b) => {
    const pa = prioridad.has(Number(a.id)) ? prioridad.get(Number(a.id)) : Infinity;
    const pb = prioridad.has(Number(b.id)) ? prioridad.get(Number(b.id)) : Infinity;
    if (pa !== pb) return pa - pb;
    const ra = Number(ranking?.[a.id] || 0);
    const rb = Number(ranking?.[b.id] || 0);
    if (ra !== rb) return rb - ra;
    return String(a.nombre || "").localeCompare(String(b.nombre || ""));
  });
}

/** Pasos de la rama "Consulta" saltando los que no hacen falta. */
export function pasosConsulta({ tarifasDelMedico = 0, pideHora = true } = {}) {
  const pasos = ["medico"];
  if (Number(tarifasDelMedico) > 1) pasos.push("tipo");
  pasos.push("cuando");
  if (pideHora) pasos.push("hora");
  pasos.push("confirmar");
  return pasos;
}

/** Horas (HH:MM) que aún no pasaron si la fecha es hoy; el resto del día completo. */
export function horasVigentes(horas, esHoy, ahoraHm) {
  const lista = Array.from(new Set((horas || []).map((h) => String(h || "").slice(0, 5)).filter(Boolean))).sort();
  return esHoy ? lista.filter((h) => h >= String(ahoraHm || "")) : lista;
}

/**
 * Validación de la derivación a laboratorio externo de un examen (mismas reglas que el cotizador de laboratorio).
 * @returns {string} mensaje de error, o "" si está bien
 */
export function validarDerivacion(config, nombreExamen = "el examen") {
  if (!config?.derivado) return "";
  if (!String(config.laboratorio || "").trim()) return `El examen "${nombreExamen}" requiere laboratorio de referencia.`;
  if (!["monto", "porcentaje"].includes(String(config.tipo || ""))) return `El examen "${nombreExamen}" requiere elegir monto fijo o porcentaje.`;
  const valor = config.valor;
  if (valor === "" || valor === null || valor === undefined || !Number.isFinite(Number(valor)) || Number(valor) < 0) {
    return `El examen "${nombreExamen}" requiere un valor de derivación válido.`;
  }
  if (config.tipo === "porcentaje" && Number(valor) > 100) return `El porcentaje de derivación para "${nombreExamen}" no puede ser mayor a 100.`;
  return "";
}
