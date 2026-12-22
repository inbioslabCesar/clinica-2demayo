import test from "node:test";
import assert from "node:assert/strict";
import { EVAL_MED_SISTEMAS, evalMedDefaults, evalMedHallazgos, evalMedProblema } from "../../src/utils/evaluacionMedicaOcupacional.js";

test("por defecto todos los sistemas están sin hallazgos", () => {
  const d = evalMedDefaults();
  assert.equal(EVAL_MED_SISTEMAS.length, 16);
  EVAL_MED_SISTEMAS.forEach(([k]) => assert.equal(d[`sis_${k}`], "sin"));
  assert.deepEqual(evalMedHallazgos(d), []);
});

test("un sistema con hallazgos exige descripción, además de anamnesis y diagnóstico", () => {
  const d = evalMedDefaults();
  assert.match(evalMedProblema(d), /Anamnesis/);
  d.anamnesis = "Refiere buen estado de salud";
  assert.match(evalMedProblema(d), /diagnóstico/i);
  d.conclusion = "Sano";
  assert.equal(evalMedProblema(d), "");
  d.sis_columna = "con";
  assert.match(evalMedProblema(d), /Columna/);
  d.sis_columna_desc = "Escoliosis leve";
  assert.equal(evalMedProblema(d), "");
  assert.deepEqual(evalMedHallazgos(d).map((h) => h.clave), ["columna"]);
});

test("un resultado del formato anterior (examen físico + conclusión) sigue siendo válido", () => {
  assert.equal(evalMedProblema({ examen_fisico: "Normal", conclusion: "Apto" }), "");
});
