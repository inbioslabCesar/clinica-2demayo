import test from "node:test";
import assert from "node:assert/strict";
import { ALTURA_ANTECEDENTES, ALTURA_PRUEBAS, alturaAlertas, alturaDefaults, alturaProblema } from "../../src/utils/alturaOcupacional.js";

test("hay 22 antecedentes y 12 pruebas, con valores normales y APTO por defecto", () => {
  const d = alturaDefaults();
  assert.equal(ALTURA_ANTECEDENTES.length, 22);
  assert.equal(ALTURA_PRUEBAS.length, 12);
  assert.equal(d.timpanos, "NORMAL");
  assert.equal(d.romberg, "NEGATIVO");
  assert.equal(d.condicion, "APTO");
  assert.equal(alturaProblema(d), "");
});

test("la medicación «SI» exige descripción y cada prueba debe tener un valor válido", () => {
  const d = alturaDefaults();
  d.permanente = "SI";
  assert.match(alturaProblema(d), /permanente/);
  d.permanente_desc = "Losartán 50 mg";
  assert.equal(alturaProblema(d), "");
  d.romberg = "NORMAL";
  assert.match(alturaProblema(d), /Romberg/);
});

test("las alertas ignoran los entrenamientos (favorables) y listan lo alterado", () => {
  const d = alturaDefaults();
  d.primeros = "SI";
  d.altura = "SI";
  assert.deepEqual(alturaAlertas(d), { antecedentes: [], pruebas: [] });
  d.acrofobia = "SI";
  d.marcha = "ANORMAL";
  d.nistagmus = "POSITIVO";
  assert.deepEqual(alturaAlertas(d), { antecedentes: ["Acrofobia"], pruebas: ["Marcha", "Nistagmus"] });
});
