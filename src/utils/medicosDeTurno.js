// Médicos "de turno" (con horario cargado para la fecha): orden, marca y fichas por especialidad. Lógica pura, con pruebas.

/** Texto del horario de turno ("08:00–14:00", "08:00–12:00 y 16:00–20:00") y si el médico atiende ahora (la hora actual cae en un bloque). */
export function resumenTurno(bloques, ahoraHm = "") {
  const lista = Array.isArray(bloques) ? bloques.filter((b) => b?.inicio && b?.fin) : [];
  if (lista.length === 0) return { texto: "", ahora: false };
  const ahora = Boolean(ahoraHm) && lista.some((b) => String(ahoraHm) >= String(b.inicio).slice(0, 5) && String(ahoraHm) < String(b.fin).slice(0, 5));
  return { texto: lista.map((b) => `${String(b.inicio).slice(0, 5)}–${String(b.fin).slice(0, 5)}`).join(" y "), ahora };
}

/**
 * Pone primero a los médicos de turno sin alterar el orden que ya traían (atendió antes, más usados, nombre).
 * `deTurno` = { [medicoId]: bloques[] }. Si nadie está de turno, devuelve la lista igual.
 */
export function ordenarPorTurno(medicos, deTurno = {}) {
  const lista = Array.isArray(medicos) ? medicos : [];
  const enTurno = (m) => Array.isArray(deTurno?.[m.id]) && deTurno[m.id].length > 0;
  const primeros = lista.filter(enTurno);
  const resto = lista.filter((m) => !enTurno(m));
  return { lista: [...primeros, ...resto], cantidadDeTurno: primeros.length };
}

const clave = (v) => String(v ?? "").toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "").trim();

/** Fichas por especialidad: una por cada especialidad distinta, con cuántos médicos la tienen; las más numerosas primero. */
export function especialidadesDeMedicos(medicos) {
  const mapa = new Map();
  for (const m of Array.isArray(medicos) ? medicos : []) {
    const etiqueta = String(m?.especialidad ?? "").trim();
    if (!etiqueta) continue;
    const k = clave(etiqueta);
    const previo = mapa.get(k) || { clave: k, etiqueta, cantidad: 0 };
    previo.cantidad += 1;
    mapa.set(k, previo);
  }
  return [...mapa.values()].sort((a, b) => b.cantidad - a.cantidad || a.etiqueta.localeCompare(b.etiqueta));
}

export function coincideEspecialidad(medico, claveEspecialidad) {
  return !claveEspecialidad || clave(medico?.especialidad) === claveEspecialidad;
}
