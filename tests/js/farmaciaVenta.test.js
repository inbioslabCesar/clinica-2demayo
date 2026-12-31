import test from "node:test";
import assert from "node:assert/strict";
import { cantidadMaxima, parseDecimal, presentacionInicial, precioVentaUnidad, stockDe, unidadesDe } from "../../src/utils/farmaciaVenta.js";

test("precio de venta: compra más margen, o el precio directo", () => {
  assert.equal(precioVentaUnidad({ precio_compra: "8", margen_ganancia: "25" }), 10);
  assert.equal(precioVentaUnidad({ precio_compra: 0, precio_venta: "5,50" }), 5.5);
  assert.equal(precioVentaUnidad(null), 0);
  assert.equal(parseDecimal("abc"), 0);
});

test("stock en cajas y unidades y cantidad máxima por presentación", () => {
  const med = { stock: 65, unidades_por_caja: 29 };
  assert.deepEqual(stockDe(med), { unidades: 65, cajas: 2 });
  assert.equal(cantidadMaxima(med, "unidad"), 65);
  assert.equal(cantidadMaxima(med, "caja"), 2);
  assert.equal(cantidadMaxima({ stock: 10, unidades_por_caja: 0 }, "caja"), 0); // 30 por defecto
});

test("presentación inicial: unidad si hay unidades; sin stock no hay presentación", () => {
  assert.equal(presentacionInicial({ stock: 29, unidades_por_caja: 29 }), "unidad");
  assert.equal(presentacionInicial({ stock: 0 }), "");
});

test("unidades que consume una venta por caja", () => {
  assert.equal(unidadesDe({ unidades_por_caja: 29 }, "caja", 2), 58);
  assert.equal(unidadesDe({ unidades_por_caja: 29 }, "unidad", 3), 3);
});
