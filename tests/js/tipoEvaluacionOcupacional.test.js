import test from "node:test";
import assert from "node:assert/strict";
import { clasificarTipoEvaluacion } from "../../src/utils/tipoEvaluacionOcupacional.js";

test("reconoce los códigos del sistema original y los de instalaciones nuevas", () => {
  assert.equal(clasificarTipoEvaluacion({ codigo: "PRE" }), "pre");
  assert.equal(clasificarTipoEvaluacion({ codigo: "PER" }), "periodico");
  assert.equal(clasificarTipoEvaluacion({ codigo: "POST" }), "retiro");
  assert.equal(clasificarTipoEvaluacion({ codigo: "PERI" }), "periodico");
  assert.equal(clasificarTipoEvaluacion({ codigo: "RET" }), "retiro");
});

test("reconoce por nombre aunque el código sea otro", () => {
  assert.equal(clasificarTipoEvaluacion({ codigo: "X1", nombre: "POST OCUPACIONAL" }), "retiro");
  assert.equal(clasificarTipoEvaluacion({ codigo: "X2", nombre: "Evaluación de Retiro" }), "retiro");
  assert.equal(clasificarTipoEvaluacion({ codigo: "X3", nombre: "PERIÓDICO" }), "periodico");
  assert.equal(clasificarTipoEvaluacion({ codigo: "X4", nombre: "PRE OCUPACIONAL" }), "pre");
  assert.equal(clasificarTipoEvaluacion({ codigo: "X5", nombre: "Otro" }), "");
});
