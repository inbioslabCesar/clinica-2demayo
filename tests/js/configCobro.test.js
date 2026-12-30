import test from "node:test";
import assert from "node:assert/strict";
import { METODOS, normalizarConfigCobro, resolverMetodoInicial } from "../../src/utils/configCobro.js";

test("sin datos o con basura rigen los valores de siempre", () => {
  assert.deepEqual(normalizarConfigCobro({}), { ticket_modo: "principal", metodo_defecto: "efectivo", metodos_visibles: METODOS });
  assert.equal(normalizarConfigCobro({ ticket_modo: "loquesea" }).ticket_modo, "principal");
  assert.equal(normalizarConfigCobro({ ticket_modo: "SIEMPRE" }).ticket_modo, "siempre");
});

test("los métodos visibles quedan en orden fijo, sin repetidos ni desconocidos, y nunca vacíos", () => {
  assert.deepEqual(normalizarConfigCobro({ metodos_visibles: "yape, efectivo,inventado,yape" }).metodos_visibles, ["efectivo", "yape"]);
  assert.deepEqual(normalizarConfigCobro({ metodos_visibles: [] }).metodos_visibles, METODOS);
});

test("efectivo por defecto sin efectivo visible pasa a ninguno", () => {
  assert.equal(normalizarConfigCobro({ metodo_defecto: "efectivo", metodos_visibles: ["yape"] }).metodo_defecto, "ninguno");
});

test("método inicial: efectivo, último usado o ninguno", () => {
  assert.equal(resolverMetodoInicial({ metodo_defecto: "efectivo" }, "yape"), "efectivo");
  assert.equal(resolverMetodoInicial({ metodo_defecto: "ultimo" }, "yape"), "yape");
  assert.equal(resolverMetodoInicial({ metodo_defecto: "ultimo" }, ""), "efectivo", "sin último usado, efectivo");
  assert.equal(resolverMetodoInicial({ metodo_defecto: "ultimo", metodos_visibles: ["efectivo", "tarjeta"] }, "plin"), "efectivo", "el último ya no está visible");
  assert.equal(resolverMetodoInicial({ metodo_defecto: "ninguno" }, "yape"), "");
});
