import test from "node:test";
import assert from "node:assert/strict";
import { escalaFoto, FOTO_MEDICAMENTO, rutaMiniatura, validarFoto } from "../../src/utils/imagenMedicamento.js";

test("rutaMiniatura deduce la miniatura de la ruta principal", () => {
  assert.equal(rutaMiniatura("uploads/medicamentos/12_ab12cd34ef56ab78.webp"), "uploads/medicamentos/12_ab12cd34ef56ab78_t.webp");
  assert.equal(rutaMiniatura("uploads/medicamentos/12_ab12cd34ef56ab78.jpg"), "uploads/medicamentos/12_ab12cd34ef56ab78_t.jpg");
  assert.equal(rutaMiniatura(""), "");
  assert.equal(rutaMiniatura(null), "");
});

test("validarFoto acepta JPG/PNG/WebP y rechaza otros formatos o archivos enormes", () => {
  assert.equal(validarFoto({ type: "image/png", size: 1000 }), null);
  assert.equal(validarFoto({ type: "image/webp", size: 1000 }), null);
  assert.match(validarFoto({ type: "application/pdf", size: 1000 }), /Formato/);
  assert.match(validarFoto({ type: "image/gif", size: 1000 }), /Formato/);
  assert.match(validarFoto({ type: "image/jpeg", size: FOTO_MEDICAMENTO.MAX_BYTES + 1 }), /8 MB/);
  assert.ok(validarFoto(null));
});

test("escalaFoto reduce por el lado mayor y nunca amplia", () => {
  assert.equal(escalaFoto(4000, 2000, 1000), 0.25);
  assert.equal(escalaFoto(500, 300, 1000), 1);
  assert.equal(escalaFoto(0, 0), 1);
});
