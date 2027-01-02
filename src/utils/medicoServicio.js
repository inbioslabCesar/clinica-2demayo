// Médico opcional de un servicio con tarifa general (ecografía, rayos X, procedimientos, operaciones): quién puede atenderlo y en qué orden mostrarlos.
import { medicosParaTarifa } from "./especialidadTarifa.js";

/** ¿La tarifa es general (sin médico fijo) y por eso el médico se puede elegir al cotizar o asignar después en el informe? */
export function esTarifaGeneral(tarifa) {
  return Boolean(tarifa?.medico_general) && !(Number(tarifa?.medico_id || 0) > 0);
}

const nombreDe = (m) => `${m?.apellidos || m?.apellido || ""} ${m?.nombres || m?.nombre || ""}`.trim();

/**
 * Médicos que pueden atender la tarifa (mismo criterio que las pantallas clásicas: su especialidad), los más usados para ese tipo de
 * servicio primero (`ranking` = { medicoId: cantidad }) y luego por nombre.
 */
export function medicosElegiblesParaServicio(tarifa, medicos, ranking = {}) {
  return [...medicosParaTarifa(tarifa, medicos)].sort((a, b) => {
    const ra = Number(ranking?.[a.id] || 0);
    const rb = Number(ranking?.[b.id] || 0);
    if (ra !== rb) return rb - ra;
    return nombreDe(a).localeCompare(nombreDe(b));
  });
}

/** Devuelve la fila con el médico elegido puesto en su tarifa (sin tocar la original). Sin elección, la misma fila. */
export function filaConMedico(fila, medicoId) {
  const id = Number(medicoId || 0);
  if (id <= 0 || !esTarifaGeneral(fila?.tarifa)) return fila;
  return { ...fila, tarifa: { ...fila.tarifa, medico_id: id } };
}
