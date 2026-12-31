import test from "node:test";
import assert from "node:assert/strict";
import { interseccionDeHoras, opcionesHoraServicios } from "../../src/utils/horasServicios.js";

test("intersección de horas libres de varios médicos", () => {
  assert.deepEqual(interseccionDeHoras([["09:00", "10:00", "11:00"], ["10:00", "11:00", "12:00"]]), ["10:00", "11:00"]);
  assert.deepEqual(interseccionDeHoras([["09:00"], ["10:00"]]), []);
  assert.deepEqual(interseccionDeHoras([]), []);
});

test("sin turnos (ningún médico tiene o por orden de llegada) se atiende sin turno", () => {
  const datos = { 1: { disponibles: [], ocupadas: ["15:04"] }, 2: { disponibles: [], ocupadas: ["15:04", "16:10"] } };
  const r = opcionesHoraServicios({ medicosIds: [1, 2], datosPorMedico: datos });
  assert.equal(r.modo, "sinTurnos");
  assert.deepEqual(r.ocupadas.sort(), ["15:04", "16:10"]);
  assert.equal(opcionesHoraServicios({ medicosIds: [1], datosPorMedico: { 1: { disponibles: ["09:00"], ocupadas: [] } }, ordenLlegada: true }).modo, "sinTurnos");
});

test("con turnos: solo horas libres para todos los médicos que tienen turnos; hoy descarta las pasadas", () => {
  const datos = { 1: { disponibles: ["08:00", "09:00", "10:00"], ocupadas: [] }, 2: { disponibles: ["09:00", "10:00", "11:00"], ocupadas: [] }, 3: { disponibles: [], ocupadas: [] } };
  const r = opcionesHoraServicios({ medicosIds: [1, 2, 3], datosPorMedico: datos });
  assert.equal(r.modo, "turnos");
  assert.deepEqual(r.libres, ["09:00", "10:00"]); // el médico 3 no tiene turnos y no limita
  const hoy = opcionesHoraServicios({ medicosIds: [1, 2], datosPorMedico: datos, esHoy: true, ahoraHm: "09:30" });
  assert.deepEqual(hoy.libres, ["10:00"]);
});

import { buildAgendaGuardEntriesFromDetalles } from "../../src/utils/agendaGuardCotizacion.js";

test("un servicio agregado desde el asistente llega a la agenda sin bloqueos de hora (fuera de horario ni horario ocupado)", () => {
  const [entrada] = buildAgendaGuardEntriesFromDetalles([
    { servicio_tipo: "ecografia", servicio_id: 8, medico_id: 5, fecha_programada: "2026-12-31", hora_programada: "06:44", omitir_alerta_fuera_horario: 1, permitir_cruce_horario_base: 1 },
  ]);
  assert.equal(entrada.omitirAlertaFueraHorario, true);
  assert.equal(entrada.permitirCruceHorarioBase, true);
});
