import test from "node:test";
import assert from "node:assert/strict";
import { renderizarPlantilla, clavePlantillaPorServicio } from "../../src/utils/plantillasWhatsApp.js";

test("reemplaza marcadores, omite tramos opcionales y líneas vacías", () => {
  const plantilla = "{clinica}\nHola {paciente},\nLe recordamos su cita {cuando}[ a las {hora}][ con {medico}].\n{indicaciones}\nGracias.";
  const completo = renderizarPlantilla(plantilla, { clinica: "CLINICA X", paciente: "Ana Prueba", cuando: "mañana", hora: "07:00", medico: "Dr. Demo", indicaciones: "Venir en ayunas." });
  assert.equal(completo, "CLINICA X\nHola Ana Prueba,\nLe recordamos su cita mañana a las 07:00 con Dr. Demo.\nVenir en ayunas.\nGracias.");
  const sinNada = renderizarPlantilla(plantilla, { clinica: "CLINICA X", paciente: "Ana Prueba", cuando: "hoy", hora: "", medico: "", indicaciones: "" });
  assert.equal(sinNada, "CLINICA X\nHola Ana Prueba,\nLe recordamos su cita hoy.\nGracias.");
});

test("elige la plantilla por tipo de servicio", () => {
  assert.equal(clavePlantillaPorServicio("laboratorio"), "laboratorio");
  assert.equal(clavePlantillaPorServicio("Ecografía"), "imagen");
  assert.equal(clavePlantillaPorServicio("rayosx"), "imagen");
  assert.equal(clavePlantillaPorServicio("procedimiento"), "procedimiento");
  assert.equal(clavePlantillaPorServicio("operacion"), "otro");
  assert.equal(clavePlantillaPorServicio("", true), "consulta");
});
