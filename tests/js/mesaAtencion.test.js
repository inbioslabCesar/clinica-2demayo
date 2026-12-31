import test from "node:test";
import assert from "node:assert/strict";
import { usaMesaAtencion } from "../../src/utils/mesaAtencion.js";

test("cotización nueva abre la Mesa de atención", () => {
  assert.equal(usaMesaAtencion("?paciente_id=5", { pacienteId: 5 }), true);
  assert.equal(usaMesaAtencion("", null), true);
});

test("editar una cotización o un cobro abre la pantalla de siempre", () => {
  assert.equal(usaMesaAtencion("?paciente_id=5&cotizacion_id=9&modo=editar", null), false);
  assert.equal(usaMesaAtencion("?paciente_id=5", { cotizacionId: 9 }), false);
  assert.equal(usaMesaAtencion("?paciente_id=5&cobro_id=3", null), false);
});

test("el modo clásico siempre abre la pantalla de siempre", () => {
  assert.equal(usaMesaAtencion("?paciente_id=5&clasico=1", { pacienteId: 5 }), false);
});
