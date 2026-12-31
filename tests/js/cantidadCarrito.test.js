import test from "node:test";
import assert from "node:assert/strict";
import { cantidadAlRepetir, cantidadPermitida, tipoPermiteCantidad } from "../../src/utils/cantidadCarrito.js";

test("solo farmacia y procedimientos admiten cantidad", () => {
  for (const t of ["farmacia", "procedimiento", "Procedimientos"]) assert.equal(tipoPermiteCantidad(t), true, t);
  for (const t of ["consulta", "ecografia", "rayosx", "laboratorio", "paquete", "perfil", "operacion", ""]) assert.equal(tipoPermiteCantidad(t), false, t);
});

test("agregar de nuevo suma solo en farmacia y procedimientos", () => {
  assert.equal(cantidadAlRepetir("farmacia", 2, 3), 5);
  assert.equal(cantidadAlRepetir("procedimiento", 1, 1), 2);
  assert.equal(cantidadAlRepetir("ecografia", 1, 1), 1);
  assert.equal(cantidadAlRepetir("consulta", 1, 1), 1);
});

test("en tipos de cantidad fija los botones solo pueden bajar la cantidad", () => {
  assert.equal(cantidadPermitida("ecografia", 1, 2), 1);
  assert.equal(cantidadPermitida("ecografia", 3, 2), 2);
  assert.equal(cantidadPermitida("ecografia", 3, 0), 1);
  assert.equal(cantidadPermitida("farmacia", 1, 5), 5);
});
