// Horas para agendar servicios (ecografía, rayos X, procedimientos, operaciones) de uno o varios médicos a la vez. Lógica pura, con pruebas.
import { horasVigentes } from "./asistenteAtencion.js";

/** Horas (HH:MM) que están en todas las listas. */
export function interseccionDeHoras(listas) {
  const normalizadas = (listas || []).map((l) => new Set((l || []).map((h) => String(h || "").slice(0, 5)).filter(Boolean)));
  if (normalizadas.length === 0) return [];
  const [primera, ...resto] = normalizadas;
  return Array.from(primera).filter((h) => resto.every((s) => s.has(h))).sort();
}

/**
 * Qué ofrecer al elegir la hora de varios servicios agendables.
 * @param datosPorMedico { [medicoId]: { disponibles: string[], ocupadas: string[] } }
 * Por orden de llegada, o si ningún médico tiene turnos ese día, no hay turnos: se atiende sin turno (hora de referencia).
 * Con turnos: se ofrecen solo las horas libres para todos los médicos que sí tienen turnos.
 */
export function opcionesHoraServicios({ medicosIds, datosPorMedico, ordenLlegada = false, esHoy = false, ahoraHm = "" }) {
  const ids = Array.from(new Set((medicosIds || []).map(Number).filter((n) => n > 0)));
  const ocupadas = Array.from(new Set(ids.flatMap((id) => (datosPorMedico?.[id]?.ocupadas || []).map((h) => String(h).slice(0, 5)))));
  const conTurnos = ids.filter((id) => (datosPorMedico?.[id]?.disponibles || []).length > 0);
  if (ordenLlegada || conTurnos.length === 0) return { modo: "sinTurnos", libres: [], ocupadas };
  const libres = interseccionDeHoras(conTurnos.map((id) => horasVigentes(datosPorMedico[id].disponibles, esHoy, ahoraHm)));
  return { modo: "turnos", libres, ocupadas };
}
