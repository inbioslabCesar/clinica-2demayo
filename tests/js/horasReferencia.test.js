import test from "node:test";
import assert from "node:assert/strict";
import { horasReferencia, rangoBloqueDefecto } from "../../src/utils/horarioAtencion.js";

test("horasReferencia parte de la apertura y reparte hasta 6 horas", () => {
  const h = horasReferencia({ inicio: "07:00", fin: "20:00" });
  assert.equal(h[0], "07:00");
  assert.equal(h.length, 6);
  assert.deepEqual(h, [...h].sort());
});
test("horasReferencia con horario corto o inválido", () => {
  assert.deepEqual(horasReferencia({ inicio: "08:00", fin: "10:00" }), ["08:00", "09:00"]);
  assert.deepEqual(horasReferencia({ inicio: "08:00", fin: "08:30" }), ["08:00"]);
  assert.equal(horasReferencia(null)[0], "07:00");
});
test("rangoBloqueDefecto usa la apertura y no pasa del cierre", () => {
  assert.deepEqual(rangoBloqueDefecto({ inicio: "07:00", fin: "20:00" }), { inicio: "07:00", fin: "11:00" });
  assert.deepEqual(rangoBloqueDefecto({ inicio: "07:00", fin: "09:00" }), { inicio: "07:00", fin: "09:00" });
});

import { agruparPorHora } from "../../src/utils/horasServicios.js";
test("agruparPorHora agrupa por hora y ordena sin repetir", () => {
  const g = agruparPorHora(["08:05", "07:55", "08:00", "08:05"]);
  assert.deepEqual(g, [{ hora: "07", minutos: ["07:55"] }, { hora: "08", minutos: ["08:00", "08:05"] }]);
});
