import test from "node:test";
import assert from "node:assert/strict";
import { DERMATO_PREGUNTAS_MEDICO, DERMATO_PREGUNTAS_TRABAJADOR, dermatoDefaults, dermatoPositivas, dermatoProblema } from "../../src/utils/dermatologicoOcupacional.js";

test("la ficha tiene 11 preguntas del trabajador y 2 del médico, todas «NO» por defecto", () => {
  const d = dermatoDefaults();
  assert.equal(DERMATO_PREGUNTAS_TRABAJADOR.length, 11);
  assert.equal(DERMATO_PREGUNTAS_MEDICO.length, 2);
  [...DERMATO_PREGUNTAS_TRABAJADOR, ...DERMATO_PREGUNTAS_MEDICO].forEach(([k]) => assert.equal(d[k], "NO"));
  assert.equal(dermatoProblema(d), "");
});

test("una respuesta positiva del trabajador exige describirla", () => {
  const d = dermatoDefaults();
  d.p6 = "SI";
  assert.deepEqual(dermatoPositivas(d).map(([k]) => k), ["p6"]);
  assert.match(dermatoProblema(d), /Describa/);
  d.respuesta = "Comezón en antebrazos desde hace 2 semanas";
  assert.equal(dermatoProblema(d), "");
});

test("exige que todas las preguntas tengan respuesta", () => {
  const d = dermatoDefaults();
  d.p3 = "";
  assert.match(dermatoProblema(d), /todas las preguntas/);
});
