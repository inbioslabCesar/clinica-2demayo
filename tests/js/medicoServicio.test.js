import test from "node:test";
import assert from "node:assert/strict";
import { esTarifaGeneral, filaConMedico, medicosElegiblesParaServicio } from "../../src/utils/medicoServicio.js";

const medicos = [
  { id: 1, nombre: "Ana", apellido: "Zapata", especialidad: "Ginecología" },
  { id: 2, nombre: "Luis", apellido: "Ruiz", especialidad: "Radiología" },
  { id: 3, nombre: "Eva", apellido: "Alva", especialidad: "Ginecología" },
];

test("una tarifa general es la que no tiene médico fijo", () => {
  assert.equal(esTarifaGeneral({ medico_general: true, medico_id: null }), true);
  assert.equal(esTarifaGeneral({ medico_general: true, medico_id: 5 }), false);
  assert.equal(esTarifaGeneral({ medico_id: null }), false);
});

test("los médicos elegibles se filtran por la especialidad de la tarifa y se ordenan por uso y nombre", () => {
  const sinEspecialidad = medicosElegiblesParaServicio({ medico_general: true }, medicos, { 2: 10 });
  assert.deepEqual(sinEspecialidad.map((m) => m.id), [2, 3, 1]); // el más usado primero, luego por apellido
  const gine = medicosElegiblesParaServicio({ medico_general: true, especialidad: "Ginecología" }, medicos, {});
  assert.deepEqual(gine.map((m) => m.id), [3, 1]);
});

test("la fila con médico no modifica la original y solo aplica a tarifas generales", () => {
  const fila = { clave: "a", tarifa: { id: 9, medico_general: true, medico_id: null } };
  const conMedico = filaConMedico(fila, 3);
  assert.equal(conMedico.tarifa.medico_id, 3);
  assert.equal(fila.tarifa.medico_id, null);
  const fija = { clave: "b", tarifa: { id: 9, medico_id: 7 } };
  assert.equal(filaConMedico(fija, 3), fija);
  assert.equal(filaConMedico(fila, 0), fila);
});
