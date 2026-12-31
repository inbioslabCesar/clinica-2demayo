import test from "node:test";
import assert from "node:assert/strict";
import { decidirTipoConsulta, horasVigentes, opcionesDia, ordenarMedicos, pasosConsulta, sumarDias } from "../../src/utils/asistenteAtencion.js";

test("suma días y arma hoy, mañana y pasado mañana", () => {
  assert.equal(sumarDias("2026-12-30", 1), "2026-12-31");
  assert.equal(sumarDias("2026-12-31", 1), "2027-01-01");
  assert.deepEqual(opcionesDia("2026-12-30").map((o) => o.fecha), ["2026-12-30", "2026-12-31", "2027-01-01"]);
});

test("tipo de consulta: con turnos es programada; sin turnos hoy es espontánea y otro día reservada sin turno", () => {
  const base = { hoy: "2026-12-30", ordenLlegada: false };
  assert.equal(decidirTipoConsulta({ ...base, fecha: "2026-12-30", hayTurnos: true }).tipo, "programada");
  assert.equal(decidirTipoConsulta({ ...base, fecha: "2026-12-30", hayTurnos: false }).tipo, "espontanea");
  assert.equal(decidirTipoConsulta({ ...base, fecha: "2026-12-31", hayTurnos: false }).tipo, "reservada_sin_turno");
});

test("tipo de consulta: por orden de llegada nunca es programada y una fecha pasada se rechaza", () => {
  const base = { hoy: "2026-12-30", ordenLlegada: true, hayTurnos: true };
  assert.equal(decidirTipoConsulta({ ...base, fecha: "2026-12-30" }).tipo, "espontanea");
  assert.equal(decidirTipoConsulta({ ...base, fecha: "2027-01-02" }).tipo, "reservada_sin_turno");
  const pasada = decidirTipoConsulta({ ...base, fecha: "2026-12-29" });
  assert.equal(pasada.tipo, null);
  assert.equal(pasada.error, "pasada");
});

test("médicos: primero con quien se atendió, luego ranking, luego nombre", () => {
  const medicos = [{ id: 1, nombre: "Zeta" }, { id: 2, nombre: "Alfa" }, { id: 3, nombre: "Beta" }, { id: 4, nombre: "Gama" }];
  const orden = ordenarMedicos(medicos, { 1: 50, 3: 10 }, [4]).map((m) => m.id);
  assert.deepEqual(orden, [4, 1, 3, 2]);
  assert.deepEqual(ordenarMedicos(medicos, {}, []).map((m) => m.id), [2, 3, 4, 1]);
});

test("pasos de consulta: salta tipo si el médico tiene una sola consulta y hora si no hace falta", () => {
  assert.deepEqual(pasosConsulta({ tarifasDelMedico: 1, pideHora: false }), ["medico", "cuando", "confirmar"]);
  assert.deepEqual(pasosConsulta({ tarifasDelMedico: 3, pideHora: true }), ["medico", "tipo", "cuando", "hora", "confirmar"]);
});

test("horas vigentes: hoy descarta las pasadas", () => {
  assert.deepEqual(horasVigentes(["08:00", "09:00:00", "18:30"], true, "09:00"), ["09:00", "18:30"]);
  assert.deepEqual(horasVigentes(["10:00", "08:00"], false, "23:00"), ["08:00", "10:00"]);
});

import { validarDerivacion } from "../../src/utils/asistenteAtencion.js";

test("derivación: sin derivar siempre es válida; derivada exige laboratorio, tipo y valor", () => {
  assert.equal(validarDerivacion({ derivado: false }, "Hemograma"), "");
  assert.match(validarDerivacion({ derivado: true, laboratorio: "", tipo: "monto", valor: 10 }, "Hemograma"), /laboratorio de referencia/);
  assert.match(validarDerivacion({ derivado: true, laboratorio: "Ref", tipo: "", valor: 10 }, "Hemograma"), /monto fijo o porcentaje/);
  assert.match(validarDerivacion({ derivado: true, laboratorio: "Ref", tipo: "monto", valor: "" }, "Hemograma"), /valor de derivación/);
  assert.match(validarDerivacion({ derivado: true, laboratorio: "Ref", tipo: "porcentaje", valor: 120 }, "Hemograma"), /mayor a 100/);
  assert.equal(validarDerivacion({ derivado: true, laboratorio: "Ref", tipo: "porcentaje", valor: 30 }, "Hemograma"), "");
});

import { buildAgendaGuardEntriesFromDetalles } from "../../src/utils/agendaGuardCotizacion.js";

test("un servicio de la Mesa pasa a la agenda marcado para no preguntar solo si el médico no tiene horario regular", () => {
  const [con] = buildAgendaGuardEntriesFromDetalles([
    { servicio_tipo: "ecografia", servicio_id: 5, medico_id: 8, fecha_programada: "2026-12-30", hora_programada: "20:00", omitir_si_sin_horario_regular: 1 },
  ]);
  assert.equal(con.omitirSiSinHorarioRegular, true);
  assert.equal(con.omitirAlertaFueraHorario, false); // no silencia la pregunta cuando el médico sí tiene horario
  const [normal] = buildAgendaGuardEntriesFromDetalles([
    { servicio_tipo: "ecografia", servicio_id: 5, medico_id: 8, fecha_programada: "2026-12-30", hora_programada: "20:00" },
  ]);
  assert.equal(normal.omitirSiSinHorarioRegular, false);
});
