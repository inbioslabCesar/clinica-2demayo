import test from "node:test";
import assert from "node:assert/strict";
import { encabezadoVacio, encabezadoDesdeEstructura, encabezadoParaEstructura } from "../../src/utils/encabezadoPdf.js";

test("sin encabezado guardado la plantilla usa el del sistema y no envía nada al servidor", () => {
  assert.equal(encabezadoDesdeEstructura(undefined).estilo, "sistema");
  assert.equal(encabezadoDesdeEstructura({ estilo: "sistema", titulo: "X" }).estilo, "sistema");
  assert.equal(encabezadoParaEstructura(encabezadoVacio()), undefined);
  assert.equal(encabezadoParaEstructura(null), undefined);
});

test("el encabezado estilo Dorcas se lee, se limpia y se envía con sus logos", () => {
  const e = encabezadoDesdeEstructura({ estilo: "dorcas", linea_superior: "Ultrasonido avanzado", titulo: "MORFOLOGIA FETAL", logo_izq_asset_id: "4", logo_der_asset_id: 9 });
  assert.deepEqual([e.estilo, e.titulo, e.logo_izq_asset_id, e.logo_der_asset_id], ["dorcas", "MORFOLOGIA FETAL", 4, 9]);
  const salida = encabezadoParaEstructura({ ...e, titulo: "  Pélvico  ", logo_der_asset_id: -2 });
  assert.deepEqual(salida, { estilo: "dorcas", linea_superior: "Ultrasonido avanzado", titulo: "Pélvico", logo_izq_asset_id: 4, logo_der_asset_id: 0 });
});
