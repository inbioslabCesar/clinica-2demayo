import test from "node:test";
import assert from "node:assert/strict";
import { leerInicio, urlAgendarConsulta, urlMesaAtencion } from "../../src/utils/inicioAtencion.js";

test("la URL de la Mesa lleva el modo, el médico y la fecha, y se puede volver a leer", () => {
  const url = urlMesaAtencion({ pacienteId: 7, modo: "reserva", medicoId: 3, fecha: "2026-12-31", volverA: "/agenda-del-dia" });
  assert.ok(url.startsWith("/seleccionar-servicio?"));
  const search = url.split("?")[1];
  assert.deepEqual(leerInicio(`?${search}`), { modo: "reserva", medicoId: 3, fecha: "2026-12-31", volverA: "/agenda-del-dia" });
});

test("sin inicio especial o con datos inválidos se ignora", () => {
  assert.equal(leerInicio("?paciente_id=5"), null);
  assert.equal(leerInicio("?inicio=otra"), null);
  assert.deepEqual(leerInicio("?inicio=consulta&medico_id=abc&fecha=31/12/2026&volver=http://x"), { modo: "consulta", medicoId: 0, fecha: "", volverA: "" });
  assert.ok(!urlMesaAtencion({ pacienteId: 0 }).includes("inicio="));
});

test("la URL de agendar consulta conserva los datos de la reserva", () => {
  const q = new URLSearchParams(urlAgendarConsulta({ pacienteId: 5, medicoId: 3, fecha: "2026-12-31", hora: "09:30", canal: "llamada", volverA: "/recordatorios-citas" }).split("?")[1]);
  assert.equal(q.get("hora"), "09:30");
  assert.equal(q.get("canal"), "llamada");
  assert.equal(q.get("back_to"), "/recordatorios-citas");
});
