/**
 * Tarifas de consulta para agendar.
 *
 * Una tarifa de consulta puede ser de un médico (medico_id) o GENERAL (sin médico): un precio único para todos.
 * La pantalla de agendar elige "médico + tarifa" de una sola lista, así que cada tarifa general se expande en una
 * entrada por médico que puede atender (misma tarifa, mismo id, distinto médico). El resto del flujo no cambia.
 *
 * Quién puede atender una consulta general:
 *   - si la tarifa tiene reglas de reparto por médico (medico_reglas_reparto), solo esos médicos
 *     (así, tras fusionar tarifas, atienden los mismos que antes);
 *   - si no tiene reglas, cualquier profesional que atienda (se excluye tipo_profesional "otro").
 * Si un médico ya tiene su propia tarifa con la misma descripción, esa prevalece y no se duplica.
 */
import { medicoTieneEspecialidad } from "./especialidadTarifa.js";

const norm = (s) => String(s || "")
  .toLowerCase()
  .normalize("NFD")
  .replace(/[̀-ͯ]/g, "")
  .replace(/\s+/g, " ")
  .trim();

export function construirTarifasConsulta(tarifas, medicos) {
  const consultas = (Array.isArray(tarifas) ? tarifas : [])
    .filter((t) => t.servicio_tipo === "consulta" && Number(t.activo) === 1);
  const especificas = consultas.filter((t) => t.medico_id);
  const generales = consultas.filter((t) => !t.medico_id);
  if (generales.length === 0) return especificas;

  const profesionales = (Array.isArray(medicos) ? medicos : [])
    .filter((m) => String(m.tipo_profesional || "medico").toLowerCase() !== "otro");

  const porGeneral = [];
  for (const g of generales) {
    const idsConRegla = (Array.isArray(g.reglas_medicos) ? g.reglas_medicos : [])
      .map((r) => Number(r.medico_id))
      .filter((id) => id > 0);
    const conRegla = idsConRegla.length > 0
      ? profesionales.filter((m) => idsConRegla.includes(Number(m.id)))
      : profesionales;
    // Una tarifa con especialidad ("Consulta Ginecología") solo la atienden los médicos que tienen esa especialidad.
    const elegibles = conRegla.filter((m) => medicoTieneEspecialidad(m, g.especialidad));

    for (const m of elegibles) {
      const yaTienePropia = especificas.some(
        (t) => Number(t.medico_id) === Number(m.id) && norm(t.descripcion) === norm(g.descripcion)
      );
      if (yaTienePropia) continue;
      porGeneral.push({
        ...g,
        medico_id: m.id,
        medico_nombre: m.nombre,
        medico_apellido: m.apellido,
        medico_especialidad: m.especialidad,
        medico_tipo_profesional: m.tipo_profesional,
        medico_abreviatura_profesional: m.abreviatura_profesional,
        medico_colegio_sigla: m.colegio_sigla,
        medico_nro_colegiatura: m.nro_colegiatura,
        es_general: true,
        // la especialidad con la que se atiende queda en la tarifa expandida (heredada de la general)
      });
    }
  }
  return [...especificas, ...porGeneral];
}
