import test from "node:test";
import assert from "node:assert/strict";
import { coincideEspecialidad, especialidadesDeMedicos, ordenarPorTurno, resumenTurno } from "../../src/utils/medicosDeTurno.js";

test("resumen del turno y marca 'atiende ahora' según la hora actual", () => {
  const bloques = [{ inicio: "08:00", fin: "12:00" }, { inicio: "16:00", fin: "20:00" }];
  assert.deepEqual(resumenTurno(bloques, "09:30"), { texto: "08:00–12:00 y 16:00–20:00", ahora: true });
  assert.equal(resumenTurno(bloques, "13:00").ahora, false);
  assert.equal(resumenTurno(bloques, "12:00").ahora, false); // el bloque termina a las 12:00
  assert.deepEqual(resumenTurno([], "09:00"), { texto: "", ahora: false });
});

test("los médicos de turno van primero y cada grupo conserva su orden", () => {
  const medicos = [{ id: 1 }, { id: 2 }, { id: 3 }, { id: 4 }];
  const r = ordenarPorTurno(medicos, { 3: [{ inicio: "08:00", fin: "14:00" }], 2: [{ inicio: "08:00", fin: "14:00" }] });
  assert.deepEqual(r.lista.map((m) => m.id), [2, 3, 1, 4]);
  assert.equal(r.cantidadDeTurno, 2);
  const nadie = ordenarPorTurno(medicos, {});
  assert.deepEqual(nadie.lista.map((m) => m.id), [1, 2, 3, 4]);
  assert.equal(nadie.cantidadDeTurno, 0);
});

test("fichas por especialidad: una por especialidad distinta (sin importar tildes ni mayúsculas) y filtro", () => {
  const medicos = [
    { id: 1, especialidad: "MEDICINA GENERAL" }, { id: 2, especialidad: "Medicina General" }, { id: 3, especialidad: "Ginecología" },
    { id: 4, especialidad: "GINECOLOGIA" }, { id: 5, especialidad: "Ginecología" }, { id: 6, especialidad: "Pediatría" }, { id: 7, especialidad: "" },
  ];
  const f = especialidadesDeMedicos(medicos);
  assert.deepEqual(f.map((x) => [x.clave, x.cantidad]), [["ginecologia", 3], ["medicina general", 2], ["pediatria", 1]]);
  assert.equal(coincideEspecialidad(medicos[3], "ginecologia"), true);
  assert.equal(coincideEspecialidad(medicos[0], "ginecologia"), false);
  assert.equal(coincideEspecialidad(medicos[0], ""), true);
});
