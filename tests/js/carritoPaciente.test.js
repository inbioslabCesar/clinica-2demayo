import test from "node:test";
import assert from "node:assert/strict";
import { CART_MAX_EDAD_MS, carritoDesdeGuardado, carritoTieneServicios, chocaConOtroPaciente } from "../../src/utils/carritoPaciente.js";

const conServicios = (patientId) => ({ patientId, patientName: "Paciente A", patientDni: "1", items: [{ key: "k1", quantity: 1 }] });

test("un carrito sin servicios no choca con ningún paciente (aunque tenga un paciente guardado)", () => {
  assert.equal(chocaConOtroPaciente({ patientId: 5, items: [] }, 9), false);
  assert.equal(carritoTieneServicios({ patientId: 5, items: [] }), false);
});

test("con servicios de otro paciente choca; del mismo paciente o sin paciente, no", () => {
  assert.equal(chocaConOtroPaciente(conServicios(5), 9), true);
  assert.equal(chocaConOtroPaciente(conServicios(5), 5), false);
  assert.equal(chocaConOtroPaciente({ patientId: null, items: [{ key: "k" }] }, 9), false);
  // paciente temporal (id 0) también cuenta como un paciente distinto de uno registrado
  assert.equal(chocaConOtroPaciente(conServicios(0), 9), true);
});

test("al restaurar: sin servicios o vencido se descarta también el paciente", () => {
  const ahora = 1_000_000_000_000;
  assert.deepEqual(carritoDesdeGuardado({ patientId: 5, patientName: "X", items: [] }, ahora).patientId, null);
  assert.equal(carritoDesdeGuardado({ ...conServicios(5), savedAt: ahora - CART_MAX_EDAD_MS - 1 }, ahora).items.length, 0);
  const vigente = carritoDesdeGuardado({ ...conServicios(5), savedAt: ahora - 1000 }, ahora, (it) => `nueva-${it.key}`);
  assert.equal(vigente.patientId, 5);
  assert.equal(vigente.items[0].key, "nueva-k1");
});

test("sin fecha de guardado (carritos anteriores a este cambio) se conserva si tiene servicios", () => {
  assert.equal(carritoDesdeGuardado(conServicios(7)).items.length, 1);
  assert.equal(carritoDesdeGuardado(null).patientId, null);
  assert.equal(carritoDesdeGuardado("texto roto").items.length, 0);
});
