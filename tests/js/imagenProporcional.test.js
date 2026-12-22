import test from "node:test";
import assert from "node:assert/strict";
import { ajustarImagenEnCaja, tamanoEnCaja } from "../../src/utils/imagenProporcional.js";

test("una firma muy ancha se ajusta al ancho de la caja sin estirarse", () => {
  const { w, h } = tamanoEnCaja(600, 100, 50, 20);
  assert.equal(w, 50);
  assert.ok(Math.abs(h - 50 / 6) < 1e-9);
});

test("una firma alta se ajusta al alto de la caja", () => {
  const { w, h } = tamanoEnCaja(100, 400, 50, 20);
  assert.equal(h, 20);
  assert.equal(w, 5);
});

test("dibuja centrada y conserva la proporción", () => {
  const llamadas = [];
  const doc = { getImageProperties: () => ({ width: 400, height: 100 }), addImage: (...a) => llamadas.push(a) };
  ajustarImagenEnCaja(doc, "data:x", "PNG", 80, 10, 50, 20);
  const [, , x, y, w, h] = llamadas[0];
  assert.equal(w, 50);
  assert.equal(h, 12.5);
  assert.equal(x, 80);
  assert.equal(y, 10 + (20 - 12.5) / 2);
});

test("sin imagen no dibuja nada", () => {
  const doc = { getImageProperties: () => { throw new Error("no debe llamarse"); }, addImage: () => { throw new Error("no debe llamarse"); } };
  assert.doesNotThrow(() => ajustarImagenEnCaja(doc, "", "PNG", 0, 0, 10, 10));
});
