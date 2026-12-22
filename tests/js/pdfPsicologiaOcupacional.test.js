import test from "node:test";
import assert from "node:assert/strict";
import { jsPDF } from "jspdf";
import { dibujarPsicologiaPdf } from "../../src/utils/pdfPsicologiaOcupacional.js";

test("el informe psicológico se dibuja en una hoja con los datos del trabajador y las conclusiones", () => {
  const doc = new jsPDF({ unit: "mm", format: "a4" });
  const textos = [];
  const t = doc.text.bind(doc);
  doc.text = (s, ...r) => { textos.push(Array.isArray(s) ? s.join(" ") : String(s)); return t(s, ...r); };
  dibujarPsicologiaPdf(doc, {
    orden: { paciente_nombre_completo: "Juan Prueba", codigo: "OO1", fecha_orden: "2026-12-22", empresa: "EMPRESA", puesto_trabajo: "Operario" },
    datos: { nivel_intelectual: "NORMAL PROMEDIO", conclusion_cognitiva: "COMUNICACION ASERTIVA", recomendaciones: "APTO PSICOLOGICAMENTE" },
  });
  const todo = textos.join(" ");
  assert.equal(doc.getNumberOfPages(), 1);
  assert.match(todo, /INFORME PSICOLOGICO/);
  assert.match(todo, /Juan Prueba/);
  assert.match(todo, /NORMAL PROMEDIO/);
  assert.match(todo, /PSICOLOGA \/ O/);
});
