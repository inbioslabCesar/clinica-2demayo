import test from "node:test";
import assert from "node:assert/strict";
import { accesoResultadosUrl, accesosDisponibles } from "../../public-site/src/utils/accesos.js";

test("el acceso directo a Mis resultados solo existe con el portal de pacientes activo", () => {
  assert.equal(accesoResultadosUrl("https://clinica.pe/sistema/", { pacientes: true }), "https://clinica.pe/sistema/resultados");
  assert.equal(accesoResultadosUrl("https://clinica.pe/sistema/", { pacientes: false, empresas: true }), null);
  assert.equal(accesoResultadosUrl("https://clinica.pe/sistema/"), null);
});

test("el enlace directo coincide con la opción Paciente del menú Iniciar sesión", () => {
  const url = "https://clinica.pe/sistema/";
  const portales = { pacientes: true };
  const paciente = accesosDisponibles(url, portales).find((a) => a.clave === "paciente");
  assert.equal(accesoResultadosUrl(url, portales), paciente.href);
});
