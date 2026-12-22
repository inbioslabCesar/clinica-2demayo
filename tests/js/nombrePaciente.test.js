import test from "node:test";
import assert from "node:assert/strict";
import { formatearNombrePaciente, nombreCompletoPaciente, claveOrdenNombre, normalizarOrdenNombre } from "../../src/utils/nombrePaciente.js";

test("el nombre del paciente sigue el orden configurado", () => {
  assert.equal(formatearNombrePaciente("JUAN", "PÉREZ", "nombre_apellido"), "JUAN PÉREZ");
  assert.equal(formatearNombrePaciente("JUAN", "PÉREZ", "apellido_nombre"), "PÉREZ JUAN");
  assert.equal(formatearNombrePaciente(" JUAN ", "", "apellido_nombre"), "JUAN");
  assert.equal(formatearNombrePaciente(null, "PÉREZ", "nombre_apellido"), "PÉREZ");
  assert.equal(nombreCompletoPaciente({ nombre: "ANA", apellidos: "RÍOS" }, "apellido_nombre"), "RÍOS ANA");
  assert.equal(nombreCompletoPaciente(null), "");
});

test("un valor desconocido cae en nombre y apellido y la clave de orden respeta el orden", () => {
  assert.equal(normalizarOrdenNombre("xx"), "nombre_apellido");
  assert.equal(normalizarOrdenNombre(" APELLIDO_NOMBRE "), "apellido_nombre");
  const a = { nombre: "Zoe", apellido: "Alba" }, b = { nombre: "Ana", apellido: "Zapata" };
  assert.ok(claveOrdenNombre(a, "apellido_nombre") < claveOrdenNombre(b, "apellido_nombre"));
  assert.ok(claveOrdenNombre(b, "nombre_apellido") < claveOrdenNombre(a, "nombre_apellido"));
});
