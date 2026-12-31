import test from "node:test";
import assert from "node:assert/strict";
import { buildPackageComponents, getPackageServiceTypes, normalizarPaquetesSecuenciales, normalizeServiceType, resolvePaqueteMedicoIds } from "../../src/utils/paquetesCotizacion.js";

const paquete = {
  id: 7,
  items: [
    { source_type: "consulta", source_id: 1, descripcion_snapshot: "Consulta", cantidad: 1, precio_lista_snapshot: 50, medico_id: 3 },
    { source_type: "laboratorio", source_id: 9, descripcion_snapshot: "Hemograma", cantidad: 2, precio_lista_snapshot: 10 },
    { source_type: "rayos_x", source_id: 4, descripcion_snapshot: "Rx", cantidad: 1, precio_lista_snapshot: 30, medico_id: 3 },
  ],
};

test("normaliza tipos de servicio", () => {
  assert.equal(normalizeServiceType("rayos_x"), "rayosx");
  assert.equal(normalizeServiceType("operaciones"), "operacion");
  assert.equal(normalizeServiceType(""), "procedimiento");
});

test("arma los componentes del paquete con cantidades, subtotales y médicos", () => {
  const comps = buildPackageComponents(paquete, 0);
  assert.equal(comps.length, 3);
  assert.equal(comps[1].subtotal, 20);
  assert.equal(comps[2].servicio_tipo, "rayosx");
  assert.deepEqual(resolvePaqueteMedicoIds(paquete, 0), [3]);
  assert.deepEqual(getPackageServiceTypes(paquete).sort(), ["consulta", "laboratorio", "rayosx"]);
});

test("en bloque: los componentes presenciales toman el mismo día y hora; laboratorio no se programa", () => {
  const item = { serviceType: "paquete", serviceId: 7, componentes: buildPackageComponents(paquete, 0) };
  const [res] = normalizarPaquetesSecuenciales([item], [], "2026-12-30", "09:15");
  assert.equal(res.fechaProgramada, "2026-12-30");
  assert.equal(res.horaProgramada, "09:15");
  assert.equal(res.componentes[0].hora_programada, "09:15");
  assert.equal(res.componentes[2].hora_programada, "09:15");
  assert.equal(res.componentes[1].hora_programada, undefined);
});
