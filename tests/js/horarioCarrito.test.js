import test from "node:test";
import assert from "node:assert/strict";
import { aplicarHorarioAItem } from "../../src/utils/horarioCarrito.js";

test("una consulta cambia su horario en los campos y en la descripción, y pierde el 'adicional' anterior", () => {
  const item = {
    serviceType: "consulta",
    description: "Consulta médica - Dr. Prueba (2026-12-30 18:40) · Adicional autorizado",
    fechaProgramada: "2026-12-30", horaProgramada: "18:40", consultaFecha: "2026-12-30", consultaHora: "18:40",
    adicionalAutorizado: true, observacionProgramacion: "Adicional autorizado por recepción",
  };
  const r = aplicarHorarioAItem(item, "2026-12-31", "09:15");
  assert.equal(r.description, "Consulta médica - Dr. Prueba (2026-12-31 09:15)");
  assert.equal(r.horaProgramada, "09:15");
  assert.equal(r.consultaHora, "09:15");
  assert.equal(r.consultaFecha, "2026-12-31");
  assert.equal(r.adicionalAutorizado, false);
  assert.equal(r.observacionProgramacion, "");
});

test("un servicio no consulta solo cambia fecha y hora; los componentes programados de un paquete también", () => {
  const eco = aplicarHorarioAItem({ serviceType: "ecografia", description: "Eco", fechaProgramada: "2026-12-30", horaProgramada: "18:40" }, "2026-12-30", "19:00");
  assert.equal(eco.horaProgramada, "19:00");
  assert.equal(eco.consultaHora, undefined);
  const paquete = aplicarHorarioAItem({
    serviceType: "paquete", description: "Paquete", componentes: [{ fecha_programada: "2026-12-30", hora_programada: "18:40" }, { descripcion: "Lab" }],
  }, "2026-12-30", "19:30");
  assert.equal(paquete.componentes[0].hora_programada, "19:30");
  assert.equal(paquete.componentes[1].hora_programada, undefined);
});

test("sin fecha u hora válidas no cambia nada", () => {
  const item = { serviceType: "ecografia", horaProgramada: "18:40" };
  assert.equal(aplicarHorarioAItem(item, "", "19:00"), item);
});
