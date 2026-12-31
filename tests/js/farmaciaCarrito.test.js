import test from "node:test";
import assert from "node:assert/strict";
import { precioLineaCarritoFarmacia, presentacionDeDescripcion } from "../../src/utils/farmaciaCarrito.js";

test("una venta por unidad conserva el precio de la unidad", () => {
  assert.equal(precioLineaCarritoFarmacia({ precioUnidad: 24, presentacion: "unidad", unidadesPorCaja: 11 }), 24);
});

test("una venta por caja lleva el precio de la caja (unidad x unidades por caja)", () => {
  // Ceftriaxona: S/ 5.00 la unidad, 29 unidades por caja => S/ 145.00 la caja; 1 caja = 145, 2 cajas = 290
  const precioCaja = precioLineaCarritoFarmacia({ precioUnidad: 5, presentacion: "caja", unidadesPorCaja: 29 });
  assert.equal(precioCaja, 145);
  assert.equal(precioCaja * 1, 145);
  assert.equal(precioCaja * 2, 290);
});

test("el redondeo queda en dos decimales y unidades por caja inválidas no rompen el precio", () => {
  assert.equal(precioLineaCarritoFarmacia({ precioUnidad: 3.333, presentacion: "caja", unidadesPorCaja: 3 }), 10);
  assert.equal(precioLineaCarritoFarmacia({ precioUnidad: 5, presentacion: "caja", unidadesPorCaja: 0 }), 5);
});

test("la presentación se deduce de la descripción (Caja)/(Unidad)", () => {
  assert.equal(presentacionDeDescripcion("CEFTRIAXONA (Caja)"), "caja");
  assert.equal(presentacionDeDescripcion("BENALGIN 1000 (Unidad)"), "unidad");
});
