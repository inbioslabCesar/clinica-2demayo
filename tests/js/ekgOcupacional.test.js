import test from "node:test";
import assert from "node:assert/strict";
import { EKG_PARAMETROS, ekgDefaults, ekgProblema } from "../../src/utils/ekgOcupacional.js";

test("por defecto los parámetros van con «-» como en el formato original", () => {
  const d = ekgDefaults();
  EKG_PARAMETROS.forEach(([k]) => assert.equal(d[k], "-"));
  assert.equal(d.imagen, "");
});

test("exige ritmo real y conclusión", () => {
  const d = ekgDefaults();
  assert.match(ekgProblema(d), /ritmo/i);
  d.ritmo = "SINUSAL";
  assert.match(ekgProblema(d), /conclusión/i);
  d.conclusion = "EKG DENTRO DE LÍMITES NORMALES";
  assert.equal(ekgProblema(d), "");
});

test("rechaza una imagen demasiado grande y acepta el formato anterior", () => {
  const d = { ...ekgDefaults(), ritmo: "SINUSAL", conclusion: "Normal", imagen: "x".repeat(900001) };
  assert.match(ekgProblema(d), /imagen/i);
  assert.equal(ekgProblema({ ritmo: "Sinusal", hallazgos: "Normal", conclusion: "Normal" }), "");
});
