import test from "node:test";
import assert from "node:assert/strict";
import { lotesDeIds } from "../../src/utils/fotoPaciente.js";

test("los ids pendientes se agrupan sin repetidos ni inválidos, de a 300", () => {
  assert.deepEqual(lotesDeIds([3, 3, "5", 0, -1, "x", null]), [[3, 5]]);
  const muchos = Array.from({ length: 650 }, (_, i) => i + 1);
  const lotes = lotesDeIds(muchos);
  assert.deepEqual(lotes.map((l) => l.length), [300, 300, 50]);
  assert.deepEqual(lotesDeIds([]), []);
});
