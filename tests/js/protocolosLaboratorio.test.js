import test from "node:test";
import assert from "node:assert/strict";
import { aplicarProtocolo, idsDisponibles, mensajeAplicacion } from "../../src/utils/protocolosLaboratorio.js";

const protocolo = {
  nombre: "Pre operatorio",
  items: [
    { id: 3, nombre: "HEMOGRAMA", disponible: true },
    { id: 43, nombre: "COAGULACIÓN", disponible: true },
    { id: 37, nombre: "GRUPO", disponible: true },
    { id: 99, nombre: "RETIRADO", disponible: false },
  ],
};

test("agrega los exámenes del protocolo sin quitar lo ya elegido", () => {
  const r = aplicarProtocolo([10], protocolo);
  assert.deepEqual(r.seleccion, [10, 3, 43, 37]);
  assert.deepEqual([r.agregados, r.yaEstaban, r.noDisponibles], [3, 0, 1]);
});

test("no duplica exámenes ya seleccionados, aunque el id venga como texto", () => {
  const r = aplicarProtocolo(["3", 37], protocolo);
  assert.deepEqual(r.seleccion, ["3", 37, 43]);
  assert.deepEqual([r.agregados, r.yaEstaban], [1, 2]);
  assert.deepEqual(aplicarProtocolo(r.seleccion, protocolo).seleccion, r.seleccion, "aplicarlo dos veces no cambia nada");
});

test("tolera selección o protocolo vacíos", () => {
  assert.deepEqual(aplicarProtocolo(null, protocolo).seleccion, [3, 43, 37]);
  assert.deepEqual(aplicarProtocolo([1], null).seleccion, [1]);
});

test("para editar solo se cargan los exámenes disponibles, en orden", () => {
  assert.deepEqual(idsDisponibles(protocolo), [3, 43, 37]);
});

test("el mensaje resume lo agregado y lo omitido", () => {
  assert.equal(mensajeAplicacion("Pre operatorio", { agregados: 3, yaEstaban: 0, noDisponibles: 0 }), "«Pre operatorio»: se agregaron 3 exámenes");
  assert.equal(mensajeAplicacion("X", { agregados: 1, yaEstaban: 2, noDisponibles: 1 }), "«X»: se agregaron 1 examen (2 ya estaban seleccionados, 1 ya no está disponible en el catálogo)");
  assert.equal(mensajeAplicacion("X", { agregados: 0, yaEstaban: 3, noDisponibles: 0 }), "«X»: no se agregó ningún examen nuevo (3 ya estaban seleccionados)");
});
