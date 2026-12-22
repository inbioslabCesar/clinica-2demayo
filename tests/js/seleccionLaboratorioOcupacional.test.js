import test from "node:test";
import assert from "node:assert/strict";
import { debeLimpiarSeleccion } from "../../src/utils/seleccionLaboratorioOcupacional.js";

test("la orden que viene en el enlace no se quita aunque no esté en la primera página de la lista", () => {
  assert.equal(debeLimpiarSeleccion({ ordenSeleccionadaId: 43, ordenContextoId: 43, existeEnLista: false }), false);
});

test("sin enlace contextual, una orden que ya no está en la lista sí se quita", () => {
  assert.equal(debeLimpiarSeleccion({ ordenSeleccionadaId: 43, ordenContextoId: 0, existeEnLista: false }), true);
});

test("otra orden distinta de la del enlace que desaparece de la lista se quita; la que sigue en la lista no", () => {
  assert.equal(debeLimpiarSeleccion({ ordenSeleccionadaId: 50, ordenContextoId: 43, existeEnLista: false }), true);
  assert.equal(debeLimpiarSeleccion({ ordenSeleccionadaId: 50, ordenContextoId: 43, existeEnLista: true }), false);
});

test("sin orden seleccionada no hay nada que quitar", () => {
  assert.equal(debeLimpiarSeleccion({ ordenSeleccionadaId: 0, ordenContextoId: 43, existeEnLista: false }), false);
});
