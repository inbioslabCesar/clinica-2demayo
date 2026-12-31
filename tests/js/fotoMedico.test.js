import test from "node:test";
import assert from "node:assert/strict";
import { inicialesMedico, rutaMiniatura } from "../../src/utils/fotoMedico.js";

test("iniciales: nombre y apellido, sin títulos", () => {
  assert.equal(inicialesMedico("Juan", "Pérez"), "JP");
  assert.equal(inicialesMedico("Dr. Juan", "perez"), "JP");
  assert.equal(inicialesMedico("Ana", ""), "A");
  assert.equal(inicialesMedico("", ""), "?");
  assert.equal(inicialesMedico(null, undefined), "?");
});

test("la miniatura se deduce de la ruta de la foto", () => {
  assert.equal(rutaMiniatura("uploads/medicos/12_0123456789abcdef.webp"), "uploads/medicos/12_0123456789abcdef_t.webp");
  assert.equal(rutaMiniatura(""), "");
});
