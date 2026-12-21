// Especialidad de una tarifa de consulta y médicos que la pueden atender (lógica pura, con pruebas en tests/js/especialidad_tarifa.test.mjs).
// Una tarifa de consulta puede llevar una especialidad ("Consulta Ginecología"): al cotizar o agendar solo se ofrecen los médicos que la
// tienen y la consulta se atiende con esa especialidad. Sin especialidad en la tarifa, todo funciona como siempre.

const k = (s) => String(s ?? "").replace(/\s+/g, " ").trim().toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "");

/** Nombres de las especialidades de un médico (de su lista; si no la trae, la única "especialidad" de siempre). */
export function especialidadesDelMedico(medico) {
  const lista = Array.isArray(medico?.especialidades) && medico.especialidades.length
    ? medico.especialidades.map((e) => e?.especialidad)
    : [medico?.especialidad];
  return lista.map((e) => String(e ?? "").trim()).filter(Boolean);
}

export function medicoTieneEspecialidad(medico, especialidad) {
  const buscada = k(especialidad);
  if (!buscada) return true;
  return especialidadesDelMedico(medico).some((e) => k(e) === buscada);
}

/** Médicos que pueden atender esa tarifa: todos si no tiene especialidad; si la tiene, solo quienes la tienen. */
export function medicosParaTarifa(tarifa, medicos) {
  const lista = Array.isArray(medicos) ? medicos : [];
  const esp = String(tarifa?.especialidad ?? "").trim();
  return esp ? lista.filter((m) => medicoTieneEspecialidad(m, esp)) : lista;
}

/** Opciones del selector "Especialidad" de una tarifa: las del médico elegido o, en una general, todas las de la clínica. */
export function opcionesEspecialidadTarifa(medicoId, medicos) {
  const lista = Array.isArray(medicos) ? medicos : [];
  const id = Number(medicoId);
  const medico = Number.isFinite(id) && id > 0 ? lista.find((m) => Number(m.id) === id) : null;
  const fuente = medico ? [medico] : lista;
  const vistas = new Map();
  for (const m of fuente) for (const e of especialidadesDelMedico(m)) if (!vistas.has(k(e))) vistas.set(k(e), e);
  return [...vistas.values()].sort((a, b) => k(a).localeCompare(k(b)));
}

/**
 * Especialidades de la clínica que el médico elegido aún NO tiene: se pueden elegir en la tarifa y, al guardar, se le agregan
 * (así no hace falta saber que antes había que añadirlas en la ficha del médico). Solo con un médico concreto.
 */
export function opcionesAgregablesTarifa(medicoId, medicos) {
  const id = Number(medicoId);
  if (!Number.isFinite(id) || id <= 0) return [];
  const propias = new Set(opcionesEspecialidadTarifa(id, medicos).map(k));
  return opcionesEspecialidadTarifa("general", medicos).filter((e) => !propias.has(k(e)));
}

/** ¿La especialidad elegida es de las que hay que agregar al médico? */
export function esEspecialidadAgregable(medicoId, medicos, especialidad) {
  const buscada = k(especialidad);
  return buscada !== "" && opcionesAgregablesTarifa(medicoId, medicos).some((e) => k(e) === buscada);
}

/** ¿La especialidad elegida sigue siendo válida al cambiar de médico? Si no, se limpia. */
export function especialidadValidaPara(medicoId, medicos, especialidad) {
  if (!String(especialidad ?? "").trim()) return "";
  return opcionesEspecialidadTarifa(medicoId, medicos).some((e) => k(e) === k(especialidad)) ? especialidad : "";
}

/**
 * Tarifa de consulta para un médico y una especialidad (agenda): primero la propia del médico con esa especialidad, luego una general con
 * esa especialidad y, si no hay ninguna, la de siempre (la propia del médico y, si no, la general).
 */
export function elegirTarifaConsulta(tarifas, medicoId, especialidad) {
  const lista = (Array.isArray(tarifas) ? tarifas : []).filter((t) => String(t?.servicio_tipo) === "consulta" && Number(t?.activo) === 1);
  const id = Number(medicoId);
  const propia = (t) => Number(t.medico_id) === id;
  const general = (t) => !t.medico_id || Number(t.medico_id) === 0;
  const esp = k(especialidad);
  if (esp) {
    const conEsp = lista.filter((t) => k(t.especialidad) === esp);
    const hallada = conEsp.find(propia) || conEsp.find(general);
    if (hallada) return hallada;
  }
  return lista.find(propia) || lista.find(general) || null;
}

/**
 * Tarifa de consulta que corresponde a lo elegido en pantalla. Si el usuario eligió una entrada concreta de la lista (médico + tarifa),
 * esa es la tarifa —un médico puede tener varias consultas, p. ej. "Medicina General" y "Ginecología" con precios distintos—; si no, se
 * decide por la especialidad y, por último, como siempre.
 */
export function resolverTarifaSeleccionada(tarifas, medicoId, tarifaId, especialidad = "") {
  const lista = Array.isArray(tarifas) ? tarifas : [];
  const tid = Number(tarifaId);
  if (Number.isFinite(tid) && tid > 0) {
    const elegida = lista.find((t) => Number(t?.id) === tid && Number(t?.medico_id) === Number(medicoId) && Number(t?.activo ?? 1) === 1);
    if (elegida) return elegida;
  }
  return elegirTarifaConsulta(lista, medicoId, especialidad);
}

/**
 * Consultas de un médico que tiene VARIAS consultas activas y esta no lleva especialidad: la HC de esa consulta se abrirá con la
 * plantilla de la principal del médico (p. ej. "Medicina General" de un ginecólogo abre como Ginecología). Devuelve los ids a avisar.
 */
export function consultasSinEspecialidadAmbiguas(tarifas) {
  const consultas = (Array.isArray(tarifas) ? tarifas : []).filter((t) => String(t?.servicio_tipo) === "consulta" && Number(t?.activo ?? 1) === 1 && Number(t?.medico_id) > 0);
  const porMedico = new Map();
  for (const t of consultas) porMedico.set(Number(t.medico_id), (porMedico.get(Number(t.medico_id)) || 0) + 1);
  return new Set(consultas.filter((t) => porMedico.get(Number(t.medico_id)) > 1 && !String(t.especialidad ?? "").trim()).map((t) => Number(t.id)));
}

export function etiquetaEspecialidadTarifa(tarifa) {
  const esp = String(tarifa?.especialidad ?? "").trim();
  return esp ? `Especialidad: ${esp}` : "";
}
